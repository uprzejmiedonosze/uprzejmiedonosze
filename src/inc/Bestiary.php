<?PHP namespace bestiary;

/**
 * Bestiariusz – grywalizacja recydywy w aplikacji mobilnej (UD Pro): każdy recydywista (tablica zgłoszona przez
 * 2+ niezależne osoby) jest „stworzeniem” w kolekcji osób, które go zgłosiły. Czysta logika (bez SQL) – liczby
 * dostarcza `\recydywa\bestiaryStats()` (store/RecydywaStore.php), a REST wystawia `\bestiary\forUser()`/`cardFor()`.
 *
 * Ranga jest leksykograficzna: niezależni zgłaszający (rzadkość) → lata, w których auto było zgłaszane (słoje) →
 * liczba zgłoszeń (tylko remisy). Liczone z CAŁEJ historii (nie z 3 lat jak top100), lata po dacie wykroczenia
 * (`$.date`). Progi dobrane do danych prod z 2026-11: maks. 9 zgłaszających, maks. 5 lat; Legendarnych ~0,1%.
 *
 * Gatunek – z dominującej kategorii (TYPES); imię (NICKNAMES + EPITHETS) i `seed` do grafiki pochodzą z HMAC tablicy z kluczem serwera – tablice są
 * enumerowalne, więc zwykły hash dałoby się odwrócić. Tablica nigdy nie trafia do imienia.
 */

const RARITIES = [
    // id => [minUsers, label]; od najrzadszej, pierwszy pasujący wygrywa
    'legendary' => [7, 'Legendarny'],
    'epic'      => [5, 'Epicki'],
    'rare'      => [3, 'Rzadki'],
    'common'    => [2, 'Pospolity'],
];
const EGG = 'egg'; // jedna osoba – jeszcze nie recydywista, w Bestiariuszu tylko jako licznik
const ANCIENT_MIN_YEARS = 4; // wariant „Wiekowy” (odpowiednik shiny) – niezależny od rzadkości

/**
 * Gatunek stworzenia z dominującej kategorii wykroczeń (wszystkie zgłoszenia tablicy, więc każdy tropiciel widzi to
 * samo). Duplikaty kategorii (4 → 26, 6 → 25) mają ten sam gatunek; 0 i kategorie bez tytułu → 'mystery'.
 * Etykieta to rzeczownik (nazwa gatunku), pokazywana obok imienia; grafiki gatunków są w appce (src/assets/bestiary).
 */
const TYPES = [
    'sidewalk'     => ['Chodnikowiec',  [26, 4, 8, 18]],
    'green'        => ['Trawożerca',    [25, 6]],
    'crossing'     => ['Pasiak',        [5, 19]],
    'disabled'     => ['Kopertowiec',   [13]],
    'intersection' => ['Narożnik',      [3, 22]],
    'stop'         => ['Przystankowiec', [2, 23]],
    'bike'         => ['Ścieżkołaz',    [21]],
    'sign'         => ['Znakoślep',     [14, 24, 16, 12, 17]],
    'heavy'        => ['Ciężkozaur',    [11]],
    'mystery'      => ['Mgławiec',      []],
];

/**
 * Imię = przezwisko auta + przydomek, np. „Gruchot Zuchwały”, „Bryka Uparta”. [mianownik, rodzaj] – tylko męskie i
 * żeńskie, żeby przydomki odmieniały się regularnie (-y/-i → -a).
 * UWAGA: po wydaniu na prod NIE zmieniać list NICKNAMES/EPITHETS (także kolejności ani długości) – indeks to HMAC
 * modulo długość listy, więc każda zmiana przetasowuje imiona prawie wszystkich stworzeń.
 */
