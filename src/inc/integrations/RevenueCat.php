<?PHP namespace revenuecat;

require_once(__DIR__ . '/curl.php');

/**
 * RevenueCat REST API v1 – stan subskrypcji App Store kupionych w aplikacji. Klucz SECRET (V1) tylko po stronie serwera.
 * @return array<string,mixed> obiekt `subscriber` (m.in. `subscriptions` indeksowane identyfikatorem produktu)
 */
function subscriber(string $appUserId): array {
    if (!REVENUECAT_SECRET_KEY) throw new \Exception('Brak REVENUECAT_SECRET_KEY', 503);
    $result = \curl\request('https://api.revenuecat.com/v1/subscribers/' . rawurlencode($appUserId), [], 'RevenueCat', [
        'Authorization: Bearer ' . REVENUECAT_SECRET_KEY,
        'Content-Type: application/json',
    ], retries: 1, timeout: 10);
    if (!is_array($result['subscriber'] ?? null))
        throw new \Exception('RevenueCat: ' . ($result['message'] ?? 'odpowiedź bez pola subscriber'), 503);
    return $result['subscriber'];
}
