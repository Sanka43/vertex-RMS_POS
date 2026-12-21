<?php

namespace App\Core\Http;

/** Comma lists from the environment, used inside config files so they survive `config:cache` (docs/m9-spec.md area 2). */
final class EnvList
{
    /** @return list<string> trimmed entries; a bare "*" is dropped, because "everyone" is never a valid setting here */
    public static function of(?string $value): array
    {
        $entries = array_map(trim(...), explode(',', (string) $value));

        return array_values(array_filter($entries, fn ($e) => trim($e, '*') !== ''));
    }

    /**
     * Only plain addresses and real ranges. Anything that would mean "whoever connects" is dropped
     * (`*`, `REMOTE_ADDR`, `0.0.0.0/0`), so a mistake leaves nobody trusted.
     *
     * @return list<string>
     */
    public static function proxies(?string $value): array
    {
        return array_values(array_filter(self::of($value), function (string $entry) {
            [$ip, $bits] = explode('/', $entry, 2) + [1 => null];
            if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                return false;
            }

            return $bits === null || (ctype_digit($bits) && $bits >= 1 && $bits <= (str_contains($ip, ':') ? 128 : 32));
        }));
    }
}
