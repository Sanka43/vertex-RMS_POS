<?php

namespace App\Core\Backup;

/** The backup key pair (the server holds only the public half) and fingerprints that identify a key without revealing it. */
class Keys
{
    public static function publicKey(): string
    {
        $configured = (string) config('rms.backup.public_key');
        $key = base64_decode($configured, true);

        if ($configured === '' || $key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new BackupFailed('RMS_BACKUP_PUBLIC_KEY is missing or invalid. Create it with rms:backup:keygen.', 'config');
        }

        return $key;
    }

    /** Raw private key from the file written by rms:backup:keygen. */
    public static function readPrivate(?string $path): string
    {
        if (! $path || ! is_file($path)) {
            throw new BackupFailed('Private key file not found. Pass --private-key=<path>.');
        }
        $key = base64_decode(trim((string) file_get_contents($path)), true);

        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            throw new BackupFailed('That file is not a backup private key.');
        }

        return $key;
    }

    public static function idOf(string $publicKey): string
    {
        return substr(hash('sha256', "rms-backup-public-key\0".$publicKey), 0, 16);
    }

    /** One-way fingerprint of APP_KEY. APP_KEY is 256 random bits, so it cannot be guessed back from this. */
    public static function appKeyId(): string
    {
        return substr(hash_hmac('sha256', 'rms-backup-app-key', (string) config('app.key')), 0, 16);
    }
}
