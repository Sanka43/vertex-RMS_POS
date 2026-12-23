<?php

namespace App\Modules\Menu;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Business;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;

/**
 * Menu CSV export / import (docs/m10c-spec.md §c6). One row per variant; a row with a blank `variant`
 * is an item row (item fields only, or a new item with a "Regular" variant priced at base_price).
 * Import never deletes; apply is all-or-nothing in one transaction.
 */
class MenuCsvService
{
    public const COLUMNS = ['item_id', 'category', 'name', 'description', 'variant', 'base_price', 'sort_order', 'is_active'];

    /** M10d d4.8: export adds `kind`; files without it still import. */
    public const EXPORT_COLUMNS = [...self::COLUMNS, 'kind'];

    public const MAX_BYTES = 1048576;

    public const MAX_ROWS = 2000;

    private const FORMULA_START = ['=', '+', '-', '@', "\t", "\r"];

    public function export(string $businessId): string
    {
        $items = MenuItem::query()->where('business_id', $businessId)->whereNull('archived_at')
            ->with(['variants', 'category:id,name'])->orderBy('sort_order')->orderBy('name')->get();

        $lines = [self::line(self::EXPORT_COLUMNS)];
        foreach ($items as $item) {
            foreach ($item->variants as $v) {
                $lines[] = self::line([$item->id, $item->category?->name, $item->name, $item->description, $v->name,
                    (string) $v->base_price, (string) $item->sort_order, $v->is_active ? 'yes' : 'no', $item->kind ?? 'item']);
            }
        }

        return "\u{FEFF}".implode("\r\n", $lines)."\r\n";
    }

    /** Escape formula-looking cells, then quote per RFC 4180. */
    public static function cell(?string $value): string
    {
        $value ??= '';
        if ($value !== '' && in_array($value[0], self::FORMULA_START, true)) {
            $value = "'".$value;
        }

        return preg_match('/[",\r\n]/', $value) || $value !== trim($value) ? '"'.str_replace('"', '""', $value).'"' : $value;
    }

    private static function line(array $cells): string
    {
        return implode(',', array_map(fn ($c) => self::cell($c === null ? null : (string) $c), $cells));
    }

    /** Undo export escaping: one leading `'` before a formula character. */
    private static function unescape(string $value): string
    {
        return strlen($value) > 1 && $value[0] === "'" && in_array($value[1], self::FORMULA_START, true) ? substr($value, 1) : $value;
    }

