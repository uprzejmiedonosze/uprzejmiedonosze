
CREATE TABLE IF NOT EXISTS applications (
    "key" TEXT PRIMARY KEY,
    "value" TEXT,
    email VARCHAR
);

CREATE INDEX IF NOT EXISTS application_email
ON applications(email);

CREATE TABLE IF NOT EXISTS users (
    "key" TEXT PRIMARY KEY,
    "value" TEXT
);
CREATE TABLE IF NOT EXISTS recydywa (
    "key" TEXT PRIMARY KEY,
    "value" TEXT
);

CREATE TABLE IF NOT EXISTS webhooks (
    "key" TEXT PRIMARY KEY,
    "value" TEXT
);

CREATE TABLE IF NOT EXISTS photo_usage (
    user_email TEXT NOT NULL,
    sha1       TEXT NOT NULL,      -- sha1 bajtów zdjęcia (JPEG) wysłanych do dostawcy
    created_at INTEGER NOT NULL,   -- unix ts pierwszego przetworzenia w bieżącym oknie
    PRIMARY KEY (user_email, sha1)
);
CREATE INDEX IF NOT EXISTS photo_usage_user_ts ON photo_usage(user_email, created_at);

CREATE TABLE IF NOT EXISTS chat_messages (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_email TEXT NOT NULL,
    role       TEXT NOT NULL CHECK (role IN ('user', 'assistant', 'notification')),
    content    TEXT NOT NULL,
    meta       TEXT,               -- JSON: użyte narzędzia, flaga kontaktu, link powiadomienia…
    created_at INTEGER NOT NULL,
    read_at    INTEGER,            -- NULL = nieprzeczytane (tylko powiadomienia systemowe)
    archived_at INTEGER            -- NULL = bieżąca rozmowa; „Nowa rozmowa” archiwizuje (nie kasuje) poprzednią
);
CREATE INDEX IF NOT EXISTS chat_messages_user ON chat_messages(user_email, id);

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

-- W1: klucze użytkowników i kolejka migracji (src/inc/UserKeys.php)
CREATE TABLE IF NOT EXISTS user_keys (
    email       TEXT PRIMARY KEY,
    wrapped_dek TEXT NOT NULL,   -- v2.(nonce‖AEAD(DEK)) kluczem K_u, AAD "dek:{email}"
    created_at  TEXT NOT NULL,
    migrated_at TEXT             -- NULL = konto może mieć jeszcze rekordy v1
);
CREATE TABLE IF NOT EXISTS key_migrations (
    email      TEXT PRIMARY KEY,
    payload    TEXT NOT NULL,    -- {uid, dek} owinięte MIGRATION_KEY, AAD "migration:{email}"; kasowane po migracji
    created_at TEXT NOT NULL
);
