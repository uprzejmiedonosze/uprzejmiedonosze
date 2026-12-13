<?PHP namespace recydywa;
require(__DIR__ . '/../dataclasses/Recydywa.php');
require(__DIR__ . '/RecydywaSuggestion.php');

use app\Application;
use cache\Type;
use JSONObject;

const TABLE = 'recydywa';

/**
 * Returns the number of applications per specified $plate.
 */
function get(string $plateId, bool $withCache=true): Recydywa {
    $cleanPlateId = \recydywa\cleanPlateId($plateId);
    $cached = \cache\get(Type::Recydywa, $cleanPlateId);
    if ($cached && $withCache)
        return $cached;
    
    $recydywaJson = \store\get(TABLE, "$cleanPlateId v2");
    if($recydywaJson)
        return new Recydywa($recydywaJson);

    return update($cleanPlateId);
}

/**
 * Recalculates recydywa.
 */
function update(string $plateId): Recydywa {
    $cleanPlateId = cleanPlateId($plateId);
    // the result is persisted without expiry, so don't build it from the 24 h list cache
    $apps = \app\byPlate($cleanPlateId, withCache: false);
    $recydywa = Recydywa::withApps($apps);
    // persist before queueing: the shorter the gap after the read, the less likely a concurrent
    // change invalidates the counter before this (then outdated) value is written
    set($cleanPlateId, $recydywa);

    if ($recydywa->usersCnt > 1)
        foreach($apps as $app)
            \queue\produce($app->id);

    return $recydywa;
}

function set(string $plateId, Recydywa $recydywa) {
    $cleanPlateId = cleanPlateId($plateId);
    // 30 days (memcached's max relative TTL): the cache is a copy of the
    // SQLite row, and a never-expiring entry per plate filled memcached.
    \cache\set(type:Type::Recydywa, key:$cleanPlateId, value:$recydywa, flag:0, expire:30 * 24 * 60 * 60);
    \store\set(TABLE, "$cleanPlateId v2", json_encode($recydywa));
}

function delete(string $plateId) {
    $cleanPlateId = cleanPlateId($plateId);
    \cache\delete(Type::Recydywa, $cleanPlateId);
    \store\delete(TABLE, "$cleanPlateId v2");
}

/** $current — zgłoszenie, do którego komentarza ma trafić sugestia; bez niego sugestii nie ma. */
function getDetailed(string $plateId, ?Application $current = null): JSONObject {
    $sql = <<<SQL
    select json_extract(value, '$.status'),
        json_extract(value, '$.externalId'),
        email,
        json_extract(value, '$.smCity'),
        json_extract(value, '$.stopAgresji'),
        json_extract(value, '$.date'),
        json_extract(value, '$.number'),
        json_extract(value, '$.addedToGallery.state')
    from applications
    where plateId = :plateId
        and json_extract(value, '$.status')
            not in ('archived', 'ready', 'draft', 'confirmed', 'sending', 'sending-failed', 'sending-problem')
    order by json_extract(value, '$.status') = 'confirmed-fined' desc,
        json_extract(value, '$.status') = 'confirmed-instructed' desc,
        json_extract(value, '$.externalId') is null,
        email = :currentUser desc,
        json_extract(value, '$.date')
    SQL;

    $currentEmail = \user\currentEmail();
    $apps = array_map(
        fn($app) => new JSONObject(array(
            'status' => $app->status,
            'externalId' => $app->externalId ?? '',
            'email' => $app->email,
            'owner' => $app->email == $currentEmail,
            'smCity' => $app->smCity,
            'stopAgresji' => $app->stopAgresji(),
            'date' => $app->date,
            'number' => $app->number,
            'addedToGallery' => $app->addedToGallery->state ?? null)),
        \app\byPlate($plateId));

    $ret = new JSONObject();
    $ret->apps = publicPlateEntries($apps);
    $ret->lastTicket = lastTicket($apps);
    $ret->isPresentInGallery = isPresentInGallery($apps);
    $ret->plateId = cleanPlateId($plateId);
    $ret->suggestion = $current ? suggestionFor($plateId, $current, $currentEmail) : [];
    return $ret;
}

/** Sugestia opisu recydywy tablicy $plateId do zgłoszenia $current; pusta, gdy nie ma czego dopisać. */
function suggestionFor(string $plateId, Application $current, string $viewerEmail): array {
    if (in_array(cleanPlateId($plateId), ['', 'BRAK']))
        return [];
    return suggestion(\app\byPlate($plateId), $current, $viewerEmail, $current->guessUserSex());
}

/**
 * suggestionFor() dla zgłoszenia wskazanego przez klienta REST – tylko własnego.
 *
 * @throws \Exception 404 gdy zgłoszenia nie ma, 403 gdy jest cudze
 */
