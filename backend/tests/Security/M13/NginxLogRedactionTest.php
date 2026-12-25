<?php

/**
 * M13 review M2 (docs/m13-security-review.md): the nginx access log must not record live public tokens.
 * Applies each regex of the `$rms_log_uri` map in deploy/web/nginx.conf.template the way nginx does (first match wins).
 */
function rmsLogUri(string $uri): string
{
    $tpl = file_get_contents(dirname(__DIR__, 4).'/deploy/web/nginx.conf.template');
    preg_match('/map \$uri \$rms_log_uri \{(.*?)\n\}/s', $tpl, $m);
    preg_match_all('/^\s*"~(.+?)"\s+(\S+);/m', $m[1], $rules, PREG_SET_ORDER);
    foreach ($rules as [, $re, $to]) {
        if (preg_match('#'.$re.'#', $uri, $g)) {
            return preg_replace_callback('/\$(\d)/', fn ($x) => $g[(int) $x[1]] ?? '', $to);
        }
    }

    return $uri;
}

it('keeps online tracking and QR tokens out of the access log', function () {
    $token = str_repeat('aB3', 13).'x';
    expect(rmsLogUri("/api/public/online/track/{$token}"))->toBe('/api/public/online/track/:token')
        ->and(rmsLogUri('/api/public/qr/'.$token.'/orders'))->toBe('/api/public/qr/:token/orders')
        ->and(rmsLogUri('/api/public/online/main-street/orders'))->toBe('/api/public/online/main-street/orders');
});
