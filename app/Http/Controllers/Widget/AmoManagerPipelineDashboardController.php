<?php

namespace App\Http\Controllers\Widget;

use App\Http\Controllers\Controller;
use App\Models\AmoAccountDashboardWidget;
use App\Services\Amo\Analytics\AmoTaskStatisticsService;
use App\Services\Exports\WidgetExcelExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AmoManagerPipelineDashboardController extends Controller
{
    private const WIDGET_CODE = 'manager_pipeline_dashboard';

    public function show(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): Response
    {
        $installation = $this->installation($publicKey);
        [$from, $to, $periodMeta] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return Inertia::render('Widgets/Amo/ManagerPipelineDashboard', [
            'account' => [
                'name' => $installation->account->name,
                'base_domain' => $installation->account->base_domain,
            ],
            'teams' => $statisticsService->managerPipelineTeams($installation->account),
            'team' => $config['manager_team_id'] ?? null,
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                ...$periodMeta,
            ],
            'links' => [
                'self' => route('widgets.amo.manager-pipeline-dashboard.show', $publicKey),
                'overview' => route('api.widgets.amo.manager-pipeline-dashboard.overview', $publicKey),
                'overviewLeads' => route('api.widgets.amo.manager-pipeline-dashboard.overview-leads', $publicKey),
                'shiftBreakdown' => route('api.widgets.amo.manager-pipeline-dashboard.shift-breakdown', $publicKey),
                'shiftLeads' => route('api.widgets.amo.manager-pipeline-dashboard.shift-leads', $publicKey),
                'avitoCabinetBreakdown' => route('api.widgets.amo.manager-pipeline-dashboard.avito-cabinet-breakdown', $publicKey),
                'avitoCabinetLeads' => route('api.widgets.amo.manager-pipeline-dashboard.avito-cabinet-leads', $publicKey),
                'funnel' => route('api.widgets.amo.manager-pipeline-dashboard.funnel', $publicKey),
                'funnelLeads' => route('api.widgets.amo.manager-pipeline-dashboard.funnel-leads', $publicKey),
                'lossReasons' => route('api.widgets.amo.manager-pipeline-dashboard.loss-reasons', $publicKey),
                'lossReasonLeads' => route('api.widgets.amo.manager-pipeline-dashboard.loss-reason-leads', $publicKey),
                'taskStatistics' => route('api.widgets.amo.manager-pipeline-dashboard.task-statistics', $publicKey),
                'userOverdueTasks' => route('api.widgets.amo.manager-pipeline-dashboard.user-overdue-tasks', $publicKey),
                'export' => route('api.widgets.amo.manager-pipeline-dashboard.export', $publicKey),
            ],
        ]);
    }

    public function overview(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineOverview($installation->account, $from, $to, $config),
        ]);
    }

    public function overviewLeads(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $request->validate(['conversion' => ['sometimes', 'string', 'in:qualified_to_ss,qualified_to_ss_bypass,ss_to_schedule,ss_to_schedule_bypass']]);
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineLeads(
                $installation->account,
                $from,
                $to,
                (string) $request->query('manager', ''),
                $request->boolean('success_only'),
                false,
                300,
                $config,
                (string) $request->query('project', ''),
                (string) $request->query('city', ''),
                (string) $request->query('vacancy', ''),
                (string) $request->query('conversion', ''),
            ),
        ]);
    }

    public function shiftBreakdown(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineShiftBreakdown($installation->account, $from, $to, $config),
        ]);
    }

    public function shiftLeads(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineLeads(
                $installation->account,
                $from,
                $to,
                (string) $request->query('manager', ''),
                true,
                $request->boolean('fifth_shift_only'),
                300,
                $config,
            ),
        ]);
    }

    public function avitoCabinetBreakdown(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineAvitoCabinetBreakdown($installation->account, $from, $to, $config),
        ]);
    }

    public function avitoCabinetLeads(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineAvitoCabinetLeads(
                $installation->account,
                $from,
                $to,
                (string) $request->query('cabinet', ''),
                $request->boolean('success_only'),
                300,
                $config,
            ),
        ]);
    }

    public function funnel(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineFunnel($installation->account, $from, $to, $config),
        ]);
    }

    public function funnelLeads(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineFunnelLeads(
                $installation->account,
                $from,
                $to,
                (int) $request->query('status_id', 0),
                (string) $request->query('mode', 'reached'),
                (string) $request->query('manager', ''),
                300,
                $config,
            ),
        ]);
    }

    public function lossReasons(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineLossReasons($installation->account, $from, $to, $config),
        ]);
    }

    public function lossReasonLeads(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json([
            'data' => $statisticsService->managerPipelineLossReasonLeads(
                $installation->account,
                $from,
                $to,
                $request->query('reason'),
                300,
                $config,
                (string) $request->query('project', ''),
                (string) $request->query('city', ''),
                (string) $request->query('vacancy', ''),
            ),
        ]);
    }

    public function taskStatistics(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        return response()->json(['data' => $statisticsService->managerPipelineTaskStatistics($installation->account, $from, $to, $config)]);
    }

    public function userOverdueTasks(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService): JsonResponse
    {
        $installation = $this->installation($publicKey);
        $validated = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);
        $groups = $statisticsService->managerPipelineTaskStatistics($installation->account, $from, $to, $config);
        $userId = (int) $validated['user_id'];
        abort_unless(collect($groups)->pluck('users')->flatten(1)->contains('responsible_user_id', $userId), 404);

        return response()->json(['data' => $statisticsService->userOverdueTasks($installation->account, $userId, $from, $to)]);
    }

    public function export(Request $request, string $publicKey, AmoTaskStatisticsService $statisticsService, WidgetExcelExportService $excelExport): StreamedResponse
    {
        $installation = $this->installation($publicKey);
        [$from, $to] = $this->period($request);
        $config = $this->reportConfig($request, $installation);

        $overview = $statisticsService->managerPipelineOverview($installation->account, $from, $to, $config);
        $shift = $statisticsService->managerPipelineShiftBreakdown($installation->account, $from, $to, $config);
        $managerLocationRows = [];
        foreach ($overview['rows'] as $manager) {
            foreach ($manager['projects'] as $project) {
                foreach ($project['cities'] as $city) {
                    foreach ($city['vacancies'] as $vacancy) {
                        $managerLocationRows[] = [
                            'manager' => $manager['name'],
                            'project' => $project['name'],
                            'city' => $city['name'],
                            'vacancy' => $vacancy['name'],
                            'total_count' => $vacancy['total_count'],
                            'success_count' => $vacancy['success_count'],
                            'conversion_rate' => $vacancy['total_count'] > 0 ? round($vacancy['success_count'] / $vacancy['total_count'] * 100, 1) : 0.0,
                        ];
                    }
                }
            }
        }
        $avitoCabinets = $statisticsService->managerPipelineAvitoCabinetBreakdown($installation->account, $from, $to, $config);
        $funnel = $statisticsService->managerPipelineFunnel($installation->account, $from, $to, $config);
        $lossReasons = $statisticsService->managerPipelineLossReasons($installation->account, $from, $to, $config);
        $taskRows = [];
        foreach ($statisticsService->managerPipelineTaskStatistics($installation->account, $from, $to, $config) as $group) {
            foreach ($group['users'] as $user) {
                $taskRows[] = ['group_name' => $group['group_name'], ...$user];
            }
        }
        $conversionRows = array_map(function (array $row): array {
            foreach (['qualified_to_ss', 'ss_to_schedule'] as $key) {
                $metric = $row[$key];
                $row[$key.'_display'] = $metric['available']
                    ? $metric['count'].' из '.$metric['base_count'].' · '.($metric['percent'] === null ? '—' : $metric['percent'].'%')
                        .($metric['bypass_count'] > 0 ? ' (обход СС по доступной истории: '.$metric['bypass_count'].')' : '')
                    : '— (не найдены этапы)';
            }

            return $row;
        }, $overview['rows']);

        return $excelExport->exportFlatOnly(WidgetExcelExportService::filename($from, $to), [
            [
                'title' => 'Менеджеры — конверсия',
                'columns' => [
                    'name' => 'Менеджер',
                    'total_count' => 'Сделок за период',
                    'success_count' => 'Встал в график',
                    'conversion_rate' => 'Конверсия, %',
                    'qualified_to_ss_display' => 'Конверсия Квал. лид в Направлен на СС (включая прямые выходы)',
                    'ss_to_schedule_display' => 'Конверсия Направлен на СС в Встал в график (база: СС + прямые выходы)',
                ],
                'rows' => $conversionRows,
                // Summing conversion_rate percentages across rows produces a
                // meaningless number, not a blended rate — no totals row for this sheet.
                'totals' => false,
            ],
            [
                'title' => 'Менеджеры по проектам',
                'columns' => [
                    'manager' => 'Менеджер',
                    'project' => $overview['project_field_name'] ?? 'Проект',
                    'city' => $overview['city_field_name'] ?? 'Город',
                    'vacancy' => $overview['vacancy_field_name'] ?? 'Вакансия',
                    'total_count' => 'Сделок',
                    'success_count' => 'Встал в график',
                    'conversion_rate' => 'Конверсия, %',
                ],
                'rows' => $managerLocationRows,
                // A lead with several cities/vacancies sits in several rows, so a sum would overcount.
                'totals' => false,
            ],
            [
                'title' => 'Менеджеры — смены',
                'columns' => [
                    'name' => 'Менеджер',
                    'shift_count' => 'Выведено на смену',
                    'fifth_shift_count' => 'Вышло на 5 смену',
                ],
                'rows' => $shift['rows'],
                'totals' => true,
            ],
            [
                'title' => 'Кабинеты Авито',
                'columns' => [
                    'name' => 'Кабинет Авито',
                    'total_count' => 'Лидов',
                    'success_count' => 'Встал в график',
                ],
                'rows' => $avitoCabinets['cabinets'],
                'totals' => true,
            ],
            [
                'title' => 'Воронка по этапам',
                'columns' => [
                    'name' => 'Этап',
                    'funnel_count' => 'Дошло сделок',
                    'funnel_rate' => 'Доля от начала, %',
                    'avg_hours_in_stage' => 'Ср. время на этапе, ч',
                    'exit_success_count' => 'Ушло в успех',
                    'exit_fail_count' => 'Ушло в отказ',
                    'exit_other_count' => 'Ушло дальше',
                ],
                'rows' => array_map(fn (array $row): array => [
                    ...$row,
                    'avg_hours_in_stage' => $row['avg_seconds_in_stage'] !== null ? round($row['avg_seconds_in_stage'] / 3600, 1) : null,
                ], $funnel['rows']),
                'totals' => false,
            ],
            ...WidgetExcelExportService::lossReasonSheets($lossReasons),
            [
                'title' => 'Просроченные задачи',
                'columns' => ['group_name' => 'Команда', 'responsible_name' => 'Сотрудник', 'completed_count' => 'Выполнено', 'completed_overdue_count' => 'Просрочено', 'overdue_rate' => 'Доля просрочки, %'],
                'rows' => $taskRows,
                'totals' => false,
            ],
        ]);
    }

    private function installation(string $publicKey): AmoAccountDashboardWidget
    {
        return AmoAccountDashboardWidget::query()
            ->with(['account', 'widget'])
            ->where('public_key', $publicKey)
            ->where('is_enabled', true)
            ->whereHas('widget', fn ($query) => $query
                ->where('code', self::WIDGET_CODE)
                ->where('is_enabled', true))
            ->firstOrFail();
    }

    private function reportConfig(Request $request, AmoAccountDashboardWidget $installation): array
    {
        $validated = $request->validate(['team' => ['nullable', 'integer', 'min:0']]);
        $config = $installation->config ?? [];
        if (isset($validated['team'])) {
            $config['manager_team_id'] = (int) $validated['team'];
        }

        return $config;
    }

    private function period(Request $request): array
    {
        $from = $this->dateValue($request->query('from'));
        $to = $this->dateValue($request->query('to'));

        if ($from !== null || $to !== null) {
            return [
                ($from ?? now()->startOfMonth())->startOfDay(),
                ($to ?? now())->endOfDay(),
                ['source' => 'manual', 'preset' => null, 'label' => 'Выбранный период'],
            ];
        }

        return [
            now()->startOfMonth()->startOfDay(),
            now()->endOfDay(),
            ['source' => 'default', 'preset' => null, 'label' => 'Текущий месяц'],
        ];
    }

    private function dateValue(mixed $value): ?Carbon
    {
        if ($value === null || $value === '' || $value === false || $value === 'false' || $value === 'null' || !is_scalar($value)) {
            return null;
        }

        try {
            return is_numeric($value)
                ? Carbon::createFromTimestamp((int) $value)
                : Carbon::parse((string) $value);
        } catch (\Throwable) {
            // Malformed from/to query value — fall back to the default period
            // instead of a raw 500 on every endpoint that resolves it.
            return null;
        }
    }
}
