<?php

namespace App\Modules\Qr;

use App\Core\Http\ApiResponse;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderLine;
use App\Modules\Tables\DiningTable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Customer QR routes under /api/public/qr (docs/m10b-security.md §3-§9). No Sanctum: the table token and the
 * `rms_qr` session cookie are the only credentials. Limiter keys carry the tenant id (§5).
 */
class PublicQrController
{
    /** §5 limiter => [max, decay seconds] */
    private const LIMITS = [
        'browse' => [30, 60], 'submit' => [6, 600], 'submit-table' => [15, 600], 'request' => [3, 300],
        'session-create' => [5, 600], 'tenant' => [600, 60], '404' => [20, 600],
    ];

    private const MAX_SESSIONS_PER_TABLE = 20; // Aegis M1

    public function __construct(private TenantManager $tenants, private QrService $qr, private QrPresenter $present) {}

    /** GET /{token}: open or reuse the phone's session and return the menu. */
    public function scan(Request $request, string $token): JsonResponse
    {
        [$qrToken, $table, $branch] = $this->resolveToken($request, $token);
        $this->seatedOrFail($table);

        $session = $this->sessionFromCookie($request);
        $cookie = null;
        $orders = [];
        if (! $session || ! $session->isOpen() || $session->table_id !== $table->id || $session->qr_token_id !== $qrToken->id) {
            [$session, $cookie] = $this->openSession($request, $qrToken, $table);
        } else {
            $session->forceFill(['last_seen_at' => now()])->save();
            // M10c §c1.8: a reload with the same open session sees what it already sent. Only this session's orders.
            $orders = $this->present->sessionOrders(QrOrder::query()->where('qr_session_id', $session->id)
                ->with(['lines' => fn ($q) => $q->with('modifiers', 'components')])->orderBy('created_at')->orderBy('id')->get());
        }

        $response = ApiResponse::ok($this->present->menu($branch, $table) + ['orders' => $orders]);
        if ($cookie !== null) {
            $response->withCookie(cookie(QrSessions::COOKIE, $cookie, QrSession::ABSOLUTE_HOURS * 60, '/api/public/qr', null,
                app()->environment('production') || $request->isSecure(), true, false, 'lax'));
        }

        return $response;
    }

    /** POST /{token}/orders */
    public function submit(Request $request, string $token): JsonResponse
    {
        [, $table, $branch] = $this->resolveToken($request, $token, browse: false);
        $session = $this->requireSession($request, $table->id);
        $this->limit($request, 'submit', $session->id, 'submit-table', $table->id);

        $data = $request->validate([
            'submit_id' => ['required', 'uuid'],
            'note' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.menu_item_id' => ['required', 'uuid'],
            'lines.*.variant_id' => ['nullable', 'uuid'],
            'lines.*.modifier_ids' => ['sometimes', 'array', 'max:20'],
            'lines.*.modifier_ids.*' => ['uuid'],
            'lines.*.components' => ['sometimes', 'array', 'max:30'], // M10d d4.10
            'lines.*.components.*.group_id' => ['required', 'uuid'],
            'lines.*.components.*.item_variant_id' => ['required', 'uuid'],
            'lines.*.qty' => ['required', 'integer', 'between:1,20'],
            'lines.*.note' => ['nullable', 'string', 'max:2000'],
        ]);
        // Only these keys are read: client prices, totals, tax and discounts are ignored (§6).
        $clean = [
            'submit_id' => $data['submit_id'], 'note' => QrService::cleanNote($data['note'] ?? null),
            'lines' => array_map(fn ($l) => ['menu_item_id' => $l['menu_item_id'], 'variant_id' => $l['variant_id'] ?? null,
                'modifier_ids' => $l['modifier_ids'] ?? [], 'components' => $l['components'] ?? null, 'qty' => (int) $l['qty'], 'note' => QrService::cleanNote($l['note'] ?? null)], $data['lines']),
        ];
        $session->forceFill(['last_seen_at' => now()])->save();

        return ApiResponse::ok($this->qr->submit($branch, $session, $clean), 'Order sent', 201);
    }

