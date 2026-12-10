<?php

namespace UprzejmieDonosze\Tests;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

class CorsOriginTest extends TestCase {
    private function originFor(string $origin): ?string {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/api/app/x')
            ->withHeader('Origin', $origin);
        return \getCorsOrigin($request);
    }

    public function testAllowsExactDomain(): void {
        $this->assertSame('https://allowed.example', $this->originFor('https://allowed.example'));
    }

    public function testRejectsSubdomainOfAllowedDomain(): void {
        $this->assertNull($this->originFor('https://wiki.allowed.example'));
    }

    public function testRejectsForeignOriginWithTrailingDot(): void {
        $this->assertNull($this->originFor('https://evil.example.'));
    }
}
