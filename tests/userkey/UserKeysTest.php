<?php

namespace UprzejmieDonosze\Tests\Userkey;

require_once __DIR__ . '/../../export/inc/oauth/Entities.php';
require_once __DIR__ . '/../../export/inc/oauth/Repositories.php';

use app\Application;
use user\User;
use userkey\Keyring;
use UprzejmieDonosze\Tests\DatabaseTestCase;

/**
 * W1: klucz użytkownika (K_u z Firestore) → DEK konta → pola v2.
 */
class UserKeysTest extends DatabaseTestCase
{
    private const EMAIL = 'w1-owner@example.com';
    private const OTHER = 'w1-other@example.com';
    private const UID = 'firebase-uid-w1';

    private string|false $userKeysEnv;
    private string|false $migrationKeyEnv;
    private string $userKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->userKeysEnv = getenv('USER_KEYS');
        $this->migrationKeyEnv = getenv('MIGRATION_KEY');
        putenv('USER_KEYS=1');
        putenv('MIGRATION_KEY');
        $this->userKey = random_bytes(32);
        \oauth\PendingDek::$dek = null;
    }

    protected function tearDown(): void
    {
        foreach (['USER_KEYS' => $this->userKeysEnv, 'MIGRATION_KEY' => $this->migrationKeyEnv] as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
        \oauth\PendingDek::$dek = null;
        parent::tearDown();
    }

    private function rawRow(string $table, string $key): string
    {
        return (string) \store\get($table, $key);
    }

    private function newUser(string $email, string $name = 'Jan Kowalski'): User
    {
        $_SESSION['user_email'] = $email;
        $user = new User();
        $user->data->email = $email;
        $user->data->name = $name;
        $user->data->address = 'Rynek 1, Kraków';
        $user->data->msisdn = '600100200';
        return $user;
    }

    private function newApp(string $id, string $email): Application
    {
        $json = json_encode([
            'id' => $id, 'date' => '2026-11-01T10:00:00', 'added' => '2026-11-01T10:05:00', 'status' => 'draft',
            'user' => ['email' => $email, 'name' => 'Jan Kowalski', 'address' => 'Rynek 1, Kraków'],
            'address' => ['address' => 'ul. Długa 5, Kraków', 'city' => 'Kraków', 'lat' => 50.06, 'lng' => 19.94],
            'carInfo' => ['plateId' => 'KR12345'], 'userComment' => 'Auto na przejściu', 'privateComment' => 'notatka',
            'statusHistory' => [], 'comments' => [], 'extensions' => [],
        ]);
        return Application::withJson($json, $email);
    }

    /* ---- crypto v2 ---- */

    public function testV2RoundTripAndBinding(): void
    {
        $key = random_bytes(32);
        $cipher = \crypto\encodeV2('Jan Kowalski', $key, 'user:a@b:name');

        self::assertTrue(\crypto\isV2($cipher));
        self::assertSame('Jan Kowalski', \crypto\decodeV2($cipher, $key, 'user:a@b:name'));
        self::assertNotSame($cipher, \crypto\encodeV2('Jan Kowalski', $key, 'user:a@b:name'), 'losowy nonce');

        foreach ([[random_bytes(32), 'user:a@b:name'], [$key, 'user:a@b:address']] as [$wrongKey, $wrongAad]) {
            try {
                \crypto\decodeV2($cipher, $wrongKey, $wrongAad);
                self::fail('zły klucz albo AAD musi być odrzucony');
            } catch (\crypto\DecodingException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testKeyFromB64AcceptsOnly32Bytes(): void
    {
        $b64 = rtrim(strtr(base64_encode($this->userKey), '+/', '-_'), '=');
        self::assertSame($this->userKey, \crypto\keyFromB64($b64));
        self::assertNull(\crypto\keyFromB64('abc'));
        self::assertNull(\crypto\keyFromB64(null));
        self::assertNull(\crypto\keyFromB64(str_repeat('A', 44) . '!'));
    }

    /* ---- user_keys ---- */

    public function testUnlockCreatesOneDekAndRejectsWrongKey(): void
    {
        $dek = \userkey\unlock(self::EMAIL, $this->userKey);
        Keyring::clear();

        self::assertSame($dek, \userkey\unlock(self::EMAIL, $this->userKey), 'ten sam DEK przy kolejnym logowaniu');
        $wrapped = \userkey\row(self::EMAIL)['wrapped_dek'];

        $this->expectException(\userkey\InvalidKeyException::class);
        try {
            \userkey\unlock(self::EMAIL, random_bytes(32));
        } finally {
            self::assertSame($wrapped, \userkey\row(self::EMAIL)['wrapped_dek'], 'zły klucz nie tworzy nowego DEK');
        }
    }

    public function testNewAccountIsMigratedAtOnceAccountWithDataIsPending(): void
    {
        \userkey\unlock(self::EMAIL, $this->userKey);
        self::assertTrue(\userkey\isMigrated(self::EMAIL));

        $_SESSION['user_id'] = self::UID;
        \user\save($this->newUser(self::OTHER));
        \userkey\unlock(self::OTHER, $this->userKey);
        self::assertTrue(\userkey\hasKey(self::OTHER));
        self::assertFalse(\userkey\isMigrated(self::OTHER));
    }

    public function testDisabledFlagIgnoresKeys(): void
    {
        putenv('USER_KEYS=0');
        self::assertFalse(\userkey\hasKey(self::EMAIL));
    }

    public function testKeysNeverLandInTheSession(): void
    {
        $_SESSION['user_id'] = self::UID;
        $_SESSION['user_email'] = self::EMAIL;
        $dek = \userkey\unlock(self::EMAIL, $this->userKey, self::UID);
        \user\save($this->newUser(self::EMAIL));

        $session = serialize($_SESSION);
        foreach ([$dek, $this->userKey, base64_encode($dek), bin2hex($dek)] as $secret) {
            self::assertStringNotContainsString($secret, $session);
        }
    }

    /* ---- User / Application v2 ---- */

    public function testUserV2RoundTripWithoutPlaintextAtRest(): void
    {
        \userkey\unlock(self::EMAIL, $this->userKey);
        \user\save($this->newUser(self::EMAIL));

        $raw = $this->rawRow('users', self::EMAIL);
        self::assertStringContainsString('"encrypted":"v2"', $raw);
        foreach (['Kowalski', 'Rynek', '600100200'] as $plain) {
            self::assertStringNotContainsString($plain, $raw);
        }
        self::assertSame('Jan Kowalski', \user\get(self::EMAIL)->data->name);

        Keyring::clear();
        $this->expectException(\userkey\KeyRequiredException::class);
        \user\get(self::EMAIL);
    }

    public function testRecordsLoadedWithoutKeyAreSavedByteIdentical(): void
    {
        \userkey\unlock(self::EMAIL, $this->userKey);
        \user\save($this->newUser(self::EMAIL));
        \app\save($this->newApp('w1-passthrough', self::EMAIL));
        $userBefore = $this->rawRow('users', self::EMAIL);
        $appBefore = $this->rawRow('applications', 'w1-passthrough');
        Keyring::clear();

        \user\save(\user\get(self::EMAIL, dontDecode: true));
        $app = \app\get('w1-passthrough');
        self::assertTrue((bool) $app->isEncrypted());
        \app\save($app);

        self::assertSame($userBefore, $this->rawRow('users', self::EMAIL));
        $after = json_decode($this->rawRow('applications', 'w1-passthrough'), true);
        $before = json_decode($appBefore, true);
        foreach (['user', 'address', 'userComment', 'privateComment', 'encrypted'] as $field) {
            self::assertSame($before[$field], $after[$field], $field);
        }
    }

    public function testDekOfAnotherUserDoesNotOpenOrReencrypt(): void
    {
        \userkey\unlock(self::EMAIL, $this->userKey);
        \app\save($this->newApp('w1-owner-app', self::EMAIL));
        $before = json_decode($this->rawRow('applications', 'w1-owner-app'), true);
        Keyring::clear();

        \userkey\unlock(self::OTHER, random_bytes(32)); // zalogowany ktoś inny, ze swoim kluczem
        $app = \app\get('w1-owner-app');
        self::assertTrue((bool) $app->isEncrypted());
        self::assertTrue(\crypto\isV2($app->userComment));
        \app\save($app);

        self::assertSame($before['userComment'], json_decode($this->rawRow('applications', 'w1-owner-app'), true)['userComment']);
    }

    public function testCiphertextIsBoundToItsReport(): void
    {
        \userkey\unlock(self::EMAIL, $this->userKey);
        \app\save($this->newApp('w1-a', self::EMAIL));
        \app\save($this->newApp('w1-b', self::EMAIL));
        $a = json_decode($this->rawRow('applications', 'w1-a'), true);
        $b = json_decode($this->rawRow('applications', 'w1-b'), true);
        $b['userComment'] = $a['userComment']; // podmiana szyfrogramu między zgłoszeniami
        \store\prepare('UPDATE applications SET value = :v WHERE key = :k')->execute([':v' => json_encode($b), ':k' => 'w1-b']);

        $app = \app\get('w1-b');
        self::assertTrue((bool) $app->isEncrypted(), 'AAD nie pasuje → zgłoszenie zostaje zamknięte');
        self::assertSame('Auto na przejściu', \app\get('w1-a')->userComment);
    }

    /* ---- migracja ---- */

    private function seedV1Account(): void
    {
        $_SESSION['user_id'] = self::UID;
        $_SESSION['user_email'] = self::EMAIL;
        \user\save($this->newUser(self::EMAIL));
        \app\save($this->newApp('w1-v1-app', self::EMAIL));
        self::assertTrue((json_decode($this->rawRow('users', self::EMAIL))->encrypted ?? null) === true);
    }

    public function testMigrationDecryptsV1AndReencryptsAsV2(): void
    {
        $this->seedV1Account();
        $v1User = $this->rawRow('users', self::EMAIL);
        $v1App = $this->rawRow('applications', 'w1-v1-app');
        foreach ([$v1User, $v1App] as $raw) { // przed migracją też nie ma jawnych danych, jest szyfrogram z UID-u
            self::assertStringNotContainsString('Rynek', $raw);
            self::assertStringNotContainsString('v2.', $raw);
        }
        $dek = \userkey\unlock(self::EMAIL, $this->userKey);
        self::assertFalse(\userkey\isMigrated(self::EMAIL));

        $result = \userkey\migrateUser(self::EMAIL, self::UID, $dek);

        self::assertSame(['user' => 1, 'apps' => 1, 'skipped' => 0, 'migrated' => true], $result);
        self::assertSame(self::UID, $_SESSION['user_id'], 'sesja przywrócona');
        foreach ([$this->rawRow('users', self::EMAIL), $this->rawRow('applications', 'w1-v1-app')] as $raw) {
            self::assertStringContainsString('"encrypted":"v2"', $raw);
            self::assertStringNotContainsString('Rynek', $raw);
        }

        // sam klucz użytkownika, bez UID-u, otwiera te same dane
        Keyring::clear();
        $_SESSION['user_id'] = null;
        \userkey\unlock(self::EMAIL, $this->userKey);
        self::assertSame('Rynek 1, Kraków', (new User($this->rawRow('users', self::EMAIL)))->data->address);
        $app = \app\get('w1-v1-app');
        self::assertSame('Auto na przejściu', $app->userComment);
        self::assertSame('notatka', $app->privateComment);
        self::assertSame('ul. Długa 5, Kraków', $app->address->address);
    }

    public function testMigratedAccountRejectsV1Writes(): void
    {
        $this->seedV1Account();
        \userkey\migrateUser(self::EMAIL, self::UID, \userkey\unlock(self::EMAIL, $this->userKey));

        $_SESSION['user_id'] = 'uid-not-relevant';
        $this->expectException(\userkey\KeyRequiredException::class);
        Keyring::clear();
        \app\save($this->newApp('w1-new-v1', self::EMAIL)); // bez klucza nie wolno już pisać v1
    }

    public function testNightlyQueueMigratesAndForgetsThePair(): void
    {
        putenv('MIGRATION_KEY=' . base64_encode(random_bytes(32)));
        $this->seedV1Account();
        \userkey\unlock(self::EMAIL, $this->userKey, self::UID); // logowanie nową wersją
        self::assertTrue(\userkey\isQueued(self::EMAIL));
        Keyring::clear();
        $_SESSION = [];

        $totals = \userkey\processQueue();

        self::assertSame(1, $totals['users']);
        self::assertTrue(\userkey\isMigrated(self::EMAIL));
        $left = \store\prepare('SELECT count(*) FROM key_migrations WHERE email = :e');
        $left->execute([':e' => self::EMAIL]);
        self::assertSame(0, (int) $left->fetchColumn(), 'para (UID, DEK) skasowana po migracji');
    }

    public function testNightlyQueueForgetsThePairEvenWhenReportsAreSkipped(): void
    {
        putenv('MIGRATION_KEY=' . base64_encode(random_bytes(32)));
        $this->seedV1Account();
        \app\save($this->newApp('w1-other-uid', self::EMAIL));
        $_SESSION['user_id'] = 'some-other-uid'; // zgłoszenie zaszyfrowane innym UID – nie da się go odczytać
        $app = $this->newApp('w1-unreadable', self::EMAIL);
        \app\save($app);
        $before = $this->rawRow('applications', 'w1-unreadable');
        \userkey\unlock(self::EMAIL, $this->userKey, self::UID);
        Keyring::clear();
        $_SESSION = [];

        $totals = \userkey\processQueue();

        self::assertSame(1, $totals['skipped']);
        self::assertFalse(\userkey\isMigrated(self::EMAIL), 'konto czeka na kolejne logowanie');
        self::assertFalse(\userkey\isQueued(self::EMAIL), 'para (UID, DEK) nie zostaje pod MIGRATION_KEY');
        self::assertSame($before, $this->rawRow('applications', 'w1-unreadable'), 'nieczytelne zgłoszenie bez zmian');
        \userkey\unlock(self::EMAIL, $this->userKey, self::UID);
        self::assertTrue(\userkey\isQueued(self::EMAIL), 'kolejne żądanie z kluczem kolejkuje konto ponownie');
    }

    public function testCorruptReportDoesNotBlockTheRest(): void
    {
        $this->seedV1Account();
        foreach (['w1-corrupt', 'w1-healthy'] as $id) {
            \app\save($this->newApp($id, self::EMAIL));
        }
        $corrupt = json_decode($this->rawRow('applications', 'w1-corrupt'), true);
        $corrupt['user'] = 'AAAA'; // skrót klucza pasuje, szyfrogram nie
        $corrupt = json_encode($corrupt);
        \store\prepare('UPDATE applications SET value = :v WHERE key = :k')->execute([':v' => $corrupt, ':k' => 'w1-corrupt']);

        $result = \userkey\migrateUser(self::EMAIL, self::UID, \userkey\unlock(self::EMAIL, $this->userKey));

        self::assertSame(['user' => 1, 'apps' => 2, 'skipped' => 1, 'migrated' => false], $result);
        self::assertStringContainsString('"encrypted":"v2"', $this->rawRow('applications', 'w1-healthy'));
        self::assertSame($corrupt, $this->rawRow('applications', 'w1-corrupt'));
    }

    public function testPendingAccountIsQueuedOnce(): void
    {
        putenv('MIGRATION_KEY=' . base64_encode(random_bytes(32)));
        $this->seedV1Account();
        \userkey\unlock(self::EMAIL, $this->userKey, self::UID);
        $first = \store\prepare('SELECT created_at FROM key_migrations WHERE email = :e');
        $first->execute([':e' => self::EMAIL]);
        $created = $first->fetchColumn();

        \userkey\unlock(self::EMAIL, $this->userKey, self::UID);

        $rows = \store\prepare('SELECT created_at FROM key_migrations WHERE email = :e');
        $rows->execute([':e' => self::EMAIL]);
        self::assertSame([$created], $rows->fetchAll(\PDO::FETCH_COLUMN), 'jeden wpis, nie nadpisywany przy każdym żądaniu');
    }

    public function testForgetRemovesKeyAndQueue(): void
    {
        putenv('MIGRATION_KEY=' . base64_encode(random_bytes(32)));
        $this->seedV1Account();
        \userkey\unlock(self::EMAIL, $this->userKey, self::UID);

        \userkey\forget(self::EMAIL);

        self::assertNull(\userkey\row(self::EMAIL));
        $left = \store\prepare('SELECT count(*) FROM key_migrations WHERE email = :e');
        $left->execute([':e' => self::EMAIL]);
        self::assertSame(0, (int) $left->fetchColumn());
    }

    /* ---- MCP ---- */

    public function testOauthIdsFromBeforeW1WorkButStoredHashesAreNotIds(): void
    {
        $codes = new \oauth\AuthCodeRepository();
        $tokens = new \oauth\RefreshTokenRepository();
        $insert = function (string $id): void {
            \store\prepare("INSERT INTO oauth_auth_codes (id, revoked, expires_at) VALUES (:i, 0, '2099-01-01')")->execute([':i' => $id]);
            \store\prepare("INSERT INTO oauth_refresh_tokens (id, client_id, user_id, revoked, expires_at)
                VALUES (:i, 'c', 'u', 0, '2099-01-01')")->execute([':i' => $id]);
        };
        $legacy = bin2hex(random_bytes(40)); // league: 80 znaków
        $new = bin2hex(random_bytes(40));
        $insert($legacy);
        $insert(\oauth\tokenHash($new));

        foreach ([$legacy, $new] as $id) {
            self::assertFalse($codes->isAuthCodeRevoked($id));
            self::assertFalse($tokens->isRefreshTokenRevoked($id));
        }
        self::assertTrue($codes->isAuthCodeRevoked(\oauth\tokenHash($new)));
        self::assertTrue($tokens->isRefreshTokenRevoked(\oauth\tokenHash($new)));

        foreach ([$legacy, $new] as $id) {
            $codes->revokeAuthCode($id);
            $tokens->revokeRefreshToken($id);
            self::assertTrue($codes->isAuthCodeRevoked($id));
            self::assertTrue($tokens->isRefreshTokenRevoked($id));
        }
    }

    public function testMcpCarriesTheDekThroughCodeTokenAndRefresh(): void
    {
        \store\prepare('REPLACE INTO oauth_users (user_id, user_email, updated_at) VALUES (:u, :e, :t)')
            ->execute([':u' => self::UID, ':e' => self::EMAIL, ':t' => date('c')]);
        $dek = \userkey\unlock(self::EMAIL, $this->userKey); // zgoda w sesji web z kluczem
        $client = new \oauth\ClientEntity('client-1', 'Test', 'https://example.com/cb');

        $code = new \oauth\AuthCodeEntity();
        $code->setIdentifier('code-secret');
        $code->setUserIdentifier(self::UID);
        $code->setClient($client);
        $code->setExpiryDateTime(new \DateTimeImmutable('+10 minutes'));
        (new \oauth\AuthCodeRepository())->persistNewAuthCode($code);
        Keyring::clear();

        $stored = \store\prepare('SELECT id FROM oauth_auth_codes WHERE id = :h');
        $stored->execute([':h' => \oauth\tokenHash('code-secret')]);
        self::assertNotFalse($stored->fetchColumn(), 'w bazie tylko skrót kodu');

        // /oauth/token: wymiana kodu
        self::assertFalse((new \oauth\AuthCodeRepository())->isAuthCodeRevoked('code-secret'));
        $access = (new \oauth\AccessTokenRepository())->getNewToken($client, [], self::UID);
        $access->setIdentifier('access-secret');
        $access->setExpiryDateTime(new \DateTimeImmutable('+1 hour'));
        (new \oauth\AccessTokenRepository())->persistNewAccessToken($access);
        $refresh = new \oauth\RefreshTokenEntity();
        $refresh->setIdentifier('refresh-secret');
        $refresh->setAccessToken($access);
        $refresh->setExpiryDateTime(new \DateTimeImmutable('+30 days'));
        (new \oauth\RefreshTokenRepository())->persistNewRefreshToken($refresh);
        \oauth\PendingDek::$dek = null;

        self::assertSame($dek, \oauth\validateAccessToken('access-secret')['dek']);
        self::assertFalse((new \oauth\RefreshTokenRepository())->isRefreshTokenRevoked('refresh-secret'));
        self::assertSame($dek, \oauth\PendingDek::$dek, 'odświeżenie odwija DEK dla nowej pary');

        $leak = \store\prepare('SELECT count(*) FROM oauth_refresh_tokens WHERE id = :id OR access_token_id = :at');
        $leak->execute([':id' => 'refresh-secret', ':at' => 'access-secret']);
        self::assertSame(0, (int) $leak->fetchColumn(), 'surowe identyfikatory tokenów nie trafiają do bazy');
    }
}
