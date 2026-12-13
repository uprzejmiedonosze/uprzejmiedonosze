<?PHP namespace app;

require(__DIR__ . '/../dataclasses/Application.php');
use cache\Type;

const TABLE = 'applications';

function get(string $appId): Application {
    if(!$appId){
        throw new \Exception("Próba pobrania zgłoszenia bez podania numeru");
    }
    @setSentryTag("appId", $appId);

    $stmt = \store\prepare(
        'SELECT value, email FROM ' . TABLE . ' WHERE key = :key;'
    );
    $stmt->bindValue(':key', $appId, \PDO::PARAM_STR);
    $stmt->execute();

    $row = $stmt->fetch(\PDO::FETCH_NUM);
    if(!$row){
        throw new \Exception("Próba pobrania nieistniejącego zgłoszenia '$appId'", 404);
    }
    $application = Application::withJson($row[0], $row[1]);
    return $application;
}

function save(Application $application): Application{
    @setSentryTag("appId", $application->id);
    if($application->status !== 'draft' && $application->status !== 'ready') {
        if(!$application->hasNumber()) {
            $appNumber = nextNumber($application->email);
            $application->seq = $appNumber;
            $application->number = 'UD/' . $application->user->number . '/' . $appNumber;
        }
    }
    $queryString = "REPLACE INTO " . TABLE . "(key, value, email, plateId) VALUES (:key, :value, :email, upper(:plateId));";
    $stmt = \store\prepare($queryString);

    $encoded = $application->encode();
    $plateId = $application->carInfo->plateId ?? null;
    $previousStatus = storedStatus($application->id);

    $stmt->bindParam(':key', $application->id, \PDO::PARAM_STR);
    $stmt->bindParam(':value', $encoded, \PDO::PARAM_STR);
    $stmt->bindParam(':email', $application->email, \PDO::PARAM_STR);
    $stmt->bindParam(':plateId', $plateId, \PDO::PARAM_STR);
    $stmt->execute();

    if ($plateId) {
        $cleanPlateId = \recydywa\cleanPlateId($plateId);
        \cache\delete(type::AppsByPlate, $cleanPlateId);
        // Only after the write: a counter dropped earlier can be rebuilt from the old row by a
        // concurrent request, and the persisted one never expires. The plate itself can change
        // only in statuses that are not counted, so the status is all that matters here.
        if ($previousStatus !== $application->status)
            \recydywa\delete($plateId);
    }
    // status counters on /app/list; status changes also happen outside the user's session (MailGun, webhooks)
    \cache\delete(Type::UserStats, $application->email);

    return $application;
}

function storedStatus(string $appId): ?string {
    $stmt = \store\prepare("SELECT json_extract(value, '$.status') FROM " . TABLE . " WHERE key = :key;");
    $stmt->bindValue(':key', $appId, \PDO::PARAM_STR);
    $stmt->execute();
    $status = $stmt->fetchColumn();
    return $status === false ? null : $status;
}

/** Removes the row and every cached or persisted count that included it. */
function delete(Application $application): void {
    \store\delete(TABLE, $application->id);
    \cache\delete(Type::UserStats, $application->email);

    $plateId = $application->carInfo->plateId ?? null;
    if ($plateId) {
        \cache\delete(Type::AppsByPlate, \recydywa\cleanPlateId($plateId));
        \recydywa\delete($plateId);
    }
}

/**
 * Marks contextImage->galleryReady = true directly in the stored JSON,
 * bypassing encode()/decode() entirely. Safe to call in any session context
 * since it never touches encrypted fields.
 */
function markGalleryReady(string $appId, ?string $plateId = null): void {
    $sql = "UPDATE " . TABLE . "
            SET value = json_set(value, '$.contextImage.galleryReady', json('true'))
            WHERE key = :key";
    $stmt = \store\prepare($sql);
    $stmt->bindParam(':key', $appId, \PDO::PARAM_STR);
    $stmt->execute();

    if ($plateId) {
        $cleanPlateId = \recydywa\cleanPlateId($plateId);
        \cache\delete(Type::AppsByPlate, $cleanPlateId);
    }
}

