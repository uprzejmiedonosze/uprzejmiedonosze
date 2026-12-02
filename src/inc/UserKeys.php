<?PHP namespace userkey;

require_once(__DIR__ . '/Crypto.php');

/*
 * W1 (docs/plans/2026-12-02-w1-klucze-uzytkownikow.md): dane osobowe szyfruje losowy klucz danych (DEK) użytkownika.
 * DEK leży w bazie wyłącznie owinięty kluczem użytkownika K_u, który przechowuje Firestore (udKeys/{uid}) i podaje
 * klient: web w ciasteczku COOKIE, appka w nagłówku HEADER, MCP przez token (src/inc/oauth/Repositories.php).
 * K_u i DEK żyją tylko w pamięci jednego żądania (Keyring) – nigdy w $_SESSION, logach ani komunikatach błędów.
 */

const TABLE = 'user_keys';
const MIGRATIONS = 'key_migrations';
const HEADER = 'X-UD-Key';

/** Zły klucz (nie otwiera DEK tego konta). */
class InvalidKeyException extends \RuntimeException {
    public function __construct() {
        parent::__construct('Nieprawidłowy klucz szyfrowania danych – zaloguj się ponownie.', 403);
    }
}

/** Rekord jest zaszyfrowany kluczem użytkownika, a żądanie go nie niesie. */
class KeyRequiredException extends \RuntimeException {
    public function __construct() {
        parent::__construct('Twoje dane są zaszyfrowane kluczem z Twojego konta – zaloguj się ponownie, aby je odblokować.', 401);
    }
}

/** DEK odblokowane w tym żądaniu, po e-mailu właściciela. Tylko pamięć procesu. */
final class Keyring {
    /** @var array<string,string> */
    private static array $deks = [];

    public static function set(string $email, #[\SensitiveParameter] string $dek): void {
        self::$deks[$email] = $dek;
    }

    public static function get(?string $email): ?string {
        return $email ? (self::$deks[$email] ?? null) : null;
    }

    public static function clear(): void {
        self::$deks = [];
    }
}

/** Flaga wdrożenia: bez niej klucze są ignorowane i wszystko działa jak v1. */
function enabled(): bool {
    return getenv('USER_KEYS') === '1';
}

/** Dev/emulator nie ma Firestore: stały klucz deweloperski zamiast K_u. */
function devKey(): string {
    return hash('sha256', 'ud-dev-user-key', true);
}

/** K_u przedstawiony przez klienta albo (tylko dev) klucz deweloperski. */
function keyFromClient(#[\SensitiveParameter] ?string $b64): ?string {
    return \crypto\keyFromB64($b64) ?? (\isDev() ? devKey() : null);
}

function row(string $email): ?array {
    $stmt = \store\prepare('SELECT email, wrapped_dek, created_at, migrated_at FROM ' . TABLE . ' WHERE email = :e');
    $stmt->execute([':e' => $email]);
    return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
}

/** Konto ma już klucz, więc jego rekordy mogą być v2 – klient bez klucza ich nie odczyta. */
function hasKey(?string $email): bool {
    return $email && enabled() && row($email) !== null;
}

/** Wszystkie rekordy konta są v2; zapis v1 jest odtąd błędem. */
function isMigrated(?string $email): bool {
    if (!$email || !enabled()) {
        return false;
    }
    return !empty(row($email)['migrated_at'] ?? null);
}

/** 'none' (brak klucza), 'pending' (są jeszcze rekordy v1) albo 'migrated'. */
function status(string $email): string {
    if (!enabled() || !($row = row($email))) {
        return 'none';
    }
    return $row['migrated_at'] ? 'migrated' : 'pending';
}

/**
 * Otwiera DEK konta kluczem K_u i wkłada go do Keyring. Gdy konto nie ma jeszcze klucza, tworzy DEK (jeden na
 * konto: INSERT OR IGNORE + ponowny odczyt, więc równoległe logowania dostaną ten sam). Zły K_u to błąd 403 –
 * nigdy nowy klucz. Z $uid konto z danymi v1 trafia do kolejki nocnej migracji (raz, nie przy każdym żądaniu).
 */
