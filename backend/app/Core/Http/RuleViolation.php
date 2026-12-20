<?php

namespace App\Core\Http;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A business rule refused the change: 422 (or 409 for conflicts) with a stable error code (e.g. floor_has_tables). */
class RuleViolation extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->errorCode, $this->getMessage(), $this->status, $this->details);
    }
}
