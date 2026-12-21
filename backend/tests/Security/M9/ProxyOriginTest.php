<?php

use App\Core\Http\EnvList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Reverb\Application as ReverbApp;
use Laravel\Reverb\Connection;
use Laravel\Reverb\Protocols\Pusher\Exceptions\InvalidOrigin;
use Laravel\Reverb\Protocols\Pusher\Server;

require_once __DIR__.'/../../Feature/M8/PlatformSetup.php';

/** Evaluate a config file as if these were the environment values; null = not set. */
function configWith(string $file, array $env): array
{
    $old = $_SERVER;
    $oldEnv = $_ENV;
    foreach ($env as $k => $v) {
        unset($_SERVER[$k], $_ENV[$k]);
        if ($v !== null) {
            $_SERVER[$k] = $_ENV[$k] = $v;
        }
    }
    try {
        return require config_path("{$file}.php");
    } finally {
        $_SERVER = $old;
        $_ENV = $oldEnv;
    }
}

beforeEach(function () {
    Route::get('/api/v1/test-ip', fn (Request $r) => ['ip' => $r->ip(), 'host' => $r->getHost()]);
    $this->seen = fn (string $from, array $headers) => $this->withServerVariables(['REMOTE_ADDR' => $from])
        ->getJson('/api/v1/test-ip', $headers)->assertOk()->json();
});

it('ignores a forged X-Forwarded-For unless the request comes from a trusted proxy', function () {
    $forged = ['X-Forwarded-For' => '1.2.3.4', 'X-Forwarded-Host' => 'evil.test'];

    config(['trustedproxy.proxies' => []]);
    expect(($this->seen)('203.0.113.9', $forged))->toBe(['ip' => '203.0.113.9', 'host' => 'localhost']);

    config(['trustedproxy.proxies' => ['10.0.0.0/24']]);
    expect(($this->seen)('203.0.113.9', $forged))->toBe(['ip' => '203.0.113.9', 'host' => 'localhost'])
        ->and(($this->seen)('10.0.0.7', ['X-Forwarded-For' => '1.2.3.4'])['ip'])->toBe('1.2.3.4')
        // The proxy appends the address it saw, so what the client wrote before it does not count.
        ->and(($this->seen)('10.0.0.7', ['X-Forwarded-For' => '1.2.3.4, 198.51.100.5'])['ip'])->toBe('198.51.100.5');
});

it('does not let a forged X-Forwarded-For escape the login limit or reach the audit log', function () {
    platformSetup($this);
    ($this->operator)('admin@platform.test');
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    $try = fn (int $i) => $this->postJson('/api/v1/platform/auth/login', ['email' => 'admin@platform.test', 'password' => 'wrong'], ['X-Forwarded-For' => "1.2.3.{$i}"]);

    foreach (range(1, 5) as $i) {
        $try($i)->assertStatus(401);
    }
    $try(6)->assertStatus(429);
    expect(DB::connection('control')->table('platform_audit_logs')->where('action', 'platform.login_failed')->pluck('metadata')
        ->map(fn ($m) => json_decode($m)->ip)->unique()->all())->toBe(['203.0.113.9']);
});

it('reads trusted proxies from a comma list and never trusts everyone', function () {
    expect(configWith('trustedproxy', ['TRUSTED_PROXIES' => ' 10.0.0.1, 172.18.0.0/16 ,fd00::/8'])['proxies'])->toBe(['10.0.0.1', '172.18.0.0/16', 'fd00::/8'])
        ->and(configWith('trustedproxy', ['TRUSTED_PROXIES' => null])['proxies'])->toBe([])
        ->and(configWith('trustedproxy', ['TRUSTED_PROXIES' => ''])['proxies'])->toBe([])
        ->and(EnvList::proxies('*, **, REMOTE_ADDR, PRIVATE_SUBNETS, 0.0.0.0/0, ::/0, 10.0.0.1/33, 10.0.0.1/, nginx'))->toBe([]);
});

it('allows only listed CORS origins, and the Vite dev server when nothing is set locally', function () {
    $origins = fn (?string $value, string $env) => configWith('cors', ['CORS_ALLOWED_ORIGINS' => $value, 'APP_ENV' => $env])['allowed_origins'];
    expect($origins('https://rms.example.com, https://b.example.com', 'production'))->toBe(['https://rms.example.com', 'https://b.example.com'])
        ->and($origins(null, 'production'))->toBe([])
        ->and($origins('*', 'production'))->toBe([])
        ->and($origins(null, 'local'))->toBe(['http://localhost:5173', 'http://127.0.0.1:5173']);

    config(['cors.allowed_origins' => ['https://rms.example.com', 'https://b.example.com']]);
    $this->getJson('/api/v1/test-ip', ['Origin' => 'https://rms.example.com'])->assertHeader('Access-Control-Allow-Origin', 'https://rms.example.com');
    $this->getJson('/api/v1/test-ip', ['Origin' => 'https://evil.test'])->assertHeaderMissing('Access-Control-Allow-Origin');

    config(['cors.allowed_origins' => []]);
    $this->getJson('/api/v1/test-ip', ['Origin' => 'https://evil.test'])->assertOk()->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('lets only listed hosts open a Reverb connection', function () {
    $hosts = fn (?string $value, string $env) => configWith('reverb', ['REVERB_ALLOWED_ORIGINS' => $value, 'APP_ENV' => $env])['apps']['apps'][0]['allowed_origins'];
    expect($hosts('rms.example.com', 'production'))->toBe(['rms.example.com'])
        ->and($hosts(null, 'production'))->toBe([])
        ->and($hosts('*', 'production'))->toBe([])
        ->and($hosts(null, 'local'))->toBe(['localhost', '127.0.0.1']);

    // Reverb's own check, against the hosts above.
    $verify = new ReflectionMethod(Server::class, 'verifyOrigin');
    $open = function (array $allowed, string $origin) use ($verify) {
        // Only the app's origin list and the origin matter here, so the socket itself is left out.
        $connection = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
        (function () use ($allowed, $origin) {
            $this->application = new ReverbApp('id', 'key', 'secret', 60, 30, $allowed, 10_000);
            $this->origin = $origin;
        })->call($connection);
        $verify->invoke((new ReflectionClass(Server::class))->newInstanceWithoutConstructor(), $connection);
    };
    $open($hosts('rms.example.com', 'production'), 'https://rms.example.com');
    $open($hosts(null, 'local'), 'http://localhost:5173');
    expect(fn () => $open($hosts('rms.example.com', 'production'), 'https://other-site.example'))->toThrow(InvalidOrigin::class)
        ->and(fn () => $open([], 'https://rms.example.com'))->toThrow(InvalidOrigin::class);
});
