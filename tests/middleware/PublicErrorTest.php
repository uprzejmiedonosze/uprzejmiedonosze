<?php

namespace UprzejmieDonosze\Tests;

use PHPUnit\Framework\TestCase;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpException;
use Slim\Exception\HttpInternalServerErrorException;
use Slim\Psr7\Factory\ServerRequestFactory;

require_once __DIR__ . '/../../export/inc/middleware/SessionMiddleware.php';
require_once __DIR__ . '/../../export/inc/middleware/JsonErrorRenderer.php';
require_once __DIR__ . '/../../export/inc/middleware/HtmlMiddleware.php';
require_once __DIR__ . '/../../export/inc/middleware/HtmlErrorRenderer.php';
restore_exception_handler(); // HtmlErrorRenderer installs its own on load

class PublicErrorTest extends TestCase {
    private const SECRET = 'SQLSTATE[HY000]: /var/www/secret.sqlite';
    private string|false $appEnv;

    protected function setUp(): void {
        $this->appEnv = getenv('APP_ENV');
        putenv('APP_ENV=prod');
    }

    protected function tearDown(): void {
        putenv($this->appEnv === false ? 'APP_ENV' : "APP_ENV={$this->appEnv}");
    }

    private function request() {
        return (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/api/app/x');
    }

    /** the way getCustomErrorHandler() wraps a non-HTTP exception */
    private function wrapped(\Throwable $e, int $status): HttpException {
        return new HttpException($this->request(), $e->getMessage(), $status, $e);
    }

    private function json(\Throwable $e): array {
        return json_decode(\exceptionToErrorJson($e), true);
    }

    public function testHidesUncodedExceptionInErrorAndReason(): void {
        $json = \exceptionToErrorJson($this->wrapped(new \Exception(self::SECRET), 500));
        $this->assertStringNotContainsString('SQLSTATE', $json);
    }

    public function testHidesUncodedExceptionPassedThroughHandler500(): void {
        $e = new \Exception(self::SECRET);
        $json = \exceptionToErrorJson(new HttpInternalServerErrorException($this->request(), $e->getMessage(), $e));
        $this->assertStringNotContainsString('SQLSTATE', $json);
    }

    public function testHidesPreviousOfDeliberateException(): void {
        $json = $this->json(new HttpException($this->request(), 'Nie udało się', 502, new \Exception(self::SECRET)));
        $this->assertSame('Nie udało się', $json['error']);
        $this->assertArrayNotHasKey('reason', $json);
    }

    public function testHidesMailTransportErrorWithSmtpCode(): void {
        $e = new \Symfony\Component\Mailer\Exception\TransportException(self::SECRET, 535);
        $this->assertStringNotContainsString('SQLSTATE', \exceptionToErrorJson($this->wrapped($e, 535)));
    }

    public function testKeepsCodedMessages(): void {
        $e = new \Exception('Nie udało się zapisać zdjęcia', 500);
        $this->assertSame($e->getMessage(), $this->json($this->wrapped($e, 500))['error']);
    }

    public function testKeepsDeliberate4xxOfUncodedException(): void {
        $e = new \InvalidArgumentException('Pole musi być tekstem');
        $json = $this->json(new HttpBadRequestException($this->request(), $e->getMessage(), $e));
        $this->assertSame($e->getMessage(), $json['error']);
    }

    public function testHtmlErrorPageHidesUncodedException(): void {
        $server = $_SERVER;
        $_SERVER['REQUEST_URI'] = '/app/x';
        // menu templates trigger a Twig deprecation that the test error handler would turn into an exception
        set_error_handler(fn () => true, E_USER_DEPRECATED | E_DEPRECATED);
        $html = \exceptionToErrorHtml(new \Exception(self::SECRET));
        restore_error_handler();
        $_SERVER = $server;
        $this->assertStringNotContainsString('SQLSTATE', $html);
        $this->assertStringContainsString('Wystąpił błąd po naszej stronie', $html);
    }

    public function testShowsEverythingOutsideProd(): void {
        putenv('APP_ENV=dev');
        $this->assertSame(self::SECRET, $this->json(new \Exception(self::SECRET))['error']);
    }
}
