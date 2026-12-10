<?php

namespace UprzejmieDonosze\Tests\API;

require_once __DIR__ . '/../../export/inc/handlers/SessionApiHandler.php';

use app\Application;
use UprzejmieDonosze\Tests\DatabaseTestCase;
use user\User;

/**
 * Report ids are not secret (QR code in the PDF sent to authorities), so changing
 * a status or sending must check the owner before touching anything.
 */
class ForeignReportTest extends DatabaseTestCase
{
    private function signIn(string $email, string $uid): User
    {
        $_SESSION['user_email'] = $email;
        $_SESSION['user_id'] = $uid;
        $user = new User();
        $user->email = $email;
        $user->data->name = 'Test User';
        $user->data->address = 'Testowa 1, Szczecin';
        \user\save($user);
        return $user;
    }

    private function report(User $owner, string $status): Application
    {
        $app = Application::withUser($owner);
        $app->statusHistory = [];
        $app->comments = [];
        $app->extensions = [];
        $app->status = $status;
        return \app\save($app);
    }

    private function assertRefusedAndUntouched(string $appId, callable $call): void
    {
        $before = \store\get('applications', $appId);
        try {
            $call();
            self::fail('a foreign report must be refused');
        } catch (\Exception $e) {
            self::assertSame(404, $e->getCode(), $e->getMessage());
        }
        self::assertSame($before, \store\get('applications', $appId));
    }

    public function testStrangerCannotChangeStatus(): void
    {
        $app = $this->report($this->signIn('owner@example.com', 'uid-owner'), 'confirmed-waiting');
        $stranger = $this->signIn('stranger@example.com', 'uid-stranger');

        $this->assertRefusedAndUntouched($app->id, fn () => setStatus('archived', $app->id, $stranger));
    }

    public function testStrangerCannotSend(): void
    {
        // not sendable on purpose: nothing can leave even if the check is gone,
        // and a 404 (not 409) proves ownership is checked before the status
        $app = $this->report($this->signIn('owner@example.com', 'uid-owner'), 'confirmed-waiting');
        $stranger = $this->signIn('stranger@example.com', 'uid-stranger');

        $this->assertRefusedAndUntouched($app->id, fn () => sendApplication($app->id, $stranger));
    }

    public function testOwnerChangesStatus(): void
    {
        $owner = $this->signIn('owner@example.com', 'uid-owner');
        $app = $this->report($owner, 'confirmed-waiting');

        self::assertSame('archived', setStatus('archived', $app->id, $owner)->status);
        self::assertSame('archived', \app\get($app->id)->status);
    }
}