    /** @return list<array<string,string>> rows keyed by column, with `_line` (file line number) */
    public function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new RuleViolation('csv_too_large', 'The file is larger than 1 MB.');
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new RuleViolation('csv_invalid', 'The file must be UTF-8 text.');
        }

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $content);
        rewind($fh);
        $header = fgetcsv($fh, escape: '');
        $header = $header ? array_map(fn ($h) => strtolower(trim((string) $h)), $header) : [];
        $columns = $header === self::EXPORT_COLUMNS ? self::EXPORT_COLUMNS : self::COLUMNS;
        if ($header !== $columns) {
            fclose($fh);
            throw new RuleViolation('csv_bad_header', 'The header must be: '.implode(',', self::COLUMNS).'.');
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($fh, escape: '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', $cells) === '') {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($fh);
                throw new RuleViolation('csv_too_large', 'The file has more than 2,000 rows.');
            }
            $extra = count($cells) > count($columns);
            $cells = array_pad(array_slice($cells, 0, count($columns)), count($columns), '');
            $row = array_combine($columns, array_map(fn ($c) => trim(self::unescape((string) $c)), $cells));
            $rows[] = $row + ['kind' => '', '_line' => $line, '_extra' => $extra];
        }
        fclose($fh);

        return $rows;
    }

    /**
     * Validate every row against the current menu. Returns the per-row report and the write plan.
     *
     * @return array{rows: list<array>, counts: array<string,int>, plan: array}
     */
    public function plan(string $businessId, array $rows, bool $lock = false): array
    {
        $categories = MenuCategory::query()->where('business_id', $businessId)->whereNull('archived_at')->get(['id', 'name'])
            ->keyBy(fn ($c) => mb_strtolower($c->name));
        $items = MenuItem::query()->where('business_id', $businessId)->with('variants')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');

        $report = [];
        $itemState = [];   // key => ['id'|null, 'fields' => [...], 'first_line']
        $variantSeen = []; // item key => [lower variant name => line]
        $plan = ['items' => [], 'variants' => []];

        foreach ($rows as $i => $r) {
            $errors = [];
            $line = $r['_line'];

            // Item reference: existing (must belong to this business) or new (keyed by category + name).
            $existing = null;
            if ($r['item_id'] !== '') {
                $existing = preg_match('/^[0-9a-f-]{36}$/i', $r['item_id']) ? $items->get(strtolower($r['item_id'])) : null;
                if (! $existing) {
                    $errors[] = 'item_id is not an item of this business.';
                } elseif ($existing->archived_at) {
                    // Aegis M10c L4: an archived item is never edited by import.
                    $errors[] = 'Item is archived.';
                    $existing = null;
                }
            }

            // M10d d4.8: combos are edited in the UI only; their rows are skipped with a note.
            if (strtolower($r['kind'] ?? '') === 'combo' || $existing?->isCombo()) {
                $report[$i] = ['line' => $line, 'item_id' => $existing?->id, 'name' => $r['name'], 'variant' => $r['variant'] === '' ? null : $r['variant'],
                    'status' => 'skipped', 'messages' => ['Combos are edited on the item page, not by import.']];

                continue;
            }

            $category = $categories->get(mb_strtolower($r['category']));
            if ($r['category'] === '') {
                $errors[] = 'category is required.';
            } elseif (! $category) {
                $errors[] = "Unknown category \"{$r['category']}\".";
            }
            if ($r['name'] === '') {
                $errors[] = 'name is required.';
            } elseif (mb_strlen($r['name']) > 150) {
                $errors[] = 'name is longer than 150 characters.';
            }
            if (mb_strlen($r['description']) > 1000) {
                $errors[] = 'description is longer than 1000 characters.';
            }
            if (mb_strlen($r['variant']) > 60) {
                $errors[] = 'variant is longer than 60 characters.';
            }
            $sort = null;
            if ($r['sort_order'] !== '') {
                if (! ctype_digit($r['sort_order']) || (int) $r['sort_order'] > 9999) {
                    $errors[] = 'sort_order must be a whole number from 0 to 9999.';
                } else {
                    $sort = (int) $r['sort_order'];
                }
            }
            $active = match (strtolower($r['is_active'])) {
                '', 'yes' => true, 'no' => false, default => null,
            };
            if ($active === null) {
                $errors[] = 'is_active must be yes or no.';
            }
            $price = null;
            if ($r['base_price'] !== '') {
                $price = self::money($r['base_price']);
                if ($price === null) {
                    $errors[] = 'base_price must be a number of 0 or more with at most 2 decimals.';
                }
            }
            if ($r['_extra']) {
                $errors[] = 'The row has more columns than the header.';
            }

            $key = $existing ? $existing->id : 'new:'.($category?->id).':'.mb_strtolower($r['name']);
            $fields = ['category_id' => $category?->id, 'name' => $r['name'], 'description' => $r['description'] === '' ? null : $r['description']]
                + ($sort !== null ? ['sort_order' => $sort] : []);

            if (! $errors) {
                if (isset($itemState[$key]) && $itemState[$key]['fields'] != $fields) {
                    $errors[] = "Item fields differ from line {$itemState[$key]['line']} for the same item.";
                } else {
                    $itemState[$key] ??= ['existing' => $existing, 'fields' => $fields, 'line' => $line];
                }
            }

            // Variant row or item row.
            $status = 'unchanged';
            $variantName = $r['variant'];
            if (! $errors) {
                if ($variantName === '') {
                    if ($existing) {
                        if ($price !== null) {
                            $errors[] = 'Leave base_price blank on an item row; change prices on variant rows.';
                        }
                    } elseif ($price === null) {
                        $errors[] = 'A new item needs a base_price (or variant rows).';
                    } else {
                        $variantName = 'Regular';
                    }
                } elseif ($price === null) {
                    $errors[] = 'base_price is required on a variant row.';
                }
            }
            if (! $errors && $variantName !== '') {
                $vKey = mb_strtolower($variantName);
                if (isset($variantSeen[$key][$vKey])) {
                    $errors[] = "Variant \"{$variantName}\" is already on line {$variantSeen[$key][$vKey]}.";
                } else {
                    $variantSeen[$key][$vKey] = $line;
                    $variant = $existing?->variants->first(fn ($v) => mb_strtolower($v->name) === $vKey);
                    $vFields = ['name' => $variantName, 'base_price' => (string) $price, 'is_active' => $active];
                    if (! $variant) {
                        $plan['variants'][] = ['item' => $key, 'id' => null, 'fields' => $vFields, 'i' => $i];
                        $status = 'create';
                    } elseif ((string) BigDecimal::of($variant->base_price)->toScale(2) !== $vFields['base_price'] || $variant->is_active !== $active || $variant->name !== $variantName) {
                        $plan['variants'][] = ['item' => $key, 'id' => $variant->id, 'fields' => $vFields, 'i' => $i];
                        $status = 'update';
                    }
                }
            }
            if (! $errors && ! $existing) {
                $status = 'create';
            } elseif (! $errors && $status === 'unchanged' && $this->itemChanged($existing, $fields)) {
                $status = 'update';
            }

            $report[$i] = ['line' => $line, 'item_id' => $existing?->id, 'name' => $r['name'], 'variant' => $r['variant'] === '' ? null : $r['variant'],
                'status' => $errors ? 'error' : $status, 'messages' => $errors];
        }

        // Final names must be unique within a category (existing items not in the file keep their names).
        $final = [];
        foreach ($items as $item) {
            $f = $itemState[$item->id]['fields'] ?? null;
            if ($item->archived_at && ! $f) {
                continue;
            }
            $final[$item->id] = [($f['category_id'] ?? $item->category_id), mb_strtolower($f['name'] ?? $item->name)];
        }
        foreach ($itemState as $key => $s) {
            if (! $s['existing']) {
                $final[$key] = [$s['fields']['category_id'], mb_strtolower($s['fields']['name'])];
            }
        }
        $byName = [];
        foreach ($final as $key => $pair) {
            $byName[implode('|', $pair)][] = $key;
        }
        foreach ($byName as $keys) {
            if (count($keys) > 1) {
                foreach ($report as $i => $row) {
                    $rk = $row['item_id'] ?? 'new:'.($categories->get(mb_strtolower($rows[$i]['category']))?->id).':'.mb_strtolower($rows[$i]['name']);
                    if (in_array($rk, $keys, true) && ! in_array($row['status'], ['error', 'skipped'], true)) {
                        $report[$i]['status'] = 'error';
                        $report[$i]['messages'][] = 'Another item in this category already has this name.';
                    }
                }
            }
        }

        foreach ($itemState as $key => $s) {
            if (! $s['existing'] || $this->itemChanged($s['existing'], $s['fields'])) {
                $plan['items'][$key] = $s;
            }
        }

        $report = array_values($report);
        $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'error' => 0, 'skipped' => 0];
        foreach ($report as $row) {
            $counts[$row['status']]++;
        }

        return ['rows' => $report, 'counts' => $counts, 'plan' => $plan];
    }

    /** Write the plan in one transaction; returns created/updated counts. */
    public function apply(Business $business, array $result): array
    {
        if ($result['counts']['error'] > 0) {
            throw new RuleViolation('csv_has_errors', 'Fix the rows with errors; nothing was imported.', 422, ['rows' => array_values(array_filter($result['rows'], fn ($r) => $r['status'] === 'error'))]);
        }

        return DB::connection('tenant')->transaction(function () use ($business, $result) {
            $ids = [];
            $created = 0;
            $updatedIds = [];
            $createdIds = [];
            foreach ($result['plan']['items'] as $key => $s) {
                if ($s['existing']) {
                    $item = MenuItem::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($s['existing']->id);
                    $item->fill($s['fields'])->save();
                    $ids[$key] = $item->id;
                    if ($item->wasChanged()) {
                        $updatedIds[$item->id] = true;
                    }
                } else {
                    $ids[$key] = MenuItem::create($s['fields'] + ['business_id' => $business->id])->id;
                    $createdIds[$ids[$key]] = true;
                    $created++;
                }
            }
            foreach ($result['plan']['variants'] as $v) {
                $itemId = $ids[$v['item']] ?? $v['item'];
                if ($v['id']) {
                    $variant = ItemVariant::query()->where('menu_item_id', $itemId)->findOrFail($v['id']);
                    $variant->fill($v['fields'])->save();
                    $changed = $variant->wasChanged();
                } else {
                    ItemVariant::create($v['fields'] + ['menu_item_id' => $itemId]);
                    $changed = true;
                }
                // An existing item whose only change is a variant still counts as updated.
                if ($changed && ! isset($createdIds[$itemId])) {
                    $updatedIds[$itemId] = true;
                }
            }
            // An item must keep at least one active variant.
            if ($ids || $result['plan']['variants']) {
                $touched = array_unique(array_merge(array_values($ids), array_map(fn ($v) => $ids[$v['item']] ?? $v['item'], $result['plan']['variants'])));
                $dead = MenuItem::query()->whereIn('id', $touched)->whereDoesntHave('variants', fn ($q) => $q->where('is_active', true))->pluck('name');
                if ($dead->isNotEmpty()) {
                    throw new RuleViolation('last_active_variant', 'Every item needs at least one active variant: '.$dead->implode(', ').'.');
                }
            }
            $updated = count($updatedIds);
            $rowCounts = $result['counts'];
            Audit::record('menu.import', $business, null, ['items_created' => $created, 'items_updated' => $updated,
                'rows_created' => $rowCounts['create'], 'rows_updated' => $rowCounts['update'], 'rows_unchanged' => $rowCounts['unchanged']]);

            return ['items_created' => $created, 'items_updated' => $updated];
        });
    }

    private function itemChanged(?MenuItem $item, array $fields): bool
    {
        if (! $item) {
            return true;
        }
        foreach ($fields as $k => $v) {
            if ($item->{$k} !== $v) {
                return true;
            }
        }

        return false;
    }

    private static function money(string $value): ?string
    {
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value)) {
            return null;
        }
        try {
            return (string) BigDecimal::of($value)->toScale(2);
        } catch (MathException) {
            return null;
        }
    }
}
