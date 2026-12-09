<?php

namespace Tests\Feature;

use App\Models\AmoAccount;
use App\Models\AmoAccountDashboardWidget;
use App\Models\AmoUsersSnapshot;
use App\Models\CrmEntitySnapshot;
use App\Models\CrmPipelineSnapshot;
use App\Models\CrmPipelineStatusSnapshot;
use App\Models\DashboardWidget;
use App\Services\Amo\Analytics\AmoTaskStatisticsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ManagerPipelineConversionsTest extends TestCase
{
    private AmoAccount $account;
    private AmoTaskStatisticsService $service;
    private const API = '/api/widgets/amo/team-report/manager-pipeline-dashboard/';
    private const PERIOD = 'from=2026-11-01&to=2026-11-30';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 12:00:00');
        Cache::setDefaultDriver('array');
        Cache::flush();
        Http::preventStrayRequests();
        // SQLite's built-in LOWER is ASCII-only; production MySQL matches Cyrillic names.
        DB::connection()->getPdo()->sqliteCreateFunction('lower', fn (string $value): string => mb_strtolower($value));
        // Later production index migrations use MySQL SQL. Build only this report's schema.
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_04_29_000000_create_amo_accounts_table.php',
            '2026_04_29_000002_create_amo_snapshots_tables.php',
            '2026_04_29_000004_create_integration_modules_and_dashboard_widgets_tables.php',
            '2026_05_05_000000_create_crm_audit_snapshots_tables.php',
            '2026_06_09_000002_create_amo_account_dashboard_widgets_table.php',
            '2026_06_13_000000_create_amo_webhook_events_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        DB::statement("ALTER TABLE crm_entity_snapshots ADD COLUMN event_type VARCHAR(64) GENERATED ALWAYS AS (json_extract(raw, '$.type')) VIRTUAL");
        DB::statement("ALTER TABLE crm_entity_snapshots ADD COLUMN task_is_completed INTEGER GENERATED ALWAYS AS (json_extract(raw, '$.is_completed')) VIRTUAL");
        DB::statement("CREATE INDEX ces_account_type_taskcompleted_created ON crm_entity_snapshots (amo_account_id, entity_type, task_is_completed, entity_created_at)");
        $this->service = app(AmoTaskStatisticsService::class);
        $this->account = AmoAccount::query()->create(['name' => 'Synthetic', 'base_domain' => 'synthetic.test']);
        $widget = DashboardWidget::query()->firstOrCreate(['code' => 'manager_pipeline_dashboard'], ['name' => 'Менеджеры подбор', 'component_key' => 'Widgets/Amo/ManagerPipelineDashboard', 'is_enabled' => true]);
        AmoAccountDashboardWidget::query()->create(['amo_account_id' => $this->account->id, 'dashboard_widget_id' => $widget->id, 'public_key' => 'team-report', 'is_enabled' => true]);
        CrmPipelineSnapshot::query()->create(['amo_account_id' => $this->account->id, 'amo_pipeline_id' => 20, 'name' => 'Менеджеры подбор', 'raw' => [], 'synced_at' => now()]);
        foreach ([100 => 'Новый', 110 => 'КВАЛИФИЦИРОВАТЬ ЛИДА', 120 => 'Направлен на сС', 142 => 'Встал в график', 143 => 'Закрыто и не реализовано'] as $id => $name) {
            CrmPipelineStatusSnapshot::query()->create(['amo_account_id' => $this->account->id, 'amo_pipeline_id' => 20, 'amo_status_id' => $id, 'name' => $name, 'sort' => $id, 'raw' => [], 'synced_at' => now()]);
        }
        AmoUsersSnapshot::query()->create(['amo_account_id' => $this->account->id, 'amo_user_id' => 10, 'name' => 'Менеджер', 'group_id' => 1, 'rights' => [], 'raw' => [], 'synced_at' => now()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lead(int $id, array $route, array $extra = []): void
    {
        CrmEntitySnapshot::query()->create([
            'amo_account_id' => $this->account->id, 'entity_type' => 'leads', 'external_id' => (string) $id,
            'name' => 'Synthetic '.$id, 'pipeline_id' => 20, 'status_id' => end($route), 'responsible_user_id' => 10,
            'entity_created_at' => '2026-11-10 12:00:00', 'entity_updated_at' => '2026-11-12 12:00:00',
            'synced_at' => now(), 'raw' => [], ...$extra,
        ]);
        foreach ($route as $i => $status) {
            $this->event($id, $i, $route[$i - 1] ?? 100, $status);
        }
    }

    private function event(int $lead, int $hour, int $before, int $after, int $pipeline = 20): void
    {
        $time = Carbon::parse('2026-11-11')->addHours($hour);
        CrmEntitySnapshot::query()->create([
            'amo_account_id' => $this->account->id, 'entity_type' => 'events', 'external_id' => $lead.'-'.$hour.'-'.$pipeline,
            'entity_created_at' => $time, 'synced_at' => now(),
            'raw' => ['type' => 'lead_status_changed', 'entity_id' => $lead, 'created_at' => $time->timestamp,
                'value_before' => [['lead_status' => ['pipeline_id' => $pipeline, 'id' => $before]]],
                'value_after' => [['lead_status' => ['pipeline_id' => $pipeline, 'id' => $after]]]],
        ]);
    }

    private function row(): array
    {
        return $this->getJson(self::API.'overview?'.self::PERIOD.'&team=1')->assertOk()->json('data.rows.0');
    }

    private function metric(int $count, int $base, ?float $percent, int $bypass = 0, bool $available = true): array
    {
        return ['count' => $count, 'base_count' => $base, 'percent' => $percent, 'bypass_count' => $bypass, 'available' => $available];
    }

    public function test_direct_route_counts_in_both_conversions_and_drilldowns(): void
    {
        for ($i = 1; $i <= 40; $i++) {
            $this->lead($i, [110, $i <= 2 ? 142 : 143]);
        }
        $row = $this->row();
        $this->assertEquals($this->metric(2, 40, 5.0, 2), $row['qualified_to_ss']);
        $this->assertEquals($this->metric(2, 2, 100.0, 2), $row['ss_to_schedule']);
        $this->assertSame(40, $row['total_count']);
        $this->assertSame(2, $row['success_count']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        foreach (['qualified_to_ss', 'qualified_to_ss_bypass', 'ss_to_schedule', 'ss_to_schedule_bypass'] as $conversion) {
            $response = $this->getJson(self::API.'overview-leads?'.self::PERIOD.'&team=1&manager='.urlencode('Менеджер').'&conversion='.$conversion)->assertOk();
            $this->assertSame(['1', '2'], array_column($response->json('data.leads'), 'id'));
            $this->assertSame(2, $response->json('data.total'));
        }
        $historyReads = collect(DB::getQueryLog())->filter(fn (array $query): bool => in_array('events', $query['bindings'], true) && str_contains($query['query'], '"raw"'));
        $this->assertCount(0, $historyReads, 'Conversion details must reuse cached membership, without reading history again.');
        DB::disableQueryLog();
        Http::assertNothingSent();
    }

    public function test_regular_and_direct_routes_are_unique_despite_revisits(): void
    {
        for ($i = 1; $i <= 100; $i++) {
            $route = match (true) {
                $i <= 40 => [110, 120, 110, 120, 142],
                $i <= 60 => [110, 120, 143],
                $i <= 70 => [110, 142],
                default => [110, 143],
            };
            $this->lead($i, $route);
        }
        $row = $this->row();
        $this->assertEquals($this->metric(70, 100, 70.0, 10), $row['qualified_to_ss']);
        $this->assertEquals($this->metric(50, 70, 71.4, 10), $row['ss_to_schedule']);
        $this->assertSame([100, 60, 50, 50], array_column(array_slice($row['stage_counts'], 1), 'count'));
    }

    public function test_chronology_pipeline_and_closed_period_cohort_are_respected(): void
    {
        $this->lead(1, [120, 110, 143]); // SS before qualification does not convert it.
        $this->lead(2, [110, 143]);
        $this->event(2, 9, 100, 120, 99); // Another pipeline cannot supply SS.
        $this->event(2, 8, 120, 142, 99);
        $this->lead(3, [110, 120, 143]);
        $this->event(3, 10, 142, 143); // Historical success, even though closed-fail now.
        $this->lead(4, [110, 142], ['entity_created_at' => '2026-10-10']);
        $this->lead(5, [110, 120]); // Open.
        $this->lead(6, [110, 142], ['responsible_user_id' => 99]);
        $this->lead(7, [110, 143]);
        $this->event(7, -1, 120, 100); // Inserted last but happened before qualification.
        $row = $this->row();
        $this->assertSame(4, $row['total_count']);
        $this->assertSame(0, $row['success_count']);
        $this->assertEquals($this->metric(1, 4, 25.0), $row['qualified_to_ss']);
        $this->assertEquals($this->metric(1, 3, 33.3), $row['ss_to_schedule']);
    }

    public function test_missing_history_does_not_invent_qualification_or_zero_percent(): void
    {
        $this->lead(1, [142]);
        $row = $this->row();
        $this->assertEquals($this->metric(0, 0, null), $row['qualified_to_ss']);
        $this->assertEquals($this->metric(1, 1, 100.0, 1), $row['ss_to_schedule']);
        CrmPipelineStatusSnapshot::query()->where('amo_status_id', 120)->delete();
        Cache::flush();
        $row = $this->row();
        $this->assertFalse($row['qualified_to_ss']['available']);
        $this->assertNull($row['qualified_to_ss']['percent']);
        $this->assertFalse($row['ss_to_schedule']['available']);
    }

    public function test_unknown_conversion_filter_is_rejected(): void
    {
        $this->getJson(self::API.'overview-leads?conversion=unknown')->assertUnprocessable();
    }

    public function test_excel_preserves_existing_columns_and_exports_both_conversions_and_bypass(): void
    {
        for ($i = 1; $i <= 40; $i++) {
            $this->lead($i, [110, $i <= 2 ? 142 : 143]);
        }
        $response = $this->get(self::API.'export?'.self::PERIOD.'&team=1')->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'synthetic-stage-conversions-');
        try {
            file_put_contents($file, $response->streamedContent());
            $workbook = IOFactory::load($file);
            $sheet = $workbook->getSheetByName('Менеджеры — конверсия');
            $this->assertSame(40, $sheet->getCell('B2')->getValue());
            $this->assertSame(2, $sheet->getCell('C2')->getValue());
            $this->assertEquals(5, $sheet->getCell('D2')->getValue());
            $this->assertSame('2 из 40 · 5% (обход СС по доступной истории: 2)', $sheet->getCell('E2')->getValue());
            $this->assertSame('2 из 2 · 100% (обход СС по доступной истории: 2)', $sheet->getCell('F2')->getValue());
            $this->assertSame('F', $sheet->getHighestColumn());
            $workbook->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }

    public function test_same_event_before_and_after_order_and_reliable_history_window(): void
    {
        $this->lead(1, [142]);
        $this->event(1, 5, 110, 142); // A single event proves qualification before scheduling.
        $this->lead(2, [143]);
        $this->event(2, 5, 110, 120);
        CrmEntitySnapshot::query()->where('entity_type', 'events')->where('raw->entity_id', 2)
            ->update(['entity_created_at' => '2026-07-01']);
        $row = $this->row();
        $this->assertEquals($this->metric(1, 1, 100.0, 1), $row['qualified_to_ss']);
        $this->assertEquals($this->metric(1, 1, 100.0, 1), $row['ss_to_schedule']);
    }

    public function test_empty_source_is_undefined_and_events_invalidate_the_metrics(): void
    {
        $this->lead(1, [143]);
        $row = $this->row();
        $this->assertEquals($this->metric(0, 0, null), $row['qualified_to_ss']);
        $this->assertEquals($this->metric(0, 0, null), $row['ss_to_schedule']);
        $this->event(1, 5, 110, 142);
        $this->service->refreshDashboardCacheVersion($this->account, 'events');
        $row = $this->row();
        $this->assertEquals($this->metric(1, 1, 100.0, 1), $row['qualified_to_ss']);
        $this->assertEquals($this->metric(1, 1, 100.0, 1), $row['ss_to_schedule']);
    }

    public function test_current_stage_is_latest_and_service_timestamp_changes_preserve_the_result(): void
    {
        $this->lead(1, [142, 110], ['status_id' => 142, 'entity_updated_at' => '2026-11-01']);
        $before = $this->row();
        $this->assertEquals($this->metric(1, 1, 100.0, 1), $before['qualified_to_ss']);
        CrmEntitySnapshot::query()->where('entity_type', 'leads')->update(['entity_updated_at' => '2026-12-01']);
        $this->assertSame($before, $this->row());
        Cache::flush();
        $this->assertSame($before, $this->row(), 'Cached and freshly calculated metrics must agree after unrelated timestamp updates.');
    }
}
