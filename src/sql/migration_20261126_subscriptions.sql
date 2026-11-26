-- Subskrypcje kupione w aplikacji iOS (App Store przez RevenueCat): losowy identyfikator użytkownika w RevenueCat
-- i ostatni odczytany stan. Patrz src/inc/store/Subscription.php.
CREATE TABLE IF NOT EXISTS subscriptions (
    email       TEXT PRIMARY KEY,
    app_user_id TEXT NOT NULL UNIQUE,
    product_id  TEXT,
    amount      INTEGER NOT NULL DEFAULT 0,  -- próg w zł jak w PHOTO_QUOTA_TIERS, 0 = brak
    expires_at  INTEGER,                     -- unix ts końca opłaconego okresu (z okresem karencji)
    checked_at  INTEGER NOT NULL DEFAULT 0   -- unix ts ostatniego odpytania RevenueCat
);