function checkId(string $appId): bool {
    $json = \store\get(TABLE, $appId);
    return is_string($json);
}

function sent(int $daysAgo=31): array {
    $olderThan = date('Y-m-d\TH:i:s', strtotime("-$daysAgo days"));
    $sql = <<<SQL
        select key, value, email
        from applications
        where email = :email
            and json_extract(value, '$.status') in ('confirmed-waiting', 'confirmed-waitingE', 'confirmed-sm')
            and json_extract(value, '$.sent') is not null
        order by json_extract(value, '$.seq') desc,
            json_extract(value, '$.added') desc
    SQL;
    $stmt = \store\prepare($sql);
    $stmt->bindValue(':email', \user\currentEmail());
    $stmt->execute();

    $apps = Array();

    while ($row = $stmt->fetch(\PDO::FETCH_NUM, \PDO::FETCH_ORI_NEXT)) {
        $app = Application::withJson($row[1], $row[2]);
        if ($app->sent->date < $olderThan)
            $apps[$row[0]] = $app;
    }

    usort($apps, function ($left, $right) {
        if($left->sent->to > $right->sent->to) return 1;
        if($left->sent->to < $right->sent->to) return -1;
        if($left->sent->date > $right->sent->date) return 1;
        if($left->sent->date < $right->sent->date) return -1;
        if($left->seq > $right->seq) return 1;
        if($left->seq < $right->seq) return -1;
        return 0;
    });

    return $apps;
}

function nextNumber(string $email): int{
    log_debug("nextNumber $email");
    $sql = <<<SQL
        select max(json_extract(value, '$.seq'))
        from applications
        where email = :email;
    SQL;
    $stmt = \store\prepare($sql);
    $stmt->bindValue(':email', $email);
    $stmt->execute();

    $ret = $stmt->fetch(\PDO::FETCH_NUM);
    if(!isset($ret[0])) {
        return 1;
    }
    $number = intval($ret[0]);
    return $number + 1;
}

function byPlate(string $plateId, bool $withCache=true): array|null {
    $plateId = trim(strtoupper($plateId));
    $cleanPlateId = \recydywa\cleanPlateId($plateId);
    $cache = \cache\get(Type::AppsByPlate, $cleanPlateId);
    if($cache && $withCache){
        return $cache;
    }

    $sql = <<<SQL
        select value, email
        from applications 
        where json_extract(value, '$.status') not in ('archived', 'ready', 'draft', 'confirmed', 'sending', 'sending-failed', 'sending-problem')
            and plateId in (:plateId, :cleanPlateId)
        order by json_extract(value, '$.date') desc;
    SQL;

    $stmt = \store\prepare($sql);
    $stmt->bindValue(':plateId', $plateId);
    $stmt->bindValue(':cleanPlateId', $cleanPlateId);
    $stmt->execute();

    $apps = $stmt->fetchAll(\PDO::FETCH_FUNC,
        fn($json, $email) => Application::withJson($json, $email));

    \cache\set(Type::AppsByPlate, $cleanPlateId, $apps);
    return $apps;
}

function byNumber($number, $apiToken){
    if(empty($apiToken) || !hash_equals(API_TOKEN, $apiToken)){
        throw new \Exception('Dostęp zabroniony');
    }
    $sql = <<<SQL
        select value, email
        from applications
        where lower(json_extract(value, '$.number')) = lower(:number)
        limit 1;
SQL;

    $stmt = \store\prepare($sql);
    $stmt->bindValue(':number', $number);
    $stmt->execute();

    $row = $stmt->fetch(\PDO::FETCH_NUM);
    if (!$row) {
        throw new \Exception("Nie znaleziono zgłoszenia o numerze $number", 404);
    }

    return Application::withJson($row[0], $row[1]);
}
