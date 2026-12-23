<?PHP namespace contact;

/** Krótki opis kontaktu (patronat + konto w UD) dla rozszerzenia Gmaila, patrz tools/gmail-extension. */

/**
 * @param string[] $emails
 * @return array<string,string> podany adres => opis; adresy, o których nic nie wiemy, są pominięte
 */
function describe(array $emails): array {
    $patrons = $linked = [];
    foreach ($emails as $email) {
        $normalized = \patronite\normalizeEmail($email);
        $patrons[$email] = \patronite\find($normalized);
        // konto w UD może być na inny adres niż patronat (dopisany w notatce patrona)
        $linked[$email] = array_unique([$normalized, ...($patrons[$email]['emails'] ?? [])]);
    }

    $users = users(array_merge(...array_values($linked)));

    $output = [];
    foreach ($emails as $email) {
        $parts = [];
        if ($patrons[$email]) $parts[] = patronText($patrons[$email]);
        foreach ($linked[$email] as $address) {
            if (!isset($users[$address])) continue;
            $parts[] = userText($users[$address]);
            break;
        }
        if ($parts) $output[$email] = implode('. ', $parts);
    }
    return $output;
}

/** E-mail małymi literami => ['added' => ..., 'appsCount' => ...]. Tylko pola jawne – reszta rekordu jest zaszyfrowana. */
function users(array $emails): array {
    $stmt = \store\prepare(<<<SQL
        select lower(key) as email,
            json_extract(value, '$.added') as added,
            json_extract(value, '$.appsCount') as appsCount
        from users
        where lower(key) in (select e.value from json_each(:emails) e)
    SQL);
    $stmt->execute([':emails' => json_encode(array_values(array_unique($emails)))]);
    return array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), null, 'email');
}

function patronText(array $patron): string {
    $text = ($patron['active'] ? 'Patron ' : 'Były patron ') . money((float)$patron['amount']);
    // lista z cache sprzed dodania sum nie ma `total`
    if (!isset($patron['total'])) return $text;
    return "$text, łącznie " . ($patron['estimated'] ? 'ok. ' : '') . money((float)$patron['total']);
}

function userText(array $user): string {
    $count = (int)$user['appsCount'];
    $since = $user['added'] ? ' od ' . substr($user['added'], 0, 4) : '';
    return "W UD$since, $count " . reportsNoun($count);
}

function reportsNoun(int $count): string {
    if ($count === 1) return 'zgłoszenie';
    $tens = $count % 100;
    $ones = $count % 10;
    return $ones >= 2 && $ones <= 4 && ($tens < 12 || $tens > 14) ? 'zgłoszenia' : 'zgłoszeń';
}

function money(float $amount): string {
    return number_format($amount, 0, ',', ' ') . ' zł';
}
