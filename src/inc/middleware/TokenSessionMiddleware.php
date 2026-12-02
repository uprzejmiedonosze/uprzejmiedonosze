<?PHP

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Bridges the Firebase UID from the verified token into $_SESSION so the
 * crypto layer can decrypt per-user data. User and Application records are
 * encrypted with the owner's Firebase user_id (see User::decode /
 * Application::decode), which the session login flow puts in
 * $_SESSION['user_id'] (SessionApiHandler). Every token-authenticated,
 * sessionless path (REST, MCP) must do the same before UserMiddleware reads
 * the user, otherwise encode() falls into its "no user_id" plaintext branch
 * and decode() throws on any row that was encrypted via the web session.
 *
 * Add this BETWEEN AuthMiddleware and UserMiddleware, i.e. later in the
 * ->add() chain than UserMiddleware but earlier than AuthMiddleware, since
 * Slim runs the last-added middleware first:
 *   ->add(new UserMiddleware(...))
 *   ->add(new TokenSessionMiddleware())
 *   ->add(new AuthMiddleware());
 *
 * Klucz danych (W1): appka niesie K_u w nagłówku X-UD-Key, MCP – DEK z tokenu (McpAuthMiddleware już go
 * odblokował). Konto z kluczem bez klucza w żądaniu: stara appka → 426 (aktualizacja), połączenie MCP sprzed
 * W1 → 401 (połącz ponownie).
 *
 * @SuppressWarnings(PHPMD.Superglobals)
 */
class TokenSessionMiddleware implements MiddlewareInterface {
    public function process(Request $request, RequestHandler $handler): Response {
        $firebaseUser = $request->getAttribute('firebaseUser');
        if ($firebaseUser) {
            if (!isset($_SESSION)) {
                $_SESSION = [];
            }
            $_SESSION['user_id'] = $firebaseUser['user_id'] ?? null;
            $_SESSION['user_email'] = $firebaseUser['user_email'] ?? null;
            $denied = self::unlockKey($request, $_SESSION['user_email']);
            if ($denied) {
                return $denied;
            }
        }
        return $handler->handle($request);
    }

    private static function unlockKey(Request $request, ?string $email): ?Response {
        if (!$email || !\userkey\enabled() || \userkey\Keyring::get($email)) {
            return null;
        }
        $presented = $request->hasHeader(\userkey\HEADER);
        $key = \userkey\keyFromClient($request->getHeaderLine(\userkey\HEADER) ?: null);
        if ($key) {
            // MCP nie kolejkuje migracji (DEK z tokenu); appka tak – także bez ponownego logowania po aktualizacji
            $uid = $request->getAttribute('mcpScopes') === null ? ($_SESSION['user_id'] ?? null) : null;
            try {
                \userkey\unlock($email, $key, $uid);
            } catch (\userkey\InvalidKeyException $e) {
                return self::error(403, $e->getMessage(), ['keyRequired' => true]); // appka pobierze klucz od nowa
            }
            \user\resetCurrent();
            return null;
        }
        if (!\userkey\hasKey($email)) {
            return null; // konto bez klucza: v1 jak dotąd
        }
        if ($request->getAttribute('mcpScopes') !== null) {
            return self::error(401, 'To połączenie MCP pochodzi sprzed zmiany szyfrowania danych – połącz aplikację z Uprzejmie Donoszę ponownie.');
        }
        if (!$presented) {
            return clientUpgradeResponse($request, \vision\VISION_SCHEMA); // appka sprzed W1
        }
        return self::error(403, (new \userkey\InvalidKeyException())->getMessage(), ['keyRequired' => true]);
    }

    private static function error(int $status, string $message, array $extra = []): Response {
        $response = new \Slim\Psr7\Response($status);
        $response->getBody()->write(json_encode(['error' => $message, 'status' => $status] + $extra, JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=UTF-8');
    }
}
