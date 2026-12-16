<?PHP

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.CamelCaseVariableName)
 */
class HtmlMiddleware implements MiddlewareInterface {
    /**
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public static function getDefaultParameters(bool $isDialog=false, bool $isEmbed=false): array {
        $isLoggedIn = SessionMiddleware::isLoggedIn();

        $parameters = Array();
        $parameters['config'] = [
            'menu' => ''
        ];
        // ?embed = treść bez headera/menu/sidebara/stopki (WebView w aplikacji mobilnej); implikuje tryb dialog
        $parameters['embed'] = $isEmbed;
        $parameters['dialog'] = $isDialog || $isEmbed;

        $parameters['general'] = [
            'uri' => $_SERVER['REQUEST_URI'],
            'isLoggedIn' => $isLoggedIn,
            'hasApps' => false,
            'galleryCount' => 0,
            'isProd' => isProd(),
            'isStaging' => isStaging(),
            'matomoSiteId' => MATOMO_SITE_ID,
            // cookie ustawia js/lib/app-banner.js po kliknięciu banera
            'showAppBanner' => (isAndroid() || isIOS()) && !isset($_COOKIE['appBannerClicked']),
            'isIOS' => isIOS(),
        ];

        global $STATUSES;
        $parameters['statuses'] = $STATUSES;

        global $CATEGORIES;
        $parameters['categories'] = $CATEGORIES;

        global $CATEGORY_GROUPS;
        $parameters['categoryGroups'] = $CATEGORY_GROUPS;

        global $EXTENSIONS;
        $parameters['extensions'] = $EXTENSIONS;

        global $LEVELS;
        $parameters['levels'] = $LEVELS;

        global $BADGES;
        $parameters['badges'] = $BADGES;

        global $FOOTER_LINKS;
        $parameters['footerLinks'] = $FOOTER_LINKS;

        $parameters['email_status'] = EMAIL_STATUS;
        return $parameters;
    }

    public function process(Request $request, RequestHandler $handler): Response {
        log_debug(static::class . ": {$request->getUri()->getPath()}");
        $request = $request->withAttribute('content', 'html');
        $queryParams = $request->getQueryParams();

        $parameters = HtmlMiddleware::getDefaultParameters(
            isset($queryParams['dialog']),
            isset($queryParams['embed'])
        );

        $request = $request->withAttribute('parameters', $parameters);

        $response = $handler->handle($request);

        $allowedOrigin = getCorsOrigin($request);
        if ($allowedOrigin) {
            $response = $response
                ->withHeader('Access-Control-Allow-Origin', $allowedOrigin)
                ->withHeader('Access-Control-Allow-Headers', 'X-Requested-With, Content-Type, Accept, Origin, Authorization')
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST')
                ->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        if ($parameters['embed'])
            $response = $response->withHeader('X-Robots-Tag', 'noindex');

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }
}
