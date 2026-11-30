<?php

namespace UprzejmieDonosze\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Environment guards (config.php: checkRuntimeEnvironment, Logger.php: isDev, firebaseEmulatorEnabled)
 * and the user pseudonym in logs (Logger.php: logUserId, mirrored by tools/inspect.sh).
 */
class RuntimeEnvironmentTest extends TestCase
{
    private string|false $appEnv;
    private string|false $emulator;
    private string|false $pseudonymKey;

    protected function setUp(): void
    {
        $this->appEnv = getenv('APP_ENV');
        $this->emulator = getenv('FIREBASE_AUTH_EMULATOR_HOST');
        $this->pseudonymKey = getenv('LOG_PSEUDONYM_KEY');
    }

    protected function tearDown(): void
    {
        foreach (['APP_ENV' => $this->appEnv, 'FIREBASE_AUTH_EMULATOR_HOST' => $this->emulator,
                  'LOG_PSEUDONYM_KEY' => $this->pseudonymKey] as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }

    public function testKnownEnvironmentsPass(): void
    {
        foreach (['dev', 'staging', 'prod'] as $env) {
            \checkRuntimeEnvironment($env, false);
        }
        \checkRuntimeEnvironment('dev', 'firebase-emulator:9099');
        $this->addToAssertionCount(4);
    }

    public function testMissingAppEnvFails(): void
    {
        $this->expectException(\RuntimeException::class);
        \checkRuntimeEnvironment(false, false);
    }

    public function testUnknownAppEnvFails(): void
    {
        $this->expectException(\RuntimeException::class);
        \checkRuntimeEnvironment('production', false);
    }

    public function testEmulatorOutsideDevFails(): void
    {
        $this->expectException(\RuntimeException::class);
        \checkRuntimeEnvironment('prod', 'firebase-emulator:9099');
    }

    public function testIsDevOnlyForExplicitDev(): void
    {
        putenv('APP_ENV=dev');
        $this->assertTrue(\isDev());
        putenv('APP_ENV=prod');
        $this->assertFalse(\isDev());
        putenv('APP_ENV=typo');
        $this->assertFalse(\isDev());
        putenv('APP_ENV');
        $this->assertFalse(\isDev());
    }

    public function testEmulatorOnlyOnDev(): void
    {
        putenv('FIREBASE_AUTH_EMULATOR_HOST=127.0.0.1:9099');
        putenv('APP_ENV=staging');
        $this->assertFalse(\firebaseEmulatorEnabled());
        putenv('APP_ENV=prod');
        $this->assertFalse(\firebaseEmulatorEnabled());
        putenv('APP_ENV=dev');
        $this->assertTrue(\firebaseEmulatorEnabled());
    }

    public function testLogUserIdIsAStablePseudonymWithoutTheEmail(): void
    {
        putenv('APP_ENV=prod');
        putenv('LOG_PSEUDONYM_KEY=test-key');

        // same vector as tools/inspect.sh (bash + openssl) gives for this key
        $this->assertSame('u:a7a2500b', \logUserId(' Jan@Example.PL '));
        $this->assertSame(\logUserId('jan@example.pl'), \logUserId('JAN@example.pl'));
        $this->assertStringNotContainsString('@', \logUserId('jan@example.pl'));
        $this->assertSame('-', \logUserId(null));
        $this->assertSame('-', \logUserId(''));
    }

    public function testLogUserIdWithoutKeyHidesTheUserOutsideDev(): void
    {
        putenv('LOG_PSEUDONYM_KEY');
        putenv('APP_ENV=prod');
        $this->assertSame('u:?', \logUserId('jan@example.pl'));
        putenv('APP_ENV=dev');
        $this->assertMatchesRegularExpression('/^u:[0-9a-f]{8}$/', \logUserId('jan@example.pl'));
    }
}
