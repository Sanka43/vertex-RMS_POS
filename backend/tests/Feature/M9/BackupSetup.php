<?php

use App\Core\Backup\BackupFiles;
use App\Core\Backup\BackupService;
use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__.'/../M8/Setup.php';

/** M9: backup folders and a key pair in a temporary folder outside the project, plus helpers to compare databases. */
function backupSetup(object $t): void
{
    $t->tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rms-backup-test-'.bin2hex(random_bytes(6));
    $t->folder = $t->tmp.DIRECTORY_SEPARATOR.'main';
    $t->second = $t->tmp.DIRECTORY_SEPARATOR.'copy';
    File::ensureDirectoryExists($t->folder);
    File::ensureDirectoryExists($t->second);
    $t->keyFile = $t->tmp.DIRECTORY_SEPARATOR.'private.key';
    $pair = sodium_crypto_box_keypair();
    file_put_contents($t->keyFile, base64_encode(sodium_crypto_box_secretkey($pair)));
    config(['rms.backup.path' => $t->folder, 'rms.backup.copy_path' => $t->second,
        'rms.backup.public_key' => base64_encode(sodium_crypto_box_publickey($pair)), 'rms.backup.session_wait_seconds' => 15]);

    /** Run a command; returns [exit code, output]. */
    $t->cmd = function (string $name, array $arguments = []) {
        $output = new BufferedOutput; // Artisan::output() would hold the migrate command that a restore runs inside.

        return [Artisan::call($name, $arguments, $output), $output->fetch()];
    };
    $t->newest = fn (?Tenant $tenant) => BackupFiles::in($t->folder)[$tenant->id ?? 'control'][0]['path'];
    $t->asAdmin = fn (Tenant $tenant, Closure $work) => BackupService::withConnection(BackupService::adminConfig($tenant->database()->firstOrFail()), $work);
    /** Hash of every row of every table, so any difference shows. */
    $t->print = fn (Tenant $tenant) => ($t->asAdmin)($tenant, function (Connection $db) {
        $tables = array_column($db->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename"), 'tablename');

        return array_combine($tables, array_map(fn ($x) => $db->selectOne(
            "SELECT count(*) || ':' || coalesce(md5(string_agg(r::text, '|' ORDER BY r::text)), '') AS h FROM \"{$x}\" r")->h, $tables));
    });
    $t->grants = fn (Tenant $tenant) => ($t->asAdmin)($tenant, fn (Connection $db) => array_column($db->select(
        "SELECT table_name || ':' || privilege_type AS g FROM information_schema.role_table_grants WHERE grantee = ? ORDER BY 1",
        [$tenant->database()->firstOrFail()->username_encrypted]), 'g'));
    $t->role = fn (Tenant $tenant) => (array) DB::connection('provisioner')->selectOne(
        'SELECT rolname, rolcanlogin, rolsuper, rolcreatedb, rolcreaterole, rolconnlimit FROM pg_roles WHERE rolname = ?',
        [$tenant->database()->firstOrFail()->username_encrypted]);
    $t->pointer = fn (Tenant $tenant) => (array) DB::connection('control')->table('tenant_database_connections')->where('tenant_id', $tenant->id)->first();
    $t->databases = fn (string $like = 'rms_test_%') => array_column(DB::connection('provisioner')
        ->select('SELECT datname FROM pg_database WHERE datname LIKE ? ORDER BY 1', [$like]), 'datname');
}

/** A second full demo tenant beside $t->tenant, with its own tokens and helpers. */
function otherTenant(object $t): object
{
    $other = new class($t) extends stdClass
    {
        public function __construct(private object $test) {}

        public function newTenant(string $name): Tenant
        {
            return $this->test->newTenant('Other Cafe');
        }

        public function json(mixed ...$arguments): mixed
        {
            return $this->test->json(...$arguments);
        }
    };
    m8Setup($other);

    return $other;
}

/** Paid order with a customer, a refund and stock that moved. */
function trade(object $t): void
{
    $cola = ($t->stockItem)('COLA');
    ($t->link)($t->ids['teaItem'], [$cola => '1']);
    ($t->opening)($cola, '20');
    $customer = ($t->req)('cashier', 'POST', '/customers', ['first_name' => 'Nimal', 'phone' => '0771234567'])->assertCreated()->json('data.id');
    [$order, $bill] = ($t->billed)(['order_type' => 'takeaway', 'customer_id' => $customer, 'lines' => [($t->teaLine)(3), ($t->kottuLine)(1)]]);
    ($t->pay)($order['id'], $bill['id'], [['cash', $bill['grand_total']]]);
    ($t->refund)($order['id'], [['bill_line_id' => $bill['lines'][0]['id'], 'quantity' => 1]]);
    [$t->customer, $t->cola] = [$customer, $cola];
}

function disconnectTenant(): void
{
    app(TenantManager::class)->disconnect();
}
