<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Lets a seeder skip rows that the weekly/daily data-retention rule would delete
 * anyway, so full-refresh downloads (which contain years of history) never
 * re-insert them. Uses the same rule, date column and window as
 * config('data_retention.database_rules'), so the two cannot drift apart.
 *
 * Rows with a missing or unparseable date are kept (the retention prune stays
 * the safety net for them).
 */
class RetentionWindow
{
    /** @return array{field:string,cutoff:Carbon}|null */
    public static function rule(string $slug): ?array
    {
        foreach (config('data_retention.database_rules', []) as $rule) {
            if (($rule['slug'] ?? null) === $slug && !empty($rule['date_field']) && (int) ($rule['retention_days'] ?? 0) > 0) {
                return [
                    'field' => $rule['date_field'],
                    'cutoff' => Carbon::now()->subDays((int) $rule['retention_days']),
                ];
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $batch
     * @return array<int, array<string, mixed>>
     */
    public static function filter(string $slug, array $batch): array
    {
        $rule = self::rule($slug);

        if ($rule === null) {
            return array_values($batch);
        }

        return array_values(array_filter($batch, function ($row) use ($rule) {
            $value = $row[$rule['field']] ?? null;

            if ($value === null || $value === '') {
                return true;
            }

            try {
                return Carbon::parse($value)->greaterThanOrEqualTo($rule['cutoff']);
            } catch (\Throwable $e) {
                return true;
            }
        }));
    }
}
