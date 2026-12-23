<?PHP

require_once(__DIR__ . '/AbstractHandler.php');
require(__DIR__ . '/../API.php');

use app\Application;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

class SessionApiHandler extends AbstractHandler {

    private function checkEditable(Request $request, Application $app) {
        if (!$app->isEditable())
            throw new HttpForbiddenException($request, "Zgłoszenie {$app->id} nie może być edytowane");
    }

    private function checkOwnership(Request $request, Application $app) {
        if(!$app->isCurrentUserOwner())
            throw new HttpNotFoundException($request, "Nie posiadasz zgłoszenia o ID {$app->id}");
    }

    /** Admin: opis kontaktów (patron, konto w UD) dla rozszerzenia Gmaila. */
    public function contacts(Request $request, Response $response): Response {
        $emails = ((array)$request->getParsedBody())['emails'] ?? null;
        if (!is_array($emails) || count($emails) > 50) {
            throw new MissingParamException('emails', 'Podaj od 0 do 50 adresów');
        }
        $contacts = \contact\describe(array_filter($emails, 'is_string'));
        return $this->renderJson($response, ['contacts' => (object)$contacts]);
    }

    /**
     * Validates user session - BACKEND ONLY endpoint
     * Security measures:
     * 1. Requires X-API-Key header for authentication
     * 2. Session ID passed via X-Session-ID header (not in body)
     * 3. No CORS headers (SecureApiMiddleware)
     * 
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public function validateUser(Request $request, Response $response, $args): Response {
        $apiKey = $request->getHeaderLine('X-API-Key');
        if (empty($apiKey) || !hash_equals(BACKEND_API_KEY, $apiKey)) {
            throw new HttpForbiddenException($request, "Invalid or missing API key");
        }
        
        $sessionId = $request->getHeaderLine('X-Session-ID');
        if (empty($sessionId)) {
            throw new MissingParamException("X-Session-ID header");
        }
        
        $currentSessionId = session_id();
        
        session_write_close();

        // Starting and closing the other session writes it back (lazy_write
        // touches it with gc_maxlifetime): keep it on the long TTL, then give
        // the current request its own back. Session ini can only be changed
        // while no session is active, hence here and not later.
        $currentTtl = ini_get("session.gc_maxlifetime");
        ini_set("session.gc_maxlifetime", SESSION_TTL_LOGGED_IN);

        try {
            session_id($sessionId);
            session_start();
            
            $isValid = isset($_SESSION['user_id'])
                && isset($_SESSION['user_email'])
                && stripos($_SESSION['user_email'], '@') !== false;
            
            if ($isValid) {
                try {
                    $user = \user\get($_SESSION['user_email']);
                    $isRegistered = $user->isRegistered();
                } catch (Exception) {
                    $isRegistered = false;
                }
                $userData = [
                    'valid' => true,
                    'user_id' => $_SESSION['user_id'],
                    'user_email' => $_SESSION['user_email'],
                    'user_name' => $_SESSION['user_name'] ?? '',
                    'user_picture' => $_SESSION['user_picture'] ?? '',
                    'isRegistered' => $isRegistered
                ];
            } else {
                $userData = ['valid' => false];
            }
            
            session_write_close();

        } finally {
            if ($currentSessionId) {
                if (session_status() === PHP_SESSION_NONE)
                    ini_set("session.gc_maxlifetime", $currentTtl);
                session_id($currentSessionId);
                session_start();
            }
        }
        
        return $this->renderJson($response, $userData);
    }

    public function deleteImage(Request $request, Response $response, $args): Response {
        $appId = $args['appId'];
        $imageId = $args['image'];
        $application = \semaphore\withLock($appId, "deleteImage", function () use ($appId, $request, $imageId) {
            $application = \app\get($appId);
            $this->checkEditable($request, $application);
            $this->checkOwnership($request, $application);
            $application = removeApplicationImage($application, $imageId);
            return \app\save($application);
        });
        return $this->renderJson($response, $application);
    }

    public function image(Request $request, Response $response, $args): Response {
        $appId = $args['appId'];
        $up = imageUploadFromRequest($request); // shared with POST /api/rest/app/{id}/image
        $application = uploadImage($appId, $up['pictureType'], $up['bytes'], $up['dateTime'], $up['dtFromPicture'], $up['latLng'],
            function (Application $application) use ($request) {
                $this->checkEditable($request, $application);
                $this->checkOwnership($request, $application);
            }
        );

        \telemetry\log('report_edited', $appId, ['type' => 'image']);

        return $this->renderJson($response, $application);
    }

    public function setStatus(Request $request, Response $response, $args): Response {
        $appId = $args['appId'];
        $status = $args['status'];
        $user = $request->getAttribute('user');
        $application = setStatus($status, $appId, $user);
        return $this->renderJson($response, array(
            "status" => "OK",
            "patronite" => $application->patronite
        ));
    }
    public function setFields(Request $request, Response $response, array $args): Response
    {
        $appId = $args['appId'];
        [$isSent, $hasExternalId] = \semaphore\withLock($appId, "setFields", function () use ($appId, $request) {
            $application = \app\get($appId);
            $this->checkOwnership($request, $application);

            $fields = json_decode($request->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
            try {
                applyEditableFields($application, $fields);
            } catch (\InvalidArgumentException $e) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }

            $isSent = in_array($application->status, ['confirmed-waiting', 'confirmed-waitingE']);
            $hasExternalId = !empty($application->externalId);
            \app\save($application);
            return [$isSent, $hasExternalId];
        });

        \telemetry\log('report_edited', $appId, ['type' => 'fields']);

        return self::renderJson($response, [
            "suggestStatusChange" => $isSent && $hasExternalId
        ]);
    }

    public function sendApplication(Request $request, Response $response, $args): Response {
        $appId = $args['appId'];
        $user = $request->getAttribute('user');
        try {
            $application = sendApplication($appId, $user);
            \telemetry\log('report_sent', $appId);
        } catch (NotSendableException $e) {
            return $this->renderJson($response->withStatus(409), array(
                "error" => $e->getMessage()
            ));
        }
        return $this->renderJson($response, array(
            "status" => $application->status
        ));
    }

    /**
     * @SuppressWarnings(PHPMD.MissingImport)
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public function verifyToken(Request $request, Response $response): Response {
        $firebaseUser = $request->getAttribute('firebaseUser');

        // Session collision: the session contains a user_id belonging to a DIFFERENT user.
        // Do not reset when the session is empty (user_id not set) — that is a normal
        // first login. Do not reset when user_id matches either — that may be a
        // concurrent request from the same user (race condition).
        $sessionUserId = $_SESSION['user_id'] ?? null;
        if ($sessionUserId !== null && $sessionUserId !== $firebaseUser['user_id']) {
            // This is expected when users switch accounts without logging out.
            // The SessionMiddleware no longer resets sessions on /login.html if already logged in.
            log_info("Session user switch: " . logUserId($_SESSION['user_email'] ?? null) . " -> " . logUserId($firebaseUser['user_email']), true);
            resetSession();
        } elseif ($sessionUserId === null && session_status() === PHP_SESSION_ACTIVE) {
            // Login raises privileges: drop the anonymous session ID, which may have been
            // planted by someone else (fixation). Data stays. Google One Tap gets here from
            // any page, without the reset that /login.html does.
            session_regenerate_id(true);
        }

        $_SESSION['user_email'] = $firebaseUser['user_email'];
        $_SESSION['user_name'] = $firebaseUser['user_name'];
        $_SESSION['user_picture'] = $firebaseUser['user_picture'];
        $_SESSION['user_id'] = $firebaseUser['user_id'];

        \telemetry\log('user_login');

        // W1: klucz użytkownika z Firestore (web i appka) otwiera DEK konta; web dostaje go też w ciasteczku
        if (\userkey\enabled()) {
            $keyB64 = $request->getHeaderLine(\userkey\HEADER) ?: null;
            $key = \userkey\keyFromClient($keyB64);
            if ($key) {
                \userkey\unlock($firebaseUser['user_email'], $key, $firebaseUser['user_id']); // zły klucz → 403
                if ($keyB64 !== null) {
                    $response = $response->withAddedHeader('Set-Cookie', \userkey\cookieHeader($keyB64));
                }
            } elseif ($sessionUserId !== $firebaseUser['user_id']) {
                // logowanie bez klucza na inne konto: ciasteczko poprzedniego nie może zostać
                $response = $response->withAddedHeader('Set-Cookie', \userkey\cookieHeader(null));
            }
            $firebaseUser['keyRequired'] = !$key && \userkey\hasKey($firebaseUser['user_email']);
        }

        return $this->renderJson($response, $firebaseUser);
    }

    public function recydywa(Request $request, Response $response, $args): Response {
        $appId = $args['appId'];
        $application = \app\get($appId);
        $this->checkEditable($request, $application);
        $this->checkOwnership($request, $application);
        // plateId z adresu: użytkownik poprawił numer w formularzu, jeszcze przed zapisem
        $plateId = $request->getQueryParams()['plateId'] ?? $application->carInfo->plateId ?? null;
        if (!is_string($plateId)) {
            throw new \Exception("Brak numeru rejestracyjnego dla zgłoszenia $appId", 404);
        }
        $recydywa = \recydywa\getDetailed($plateId, $application);
        return $this->renderJson($response, $recydywa);
    }

    /**
     * Editor preview of what \vehicle_info\refresh will store for a plate:
     * make/model and the DMC warning, or {} when parkowanie.info has nothing.
     */
    public function vehicleInfo(Request $request, Response $response, $args): Response {
        $info = \vehicle_info\lookup($args['plateId']);
        return $this->renderJson($response, $info ?? new \stdClass());
    }

    public function Nominatim(Request $request, Response $response, $args) {
        extract($args);
        $result = \geo\reverseGeocode($lat, $lng);
        $response->getBody()->write(json_encode($result));
        return $response;
    }

    public function MapBox(Request $request, Response $response, $args) {
        extract($args);
        $result = \geo\MapBox($lat, $lng);
        $response->getBody()->write(json_encode($result));
        return $response;
    }

}