function unlock(string $email, #[\SensitiveParameter] string $userKey, ?string $uid = null): string {
    $row = row($email);
    if (!$row) {
        $dek = random_bytes(\crypto\KEY_BYTES);
        $nothingToMigrate = \store\get('users', $email) === null;
        $stmt = \store\prepare('INSERT OR IGNORE INTO ' . TABLE
            . ' (email, wrapped_dek, created_at, migrated_at) VALUES (:e, :w, :now, :m)');
        $stmt->execute([
            ':e' => $email,
            ':w' => \crypto\encodeV2($dek, $userKey, "dek:$email"),
            ':now' => date(DT_FORMAT),
            ':m' => $nothingToMigrate ? date(DT_FORMAT) : null,
        ]);
        $row = row($email);
    }
    try {
        $dek = \crypto\decodeV2($row['wrapped_dek'], $userKey, "dek:$email");
    } catch (\crypto\DecodingException) {
        throw new InvalidKeyException();
    }
    Keyring::set($email, $dek);
    if ($uid && empty($row['migrated_at']) && !isQueued($email)) {
        enqueueMigration($email, $uid, $dek);
    }
    return $dek;
}

function isQueued(string $email): bool {
    $stmt = \store\prepare('SELECT 1 FROM ' . MIGRATIONS . ' WHERE email = :e');
    $stmt->execute([':e' => $email]);
    return (bool) $stmt->fetchColumn();
}

function migrationKey(): ?string {
    $b64 = getenv('MIGRATION_KEY') ?: '';
    $key = base64_decode($b64, true);
    return ($key !== false && strlen($key) === \crypto\KEY_BYTES) ? $key : null;
}

/** Para (UID, DEK) dla nocnej migracji, owinięta MIGRATION_KEY. Bez klucza w env – tylko migracja przyciskiem. */
function enqueueMigration(string $email, string $uid, #[\SensitiveParameter] string $dek): void {
    $key = migrationKey();
    if (!$key) {
        return;
    }
    $payload = json_encode(['uid' => $uid, 'dek' => base64_encode($dek)]);
    $stmt = \store\prepare('INSERT OR IGNORE INTO ' . MIGRATIONS . ' (email, payload, created_at) VALUES (:e, :p, :now)');
    $stmt->execute([
        ':e' => $email,
        ':p' => \crypto\encodeV2($payload, $key, "migration:$email"),
        ':now' => date(DT_FORMAT),
    ]);
}

/**
 * Przepisuje wszystkie rekordy konta z v1 (klucz z UID) na v2 (DEK) i oznacza konto jako zmigrowane, kasując wpis
 * kolejki. Rekordy, których nie da się odczytać ani v1, ani v2, zostają bez zmian i blokują oznaczenie konta.
 *
 * @return array{user:int, apps:int, skipped:int, migrated:bool}
 * @SuppressWarnings(PHPMD.Superglobals)
 */
function migrateUser(string $email, string $uid, #[\SensitiveParameter] string $dek): array {
    $prev = ['user_id' => $_SESSION['user_id'] ?? null, 'user_email' => $_SESSION['user_email'] ?? null];
    $_SESSION['user_id'] = $uid; // v1: klucz z UID do odczytu
    $_SESSION['user_email'] = $email;
    Keyring::set($email, $dek);
    $stats = ['user' => 0, 'apps' => 0, 'skipped' => 0, 'migrated' => false];
    try {
        $json = \store\get('users', $email);
        if ($json !== null) {
            $user = new \user\User($json);
            \user\save($user);
            $stats['user'] = 1;
        }

        $stmt = \store\prepare('SELECT key FROM applications WHERE email = :e');
        $stmt->execute([':e' => $email]);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $appId) {
            $done = \semaphore\withLock($appId, 'migrateKeys', function () use ($appId) {
                $app = \app\get($appId);
                if ($app->isEncrypted()) {
                    return false; // ani v1 z tym UID, ani v2 – zostawiamy
                }
                \app\save($app);
                return true;
            });
            $stats[$done ? 'apps' : 'skipped']++;
        }

        if ($stats['skipped'] === 0) {
            \store\prepare('UPDATE ' . TABLE . ' SET migrated_at = :now WHERE email = :e')
                ->execute([':now' => date(DT_FORMAT), ':e' => $email]);
            \store\prepare('DELETE FROM ' . MIGRATIONS . ' WHERE email = :e')->execute([':e' => $email]);
            $stats['migrated'] = true;
        }
    } finally {
        $_SESSION['user_id'] = $prev['user_id'];
        $_SESSION['user_email'] = $prev['user_email'];
        \user\resetCurrent();
    }
    return $stats;
}