    /** GET /session/orders: readable after the session closed, until it expires. */
    public function status(Request $request): JsonResponse
    {
        $this->limit($request, 'tenant', '');
        $session = $this->sessionFromCookie($request);
        if (! $session || $session->isExpired()) {
            $this->fail('qr_session_expired', 'Your session has ended. Scan the table code again.', 401);
        }
        if ($session->closed_at === null) {
            $session->forceFill(['last_seen_at' => now()])->save();
        }
        $lines = OrderLine::withTrashed()->whereIn('qr_order_id', QrOrder::query()->where('qr_session_id', $session->id)->select('id'))
            ->with('modifiers', 'components')->orderBy('created_at')->orderBy('id')->get();

        return ApiResponse::ok($this->present->status($session, DiningTable::query()->findOrFail($session->table_id), $lines));
    }

    /** POST /session/requests {type: waiter|bill}; one open request per type per table, dupes return it. */
    public function request(Request $request): JsonResponse
    {
        $this->limit($request, 'tenant', '');
        $session = $this->sessionFromCookie($request);
        if (! $session || $session->isExpired()) {
            $this->fail('qr_session_expired', 'Your session has ended. Scan the table code again.', 401);
        }
        if ($session->closed_at !== null) {
            $this->fail('qr_session_closed', "This table's order is closed.", 409);
        }
        $this->limit($request, 'request', $session->id);
        $data = $request->validate(['type' => ['required', 'in:waiter,bill']]);

        $existing = QrServiceRequest::query()->where('table_id', $session->table_id)->where('type', $data['type'])->where('status', 'open')->first();
        if ($existing) {
            return ApiResponse::ok($this->present->serviceRequest($existing), 'Staff already called');
        }
        $created = QrServiceRequest::query()->create(['branch_id' => $session->branch_id, 'table_id' => $session->table_id,
            'qr_session_id' => $session->id, 'type' => $data['type'], 'status' => 'open']);
        $session->forceFill(['last_seen_at' => now()])->save();
        app(KitchenService::class)->broadcast(Branch::query()->findOrFail($session->branch_id), 'qr.request.created',
            fn () => ['id' => $created->id, 'type' => $created->type, 'table_id' => $created->table_id]);

        return ApiResponse::ok($this->present->serviceRequest($created), 'Staff called', 201);
    }

    // ---- helpers ----

    /** @return array{QrToken, DiningTable, Branch} */
    private function resolveToken(Request $request, string $presented, bool $browse = true): array
    {
        $this->limit($request, 'tenant', '');
        $ip = (string) $request->ip();
        $this->tooMany($this->key('404', $ip), self::LIMITS['404'][0], '404');

        $secret = QrSessions::tokenSecret($presented);
        $hash = $secret === null ? null : QrSessions::hash($secret);
        $token = $hash === null ? null : QrToken::query()->where('token_hash', $hash)->first();
        if (! $token) {
            RateLimiter::hit($this->key('404', $ip), self::LIMITS['404'][1]);
            Log::info('qr.invalid_token', ['ip' => $ip]);
            // §3: unknown, wrong-tenant and malformed tokens get exactly this answer.
            $this->fail('qr_token_invalid', "This code doesn't work. Please ask staff for help.", 404);
        }
        if ($browse) {
            $this->limit($request, 'browse', $hash.'|'.$ip);
        }
        if (! $token->active) {
            $this->fail('qr_token_rotated', 'This code is no longer valid. Please ask staff for a new code.', 410);
        }

        $table = DiningTable::query()->findOrFail($token->table_id);
        $branch = Branch::query()->findOrFail($token->branch_id);
        if ($branch->status !== 'active') {
            $this->fail('qr_branch_closed', 'This restaurant is not taking orders right now.', 423);
        }
        if ($table->archived_at !== null || ! in_array($table->status, ['available', 'occupied'], true)) {
            $this->fail('qr_table_unavailable', 'This table is not taking orders right now. Please ask staff.', 423);
        }

        return [$token, $table, $branch];
    }

    /** Aegis H1: only a table staff have seated (open order or occupied) gets a session. */
    private function seatedOrFail(DiningTable $table): void
    {
        $seated = $table->status === 'occupied'
            || Order::query()->where('table_id', $table->id)->whereIn('status', ['open', 'billed'])->exists();
        if (! $seated) {
            $this->fail('qr_table_not_seated', 'Please ask staff to seat you.', 423);
        }
    }

