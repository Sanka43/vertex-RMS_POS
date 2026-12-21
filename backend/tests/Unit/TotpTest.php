<?php

use App\Core\Platform\Totp;

it('matches the RFC 6238 SHA-1 test vectors', function (int $time, string $code) {
    $secret = Totp::base32('12345678901234567890');
    expect($secret)->toBe('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')
        ->and(Totp::code($secret, Totp::step($time), 8))->toBe($code)
        ->and(Totp::code($secret, Totp::step($time)))->toBe(substr($code, 2));
})->with([
    [59, '94287082'], [1111111109, '07081804'], [1111111111, '14050471'],
    [1234567890, '89005924'], [2000000000, '69279037'], [20000000000, '65353130'],
]);

it('matches the RFC 4648 base32 vectors', function (string $plain, string $encoded) {
    expect(Totp::base32($plain))->toBe($encoded);
})->with([['f', 'MY'], ['fo', 'MZXQ'], ['foo', 'MZXW6'], ['foob', 'MZXW6YQ'], ['fooba', 'MZXW6YTB'], ['foobar', 'MZXW6YTBOI']]);

it('allows one step of drift each way and only steps later than the last used one', function () {
    $secret = Totp::newSecret();
    $now = 1_800_000_015;
    $step = Totp::step($now);
    expect(strlen($secret))->toBe(32);
    foreach ([-2 => null, -1 => $step - 1, 0 => $step, 1 => $step + 1, 2 => null] as $drift => $expected) {
        expect(Totp::match($secret, Totp::code($secret, $step + $drift), $now))->toBe($expected);
    }
    expect(Totp::match($secret, Totp::code($secret, $step), $now, $step))->toBeNull()
        ->and(Totp::match($secret, Totp::code($secret, $step - 1), $now, $step))->toBeNull()
        ->and(Totp::match($secret, Totp::code($secret, $step + 1), $now, $step))->toBe($step + 1);
});

it('builds an otpauth URI that authenticator apps read', function () {
    expect(Totp::uri('ABC', 'Universal RMS Platform', 'a+b@x.test'))
        ->toBe('otpauth://totp/Universal%20RMS%20Platform:a%2Bb%40x.test?secret=ABC&issuer=Universal%20RMS%20Platform&algorithm=SHA1&digits=6&period=30');
});
