<?php

namespace App\Modules\Integrations;

use App\Core\Http\RuleViolation;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * SSRF guard for outbound calls (docs/m14-spec.md "b. Decisions" 4): https only, no credentials in the URL, and every address the
 * host resolves to must be public. The caller pins the connection to the checked address, so DNS cannot change between check and send.
 */
class UrlGuard
{
    /** Loopback, private, link-local, CGNAT, multicast, reserved, documentation and IPv6 equivalents (mapped v4 checked as v4). IPv4-compatible, mapped, Teredo and 6to4
     * ranges are blocked outright (review L1): they can carry an internal IPv4. */
    public const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
        '::/96', '::/128', '::1/128', '::ffff:0:0/96', '2001::/32', '2002::/16', '64:ff9b::/96', '100::/64', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    /** @var callable(string): list<string> */
    private $resolver;

    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? self::dns(...);
    }

    /** Shape only (on save): https, a host name, no user:pass. */
    public static function validShape(string $url): bool
    {
        $p = parse_url($url);

        return is_array($p) && strtolower($p['scheme'] ?? '') === 'https' && ! empty($p['host']) && ! isset($p['user']) && ! isset($p['pass'])
            && strlen($url) <= 500;
    }

    /** @return array{host: string, port: int, ip: string} the address to pin; throws unsafe_url */
    public function check(string $url): array
    {
        if (! self::validShape($url)) {
            throw new RuleViolation('unsafe_url', 'Webhook URLs must start with https:// and hold no user name or password.', 422);
        }
        $p = parse_url($url);
        $host = strtolower(trim($p['host'], '[]'));
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            throw new RuleViolation('unsafe_url', 'The webhook host could not be found.', 422);
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new RuleViolation('unsafe_url', 'Webhook URLs must point to a public internet address.', 422);
            }
        }

        return ['host' => $host, 'port' => (int) ($p['port'] ?? 443), 'ip' => $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        return ! IpUtils::checkIp($ip, self::BLOCKED);
    }

    /** @return list<string> */
    private static function dns(string $host): array
    {
        $out = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            foreach (@dns_get_record($host, $type) ?: [] as $r) {
                $out[] = $r['ip'] ?? $r['ipv6'] ?? null;
            }
        }

        return array_values(array_filter($out));
    }
}
