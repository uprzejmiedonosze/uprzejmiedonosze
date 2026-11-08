<?php

namespace UprzejmieDonosze\Tests\Store;

use UprzejmieDonosze\Tests\DatabaseTestCase;

/**
 * Bestiariusz: \recydywa\userPlates/bestiaryStats (SQL) + \bestiary\forUser/cardFor (logika).
 * Zgłoszenia wstawiane wprost do `applications` (bez \app\save – szybciej i bez numeracji); tablice losowe, bo
 * \app\byPlate() cache'uje w memcached po tablicy, a rollback tego nie czyści.
 */
class BestiaryTest extends DatabaseTestCase
{
    private const BASE_APP = '{"date":"2019-03-31T13:06:23","added":"2019-04-14T13:22:48","user":{"email":"x@example.com","name":"Ud Developer","exposeData":false,"msisdn":"","address":"Rynek 99-120, Piątek"},"status":"confirmed-fined","category":8,"statusHistory":{},"carInfo":{"plateId":"X"},"address":{"address":"aleja Papieża Jana Pawła II 36, Szczecin","city":"Szczecin","voivodeship":"zachodniopomorskie","lat":53.43474358333333,"lng":14.545931694444445},"smCity":"szczecin","userComment":"","number":"UD/2/2","comments":[],"extensions":[],"seq":2,"version":"2.3.0"}';

    private int $seq = 0;

    private function plate(): string
    {
        return 'BT' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    }

    private function report(string $email, string $plate, string $date, array $overrides = []): void
    {
        $app = json_decode(self::BASE_APP, true);
        $app['id'] = 'bestiary-test-' . (++$this->seq) . '-' . bin2hex(random_bytes(4));
        $app['date'] = $date;
        $app['added'] = $overrides['added'] ?? $date;
        $app['status'] = $overrides['status'] ?? 'confirmed-fined';
        $app['category'] = $overrides['category'] ?? 8;
        $app['carInfo']['plateId'] = $plate;
        $app['user']['email'] = $email;
        $stmt = \store\prepare('INSERT INTO applications(key, value, email, plateId) VALUES (?, ?, ?, upper(?))');
        $stmt->execute([$app['id'], json_encode($app), $email, $plate]);
    }

    public function testRarityThresholds(): void
    {
        self::assertSame('none', \bestiary\rarity(0));
        self::assertSame('egg', \bestiary\rarity(1));
        self::assertSame('common', \bestiary\rarity(2));
        self::assertSame('rare', \bestiary\rarity(3));
        self::assertSame('rare', \bestiary\rarity(4));
        self::assertSame('epic', \bestiary\rarity(5));
        self::assertSame('epic', \bestiary\rarity(6));
        self::assertSame('legendary', \bestiary\rarity(7));
        self::assertSame('legendary', \bestiary\rarity(42));
        self::assertFalse(\bestiary\isAncient(3));
        self::assertTrue(\bestiary\isAncient(4));
    }

    public function testDominantTypeMergesDuplicateCategoriesAndIgnoresMystery(): void
    {
        // typy, nie kategorie: 26 i 8 to dwa głosy na „chodnik”, 25 i 6 – dwa na „zieleń”
        self::assertSame('sidewalk', \bestiary\dominantType([26, 8, 25]));
        self::assertSame('green', \bestiary\dominantType([25, 6, 26]));
        self::assertSame('disabled', \bestiary\dominantType([0, 0, 0, 13]));
        self::assertSame('mystery', \bestiary\dominantType([0, null, 7]));
        // remis → kolejność w TYPES
        self::assertSame('sidewalk', \bestiary\dominantType([25, 26]));
    }

    public function testCreatureNameIsStableAndDoesNotContainPlate(): void
    {
        $a = \bestiary\creature('WA12345');
        self::assertSame($a, \bestiary\creature('wa 12345'), 'ta sama tablica po normalizacji');
        self::assertStringNotContainsString('WA12345', $a['name']);
        self::assertMatchesRegularExpression('/^\S+ \S+$/u', $a['name']);
        self::assertGreaterThanOrEqual(0, $a['seed']);
        self::assertLessThanOrEqual(0x7fffffff, $a['seed']);
        self::assertSame('Uparta', \bestiary\feminine('Uparty'));
        self::assertSame('Wielka', \bestiary\feminine('Wielki'));
    }

