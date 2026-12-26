<?php
declare(strict_types=1);

/**
 * Credentials are encrypted at rest with libsodium secretbox.
 * The key comes from APP_KEY, or from a generated 0600 key file in the data dir.
 */
final class Crypto
{
    private static ?string $key = null;

    public static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException(t('PHP-tillägget sodium saknas. Det krävs för kryptering av API-token.'));
        }
        $env = getenv('APP_KEY');
        if (is_string($env) && trim($env) !== '') {
            return self::$key = sodium_crypto_generichash('influxdb-data-manager:' . trim($env), '', 32);
        }
        $file = app_data_dir() . '/app.key';
        if (!is_file($file)) {
            $generated = bin2hex(random_bytes(32));
            $fh = @fopen($file, 'x');
            if ($fh === false) {
                throw new RuntimeException(t('Kunde inte skapa krypteringsnyckel i datakatalogen. Kontrollera filrättigheter eller sätt APP_KEY.'));
            }
            fwrite($fh, $generated . "\n");
            fclose($fh);
            @chmod($file, 0600);
        }
        $hex = trim((string)file_get_contents($file));
        if (!preg_match('/^[a-f0-9]{64}$/', $hex)) {
            throw new RuntimeException(t('Krypteringsnyckelfilen är skadad. Återställ APP_KEY eller app.key från backup.'));
        }
        return self::$key = hex2bin($hex);
    }

    public static function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, self::key());
        return base64_encode($nonce . $cipher);
    }

    public static function decrypt(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException(t('Krypterade uppgifter har ett ogiltigt format.'));
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, self::key());
        if ($plain === false) {
            throw new RuntimeException(t('Kunde inte dekryptera API-token. Kontrollera att APP_KEY är samma som när anslutningen sparades.'));
        }
        return $plain;
    }

    public static function forget(): void
    {
        self::$key = null;
    }

    /** Password-based encryption for portable, encrypted configuration backups. */
    public static function encryptWithPassword(string $plaintext, string $password): array
    {
        if (strlen($password) < 10) {
            throw new InvalidArgumentException(t('Lösenfras till backupen måste vara minst 10 tecken.'));
        }
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE;
        $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
        $key = sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
            $password,
            $salt,
            $ops,
            $mem,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        );
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
        sodium_memzero($key);
        return [
            'kdf' => 'argon2id13',
            'salt' => base64_encode($salt),
            'opslimit' => $ops,
            'memlimit' => $mem,
            'nonce' => base64_encode($nonce),
            'ciphertext' => base64_encode($cipher),
        ];
    }

    public static function decryptWithPassword(array $envelope, string $password): string
    {
        if (($envelope['kdf'] ?? '') !== 'argon2id13') {
            throw new InvalidArgumentException(t('Backupen använder en okänd krypteringsmetod.'));
        }
        $salt = base64_decode((string)($envelope['salt'] ?? ''), true);
        $nonce = base64_decode((string)($envelope['nonce'] ?? ''), true);
        $cipher = base64_decode((string)($envelope['ciphertext'] ?? ''), true);
        if ($salt === false || $nonce === false || $cipher === false) {
            throw new InvalidArgumentException(t('Backupen är skadad eller ofullständig.'));
        }
        $ops = (int)($envelope['opslimit'] ?? 0);
        $mem = (int)($envelope['memlimit'] ?? 0);
        if ($ops < 1 || $ops > 10 || $mem < 8 * 1024 * 1024 || $mem > 256 * 1024 * 1024) {
            throw new InvalidArgumentException(t('Backupens KDF-parametrar är ogiltiga.'));
        }
        $key = sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
            $password,
            $salt,
            $ops,
            $mem,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        );
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
        sodium_memzero($key);
        if ($plain === false) {
            throw new InvalidArgumentException(t('Fel lösenfras eller skadad backup.'));
        }
        return $plain;
    }
}
