<?PHP

require_once(__DIR__ . '/AbstractHandler.php');
require_once(__DIR__ . '/../converters/index.php');

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use recydywa\Recydywa;
use Slim\Exception\HttpNotFoundException;

/**
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class StaticPagesHandler extends AbstractHandler {

    function root(Request $request, Response $response): Response {
        \telemetry\log('visitor_entry');

        $mainPageStats = \global_stats\mainPage();
        return AbstractHandler::renderHtml($request, $response, 'index', [
            'config' => [
                'stats' => $mainPageStats
            ]
        ]);
    }

    function app(Request $request, Response $response): Response {
        $mainPageStats = \global_stats\mainPage();
        return AbstractHandler::renderHtml($request, $response, 'app', [
            'config' => [
                'stats' => $mainPageStats
            ]
        ]);
    }

    function rules(Request $request, Response $response): Response {
        return AbstractHandler::renderHtml($request, $response, 'regulamin', [
            'latestTermUpdate' => LATEST_TERMS_UPDATE
        ]);
    }

    function faq(Request $request, Response $response) {
        return WikiHandler::renderWithWiki($request, $response, 'faq');
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    function hearing(Request $request, Response $response) {
        return WikiHandler::renderWithWiki($request, $response, 'przesluchanie', [
            'SMHints' => \wiki\smHints()
        ]);
    }

    function gallery(Request $request, Response $response) {
        return AbstractHandler::renderHtml($request, $response, 'galeria', [
            'appActionButtons' => false
        ]);
    }

    public function applicationRedirect(Request $request) {
        $params = $request->getQueryParams();
        $appId = $this->getParam($params, 'id');
        return AbstractHandler::redirect("/app/$appId", 301);
    }

    public function applicationHtml(Request $request, Response $response, $args) {
        $appId = $args['appId'];
        $application = \app\get($appId);
    
        $user = $request->getAttribute('user');

        // og:image jak w galerii tablicy (getSafeImageUrl, reguły pikselizacji i twarzy), nie surowa miniatura.
        // Kopia, bo isAppOwner/showImage ustawione na $application zmieniłyby to, co widzi szablon.
        $ogApp = clone $application;
        $ogApp->isAppOwner = false;
        $ogApp->showImage = $ogApp->canImageBeShown(whoIsWathing: null);
        $ogImage = isset($application->contextImage->thumb) ? $ogApp->getSafeImageUrl() : null;

        return AbstractHandler::renderHtml($request, $response, "zgloszenie", [
            'title' => "Zgłoszenie {$application->getNumber()} z dnia {$application->getDate()}",
            'shortTitle' => "Zgłoszenie {$application->getNumber()}",
            'image' => $ogImage,
            'description' => "Samochód o nr. rejestracyjnym {$application->carInfo->plateId}. " .
                $application->getCategory()->getInformal(),
            'app' => $application,
            'config' => [
                'isAppOwner' => $application->isAppOwner($user),
                'isAdmin' => $user?->isAdmin() ?? false
            ]
        ]);
    }

    public function publicInfo(Request $request, Response $response) {
        $email = '<i>[xxx@xxx.pl]</i>';
        $msisdn = '<i>[XXX XXX XXX]</i>';
        $name = '<i>[Imię Nazwisko]</i>';

        if ($request->getAttribute('isRegistered')) {
            $user = $request->getAttribute('user');
            if (!empty($user->data->msisdn))
                $msisdn = $user->data->msisdn;
            $email = $user->data->email;
            $name = $user->data->name;
        }

        return AbstractHandler::renderHtml($request, $response, 'dostep-do-informacji-publicznej', [
            'callDate' => date('j.m.Y', strtotime('-6 hour')),
            'callTime' => date('H:i', strtotime('-6 hour')),
            'checkTime' => date('H:00', strtotime('-2 hour')),
            'msisdn' => $msisdn,
            'email' => $email,
            'name' => $name
        ]);
    }

    public function login(Request $request, Response $response) {
        $params = $request->getQueryParams();
        $next = self::localPath($params, '/');
        $error = $this->getParam($params, 'error', '');
        
        return AbstractHandler::renderHtml($request, $response, 'login', [
            'config' => [
                'signInSuccessUrl' => $next,
                'logout' => false,
                'error' => $error
            ]
        ]);
    }

    public function loginOK(Request $request, Response $response): Response {
        $params = $request->getQueryParams();
        $next = self::localPath($params, '/app/start');
        
        return AbstractHandler::renderHtml($request, $response, 'login-ok', [
            'config' => [
                'signInSuccessUrl' => $next
            ]
        ]);
    }

    /**
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public function logout(Request $request, Response $response) {
        \telemetry\log('user_logout');
        unset($_SESSION['token']);
        unset($_SESSION['user_id']);
        unset($_SESSION['user_email']);
        $response = $response->withAddedHeader('Set-Cookie', \userkey\cookieHeader(null));
        return AbstractHandler::renderHtml($request, $response, 'login', [
            'config' => [
                'logout' => true
            ]
        ]);
    }

    public function accountDeleted(Request $request, Response $response): Response {
        return AbstractHandler::renderHtml($request, $response, 'konto-usuniete');
    }

    public function carStatsPartial(Request $request, Response $response, $args) {
        $request = $request->withAttribute('partial', true);
        return $this->carStats($request, $response, $args);
    }

    public function carStatsFull(Request $request, Response $response, $args) {
        $request = $request->withAttribute('partial', false);
        return $this->carStats($request, $response, $args);
    }

    private function carStats(Request $request, Response $response, $args) {
        $user = $request->getAttribute('user');
        $partial = $request->getAttribute('partial');
        
        $plateId = $args['plateId'];
        $apps = \app\byPlate($plateId);

        $image = null;
        $imagesCount = 0;

        $recydywa = Recydywa::withApps($apps);

        if ($recydywa->appsCnt < 2) {
            // the popup is offered by the persisted counter: drop one that overstates, it gets recounted
            if ($partial)
                \recydywa\delete($plateId);
            throw new HttpNotFoundException($request);
        }

        if ($recydywa->usersCnt < 2 && !$partial)
            throw new HttpNotFoundException($request);

        foreach($apps as $app) {
            $app->isAppOwner = $app->isAppOwner($user);
            $app->showImage = $app->canImageBeShown(whoIsWathing:$user);

            if($app->showImage) {
                $imagesCount++;
                // og:image: zdjęcie z galerii (zaszyfrowana ścieżka), nigdy surowa miniatura.
                if (!$image && ($app->faces->count ?? 0) == 0) $image = $app->getSafeImageUrl();
            }
        }

        return AbstractHandler::renderHtml($request, $response, "carStats", [
            'title' => "Tablica rejestracyjna {$plateId}",
            'shortTitle' => "Tablica $plateId",
            'image' => $image,
            'description' => "Samochód o nr. rejestracyjnym {$plateId}",
            'apps' => $apps,
            'recydywa' => $recydywa,
            'plateId' => $plateId,
            'partial' => $partial,
            'allImagesVisible' => count($apps) == $imagesCount,
            'userAllowedSharing' => $user ? $user->shareRecydywa() : true
        ]);
    }

    public function top100(Request $request, Response $response) {
        $user = $request->getAttribute('user');
        $top100 = \recydywa\top100($user);

        return AbstractHandler::renderHtml($request, $response, "top100", [
            'title' => "Pato-liderzy parkowania",
            //'image' => $image,
            'description' => "Pato-liderzy parkowania",
            'userAllowedSharing' => $user ? $user->shareRecydywa() : true,
            'top100' => $top100
        ]);
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function trafficAdvice(Request $request, Response $response) {
        return $this->renderJson($response, json_decode('[{
            "user_agent": "prefetch-proxy",
            "google_prefetch_proxy_eap": {
              "fraction": 1.0 
            }
        }]'));
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function assetlinks(Request $request, Response $response) {
        return $this->renderJson($response, json_decode('[]'));
    }

    public function misja(Request $request, Response $response) {
        return $this->default($request, $response, ['route' => 'patronite']);
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public function default(Request $request, Response $response, $args) {
        $ROUTES = [
            '404',
            'aplikacja',
            'bezpieczenstwo',
            'changelog',
            'jak-zglosic-nielegalne-parkowanie',
            'jak-zlozyc-wniosek-o-slupki',
            'kontakt',
            'maintenance',
            'mandat',
            'polityka-prywatnosci',
            'projekt',
            'robtodobrze',
            'statystyki',
            'wniosek-odpowiedz1',
            'wniosek-rpo',
            'patronite',
            'naklejki-robisz-to-zle',
            'czesto-popelniane-bledy',
            'zenfeed',
            'zrodla'
        ];
        $route = $args['route'];

        if (!in_array($route, $ROUTES)) {
            throw new HttpNotFoundException($request);
        }
    
        try {
            return WikiHandler::renderWithWiki($request, $response, $route, [
                'userKeys' => \userkey\enabled(), // bezpieczenstwo: opis szyfrowania v2 dopiero po włączeniu kluczy
            ]);
        } catch (\Twig\Error\LoaderError $error) {
            return AbstractHandler::renderHtml($request, $response, "404");
        }
    }
}
