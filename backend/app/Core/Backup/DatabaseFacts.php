<?php

namespace App\Core\Backup;

use Illuminate\Database\Connection;

/** Row counts of every table plus money and stock sums: taken with the dump, compared after a restore. */
class DatabaseFacts
{
    private const SUMS = ['payments' => 'amount', 'refunds' => 'amount', 'stock_movements' => 'quantity'];

    /** @return array{counts: array<string, int>, sums: array<string, string>} */
    public static function take(Connection $db): array
    {
        $tables = array_column($db->select(
            "SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p') ORDER BY c.relname"), 'relname');
        $facts = ['counts' => [], 'sums' => []];

        foreach ($tables as $table) {
            $facts['counts'][$table] = (int) $db->selectOne('SELECT count(*) AS n FROM '.$db->getQueryGrammar()->wrapTable($table))->n;
            if ($column = self::SUMS[$table] ?? null) {
                $facts['sums']["{$table}.{$column}"] = (string) $db->selectOne("SELECT coalesce(sum({$column}), 0)::text AS n FROM {$table}")->n;
            }
        }

        return $facts;
    }

    /** @return list<string> what differs, e.g. "payments: 10 rows, expected 12" */
    public static function differences(array $expected, array $actual): array
    {
        $out = [];
        foreach (['counts' => 'rows', 'sums' => 'in total'] as $group => $unit) {
            foreach (array_keys($expected[$group] + $actual[$group]) as $name) {
                [$want, $got] = [$expected[$group][$name] ?? 'none', $actual[$group][$name] ?? 'none'];
                if ((string) $want !== (string) $got) {
                    $out[] = "{$name}: {$got} {$unit}, expected {$want}";
                }
            }
        }

        return $out;
    }
}