    public function testNameAgreesWithNicknameGender(): void
    {
        $nicknames = array_column(\bestiary\NICKNAMES, 1, 0);
        foreach (['AB1', 'CD22', 'EF333', 'GH4444', 'IJ55555', 'KL66666', 'MN77777', 'OP88888'] as $plate) {
            [$noun, $epithet] = explode(' ', \bestiary\creature($plate)['name']);
            self::assertArrayHasKey($noun, $nicknames);
            self::assertSame($nicknames[$noun] === 'f', str_ends_with($epithet, 'a'), "$noun $epithet");
        }
    }

    public function testForUserBuildsCardsEggsAndTrackerNumbers(): void
    {
        $me = 'me@example.com';
        $legend = $this->plate();
        // 7 osób w 4 latach; ja jestem trzecim tropicielem
        $this->report('a@example.com', $legend, '2019-05-01T10:00:00');
        $this->report('b@example.com', $legend, '2020-05-01T10:00:00');
        $this->report($me, $legend, '2021-05-01T10:00:00', ['category' => 13]);
        $this->report($me, $legend, '2021-06-01T10:00:00', ['category' => 13]);
        foreach (['c', 'd', 'e', 'f'] as $u)
            $this->report("$u@example.com", $legend, '2022-05-01T10:00:00', ['category' => 13]);

        $common = $this->plate();
        $this->report($me, $common, '2025-01-01T10:00:00');
        $this->report('a@example.com', $common, '2025-02-01T10:00:00');

        $egg = $this->plate();
        $this->report($me, $egg, '2025-03-01T10:00:00');

        $notCounted = $this->plate(); // cudzy szkic nie robi z mojego jaja recydywisty
        $this->report($me, $notCounted, '2025-03-01T10:00:00');
        $this->report('a@example.com', $notCounted, '2025-03-01T10:00:00', ['status' => 'draft']);

        $result = \bestiary\forUser($me);

        $mine = array_values(array_filter($result['cards'], fn ($c) => in_array($c['plateId'], [$legend, $common], true)));
        self::assertCount(2, $mine);
        [$first, $second] = $mine;
        self::assertSame($legend, $first['plateId'], 'legendarny przed pospolitym');
        self::assertSame('legendary', $first['rarity']['id']);
        self::assertSame(7, $first['usersCnt']);
        self::assertSame(8, $first['appsCnt']);
        self::assertSame(4, $first['yearsCnt']);
        self::assertSame(['2019', '2020', '2021', '2022'], $first['years']);
        self::assertTrue($first['ancient']);
        self::assertSame('disabled', $first['type']['id']);
        self::assertSame('Kopertowiec', $first['type']['label']);
        self::assertSame(3, $first['trackerNo']);
        self::assertSame(2, $first['myAppsCnt']);

        self::assertSame('common', $second['rarity']['id']);
        self::assertSame(1, $second['trackerNo']);
        self::assertFalse($second['ancient']);

        self::assertGreaterThanOrEqual(2, $result['eggs']);
        self::assertFalse(in_array($egg, array_column($result['cards'], 'plateId'), true));
        self::assertFalse(in_array($notCounted, array_column($result['cards'], 'plateId'), true));
        foreach ($result['cards'] as $c) {
            self::assertArrayNotHasKey('email', $c);
        }
    }

