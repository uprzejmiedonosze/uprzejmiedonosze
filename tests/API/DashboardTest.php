<?php

namespace UprzejmieDonosze\Tests\API;

require_once __DIR__ . '/../../export/inc/handlers/SessionApiHandler.php'; // loads API.php (dashboardData)

require_once __DIR__ . '/../../export/inc/UserRemoval.php';

use UprzejmieDonosze\Tests\DatabaseTestCase;
use user\User;

/** Gender-aware dashboard texts shared by web (`sexify` Twig filter) and GET /api/rest/user/dashboard. */
class DashboardTest extends DatabaseTestCase
{
    private function userNamed(string $name, string $email): User
    {
        $_SESSION['user_email'] = $email;
        $_SESSION['user_id'] = 'phpunit-user-id';
        $user = new User();
        $user->email = $email;
        $user->data->name = $name;
        $user->data->address = 'Testowa 1, Szczecin';
        \user\save($user);
        return $user;
    }

    public function testEveryLevelTokenExistsForEverySex(): void
    {
        global $LEVELS;
        foreach ($LEVELS as $level) {
            preg_match_all('/\{(\w+)\}/', $level->introMsg, $m);
            foreach (SEXSTRINGS as $sex => $strings)
                foreach ($m[1] as $token)
                    $this->assertArrayHasKey($token, $strings, "levels.json token {{$token}} missing in SEXSTRINGS['$sex']");
        }
    }

    public function testDashboardIsLocalizedForFemaleUser(): void
    {
        $d = dashboardData($this->userNamed('Anna Kowalska', 'dash-f@example.com'));
        $this->assertSame('Anna', $d['name']);
        $this->assertStringContainsString('trafiłaś', $d['introMsg']);
        $this->assertStringNotContainsString('{', $d['introMsg']);
        $this->assertSame('Wkurzona', $d['levels'][0]['desc']);
        $this->assertSame('Obrończyni zieleni', $d['badges'][0]['name']);
    }

    public function testSelfDeleteRequiresMatchingEmail(): void
    {
        $user = $this->userNamed('Jan Kowalski', 'dash-del@example.com');
        $this->assertFalse(\admin\selfDelete($user, 'ktos-inny@example.com'));
        $this->assertSame('dash-del@example.com', \user\get('dash-del@example.com')->getEmail()); // still there
    }

    public function testFreshBypassesTheStatsCache(): void
    {
        $user = $this->userNamed('Jan Kowalski', 'dash-fresh@example.com');
        \cache\delete(\cache\Type::UserStats, 'dash-fresh@example.com'); // memcached outlives the rolled-back DB between runs
        $before = dashboardData($user)['stats']['active'] ?? 0; // fills the 24 h cache

        $app = \app\Application::withUser($user);
        $app->statusHistory = [];
        $app->comments = [];
        $app->extensions = [];
        $app->status = 'confirmed';
        \app\save($app);

        $this->assertSame($before + 1, dashboardData($user)['stats']['active'] ?? 0, 'saving a report invalidates the cache');

        \cache\set(\cache\Type::UserStats, 'dash-fresh@example.com', ['active' => 99]); // stale counters
        $this->assertSame(99, dashboardData($user)['stats']['active'] ?? 0);
        $this->assertSame($before + 1, dashboardData($user, fresh: true)['stats']['active'] ?? 0);
        $this->assertSame($before + 1, dashboardData($user)['stats']['active'] ?? 0, 'fresh also refreshes the cache');
    }
}