const NICKNAMES = [
    ['Gruchot', 'm'], ['Blaszak', 'm'], ['Rzęch', 'm'], ['Kanciak', 'm'], ['Grat', 'm'], ['Kloc', 'm'], ['Złom', 'm'],
    ['Pancernik', 'm'], ['Krążownik', 'm'], ['Czołg', 'm'], ['Bolid', 'm'], ['Kombiak', 'm'], ['Dostawczak', 'm'],
    ['Sedan', 'm'], ['Kabriolet', 'm'], ['Terenowiec', 'm'], ['Busik', 'm'], ['Klekot', 'm'], ['Maluch', 'm'],
    ['Parkuś', 'm'], ['Zawalidroga', 'm'], ['Blokers', 'm'],
    ['Fura', 'f'], ['Bryka', 'f'], ['Puszka', 'f'], ['Landara', 'f'], ['Kareta', 'f'], ['Kobyła', 'f'], ['Taczka', 'f'],
    ['Rakieta', 'f'], ['Blacha', 'f'], ['Beczka', 'f'], ['Kolubryna', 'f'], ['Machina', 'f'], ['Gablota', 'f'],
    ['Limuzyna', 'f'], ['Furgonetka', 'f'], ['Krypa', 'f'], ['Ciężarówka', 'f'], ['Wanna', 'f'],
];
const EPITHETS = [
    'Uparty', 'Zuchwały', 'Nocny', 'Poranny', 'Leniwy', 'Wielki', 'Mały', 'Szary', 'Czarny', 'Srebrny', 'Złoty',
    'Cichy', 'Głośny', 'Sprytny', 'Niewzruszony', 'Rozłożysty', 'Nieuchwytny', 'Bezczelny', 'Wytrwały', 'Senny',
    'Pospieszny', 'Ociężały', 'Kanciasty', 'Lśniący', 'Zakurzony', 'Miejski', 'Osiedlowy', 'Weekendowy',
    'Świąteczny', 'Wieczorny', 'Zadumany', 'Dostojny', 'Rozkojarzony', 'Zasiedziały',
];

const NONE = 'none'; // nikt nie zgłosił (checkPlate dla nowej tablicy)

function rarity(int $usersCnt): string {
    if ($usersCnt < 1) return NONE;
    foreach (RARITIES as $id => [$minUsers]) {
        if ($usersCnt >= $minUsers) return $id;
    }
    return EGG;
}

function rarityLabel(string $rarity): string {
    return RARITIES[$rarity][1] ?? ($rarity === EGG ? 'Jajo' : 'Brak');
}

function isAncient(int $yearsCnt): bool {
    return $yearsCnt >= ANCIENT_MIN_YEARS;
}

/** Liczba różnych lat (YYYY z daty wykroczenia) – „słoje”. */
function yearsCnt(array $dates): int {
    return count(yearsOf($dates));
}

function yearsOf(array $dates): array {
    $years = array_unique(array_filter(array_map(fn ($d) => substr((string) $d, 0, 4), $dates), fn ($y) => preg_match('/^\d{4}$/', $y)));
    sort($years);
    return array_values($years);
}

function typeOfCategory(?int $category): string {
    foreach (TYPES as $id => [, $categories]) {
        if (in_array($category, $categories, true)) return $id;
    }
    return 'mystery';
}

/**
 * Dominujący typ: liczony po typach (nie kategoriach), żeby 26 i 8 sumowały się jako „chodnik”. Remis → kolejność
 * w TYPES (deterministycznie, bez zależności od kolejności zgłoszeń); 'mystery' przegrywa z każdym konkretnym typem.
 */
function dominantType(array $categories): string {
    $counts = [];
    foreach ($categories as $c) {
        $type = typeOfCategory($c === null ? null : (int) $c);
        $counts[$type] = ($counts[$type] ?? 0) + 1;
    }
    $concrete = array_diff_key($counts, ['mystery' => 0]);
    if (!$concrete) return 'mystery';
    $best = max($concrete);
    foreach (array_keys(TYPES) as $id) {
        if (($concrete[$id] ?? 0) === $best) return $id;
    }
    return 'mystery';
}

function feminine(string $adjective): string {
    return preg_replace('/[yi]$/u', 'a', $adjective);
}

function hmac(string $plateId): string {
    return hash_hmac('sha256', 'bestiary|' . \recydywa\cleanPlateId($plateId), CRYPTO_KEY);
}

