<?php

namespace App\Core\Authorization;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/** Permissions and built-in roles. Synced into every tenant on provision and upgrade. */
class PermissionCatalog
{
    /** module => [permission => description] */
    public const PERMISSIONS = [
        'foundation' => [
            'business.view' => 'See businesses',
            'business.manage' => 'Create and edit businesses',
            'branches.view' => 'See branches',
            'branches.manage' => 'Create and edit branches',
            'tax.manage' => 'Change taxes and service charges',
            'users.view' => 'See staff accounts',
            'users.manage' => 'Create and edit staff accounts',
            'roles.view' => 'See roles',
            'roles.manage' => 'Create and edit roles',
            'audit.view' => 'Read the audit log',
            // M14b: tenant-wide settings; actions need a tenant-wide grant.
            'notifications.manage' => "Change other staff members' notification preferences",
            'integrations.view' => 'See webhook deliveries, the integration log and integration health',
            'integrations.manage' => 'Add, edit, test, replay and remove webhooks',
            'apikeys.manage' => 'Create, rotate and revoke public API keys',
        ],
        'menu' => [
            'menu.view' => 'See the menu and branch prices',
            'menu.manage' => 'Edit the menu, prices and availability',
        ],
        'tables' => [
            'tables.view' => 'See floors and tables',
            'tables.manage' => 'Edit floors and tables and set table status',
        ],
        'pos' => [
            'orders.view' => 'See orders and bills of the branch',
            'orders.manage' => 'Create orders, add/void lines, issue bills, move table',
            'pos.order.assign' => 'Assign the waiter of an order (M10c)',
            'orders.cancel' => 'Cancel orders and reopen bills',
            'pos.discount' => 'Discounts up to the approval limit',
            'pos.discount.approve' => 'Discounts above the limit',
            'payments.take' => 'Take payments',
            'pos.payment.void' => 'Void a payment before the bill is paid',
            'pos.refund' => 'Refund paid orders',
            'receipts.reprint' => 'Reprint a receipt after the first print',
            'pos.offline' => 'Use the POS offline and sync offline sales',
            'sync.conflicts.manage' => 'Review and resolve offline sync conflicts',
            'pos.shift' => 'Open and close own shift, record cash in/out',
            'pos.shift.approve' => 'Close a shift with a cash variance above the branch limit',
            'pos.shift.view_all' => 'See and close every shift of the branch',
        ],
        'kds' => [
            'kds.view' => 'See kitchen tickets and stations',
            'kds.update' => 'Bump, recall and rush tickets',
            'kds.stations.manage' => 'Create and edit stations and routing',
            'kds.send' => 'Send order lines to the kitchen (POS)',
        ],
        'inventory' => [
            'inventory.view' => 'See stock items, balances, movements and low stock',
            'inventory.manage' => 'Create and edit stock items, units, categories, thresholds and menu stock usage',
            'inventory.adjust' => 'Post stock adjustments, opening stock and stock counts',
            'inventory.wastage' => 'Record and view wastage',
            'inventory.count.approve' => 'Post stock counts whose variance value is above the branch threshold',
            'inventory.transfer' => 'Send, receive and cancel stock transfers between stores and branches',
            'inventory.production' => 'Record production of prep recipes into stock',
            'purchasing.view' => 'See suppliers, purchase orders, goods receipts, supplier invoices, returns and purchase costs',
            'purchasing.manage' => 'Create and edit suppliers, purchase orders and supplier invoices; place orders up to the branch approval limit',
            'purchasing.approve' => 'Approve purchase orders above the branch approval limit',
            'purchasing.receive' => 'Receive goods against purchase orders and return goods to suppliers',
            'purchasing.pay' => 'Record payments against supplier invoices',
        ],
        'customers' => [
            'customers.view' => 'Search and open customers',
            'customers.manage' => 'Create and edit customers and their marketing consent',
            'customers.erase' => 'Anonymise a customer (irreversible)',
            'loyalty.manage' => 'Set up the loyalty programme and tiers, and adjust customer points',
            'loyalty.redeem' => 'Redeem customer points as a discount on a POS order',
            'customers.feedback' => 'Record and resolve customer feedback, with goodwill points',
            'customers.campaigns' => 'Manage customer segments and export opted-in contacts',
        ],
        'staff' => [
            'staff.manage' => 'Create and edit employee profiles, branch assignments and attendance PINs',
            'staff.pay.view' => 'See hourly rates and export payroll',
            'rota.manage' => 'Plan and publish rota shifts',
            'attendance.clock' => 'Clock in and out (own login or employee PIN) at the branch',
            'attendance.manage' => 'Edit attendance records and see timesheets',
        ],
        'finance' => [
            'finance.view' => 'See reconciliation, petty cash, tax summaries and closes',
            'finance.reconcile' => 'Reconcile payments per business day and enter card settlements',
            'expenses.manage' => 'Record and void expenses and petty cash top-ups',
            'expenses.approve' => 'Approve or reject expenses over the branch threshold',
            'finance.close' => 'Close business days and months, set finance branch settings',
            'finance.reopen' => 'Reopen a closed day or month (with reason)',
            'finance.export' => 'Export the accounting journal and edit account mapping',
        ],
        'reports' => [
            'reports.view' => 'Sales, payments, tax, void/refund and stock reports',
            'reports.export' => 'Download reports as CSV',
            'reports.compare' => 'Compare branches and consolidated dashboard',
            'dashboard.view' => 'Owner/manager dashboard',
        ],
        'reservations' => [
            'reservations.view' => 'See reservations, the waitlist and upcoming table bookings',
            'reservations.manage' => 'Add, edit, confirm, seat, cancel and mark no-show reservations; manage the waitlist',
        ],
        'online_ordering' => [
            'online.view' => 'See online ordering settings and delivery zones',
            'online.manage' => 'Change online ordering settings and delivery zones',
            'online.orders' => 'Handle online orders: accept, reject, progress, cancel, assign riders',
        ],
        'kiosk' => [
            'kiosk.manage' => 'Add, pair, re-pair and disable self-service kiosks; change kiosk settings',
        ],
        'qr' => [
            'qr.approve' => 'Approve or reject QR orders, handle table requests, close QR sessions',
            'qr.manage' => 'Create, rotate and deactivate table QR codes',
        ],
    ];

