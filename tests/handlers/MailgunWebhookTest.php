<?php

namespace UprzejmieDonosze\Tests\Handlers;

require_once __DIR__ . '/../../export/inc/handlers/WebhooksHandler.php';

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use UprzejmieDonosze\Tests\DatabaseTestCase;

class MailgunWebhookTest extends DatabaseTestCase
{
    private function call(string $id, string $secret, array $variables): Response
    {
        $event = [
            'signature' => [
                'timestamp' => '1700000000',
                'token' => 'token',
                'signature' => hash_hmac('sha256', '1700000000token', $secret),
            ],
            'event-data' => ['id' => $id, 'event' => 'delivered', 'recipient' => 'sm@example.com',
                'user-variables' => $variables],
        ];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/webhooks/mailgun')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($event)))
            ->withParsedBody($event);
        return (new \WebhooksHandler())->mailgun($request, new Response());
    }

    public static function forgedEvents(): array
    {
        return [
            'signed with an empty key' => [['appid' => 'abc', 'environment' => 'other']],
            'without app id' => [[]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('forgedEvents')]
    public function testForgedEventIsRefusedAndNotStored(array $variables): void
    {
        try {
            $this->call('forged-event', '', $variables);
            self::fail('a forged event must be refused');
        } catch (\RejectWebhookException) {
        }
        $stmt = \store\prepare("select count(*) from webhooks where key = 'forged-event'");
        $stmt->execute();
        self::assertSame(0, (int)$stmt->fetchColumn());
    }

    public function testSignedEventIsAccepted(): void
    {
        $this->call('signed-event', MAILER_WEBHOOK_SECRET, ['appid' => 'abc', 'environment' => 'other']);

        self::assertTrue(\webhook\isProcessed('signed-event'));
    }

    public function testNothingIsValidWithoutSecret(): void
    {
        $signature = ['timestamp' => '1', 'token' => 't', 'signature' => hash_hmac('sha256', '1t', '')];

        self::assertFalse(\WebhooksHandler::isSignatureValid($signature, ''));
    }
}
