<?php

namespace App\Core\Console;

use App\Core\Backup\BackupFolder;
use App\Core\Backup\Keys;
use Illuminate\Console\Command;

class BackupKeygen extends Command
{
    protected $signature = 'rms:backup:keygen {--private-out= : new file for the private key, outside the project}';

    protected $description = 'Create the backup key pair. The private key must not stay on the server';

    public function handle(): int
    {
        $out = (string) $this->option('private-out');
        $folder = $out === '' ? false : realpath(dirname($out));

        if ($folder === false || BackupFolder::isInsideProject($folder)) {
            $this->error('Pass --private-out=<path> in an existing folder outside the project.');

            return self::INVALID;
        }
        $file = @fopen($out, 'xb'); // x = never replace an existing key
        if (! $file) {
            $this->error('That file already exists or cannot be written. Nothing was changed.');

            return self::FAILURE;
        }
        @chmod($out, 0600);

        $pair = sodium_crypto_box_keypair();
        $written = fwrite($file, base64_encode(sodium_crypto_box_secretkey($pair)));
        if (! $written || ! fclose($file)) {
            $this->error('The private key could not be written.');

            return self::FAILURE;
        }

        $public = sodium_crypto_box_publickey($pair);
        $this->line('RMS_BACKUP_PUBLIC_KEY='.base64_encode($public));
        $this->info('Key id '.Keys::idOf($public).". The private key is in {$out}");
        $this->warn('Keep two offline copies of the private key and remove it from this computer. Without it every backup is useless.');

        return self::SUCCESS;
    }
}
