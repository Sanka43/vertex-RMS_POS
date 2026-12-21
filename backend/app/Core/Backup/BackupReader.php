<?php

namespace App\Core\Backup;

use Closure;

/** Reads .rmsb files written by BackupWriter. Nothing is trusted until the whole file has been decrypted. */
class BackupReader
{
    private const DAMAGED = 'The backup file is damaged, incomplete or has been changed.';

    /** @param array<string, mixed> $header @param array<string, mixed> $facts */
    private function __construct(public readonly array $header, public readonly array $facts, public readonly string $sha256, public readonly int $size) {}

    /** The readable header only. Not authenticated: use it to choose a file, never to accept one. */
    public static function peek(string $path): array
    {
        $file = self::open($path);
        try {
            return self::head($file, hash_init('sha256'))[0];
        } finally {
            fclose($file);
        }
    }

    /**
     * Decrypt to the end, passing each piece of the dump to $sink.
     *
     * @param  (Closure(string): void)|null  $sink
     */
    public static function read(string $path, string $privateKey, ?Closure $sink = null): self
    {
        $file = self::open($path);
        try {
            $hash = hash_init('sha256');
            [$header, $sealed, $prefix] = self::head($file, $hash);

            $public = sodium_crypto_box_publickey_from_secretkey($privateKey);
            if (($header['key_id'] ?? null) !== Keys::idOf($public)) {
                throw new BackupFailed('This private key does not open this backup.');
            }
            $key = sodium_crypto_box_seal_open($sealed, sodium_crypto_box_keypair_from_secretkey_and_publickey($privateKey, $public));
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
                throw new BackupFailed(self::DAMAGED);
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(
                self::take($file, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES, $hash), $key);
            sodium_memzero($key);

            $facts = null;
            do {
                $sealed = self::block($file, $hash, BackupWriter::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
                $opened = strlen($sealed) < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES ? false
                    : sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed, $prefix);
                if ($opened === false) {
                    throw new BackupFailed(self::DAMAGED);
                }
                [$data, $tag] = $opened;
                if ($facts === null) {
                    $facts = json_decode($data, true) ?? throw new BackupFailed(self::DAMAGED);
                } elseif ($data !== '' && $sink) {
                    $sink($data);
                }
            } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);

            if (fread($file, 1) !== '') { // Bytes after the final tag.
                throw new BackupFailed(self::DAMAGED);
            }

            return new self($header, $facts, hash_final($hash), (int) ftell($file));
        } finally {
            fclose($file);
        }
    }

    /** @return resource */
    private static function open(string $path)
    {
        return (is_file($path) ? @fopen($path, 'rb') : false) ?: throw new BackupFailed('Backup file not found or not readable.');
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string} header, sealed key, hash that binds both to the content */
    private static function head($file, \HashContext $hash): array
    {
        if (self::take($file, strlen(BackupWriter::MAGIC), $hash) !== BackupWriter::MAGIC) {
            throw new BackupFailed('This is not an RMS backup file, or its format is not supported.');
        }
        $sealed = self::block($file, $hash, 1024);
        $json = self::block($file, $hash, 65536);
        $header = json_decode($json, true);
        if (! is_array($header)) {
            throw new BackupFailed(self::DAMAGED);
        }
        $head = BackupWriter::MAGIC.pack('N', strlen($sealed)).$sealed.pack('N', strlen($json)).$json;

        return [$header, $sealed, hash('sha256', $head, true)];
    }

    private static function block($file, \HashContext $hash, int $max): string
    {
        $length = unpack('N', self::take($file, 4, $hash))[1];
        if ($length < 1 || $length > $max) {
            throw new BackupFailed(self::DAMAGED);
        }

        return self::take($file, $length, $hash);
    }

    private static function take($file, int $length, \HashContext $hash): string
    {
        $bytes = (string) stream_get_contents($file, $length);
        if (strlen($bytes) !== $length) {
            throw new BackupFailed(self::DAMAGED);
        }
        hash_update($hash, $bytes);

        return $bytes;
    }
}