/** Stała tożsamość stworzenia: imię (przezwisko + przydomek, bez gatunku) + `seed` (31 bit) dla grafiki po stronie klienta. */
function creature(string $plateId): array {
    $h = hmac($plateId);
    [$noun, $gender] = NICKNAMES[hexdec(substr($h, 0, 6)) % count(NICKNAMES)];
    $epithet = EPITHETS[hexdec(substr($h, 6, 6)) % count(EPITHETS)];
    return ['name' => "$noun " . ($gender === 'f' ? feminine($epithet) : $epithet), 'seed' => hexdec(substr($h, 12, 7)) & 0x7fffffff];
}

/**
 * Karta z zagregowanych danych tablicy (`\recydywa\bestiaryStats()`). Pola osobiste (trackerNo, myAppsCnt) tylko
 * dla tablic zgłoszonych przez wołającego – innych tropicieli pokazujemy wyłącznie jako liczbę.
 */
function card(array $stats): array {
    $rarity = rarity($stats['usersCnt']);
    $creature = creature($stats['plateId']);
    return [
        'plateId' => $stats['plateId'],
        'name' => $creature['name'],
        'seed' => $creature['seed'],
        'type' => ['id' => $stats['type'], 'label' => TYPES[$stats['type']][0]],
        'rarity' => ['id' => $rarity, 'label' => rarityLabel($rarity)],
        'ancient' => isAncient($stats['yearsCnt']),
        'usersCnt' => $stats['usersCnt'],
        'yearsCnt' => $stats['yearsCnt'],
        'appsCnt' => $stats['appsCnt'],
        'years' => $stats['years'],
        'trackerNo' => $stats['trackerNo'],
        'myAppsCnt' => $stats['myAppsCnt'],
    ];
}

/** Sortowanie rangi: zgłaszający → lata → zgłoszenia (malejąco), potem nazwa – stabilnie między wywołaniami. */
function compareCards(array $a, array $b): int {
    return [$b['usersCnt'], $b['yearsCnt'], $b['appsCnt'], $a['name']]
        <=> [$a['usersCnt'], $a['yearsCnt'], $a['appsCnt'], $b['name']];
}

/**
 * Cały Bestiariusz użytkownika: karty recydywistów (2+ osoby) od najwyżej rangi + liczba „jaj” (tablice zgłoszone
 * tylko przez niego). `counts` – liczba kart w każdej rzadkości i wiekowych, do podsumowania/odznak.
 */
function forUser(string $email): array {
    $cards = [];
    $eggs = 0;
    foreach (\recydywa\bestiaryStats(\recydywa\userPlates($email), $email) as $stats) {
        if (rarity($stats['usersCnt']) === EGG) {
            $eggs++;
            continue;
        }
        $cards[] = card($stats);
    }
    usort($cards, compareCards(...));

    $counts = array_fill_keys(array_keys(RARITIES), 0) + ['ancient' => 0, 'firstTracker' => 0];
    foreach ($cards as $c) {
        $counts[$c['rarity']['id']]++;
        if ($c['ancient']) $counts['ancient']++;
        if ($c['trackerNo'] === 1) $counts['firstTracker']++;
    }
    return ['cards' => $cards, 'eggs' => $eggs, 'counts' => $counts];
}

/**
 * Jedna karta (odsłonięcie po wysłaniu zgłoszenia). null, gdy wołający nie ma wysłanego zgłoszenia tej tablicy –
 * Bestiariusz nie jest wyszukiwarką cudzych recydywistów. Jajo → ['egg' => true, 'card' => null].
 */
function cardFor(string $plateId, string $email): ?array {
    $clean = \recydywa\cleanPlateId($plateId);
    $mine = array_values(array_filter(\recydywa\userPlates($email), fn ($p) => \recydywa\cleanPlateId($p) === $clean));
    if (!$mine) return null;
    $stats = \recydywa\bestiaryStats($mine, $email)[0] ?? null;
    if (!$stats) return null;
    $isEgg = rarity($stats['usersCnt']) === EGG;
    return ['egg' => $isEgg, 'card' => $isEgg ? null : card($stats)];
}
