<?php

namespace Tests\Unit;

use App\Support\RetentionWindow;
use Tests\TestCase;

class RetentionWindowTest extends TestCase
{
    public function test_drops_rows_older_than_rule_window_and_keeps_recent_or_undated(): void
    {
        $old = now()->subDays(400)->toDateTimeString();
        $recent = now()->subDays(10)->toDateTimeString();

        $out = RetentionWindow::filter('crime-data', [
            ['incident_number' => 'old', 'occurred_on_date' => $old],
            ['incident_number' => 'new', 'occurred_on_date' => $recent],
            ['incident_number' => 'nodate', 'occurred_on_date' => null],
            ['incident_number' => 'junk', 'occurred_on_date' => 'not-a-date'],
        ]);

        $this->assertSame(['new', 'nodate', 'junk'], array_column($out, 'incident_number'));
    }

    public function test_unknown_rule_passes_everything_through(): void
    {
        $rows = [['a' => 1], ['a' => 2]];
        $this->assertSame($rows, RetentionWindow::filter('no-such-rule', $rows));
    }

    public function test_every_seeder_filter_slug_exists_in_retention_config(): void
    {
        foreach (glob(base_path('database/seeders/*.php')) as $file) {
            if (preg_match("/RetentionWindow::filter\('([^']+)'/", file_get_contents($file), $m)) {
                $this->assertNotNull(RetentionWindow::rule($m[1]), basename($file) . " uses unknown rule {$m[1]}");
            }
        }
    }
}
