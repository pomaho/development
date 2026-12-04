<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AmoAccount;
use App\Models\AmoAccountDashboardWidget;
use App\Models\DashboardWidget;
use App\Services\Amo\Analytics\AmoTaskStatisticsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WidgetTabExportTest extends TestCase
{
    private const URL = '/api/widgets/amo/test-export-key/task-overdue-dashboard-v2/export';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Http::fake();
        // Only widget access tables are needed. No CRM data or report cache tables exist here.
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_04_29_000000_create_amo_accounts_table.php',
            '2026_04_29_000004_create_integration_modules_and_dashboard_widgets_tables.php',
            '2026_06_09_000002_create_amo_account_dashboard_widgets_table.php',
            '2026_06_13_000000_create_amo_webhook_events_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        $account = AmoAccount::query()->create(['name' => 'Synthetic', 'base_domain' => 'synthetic.test']);
        $widget = DashboardWidget::query()->create(['code' => 'task_overdue_dashboard_v2', 'name' => 'Test', 'component_key' => 'test']);
        AmoAccountDashboardWidget::query()->create(['amo_account_id' => $account->id, 'dashboard_widget_id' => $widget->id, 'public_key' => 'test-export-key', 'is_enabled' => true]);
        $this->app->bind(AmoTaskStatisticsService::class, fn () => throw new \LogicException('Export must not resolve the report calculator'));
    }

    public static function tabs(): array
    {
        return [
            'recruiters' => ['recruiters', ['recruiterLeads', 'recruiterSchedule', 'recruiterTeamCityBreakdown'], ['Рекрутеры', 'Встал в график', 'По командам', 'По городам', 'По источникам', 'Команды и города'], 'Рекрутеры', 'B2', 7],
            'managers' => ['managers', ['managerLeads'], ['Менеджеры', 'Менеджеры по проектам'], 'Менеджеры по проектам', 'E2', 5],
            'tasks' => ['tasks', ['taskStatistics'], ['Задачи'], 'Задачи', 'C2', 8],
            'projects' => ['projects', ['projectCityVacancy', 'shiftDateLeads'], ['Проект-Город-Вакансия', 'Вышедшие в смену'], 'Проект-Город-Вакансия', 'D2', 6],
            'sources' => ['sources', ['avitoCabinetBreakdown', 'massRecruitmentFunnel', 'massRecruitmentLossReasons'], ['Кабинеты Авито', 'Воронка Массовый подбор', 'Причины отказа Массовый подбор', 'Причины отказа по проектам'], 'Причины отказа по проектам', 'E2', 2],
        ];
    }

    private function payload(string $tab, array $keys): array
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/anyservice-tab-export.json')), true, 512, JSON_THROW_ON_ERROR);
        return ['tab' => $tab, 'from' => '2026-11-01', 'to' => '2026-12-04', 'data' => array_intersect_key($fixture, array_flip($keys))];
    }

    #[DataProvider('tabs')]
    public function test_exports_only_supplied_tab_without_calculating_reports(string $tab, array $keys, array $sheets, string $sheet, string $cell, int $value): void
    {
        DB::enableQueryLog();
        $response = $this->postJson(self::URL, $this->payload($tab, $keys))->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->assertDownload("otchet-{$tab}-01.11.2026-04.12.2026.xlsx");
        $file = tempnam(sys_get_temp_dir(), 'widget-synthetic-');
        try {
            file_put_contents($file, $response->streamedContent());
            $workbook = IOFactory::load($file);
            $this->assertSame($sheets, $workbook->getSheetNames());
            $this->assertSame($value, $workbook->getSheetByName($sheet)->getCell($cell)->getValue());
            if ($tab === 'recruiters') {
                $this->assertSame(7, $workbook->getSheetByName('Рекрутеры')->getCell('B3')->getValue());
                $this->assertSame(2, $workbook->getSheetByName('Встал в график')->getCell('B2')->getValue());
                $this->assertSame('—', $workbook->getSheetByName('По командам')->getCell('A3')->getValue());
                $this->assertSame(1, $workbook->getSheetByName('По командам')->getCell('B3')->getValue());
            }
            $workbook->disconnectWorksheets();
        } finally {
            unlink($file);
        }
        Http::assertNothingSent();
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/crm_|snapshots|from ["`]?cache/i', $query['query']);
        }
    }

    public function test_team_named_dash_does_not_replace_the_without_team_row(): void
    {
        $payload = $this->payload('recruiters', ['recruiterLeads', 'recruiterSchedule', 'recruiterTeamCityBreakdown']);
        $payload['data']['recruiterTeamCityBreakdown']['recruiters'][0]['teams'][0]['name'] = '—';
        $response = $this->postJson(self::URL, $payload)->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'widget-synthetic-');
        try {
            file_put_contents($file, $response->streamedContent());
            $workbook = IOFactory::load($file);
            $sheet = $workbook->getSheetByName('По командам');
            $this->assertSame('—', $sheet->getCell('A2')->getValue());
            $this->assertSame(2, $sheet->getCell('B2')->getValue());
            $this->assertSame('—', $sheet->getCell('A3')->getValue());
            $this->assertSame(1, $sheet->getCell('B3')->getValue());
            $workbook->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }

    public function test_empty_loaded_tab_can_be_exported(): void
    {
        $this->postJson(self::URL, ['tab' => 'tasks', 'from' => '2026-11-01', 'to' => '2026-12-04', 'data' => ['taskStatistics' => []]])->assertOk();
    }

    public function test_rejects_unknown_tab_wrong_period_missing_and_malformed_data(): void
    {
        $payload = $this->payload('tasks', ['taskStatistics']);
        foreach ([
            [array_replace($payload, ['tab' => 'other']), 'tab'],
            [array_replace($payload, ['from' => 'bad']), 'from'],
            [array_replace($payload, ['to' => '2026-10-01']), 'to'],
            [array_replace($payload, ['data' => []]), 'data.taskStatistics'],
            [array_replace($payload, ['data' => ['taskStatistics' => 'bad']]), 'data.taskStatistics'],
            [array_replace($payload, ['data' => ['taskStatistics' => [['group_name' => 'X', 'users' => ['bad']]]]]), 'data.taskStatistics.0.users.0'],
        ] as [$body, $error]) {
            $this->postJson(self::URL, $body)->assertUnprocessable()->assertJsonValidationErrors($error);
        }
    }

    public function test_rejects_other_tabs_data_and_invalid_nested_cells(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/anyservice-tab-export.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ([
            ['recruiters', ['recruiterLeads', 'recruiterSchedule', 'recruiterTeamCityBreakdown'], 'data.recruiterSchedule.recruiters.0.schedule_count', 'bad'],
            ['managers', ['managerLeads'], 'data.managerLeads.managers.0.projects.0.cities.0.vacancies.0.name', []],
            ['projects', ['projectCityVacancy', 'shiftDateLeads'], 'data.projectCityVacancy.projects.0.cities.0.vacancies.0.sources.Источник тест', -1],
            ['sources', ['avitoCabinetBreakdown', 'massRecruitmentFunnel', 'massRecruitmentLossReasons'], 'data.massRecruitmentLossReasons.rows.0.projects.0.cities', 'bad'],
        ] as [$tab, $keys, $path, $value]) {
            $payload = $this->payload($tab, $keys);
            data_set($payload, $path, $value);
            $this->postJson(self::URL, $payload)->assertUnprocessable()->assertJsonValidationErrors($path);
        }
        $payload = $this->payload('tasks', ['taskStatistics']);
        $payload['data']['managerLeads'] = $fixture['managerLeads'];
        $this->postJson(self::URL, $payload)->assertUnprocessable()->assertJsonValidationErrors('data');
    }

    public function test_preserves_public_widget_access_checks(): void
    {
        $payload = $this->payload('tasks', ['taskStatistics']);
        $this->postJson(str_replace('test-export-key', 'missing', self::URL), $payload)->assertNotFound();
        AmoAccountDashboardWidget::query()->update(['is_enabled' => false]);
        $this->postJson(self::URL, $payload)->assertNotFound();
        AmoAccountDashboardWidget::query()->update(['is_enabled' => true]);
        DashboardWidget::query()->update(['is_enabled' => false]);
        $this->postJson(self::URL, $payload)->assertNotFound();
    }

    public function test_post_export_is_stateless_for_the_amocrm_iframe(): void
    {
        $route = app('router')->getRoutes()->getByName('api.widgets.amo.task-overdue-dashboard-v2.export-tab');
        $this->assertNotNull($route);
        $this->assertNotContains('web', $route->gatherMiddleware());
        $this->assertContains('amo-widget-frame-policy', $route->gatherMiddleware());
    }

    public function test_text_is_not_interpreted_as_excel_formulas(): void
    {
        $payload = $this->payload('tasks', ['taskStatistics']);
        $payload['data']['taskStatistics'][0]['users'][0]['responsible_name'] = '=1+2';
        $response = $this->postJson(self::URL, $payload)->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'widget-synthetic-');
        try {
            file_put_contents($file, $response->streamedContent());
            $workbook = IOFactory::load($file);
            $cell = $workbook->getActiveSheet()->getCell('B2');
            $this->assertSame('=1+2', $cell->getValue());
            $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
            $workbook->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }
}
