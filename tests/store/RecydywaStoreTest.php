<?php

namespace UprzejmieDonosze\Tests\Store;

require_once __DIR__ . '/../../export/inc/integrations/Tumblr.php';

use app\Application;
use user\User;
use UprzejmieDonosze\Tests\DatabaseTestCase;

class RecydywaStoreTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        $GLOBALS['queue'] = null;
        parent::tearDown();
    }

    private function getApp(): Application
    {
        $appJson = '{"date":"2019-03-31T13:06:23","id":"66610107-29dd-4392-8bae-83c71426d844","added":"2019-04-14T13:22:48","user":{"email":"e@nieradka.net","name":"Ud Developer","exposeData":false,"msisdn":"","address":"Rynek 99-120, Pi\u0105tek"},"status":"confirmed","category":8,"statusHistory":{"2019-04-14T13:27:05":{"old":"draft","new":"ready"},"2019-04-14T13:27:11":{"old":"ready","new":"confirmed"}},"contextImage":{"url":"cdn\/ce883f8d-2f8d-4048-8725-76a2777b2811.jpg","thumb":"cdn\/ce883f8d-2f8d-4048-8725-76a2777b2811,t.jpg"},"carImage":{"url":"cdn\/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12.jpg","thumb":"cdn\/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12,t.jpg"},"carInfo":{"plateId":"ZS2450C","plateIdFromImage":"ZS2450C","brand":"Audi","plateImage":"cdn\/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12,p.jpg","recydywa":0},"dtFromPicture":true,"address":{"address":"aleja Papie\u017ca Jana Paw\u0142a II 36, Szczecin","city":"Szczecin","voivodeship":"zachodniopomorskie","lat":53.43474358333333,"lng":14.545931694444445},"smCity":"szczecin","userComment":"","number":"UD\/2\/2","comments":[],"extensions":[],"seq":2,"inexactHour":true,"version":"2.3.0"}';
        $email = 'e@nieradka.net';
        // Session is reset per test by DatabaseTestCase, so set up our own.
        $_SESSION['user_email'] = $email;
        $_SESSION['user_id'] = 1;
        $app = Application::withJson($appJson, $email);
        $app->initStatements();
        $app->setStatus('sending');
        $app->setStatus('confirmed-waiting');
        $app->setStatus('confirmed-fined');

        $user = new User();
        $user->email = $email;
        $user->name = 'Ud Developer';
        $user->exposeData = false;
        $user->msisdn = '';
        $user->data->shareRecydywa = true;
        \user\save($user);

        $app->updateUserData($user);
        return $app;

    }

    private function saveUserAndApp(string $id, string $email, bool $share, string $plateId): void
    {
        $app = $this->getApp(); // sets up the session \user\save() needs

        $user = new User();
        $user->data->email = $email;
        $user->data->shareRecydywa = $share;
        \user\save($user);

        $app->id = $id;
        $app->email = $email;
        $app->carInfo->plateId = $plateId;
        $app->contextImage->galleryReady = true; // no photo files here to generate gallery images from
        \app\save($app);
    }

    public function testPlateGalleryPixelatesPhotoWithoutConsent(): void
    {
        $this->saveUserAndApp('gallery-mine', 'me@example.com', false, 'GL0001A');
        $this->saveUserAndApp('gallery-theirs', 'them@example.com', false, 'GL0001A');
        $viewer = \user\get('me@example.com');

        $result = \recydywa\plateGallery('GL0001A', $viewer);

        self::assertFalse($result['allImagesVisible']);
        self::assertFalse($result['userAllowedSharing']);
        self::assertCount(2, $result['reports']);
        $byOwn = array_column($result['reports'], null, 'isOwn');
        self::assertNull($byOwn[1]['imageHint']);
        self::assertSame('Nałożony blur: brak zgody na publikację', $byOwn[0]['imageHint']);
        self::assertNotSame($byOwn[0]['imageUrl'], $byOwn[1]['imageUrl']);
    }

    public function testCheckPlateHasNoImages(): void
    {
        $this->saveUserAndApp('gallery-only', 'me@example.com', true, 'GL0002B');

        $result = \recydywa\checkPlate('GL0002B', 'me@example.com');

        self::assertArrayNotHasKey('imageUrl', $result['reports'][0]);
    }

    public function testGet(): void
    {
        $app = $this->getApp();
        \app\save($app);
        $recydywa = \recydywa\get($app->carInfo->plateId, false);
        self::assertInstanceOf(\recydywa\Recydywa::class, $recydywa);
        self::assertEquals(1, $recydywa->appsCnt);
        self::assertEquals(1, $recydywa->usersCnt);
    }
    public function testDelete(): void
    {
        $app = $this->getApp();
        \app\save($app);
        \recydywa\delete($app->carInfo->plateId);
        $recydywa = \recydywa\get($app->carInfo->plateId, false);
        self::assertInstanceOf(\recydywa\Recydywa::class, $recydywa);
        self::assertEquals(1, $recydywa->appsCnt);
        self::assertEquals(1, $recydywa->usersCnt);
    }
    public function testGetDetailed(): void
    {
        $app = $this->getApp();
        $_SESSION['user_id'] = 1;
        \app\save($app);
        $detailed = \recydywa\getDetailed($app->carInfo->plateId);
        self::assertIsObject($detailed);
        self::assertIsArray($detailed->apps);
        self::assertEquals(1, count($detailed->apps));
    }

    public function testStatusChangeSurvivesReadBeforeSave(): void
    {
        $this->resetPlate('RC0001A');
        $this->saveUserAndApp('stale-status-mine', 'me@example.com', true, 'RC0001A');
        $this->saveUserAndApp('stale-status-theirs', 'them@example.com', true, 'RC0001A');

        $app = \app\get('stale-status-theirs');
        $app->setStatus('archived');
        \recydywa\get('RC0001A'); // another request (e.g. /app/list) reads before the change is saved
        \app\save($app);

        self::assertCount(1, \app\byPlate('RC0001A'));
        self::assertSame(1, \recydywa\get('RC0001A')->appsCnt);
    }

    public function testRemovedApplicationIsNotCounted(): void
    {
        require_once __DIR__ . '/../../export/inc/UserRemoval.php';
        $this->resetPlate('RC0002B');
        $this->saveUserAndApp('stale-removed-mine', 'me@example.com', true, 'RC0002B');
        $this->saveUserAndApp('stale-removed-theirs', 'them@example.com', true, 'RC0002B');
        $app = \app\get('stale-removed-theirs');
        unset($app->carImage, $app->contextImage, $app->carInfo->plateImage); // no files to remove
        \app\byPlate('RC0002B'); // someone looked at the plate, its report list is cached

        ob_start();
        \admin\removeApplication($app, false);
        ob_end_clean();

        self::assertSame(1, \recydywa\get('RC0002B')->appsCnt);
        self::assertCount(1, \app\byPlate('RC0002B'));
    }

    /** memcached is not rolled back with the database, so start from an empty plate. */
    private function resetPlate(string $plateId): void
    {
        \recydywa\delete($plateId);
        \cache\delete(\cache\Type::AppsByPlate, $plateId);
        // recounting a plate with two reporters queues its reports for face detection
        $GLOBALS['queue'] = \queue\open(':memory:');
    }

    /** Saves a confirmed-fined report on $plateId by $email (encrypted with that user's own session). */
    private function saveReport(string $id, string $email, string $plateId, string $date, string $number, string $externalId): void
    {
        $app = $this->getApp();
        $_SESSION['user_email'] = $email;
        $_SESSION['user_id'] = "uid-$email";
        $user = new User();
        $user->data->email = $email;
        \user\save($user);
        $app->id = $id;
        $app->email = $email;
        $app->date = $date;
        $app->number = $number;
        $app->externalId = $externalId;
        $app->carInfo->plateId = $plateId;
        \app\save($app);
    }

    public function testGetDetailedNeverExposesOtherReporters(): void
    {
        // the other reporter's report is the oldest one, so it is the one lastTicket describes
        $this->saveReport('k2-theirs', 'them@example.com', 'K2TEST1', '2026-01-01T10:00:00', 'UD/77/1', 'SM-THEIRS');
        $this->saveReport('k2-mine', 'me@example.com', 'K2TEST1', '2026-02-01T10:00:00', 'UD/88/1', 'SM-MINE');
        $_SESSION['user_email'] = 'me@example.com';
        $_SESSION['user_id'] = 'uid-me@example.com';

        $detailed = \recydywa\getDetailed('K2TEST1');
        $json = json_encode($detailed);

        self::assertCount(2, $detailed->apps);
        foreach ($detailed->apps as $entry) {
            self::assertSame(['reporter', 'owner'], array_keys((array)$entry));
        }
        self::assertCount(2, array_unique(array_map(fn($e) => $e->reporter, $detailed->apps)));
        foreach (['@', 'UD\/77', 'SM-THEIRS', 'UD\/88', 'SM-MINE'] as $secret) {
            self::assertStringNotContainsString($secret, $json, "poza białą listą: $secret");
        }
        self::assertStringContainsString('innej osoby', $detailed->lastTicket);
    }

    public function testGetDetailedQuotesOnlyCaseNumberInSuggestion(): void
    {
        $this->saveReport('k2-fined', 'them@example.com', 'K2TEST3', '2026-01-01T10:00:00', 'UD/77/3', 'RSOW 12/26');
        $this->saveReport('k2-now', 'me@example.com', 'K2TEST3', '2026-02-01T10:00:00', 'UD/88/3', '');
        $_SESSION['user_email'] = 'me@example.com';
        $_SESSION['user_id'] = 'uid-me@example.com';

        $json = json_encode(\recydywa\getDetailed('K2TEST3', \app\get('k2-now')), JSON_UNESCAPED_SLASHES);

        self::assertStringContainsString('nr sprawy RSOW 12/26 KSP', $json);
        foreach (['them@example.com', 'UD/77', '01.01.2026'] as $secret) {
            // lastTicket ma własny, starszy format daty (d.MM.y)
            self::assertStringNotContainsString($secret, $json, "poza białą listą: $secret");
        }
    }

    public function testGetDetailedShowsNumbersOfOwnLastTicket(): void
    {
        $this->saveReport('k2-own-only', 'me@example.com', 'K2TEST2', '2026-02-01T10:00:00', 'UD/88/2', 'SM-MINE');
        $_SESSION['user_email'] = 'me@example.com';

        $detailed = \recydywa\getDetailed('K2TEST2');

        self::assertStringContainsString('UD/88/2', $detailed->lastTicket);
        self::assertStringContainsString('SM-MINE', $detailed->lastTicket);
    }

    /** Report for the pure suggestion() tests: not saved, only the fields it reads. */
    private function report(string $date, string $email = 'me@example.com', string $status = 'confirmed-waiting',
        string $externalId = '', ?string $decidedAt = null, int $category = 8): Application
    {
        static $seq = 0;
        $json = ['id' => 'sug-' . ++$seq, 'date' => "{$date}T10:00:00", 'status' => $status, 'category' => $category,
            'smCity' => 'szczecin', 'stopAgresji' => false, 'externalId' => $externalId, 'comments' => [], 'extensions' => [],
            'user' => ['sex' => 'm'],
            'statusHistory' => $decidedAt ? ["{$decidedAt}T10:00:00" => ['old' => 'confirmed-waiting', 'new' => $status]] : []];
        return Application::withJson(json_encode($json), $email);
    }

    /** @param Application[] $prior */
    private function suggest(array $prior, string $sex = 'm', string $now = '2026-12-12'): array
    {
        $current = $this->report($now);
        $sentences = \recydywa\suggestion([...$prior, $current], $current, 'me@example.com', SEXSTRINGS[$sex]);
        return array_column($sentences, 'text', 'key');
    }

    public function testSuggestionNeedsMoreThanOneReportWithoutOutcome(): void
    {
        self::assertSame([], $this->suggest([]));
        self::assertSame([], $this->suggest([$this->report('2026-11-01')]));
        self::assertSame([], $this->suggest([$this->report('2026-11-01', 'them@example.com')]));
        // later than the current report, so not part of its history
        self::assertSame([], $this->suggest([$this->report('2026-12-20'), $this->report('2026-12-21')]));
    }

    public function testSuggestionForOwnReportsUsesReportersGender(): void
    {
        $prior = [$this->report('2025-04-10'), $this->report('2026-10-30'), $this->report('2026-11-25')];

        $text = $this->suggest($prior, 'f');

        self::assertSame('Nieprawidłowe parkowanie tego pojazdu zgłosiłam już 3 razy (z tego 2 razy w ciągu ostatnich 3 miesięcy) – po raz pierwszy 10.04.2025, ostatnio 25.11.2026.', $text['scale']);
        self::assertArrayNotHasKey('recent', $text);
        self::assertStringContainsString('zgłosiłam/em', $this->suggest($prior, '?')['scale']);
    }

    public function testSuggestionSaysParkingOnlyForParkingViolations(): void
    {
        $text = $this->suggest([$this->report('2026-01-01'), $this->report('2026-02-01', category: 18)]);

        self::assertSame('Ten pojazd zgłaszałem już 2 razy (po raz pierwszy 01.01.2026, ostatnio 01.02.2026).', $text['scale']);
    }

    public function testSuggestionNamesSharedDateOnce(): void
    {
        $text = $this->suggest([$this->report('2026-09-30'), $this->report('2026-09-30')]);

        self::assertSame('Nieprawidłowe parkowanie tego pojazdu zgłosiłem już 2 razy (30.09.2026).', $text['scale']);
    }

    public function testSuggestionGivesNoDatesOfOtherReporters(): void
    {
        $text = $this->suggest([
            $this->report('2026-01-01', 'them@example.com', 'confirmed-fined', 'rsow 12/26', '2026-03-01'),
            $this->report('2026-02-02', 'them@example.com', 'confirmed-instructed'),
        ]);

        self::assertSame('Pojazd o tym numerze rejestracyjnym był już zgłaszany 2 razy przez inną osobę.', $text['scale']);
        self::assertStringContainsString('nr sprawy RSOW 12/26 SM w Szczecinie), niestety nie zmieniło', $text['outcome']);
        self::assertStringContainsString('parkowanie z dala od krawędzi jezdni', $text['outcome']);
        self::assertSame('Łącznie odnotowano: 1 mandat i 1 pouczenie.', $text['total']);
        self::assertStringNotContainsString('2026', implode(' ', $text));
    }

    public function testSuggestionCountsMineAndOthers(): void
    {
        $text = $this->suggest([
            $this->report('2026-03-01', 'a@example.com'),
            $this->report('2026-04-01', 'b@example.com'),
            $this->report('2026-05-01'),
        ]);

        self::assertSame('Pojazd o tym numerze rejestracyjnym był już zgłaszany 3 razy przez 3 niezależne osoby, w tym 1 raz przeze mnie (01.05.2026).', $text['scale']);
    }

    public function testSuggestionClaimsRepetitionOnlyAfterTheOutcomeWasKnown(): void
    {
        $text = $this->suggest([$this->report('2026-11-01', status: 'confirmed-fined', decidedAt: '2026-12-30')]);

        self::assertSame('Ten pojazd zgłaszałem już wcześniej (01.11.2026).', $text['scale']);
        self::assertStringContainsString('mandat za wykroczenie z 01.11.2026', $text['outcome']);
        self::assertStringNotContainsString('nie zmieniło', $text['outcome']);
    }

    public function testSuggestionPrefersOutcomeFromTheLastYear(): void
    {
        $text = $this->suggest([
            $this->report('2024-01-01', status: 'confirmed-fined', externalId: 'RSOW-1/24'),
            $this->report('2026-09-01', status: 'confirmed-instructed', externalId: 'RSOW-2/26'),
        ]);

        self::assertStringContainsString('pouczenie za wykroczenie z 01.09.2026', $text['outcome']);
    }

    public function testSuggestionCallsDriverUnpunishedOnlyWithResolvedCases(): void
    {
        $waiting = [$this->report('2026-01-01'), $this->report('2026-02-01'), $this->report('2026-03-01')];
        self::assertArrayNotHasKey('unpunished', $this->suggest($waiting));

        $ignored = $this->report('2026-04-01', status: 'confirmed-ignored');
        self::assertArrayNotHasKey('unpunished', $this->suggest([$waiting[0], $ignored]));
        self::assertStringContainsString('w jedynej rozpatrzonej', $this->suggest([...$waiting, $ignored])['unpunished']);
    }

    public function testSuggestionDropsMessyCaseNumbers(): void
    {
        foreach (['A-1/26 A-2/26', 'sprawa umorzona, patrz pismo', 'SM', '<b>1/26</b>'] as $messy) {
            $text = $this->suggest([$this->report('2026-09-01', 'them@example.com', 'confirmed-fined', $messy)]);
            self::assertStringNotContainsString('nr sprawy', $text['outcome'], $messy);
        }
    }

    public function testSuggestionForAppIsOnlyForOwnReport(): void
    {
        $this->saveReport('k2-a', 'me@example.com', 'K2TEST4', '2026-01-01T10:00:00', 'UD/88/4', '');
        $this->saveReport('k2-now', 'me@example.com', 'K2TEST4', '2026-02-01T10:00:00', 'UD/88/5', '');
        $me = \user\get('me@example.com');

        $suggestion = \recydywa\suggestionForApp('k2 test4', 'k2-now', $me);
        self::assertSame('scale', $suggestion[0]['key']);
        self::assertSame([], \recydywa\suggestionForApp('BRAK', 'k2-now', $me));

        $this->saveReport('k2-theirs', 'them@example.com', 'K2TEST4', '2026-03-01T10:00:00', 'UD/77/4', '');
        $this->expectExceptionCode(403);
        \recydywa\suggestionForApp('K2TEST4', 'k2-theirs', $me);
    }

    public function testAddToGallery(): void
    {
        $app = $this->getApp();
        self::assertObjectHasProperty('statements', $app);
        self::assertObjectHasProperty('gallery', $app->statements);
        //$app = addToGallery($app);
        //self::assertEquals(1, sizeof($app->comments));
        //self::assertObjectHasProperty('addedToGallery', $app);
    }
}
