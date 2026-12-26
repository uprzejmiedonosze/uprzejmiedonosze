<?PHP namespace recydywa;

/**
 * Sugestia opisu recydywy do komentarza zgłoszenia: gotowe zdania, które autor może dodać do pisma.
 *
 * Z cudzych zgłoszeń bierzemy tylko liczby, jednostkę i numer sprawy (regulamin i polityka prywatności
 * pozwalają użyć numeru sprawy w automatycznym opisie). Daty pochodzą wyłącznie z własnych zgłoszeń.
 */

use app\Application;

const PENALTIES = ['confirmed-fined' => 'mandat', 'confirmed-instructed' => 'pouczenie'];
/** Tyle dni wstecz to „ostatnie 3 miesiące”. */
const RECENT_DAYS = 90;
/** Od tylu wcześniejszych zgłoszeń wolno napisać, że sprawca pozostaje bezkarny. */
const UNPUNISHED_FROM = 3;

/**
 * @param Application[] $apps wysłane zgłoszenia tej tablicy (\app\byPlate)
 * @param array $sex forma z SEXSTRINGS dla autora bieżącego zgłoszenia
 * @return array<int, array{key: string, text: string}>
 */
function suggestion(array $apps, Application $current, string $viewerEmail, array $sex): array {
    $date = fn(Application $app): \DateTimeImmutable => new \DateTimeImmutable($app->date ?? 'now');
    $now = $date($current);
    $prior = array_values(array_filter($apps, fn($app) => $app->id !== $current->id && $date($app) < $now));
    usort($prior, fn($a, $b) => $date($a) <=> $date($b));

    $penalised = array_values(array_filter($prior, fn($app) => isset(PENALTIES[$app->status])));
    // pojedyncze wcześniejsze zgłoszenie bez wyniku nic nie wnosi do pisma
    if (!$prior || (count($prior) === 1 && !$penalised))
        return [];

    $count = count($prior);

    $recentFrom = $now->modify('-' . RECENT_DAYS . ' days');
    $recent = count(array_filter($prior, fn($app) => $date($app) >= $recentFrom));
    $showRecent = $recent >= 2 && $recent < $count;

    // gdy wszystkie wcześniejsze zgłoszenia są własne, „z tego N razy…” trafia do nawiasu zdania głównego
    $allMine = !array_filter($prior, fn($app) => $app->email !== $viewerEmail);
    $recentInScale = $showRecent && $allMine && $count > 1;
    $sentences = [['key' => 'scale', 'text' => scaleSentence($prior, $viewerEmail, $sex, $recentInScale ? $recent : null)]];
    if ($showRecent && !$recentInScale)
        $sentences[] = ['key' => 'recent', 'text' => 'Z tego ' . times($recent) . ' w ciągu ostatnich 3 miesięcy.'];

    if ($penalised) {
        $sentences[] = ['key' => 'outcome', 'text' => outcomeSentence(pickPenalised($penalised, $now, $viewerEmail), $now, $viewerEmail)];
        if (count($penalised) > 1)
            $sentences[] = ['key' => 'total', 'text' => totalSentence($penalised)];
        return $sentences;
    }

    $ignored = count(array_filter($prior, fn($app) => $app->status === 'confirmed-ignored'));
    if ($count >= UNPUNISHED_FROM && $ignored)
        $sentences[] = ['key' => 'unpunished', 'text' => 'Sprawca pozostaje bezkarny: '
            . ($ignored === 1 ? 'w jedynej rozpatrzonej dotąd sprawie' : "w żadnej z $ignored rozpatrzonych dotąd spraw")
            . ' nie nałożono mandatu ani pouczenia.'];

    return $sentences;
}

function times(int $count): string {
    return num($count, ['razy', 'raz', 'razy']);
}

/**
 * @param Application[] $prior posortowane od najstarszego
 * @param ?int $recent ile z własnych zgłoszeń z ostatnich 3 miesięcy (dopisywane w nawiasie)
 */
