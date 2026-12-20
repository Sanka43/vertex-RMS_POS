<?php

namespace App\Modules\Reports;

use Symfony\Component\HttpFoundation\Response;

/** Report CSV (docs/m8-spec.md): UTF-8 with BOM for Excel, a filter header line, then the report columns. */
final class Csv
{
    /** Formula injection: text cells starting with = + - @ (or tab/CR) get a leading apostrophe; plain numbers stay as they are. */
    public static function cell(mixed $v): string
    {
        $s = match (true) {
            $v === null => '',
            is_bool($v) => $v ? 'yes' : 'no',
            is_array($v) => implode(' ', $v),
            default => (string) $v,
        };
        if ($s !== '' && ! is_numeric($s) && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $s = "'".$s;
        }

        return '"'.str_replace('"', '""', $s).'"';
    }

    public static function line(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells))."\r\n";
    }

    public static function body(array $filters, array $rows): string
    {
        $out = "\u{FEFF}".self::line(['Filters', 'from '.$filters['from'], 'to '.$filters['to'], 'branches '.implode(' ', $filters['branch_ids'])]);
        if ($rows !== []) {
            $out .= self::line(array_keys(reset($rows)));
            foreach ($rows as $r) {
                $out .= self::line(array_values($r));
            }
        }

        return $out;
    }

    public static function download(string $name, array $filters, array $rows): Response
    {
        return response(self::body($filters, $rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }
}
