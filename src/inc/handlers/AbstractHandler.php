<?PHP

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as ResponseObject;
use Slim\Views\Twig;

abstract class AbstractHandler {
    public static function redirect(string $newLocation, int $status = 302): Response {
        log_debug(static::class . ":redirect ($status) to $newLocation");
        $response = new ResponseObject($status);
        $response = $response->withHeader('Location', $newLocation);
        return $response;
    }

    public static function renderJson(Response $response, object|array $object): Response {
        $response->getBody()->write(json_encode($object, JSON_INVALID_UTF8_SUBSTITUTE));
        return $response;
    }

    public static function renderPdf(Response $response, $path, $filename): Response {
        $response = $response->withHeader('Content-disposition', "attachment; filename=$filename");
        $response->getBody()->write(file_get_contents($path));
        return $response;
    }

    public static function renderJpeg(Response $response, $path): Response {
        log_debug("renderJpeg: $path");

        $pixelate  = strpos($path, '?pixelate') !== false;
        $cleanPath = str_replace('?pixelate', '', $path);

        // For contextImage thumbnails in S3 mode: lazy-generate gallery files and
        // permanently redirect to the CDN. The gallery filename IS the crypto hash
        // already embedded in this URL, so no extra encoding is needed.
        $cdnPrefix = \storage\cdnPrefix();
        if (\storage\isEnabled() && preg_match('#^' . preg_quote($cdnPrefix, '#') . '/\d+/([^,]+),co,t\.jpg$#', $cleanPath, $m)) {
            try {
                $app = \app\get($m[1]);
                if (!($app->contextImage->galleryReady ?? false)) {
                    $app->generateGalleryImages();
                    \app\markGalleryReady($app->id, $app->carInfo->plateId ?? null);
                }
                $galleryKey = \crypto\encode($path, CRYPTO_KEY, CRYPTO_IV);
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', '/' . $cdnPrefix . '/gallery/' . $galleryKey . '.jpg');
            } catch (\Exception $e) {
                log_error("Gallery lazy gen failed for {$m[1]}: " . $e->getMessage(), $e);
                // fall through to normal serve
            }
        }

        $response = $response
            ->withHeader('Content-disposition', "inline")
            ->withStatus(200);

        \storage\ensure_local($cleanPath);

        $fullImagePath = ROOT . $cleanPath;
        $image = $pixelate
            ? AbstractHandler::pixelate($fullImagePath)
            : file_get_contents($fullImagePath);

        \storage\release_local($cleanPath);

        $response->getBody()->write($image);
        return $response;
    }

    private static function pixelate(string $imagePath): string {
        $src = imagecreatefromjpeg($imagePath);
        imagefilter($src, IMG_FILTER_PIXELATE, 10, true);
        ob_start();
        imagejpeg($src);
        $stringdata = ob_get_contents();
        ob_end_clean();
        return $stringdata;
    }

    public static function renderCsv(Response $response, $content, $filename): Response {
        $response = $response->withHeader('Content-disposition', "inline; filename=$filename");
        $response->getBody()->write($content);
        return $response;
    }

    /**
     * Streams the XLSX file at $path (not loaded into memory). The file is
     * unlinked right away — the open handle keeps it readable until sent.
     */
    public static function renderXls(Response $response, string $path, string $filename): Response {
        $handle = fopen($path, 'rb');
        $size = filesize($path);
        unlink($path);
        return $response
            ->withHeader('Content-disposition', "attachment; filename=$filename")
            ->withHeader('Content-Length', (string)$size)
            ->withBody(new \Slim\Psr7\Stream($handle));
    }

    public static function renderDoc(Response $response, $content, $filename): Response {
        $response = $response->withHeader('Content-disposition', "attachment; filename=$filename");
        $response->getBody()->write($content);
        return $response;
    }

    /**
     * @SuppressWarnings(PHPMD.MissingImport)
     */
    public static function getParam(array $params, string $name, mixed $default=null) {
        $param = $params[$name] ?? $default;
        if (is_null($param)) {
            throw new MissingParamException($name);
        }
        return $param;
    }

    /**
     * Cel przekierowania z parametru `next`: tylko ścieżka w serwisie, inaczej `$default`. Odrzuca pełne adresy,
     * schematy, `//host`, ukośniki wsteczne i znaki sterujące (przeglądarka wycina je z adresu).
     */
    public static function localPath(array $params, string $default): string {
        $next = $params['next'] ?? null;
        $isLocal = is_string($next) && preg_match('#^/(?!/)[^\\\\\x00-\x1F\x7F]*$#D', $next);
        return $isLocal ? $next : $default;
    }
    

    /**
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public static function renderHtml(Request $request, Response $response, string $route, Array $extraParameters=[]): Response {
        $params = $request->getQueryParams();

        $parameters = $request->getAttribute('parameters');
        $parameters['HOST'] = HOST;
        $parameters['BASE_URL'] = BASE_URL;
        $parameters['CSS_HASH'] = CSS_HASH;
        $parameters['JS_HASH'] = JS_HASH;
        $parameters['mainClass'] = $route;
        $parameters['config']['menu'] = $route;
        $parameters['config']['isIOS'] = isIOS();

        $user = $request->getAttribute('user', null);

        $parameters['config']['sex'] = ($user)? $user->getSex(): SEXSTRINGS['?'];
        if($user) {
            $parameters['config']['userNumber'] = $user->getNumber();
            $parameters['general']['userName'] = $user->getFirstName();
            $parameters['general']['hasApps'] = $user->hasApps();
            // force update cache if ?update GET param is set
            $parameters['general']['stats'] = \user\stats(!isset($params['update']), $user);
            try { // widżet asystenta (_chat-widget) tylko dla patronów i byłych; awaria Patronite nie może wywrócić strony
                $parameters['general']['chatAvailable'] = \assistant\isAvailable($user);
            } catch (\Throwable $e) {
                log_error('chatAvailable: Patronite check failed', $e);
                $parameters['general']['chatAvailable'] = false;
            }
        }
        $view = Twig::fromRequest($request);
        return $view->render(
            $response,
            "$route.html.twig",
            array_merge_recursive($parameters, $extraParameters)
        );
    }
}