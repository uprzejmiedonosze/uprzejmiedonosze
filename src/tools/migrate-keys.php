<?PHP namespace admin;

// W1: nocna migracja kont z kolejki key_migrations (v1 → v2), patrz src/inc/UserKeys.php.
// Wpis trafia do kolejki przy logowaniu nową wersją web/appki; po migracji jest kasowany.

date_default_timezone_set('Europe/Warsaw');

require(__DIR__ . '/../../vendor/autoload.php');
require(__DIR__ . '/../inc/include.php');

if (!\userkey\enabled()) {
    echo date('Y-m-d H:i:s') . " — migrate-keys: USER_KEYS wyłączone\n";
    exit(0);
}
if (!\userkey\migrationKey()) {
    \log_error('migrate-keys: brak MIGRATION_KEY albo zła długość (wymagane 32 B w base64) – konta zostają na v1');
    exit(1);
}

$_SESSION = [];
$totals = \userkey\processQueue();
echo date('Y-m-d H:i:s') . ' — migrate-keys: ' . json_encode($totals) . "\n";
\telemetry\log('cron_migrate_keys', null, ['status' => $totals['failed'] ? 'partial' : 'success'] + $totals);
