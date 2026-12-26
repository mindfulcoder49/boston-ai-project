<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Reconstructs, from the latest pipeline run's own logs, whether the daily run
 * pushed the database toward or past its hosting size cap. Database size read
 * after a run cannot show this: the post-seeder retention prunes have already
 * removed the day's re-added rows by then.
 */
class PipelineBreachEvidence
{
    public const CAP_MB = 2861; // 3 GB decimal: worst-case reading of the Hostinger limit.

    private const UNITS = ['B' => 1, 'KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824];

    /** @return array{run_dir:?string,rows_pruned:int,mb_pruned:int,largest_prune_mb:int,sql_write_error_logs:int} */
    public function latest(?string $root = null): array
    {
        $root = rtrim($root ?? (string) config('backend_admin.pipeline_runs.root_path', storage_path('logs/pipeline_runs')), '/');
        $dirs = glob($root . '/*', GLOB_ONLYDIR) ?: [];
        sort($dirs);
        $dir = end($dirs) ?: null;

        $result = ['run_dir' => $dir ? basename($dir) : null, 'rows_pruned' => 0, 'mb_pruned' => 0, 'largest_prune_mb' => 0, 'sql_write_error_logs' => 0];
        if (!$dir) {
            return $result;
        }

        $total = 0.0;
        $largest = 0.0;
        foreach (glob($dir . '/cmd_*.log') ?: [] as $file) {
            $isPrune = str_contains($file, 'apply-data-retention');
            $size = filesize($file) ?: 0;
            // Seeder logs can be tens of MB; errors of interest are at the tail.
            $text = $isPrune || $size <= 300000
                ? (string) file_get_contents($file)
                : (string) file_get_contents($file, false, null, $size - 300000);

            if (preg_match('/SQLSTATE\[[^\]]*\].*(is full|\b1114\b|\b1142\b|\b1044\b|quota|disk full|size limit)/i', $text)) {
                $result['sql_write_error_logs']++;
            }

            if ($isPrune && preg_match_all('/\|\s*([\d,]+)\s*\|\s*[\d,]+\s*\|\s*\d+\s*\|\s*([\d.]+) (B|KB|MB|GB)\s*\|\s*ok/', $text, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $bytes = (float) $m[2] * self::UNITS[$m[3]];
                    $result['rows_pruned'] += (int) str_replace(',', '', $m[1]);
                    $total += $bytes;
                    $largest = max($largest, $bytes);
                }
            }
        }

        $result['mb_pruned'] = (int) round($total / 1048576);
        $result['largest_prune_mb'] = (int) round($largest / 1048576);

        return $result;
    }

    public function databaseSizeMb(): int
    {
        return (int) (DB::selectOne('SELECT ROUND(SUM(data_length+index_length)/1024/1024) AS size_mb FROM information_schema.tables WHERE table_schema=database()')->size_mb ?? 0);
    }

    /** @return array<int,array{connection:string,database:string,size_mb:int,can_write:bool}> one row per distinct MySQL database */
    public function allDatabaseStatus(): array
    {
        $out = [];
        foreach ((array) config('database.connections', []) as $name => $cfg) {
            $db = $cfg['database'] ?? null;
            if (($cfg['driver'] ?? null) !== 'mysql' || !$db || isset($out[$db])) {
                continue;
            }
            try {
                $conn = DB::connection($name);
                $size = (int) ($conn->selectOne('SELECT ROUND(SUM(data_length+index_length)/1024/1024) AS s FROM information_schema.tables WHERE table_schema=?', [$db])->s ?? 0);
                $grants = collect($conn->select('SHOW GRANTS'))->map(fn ($r) => implode(' ', (array) $r))->implode(' ');
                $out[$db] = [
                    'connection' => (string) $name,
                    'database' => $db,
                    'size_mb' => $size,
                    'can_write' => (bool) preg_match('/ALL PRIVILEGES|INSERT/i', $grants),
                ];
            } catch (\Throwable $e) {
                // unreachable connection: skip
            }
        }

        return array_values($out);
    }
}
