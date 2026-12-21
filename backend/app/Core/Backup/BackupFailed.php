<?php

namespace App\Core\Backup;

use RuntimeException;
use Throwable;

/** A backup or restore that stopped. The message is safe to show: no host, credentials or raw database error. */
class BackupFailed extends RuntimeException
{
    public function __construct(string $message, public readonly string $step = 'verify', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** Keep a safe message as it is; hide anything else behind the step name. */
    public static function from(Throwable $e, string $step): self
    {
        return $e instanceof self
            ? new self($e->getMessage(), $step, $e->getPrevious())
            : new self("Stopped at step '{$step}'. The log has the details.", $step, $e);
    }
}
