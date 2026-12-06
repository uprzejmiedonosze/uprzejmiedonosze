<?php

namespace UprzejmieDonosze\Tests\Dataclasses;

use app\Application;
use Error;
use user\User;
use UprzejmieDonosze\Tests\DatabaseTestCase;

class ApplicationTest extends DatabaseTestCase
{
    private $appJson = '{"date":"2019-03-31T13:06:23","id":"66610107-29dd-4392-8bae-83c71426d844","added":"2019-04-14T13:22:48","user":{"email":"e@nieradka.net","name":"Ud Developer","number":2,"exposeData":false,"msisdn":"","address":"Rynek 99-120, Pi\u0105tek"},"status":"confirmed","category":8,"statements":{"witness":false},"statusHistory":{"2019-04-14T13:27:05":{"old":"draft","new":"ready"},"2019-04-14T13:27:11":{"old":"ready","new":"confirmed"}},"contextImage":{"url":"cdn\/ce883f8d-2f8d-4048-8725-76a2777b2811.jpg","thumb":"cdn\/ce883f8d-2f8d-4048-8725-76a2777b2811,t.jpg"},"carImage":{"url":"cdn\/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12.jpg","thumb":"cdn\/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12,t.jpg"},"carInfo":{"plateId":"ZS2450C","plateIdFromImage":"ZS2450C","brand":"Audi","plateImage":"cdn\/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12,p.jpg","recydywa":0},"dtFromPicture":true,"address":{"address":"aleja Papie\u017ca Jana Paw\u0142a II 36, Szczecin","city":"Szczecin","voivodeship":"zachodniopomorskie","lat":53.43474358333333,"lng":14.545931694444445},"smCity":"szczecin","userComment":"","number":"UD\/2\/2","comments":[],"extensions":[],"seq":2,"inexactHour":true,"version":"2.3.0"}';
    private $email = 'e@nieradka.net';

    private function assertThrowsException(\Closure $closure, string $exception, ?string $message = null)
    {
        try {
            $closure();
            $this->fail("Closure doesn't throw any exception");
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertEquals($e->getMessage(), $message);
        }
    }