function scaleSentence(array $prior, string $viewerEmail, array $sex, ?int $recent = null): string {
    $mine = array_values(array_filter($prior, fn($app) => $app->email === $viewerEmail));
    $reporters = count(array_unique(array_map(fn($app) => $app->email, $prior)));
    $count = count($prior);
    $mineCount = count($mine);

    if ($mineCount === $count) {
        $first = formatDateTime($mine[0]->date, 'dd.MM.y');
        if ($count === 1)
            return sexify("Ten pojazd {zglaszalam} już wcześniej ($first).", $sex);
        $last = formatDateTime(end($mine)->date, 'dd.MM.y');
        // „parkowanie” tylko, gdy wszystkie wcześniejsze wykroczenia tego dotyczyły (nie np. jazda po chodniku)
        $parkingOnly = !array_filter($mine, fn($app) => !$app->isParkingCategory());
        $subject = $parkingOnly ? 'Nieprawidłowe parkowanie tego pojazdu {zglosilam}' : 'Ten pojazd {zglaszalam}';
        $recentNote = $recent ? ' (z tego ' . times($recent) . ' w ciągu ostatnich 3 miesięcy)' : '';
        if ($recentNote && $first !== $last)
            return sexify("$subject już " . times($count) . "$recentNote – po raz pierwszy $first, ostatnio $last.", $sex);
        $when = $first === $last ? $first : "po raz pierwszy $first, ostatnio $last";
        return sexify("$subject już " . times($count) . " ($when)$recentNote.", $sex);
    }

    $subject = 'Pojazd o tym numerze rejestracyjnym był już zgłaszany';
    $people = num($reporters, ['niezależnych osób', 'niezależną osobę', 'niezależne osoby']);
    if (!$mine) {
        $who = $reporters === 1 ? 'inną osobę' : $people;
        return $subject . ($count === 1 ? '' : ' ' . times($count)) . " przez $who.";
    }
    $first = formatDateTime($mine[0]->date, 'dd.MM.y');
    $since = $mineCount === 1 ? $first : "po raz pierwszy $first";
    return "$subject " . times($count) . " przez $people, w tym " . times($mineCount) . " przeze mnie ($since).";
}

/** Świeże (12 miesięcy) przed starszymi, potem mandat, z numerem sprawy, własne, najnowsze. */
function pickPenalised(array $penalised, \DateTimeImmutable $now, string $viewerEmail): Application {
    $yearAgo = $now->modify('-12 months');
    $rank = fn(Application $app) => [
        new \DateTimeImmutable($app->date) >= $yearAgo,
        $app->status === 'confirmed-fined',
        caseNumber($app) !== '',
        $app->email === $viewerEmail,
        $app->date,
    ];
    usort($penalised, fn($a, $b) => $rank($b) <=> $rank($a));
    return $penalised[0];
}

function outcomeSentence(Application $app, \DateTimeImmutable $now, string $viewerEmail): string {
    global $CATEGORIES;

    $details = [];
    $label = $CATEGORIES[$app->category]->recidivismLabel ?? null;
    if ($label)
        $details[] = $label;
    // numer sprawy jest unikalny tylko w obrębie jednostki, więc idzie razem z nią
    $unit = \SM::resolve($app->smCity, $app->stopAgresji())->getShortName();
    $caseNumber = caseNumber($app);
    $details[] = $caseNumber !== '' ? "nr sprawy $caseNumber $unit" : $unit;

    $when = $app->email === $viewerEmail ? ' za wykroczenie z ' . formatDateTime($app->date, 'dd.MM.y') : '';
    $decided = decidedAt($app);
    $repeated = $decided && $decided < $now;

    return 'Kierujący tym pojazdem otrzymał już ' . PENALTIES[$app->status] . $when
        . ($details ? ' (' . implode(', ', $details) . ')' : '')
        . ($repeated ? ', niestety nie zmieniło to jego postępowania.' : '.');
}

/** @param Application[] $penalised */
function totalSentence(array $penalised): string {
    $fined = count(array_filter($penalised, fn($app) => $app->status === 'confirmed-fined'));
    $instructed = count($penalised) - $fined;
    $parts = [];
    if ($fined)
        $parts[] = num($fined, ['mandatów', 'mandat', 'mandaty']);
    if ($instructed)
        $parts[] = num($instructed, ['pouczeń', 'pouczenie', 'pouczenia']);
    return 'Łącznie odnotowano: ' . implode(' i ', $parts) . '.';
}

/** Kiedy autor oznaczył w serwisie obecny wynik (nie data samego mandatu). */
function decidedAt(Application $app): ?\DateTimeImmutable {
    $dates = [];
    foreach ((array) ($app->statusHistory ?? []) as $date => $change)
        if (($change->new ?? null) === $app->status)
            $dates[] = new \DateTimeImmutable($date);
    return $dates ? min($dates) : null;
}

/**
 * Numer sprawy to wolne pole, a tu trafia do cudzego pisma – przepuszczamy tylko pojedynczy numer
 * (np. „RSOW-719/24”, „LDZ 17358/25”), bez dopisków i list numerów.
 */
function caseNumber(Application $app): string {
    $number = mb_strtoupper(trim($app->externalId ?? ''));
    $looksValid = preg_match('~^(?=.*\d)[A-ZŁŚŻ0-9][A-ZŁŚŻ0-9 ./-]{2,29}$~u', $number)
        && substr_count($number, '/') <= 3
        && preg_match_all('~\d+/\d+~', $number) <= 1;
    return $looksValid ? $number : '';
}
