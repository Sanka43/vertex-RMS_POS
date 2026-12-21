<?php

namespace App\Core\Platform;

use App\Core\Backup\BackupHealth;
use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** Backup status for the platform console (docs/m9-spec.md area 1). Never database names, hosts, file names, paths or raw errors. */
class PlatformBackupController
{
    public function index(BackupHealth $health): JsonResponse
    {
        return ApiResponse::ok($health->report());
    }
}