    public function testDateAndTimeAreEmptyForDraftWithoutDate()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $this->assertEquals('31.03.2019', $app->getDate());
        unset($app->date);
        $this->assertSame('', $app->getDate());
        $this->assertSame('', $app->getTime());
        $this->assertSame('', $app->getSentDate());
    }

    public function testGetCategoryFormalDependsOnWitness()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $app->category = 18;

        $app->statements->witness = true;
        $this->assertStringStartsWith('Pojazd jechał wzdłuż chodnika', $app->getCategoryFormal());

        $app->statements->witness = false;
        $this->assertStringStartsWith('Pojazd znajdował się w miejscu, do którego dojazd', $app->getCategoryFormal());

        // categories without a not-witness variant keep their regular wording
        $app->category = 8;
        $this->assertEquals($app->getCategory()->getFormal(), $app->getCategoryFormal());
    }

    public function testPlateDescriptionIncludesVehicleOnlyForCurrentPlate()
    {
        $app = Application::withJson($this->appJson, $this->email);

        // fixture has only an old ALPR brand guess — ignored
        $this->assertSame('ZS2450C', $app->getPlateDescription());

        $app->carInfo->vehicle = (object) ['plateId' => 'ZS2450C', 'brand' => 'Volvo', 'model' => 'XC60'];
        $this->assertSame('ZS2450C (pojazd marki Volvo XC60)', $app->getPlateDescription());

        $app->carInfo->vehicle->model = null;
        $this->assertSame('ZS2450C (pojazd marki Volvo)', $app->getPlateDescription());

        // stale lookup for a previous plate is never rendered
        $app->carInfo->plateId = 'ZS9999X';
        $this->assertSame('ZS9999X', $app->getPlateDescription());
        $this->assertSame('', $app->getVehicleSuffix());
    }

    public function testCanImageBeShownWithFaces()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $app->statements->gallery = false;
        $this->assertTrue($app->canImageBeShown(null, canShareRecydywa: true));

        // faces found but not located (old dlib results, Google fallback) — hidden
        $app->faces = new \JSONObject('{"count":2,"blurred":false}');
        $this->assertFalse($app->canImageBeShown(null, canShareRecydywa: true));
        $app->faces = new \JSONObject('{"count":2}');
        $this->assertFalse($app->canImageBeShown(null, canShareRecydywa: true));

        // faces located and blurred in the public variants — shown
        $app->faces = new \JSONObject('{"count":1,"blurred":true,"boxes":[{"x":0.1,"y":0.1,"w":0.1,"h":0.1}]}');
        $this->assertTrue($app->canImageBeShown(null, canShareRecydywa: true));
        $this->assertFalse($app->canImageBeShown(null, canShareRecydywa: false));
    }

    public function testPrivateConstructor()
    {
        $this->expectException(Error::class);
        new Application();
    }

    public function testWithJson()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $this->assertEquals('2019-03-31T13:06:23', $app->date);
        $this->assertEquals('66610107-29dd-4392-8bae-83c71426d844', $app->id);
        $this->assertEquals('2019-04-14T13:22:48', $app->added);
        $this->assertEquals('m', $app->user->sex);
    }

    public function testWithUser()
    {
        $app = Application::withUser(new User());
        $this->assertTrue($app->user->shareRecydywa);
        $this->assertTrue($app->stopAgresji); // new user defaults to Police
        $this->assertEquals(0, $app->category);
        $this->assertEquals(12, strlen($app->id));
        $this->assertEquals('web', $app->source);
        $this->assertEquals('mcp', Application::withUser(new User(), 'mcp')->source);
    }

    public function testMobilePlatform()
    {
        $this->assertEquals('ios', mobilePlatform('pro/1.2.3 (45; ios)'));
        $this->assertEquals('android', mobilePlatform('pro/1.2.3 (45; android)'));
        $this->assertNull(mobilePlatform(''));
        $this->assertNull(mobilePlatform('pro/1.2.3 (45; windows)'));
    }

    public function testUpdateUserData()
    {
        $user = new User();
        $app = Application::withUser($user);
        $user->data->name = 'Ud Developer';
        $app->updateUserData($user);
        $this->assertEquals($user->data->name, $app->user->name);
    }

    public function testWasSent()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $this->assertFalse($app->wasSent());

        $app->setStatus('ready');
        $this->assertFalse($app->wasSent());

        $app->setStatus('confirmed');
        $this->assertFalse($app->wasSent());
    }

    public function testSetStatus()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $this->assertEquals('confirmed', $app->status);
        $this->assertEquals(2, sizeof($app->statusHistory));

        $app = Application::withUser(new User());
        $this->assertEquals('draft', $app->status);
        $this->assertNull($app->statusHistory ?? null);

        $app->setStatus('ready');
        $this->assertEquals(1, sizeof($app->statusHistory));
        $this->assertTrue($app->isEditable());

        $this->assertThrowsException(function() use ($app) {
            $app->setStatus('submitted');
        }, \Exception::class, "Nieznany status 'submitted'");
        $this->assertEquals(1, sizeof($app->statusHistory));

        $this->assertThrowsException(function() use ($app) {
            $app->setStatus('sending');
        }, \Exception::class, "Niedozwolona zmiana statusu z 'ready' na 'sending' dla zgłoszenia '{$app->id}'");
        $this->assertEquals(1, sizeof($app->statusHistory));
    }

    public function testIsEditableSendable()
    {
        $app = Application::withUser(new User());
        $this->assertTrue($app->isEditable());
        $this->assertFalse($app->getStatus()->sendable);

        $app->setStatus('ready');
        $this->assertTrue($app->isEditable());
        $this->assertFalse($app->getStatus()->sendable);

        $app->setStatus('confirmed');
        $this->assertTrue($app->isEditable());
        $this->assertTrue($app->getStatus()->sendable);
        
        $app->setStatus('confirmed-waiting');
        $this->assertFalse($app->isEditable());
        $this->assertFalse($app->getStatus()->sendable);
    }

    public function testgetUserNumber()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $this->assertEquals('2', $app->getUserNumber());
    }

    public function testHasNumber()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $this->assertTrue($app->hasNumber());

        $app = Application::withUser(new User());
        $this->assertFalse($app->hasNumber());
    }

    public function testAddComment()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $this->assertEmpty($app->comments);

        $app->addComment('admin', 'test');
        $this->assertEquals(1, sizeof($app->comments));
        $this->assertEquals('test', reset($app->comments)->comment);
    }

    public function testGetRevision()
    {
        $app = Application::withUser(new User());
        $this->assertEquals(0, $app->getRevision());

        $app->setStatus('ready');
        $this->assertEquals(1, $app->getRevision());
    }

    public function testIsAppOwner()
    {
        $_SESSION['user_email'] = 'test1@example.com';
        $user = new User();

        $app = Application::withUser($user);
        $this->assertTrue($app->isAppOwner($user));
        $this->assertFalse($app->isAppOwner(null));

        $_SESSION['user_email'] = 'test2@example.com';
        $this->assertFalse($app->isAppOwner(new User()));
    }

    public function testEncode()
    {
        //$this->markTestSkipped('enable after encryption is implemented');
        $app = Application::withJson($this->appJson, $this->email);
        $_SESSION['user_id'] = 1;

        $encoded = $app->encode();
        $decoded = Application::withJson($encoded, $this->email);
        $encoded = json_decode($encoded);

        $this->assertIsString($encoded->user);
        $this->assertEquals($app->user->name, $decoded->user->name);
    }

    public function testEncodeNoSession()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $_SESSION['user_id'] = 1;

        $encoded = $app->encode();

        $_SESSION['user_id'] = null;
        $app = Application::withJson($encoded, $this->email);
        $this->assertIsString($app->user);
        $this->assertIsString($app->address);
        $this->assertIsString($app->encrypted);
    }

    public function testEncodeOtherSession()
    {
        $app = Application::withJson($this->appJson, $this->email);
        $_SESSION['user_id'] = 1;

        $encoded = $app->encode();

        $_SESSION['user_id'] = 2;
        $app = Application::withJson($encoded, $this->email);
        $this->assertIsString($app->user);
        $this->assertIsString($app->address);
        $this->assertIsString($app->encrypted);
    }

    // ── S3 / Storage ─────────────────────────────────────────────────────────

    public function testGetImageKeysReturnsUrlAndThumb(): void
    {
        $app  = Application::withJson($this->appJson, $this->email);
        $keys = $app->getImageKeys();

        // contextImage
        $this->assertContains('cdn/ce883f8d-2f8d-4048-8725-76a2777b2811.jpg',   $keys);
        $this->assertContains('cdn/ce883f8d-2f8d-4048-8725-76a2777b2811,t.jpg', $keys);
        // carImage
        $this->assertContains('cdn/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12.jpg',   $keys);
        $this->assertContains('cdn/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12,t.jpg', $keys);
        // plateImage
        $this->assertContains('cdn/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12,p.jpg', $keys);
        // no thirdImage, no map (map key is optional — see getMapImageKey())
        $this->assertCount(5, $keys);
    }

    public function testGetImageKeysEmptyWhenNoImages(): void
    {
        $app = Application::withUser(new User());
        $this->assertEmpty($app->getImageKeys());
    }

    public function testGetMapImageKeyDerivedFromCarImage(): void
    {
        $app = Application::withJson($this->appJson, $this->email);
        $this->assertSame('cdn/d74a29f5-9cde-4370-a8f0-fcc1dc9bcd12.jpg,ma.png', $app->getMapImageKey());
    }

    public function testGetMapImageKeyNullWithoutAddressLat(): void
    {
        $app = Application::withUser(new User());
        $this->assertNull($app->getMapImageKey());
    }

    /**
     * generateGalleryImages() returns early when contextImage->thumb is absent.
     * No file-system or S3 access happens, and galleryReady stays unset.
     */
    public function testGenerateGalleryImagesIsNoOpWhenNoThumb(): void
    {
        $app = Application::withUser(new User()); // no contextImage at all
        $app->generateGalleryImages();
        $this->assertNull($app->contextImage->galleryReady ?? null);
    }

    /**
     * getSafeImageUrl() returns the CDN gallery URL when galleryReady=true.
     * Skips generateGalleryImages() so no S3 call is made.
     */
    public function testGetSafeImageUrlReturnsCdnGalleryUrlWhenGalleryReady(): void
    {
        $app = Application::withJson($this->appJson, $this->email);
        $app->contextImage->galleryReady = true;
        $app->showImage = true;

        $url = $app->getSafeImageUrl();
        $this->assertStringStartsWith(\storage\cdnPrefix() . '/gallery/', $url);
        $this->assertStringEndsWith('.jpg', $url);
    }

    /**
     * getSafeImageUrl() returns a pixelated CDN gallery URL when showImage=false.
     */
    public function testGetSafeImageUrlReturnsCdnPixelatedWhenShowImageFalse(): void
    {
        $app = Application::withJson($this->appJson, $this->email);
        $app->contextImage->galleryReady = true;
        $app->showImage = false;

        $url = $app->getSafeImageUrl();
        $decoded = \crypto\decode(
            str_replace([\storage\cdnPrefix() . '/gallery/', '.jpg'], '', $url),
            CRYPTO_KEY, CRYPTO_IV
        );
        $this->assertStringContainsString('pixelate', $decoded);
    }

    /**
     * getSafeImageUrl() falls back to /img-*.php when contextImage is absent.
     */
    public function testGetSafeImageUrlFallbackWhenNoContextImage(): void
    {
        $app = Application::withUser(new User());
        $url = $app->getSafeImageUrl();
        $this->assertStringStartsWith('img-', $url);
        $this->assertStringEndsWith('.php?sessionless', $url);
    }

    // ── GuessSM ──────────────────────────────────────────────────────────────

    public function testGuessSM()
    {
        $app = Application::withJson($this->appJson, $this->email);

        $this->assertFalse($app->stopAgresji());
        $this->assertEquals('szczecin', $app->smCity);
        $smData = $app->guessSMData();
        $this->assertInstanceOf(\SM::class, $smData);
        $this->assertEquals('SM w Szczecinie', $smData->getShortName());
        $this->assertFalse($smData->hasAPI());
        $this->assertTrue($smData->automated());
        $this->assertFalse($smData->isPolice());

        // Test with stopAgresji
        $app->stopAgresji = true;
        $smData = $app->guessSMData(true);
        // Specific local police unit (Police), not the voivodeship-level StopAgresji fallback.
        $this->assertInstanceOf(\Police::class, $smData);
        $this->assertEquals('KP Szczecin Niebuszewo', $smData->getShortName());
        $this->assertFalse($smData->hasAPI());
        $this->assertTrue($smData->automated());
        $this->assertTrue($smData->isPolice());

        // Test with unknown address
        $app->address = null;
        $smData = $app->guessSMData(true);
        $this->assertEquals('szczecin-niebuszewo', $app->smCity);
        $this->assertInstanceOf(\SM::class, $smData);
    }
}