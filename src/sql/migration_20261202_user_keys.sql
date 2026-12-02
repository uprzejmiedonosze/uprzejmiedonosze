-- W1: klucz danych (DEK) per użytkownik, owinięty kluczem użytkownika z Firestore (K_u), oraz kolejka migracji
-- v1 → v2. Patrz src/inc/UserKeys.php i docs/plans/2026-12-02-w1-klucze-uzytkownikow.md.
-- UWAGA: ALTER TABLE ... ADD COLUMN nie jest idempotentne – uruchom ten plik raz na bazę.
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
-- DEK dla połączeń MCP, owinięty kluczem z sekretu, który ma tylko klient (kod, token, id tokenu odświeżania).
-- Od tej migracji id kodów i tokenów odświeżania oraz access_token_id są zapisywane jako sha256.
ALTER TABLE oauth_auth_codes ADD COLUMN wrapped_dek TEXT;
ALTER TABLE oauth_access_tokens ADD COLUMN wrapped_dek TEXT;
ALTER TABLE oauth_refresh_tokens ADD COLUMN wrapped_dek TEXT;