    public function testCardMatchesCheckPlateCounts(): void
    {
        $me = 'me@example.com';
        $plate = $this->plate();
        $this->report($me, $plate, '2023-05-01T10:00:00');
        $this->report('a@example.com', $plate, '2024-05-01T10:00:00');
        $this->report('b@example.com', $plate, '2024-06-01T10:00:00');
        $this->report('b@example.com', $plate, '2026-06-01T10:00:00');
        $this->report('c@example.com', $plate, '2026-07-01T10:00:00', ['status' => 'archived']);

        $card = \bestiary\cardFor($plate, $me)['card'];
        $check = \recydywa\checkPlate($plate, $me);

        self::assertSame($check['usersCnt'], $card['usersCnt']);
        self::assertSame($check['appsCnt'], $card['appsCnt']);
        self::assertSame($check['yearsCnt'], $card['yearsCnt']);
        self::assertSame($check['rarity'], $card['rarity']);
        self::assertSame($check['ancient'], $card['ancient']);
        self::assertSame(3, $card['usersCnt']);
        self::assertSame(3, $card['yearsCnt']);
    }

    public function testPendingReportsDoNotCountYet(): void
    {
        $me = 'me@example.com';
        $plate = $this->plate();
        $this->report('a@example.com', $plate, '2024-05-01T10:00:00');
        $this->report('b@example.com', $plate, '2024-05-02T10:00:00', ['status' => 'sending']);
        // potwierdzone, ale niewysłane (sendMode manual/failed) – jak w recydywie, jeszcze się nie liczy
        $this->report($me, $plate, '2026-11-07T10:00:00', ['status' => 'confirmed']);

        self::assertNull(\bestiary\cardFor($plate, $me));
        self::assertSame(1, \recydywa\checkPlate($plate, $me)['usersCnt']);
    }

    public function testOwnSendingReportCountsForTheReveal(): void
    {
        $me = 'me@example.com';
        $plate = $this->plate();
        $this->report('a@example.com', $plate, '2024-05-01T10:00:00');
        $this->report('b@example.com', $plate, '2024-05-02T10:00:00', ['status' => 'sending']);
        // właśnie wysłane przez MailGun (staging/prod): `sending` do czasu webhooka
        $this->report($me, $plate, '2026-11-07T10:00:00', ['status' => 'sending']);

        $result = \bestiary\cardFor($plate, $me);
        self::assertFalse($result['egg']);
        self::assertSame(2, $result['card']['usersCnt'], 'ja + a; cudze `sending` się nie liczy');
        self::assertSame(2, $result['card']['trackerNo']);

        $first = $this->plate();
        $this->report($me, $first, '2026-11-07T10:00:00', ['status' => 'sending']);
        self::assertSame(['egg' => true, 'card' => null], \bestiary\cardFor($first, $me));
    }

    public function testCheckPlateOfUnreportedPlateIsNotAnEgg(): void
    {
        $check = \recydywa\checkPlate($this->plate(), 'me@example.com');
        self::assertSame(0, $check['usersCnt']);
        self::assertSame(['id' => 'none', 'label' => 'Brak'], $check['rarity']);
        self::assertSame(0, $check['yearsCnt']);
        self::assertFalse($check['ancient']);
    }

    public function testCardForEggAndUnknownPlate(): void
    {
        $me = 'me@example.com';
        $egg = $this->plate();
        $this->report($me, $egg, '2025-03-01T10:00:00');
        self::assertSame(['egg' => true, 'card' => null], \bestiary\cardFor($egg, $me));

        $theirs = $this->plate();
        $this->report('a@example.com', $theirs, '2025-03-01T10:00:00');
        $this->report('b@example.com', $theirs, '2025-03-01T10:00:00');
        self::assertNull(\bestiary\cardFor($theirs, $me), 'cudzy recydywista nie jest do podejrzenia');
    }

    public function testSpacedPlateJoinsTheSameCard(): void
    {
        $me = 'me@example.com';
        $plate = $this->plate();
        $spaced = substr($plate, 0, 2) . ' ' . substr($plate, 2);
        $this->report($me, $spaced, '2025-01-01T10:00:00');
        $this->report('a@example.com', $plate, '2025-02-01T10:00:00');

        $result = \bestiary\cardFor($plate, $me);
        self::assertSame($plate, $result['card']['plateId']);
        self::assertSame(2, $result['card']['usersCnt']);
    }
}
