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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ManagerPipelineTasksTest extends TestCase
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
        AmoAccount::query()->create(['name' => 'Other', 'base_domain' => 'other.test']);
        $this->account = AmoAccount::query()->create(['name' => 'Synthetic', 'base_domain' => 'synthetic.test']);
        $widget = DashboardWidget::query()->firstOrCreate(['code' => 'manager_pipeline_dashboard'], ['name' => 'Менеджеры подбор', 'component_key' => 'Widgets/Amo/ManagerPipelineDashboard', 'is_enabled' => true]);
        AmoAccountDashboardWidget::query()->create(['amo_account_id' => $this->account->id, 'dashboard_widget_id' => $widget->id, 'public_key' => 'team-report', 'is_enabled' => true]);
        CrmPipelineSnapshot::query()->create(['amo_account_id' => $this->account->id, 'amo_pipeline_id' => 20, 'name' => 'Менеджеры подбор', 'raw' => [], 'synced_at' => now()]);
        foreach ([100 => 'Новый', 110 => 'КВАЛИФИЦИРОВАТЬ ЛИДА', 120 => 'Направлен на сС', 142 => 'Встал в график', 143 => 'Закрыто и не реализовано'] as $id => $name) {
            CrmPipelineStatusSnapshot::query()->create(['amo_account_id' => $this->account->id, 'amo_pipeline_id' => 20, 'amo_status_id' => $id, 'name' => $name, 'sort' => $id, 'raw' => [], 'synced_at' => now()]);
        }
        foreach ([[10, 1, true], [11, 2, true], [12, null, true], [13, 1, false], [14, 3, true], [13848434, 1, true], [13886858, 2, true], [12981002, 1, true]] as [$id, $group, $active]) {
            AmoUsersSnapshot::query()->create(['amo_account_id' => $this->account->id, 'amo_user_id' => $id,
                'name' => in_array($id, [10, 11]) ? 'Тёзка' : 'Synthetic '.$id, 'group_id' => $group, 'is_active' => $active,
                'rights' => [], 'raw' => ['_embedded' => ['groups' => [['id' => $group, 'name' => [1 => 'Альфа', 2 => 'Бета', 3 => 'Зета'][$group] ?? '']]]], 'synced_at' => now()]);
        }
        AmoUsersSnapshot::query()->create(['amo_account_id' => 1, 'amo_user_id' => 10, 'name' => 'Other', 'group_id' => 99, 'rights' => [], 'raw' => [], 'synced_at' => now()]);
        $this->task(1, 10, true, true, ['entity_type' => 'leads', 'entity_id' => 501]);
        $this->task(2, 10, true, false);
        $this->task(3, 11, true, true, [], ['embedded' => ['entity_type' => 'leads', 'entity_id' => 502]]);
        $this->task(4, 14, true, false);
        $this->task(5, 12, true, true);
        $this->task(6, 13, true, true);
        $this->task(7, 999, true, true);
        $this->task(8, 10, true, true, [], ['entity_created_at' => '2026-10-31']);
        $this->task(9, 10, false, true);
        $this->task(10, 10, true, true, ['_task_statistics' => []]);
        $this->task(11, 13848434, true, true);
        $this->task(12, 13886858, true, true);
        $this->task(13, 12981002, true, true); // Original report excludes RP's own row.
        $this->task(14, 10, true, true, [], ['amo_account_id' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function task(int $id, int $user, bool $completed, bool $late, array $raw = [], array $extra = []): void
    {
        CrmEntitySnapshot::query()->create([
            'amo_account_id' => $this->account->id, 'entity_type' => 'tasks', 'external_id' => (string) $id,
            'name' => 'Synthetic task '.$id, 'responsible_user_id' => $user, 'entity_created_at' => '2026-11-01 10:00:00',
            'raw' => ['is_completed' => $completed, 'complete_till' => Carbon::parse('2026-11-02')->timestamp,
                '_task_statistics' => ['completed_at' => Carbon::parse($late ? '2026-11-04' : '2026-11-02')->timestamp], ...$raw],
            'synced_at' => now(), ...$extra,
        ]);
    }

    private function taskGroups(?int $team): array
    {
        return $this->getJson(self::API.'task-statistics?'.self::PERIOD.($team === null ? '' : '&team='.$team))->assertOk()->json('data');
    }

    public function test_task_metrics_match_original_users_and_partition_by_current_team(): void
    {
        $original = $this->service->statistics($this->account, Carbon::parse('2026-11-01')->startOfDay(), Carbon::parse('2026-11-30')->endOfDay());
        $all = $this->taskGroups(null);
        $source = collect($original)->pluck('users')->flatten(1)->keyBy('responsible_user_id')->sortKeys()->all();
        $actual = collect($all)->pluck('users')->flatten(1)->keyBy('responsible_user_id')->sortKeys()->all();
        // JSON encodes integral percentages as integers; compare the source's wire representation.
        $this->assertSame(json_decode(json_encode($source, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR), $actual);
        foreach ([[1, 4, 2, [10, 13848434]], [2, 2, 2, [11, 13886858]], [3, 1, 0, [14]], [0, 1, 1, [12]]] as [$team, $completed, $late, $ids]) {
            $groups = $this->taskGroups($team);
            $this->assertSame($completed, array_sum(array_column($groups, 'completed_count')));
            $this->assertSame($late, array_sum(array_column($groups, 'completed_overdue_count')));
            $actualIds = collect($groups)->pluck('users')->flatten(1)->pluck('responsible_user_id')->sort()->values()->all();
            sort($ids);
            $this->assertSame($ids, $actualIds);
            foreach ($groups as $group) {
                $this->assertSame($team ?: null, $group['group_id']);
                $this->assertEquals($completed ? round($late / $completed * 100, 1) : 0, $group['overdue_rate']);
            }
        }
        $this->assertSame([], $this->taskGroups(999));
        $this->assertSame([], $this->taskGroups(99));
        Http::assertNothingSent();
    }

    public function test_team_switch_and_membership_change_reuse_original_task_cache(): void
    {
        $this->taskGroups(1);
        DB::enableQueryLog(); DB::flushQueryLog();
        $this->taskGroups(2);
        AmoUsersSnapshot::query()->where('amo_account_id', $this->account->id)->where('amo_user_id', 10)->update(['group_id' => 2]);
        $this->assertSame(1, $this->taskGroups(1)[0]['completed_count']);
        $beta = $this->taskGroups(2);
        $this->assertSame(5, $beta[0]['completed_count']);
        $this->assertSame('Бета', $beta[0]['group_name']);
        $this->assertCount(0, collect(DB::getQueryLog())->filter(fn (array $q): bool => in_array('tasks', $q['bindings'], true)));
        DB::disableQueryLog();
        $this->service->refreshDashboardCacheVersion($this->account, 'leads');
        $this->assertSame($beta, $this->taskGroups(2));
        $this->task(15, 11, true, true);
        $this->service->refreshDashboardCacheVersion($this->account, 'tasks');
        $this->assertSame(6, $this->taskGroups(2)[0]['completed_count']);
    }

    public function test_task_details_preserve_links_and_enforce_user_team_account_and_widget(): void
    {
        $url = self::API.'user-overdue-tasks?'.self::PERIOD;
        foreach ([[1, 10, [501]], [2, 11, [502]]] as [$team, $user, $links]) {
            $data = $this->getJson($url.'&team='.$team.'&user_id='.$user)->assertOk()->json('data');
            $this->assertSame($links, array_column($data, 'lead_id'));
        }
        foreach ([11, 13, 999, 12981002] as $user) {
            $this->getJson($url.'&team=1&user_id='.$user)->assertNotFound();
        }
        $this->getJson($url.'&team=3&user_id=14')->assertOk()->assertJsonPath('data', []);
        foreach (['-1', 'abc', '1.5', '1&team[]=2'] as $team) {
            $this->getJson($url.'&team='.$team.'&user_id=10')->assertUnprocessable();
        }
        foreach (['', '&user_id=-1', '&user_id[]=10'] as $user) {
            $this->getJson($url.$user)->assertUnprocessable();
        }
        AmoAccountDashboardWidget::query()->update(['is_enabled' => false]);
        $this->getJson($url.'&user_id=10')->assertNotFound();
        $this->getJson(self::API.'task-statistics')->assertNotFound();
    }
    public function test_excel_task_sheet_matches_selected_team_without_recalculating_task_history(): void
    {
        foreach ([1, 2, 3] as $team) {
            $groups = $this->taskGroups($team);
            DB::enableQueryLog(); DB::flushQueryLog();
            $response = $this->get(self::API.'export?'.self::PERIOD.'&team='.$team)->assertOk();
            $this->assertCount(0, collect(DB::getQueryLog())->filter(fn (array $q): bool => in_array('tasks', $q['bindings'], true)));
            DB::disableQueryLog();
            $file = tempnam(sys_get_temp_dir(), 'synthetic-manager-tasks-');
            try {
                file_put_contents($file, $response->streamedContent());
                $book = IOFactory::load($file);
                $sheet = $book->getSheetByName('Просроченные задачи');
                $rows = $sheet->toArray(null, true, true, true);
                array_shift($rows);
                $this->assertSame(collect($groups)->pluck('users')->flatten(1)->count(), count($rows));
                $this->assertSame(array_sum(array_column($groups, 'completed_count')), array_sum(array_column($rows, 'C')));
                $this->assertSame(array_sum(array_column($groups, 'completed_overdue_count')), array_sum(array_column($rows, 'D')));
                $this->assertSame([[1 => 'Альфа', 2 => 'Бета', 3 => 'Зета'][$team]], array_values(array_unique(array_column($rows, 'A'))));
                $book->disconnectWorksheets();
            } finally { unlink($file); }
        }
    }

    public function test_task_details_do_not_load_open_or_out_of_period_history(): void
    {
        $this->taskGroups(1);
        $loaded = 0;
        Event::listen('eloquent.retrieved: '.CrmEntitySnapshot::class, function () use (&$loaded): void { $loaded++; });
        $this->getJson(self::API.'user-overdue-tasks?'.self::PERIOD.'&team=1&user_id=10')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.lead_id', 501);
        $this->assertSame(3, $loaded, 'Only the three completed tasks in the period should be hydrated; old/open history must stay in SQL.');
    }
}
