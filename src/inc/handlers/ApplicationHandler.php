<?PHP

require_once(__DIR__ . '/AbstractHandler.php');

use app\Application;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;

/**
 * @SuppressWarnings(PHPMD.StaticAccess)
 */
class ApplicationHandler extends AbstractHandler {
    public function start(Request $request, Response $response): Response {
        return AbstractHandler::renderHtml($request, $response, 'start', [
            'latestTermUpdate' => LATEST_TERMS_UPDATE
        ]);
    }

    /**
     * @SuppressWarnings(PHPMD.MissingImport)
     * @SuppressWarnings(PHPMD.Superglobals)
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     * @SuppressWarnings(ShortVariable)
     * @TODO
     */
    public function newApplication(Request $request, Response $response): Response {
        $params = $request->getQueryParams();
        if (isset($params['cleanup'])) {
            unset($_SESSION['newAppId']);
            return $this->redirect('/app/new');
        }

        $user = $request->getAttribute('user');

        // komunikat walidacji serwera z /app/confirm lub /app/done – jednorazowy
        $formError = $_SESSION['newAppError'] ?? null;
        unset($_SESSION['newAppError']);

        if (isset($params['TermsConfirmation'])) {
            $user->confirmTerms();
            \user\save($user);
        }

        if (!$user->checkTermsConfirmation()) {
            return $this->redirect('/app/start');
        }

        if (isset($params['edit'])) {
            $application = \app\get($params['edit']);
            if (!$application->isEditable()) {
                throw new Exception("Nie mogę pozwolić na edycję zgłoszenia w statusie " . $application->getStatus()->name, 403);
            }

            if (!$application->isAppOwner($user)) {
                throw new Exception("Próba edycji cudzego zgłoszenia. Nieładnie!");
            }

            $_SESSION['newAppId'] = $application->id;
            $edit = true;
        } elseif (isset($_SESSION['newAppId'])) { // edit mode
            try {
                $application = \app\get($_SESSION['newAppId']);
                $edit = isset($application->carImage)
                     || isset($application->contextImage)
                     || isset($application->thirdImage);
                $application->updateUserData($user);
                if (!$edit) {
                    unset($application);
                } elseif (!$application->isEditable()) {
                    unset($application);
                }
            } catch (Exception $e) {
                unset($application);
            }
        }

        if (!isset($application)) { // new application mode
            $application = Application::withUser($user);
            \app\save($application);
            $_SESSION['newAppId'] = $application->id;
            $edit = false;
            \telemetry\log('report_started', $application->id);
        }


        $dt = (new DateTime($application->date))->format(DT_FORMAT_SHORT);

        $now = new DateTime();
        $dtMax = $now->format(DT_FORMAT_SHORT);
        $dtMin = $now->modify("-10 months")->format(DT_FORMAT_SHORT);

        // edit app older than 1y
        if ($dtMin > $dt) $dtMin = $dt;

        return AbstractHandler::renderHtml($request, $response, 'nowe-zgloszenie', [
            'config' => [
                'edit' => $edit,
                'lastLocation' => $user->getLastLocation()
            ],
            'app' => $application,
            'formError' => $formError,
            'dtMin' => $dtMin,
            'dt' => $edit ? $dt : '',
            'dtMax' => $dtMax,
            'isAndroid' => isAndroid()
        ]);
    }

