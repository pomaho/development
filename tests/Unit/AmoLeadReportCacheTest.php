<?php

namespace Tests\Unit;

use App\Models\AmoAccount;
use App\Models\AmoUsersSnapshot;
use App\Models\AmoWebhookEvent;
use App\Models\CrmCustomFieldSnapshot;
use App\Models\CrmEntitySnapshot;
use App\Models\CrmPipelineSnapshot;
use App\Models\CrmPipelineStatusSnapshot;
use App\Services\Amo\Analytics\AmoTaskStatisticsService;
use App\Services\Amo\Client\AmoFallbackHttpClient;
use App\Services\Amo\Sync\CrmAuditService;
use App\Services\Amo\Webhooks\AmoWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AmoLeadReportCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_cache_versions_roll_back_with_the_lead_snapshot(): void
    {
        Cache::setDefaultDriver('database');
        Cache::flush();
        $account = AmoAccount::query()->create(['name' => 'Anyservice', 'base_domain' => 'example.amocrm.ru']);
        $lead = CrmEntitySnapshot::query()->create(['amo_account_id' => $account->id, 'entity_type' => 'leads', 'external_id' => '100', 'status_id' => 142, 'raw' => [], 'synced_at' => now()]);
        $service = new AmoTaskStatisticsService();
        $method = new \ReflectionMethod($service, 'massRecruitmentFunnelCacheKey');
        $key = $method->invoke($service, $account, null, null);
        Cache::put($key, ['cached' => true], 600);
        try {
            DB::transaction(function () use ($service, $account, $lead): void {
                $before = clone $lead;
                $lead->update(['status_id' => 143]);
                $service->refreshLeadCacheVersion($account, $before, $lead);
                throw new \RuntimeException('Abort snapshot update');
            });
            $this->fail('The transaction should have failed');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Abort snapshot update', $exception->getMessage());
        }
        $this->assertSame(142, $lead->fresh()->status_id);
        $this->assertSame($key, $method->invoke($service, $account, null, null));
        $this->assertSame(['cached' => true], Cache::get($key));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[DataProvider('leadUpdates')]
    public function test_scoped_cache_results_match_a_full_recalculation(string $change, bool $customDates, string $path, int $leadId): void
    {
        Carbon::setTestNow('2026-11-27 12:00:00');
        Cache::setDefaultDriver('array');
        Cache::flush();
        $account = AmoAccount::query()->create(['name' => 'Anyservice', 'base_domain' => 'example.amocrm.ru']);
        foreach ([10 => 'Массовый подбор', 20 => 'Менеджеры подбор'] as $id => $name) {
            CrmPipelineSnapshot::query()->create(['amo_account_id' => $account->id, 'amo_pipeline_id' => $id, 'name' => $name, 'raw' => [], 'synced_at' => now()]);
            foreach ([142 => 'Встал в график', 143 => 'Закрыто и не реализовано'] as $status => $label) {
                CrmPipelineStatusSnapshot::query()->create(['amo_account_id' => $account->id, 'amo_pipeline_id' => $id, 'amo_status_id' => $status, 'name' => $label, 'sort' => $status, 'raw' => [], 'synced_at' => now()]);
            }
        }
        foreach ([30, 31] as $id) {
            AmoUsersSnapshot::query()->create(['amo_account_id' => $account->id, 'amo_user_id' => $id, 'name' => 'Manager '.$id, 'is_active' => true, 'rights' => [], 'raw' => [], 'synced_at' => now()]);
        }
        $names = [777 => 'Рекрутер', 778 => 'Менеджер', 779 => 'Команда', 780 => 'Город', 781 => 'Источник', 782 => 'Проект', 783 => 'Вакансия', 784 => 'Дата смены', 785 => 'Причины отказа', 786 => 'Вышел на 5 смену', 1435399 => 'Взято в работу', 1435403 => 'Дата передачи менеджеру'];
        $fields = [];
        foreach ($names as $id => $name) {
            CrmCustomFieldSnapshot::query()->create(['amo_account_id' => $account->id, 'entity_type' => 'leads', 'amo_field_id' => $id, 'name' => $name, 'field_type' => 'select', 'enums' => [['id' => 1, 'value' => 'A'], ['id' => 2, 'value' => 'B']], 'raw' => [], 'synced_at' => now()]);
            $value = in_array($id, [784, 1435399, 1435403], true) ? now()->subDays(5)->startOfDay()->timestamp : ($id === 786 ? true : 'A');
            $fields[] = ['field_id' => $id, 'field_name' => $name, 'values' => [['value' => $value]]];
        }
        $payloads = [];
        foreach ([100 => 10, 101 => 10, 200 => 20, 201 => 20] as $id => $pipelineId) {
            $payloads[$id] = ['id' => $id, 'name' => 'Lead '.$id, 'pipeline_id' => $pipelineId, 'status_id' => $id % 2 === 0 ? 142 : 143, 'responsible_user_id' => 30, 'created_at' => now()->subDays(10)->timestamp, 'updated_at' => now()->subDay()->timestamp, 'custom_fields_values' => $fields, '_embedded' => ['tags' => [['name' => 'Берем Всех'], ['name' => 'Работа Бета']]]];
            CrmEntitySnapshot::query()->create(['amo_account_id' => $account->id, 'entity_type' => 'leads', 'external_id' => (string) $id, 'name' => $payloads[$id]['name'], 'pipeline_id' => $pipelineId, 'status_id' => $payloads[$id]['status_id'], 'responsible_user_id' => 30, 'entity_created_at' => Carbon::createFromTimestamp($payloads[$id]['created_at']), 'entity_updated_at' => Carbon::createFromTimestamp($payloads[$id]['updated_at']), 'custom_fields_values' => $fields, 'embedded' => $payloads[$id]['_embedded'], 'raw' => $payloads[$id], 'synced_at' => now()]);
        }
        $service = app(AmoTaskStatisticsService::class);
        $config = ['pipeline_id' => 10, 'recruiter_field_id' => 777, 'manager_field_id' => 778, 'success_status_id' => 142, 'use_custom_date_fields' => $customDates];
        $before = $this->reports($service, $account, $config);
        $payload = $payloads[$leadId];
        $payload['updated_at'] = now()->timestamp;
        if (is_numeric($change)) {
            foreach ($payload['custom_fields_values'] as &$field) {
                if ($field['field_id'] === (int) $change) {
                    $field['values'] = [['value' => in_array((int) $change, [784, 1435399, 1435403], true) ? now()->subMonth()->timestamp : ((int) $change === 786 ? false : 'B')]];
                }
            }
            unset($field);
        } else {
            match ($change) {
                'name' => $payload['name'] = 'Renamed lead',
                'status' => $payload['status_id'] = 143,
                'pipeline' => $payload['pipeline_id'] = 20,
                'created' => $payload['created_at'] = now()->subMonth()->timestamp,
                'responsible' => $payload['responsible_user_id'] = 31,
                'tags' => $payload['_embedded']['tags'] = [],
                'missing field names' => $payload['custom_fields_values'] = array_map(fn ($field) => array_diff_key($field, ['field_name' => true]), $payload['custom_fields_values']),
                default => $payload['price'] = 500,
            };
        }
        $http = Mockery::mock(AmoFallbackHttpClient::class);
        if ($path === 'webhook') {
            $http->shouldReceive('get')->once()->with(Mockery::type(AmoAccount::class), '/api/v4/leads/'.$leadId, ['with' => 'contacts,loss_reason,source'])->andReturn($payload);
            $event = AmoWebhookEvent::query()->create(['amo_account_id' => $account->id, 'entity_type' => 'leads', 'event_type' => 'leads.update', 'entity_id' => (string) $leadId, 'payload' => ['id' => $leadId], 'status' => 'pending', 'received_at' => now()]);
            (new AmoWebhookService($http))->process($event);
            $this->assertSame('processed', $event->fresh()->status);
        } else {
            $http->shouldReceive('get')->once()->with($account, '/api/v4/leads', Mockery::any())->andReturn(['_page' => 1, '_embedded' => ['leads' => [$payload]]]);
            $this->assertSame(['leads' => 1], (new CrmAuditService($http))->syncRecentlyUpdatedLeads($account));
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $optimized = $this->reports($service, $account, $config);
        if ($change === 'metadata') {
            $this->assertSame($before, $optimized);
            $this->assertSame([], DB::getQueryLog(), 'A no-op update must not query report data again');
        }
        DB::disableQueryLog();
        $service->refreshDashboardCacheVersion($account, 'leads');
        $this->assertSame($this->reports($service, $account, $config), $optimized, $change.' through '.$path);
    }

    public static function leadUpdates(): iterable
    {
        $updates = ['metadata' => 100, 'tags' => 100, 'name' => 100, 'status' => 100, 'pipeline' => 100, 'created' => 100, 'responsible' => 200, 'missing field names' => 100];
        foreach ([777, 778, 779, 780, 781, 782, 783, 784, 785, 786, 1435399, 1435403] as $id) {
            $updates[(string) $id] = $id === 785 ? 101 : ($id === 786 ? 200 : 100);
        }
        foreach ($updates as $change => $id) {
            foreach ([false, true] as $customDates) {
                foreach (['webhook', 'sync'] as $path) {
                    yield $change.' '.($customDates ? 'custom dates' : 'created date').' '.$path => [(string) $change, $customDates, $path, $id];
                }
            }
        }
    }

    private function reports(AmoTaskStatisticsService $service, AmoAccount $account, array $config): array
    {
        $args = [$account, now()->startOfMonth(), now()->endOfDay()];
        $custom = [...$args, $config, 'Europe/Moscow'];

        return [
            $service->recruiterLeadDistribution(...$custom), $service->managerLeadDistribution(...$custom),
            $service->recruiterTeamCityBreakdown(...$custom), $service->projectCityVacancyBreakdown(...$custom),
            $service->recruiterScheduleBreakdown(...$custom), $service->shiftDateLeads(...$custom),
            $service->avitoCabinetBreakdown(...$args), $service->massRecruitmentFunnel(...$args),
            $service->massRecruitmentLossReasons(...[...$args, $config]),
            $service->managerPipelineOverview(...[...$args, $config]), $service->managerPipelineFunnel(...$args),
            $service->managerPipelineAvitoCabinetBreakdown(...$args), $service->managerPipelineLossReasons(...[...$args, $config]),
        ];
    }
}
