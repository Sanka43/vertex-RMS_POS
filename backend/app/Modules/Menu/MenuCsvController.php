<?php

namespace App\Modules\Menu;

use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Business;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Menu CSV export / import (docs/m10c-spec.md §c6). */
class MenuCsvController
{
    public function __construct(private MenuScope $scope, private MenuCsvService $csv) {}

    public function export(Request $request): Response
    {
        $businessId = $this->scope->businessForList($request);

        return response($this->csv->export($businessId), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="menu-'.now()->format('Ymd').'.csv"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'uuid'],
            'mode' => ['required', 'in:preview,apply'],
            'file' => ['required', 'file', 'max:1024'],
        ]);
        $business = Business::query()->find($data['business_id']) ?? throw new RuleViolation('business_not_found', 'Business not found.', 404);
        $this->scope->authorizeManage($request->user(), $business->id);

        $file = $request->file('file');
        if ($file->getSize() > MenuCsvService::MAX_BYTES) {
            throw new RuleViolation('csv_too_large', 'The file is larger than 1 MB.');
        }
        $ext = strtolower($file->getClientOriginalExtension());
        $mime = strtolower((string) $file->getMimeType());
        if ($ext !== 'csv' || ! in_array($mime, ['text/csv', 'text/plain', 'application/csv', 'text/x-csv'], true)) {
            throw new RuleViolation('csv_invalid', 'Upload a .csv file.');
        }

        $rows = $this->csv->parse((string) file_get_contents($file->getRealPath()));
        $applied = null;
        if ($data['mode'] === 'apply') {
            // Aegis M10c L5: checks and writes see the same menu (items locked for the whole transaction).
            [$result, $applied] = DB::connection('tenant')->transaction(function () use ($business, $rows) {
                $result = $this->csv->plan($business->id, $rows, true);

                return [$result, $this->csv->apply($business, $result)];
            });
        } else {
            $result = $this->csv->plan($business->id, $rows);
        }

        return ApiResponse::ok([
            'mode' => $data['mode'],
            'applied' => $applied !== null,
            'counts' => $result['counts'],
            'result' => $applied,
            'rows' => $result['rows'],
        ], $applied ? 'Menu imported' : 'Preview ready');
    }
}
