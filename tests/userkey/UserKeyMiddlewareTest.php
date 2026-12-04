<?php

namespace UprzejmieDonosze\Tests\Userkey;

require_once __DIR__ . '/../../export/inc/API.php';
require_once __DIR__ . '/../../export/inc/middleware/TokenSessionMiddleware.php';
require_once __DIR__ . '/../../export/inc/handlers/AbstractHandler.php';
require_once __DIR__ . '/../../export/inc/middleware/UserKeyMiddleware.php';
require_once __DIR__ . '/../../export/inc/handlers/SessionApiHandler.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use UprzejmieDonosze\Tests\DatabaseTestCase;

/** W1: klucz w żądaniach REST (nagłówek), MCP (token) i web (ciasteczko). */
class UserKeyMiddlewareTest extends DatabaseTestCase
{
    private const EMAIL = 'w1-mw@example.com';
    private string|false $userKeysEnv;
    private string|false $appEnv;
    private string $userKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->userKeysEnv = getenv('USER_KEYS');
        $this->appEnv = getenv('APP_ENV');
        putenv('USER_KEYS=1');
        putenv('APP_ENV=prod'); // bez klucza deweloperskiego
        $this->userKey = random_bytes(32);
        \userkey\unlock(self::EMAIL, $this->userKey); // konto ma już klucz
        \userkey\Keyring::clear();
    }

    protected function tearDown(): void
    {
        foreach (['USER_KEYS' => $this->userKeysEnv, 'APP_ENV' => $this->appEnv] as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
        parent::tearDown();
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public bool $called = false;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->called = true;
                return new Response(200);
            }
        };
    }

    private function restRequest(array $headers = []): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/api/rest/user/')
            ->withAttribute('firebaseUser', ['user_id' => 'uid', 'user_email' => self::EMAIL]);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $request;
    }

    private function b64(string $key): string
    {
        return rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
    }

    public function testRestWithKeyUnlocks(): void
    {
        $handler = $this->handler();
        $response = (new \TokenSessionMiddleware())->process($this->restRequest(['X-UD-Key' => $this->b64($this->userKey)]), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull(\userkey\Keyring::get(self::EMAIL));
    }

    public function testOldAppWithoutKeyHeaderMustUpdate(): void
    {
        $handler = $this->handler();
        $response = (new \TokenSessionMiddleware())->process($this->restRequest(), $handler);

        self::assertSame(426, $response->getStatusCode());
        self::assertFalse($handler->called);
    }

    public function testNewAppWithoutUsableKeyGets403(): void
    {
        $response = (new \TokenSessionMiddleware())->process($this->restRequest(['X-UD-Key' => '']), $this->handler());
        self::assertSame(403, $response->getStatusCode());
        self::assertTrue(json_decode((string) $response->getBody(), true)['keyRequired']);
    }

    public function testWrongKeyIsRejected(): void
    {
        $handler = $this->handler();
        $response = (new \TokenSessionMiddleware())->process($this->restRequest(['X-UD-Key' => $this->b64(random_bytes(32))]), $handler);
        self::assertSame(403, $response->getStatusCode());
        self::assertTrue(json_decode((string) $response->getBody(), true)['keyRequired']);
        self::assertFalse($handler->called);
        self::assertNull(\userkey\Keyring::get(self::EMAIL));
    }

    public function testLegacyMcpConnectionMustReconnect(): void
    {
        $response = (new \TokenSessionMiddleware())->process($this->restRequest()->withAttribute('mcpScopes', ['reports:read']), $this->handler());
        self::assertSame(401, $response->getStatusCode());
    }

    public function testWebSessionWithoutCookieGoesToRekey(): void
    {
        $_SESSION['user_email'] = self::EMAIL;
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/app/list?status=all')
            ->withHeader('Accept', 'text/html');

        $response = (new \UserKeyMiddleware())->process($request, $this->handler());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/login-ok.html?next=' . urlencode('/app/list?status=all'), $response->getHeaderLine('Location'));
    }

    public function testWebSessionWithCookieUnlocks(): void
    {
        $_SESSION['user_email'] = self::EMAIL;
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/app/list')
            ->withCookieParams([\userkey\cookieName() => $this->b64($this->userKey)]);

        $response = (new \UserKeyMiddleware())->process($request, $this->handler());

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull(\userkey\Keyring::get(self::EMAIL));
    }

    public function testCookieOfAnotherAccountDoesNotCreateAKey(): void
    {
        $email = 'w1-mw-other@example.com'; // konto bez klucza, w przeglądarce ciasteczko poprzedniego konta
        $_SESSION['user_email'] = $email;
        $_SESSION['user_id'] = 'uid-other';
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/app/list')
            ->withCookieParams([\userkey\cookieName() => $this->b64($this->userKey)]);

        $response = (new \UserKeyMiddleware())->process($request, $this->handler());

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
        self::assertNull(\userkey\row($email));
        \userkey\unlock($email, random_bytes(32)); // własny klucz konta nadal działa
        self::assertNotNull(\userkey\Keyring::get($email));
    }

    public function testLoginWithoutKeyClearsTheCookieOfThePreviousAccount(): void
    {
        $login = function (string $uid): ResponseInterface {
            $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://localhost/api/verify-token')
                ->withAttribute('firebaseUser', ['user_id' => $uid, 'user_email' => 'w1-mw-other@example.com',
                    'user_name' => 'Test', 'user_picture' => '']);
            return (new \SessionApiHandler())->verifyToken($request, new Response());
        };
        unset($_SESSION['user_id']);

        self::assertStringContainsString('Max-Age=0', $login('uid-other')->getHeaderLine('Set-Cookie'));
        self::assertSame('', $login('uid-other')->getHeaderLine('Set-Cookie'), 'to samo konto: ciasteczko zostaje');
    }

    public function testCurrentUserLoadedBeforeTheKeyIsReloadedAfterUnlock(): void
    {
        $_SESSION['user_email'] = self::EMAIL;
        \userkey\unlock(self::EMAIL, $this->userKey);
        $user = new \user\User();
        $user->data->email = self::EMAIL;
        $user->data->name = 'Anna Nowak';
        $user->data->address = 'Rynek 1, Kraków';
        \user\save($user);
        \userkey\Keyring::clear();

        // jak przy dołączaniu UserStore.php: current() bez klucza → pusty użytkownik w pamięci podręcznej
        \user\resetCurrent();
        self::assertSame('', \user\current()->data->name ?? '');

        $seen = null;
        $handler = new class($seen) implements RequestHandlerInterface {
            public function __construct(public mixed &$seen) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen = \user\current()->data->name;
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/app/account')
            ->withCookieParams([\userkey\cookieName() => $this->b64($this->userKey)]);

        (new \UserKeyMiddleware())->process($request, $handler);

        self::assertSame('Anna Nowak', $seen);
    }

    public function testLoginPagesAreExempt(): void
    {
        $_SESSION['user_email'] = self::EMAIL;
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/login-ok.html')
            ->withHeader('Accept', 'text/html');
        self::assertSame(200, (new \UserKeyMiddleware())->process($request, $this->handler())->getStatusCode());
    }
}
