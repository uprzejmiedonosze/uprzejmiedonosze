<?PHP

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response as ResponseObject;

/**
 * Web: odblokowuje klucz danych zalogowanego użytkownika z ciasteczka \userkey\cookieName() (K_u z Firestore,
 * ustawiane przez /api/verify-token). Gdy konto ma już klucz, a ciasteczka brak (np. sesja sprzed W1), przekierowuje
 * na /login-ok.html, które pobiera klucz z sesji Firebase w przeglądarce i wraca pod ten sam adres.
 * REST i MCP robią to samo w TokenSessionMiddleware.
 *
 * @SuppressWarnings(PHPMD.Superglobals)
 */
class UserKeyMiddleware implements MiddlewareInterface {
    /** Strony logowania/wylogowania i zasoby bez danych konta. */
    private const EXEMPT = ['/login.html', '/login-ok.html', '/logout.html', '/api/verify-token', '/img-',
        '/webhooks/', '/stats/', '/api/passkey/login-', '/konto-usuniete.html', '/oauth/token', '/oauth/register',
        '/oauth/revoke', '/.well-known/', '/mcp'];

    public function process(Request $request, RequestHandler $handler): Response {
        $email = $_SESSION['user_email'] ?? null;
        if (!\userkey\enabled() || !$email || !str_contains($email, '@')) {
            return $handler->handle($request);
        }

        $clearCookie = false;
        $cookie = $request->getCookieParams()[\userkey\cookieName()] ?? null;
        $key = \userkey\keyFromClient($cookie);
        if ($key && !\isDev() && !\userkey\hasKey($email)) {
            // Ciasteczko może pochodzić z sesji innego konta: samo nie zakłada klucza. Robi to verify-token (klucz z Firestore).
            $key = null;
            $clearCookie = true;
        }
        if ($key) {
            try {
                \userkey\unlock($email, $key, $_SESSION['user_id'] ?? null);
                \user\resetCurrent();
            } catch (\userkey\InvalidKeyException) {
                $key = null;
                $clearCookie = $cookie !== null;
            }
        }

        if (!$key && \userkey\hasKey($email) && !self::isExempt($request->getUri()->getPath())) {
            return self::keyRequired($request);
        }

        $response = $handler->handle($request);
        return $clearCookie ? $response->withAddedHeader('Set-Cookie', \userkey\cookieHeader(null)) : $response;
    }

    private static function isExempt(string $path): bool {
        foreach (self::EXEMPT as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function keyRequired(Request $request): Response {
        $uri = $request->getUri();
        $wantsHtml = $request->getMethod() === 'GET' && str_contains($request->getHeaderLine('Accept'), 'text/html');
        if ($wantsHtml) {
            $next = urlencode($uri->getPath() . ($uri->getQuery() ? '?' . $uri->getQuery() : ''));
            return (new ResponseObject(302))->withHeader('Location', "/login-ok.html?next=$next");
        }
        $response = new ResponseObject(401);
        $response->getBody()->write(json_encode(
            ['error' => (new \userkey\KeyRequiredException())->getMessage(), 'status' => 401, 'keyRequired' => true],
            JSON_UNESCAPED_UNICODE
        ));
        return $response->withHeader('Content-Type', 'application/json; charset=UTF-8');
    }
}
