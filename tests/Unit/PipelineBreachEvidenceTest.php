<?php

namespace Tests\Unit;

use App\Support\PipelineBreachEvidence;
use PHPUnit\Framework\TestCase;

class PipelineBreachEvidenceTest extends TestCase
{
    public function test_reads_prune_volume_and_sql_errors_from_latest_run(): void
    {
        $root = sys_get_temp_dir() . '/breach-' . uniqid();
        mkdir($root . '/20261201000000_old', 0777, true);
        mkdir($root . '/20261225120103_new', 0777, true);
        file_put_contents($root . '/20261201000000_old/cmd_appapply-data-retention_1.log',
            "| r | 9 | 0 | 1 | 999.00 MB | ok |\n");
        file_put_contents($root . '/20261225120103_new/cmd_appapply-data-retention_1.log',
            "| food-inspections | 858,879 | 0 | 172 | 400.84 MB | ok |\n");
        file_put_contents($root . '/20261225120103_new/cmd_appapply-data-retention_2.log',
            "| crime-data | 10 | 0 | 1 | 512.00 KB | ok |\n");
        file_put_contents($root . '/20261225120103_new/cmd_dbseed_1.log',
            "SQLSTATE[HY000]: General error: 1114 The table 'x' is full\n");

        $e = (new PipelineBreachEvidence())->latest($root);

        $this->assertSame('20261225120103_new', $e['run_dir']);
        $this->assertSame(858889, $e['rows_pruned']);
        $this->assertSame(401, $e['mb_pruned']);
        $this->assertSame(401, $e['largest_prune_mb']);
        $this->assertSame(1, $e['sql_write_error_logs']);
    }
}
