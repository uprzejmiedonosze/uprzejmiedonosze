<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../export/inc/handlers/AbstractHandler.php';

/** Parametr `next` nie może wyprowadzić poza serwis. */
class LocalPathTest extends TestCase
{
    public static function localPaths(): array
    {
        return array_map(fn($path) => [$path], [
            '/',
            '/app/start',
            '/app/list?status=all&x=1#y',
            '/oauth/authorize?req=Y2xpZW50X2lkPWFiYw',
            '/wiki/sluzby/straz-miejska',
        ]);
    }

    public static function foreignTargets(): array
    {
        return array_map(fn($next) => [$next], [
            'javascript:alert(1)',
            'https://evil.example/',
            '//evil.example',
            '/\\evil.example',
            "/\t/evil.example",
            "/app/start\n",
            ' /app/start',
            'app/start',
            '',
            ['/app/start'],
            null,
        ]);
    }

    #[DataProvider('localPaths')]
    public function testKeepsLocalPath(string $path): void
    {
        self::assertSame($path, AbstractHandler::localPath(['next' => $path], '/default'));
    }

    #[DataProvider('foreignTargets')]
    public function testFallsBackForForeignTarget(mixed $next): void
    {
        self::assertSame('/default', AbstractHandler::localPath(['next' => $next], '/default'));
    }
}
