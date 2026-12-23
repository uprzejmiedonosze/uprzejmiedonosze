<?PHP

require_once __DIR__ . '/../../export/inc/handlers/AbstractHandler.php';
require_once __DIR__ . '/../../export/inc/middleware/SessionMiddleware.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use UprzejmieDonosze\Tests\DatabaseTestCase;

/** `/api/admin/contacts` oddaje dane dowolnego konta – pilnuje go tylko AdminMiddleware. */
class AdminMiddlewareTest extends DatabaseTestCase
{
    private const EMAIL = 'nie-admin@example.com';
    private array $sessionBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionBefore = $_SESSION ?? [];
        \user\resetCurrent();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore;
        \user\resetCurrent();
        parent::tearDown();
    }

    private function assertRejected(string $message): void
    {
        $handler = new class implements RequestHandlerInterface {
            public bool $called = false;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->called = true;
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://localhost/api/admin/contacts')
            ->withAttribute('content', 'json');
        try {
            (new \AdminMiddleware())->process($request, $handler);
            self::fail('oczekiwane 403');
        } catch (HttpForbiddenException $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertFalse($handler->called);
    }

    public function testAnonymousIsRejected(): void
    {
        $_SESSION = [];
        $this->assertRejected('User not logged in');
    }

    public function testRegisteredNonAdminIsRejected(): void
    {
        \store\set('users', self::EMAIL, json_encode(
            ['data' => ['email' => self::EMAIL, 'name' => 'Jan Test', 'address' => 'ul. Testowa 1', 'sex' => 'm']]
        ));
        $_SESSION = ['user_id' => 'uid', 'user_email' => self::EMAIL];
        $this->assertRejected('Brak uprawnień do tej strony');
    }
}
