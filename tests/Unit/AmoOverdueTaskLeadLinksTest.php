<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\AmoAccount;
use App\Models\CrmEntitySnapshot;
use App\Services\Amo\Analytics\AmoTaskStatisticsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AmoOverdueTaskLeadLinksTest extends TestCase
{
    private AmoAccount $account;
    private AmoTaskStatisticsService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_04_29_000000_create_amo_accounts_table.php',
            '2026_05_05_000000_create_crm_audit_snapshots_tables.php',
            '2026_06_13_000000_create_amo_webhook_events_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        \Illuminate\Support\Facades\DB::statement("ALTER TABLE crm_entity_snapshots ADD COLUMN task_is_completed INTEGER GENERATED ALWAYS AS (json_extract(raw, '$.is_completed')) VIRTUAL");
        \Illuminate\Support\Facades\DB::statement("CREATE INDEX ces_account_type_taskcompleted_created ON crm_entity_snapshots (amo_account_id, entity_type, task_is_completed, entity_created_at)");
        $this->account = AmoAccount::create(['name' => 'Synthetic', 'base_domain' => 'synthetic.test']);
        $this->service = new AmoTaskStatisticsService();
    }

    public static function relations(): array
    {
        return [
            'webhook raw' => [['entity_type' => 'leads', 'entity_id' => 501], null, 501],
            'raw string ID' => [['entity_type' => 'leads', 'entity_id' => '502'], null, 502],
            'scheduled sync' => [[], ['entity_type' => 'leads', 'entity_id' => 503], 503],
            'embedded string ID' => [[], ['entity_type' => 'leads', 'entity_id' => '504'], 504],
            'raw has priority' => [['entity_type' => 'leads', 'entity_id' => 505], ['entity_type' => 'leads', 'entity_id' => 999], 505],
            'contact is not a lead' => [['entity_type' => 'contacts', 'entity_id' => 506], ['entity_type' => 'leads', 'entity_id' => 999], null],
            'embedded company' => [[], ['entity_type' => 'companies', 'entity_id' => 507], null],
            'explicitly detached' => [['entity_type' => null, 'entity_id' => null], ['entity_type' => 'leads', 'entity_id' => 999], null],
            'do not mix partial raw and embedded' => [['entity_type' => 'leads'], ['entity_type' => 'leads', 'entity_id' => 999], null],
            'no relation' => [[], null, null],
            'missing ID' => [[], ['entity_type' => 'leads'], null],
            'zero ID' => [['entity_type' => 'leads', 'entity_id' => 0], null, null],
            'negative ID' => [[], ['entity_type' => 'leads', 'entity_id' => -5], null],
        ];
    }

    #[DataProvider('relations')]
    public function test_returns_only_the_matching_lead_id(array $relation, ?array $embedded, ?int $expected): void
    {
        $this->task('1', $relation, $embedded);
        $rows = $this->details();
        $this->assertCount(1, $rows);
        $this->assertSame($expected, $rows[0]['lead_id']);
        $this->assertSame('10.11.2026', $rows[0]['complete_till']);
        $this->assertSame('12.11.2026', $rows[0]['completed_at']);
    }

    public function test_keeps_account_user_period_and_overdue_filters(): void
    {
        $this->task('1', [], ['entity_type' => 'leads', 'entity_id' => 501]);
        $otherUser = $this->task('2', [], ['entity_type' => 'leads', 'entity_id' => 502]);
        $otherUser->update(['responsible_user_id' => 202]);
        $outsidePeriod = $this->task('3', [], ['entity_type' => 'leads', 'entity_id' => 503]);
        $outsidePeriod->update(['entity_created_at' => '2026-10-01']);
        $open = $this->task('4', [], ['entity_type' => 'leads', 'entity_id' => 504]);
        $open->update(['raw' => [...$open->raw, 'is_completed' => false]]);
        $onTime = $this->task('5', [], ['entity_type' => 'leads', 'entity_id' => 505]);
        $onTime->update(['raw' => [...$onTime->raw, '_task_statistics' => ['completed_at' => Carbon::parse('2026-11-09', 'UTC')->timestamp]]]);
        $otherAccount = AmoAccount::create(['name' => 'Other', 'base_domain' => 'other.test']);
        $foreign = $this->task('6', [], ['entity_type' => 'leads', 'entity_id' => 506]);
        $foreign->update(['amo_account_id' => $otherAccount->id]);

        $this->assertSame([501], array_column($this->details(), 'lead_id'));
    }

    public function test_bypasses_old_popup_cache_without_resetting_other_reports(): void
    {
        $this->task('1', [], ['entity_type' => 'leads', 'entity_id' => 501]);
        $args = [$this->account, 101, Carbon::parse('2026-11-01'), Carbon::parse('2026-12-04')];
        $popupKey = (new \ReflectionMethod($this->service, 'userOverdueTasksCacheKey'))->invokeArgs($this->service, $args);
        $this->assertStringStartsWith('amo_task_user_overdue_tasks_v2:', $popupKey);
        $oldKey = str_replace('amo_task_user_overdue_tasks_v2:', 'amo_task_user_overdue_tasks:', $popupKey);
        $statisticsKey = (new \ReflectionMethod($this->service, 'statisticsCacheKey'))->invokeArgs($this->service, [$args[0], $args[2], $args[3]]);
        Cache::put($oldKey, [['lead_id' => null]], 600);
        Cache::put($statisticsKey, ['existing statistics'], 600);

        $this->assertSame([501], array_column($this->details(), 'lead_id'));
        $this->assertSame([['lead_id' => null]], Cache::get($oldKey));
        $this->assertSame(['existing statistics'], Cache::get($statisticsKey));
    }

    private function details(): array
    {
        return $this->service->userOverdueTasks($this->account, 101, Carbon::parse('2026-11-01'), Carbon::parse('2026-12-04'));
    }

    private function task(string $id, array $relation, ?array $embedded): CrmEntitySnapshot
    {
        return CrmEntitySnapshot::create([
            'amo_account_id' => $this->account->id,
            'entity_type' => 'tasks',
            'external_id' => $id,
            'name' => 'Synthetic task',
            'responsible_user_id' => 101,
            'entity_created_at' => '2026-11-01 10:00:00',
            'synced_at' => now(),
            'embedded' => $embedded,
            'raw' => [
                'is_completed' => true,
                'complete_till' => Carbon::parse('2026-11-10', 'UTC')->timestamp,
                '_task_statistics' => ['completed_at' => Carbon::parse('2026-11-12', 'UTC')->timestamp],
                ...$relation,
            ],
        ]);
    }
}
