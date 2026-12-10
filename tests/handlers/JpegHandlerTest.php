<?php

use PHPUnit\Framework\TestCase;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/../../export/inc/handlers/JpegHandler.php';

class JpegHandlerTest extends TestCase
{
    public function testAcceptsGeneratedImagePaths(): void
    {
        foreach ([
            'cdn2/32710/qReNMg5r2cZu,co,t.jpg',
            'cdn2/32710/qReNMg5r2cZu,ca,t.jpg?pixelate',
            'cdn2stg/2/4mYJ5a2bkuDR,3,t.jpg',
        ] as $path) {
            $this->assertTrue(JpegHandler::isSafePath($path), $path);
        }
    }

    public function testRejectsForgedPaths(): void
    {
        foreach ([
            'cdn2/1/../../db/store.sqlite',
            'cdn2/1/../../x.jpg',
            '/etc/passwd',
            'inc/config.php',
            // zaślepka bez pliku na dysku: pikselizacja PNG kończyła się błędem 500
            'img/fff-1.png?pixelate',
            'cdn2/1/wip/abc.jpg',
            'cdn2/1/a.php',
            "cdn2/1/a.jpg\n",
            "\xC6\x9A\xB2\xE3y3E_f5r2cZu,co,t.jpg",
        ] as $path) {
            $this->assertFalse(JpegHandler::isSafePath($path), bin2hex($path));
        }
    }

    public function testUndecodableAndUnsafeLinksAre404(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/img-x.php');
        foreach (['abc', \crypto\encode('inc/config.php', CRYPTO_KEY, CRYPTO_IV)] as $hash) {
            try {
                (new JpegHandler())->jpeg($request, new Response(), ['hash' => $hash]);
                $this->fail("expected 404 for $hash");
            } catch (HttpNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
