<?php

namespace App\Core\Http;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A business rule refused the change: 422 with a stable error code (e.g. floor_has_tables). */
class RuleViolation extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->errorCode, $this->getMessage(), 422);
    }
}
