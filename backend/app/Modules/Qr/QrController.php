<?php

namespace App\Modules\Qr;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderLine;
use App\Modules\Pos\PosService;
use App\Modules\Tables\DiningTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Staff QR routes (docs/m10b-ui.md §6, docs/m10b-security.md §3, §7). Branch scope is checked on every call. */
class QrController
{
    public function __construct(private PosService $pos, private QrService $qr, private QrPresenter $present, private TenantManager $tenants) {}

    public function tokens(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.manage', $branch);
        $tokens = QrToken::query()->with('table')->where('branch_id', $branch->id)->where('active', true)->orderBy('created_at')->get();

        return ApiResponse::ok($tokens->map(fn ($t) => $this->present->token($t))->all(), meta: ['total' => $tokens->count()]);
    }

    /** GET qr/settings: the branch's QR switches (also returned on GET /branches/{branch}). */
    public function settings(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.manage', $branch);

        return ApiResponse::ok($this->settingsBody($branch));
    }

    /** PATCH qr/settings {qr_requires_approval?, qr_max_order_value? (0 to 50,000.00)}. */
    public function updateSettings(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.manage', $branch);
        $branch->fill($request->validate([
            'qr_requires_approval' => ['sometimes', 'boolean'],
            'qr_max_order_value' => ['sometimes', 'numeric', 'min:0', 'max:'.QrService::MAX_ORDER_VALUE, 'decimal:0,2'],
        ]));
        Audit::saveWithTrail($branch, $branch->id);

        return ApiResponse::ok($this->settingsBody($branch), 'QR settings saved');
    }

    private function settingsBody(Branch $branch): array
    {
        return ['qr_requires_approval' => (bool) $branch->qr_requires_approval, 'qr_max_order_value' => (string) $branch->qr_max_order_value,
            'qr_max_order_value_cap' => QrService::MAX_ORDER_VALUE];
    }

    /** One active token per table (409 qr_token_exists: rotate instead). */
    public function store(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.manage', $branch);
        $data = $request->validate(['table_id' => ['required', 'uuid']]);
        $table = DiningTable::query()->where('branch_id', $branch->id)->whereNull('archived_at')->find($data['table_id'])
            ?? throw new RuleViolation('table_not_found', 'Table not found in this branch.', 404);

        [$token, $secret] = DB::connection('tenant')->transaction(function () use ($request, $branch, $table) {
            if (QrToken::query()->where('table_id', $table->id)->where('active', true)->lockForUpdate()->exists()) {
                throw new RuleViolation('qr_token_exists', 'This table already has a QR code. Rotate it to get a new one.', 409);
            }

            return $this->issue($request, $branch, $table->id);
        });

        return ApiResponse::ok($this->present->token($token, $this->plain($request, $secret)), 'QR code created', 201);
    }

    /** Old code stops working at once and its sessions close (§3). */
    public function rotate(Request $request, Branch $branch, string $token): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.manage', $branch);
        [$new, $secret] = DB::connection('tenant')->transaction(function () use ($request, $branch, $token) {
            $old = $this->retire($request, $branch, $token, 'rotated');

            return $this->issue($request, $branch, $old->table_id);
        });

