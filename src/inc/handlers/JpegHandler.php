<?PHP
require_once(__DIR__ . '/AbstractHandler.php');

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class JpegHandler extends AbstractHandler {

    private function decode(string $hash): string {
        return \crypto\decode($hash, CRYPTO_KEY, CRYPTO_IV);
    }

    /**
     * Szyfrogram linku (AES-CBC, bez MAC) można przerobić, więc odszyfrowana ścieżka to dane od klienta:
     * tylko obrazki z katalogów zdjęć, bez `..` i bez nieprzypisanych zdjęć z `wip` (jak w nginx).
     */
    public static function isSafePath(string $path): bool {
        return preg_match('#^(cdn|cdn2|cdn2stg)/[A-Za-z0-9_,./-]+\.(jpg|jpeg|png)(\?pixelate)?$#D', $path) === 1
            && !str_contains($path, '..')
            && !str_contains($path, '/wip/');
    }

    /**
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public function jpeg(Request $request, Response $response, $args): Response {
        try {
            $path = $this->decode($args['hash']);
        } catch (\crypto\DecodingException) {
            // Nieprawidłowy/stary/uszkodzony link do zdjęcia – to 404, nie błąd serwera.
            throw new \Slim\Exception\HttpNotFoundException($request);
        }
        if (!self::isSafePath($path)) {
            log_info("jpeg: odrzucona ścieżka zdjęcia z linku", true);
            throw new \Slim\Exception\HttpNotFoundException($request);
        }
        return AbstractHandler::renderJpeg($response, $path);
    }
}
