<?php

namespace App\Core\Backup;

/**
 * Writes one .rmsb file: magic, sealed file key, header JSON, then sodium secretstream messages.
 * The first message is the facts JSON, the rest is the pg_dump stream, the last one carries the FINAL tag.
 * Everything before the stream is bound to every message, so the readable header cannot be changed either.
 */
class BackupWriter
{
    public const MAGIC = 'RMSBKP01';

    public const CHUNK = 262144;

    /** @var resource */
    private $file;

    private string $state;

    private string $prefix;

    private \HashContext $hash;

    private int $size = 0;

    /** @param array<string, mixed> $header */
    public function __construct(private string $path, string $publicKey, array $header, array $facts)
    {
        $file = @fopen($path, 'xb') ?: throw new BackupFailed('The backup folder is not writable.', 'write');
        $this->file = $file;
        @chmod($path, 0600);
        $this->hash = hash_init('sha256');

        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $sealed = sodium_crypto_box_seal($key, $publicKey);
        $json = json_encode($header + ['key_id' => Keys::idOf($publicKey)], JSON_THROW_ON_ERROR);
        [$this->state, $start] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        sodium_memzero($key);

        $head = self::MAGIC.pack('N', strlen($sealed)).$sealed.pack('N', strlen($json)).$json;
        $this->prefix = hash('sha256', $head, true);
        $this->put($head.$start);
        $this->add(json_encode($facts, JSON_THROW_ON_ERROR));
    }

    public function add(string $data, int $tag = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE): void
    {
        $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $data, $this->prefix, $tag);
        $this->put(pack('N', strlen($sealed)).$sealed);
    }

    /** @return array{sha256: string, size: int} */
    public function finish(): array
    {
        $this->add('', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        if (! fflush($this->file) || ! fsync($this->file) || ! fclose($this->file)) {
            throw new BackupFailed('The backup file could not be written to disk.', 'write');
        }

        return ['sha256' => hash_final($this->hash), 'size' => $this->size];
    }

    /** Remove the unfinished file. */
    public function abort(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
        @unlink($this->path);
    }

    private function put(string $bytes): void
    {
        for ($rest = $bytes; $rest !== ''; $rest = substr($rest, $n)) {
            $n = @fwrite($this->file, $rest);
            if (! $n) {
                throw new BackupFailed('The backup file could not be written (is the disk full?).', 'write');
            }
        }
        hash_update($this->hash, $bytes);
        $this->size += strlen($bytes);
    }
}