function suggestionForApp(string $plateId, string $appId, \user\User $user): array {
    $application = \app\get($appId);
    if (!$application->isAppOwner($user))
        throw new \Exception("Nie posiadasz zgłoszenia o ID $appId", 403);
    return suggestionFor($plateId, $application, $user->getEmail());
}

/**
 * Entries of getDetailed() as sent to the client: only whether the report is the viewer's own and an
 * identifier of its reporter (`r1`, `r2`…) that is valid within this one response, so the client can
 * count distinct reporters. No email, UD number, case number or date of anyone else's report.
 * The only exception is `suggestion`, which may quote a case number (allowed by the terms), see suggestion().
 */
function publicPlateEntries(array $apps): array {
    $reporters = [];
    return array_map(function ($app) use (&$reporters) {
        $reporters[$app->email] ??= 'r' . (count($reporters) + 1);
        return new JSONObject(['reporter' => $reporters[$app->email], 'owner' => $app->owner]);
    }, $apps);
}

function lastTicket(array $recydywa): string {
    if (!sizeof($recydywa)) return "";

    // for no reason the order of this array is reversed 
    $lastTicket = end($recydywa);

    global $STATUSES;

    if (isset($STATUSES[$lastTicket->status]->recydywa)) {
        $penalty = $STATUSES[$lastTicket->status]->recydywa . '. ';
        $by = $lastTicket->owner ? 'Twoje zgłoszenie' : 'Zgłoszenie innej osoby';
    } else {
        $penalty = '';
        $by = $lastTicket->owner ? 'Np. twoje zgłoszenie' : 'Np. zgłoszenie innej osoby';
    }
    
    // UD number (carries the reporter's user number) and case number only for the viewer's own report
    $number = $lastTicket->owner
        ? ' numer ' . htmlspecialchars($lastTicket->number) . ($lastTicket->externalId ? " (" . htmlspecialchars(strtoupper($lastTicket->externalId)) . ")" : '')
        : '';
    $date = formatDateTime($lastTicket->date, 'd.MM.y');
    
    $sm = \SM::resolve($lastTicket->smCity, $lastTicket->stopAgresji);
    $smShort = $sm->getShortName();

    return "$penalty$by wykroczenia z dnia $date$number wysłane do $smShort.";
}

function isPresentInGallery(array $recydywa): bool {
    foreach($recydywa as $r) {
        if ($r->addedToGallery == 'published')
            return true;
    }
    return false;
}

function top100(\user\User $whoIsWathing): array {
    $canImageBeShown = function (array &$top100) use ($whoIsWathing) {
        foreach($top100 as $recydywa)
            $recydywa['app']->showImage = $recydywa['app']->canImageBeShown($whoIsWathing, $recydywa['canShareRecydywa']);
    };

    $top100 = \cache\get(Type::RecydywaStats, "top100");
    if($top100) {
        $canImageBeShown($top100);
        return $top100;
    }

    $olderThan = date('Y-m-d\TH:i:s', strtotime("-3 years"));

    $sql = <<<SQL

    with apps as (
        select a.key,
            a.value,
            a.email,
            plateId,
            json_extract(u.value, '$.data.shareRecydywa') as shareRecydywa,
            json_extract(a.value, '$.faces.count') as faces,
            ROW_NUMBER() OVER (
                PARTITION BY plateId
                ORDER BY json_extract(u.value, '$.data.shareRecydywa') DESC,
                    json_extract(a.value, '$.faces.count'),
                    json_extract(a.value, '$.added') DESC
            ) AS "rnk"
        from applications a
        inner join users u on email = u.key
        where json_extract(a.value, '$.status') not in ('archived', 'ready', 'draft', 'confirmed')
            and json_extract(a.value, '$.date') > :olderThan
            and plateId is not null
            and plateId <> ''
            and plateId <> 'BRAK')
    select plateId,
        count(distinct email) as usersCnt,
        count(key) as appsCnt,
        value as app,
        email,
        shareRecydywa
    from apps
    group by plateId
    having count(distinct email) > 1
    order by 2 desc, 3 desc
    limit 100;
    SQL;

    $stmt = \store\prepare($sql);
    $stmt->bindValue(':olderThan', $olderThan);
    $stmt->execute();

    $top100 = $stmt->fetchAll(\PDO::FETCH_FUNC,
        fn($plateId, $usersCnt, $appsCnt, $app, $email, $canShareRecydywa) =>
            array(
                'plateId' => $plateId,
                'usersCnt' => $usersCnt,
                'appsCnt' => $appsCnt,
                'canShareRecydywa' => $canShareRecydywa,
                'app' => Application::withJson($app, $email)));

    $canImageBeShown($top100);
    \cache\set(Type::RecydywaStats, "top100", $top100);
    return $top100;
}


function cleanPlateId(string $plateId): string {
    return substr(preg_replace('/\s+/', '', trim(strtoupper($plateId))), 0, 8);
}

