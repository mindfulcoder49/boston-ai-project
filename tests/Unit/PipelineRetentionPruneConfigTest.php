<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards the capacity fix: every full-refresh seeder that writes a
 * main_raw_source_tables table must be followed by a scoped retention prune,
 * so one daily run cannot re-add the rows retention just deleted.
 */
class PipelineRetentionPruneConfigTest extends TestCase
{
    private const EXPECTED = [
        'CrimeDataSeeder' => 'crime-data',
        'ThreeOneOneSeeder' => 'three-one-one-cases',
        'BuildingPermitsSeeder' => 'building-permits',
        'PropertyViolationsSeeder' => 'property-violations',
        'ConstructionOffHoursSeeder' => 'construction-off-hours',
        'FoodInspectionsSeeder' => 'food-inspections',
        'NativeCambridgeBuildingPermitsSeeder' => 'cambridge-building-permits',
        'NativeCambridgeThreeOneOneSeeder' => 'cambridge-311-service-requests',
        'NativeCambridgeSanitaryInspectionsSeeder' => 'cambridge-sanitary-inspections',
        'NativeCambridgeHousingViolationsSeeder' => 'cambridge-housing-violations',
        'CambridgeCrimeDataSeederMerge' => 'cambridge-crime-reports',
        'CambridgePoliceLogSeeder' => 'cambridge-crime-reports',
    ];

    public function test_each_raw_seeder_is_followed_by_its_scoped_prune(): void
    {
        $config = require __DIR__ . '/../../config/admin_pipeline.php';
        $retention = require __DIR__ . '/../../config/data_retention.php';
        $rules = [];
        foreach ($retention['database_rules'] as $r) {
            $rules[$r['slug']] = $r;
        }

        $items = array_merge(
            $config['cities']['boston']['seeding']['items'],
            $config['cities']['cambridge']['seeding']['items']
        );
        $names = array_column($items, 'name');
        $this->assertSame(count($names), count(array_unique($names)), 'item names are array keys and must be unique');

        foreach (self::EXPECTED as $seeder => $slug) {
            $i = array_search($seeder, $names, true);
            $this->assertNotFalse($i, "$seeder missing");
            $next = $items[$i + 1] ?? null;
            $this->assertNotNull($next, "no step after $seeder");
            $this->assertSame('app:apply-data-retention', $next['command']);
            $this->assertSame($slug, $next['params']['--rule']);
            $this->assertArrayNotHasKey('--group', $next['params']);
            // Scope must stay inside the approved group and window.
            $this->assertSame('main_raw_source_tables', $rules[$slug]['group']);
            $this->assertSame(365, $rules[$slug]['retention_days']);
        }
    }

    public function test_excluded_tables_are_never_pruned_by_the_pipeline(): void
    {
        $config = require __DIR__ . '/../../config/admin_pipeline.php';
        $json = json_encode($config);
        $this->assertStringNotContainsString('everett_crime_data', $json);
        $this->assertStringNotContainsString('analysis_report_snapshots', $json);
        foreach ($config['cities'] as $city) {
            foreach (['seeding'] as $t) {
                foreach ($city[$t]['items'] ?? [] as $item) {
                    if (($item['command'] ?? '') === 'app:apply-data-retention') {
                        $this->assertNotContains($item['params']['--rule'], ['everett-crime-data', 'analysis-report-snapshots']);
                    }
                }
            }
        }
    }
}
