<?php

namespace App\Modules\Customers;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\RuleViolation;
use App\Core\Licensing\Entitlements;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Business\Business;
use App\Modules\Pos\Order;
use App\Modules\Users\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Customer rules shared by the customers API and the POS link (docs/m8-spec.md decisions 1, 2, 10, 13). */
class CustomerService
{
    public function __construct(private Access $access, private Entitlements $entitlements, private TenantManager $tenants) {}

    /** Decision 10: Sri Lankan numbers become +94XXXXXXXXX; others keep their + form. */
    public static function normalisePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $p = preg_replace('/[\s\-().]/', '', $phone);
        $digits = ltrim($p, '+');
        if (! ctype_digit($digits)) {
            throw new RuleViolation('phone_invalid', 'Enter a valid phone number.', 422);
        }
        if (! str_starts_with($p, '+') && preg_match('/^0\d{9}$/', $p)) {
            return '+94'.substr($p, 1);
        }
        if (preg_match('/^94\d{9}$/', $digits)) {
            return '+'.$digits;
        }
        if (str_starts_with($p, '+') && ! str_starts_with($digits, '94') && preg_match('/^\d{7,15}$/', $digits)) {
            return $p;
        }

        throw new RuleViolation('phone_invalid', 'Enter a valid phone number.', 422);
    }

    /** @return list<string> businesses where the user holds the permission (tenant-wide grant = all). */
    public function businessIds(User $user, string $permission): array
    {
        $grants = $this->access->grants($user)->where('permission_code', $permission);
        if ($grants->contains(fn ($g) => $g->business_id === null)) {
            return Business::query()->orderBy('created_at')->pluck('id')->all();
        }

        return Business::query()->whereIn('id', $grants->pluck('business_id')->unique()->all())->orderBy('created_at')->pluck('id')->all();
    }

    /** The business a request works in: the given one if allowed (else 403), otherwise the first allowed. */
    public function business(User $user, string $permission, ?string $businessId): string
    {
        $ids = $this->businessIds($user, $permission);
        if ($businessId !== null ? ! in_array($businessId, $ids, true) : $ids === []) {
            throw new AuthorizationException;
        }

        return $businessId ?? $ids[0];
    }

    /** A customer of a business the user holds the permission in; anything else is a 404. */
    public function find(User $user, string $permission, string $id, bool $lock = false): Customer
    {
        $q = Customer::query()->whereIn('business_id', $this->businessIds($user, $permission));

        return ($lock ? $q->lockForUpdate() : $q)->findOrFail($id);
    }

    public static function displayName(Customer $c): string
    {
        return mb_substr(trim($c->first_name.' '.($c->last_name ?? '')), 0, 60);
    }

    /**
     * POS link (spec "POS link"): set or clear the order's customer and refresh the receipt snapshot.
     * Caller holds the order lock and saves the order. Another business's customer is a 404.
     */
    public function attach(User $user, Branch $branch, Order $order, ?string $customerId): void
    {
        if ((int) $order->loyalty_points_redeemed > 0 && $customerId !== $order->customer_id) {
            throw new RuleViolation('loyalty_redeemed', 'Remove the points redemption before changing the customer.', 409);
        }
        if ($customerId === null) {
            if ($order->customer_id !== null) { // The snapshot came from the customer; anonymise could not find it once unlinked.
                $order->fill(['customer_name' => null, 'customer_phone' => null]);
            }
            $order->customer_id = null;

            return;
        }
        if (! $this->entitlements->allows($this->tenants->current(), 'customers')) { // The POS routes are only gated by module:pos.
            throw new RuleViolation('module_not_licensed', 'This feature is not included in your plan.', 403);
        }
        if (! $this->access->allows($user, 'customers.view', $branch->business_id, $branch->id)) {
            throw new AuthorizationException;
        }
        // Locked so an anonymise running at the same time cannot be followed by a fresh snapshot.
        $customer = Customer::query()->where('business_id', $branch->business_id)->sharedLock()->find($customerId)
            ?? throw (new ModelNotFoundException)->setModel(Customer::class, [$customerId]);
        if ($customer->status !== 'active') {
            throw new RuleViolation('customer_inactive', 'This customer is not active.', 422);
        }
        $order->customer_id = $customer->id;
        $order->customer_name = self::displayName($customer);
        $order->customer_phone = $customer->phone;
        Audit::record('customer.attached', $order, null, ['customer_id' => $customer->id], $branch->id);
    }

    /**
     * Clear a customer's personal data and the copies on their orders; returns the number of orders cleared.
     * Also used by a restore, to repeat what was anonymised after the backup was taken.
     */
    public static function erase(Connection $db, string $customerId): int
    {
        $db->table('customers')->where('id', $customerId)->update(['first_name' => '', 'last_name' => null, 'phone' => null, 'email' => null,
            'date_of_birth' => null, 'notes' => null, 'marketing_consent' => false, 'consent_updated_at' => now(),
            'opt_in_at' => null, 'opt_out_at' => now(), 'consent_source' => null,
            'status' => 'anonymised', 'anonymised_at' => now(), 'updated_at' => now()]);

        $db->table('customer_notes')->where('customer_id', $customerId)->delete(); // M12a: preferences are personal data

        return $db->table('orders')->where('customer_id', $customerId)->update(['customer_name' => null, 'customer_phone' => null, 'delivery_address' => null]);
    }

    /** Clear the customer's name and phone from stored Idempotency-Key responses (kept 24 h); the replay itself keeps working. */
    public function scrubReplays(string $customerId): void
    {
        $rows = DB::connection('tenant')->table('idempotency_keys')->whereRaw('response_body::text LIKE ?', ["%{$customerId}%"])->lockForUpdate()->get();
        foreach ($rows as $row) {
            $body = json_decode($row->response_body, true);
            self::scrub($body, $customerId);
            DB::connection('tenant')->table('idempotency_keys')->where('user_id', $row->user_id)->where('key', $row->key)
                ->update(['response_body' => json_encode($body)]);
        }
    }

    private static function scrub(array &$node, string $customerId): void
    {
        if (($node['customer_id'] ?? null) === $customerId) {
            $node = array_replace($node, array_fill_keys(array_intersect(['customer_name', 'customer_phone', 'delivery_address'], array_keys($node)), null));
        }
        foreach ($node as &$child) {
            if (is_array($child)) {
                self::scrub($child, $customerId);
            }
        }
    }
}
