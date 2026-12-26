<?php

namespace App\Modules\Integrations;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Modules\Users\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Notification centre (docs/m14-spec.md "b. API"): own inbox and preferences for any signed-in user; others' preferences need notifications.manage. */
class NotificationController
{
    public function __construct(private Access $access) {}

    public function index(Request $request): JsonResponse
    {
        $d = $request->validate(['unread' => ['nullable', 'boolean']]);
        $q = DB::connection('tenant')->table('notifications')->where('user_id', $request->user()->id);
        $unread = (clone $q)->whereNull('read_at')->count();
        $page = $q->when(! empty($d['unread']), fn ($q) => $q->whereNull('read_at'))->orderByDesc('created_at')->orderByDesc('id')->paginate(30);

        return ApiResponse::ok(array_map(fn ($n) => ['id' => $n->id, 'event' => $n->event, 'title' => $n->title, 'body' => $n->body, 'branch_id' => $n->branch_id,
            'data' => json_decode((string) $n->data, true), 'read_at' => $n->read_at, 'created_at' => $n->created_at], $page->items()),
            'OK', 200, ['unread' => $unread, 'page' => $page->currentPage(), 'total' => $page->total()]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $n = DB::connection('tenant')->table('notifications')->where('user_id', $request->user()->id)->where('id', $notification)->update(['read_at' => DB::raw('coalesce(read_at, now())')]);
        abort_if($n === 0, 404);

        return ApiResponse::ok(null, 'Marked as read.');
    }

    public function readAll(Request $request): JsonResponse
    {
        $n = DB::connection('tenant')->table('notifications')->where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return ApiResponse::ok(['marked' => $n], 'All marked as read.');
    }

    public function preferences(Request $request, ?string $user = null): JsonResponse
    {
        return ApiResponse::ok($this->prefs($this->target($request, $user)));
    }

    public function updatePreferences(Request $request, ?string $user = null): JsonResponse
    {
        $uid = $this->target($request, $user);
        $d = $request->validate(['preferences' => ['required', 'array', 'min:1', 'max:20'], 'preferences.*.event' => ['required', 'in:'.implode(',', array_keys(Events::NOTIFICATIONS))],
            'preferences.*.in_app' => ['required', 'boolean'], 'preferences.*.email' => ['required', 'boolean'], 'preferences.*.sms' => ['required', 'boolean']]);
        $db = DB::connection('tenant');
        foreach ($d['preferences'] as $p) {
            $db->table('notification_preferences')->upsert([['user_id' => $uid, 'event' => $p['event'], 'in_app' => $p['in_app'], 'email' => $p['email'], 'sms' => $p['sms'],
                'created_at' => now(), 'updated_at' => now()]], ['user_id', 'event'], ['in_app', 'email', 'sms', 'updated_at']);
        }

        return ApiResponse::ok($this->prefs($uid), 'Preferences saved.');
    }

    private function target(Request $request, ?string $user): string
    {
        if ($user === null || $user === $request->user()->id) {
            return $request->user()->id;
        }
        $this->access->authorize($request->user(), 'notifications.manage');

        return User::query()->findOrFail($user)->id;
    }

    private function prefs(string $uid): array
    {
        $saved = DB::connection('tenant')->table('notification_preferences')->where('user_id', $uid)->get()->keyBy('event');

        return ['user_id' => $uid, 'preferences' => array_map(fn ($e, $v) => ['event' => $e, 'label' => $v[0],
            'in_app' => (bool) ($saved[$e]->in_app ?? true), 'email' => (bool) ($saved[$e]->email ?? false), 'sms' => (bool) ($saved[$e]->sms ?? false)],
            array_keys(Events::NOTIFICATIONS), Events::NOTIFICATIONS)];
    }
}
