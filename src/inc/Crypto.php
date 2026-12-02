<?PHP namespace crypto;

const CIPHER = 'AES-256-CBC';
const IV_LENGTH = 16; // openssl_cipher_iv_length(CIPHER);

class DecodingException extends \Exception {}

function encode(string $message, string $uuid, string $salt): string {
    return __base64urlEncode(
        openssl_encrypt(
            data: $message,
            cipher_algo: CIPHER,
            passphrase: passphrase($uuid),
            options: 0,
            iv: __initVector($salt)));
}

function decode(string $message, string $uuid, string $salt): string {
    return __openssl_decrypt(
        data: __base64urlDecode($message),
        uuid: $uuid,
        salt: $salt);
}

function __openssl_decrypt(
    string $data,
    string $uuid,
    string $salt
): string {
    $ret = openssl_decrypt(
        data: $data,
        cipher_algo: CIPHER,
        passphrase: passphrase($uuid),
        options: 0,
        iv:  __initVector($salt)
    );
    if ($ret === false) {
        $uidFp = substr(hash('sha256', 'crypto-log:' . $uuid), 0, 8);
        throw new DecodingException("Decryption failed (uid#$uidFp)");
    }
    return $ret;
}

function passphrase(string $passphrase): string {
    return hash('sha256', $passphrase);
}

function __initVector(string $salt): string {
    return substr(hash('sha256', $salt), 0, IV_LENGTH);
}

function __base64urlEncode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
    
function __base64urlDecode($data) {  
    return base64_decode(str_pad(strtr($data, '-_', '+/'), strlen($data) % 4, '=', STR_PAD_RIGHT));
}

/*
 * v2: XChaCha20-Poly1305 (libsodium) z losowym nonce i AAD wiążącym szyfrogram z rekordem i polem.
 * Kluczem jest DEK użytkownika (patrz src/inc/UserKeys.php), nie UID.
 */
const V2_PREFIX = 'v2.';
const KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;

function isV2(mixed $value): bool {
    return is_string($value) && str_starts_with($value, V2_PREFIX);
}

function encodeV2(#[\SensitiveParameter] string $message, #[\SensitiveParameter] string $key, string $aad): string {
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($message, $aad, $nonce, $key);
    return V2_PREFIX . __base64urlEncode($nonce . $cipher);
}

function decodeV2(string $message, #[\SensitiveParameter] string $key, string $aad): string {
    if (!isV2($message)) {
        throw new DecodingException("Not a v2 ciphertext");
    }
    $raw = __base64urlDecode(substr($message, strlen(V2_PREFIX)));
    $nonceLen = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    if ($raw === false || strlen($raw) <= $nonceLen) {
        throw new DecodingException("Malformed v2 ciphertext");
    }
    $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $nonceLen), $aad, substr($raw, 0, $nonceLen), $key);
    if ($plain === false) {
        throw new DecodingException("v2 decryption failed");
    }
    return $plain;
}

/** Klucz z base64url (K_u od klienta); null, gdy to nie jest 32-bajtowy klucz. */
function keyFromB64(#[\SensitiveParameter] ?string $b64): ?string {
    if (!$b64 || !preg_match('/^[A-Za-z0-9_-]{43}=?$/', $b64)) {
        return null;
    }
    $key = __base64urlDecode(rtrim($b64, '='));
    return ($key !== false && strlen($key) === KEY_BYTES) ? $key : null;
}

/** Klucz owijający wyprowadzony z sekretu, który zna tylko klient (token MCP itp.). */
function keyFromSecret(#[\SensitiveParameter] string $secret, string $context): string {
    return hash_hkdf('sha256', $secret, KEY_BYTES, "ud-wrap:$context");
}
