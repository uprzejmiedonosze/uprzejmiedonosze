<?PHP

require_once(__DIR__ . '/AbstractHandler.php');

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;

class WebhooksHandler extends AbstractHandler {
    private static HttpFoundationFactory $httpFoundationFactory;

    public function __construct() {
        WebhooksHandler::$httpFoundationFactory = new HttpFoundationFactory();
    }
    /**
     * Zdarzenie z RevenueCat: nie interpretujemy go, tylko odczytujemy na nowo stan wskazanych użytkowników
     * (idempotentne, więc powtórki nie szkodzą). Błąd odczytu → 500, RevenueCat ponowi.
     */
    public function revenuecat(Request $request, Response $response): Response {
        if (!REVENUECAT_WEBHOOK_AUTH || !hash_equals(REVENUECAT_WEBHOOK_AUTH, $request->getHeaderLine('Authorization')))
            throw new HttpForbiddenException($request, 'Invalid authorization.');

        $event = ((array)$request->getParsedBody())['event'] ?? [];
        $ids = [$event['app_user_id'] ?? null, $event['original_app_user_id'] ?? null];
        foreach (['aliases', 'transferred_from', 'transferred_to'] as $key)
            $ids = array_merge($ids, (array)($event[$key] ?? []));

        $emails = \subscription\emailsFor(array_values(array_filter($ids, 'is_string')));
        foreach ($emails as $email)
            \subscription\sync($email);

        return $this->renderJson($response, ['status' => 'OK', 'synced' => count($emails)]);
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function mailgun(Request $request, Response $response): Response {
        $event = $request->getParsedBody();
        $id = $event['event-data']['id'] ?? null;
        if (!$id) {
            log_info('mailgun webhook without event id, keys: ' . implode(',', array_keys((array)$event)), true);
            throw new HttpForbiddenException($request, 'Missing event id.');
        }

        \semaphore\acquire('webhook-event:' . $id, 'WebhooksHandler::mailgun');
        try {
            if (\webhook\isProcessed($id)) {
                return $this->renderJson($response, array(
                    "type" => "duplicate",
                    "status" => "ignored"
                ));
            }

            // nothing is stored before the signature is checked
            try {
                $this->verify($request);
                \webhook\add($id, $event);
            } catch (RejectSilentlyWebhookException $e) {
                \webhook\add($id, $event);
                \webhook\mark($id, $e->getMessage());
                return $this->renderJson($response, array(
                    "type" => $e->getMessage(),
                    "status" => "ignored"
                ));
            }

            $payload = $event['event-data'];
            $appId = $payload['user-variables']['appid'];
            $recipient = $payload['recipient'];

            if(($payload['user-variables']['environment'] ?? 'prod') !== environment()) {
                \webhook\mark($id, 'other environment, ignoring');
                return $this->renderJson($response, array(
                    "type" => "other-env",
                    "status" => "ignored"
                ));
            }

            if(isset($payload['user-variables']['nofitication'])) {
                // this is a notification triggered by an email sent by this webhook
                // so I have to ignore it not to trigger an endless loop
                \webhook\mark($id, 'this is notification, ignoring');
                return $this->renderJson($response, array(
                    "type" => "notification",
                    "status" => "ignored"
                ));
            }
            $mailEvent = new MailEvent($payload);

            try {
                \semaphore\acquire($appId, 'webhook:' . $recipient);

                try {
                    $application = \app\get($appId);
                } catch (Exception $e) {
                    if (isProd())
                        throw $e;
                    \webhook\mark($id, 'app already removed, ignoring');
                    return $this->renderJson($response, array(
                        "type" => "app-removed",
                        "status" => "ignored"
                    ));
                }


                if (!$application->wasSent()) {
                    $msg = "mailgun webhook error, Application $appId was not sent! "
                        . "event={$mailEvent->name} recipient={$mailEvent->recipient} eventId=$id";
                    log_error($msg);
                    \telemetry\log('app_error', $appId, ['msg' => $msg, 'source' => 'WebhooksHandler::mailgun']);
                    if ($mailEvent->status == 'failed' && $application->email !== $recipient) {
                        (new MailGun())->notifyUser($application,
                            "Nie udało się nam dostarczyć zgłoszenia {$application->getNumber()}",
                            $mailEvent->getReason(),
                            $recipient);
                    }
                    \webhook\mark($id, 'app not sent');
                    return $this->renderJson($response, array(
                        "status" => "failed"
                    ));
                }

                $comment = $mailEvent->formatComment($application->email);
                if ($comment) $application->addComment("mailer", $comment, $mailEvent->status);
                $ccToUser = $application->email == $recipient;

                if ($recipient == MAILER_FROM) {
                    // this is BCC to Uprzejmie Donoszę, ignore it
                    \webhook\mark($id, 'bcc to ud@, ignoring');
                    return $this->renderJson($response, array(
                        "type" => "bcc",
                        "status" => "ignored"
                    ));
                }

                if (!$ccToUser) {
                    // set sent status to accepted only if empty
                    if ($mailEvent->status == 'accepted' && $application->status == 'confirmed')
                        $application->setStatus('sending', true);
                    if ($mailEvent->status == 'problem')
                        $application->setStatus('sending-problem', true);
                    if ($mailEvent->status == 'failed') {
                        $application->setStatus('sending-failed', true);
                    }
                    if ($mailEvent->status == 'delivered')
                        $application->setStatus('confirmed-waiting', true);
                }

                $application = \app\save($application);
                \semaphore\release($appId, 'webhook:' . $recipient);
                \webhook\mark($id);
                $application->syncToS3();

                if (!$ccToUser) {
                    \telemetry\log('delivery_status', $appId, [
                        'status' => $mailEvent->status,
                        'event' => $mailEvent->name,
                        'reason' => $mailEvent->getReason()
                    ]);
                }

                if ($mailEvent->status == 'failed' && !$ccToUser)
                    (new MailGun())->notifyUser($application,
                        "Nie udało się nam dostarczyć zgłoszenia {$application->getNumber()}",
                        $mailEvent->getReason(),
                        $recipient);

                return $this->renderJson($response, array(
                    "status" => "OK"
                ));
            } finally {
                \semaphore\release($appId, 'webhook:' . $recipient);
            }
        } finally {
            \semaphore\release('webhook-event:' . $id, 'WebhooksHandler::mailgun');
        }
    }

    private function verify(Request $psrRequest): void {
        $request = WebhooksHandler::$httpFoundationFactory->createRequest($psrRequest);

        $content = $request->toArray();
        if (   !isset($content['signature']['timestamp'])
            || !isset($content['signature']['token'])
            || !isset($content['signature']['signature'])
            || !isset($content['event-data']['event'])) {
            throw new HttpForbiddenException($psrRequest, 'Payload is malformed.');
        }

        $this->validateSignature($content['signature']);

        if (!isset($content['event-data']['user-variables']['appid'])) {
            throw new RejectSilentlyWebhookException('Missing app-id');
        }
    }

    private function validateSignature(array $signature): void {
        // see https://documentation.mailgun.com/en/latest/user_manual.html#webhooks-1
        if (!self::isSignatureValid($signature, MAILER_WEBHOOK_SECRET)) {
            throw new RejectWebhookException('Signature is wrong.');
        }
    }

    /** Without a secret anyone could compute the HMAC, so nothing is valid then. */
    public static function isSignatureValid(array $signature, string $secret): bool {
        if ($secret === '') return false;
        $expected = hash_hmac('sha256', $signature['timestamp'].$signature['token'], $secret);
        return is_string($signature['signature']) && hash_equals($expected, $signature['signature']);
    }
}

class MailEvent { // MailgunPayloadConverter
    public string $name;
    public string $id;
    public DateTimeImmutable $date;
    public string $reason;
    public string $recipient;
    public array $variables;
    public array $tags;
    public string $status;

