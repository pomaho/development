<?php

namespace Tests\Unit;

use App\Models\AmoAccount;
use App\Services\Amo\Analytics\AmoTaskStatisticsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class AmoReportCacheInvalidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setDefaultDriver('array');
        Carbon::setTestNow('2026-11-27 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[DataProvider('cacheDependencies')]
    public function test_entity_update_preserves_unrelated_cached_reports(string $entityType, array $invalidated): void
    {
        $account = new AmoAccount(['name' => 'Anyservice']);
        $account->id = 2;
        $other = new AmoAccount();
        $other->id = 3;
        $service = new AmoTaskStatisticsService();
        $before = $this->reportKeys($service, $account);
        $otherBefore = $this->reportKeys($service, $other);
        foreach ([$before, $otherBefore] as $keys) {
            foreach ($keys as $name => $key) {
                Cache::put($key, ['cached_report' => $name], 600);
            }
        }

        $service->refreshDashboardCacheVersion($account, $entityType);

        foreach ($this->reportKeys($service, $account) as $name => $key) {
            if (in_array($name, $invalidated, true)) {
                $this->assertNotSame($before[$name], $key, $name.' must be refreshed');
                $this->assertFalse(Cache::has($key), $name.' must not serve its old result');
            } else {
                $this->assertSame($before[$name], $key, $name.' must stay cached');
                $this->assertSame(['cached_report' => $name], Cache::get($key));
            }
        }
        $this->assertSame($otherBefore, $this->reportKeys($service, $other));
        foreach ($otherBefore as $name => $key) {
            $this->assertSame(['cached_report' => $name], Cache::get($key));
        }
    }

    public static function cacheDependencies(): array
    {
        return [
            'task update' => ['tasks', ['tasks', 'overdue_tasks', 'overdue_dashboard']],
            'lead update' => ['leads', ['recruiters', 'managers', 'teams', 'projects', 'schedule', 'avito', 'shifts', 'funnel', 'loss_reasons', 'manager_funnel', 'manager_stats', 'manager_avito', 'manager_loss_reasons']],
            'lead status history update' => ['events', ['funnel', 'manager_funnel', 'manager_stats']],
        ];
    }

    public function test_full_refresh_invalidates_every_report_and_keeps_other_accounts_cached(): void
    {
        $account = new AmoAccount();
        $account->id = 2;
        $other = new AmoAccount();
        $other->id = 3;
        $service = new AmoTaskStatisticsService();
        $before = $this->reportKeys($service, $account);
        $otherBefore = $this->reportKeys($service, $other);
        foreach ([...array_values($before), ...array_values($otherBefore)] as $key) {
            Cache::put($key, ['cached' => true], 600);
        }

        $service->refreshDashboardCacheVersion($account);

        foreach ($this->reportKeys($service, $account) as $name => $key) {
            $this->assertNotSame($before[$name], $key);
            $this->assertFalse(Cache::has($key));
        }
        $this->assertSame($otherBefore, $this->reportKeys($service, $other));
        foreach ($otherBefore as $key) {
            $this->assertSame(['cached' => true], Cache::get($key));
        }
    }

    public function test_two_updates_at_the_same_time_still_invalidate_the_result_cached_between_them(): void
    {
        $account = new AmoAccount();
        $account->id = 2;
        $service = new AmoTaskStatisticsService();
        $service->refreshDashboardCacheVersion($account, 'tasks');
        $before = $this->reportKeys($service, $account)['tasks'];
        Cache::put($before, ['cached' => true], 600);

        $service->refreshDashboardCacheVersion($account, 'tasks');

        $after = $this->reportKeys($service, $account)['tasks'];
        $this->assertNotSame($before, $after);
        $this->assertFalse(Cache::has($after));
    }

    private function reportKeys(AmoTaskStatisticsService $service, AmoAccount $account): array
    {
        $args = [$account, now()->startOfMonth(), now()->endOfDay()];
        $config = ['pipeline_id' => 10, 'recruiter_field_id' => 777, 'manager_field_id' => 778, 'use_custom_date_fields' => true];
        $customArgs = [...$args, $config, 'Europe/Moscow'];
        $methods = [
            'tasks' => ['statisticsCacheKey', $args],
            'overdue_tasks' => ['userOverdueTasksCacheKey', [$account, 10, $args[1], $args[2]]],
            'overdue_dashboard' => ['dashboardCacheKey', $args],
            'recruiters' => ['recruiterLeadDistributionCacheKey', $customArgs],
            'managers' => ['managerLeadDistributionCacheKey', $customArgs],
            'teams' => ['recruiterTeamCityBreakdownCacheKey', $customArgs],
            'projects' => ['projectCityVacancyBreakdownCacheKey', $customArgs],
            'schedule' => ['recruiterScheduleBreakdownCacheKey', $customArgs],
            'avito' => ['avitoCabinetBreakdownCacheKey', $args],
            'shifts' => ['shiftDateLeadsCacheKey', $customArgs],
            'funnel' => ['massRecruitmentFunnelCacheKey', $args],
            'loss_reasons' => ['lossReasonsCacheKey', ['amo_mass_recruitment_loss_reasons', ...$args, $config]],
            'manager_funnel' => ['managerPipelineFunnelCacheKey', $args],
            'manager_stats' => ['managerPipelineStatsCacheKey', [...$args, $config]],
            'manager_avito' => ['managerPipelineAvitoCabinetCacheKey', $args],
            'manager_loss_reasons' => ['lossReasonsCacheKey', ['amo_manager_pipeline_loss_reasons', ...$args, $config]],
        ];
        $keys = [];
        foreach ($methods as $name => [$method, $methodArgs]) {
            $keys[$name] = (new ReflectionMethod($service, $method))->invokeArgs($service, $methodArgs);
        }

        return $keys;
    }
}
