-- Zrzut konta do bug-bounty na bezpieczenstwo.html (W1). Parametr :email; pusty wynik = konto nie jest jeszcze w pełni v2.
-- Tylko wymienione pola: bez UID-u Firebase i bez zgłoszeń (cudze numery rejestracyjne).
SELECT 'users: ' || json_object(
           'email', u.key,
           'encrypted', json_extract(u.value, '$.encrypted'),
           'name', json_extract(u.value, '$.data.name'),
           'address', json_extract(u.value, '$.data.address'),
           'msisdn', json_extract(u.value, '$.data.msisdn'))
    || char(10) || char(10)
    || 'user_keys: ' || json_object('email', k.email, 'wrapped_dek', k.wrapped_dek)
FROM users u JOIN user_keys k ON k.email = u.key
WHERE u.key = :email
  AND k.migrated_at IS NOT NULL
  AND json_extract(u.value, '$.encrypted') = 'v2'
  AND json_extract(u.value, '$.data.address') LIKE 'v2.%';
