<?PHP namespace subscription;

use cache\Type;

require_once(__DIR__ . '/../integrations/RevenueCat.php');

/**
 * Subskrypcje kupione w aplikacji iOS (App Store przez RevenueCat). Podnoszą limit zdjęć i dają te same korzyści
 * cyfrowe co patronat (User::isPatron()), bez naklejek i mazaków – te dostają tylko osoby z listy Patronite.
 * RevenueCat nie dostaje e-maila: użytkownik ma losowy `app_user_id`. Źródłem prawdy o stanie jest RevenueCat –
 * webhook i `POST /api/rest/subscription/sync` tylko każą go odczytać na nowo.
 */

const TABLE = 'subscriptions';
const REFRESH_EVERY = 3600;          // wygasły wpis bez webhooka (odnowienie, którego nie dostaliśmy) pytamy najwyżej raz na godzinę
const REFRESH_WINDOW = 60 * 86400;   // i tylko przez 60 dni od wygaśnięcia

/** @return array{email:string,app_user_id:string,product_id:?string,amount:int,expires_at:?int,checked_at:int}|null */
function row(string $email): ?array {
    $stmt = \store\prepare('SELECT * FROM ' . TABLE . ' WHERE email = :e');
    $stmt->execute([':e' => $email]);
    return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
}

/** Identyfikator użytkownika w RevenueCat; zakładany przy pierwszym użyciu. */
function appUserId(string $email): string {
    \store\prepare('INSERT OR IGNORE INTO ' . TABLE . ' (email, app_user_id) VALUES (:e, :id)')
        ->execute([':e' => $email, ':id' => 'ud-' . bin2hex(random_bytes(16))]);
    return row($email)['app_user_id'];
}

/** @param list<string> $appUserIds @return list<string> e-maile znanych nam identyfikatorów (obce, np. z innego środowiska, pomijamy) */
function emailsFor(array $appUserIds): array {
    $stmt = \store\prepare('SELECT email FROM ' . TABLE . ' WHERE app_user_id = :id');
    $emails = [];
    foreach (array_unique($appUserIds) as $id) {
        $stmt->execute([':id' => $id]);
        if ($email = $stmt->fetchColumn()) $emails[] = $email;
    }
    return array_values(array_unique($emails));
}

/**
 * Najwyższy aktywny próg z obiektu `subscriber` RevenueCat.
 * @param array<string,mixed> $subscriber
 * @return array{productId:?string,amount:int,expiresAt:?int}  bez aktywnej subskrypcji: amount 0 i data ostatniego wygaśnięcia
 */
function fromSubscriber(array $subscriber, int $now): array {
    $best = ['productId' => null, 'amount' => 0, 'expiresAt' => null];
    $lastExpiry = null;
    foreach ($subscriber['subscriptions'] ?? [] as $productId => $sub) {
        $amount = IAP_PRODUCTS[$productId] ?? null;
        if ($amount === null || !empty($sub['refunded_at'])) continue;
        if (!empty($sub['is_sandbox']) && !IAP_ALLOW_SANDBOX) continue;
        $expires = max(
            (int)strtotime((string)($sub['expires_date'] ?? '')),
            (int)strtotime((string)($sub['grace_period_expires_date'] ?? ''))
        );
        if ($expires <= 0) continue;
        $lastExpiry = max($lastExpiry ?? 0, $expires);
        if ($expires > $now && $amount > $best['amount'])
            $best = ['productId' => (string)$productId, 'amount' => $amount, 'expiresAt' => $expires];
    }
    if ($best['amount'] === 0) $best['expiresAt'] = $lastExpiry;
    return $best;
}

/**
 * Odczytuje stan z RevenueCat i zapisuje go. `$fetch` podmieniają testy.
 * @param (callable(string):array<string,mixed>)|null $fetch
 */
function sync(string $email, ?callable $fetch = null): void {
    $id = appUserId($email);
    // znacznik próby PRZED zapytaniem: awaria RevenueCat nie może powodować ponawiania przy każdym żądaniu
    \store\prepare('UPDATE ' . TABLE . ' SET checked_at = :t WHERE email = :e')->execute([':t' => time(), ':e' => $email]);
    $state = fromSubscriber(($fetch ?? '\revenuecat\subscriber')($id), time());
    \store\prepare('UPDATE ' . TABLE . ' SET product_id = :p, amount = :a, expires_at = :x WHERE email = :e')
        ->execute([':p' => $state['productId'], ':a' => $state['amount'], ':x' => $state['expiresAt'], ':e' => $email]);
    \cache\delete(Type::UserStats, $email); // odznaka PRO siedzi w cache'owanych statystykach
}

/** Kwota (próg) aktywnej subskrypcji w zł; 0 = brak. Błąd bazy/RevenueCat nigdy nie wywraca żądania. */
function amount(string $email): int {
    try {
        $row = row($email);
        if (!$row || !$row['amount']) return 0;
        $now = time();
        if ($row['expires_at'] > $now) return (int)$row['amount'];
        if ($row['checked_at'] > $now - REFRESH_EVERY || $row['expires_at'] < $now - REFRESH_WINDOW) return 0;
        sync($email);
        $row = row($email);
        return $row['expires_at'] > $now ? (int)$row['amount'] : 0;
    } catch (\Throwable $e) {
        log_error('subscription: nie udało się ustalić stanu subskrypcji', $e);
        return 0;
    }
}

/** Stan dla aplikacji (GET /api/rest/subscription). @return array{appUserId:string,productId:?string,expiresAt:?int} */
function status(string $email): array {
    $id = appUserId($email);
    $active = amount($email) > 0;
    $row = row($email);
    return [
        'appUserId' => $id,
        'productId' => $active ? $row['product_id'] : null,
        'expiresAt' => $active ? (int)$row['expires_at'] : null,
    ];
}

/** Kasowanie konta. Sama subskrypcja w App Store trwa, dopóki użytkownik jej nie anuluje. */
function remove(string $email): void {
    \store\prepare('DELETE FROM ' . TABLE . ' WHERE email = :e')->execute([':e' => $email]);
}
