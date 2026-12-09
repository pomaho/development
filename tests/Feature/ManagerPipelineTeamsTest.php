<?php

namespace Tests\Feature;

use App\Models\AmoAccount;
use App\Models\AmoAccountDashboardWidget;
use App\Models\AmoUsersSnapshot;
use App\Models\CrmCustomFieldSnapshot;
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

class ManagerPipelineTeamsTest extends TestCase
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
        foreach ([100 => 'Новый', 142 => 'Встал в график', 143 => 'Закрыто и не реализовано'] as $id => $name) {
            CrmPipelineStatusSnapshot::query()->create(['amo_account_id' => $this->account->id, 'amo_pipeline_id' => 20, 'amo_status_id' => $id, 'name' => $name, 'sort' => $id, 'raw' => [], 'synced_at' => now()]);
        }
        foreach ([[10, 'Тёзка', 1, true], [11, 'Тёзка', 2, true], [12, 'Только открытые', 1, true], [13, 'Без группы', null, true], [14, 'Неактивный', 2, false], [15, 'Нет сделок', 3, true]] as [$id, $name, $group, $active]) {
            AmoUsersSnapshot::query()->create(['amo_account_id' => $this->account->id, 'amo_user_id' => $id, 'name' => $name, 'group_id' => $group, 'is_active' => $active, 'rights' => [], 'raw' => ['_embedded' => ['groups' => [['id' => $group, 'name' => [1 => 'Альфа', 2 => 'Бета', 3 => 'Зета'][$group] ?? '']]]], 'synced_at' => now()]);
        }
        foreach ([300 => 'Причины отказа', 301 => 'Вышел на 5 смену'] as $id => $name) {
            CrmCustomFieldSnapshot::query()->create(['amo_account_id' => $this->account->id, 'entity_type' => 'leads', 'amo_field_id' => $id, 'name' => $name, 'field_type' => $id === 301 ? 'checkbox' : 'select', 'enums' => [['id' => 1, 'value' => 'Отказ']], 'raw' => [], 'synced_at' => now()]);
        }
        foreach ([[101, 10, 142], [102, 10, 143], [103, 12, 100], [201, 11, 142], [202, 14, 143], [301, 13, 143], [302, 999, 142], [303, null, 143]] as [$id, $responsible, $status]) {
            $this->lead($id, $responsible, $status);
            if ($status !== 100) {
                foreach ([100, $status] as $i => $sid) {
                    CrmEntitySnapshot::query()->create(['amo_account_id' => $this->account->id, 'entity_type' => 'events', 'external_id' => $id.'-'.$i, 'entity_created_at' => Carbon::parse('2026-11-11 09:00:00')->addHours($i), 'raw' => ['type' => 'lead_status_changed', 'entity_id' => $id, 'value_after' => [['lead_status' => ['pipeline_id' => 20, 'id' => $sid]]]], 'synced_at' => now()]);
                }
            }
        }
        $this->lead(401, 10, 142, ['entity_created_at' => '2026-10-10 12:00:00']);
        $this->lead(402, 10, 142, ['pipeline_id' => 99]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lead(int $id, ?int $responsible, int $status, array $extra = []): CrmEntitySnapshot
    {
        return CrmEntitySnapshot::query()->create([...[
            'amo_account_id' => $this->account->id, 'entity_type' => 'leads', 'external_id' => (string) $id,
            'name' => 'Synthetic '.$id, 'pipeline_id' => 20, 'status_id' => $status, 'responsible_user_id' => $responsible,
            'entity_created_at' => '2026-11-10 12:00:00', 'synced_at' => now(), 'raw' => [],
            'embedded' => ['tags' => [['name' => 'Вакансии здесь']]],
            'custom_fields_values' => [
                ['field_id' => 300, 'field_name' => 'Причины отказа', 'values' => [['enum_id' => 1, 'value' => 'Отказ']]],
                ['field_id' => 301, 'field_name' => 'Вышел на 5 смену', 'values' => [['value' => true]]],
            ],
        ], ...$extra]);
    }

    private function reports(?int $team): array
    {
        $args = [$this->account, Carbon::parse('2026-11-01')->startOfDay(), Carbon::parse('2026-11-30')->endOfDay(), $team === null ? [] : ['manager_team_id' => $team]];

        return [
            $this->service->managerPipelineOverview(...$args),
            $this->service->managerPipelineShiftBreakdown(...$args),
            $this->service->managerPipelineAvitoCabinetBreakdown(...$args),
            $this->service->managerPipelineFunnel(...$args),
            $this->service->managerPipelineLossReasons(...$args),
        ];
    }

    public function test_team_reports_partition_existing_counts_without_changing_selection(): void
    {
        $all = $this->reports(null);
        $alpha = $this->reports(1);
        $beta = $this->reports(2);
        $none = $this->reports(0);
        foreach ([[$all, 7, 3, 8, 4], [$alpha, 2, 1, 3, 1], [$beta, 2, 1, 2, 1], [$none, 3, 1, 3, 2]] as [$reports, $closed, $success, $created, $failed]) {
            $this->assertSame($closed, $reports[0]['total_count']);
            $this->assertSame($success, $reports[0]['success_count']);
            $this->assertSame($success, $reports[1]['shift_count']);
            $this->assertSame($success, $reports[1]['fifth_shift_count']);
            $this->assertSame($created, $reports[2]['cabinets'][0]['total_count']);
            $this->assertSame($created, $reports[3]['total_count']);
            $this->assertSame($failed, $reports[4]['total_count']);
            $this->assertSame($closed, $reports[3]['rows'][0]['transitions_observed']);
            $this->assertSame(3600, $reports[3]['rows'][0]['avg_seconds_in_stage']);
        }
        $this->assertSame(['Тёзка'], array_column($alpha[0]['rows'], 'name'));
        $this->assertSame(['Тёзка', 'Неактивный'], array_column($beta[0]['rows'], 'name'));
        $this->assertSame(3, $all[0]['rows'][0]['total_count']); // Same-name users still merge in the original overall view.
        foreach ([3, 999] as $team) {
            $reports = $this->reports($team);
            $this->assertSame([], $reports[0]['rows']);
            $this->assertSame(0, $reports[3]['total_count']);
            $this->assertSame([], $reports[4]['rows']);
        }
        Http::assertNothingSent();
    }

    public function test_every_api_and_drilldown_respects_the_selected_team(): void
    {
        foreach (['overview' => ['total_count', 2], 'shift-breakdown' => ['shift_count', 1], 'avito-cabinet-breakdown' => ['cabinets.0.total_count', 3], 'funnel' => ['total_count', 3], 'loss-reasons' => ['total_count', 1]] as $endpoint => [$path, $value]) {
            $this->getJson(self::API.$endpoint.'?'.self::PERIOD.'&team=1')->assertOk()->assertJsonPath('data.'.$path, $value);
        }
        foreach ([
            ['overview-leads&manager=Тёзка', ['101', '102']],
            ['shift-leads&manager=Тёзка&fifth_shift_only=1', ['101']],
            ['avito-cabinet-leads&cabinet=Вакансии здесь', ['101', '102', '103']],
            ['funnel-leads&manager=Тёзка&status_id=100&mode=visited', ['101', '102']],
            ['funnel-leads&status_id=100&mode=success', ['101']],
            ['funnel-leads&status_id=100&mode=fail', ['102']],
            ['loss-reason-leads&reason=Отказ', ['102']],
        ] as [$query, $ids]) {
            [$endpoint, $params] = explode('&', $query, 2);
            parse_str($params, $parameters);
            $data = $this->getJson(self::API.$endpoint.'?'.self::PERIOD.'&team=1&'.http_build_query($parameters))->assertOk()->json('data');
            $this->assertSame($ids, array_column($data['leads'], 'id'), $query);
            $this->assertSame(count($ids), $data['total']);
        }
    }

    public function test_team_membership_changes_invalidate_filtered_caches_without_a_lead_update(): void
    {
        $all = $this->reports(null);
        $this->reports(1);
        $this->reports(2);
        $this->reports(0);
        AmoUsersSnapshot::query()->where('amo_account_id', $this->account->id)->where('amo_user_id', 10)->update(['group_id' => 2]);
        $alpha = $this->reports(1);
        $beta = $this->reports(2);
        $this->assertSame(0, $alpha[0]['total_count']);
        $this->assertSame(1, $alpha[2]['cabinets'][0]['total_count']);
        $this->assertSame(4, $beta[0]['total_count']);
        $this->assertSame(2, $beta[4]['total_count']);
        $this->assertSame($all, $this->reports(null));
        AmoUsersSnapshot::query()->where('amo_account_id', $this->account->id)->where('amo_user_id', 10)->update(['group_id' => null]);
        $this->assertSame(5, $this->reports(0)[0]['total_count']);
    }

    public function test_responsible_changes_invalidate_all_filtered_report_blocks(): void
    {
        $this->reports(1);
        $this->reports(2);
        foreach (['101', '102'] as $id) {
            $lead = CrmEntitySnapshot::query()->where('amo_account_id', $this->account->id)->where('entity_type', 'leads')->where('external_id', $id)->firstOrFail();
            $before = clone $lead;
            $lead->update(['responsible_user_id' => 11]);
            $this->service->refreshLeadCacheVersion($this->account, $before, $lead);
        }
        $after = [$this->reports(1), $this->reports(2)];
        Cache::flush();
        $this->assertSame([$this->reports(1), $this->reports(2)], $after);
        $this->assertSame(0, $after[0][0]['total_count']);
        $this->assertSame(4, $after[1][0]['total_count']);
    }

    public function test_team_list_and_filter_do_not_use_users_of_another_account(): void
    {
        $other = AmoAccount::query()->create(['name' => 'Other', 'base_domain' => 'other.test']);
        AmoUsersSnapshot::query()->create(['amo_account_id' => $other->id, 'amo_user_id' => 10, 'name' => 'Other user', 'group_id' => 99, 'rights' => [], 'raw' => [], 'synced_at' => now()]);
        $this->assertSame([['id' => 1, 'name' => 'Альфа'], ['id' => 2, 'name' => 'Бета'], ['id' => 3, 'name' => 'Зета']], $this->service->managerPipelineTeams($this->account));
        $this->assertSame(0, $this->reports(99)[0]['total_count']);
        $this->get('/widgets/amo/team-report/manager-pipeline-dashboard?team=0')
            ->assertOk()->assertInertia(fn ($page) => $page->where('team', 0)->where('teams.0.name', 'Альфа')->etc());
        foreach (['-1', 'abc', '1.5', '1&team[]=2'] as $value) {
            $this->getJson(self::API.'overview?'.self::PERIOD.'&team='.$value)->assertUnprocessable();
        }
    }

    public function test_excel_contains_the_same_team_in_every_existing_sheet(): void
    {
        $response = $this->get(self::API.'export?'.self::PERIOD.'&team=1')->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'synthetic-manager-teams-');
        try {
            file_put_contents($file, $response->streamedContent());
            $workbook = IOFactory::load($file);
            $this->assertSame(2, $workbook->getSheetByName('Менеджеры — конверсия')->getCell('B2')->getValue());
            $this->assertSame(1, $workbook->getSheetByName('Менеджеры — смены')->getCell('B2')->getValue());
            $this->assertSame(3, $workbook->getSheetByName('Кабинеты Авито')->getCell('B2')->getValue());
            $this->assertSame(3, $workbook->getSheetByName('Воронка по этапам')->getCell('B2')->getValue());
            $this->assertSame(1, $workbook->getSheetByName('Причины отказа')->getCell('B2')->getValue());
            $workbook->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }
}
