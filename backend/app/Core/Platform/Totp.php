<?php

namespace App\Core\Platform;

use SensitiveParameter;

/** RFC 6238 time-based codes: SHA-1, 30 seconds, 6 digits, the values every authenticator app supports. */
class Totp
{
    public const PERIOD = 30;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** 160 random bits, the length RFC 4226 recommends, as 32 base32 characters. */
    public static function newSecret(): string
    {
        return self::base32(random_bytes(20));
    }

    /** Base32 (RFC 4648) without padding. */
    public static function base32(#[SensitiveParameter] string $bytes): string
    {
        $bits = implode('', array_map(fn (string $c) => sprintf('%08b', ord($c)), str_split($bytes)));

        return implode('', array_map(fn (string $five) => self::ALPHABET[bindec(str_pad($five, 5, '0'))], str_split($bits, 5)));
    }

    public static function step(int $timestamp): int
    {
        return intdiv($timestamp, self::PERIOD);
    }

    public static function code(#[SensitiveParameter] string $secret, int $step, int $digits = 6): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::bytes($secret), true);
        $number = unpack('N', $hash, ord($hash[19]) & 0x0F)[1] & 0x7FFFFFFF;

        return str_pad((string) ($number % 10 ** $digits), $digits, '0', STR_PAD_LEFT);
    }

    /** The step this code belongs to, with one step of clock drift each way and later than $after; null = refused. */
    public static function match(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, int $timestamp, int $after = 0): ?int
    {
        foreach ([-1, 0, 1] as $drift) {
            $step = self::step($timestamp) + $drift;
            if ($step > $after && hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public static function uri(#[SensitiveParameter] string $secret, string $issuer, string $account): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account).'?'.http_build_query([
            'secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private static function bytes(#[SensitiveParameter] string $secret): string
    {
        $bits = implode('', array_map(fn (string $c) => sprintf('%05b', strpos(self::ALPHABET, $c)), str_split($secret)));

        return implode('', array_map(fn (string $eight) => chr(bindec($eight)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
    }
}
