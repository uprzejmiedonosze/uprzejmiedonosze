<?PHP namespace patronite;


use cache\Type;

/** Listę odświeża cron (tools/refresh-patronite.php); długi TTL trzyma ostatnią dobrą kopię, gdy Patronite nie odpowiada. */
const CACHE_TTL = 24 * 60 * 60;

/** Patronite i konto mogą pisać ten sam adres z inną wielkością liter lub ze spacjami. */
function normalizeEmail(string $email): string {
    return mb_strtolower(trim($email));
}

function find(string $email): ?array {
    return get()[normalizeEmail($email)] ?? null;
}

function is(string $email): bool {
    return find($email)['active'] ?? false;
}

function isFormer(string $email):bool {
    $patron = find($email);
    return $patron !== null && !$patron['active'];
}

function active(bool $useCache=true): array {
    return array_filter(get(useCache:$useCache), fn($patron) => $patron['active'] && !($patron['duplicate'] ?? false));
}

function get(bool $useCache=true) {
    $patrons = \cache\get(Type::Patronite, "");
    if($useCache && $patrons){
        return $patrons;
    }
    return refresh();
}

function refresh(): array {
    $active = __get(PatronieStatus::ACTIVE);
    // pusta lista aktywnych to błąd po stronie Patronite, nie brak patronów
    if (!$active) return \cache\get(Type::Patronite, "") ?: [];
    return store(index(array_merge($active, __get(PatronieStatus::INACTIVE))));
}

/** Zapisuje listę i czyści statystyki (w nich odznaka patrona) kont, którym zmienił się status lub kwota. */
function store(array $patrons): array {
    $previous = \cache\get(Type::Patronite, "") ?: [];
    \cache\set(Type::Patronite, "", $patrons, 0, CACHE_TTL);

    $state = fn(?array $patron) => $patron ? [(bool)$patron['active'], (float)$patron['amount']] : null;
    foreach (array_keys($previous + $patrons) as $email) {
        if ($state($previous[$email] ?? null) !== $state($patrons[$email] ?? null))
            \cache\delete(Type::UserStats, $email);
    }
    return $patrons;
}

/**
 * Rekordy z API (obie listy) -> mapa e-mail => patron. Ten sam adres bywa w kilku rekordach (np. po zmianie progu):
 * wygrywa aktywny, potem własny przed dopisanym w notatce, potem wyższa kwota.
 */
function index(array $records): array {
    $output = [];
    $rank = fn(array $entry) => [$entry['active'], !($entry['duplicate'] ?? false), (float)$entry['amount']];
    $put = function (string $email, array $entry) use (&$output, $rank): void {
        $email = normalizeEmail($email);
        if ($email === '') return;
        if (!isset($output[$email]) || $rank($entry) > $rank($output[$email])) $output[$email] = $entry;
    };

    $totals = totals($records);

    foreach ($records as $patron) {
        // dodatkowe adresy konta wpisane ręcznie w notatce patrona
        $aliases = [];
        foreach (preg_split('/[\s,;]+/', $patron["note"] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $email) {
            if (str_contains($email, "@")) $aliases[] = normalizeEmail(trim($email, ".<>()\"'"));
        }
        $own = normalizeEmail($patron["email"] ?? '');
        $entry = [
            "amount" => $patron["amount"],
            "note" => $patron["note"] ?? null,
            "active" => (($patron["status"] ?? false) == 'aktywna'),
            "emails" => array_values(array_unique(array_filter([$own, ...$aliases])))
        ] + ($totals[$own] ?? []);
        $put($own, $entry);
        foreach ($aliases as $alias) {
            $put($alias, [
                "note" => "imported from " . $patron["email"],
                "duplicate" => true
            ] + $entry);
        }
    }
    return $output;
}

/**
 * E-mail => suma wpłat. Lista aktywnych podaje `totalAmount` (dokładna, obejmuje zmiany progu), lista nieaktywnych
 * tylko liczbę obciążeń `totalCharges` na każdym progu, więc tam kwota jest szacunkiem (`estimated`).
 * Ta sama subskrypcja (`id`) bywa na obu listach – wtedy liczy się tylko `totalAmount`.
 */
function totals(array $records): array {
    $exact = $past = [];
    foreach ($records as $i => $patron) {
        $email = normalizeEmail($patron["email"] ?? '');
        $id = $patron["id"] ?? "row$i";
        if (isset($patron["totalAmount"])) $exact[$email][$id] = (float)$patron["totalAmount"];
        elseif (isset($patron["totalCharges"])) $past[$email][] = [$id, (float)$patron["amount"] * $patron["totalCharges"]];
    }

    $totals = [];
    foreach (array_keys($exact + $past) as $email) {
        $estimates = 0;
        foreach ($past[$email] ?? [] as [$id, $sum]) {
            if (!isset($exact[$email][$id])) $estimates += $sum;
        }
        $totals[$email] = ["total" => array_sum($exact[$email] ?? []) + $estimates, "estimated" => $estimates > 0];
    }
    return $totals;
}

enum PatronieStatus:string {
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';
}


function __get(PatronieStatus $status):array {
    if (!defined("\\PATRONITE_TOKEN") || !\PATRONITE_TOKEN) return [];
    try {
        $result = \curl\request("https://patronite.pl/author-api/patrons/{$status->value}?with_notes=yes",
            [], "Patronite", array(
                "Authorization: token " . \PATRONITE_TOKEN,
                "Content-Type: application/json"
            ), timeout: 30);
        \telemetry\log('api_patronite', null, ['status' => 'success']);
    } catch (\Throwable $e) {
        \telemetry\log('api_patronite', null, ['status' => 'error']);
        throw $e;
    }
    return $result['results'] ?? [];
}
