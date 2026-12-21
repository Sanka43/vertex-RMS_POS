<?php

namespace App\Core\Backup;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Keeps backup, restore and tenant migration of the same database from running together: a PostgreSQL advisory lock
 * in the control database, on its own session. The server releases it if the process dies.
 */
class DatabaseLock
{
    /** @var array<string, true> */
    private array $held = [];

    /** @param string $key tenant id, or 'control' */
    public function run(string $key, Closure $work): mixed
    {
        if (isset($this->held[$key])) { // e.g. the safety backup inside a restore
            return $work();
        }

        $name = 'rms_lock_'.bin2hex(random_bytes(4)); // Its own session: reusing a name would release the other holder's lock.
        $session = DB::connectUsing($name, config('database.connections.control'), true);

        try {
            $session->statement('SET lock_timeout = '.(1000 * max(1, (int) config('rms.backup.lock_wait_seconds'))));
            try {
                $session->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', ["rms-db:{$key}"]);
            } catch (QueryException $e) {
                throw $e->getCode() === '55P03'
                    ? new BackupFailed('Another backup, restore or migration of this database is running. Try again when it has finished.', 'lock', $e)
                    : $e;
            }
            $this->held[$key] = true;

            return $work();
        } finally {
            unset($this->held[$key]);
            DB::purge($name);
            config()->offsetUnset("database.connections.{$name}");
        }
    }
}