        return ApiResponse::ok($this->present->token($new, $this->plain($request, $secret)), 'QR code rotated', 201);
    }

    public function deactivate(Request $request, Branch $branch, string $token): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.manage', $branch);
        $old = DB::connection('tenant')->transaction(fn () => $this->retire($request, $branch, $token, 'deactivated'));

        return ApiResponse::ok($this->present->token($old), 'QR code turned off');
    }

    /** Pending QR orders, oldest first. Expired lines are swept before listing. */
    public function inbox(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.approve', $branch);
        QrService::expirePending();
        $orders = QrOrder::query()->with(['table', 'lines.modifiers', 'lines.components'])->where('branch_id', $branch->id)
            ->whereHas('lines', fn ($q) => $q->whereNull('approved_at')->whereNull('order_lines.deleted_at'))
            ->orderBy('created_at')->get();

        return ApiResponse::ok($orders->map(fn ($q) => $this->present->inboxCard($q))->all(), meta: ['total' => $orders->count()]);
    }

    public function approve(Request $request, Branch $branch, string $qrOrder): JsonResponse
    {
        return $this->decide($request, $branch, $qrOrder, true);
    }

    public function reject(Request $request, Branch $branch, string $qrOrder): JsonResponse
    {
        return $this->decide($request, $branch, $qrOrder, false);
    }

    /** Single-line shortcuts: POST qr/inbox/{line}/approve|reject. */
    public function approveLine(Request $request, Branch $branch, string $line): JsonResponse
    {
        return $this->decideLine($request, $branch, $line, true);
    }

    public function rejectLine(Request $request, Branch $branch, string $line): JsonResponse
    {
        return $this->decideLine($request, $branch, $line, false);
    }

    public function requests(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.approve', $branch);
        $rows = QrServiceRequest::query()->with('table')->where('branch_id', $branch->id)->where('status', 'open')->orderBy('created_at')->get();

        return ApiResponse::ok($rows->map(fn ($r) => $this->present->staffRequest($r))->all(), meta: ['total' => $rows->count()]);
    }

    public function acknowledge(Request $request, Branch $branch, string $serviceRequest): JsonResponse
    {
        return $this->handleRequest($request, $branch, $serviceRequest, 'acknowledged');
    }

    public function dismiss(Request $request, Branch $branch, string $serviceRequest): JsonResponse
    {
        return $this->handleRequest($request, $branch, $serviceRequest, 'dismissed');
    }

    /** Staff end the table's QR sessions without releasing the table. */
    public function closeSessions(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.approve', $branch);
        $o = Order::query()->where('branch_id', $branch->id)->find($order)
            ?? throw new RuleViolation('order_not_found', 'Order not found.', 404);
        $closed = $o->table_id ? QrSessions::closeForTable($o->table_id, 'staff_closed') : 0;

        return ApiResponse::ok(['closed' => $closed], 'QR sessions closed');
    }

    // ---- helpers ----

    private function decide(Request $request, Branch $branch, string $qrOrder, bool $approve, ?array $lineIds = null): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.approve', $branch);
        $data = $request->validate([
            'line_ids' => ['sometimes', 'nullable', 'array', 'min:1', 'max:30'], 'line_ids.*' => ['uuid'],
            'reason' => [$approve ? 'nullable' : 'required', 'string', 'max:200'],
        ]);
        $result = $this->qr->decide($branch, $request->user(), $qrOrder, $lineIds ?? ($data['line_ids'] ?? null), $approve,
            $approve ? null : QrService::cleanNote($data['reason']));

        return ApiResponse::ok($this->present->decided($result), $approve ? 'Approved' : 'Rejected');
    }

    private function decideLine(Request $request, Branch $branch, string $line, bool $approve): JsonResponse
    {
        $l = OrderLine::withTrashed()->where('source', 'qr')->whereNotNull('qr_order_id')->find($line)
            ?? throw new RuleViolation('qr_order_not_found', 'QR order not found.', 404);

        return $this->decide($request, $branch, $l->qr_order_id, $approve, [$l->id]);
    }

    private function handleRequest(Request $request, Branch $branch, string $id, string $status): JsonResponse
    {
        $this->pos->authorize($request->user(), 'qr.approve', $branch);
        $r = DB::connection('tenant')->transaction(function () use ($request, $branch, $id, $status) {
            $r = QrServiceRequest::query()->where('branch_id', $branch->id)->lockForUpdate()->find($id)
                ?? throw new RuleViolation('qr_request_not_found', 'Request not found.', 404);
            if ($r->status !== 'open') {
                throw new RuleViolation('qr_request_already_handled', 'Someone already handled this request.', 409);
            }
            $r->forceFill(['status' => $status, 'handled_at' => now(), 'handled_by' => $request->user()->id])->save();

            return $r;
        });

        return ApiResponse::ok($this->present->staffRequest($r));
    }

    /** @return array{QrToken, string} */
    private function issue(Request $request, Branch $branch, string $tableId): array
    {
        $secret = QrSessions::secret();
        $token = QrToken::query()->create(['branch_id' => $branch->id, 'table_id' => $tableId, 'token_hash' => QrSessions::hash($secret),
            'active' => true, 'created_by' => $request->user()->id]);
        Audit::created($token, $branch->id);

        return [$token, $secret];
    }

    private function retire(Request $request, Branch $branch, string $id, string $reason): QrToken
    {
        $token = QrToken::query()->where('branch_id', $branch->id)->lockForUpdate()->find($id)
            ?? throw new RuleViolation('qr_token_not_found', 'QR code not found.', 404);
        if (! $token->active) {
            throw new RuleViolation('qr_token_inactive', 'This QR code is already turned off.', 409);
        }
        $old = ['active' => true];
        $token->forceFill(['active' => false, 'deactivated_at' => now(), 'deactivated_by' => $request->user()->id, 'deactivated_reason' => $reason])->save();
        QrSessions::closeForTable($token->table_id, 'token_'.$reason, $token->id);
        Audit::record('qr_token.'.$reason, $token, $old, ['active' => false], $branch->id);

        return $token;
    }

    private function plain(Request $request, string $secret): string
    {
        return PublicQrController::plainToken($request, (string) $this->tenants->current()?->slug, $secret);
    }
}