    /**
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public function confirm(Request $request, Response $response): Response {
        $params = (array)$request->getParsedBody();

        $appId = $this->getParam($params, 'applicationId', -1);
        if ($appId == -1) {
            return $this->redirect('/app/new');
        }

        $plateId = $this->getParam($params, 'plateId');

        $dtFromPicture = $this->getParam($params, 'dtFromPicture') == 1; // 1|0 - was date and time extracted from picture?
        $datetime = $this->getParam($params, 'datetime'); // "2018-02-02T19:48:10"
        $comment = $this->getParam($params, 'comment', '');
        $category = (int) $this->getParam($params, 'category');
        $witness = isset($params['witness']);
        $extensions = $this->getParam($params, 'extensions', []); // "6,7", "6", "", missing
        $extensions = array_filter($extensions);

        // optional: ad hoc SM/Policja choice for this application; null means "use account default"
        $stopAgresji = $params['stopAgresji'] ?? null;
        if ($stopAgresji !== null) {
            $stopAgresji = $stopAgresji === 'SA';
        }

        $fullAddress = json_decode($this->getParam($params, 'address'));
        $fullAddress->addressGPS = $fullAddress->address;
        $fullAddress->address = $this->getParam($params, 'lokalizacja');

        $user = $request->getAttribute('user');

        $application = \semaphore\withLock($appId, "confirm", function () use (
            $appId, $request, $datetime, $dtFromPicture, $category, $fullAddress,
            $plateId, $comment, $witness, $extensions, $user, $stopAgresji
        ) {
            $application = \app\get($appId);
            global $STATUSES;
            $status = $STATUSES[$application->status];
            if (!$status->editable) {
                log_info("Ponowny POST na /app/confirm dla zgłoszenia {$application->number} w statusie {$status->name}");
                return $this->redirect("/app/$appId");
            }
            try {
                return updateApplication(
                    $application,
                    $datetime,
                    $dtFromPicture,
                    $category,
                    $fullAddress,
                    $plateId,
                    $comment,
                    $witness,
                    $extensions,
                    $user,
                    $stopAgresji,
                );
            } catch (ForbiddenException $e) {
                throw new HttpForbiddenException($request, $e->getMessage(), $e);
            } catch (ValidationException $e) {
                log_info("Walidacja przy /app/confirm dla zgłoszenia $appId: {$e->getMessage()}");
                $_SESSION['newAppError'] = $e->getMessage(); // pokazywany raz w formularzu (newApplication)
                return $this->redirect('/app/new');
            } catch (NotSendableException $e) {
                log_info("Brak wymaganych zdjęć przy /app/confirm dla zgłoszenia $appId, cofam na /app/new");
                return $this->redirect('/app/new');
            } catch (Exception $e) {
                return $this->redirect('/app/list');
            }
        });

        if ($application instanceof Response) {
            return $application;
        }

        return AbstractHandler::renderHtml($request, $response, 'potwierdz', [
            'config' => [
                'confirmationScreen' => true
            ],
            'app' => $application,
            'vehicleBox' => (isset($application->carInfo->vehicleBox->x)) ? $application->carInfo->vehicleBox : false,
            'user' => $user
        ]);
    }

    /**
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public function finish(Request $request, Response $response): Response {
        $params = (array)$request->getParsedBody();

        $appId = $this->getParam($params, 'applicationId', -1);

        if (!isset($_SESSION['newAppId']) || $appId == -1) {
            return $this->redirect('/app/list');
        }

        unset($_SESSION['newAppId']);
        $user = $request->getAttribute('user');

        try {
            $result = finishApplication($appId, $user); // shared with POST /api/rest/app/{id}/finish
        } catch (ValidationException $e) {
            // np. zdjęcie usunięte w innej karcie między /app/confirm a /app/done – wracamy do formularza tego zgłoszenia
            log_info("Walidacja przy /app/done dla zgłoszenia $appId: {$e->getMessage()}");
            $_SESSION['newAppId'] = $appId;
            $_SESSION['newAppError'] = $e->getMessage();
            return $this->redirect('/app/new');
        }
        $application = $result['application'];
        if (!$result['changed']) {
            log_info("Ponowny POST na /app/done dla zgłoszenia {$application->number} w statusie {$application->getStatus()->name}");
            return $this->redirect("/app/$appId");
        }
        $edited = $result['edited'];

        return AbstractHandler::renderHtml($request, $response, 'dziekujemy', [
            'app' => $application,
            'appsCount' => $user->appsCount,
            'edited' => $edited,
            'isPatron' => $user->isPatron()

        ]);
    }

    public function myApps(Request $request, Response $response): Response {
        $user = $request->getAttribute('user');
        return AbstractHandler::renderHtml($request, $response, 'moje-zgloszenia',
            self::appsPage($user, $request->getQueryParams()) + [
                'appActionButtons' => true,
                'isAdmin'  => $user->isAdmin(),
            ]);
    }

    /**
     * One page of the user's reports for the list templates. Fetches one
     * extra row to tell whether a "Pokaż więcej" button is needed.
     */
    private static function appsPage(\user\User $user, array $params): array {
        // the web list hides archived reports unless their filter is picked
        $query = \user\appsQueryFromParams($params + ['status' => 'active']);
        $apps = \user\apps($user, $query['status'], $query['search'], $query['limit'] + 1, $query['offset']);
        $hasMore = count($apps) > $query['limit'];
        return [
            'applications' => array_slice($apps, 0, $query['limit']),
            'hasMore' => $hasMore,
            'offset' => $query['offset'],
            'nextOffset' => $query['offset'] + $query['limit'],
            'query' => $query['search'],
            'statusFilter' => $query['status'],
        ];
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function applicationPdf(Request $request, Response $response, $args): Response {
        $user = $request->getAttribute('user');
        $appId = $args['appId'];
        $application = \app\get($appId);

        if (!$application->isAppOwner($user))
            return $this->redirect("/app/" . rawurlencode($appId)); // nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect

        [$path, $filename] = \app\toPdf($application);
        return AbstractHandler::renderPdf($response, $path, $filename);
    }

    public function myAppsPartial(Request $request, Response $response): Response {
        $user = $request->getAttribute('user');
        return AbstractHandler::renderHtml($request, $response, 'my-apps-partial',
            self::appsPage($user, $request->getQueryParams()) + [
                'appActionButtons' => true,
            ]);
    }

    public function shipment(Request $request, Response $response): Response {
        return $this->redirect('/app/list?update&status=sendable');
    }

    public function askForStatus(Request $request, Response $response) {
        $sent = \app\sent(31);
        $user = $request->getAttribute('user');

        return AbstractHandler::renderHtml($request, $response, 'zapytaj-o-status', [
            'applications' => $sent,
            'user' => $user
        ]);
    }

    public function applicationShortHtml(Request $request, Response $response, $args) {
        $appId = $args['appId'];
        $application = \app\get($appId);
        $user = $request->getAttribute('user');

        return AbstractHandler::renderHtml($request, $response, '_application-short-details', [
            'appActionButtons' => $application->isAppOwner($user),
            'app' => $application
        ]);
    }

}