/**
 * Nocna migracja kont z kolejki. Wpis jest kasowany po każdej próbie, także nieudanej: para (UID, DEK) nie może
 * leżeć pod MIGRATION_KEY dłużej niż do najbliższej nocy. Konto, które nie dało się w pełni przepisać, zostaje
 * „pending” – wraca do kolejki przy kolejnym logowaniu, a użytkownik ma przycisk.
 *
 * @return array<string,int> liczniki do logu
 */
function processQueue(int $limit = 500): array {
    $key = migrationKey();
    $totals = ['users' => 0, 'apps' => 0, 'skipped' => 0, 'failed' => 0];
    if (!$key) {
        return $totals;
    }
    $rows = \store\prepare('SELECT email, payload FROM ' . MIGRATIONS . ' ORDER BY created_at LIMIT :l');
    $rows->bindValue(':l', $limit, \PDO::PARAM_INT);
    $rows->execute();
    foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $email = $row['email'];
        try {
            $payload = json_decode(\crypto\decodeV2($row['payload'], $key, "migration:$email"), true, flags: JSON_THROW_ON_ERROR);
            $stats = migrateUser($email, $payload['uid'], base64_decode($payload['dek']));
            $totals['users'] += $stats['migrated'] ? 1 : 0;
            $totals['apps'] += $stats['apps'];
            $totals['skipped'] += $stats['skipped'];
            if ($stats['skipped']) {
                \log_info('migrate-keys ' . \logUserId($email) . ": pominięto {$stats['skipped']} zgłoszeń", true);
            }
        } catch (\Throwable $e) {
            $totals['failed']++;
            \log_error('migrate-keys ' . \logUserId($email) . ': ' . get_class($e));
        } finally {
            \store\prepare('DELETE FROM ' . MIGRATIONS . ' WHERE email = :e')->execute([':e' => $email]);
            Keyring::clear();
        }
    }
    return $totals;
}

/** Usunięcie konta: klucz i ewentualny wpis kolejki. */
function forget(string $email): void {
    \store\prepare('DELETE FROM ' . TABLE . ' WHERE email = :e')->execute([':e' => $email]);
    \store\prepare('DELETE FROM ' . MIGRATIONS . ' WHERE email = :e')->execute([':e' => $email]);
}

/* ---- ciasteczko z K_u (web) ---- */

/** `__Host-` wymaga Secure; dev działa po http. */
function cookieName(): string {
    return \isDev() ? 'ud_k' : '__Host-ud_k';
}

/**
 * Lax jak ciasteczko sesji: przy wejściu z linku w mailu klucz przychodzi razem z sesją. Ciasteczko samo niczego
 * nie autoryzuje (bez sesji nic nie otwiera), więc Strict dawałby tylko dodatkowe przekierowanie.
 */
function cookieHeader(#[\SensitiveParameter] ?string $userKeyB64): string {
    $value = $userKeyB64 ?? '';
    $ttl = $userKeyB64 === null ? 0 : SESSION_TTL_LOGGED_IN;
    return sprintf('%s=%s; Path=/; Max-Age=%d; HttpOnly; SameSite=Lax%s',
        cookieName(), $value, $ttl, \isDev() ? '' : '; Secure');
}

/**
 * Migracja na żądanie użytkownika (przycisk na koncie, web i appka): UID z bieżącego logowania, DEK z klucza
 * w tym żądaniu – bez kopii owiniętej MIGRATION_KEY.
 *
 * @return array{status:string, user:int, apps:int, skipped:int, migrated:bool}
 */
function migrateNow(string $email, ?string $uid): array {
    $dek = Keyring::get($email) ?? throw new KeyRequiredException();
    if (!$uid) {
        throw new KeyRequiredException();
    }
    $stats = migrateUser($email, $uid, $dek);
    return ['status' => status($email)] + $stats;
}