    public const OWNER = 'Owner';

    /** Built-in roles besides Owner, which always holds everything. */
    public const ROLES = [
        'Manager' => ['business.view', 'branches.view', 'branches.manage', 'tax.manage', 'users.view', 'users.manage', 'roles.view', 'audit.view', 'notifications.manage', 'menu.view', 'menu.manage', 'tables.view', 'tables.manage', 'orders.view', 'orders.manage', 'pos.order.assign', 'orders.cancel', 'pos.discount', 'pos.discount.approve', 'payments.take', 'pos.payment.void', 'pos.refund', 'receipts.reprint', 'kds.view', 'kds.update', 'kds.stations.manage', 'kds.send', 'pos.offline', 'sync.conflicts.manage', 'pos.shift', 'pos.shift.approve', 'pos.shift.view_all', 'inventory.view', 'inventory.manage', 'inventory.adjust', 'inventory.wastage', 'inventory.count.approve', 'inventory.transfer', 'inventory.production', 'purchasing.view', 'purchasing.manage', 'purchasing.approve', 'purchasing.receive', 'purchasing.pay', 'customers.view', 'customers.manage', 'customers.erase', 'loyalty.manage', 'loyalty.redeem', 'customers.feedback', 'customers.campaigns', 'staff.manage', 'rota.manage', 'attendance.clock', 'attendance.manage', 'finance.view', 'finance.reconcile', 'expenses.manage', 'expenses.approve', 'finance.close', 'finance.export', 'reports.view', 'reports.export', 'reports.compare', 'dashboard.view', 'qr.approve', 'qr.manage', 'reservations.view', 'reservations.manage', 'online.view', 'online.manage', 'online.orders', 'kiosk.manage'],
        'Cashier' => ['branches.view', 'menu.view', 'tables.view', 'orders.view', 'orders.manage', 'pos.discount', 'payments.take', 'kds.view', 'kds.send', 'pos.offline', 'pos.shift', 'customers.view', 'customers.manage', 'loyalty.redeem', 'customers.feedback', 'attendance.clock', 'qr.approve', 'reservations.view', 'reservations.manage', 'online.orders'],
        'Kitchen' => ['branches.view', 'menu.view', 'orders.view', 'kds.view', 'kds.update', 'inventory.wastage', 'inventory.production', 'attendance.clock'],
    ];

    /** Codes removed from system roles later; sync() revokes them from existing tenants. M14b: integrations are tenant-wide. */
    public const REVOKED = [
        'Manager' => ['integrations.view', 'integrations.manage', 'apikeys.manage'],
    ];

    public function sync(Connection $db): void
    {
        $db->transaction(function () use ($db) {
            foreach (self::PERMISSIONS as $module => $permissions) {
                foreach ($permissions as $code => $description) {
                    if (! $db->table('permissions')->where('permission_code', $code)->exists()) {
                        $db->table('permissions')->insert(['id' => (string) Str::uuid7(), 'module_code' => $module, 'permission_code' => $code, 'description' => $description, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
            }

            $ids = $db->table('permissions')->pluck('id', 'permission_code');
            $roles = [self::OWNER => $ids->keys()->all()] + self::ROLES;

            foreach ($roles as $name => $codes) {
                $roleId = $db->table('roles')->where('name', $name)->value('id');

                if (! $roleId) {
                    $roleId = (string) Str::uuid7();
                    $db->table('roles')->insert(['id' => $roleId, 'name' => $name, 'is_system' => true, 'created_at' => now(), 'updated_at' => now()]);
                }

                foreach ($codes as $code) {
                    if (isset($ids[$code])) {
                        $db->table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$code]]);
                    }
                }
            }

            foreach (self::REVOKED as $name => $codes) {
                $roleId = $db->table('roles')->where('name', $name)->where('is_system', true)->value('id');
                $revoke = collect($codes)->map(fn ($c) => $ids[$c] ?? null)->filter()->values()->all();
                if ($roleId && $revoke) {
                    $db->table('role_permissions')->where('role_id', $roleId)->whereIn('permission_id', $revoke)->delete();
                }
            }
        });
    }
}