    public function __construct(array $payload) {
        $this->id = $payload['id'];
        $this->reason = $this->parsetReason($payload);
        $this->name = $payload['event'];
        $this->date = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $payload['timestamp']));
        $this->recipient = $payload['recipient'];
        $this->variables = $payload['user-variables'] ?? [];
        $this->tags = $payload['tags'] ?? [];

        $this->status = match ($this->name) {
            'accepted' => 'accepted',
            'rejected' => 'failed',
            'delivered' => 'delivered',
            'blocked' => 'failed',
            'failed' => 'failed',
            'clicked' => 'delivered',
            'unsubscribed' => 'delivered',
            'opened' => 'delivered',
            'complained' => 'failed'
        };
        if ('temporary' === ($payload['severity'] ?? null)) {
            $this->status = 'problem';
        }

        log_debug("MailEvent {$this->name} <{$this->recipient}>");
    }

    public function formatComment(string $author): ?string {
        $status = EMAIL_STATUS[$this->status] ?? null;
        if(!$status) return null;

        $reason = '';
        if ($this->reason) $reason = " ($this->reason)";

        $recipient = $this->recipient;
        if ($recipient == $author) $recipient = 'autora (CC)';

        return "$status do {$this->recipient}$reason";
    }

    public function getReason(): string {
        return $this->reason;
    }

    private function parsetReason(array $payload): string {
        if ('' !== ($payload['delivery-status']['description'] ?? '')) {
            return $payload['delivery-status']['description'];
        }
        if ('' !== ($payload['delivery-status']['message'] ?? '')) {
            return $payload['delivery-status']['message'];
        }
        if ('' !== ($payload['reason'] ?? '')) {
            return $payload['reason'];
        }

        return '';
    }
}