/**
 * Look up how many times a plate has been reported, without creating a
 * draft/report as a side effect. Mirrors the visibility rule of the public
 * `/tablica-rejestracyjna-{plateId}.html` page: the per-report history is
 * only included once the plate is shared by at least two users across at
 * least two reports (`sharedHistory`); below that threshold only the
 * current user's own reports for the plate (if any) are listed, alongside
 * the raw counts. Shared by the MCP `check_plate` tool and the REST
 * `/api/rest/recydywa/{plateId}` endpoint — keep both call sites here so
 * they can never drift apart.
 *
 * $extendEntry adds fields to each report (see plateGallery).
 *
 * @return array{plateId: string, appsCnt: int, usersCnt: int,
 *               sharedHistory: bool, reports: array}
 */
function checkPlate(string $plateId, string $currentUserEmail, ?callable $extendEntry = null): array {
    $cleanPlateId = cleanPlateId($plateId);
    if ($cleanPlateId === '') {
        throw new \InvalidArgumentException('plateId must not be empty');
    }

    // \app\byPlate() is the same lookup carStats() (the web page) uses; it
    // excludes drafts/archived/etc. Deliberately not \recydywa\get() — its
    // cache-miss fallback re-queues every matching report for review, a
    // side effect this read-only lookup must not trigger.
    $apps = \app\byPlate($cleanPlateId) ?? [];
    $recydywa = Recydywa::withApps($apps);
    $sharedHistory = $recydywa->appsCnt >= 2 && $recydywa->usersCnt >= 2;

    $visible = $sharedHistory
        ? $apps
        : array_filter($apps, fn ($app) => $app->email === $currentUserEmail);

    return [
        'plateId' => $cleanPlateId,
        'appsCnt' => $recydywa->appsCnt,
        'usersCnt' => $recydywa->usersCnt,
        'sharedHistory' => $sharedHistory,
        'reports' => array_values(array_map(
            fn ($app) => plateHistoryEntry($app, $app->email === $currentUserEmail) + ($extendEntry ? $extendEntry($app) : []),
            $visible
        )),
    ];
}

/**
 * checkPlate() plus what the web plate page (StaticPagesHandler::carStats)
 * shows: each report's context photo through getSafeImageUrl (pixelated
 * unless canImageBeShown) with its blur caption. A separate call, because
 * the first read of a report's photo generates its gallery images.
 */
function plateGallery(string $plateId, \user\User $viewer): array {
    $allImagesVisible = true;
    $result = checkPlate($plateId, $viewer->getEmail(), function ($app) use ($viewer, &$allImagesVisible) {
        $app->isAppOwner = $app->isAppOwner($viewer);
        $app->showImage = $app->canImageBeShown(whoIsWathing: $viewer);
        $allImagesVisible = $allImagesVisible && $app->showImage;
        return ['imageUrl' => $app->getSafeImageUrl(), 'imageHint' => $app->getSafeImageHint()];
    });
    $result['allImagesVisible'] = $allImagesVisible;
    $result['userAllowedSharing'] = (bool) $viewer->shareRecydywa();
    return $result;
}

/**
 * One entry of checkPlate's `reports`: the shared, non-identifying facts
 * about a report (date, status, category, recipient) plus — only for the
 * current user's own reports — the ids/notes an owner is allowed to see.
 * Never includes the reporter's email or images.
 */
function plateHistoryEntry(\app\Application $application, bool $isOwn): array {
    global $CATEGORIES;

    $sm = $application->guessSMData();
    $entry = [
        'date' => $application->date,
        'status' => $application->status,
        'statusLabel' => $application->getStatus()->name ?? $application->status,
        'recipient' => [
            'name' => $sm->getName(),
            'shortName' => $sm->getShortName(),
            'isPolice' => $sm->isPolice(),
        ],
        'isOwn' => $isOwn,
    ];

    $category = $CATEGORIES[$application->category] ?? null;
    if ($category) {
        $entry['categoryInfo'] = categorySummary((int) $application->category, $category);
    }

    if ($isOwn) {
        $entry['reportId'] = $application->id;
        $entry['number'] = $application->number ?? '';
        if (!empty($application->externalId) && !$application->isEncrypted()) {
            $entry['caseNumber'] = $application->externalId;
        }
    }

    return $entry;
}

/**
 * The public shape of a violation category (id, title, formal wording,
 * legal basis, penalty) — same fields as ReportMcpTools::categorySummary,
 * kept as a separate copy here so this store has no dependency on the mcp
 * namespace.
 */
function categorySummary(int $id, \Category $category): array {
    return [
        'id' => $id,
        'title' => $category->getTitle(),
        'formal' => $category->getFormal(),
        'law' => $category->getLaw(),
        'fine' => $category->getMandate(),
        'demeritPoints' => $category->getPoints(),
    ];
}