    /** @return array{QrSession, string} */
    private function openSession(Request $request, QrToken $token, DiningTable $table): array
    {
        $key = $this->key('session-create', $token->token_hash.'|'.$request->ip());
        $this->tooMany($key, self::LIMITS['session-create'][0], 'session-create');
        $open = QrSession::query()->where('table_id', $table->id)->whereNull('closed_at')
            ->where('expires_at', '>', now())->where('last_seen_at', '>', now()->subHours(QrSession::IDLE_HOURS))->count();
        if ($open >= self::MAX_SESSIONS_PER_TABLE) {
            $this->fail('qr_table_session_limit', 'Too many phones at this table. Please order with a phone already in use, or ask staff.', 429,
                ['Retry-After' => '600']);
        }
        RateLimiter::hit($key, self::LIMITS['session-create'][1]);

        $secret = QrSessions::secret();
        $session = QrSession::query()->create([
            'branch_id' => $token->branch_id, 'table_id' => $table->id, 'qr_token_id' => $token->id,
            'cookie_hash' => QrSessions::hash($secret), 'ip_address' => $request->ip(),
            'last_seen_at' => now(), 'expires_at' => now()->addHours(QrSession::ABSOLUTE_HOURS),
        ]);

        return [$session, $secret];
    }

    private function sessionFromCookie(Request $request): ?QrSession
    {
        $value = $request->cookie(QrSessions::COOKIE);
        if (! is_string($value) || $value === '' || strlen($value) > 100) {
            return null;
        }

        return QrSession::query()->where('cookie_hash', QrSessions::hash($value))->first();
    }

    /** §4 order: other table 403, closed 409, expired 401. */
    private function requireSession(Request $request, string $tableId): QrSession
    {
        $session = $this->sessionFromCookie($request);
        if (! $session) {
            $this->fail('qr_session_expired', 'Your session has ended. Scan the table code again.', 401);
        }
        if ($session->table_id !== $tableId) {
            $this->fail('qr_session_wrong_table', 'This code is for another table. Scan the code on your table.', 403);
        }
        if ($session->closed_at !== null) {
            $this->fail('qr_session_closed', "This table's order is closed. Scan again if staff seat you for a new order.", 409);
        }
        if ($session->isExpired()) {
            $this->fail('qr_session_expired', 'Your session has ended. Scan the table code again.', 401);
        }

        return $session;
    }

    /** Check every given limiter first, then count the request on each (pairs of name, key). */
    private function limit(Request $request, string ...$pairs): void
    {
        $keys = [];
        for ($i = 0; $i < count($pairs); $i += 2) {
            $name = $pairs[$i];
            $keys[$name] = $this->key($name, $pairs[$i + 1]);
            $this->tooMany($keys[$name], self::LIMITS[$name][0], $name);
        }
        foreach ($keys as $name => $key) {
            RateLimiter::hit($key, self::LIMITS[$name][1]);
        }
    }

    private function tooMany(string $key, int $max, string $name): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            if (in_array($name, ['404', 'tenant'], true)) {
                Log::warning('qr.limiter', ['limiter' => "qr-{$name}", 'ip' => request()->ip()]);
            }
            $wait = max(1, RateLimiter::availableIn($key));
            $message = in_array($name, ['submit', 'submit-table'], true)
                ? 'Lots of orders from this table just now. Wait a moment or ask staff.' : "Too many tries. Please wait {$wait} seconds.";
            $this->fail('rate_limited', $message, 429, ['Retry-After' => (string) $wait]);
        }
    }

    private function key(string $name, string $suffix): string
    {
        return 'qr-'.$name.':'.$this->tenants->current()?->id.':'.$suffix;
    }

    private function fail(string $code, string $message, int $status, array $headers = []): never
    {
        throw new HttpResponseException(ApiResponse::error($code, $message, $status)->withHeaders($headers));
    }

    /** Dev only (§3): `slug.` prefix when the tenant came from X-Tenant; never in production. */
    public static function plainToken(Request $request, string $slug, string $secret): string
    {
        return ! app()->environment('production') && $request->hasHeader(config('rms.tenant_header')) ? Str::lower($slug).'.'.$secret : $secret;
    }
}
