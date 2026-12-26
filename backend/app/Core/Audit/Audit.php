<?php

namespace App\Core\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Audit
{
    private const SECRET = ['password', 'password_hash', 'token_hash', 'tracking_token_hash', 'tracking_token_encrypted', 'secret_encrypted', 'key_hash'];

    /** Customer details: audit rows can never be rewritten, so anonymise could not clear them. The key stays, the value does not. */
    private const PERSONAL = ['customer_name', 'customer_phone', 'delivery_address'];

    /** Call inside the same transaction as the change being recorded. */
    public static function record(string $action, Model $entity, ?array $old = null, ?array $new = null, ?string $branchId = null): void
    {
        $clean = fn (?array $values) => $values === null ? null : json_encode(self::clean($values));

        DB::connection('tenant')->table('audit_logs')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => auth()->id(),
            'branch_id' => $branchId,
            'action' => $action,
            'entity_type' => $entity->getTable(),
            'entity_id' => $entity->getKey(),
            'old_values' => $clean($old),
            'new_values' => $clean($new),
            'ip_address' => request()->ip(),
        ]);
    }

    private static function clean(array $values): array
    {
        $values = array_diff_key($values, array_flip(self::SECRET));
        foreach (self::PERSONAL as $key) {
            if (isset($values[$key])) {
                $values[$key] = '[redacted]';
            }
        }

        return $values;
    }

    public static function created(Model $entity, ?string $branchId = null): void
    {
        self::record('created', $entity, null, $entity->attributesToArray(), $branchId);
    }

    /** Save pending changes on a model and record only what differed. */
    public static function saveWithTrail(Model $entity, ?string $branchId = null): void
    {
        $dirty = $entity->getDirty();

        if (! $dirty) {
            return;
        }

        $old = array_intersect_key($entity->getRawOriginal(), $dirty);
        $entity->getConnection()->transaction(function () use ($entity, $old, $dirty, $branchId) {
            $entity->save();
            self::record('updated', $entity, $old, $dirty, $branchId);
        });
    }
}
