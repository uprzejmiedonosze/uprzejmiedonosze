<?php

namespace UprzejmieDonosze\Tests\Store;

require_once __DIR__ . '/../../export/inc/integrations/Tumblr.php';

use app\Application;
use user\User;
use UprzejmieDonosze\Tests\DatabaseTestCase;

class RecydywaStoreTest extends DatabaseTestCase
{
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
        $detailed = \recydywa\getDetailed($app->carInfo->plateId, false);
        self::assertIsObject($detailed);
        self::assertIsArray($detailed->apps);
        self::assertEquals(1, count($detailed->apps));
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
        // the other reporter's report is the newest one, so it is the one lastTicket describes
        $this->saveReport('k2-mine', 'me@example.com', 'K2TEST1', '2026-01-01T10:00:00', 'UD/88/1', 'SM-MINE');
        $this->saveReport('k2-theirs', 'them@example.com', 'K2TEST1', '2026-02-01T10:00:00', 'UD/77/1', 'SM-THEIRS');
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

    public function testGetDetailedShowsNumbersOfOwnLastTicket(): void
    {
        $this->saveReport('k2-own-only', 'me@example.com', 'K2TEST2', '2026-02-01T10:00:00', 'UD/88/2', 'SM-MINE');
        $_SESSION['user_email'] = 'me@example.com';

        $detailed = \recydywa\getDetailed('K2TEST2');

        self::assertStringContainsString('UD/88/2', $detailed->lastTicket);
        self::assertStringContainsString('SM-MINE', $detailed->lastTicket);
    }

    public function testLastTicketDescribesNewestReport(): void
    {
        $this->saveReport('k2-older', 'me@example.com', 'K2TEST3', '2026-01-05T10:00:00', 'UD/88/10', 'SM-OLD');
        $this->saveReport('k2-newer', 'me@example.com', 'K2TEST3', '2026-03-20T14:30:00', 'UD/88/20', 'SM-NEW');
        $_SESSION['user_email'] = 'me@example.com';

        $detailed = \recydywa\getDetailed('K2TEST3');

        self::assertStringContainsString('UD/88/20', $detailed->lastTicket);
        self::assertStringContainsString('SM-NEW', $detailed->lastTicket);
        self::assertStringNotContainsString('UD/88/10', $detailed->lastTicket);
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
