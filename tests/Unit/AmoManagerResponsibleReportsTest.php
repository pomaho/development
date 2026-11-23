<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\AmoAccount;
use App\Models\AmoUsersSnapshot;
use App\Models\CrmEntitySnapshot;
use App\Models\CrmPipelineStatusSnapshot;
use App\Services\Amo\Analytics\Clients\Eurohome\AmoManagerTopupService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AmoManagerResponsibleReportsTest extends TestCase
{
    private AmoAccount $account;
    private AmoManagerTopupService $service;
    private array $config = ['pipeline_id' => 10904262, 'manager_field_id' => 845835];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->travelTo(Carbon::parse('2026-11-23 12:00:00', 'Europe/Moscow'));

        // These reports only need account/user/CRM tables; later event/task indexes use MySQL-only SQL.
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_04_29_000000_create_amo_accounts_table.php',
            '2026_04_29_000002_create_amo_snapshots_tables.php',
            '2026_05_05_000000_create_crm_audit_snapshots_tables.php',
            '2026_06_13_000000_create_amo_webhook_events_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        $this->account = AmoAccount::query()->create(['name' => 'Eurohome', 'base_domain' => 'eurohome.test']);
        $this->createUser(101, 'Иванова Анна');
        $this->createUser(102, 'Петров Борис');
        $this->service = new AmoManagerTopupService();
    }

    public function test_both_reports_and_details_use_responsible_instead_of_custom_manager(): void
    {
        $this->createLead('1');

        $topup = $this->service->breakdown($this->account, now()->startOfMonth(), now(), $this->config);
        $prepayment = $this->service->prepaymentBreakdown($this->account, now()->startOfMonth(), now(), $this->config);

        $this->assertSame('Иванова Анна', $topup['managers'][0]['name']);
        $this->assertEquals(80000, $topup['summary']['topupTotal']);
        $this->assertSame('Иванова Анна', $prepayment['managers'][0]['name']);
        $this->assertEquals(20000, $prepayment['summary']['prepaymentTotal']);

        foreach (['leads', 'prepaymentLeads'] as $method) {
            $details = $this->service->$method($this->account, now()->startOfMonth(), now(), $this->config, 'Иванова Анна');
            $this->assertSame(1, $details['total']);
            $this->assertSame('Иванова Анна', $details['leads'][0]['manager']);
            $this->assertSame(0, $this->service->$method($this->account, now()->startOfMonth(), now(), $this->config, 'Поле сделки')['total']);
        }
    }

    public function test_empty_custom_manager_does_not_exclude_deals(): void
    {
        $this->createLead('1', customManager: null);

        foreach (['breakdown', 'prepaymentBreakdown'] as $method) {
            $result = $this->service->$method($this->account, now()->startOfMonth(), now(), $this->config);
            $this->assertSame(1, $result['summary']['dealCount']);
            $this->assertSame('Иванова Анна', $result['managers'][0]['name']);
        }
        foreach (['leads', 'prepaymentLeads'] as $method) {
            $this->assertSame(1, $this->service->$method($this->account, now()->startOfMonth(), now(), $this->config)['total']);
        }
    }

    public function test_responsible_groups_and_filtered_details_have_matching_totals(): void
    {
        $this->createLead('1', customManager: 'Первое поле');
        $this->createLead('2', customManager: 'Другое поле', price: 200000, prepayment: 50000);
        $this->createLead('3', responsibleId: 102, customManager: 'Первое поле');

        $topup = $this->service->breakdown($this->account, now()->startOfMonth(), now(), $this->config);
        $prepayment = $this->service->prepaymentBreakdown($this->account, now()->startOfMonth(), now(), $this->config);
        $this->assertSame(2, $topup['summary']['managerCount']);
        $this->assertSame(2, $prepayment['summary']['managerCount']);

        foreach ($topup['managers'] as $manager) {
            $details = $this->service->leads($this->account, now()->startOfMonth(), now(), $this->config, $manager['name']);
            $this->assertSame($manager['dealCount'], $details['total']);
            $this->assertEquals($manager['topupTotal'], array_sum(array_column($details['leads'], 'topup')));
        }
        foreach ($prepayment['managers'] as $manager) {
            $details = $this->service->prepaymentLeads($this->account, now()->startOfMonth(), now(), $this->config, $manager['name']);
            $this->assertSame($manager['dealCount'], $details['total']);
            $this->assertEquals($manager['prepaymentTotal'], array_sum(array_column($details['leads'], 'prepayment')));
        }

        $filtered = $this->service->breakdown($this->account, now()->startOfMonth(), now(), $this->config, ['Иванова Анна']);
        $this->assertSame(2, $filtered['summary']['dealCount']);
        $this->assertEquals(230000, $filtered['summary']['topupTotal']);
        $this->assertEqualsCanonicalizing(['Иванова Анна', 'Петров Борис'], $filtered['allManagerNames']);
    }

    public function test_missing_user_name_keeps_responsible_id_and_does_not_use_another_account(): void
    {
        $other = AmoAccount::query()->create(['name' => 'Other', 'base_domain' => 'other.test']);
        $this->createUser(999, 'Чужой пользователь', account: $other);
        $this->createLead('1', responsibleId: 999);

        foreach (['breakdown', 'prepaymentBreakdown'] as $method) {
            $result = $this->service->$method($this->account, now()->startOfMonth(), now(), $this->config);
            $this->assertSame('Пользователь #999', $result['managers'][0]['name']);
        }
        foreach (['leads', 'prepaymentLeads'] as $method) {
            $this->assertSame(1, $this->service->$method($this->account, now()->startOfMonth(), now(), $this->config, 'Пользователь #999')['total']);
        }
    }

    public function test_inactive_responsible_and_unassigned_deals_are_not_lost(): void
    {
        $this->account->usersSnapshots()->where('amo_user_id', 101)->update(['is_active' => false]);
        $this->createLead('1');
        $this->createLead('2', responsibleId: null);

        foreach (['breakdown', 'prepaymentBreakdown'] as $method) {
            $result = $this->service->$method($this->account, now()->startOfMonth(), now(), $this->config);
            $this->assertSame(2, $result['summary']['dealCount']);
            $this->assertEqualsCanonicalizing(['Иванова Анна', 'Без ответственного'], array_column($result['managers'], 'name'));
        }
    }

    public function test_legacy_cached_groups_are_not_reused(): void
    {
        $this->createLead('1');
        $suffix = implode(':', [$this->account->id, now()->startOfMonth()->toDateString(), now()->toDateString(), 10904262]);
        Cache::put('amo_manager_topup_breakdown:'.$suffix.'::UTC', ['summary' => ['dealCount' => 999]], 600);
        Cache::put('amo_manager_prepayment_breakdown:'.$suffix.':UTC', ['summary' => ['dealCount' => 999]], 600);

        foreach (['breakdown', 'prepaymentBreakdown'] as $method) {
            $result = $this->service->$method($this->account, now()->startOfMonth(), now(), $this->config);
            $this->assertSame(1, $result['summary']['dealCount']);
            $this->assertSame('Иванова Анна', $result['managers'][0]['name']);
        }
    }

    public function test_payment_dates_formula_and_status_exclusions_are_preserved(): void
    {
        $this->createLead('topup', prepaymentDate: now()->subMonth());
        $this->createLead('prepayment', topupDate: now()->subMonth());
        foreach ([142 => 'Успешно реализовано', 143 => 'Закрыто и не реализовано', 777 => 'Отложено / Заморожено'] as $statusId => $name) {
            CrmPipelineStatusSnapshot::query()->create([
                'amo_account_id' => $this->account->id, 'amo_pipeline_id' => 10904262,
                'amo_status_id' => $statusId, 'name' => $name, 'raw' => [], 'synced_at' => now(),
            ]);
            $this->createLead((string) $statusId)->update(['status_id' => $statusId]);
        }

        $topup = $this->service->breakdown($this->account, now()->startOfMonth(), now(), $this->config);
        $prepayment = $this->service->prepaymentBreakdown($this->account, now()->startOfMonth(), now(), $this->config);
        $this->assertSame(1, $topup['summary']['dealCount']);
        $this->assertEquals(80000, $topup['summary']['topupTotal']);
        $this->assertSame(1, $prepayment['summary']['dealCount']);
        $this->assertEquals(20000, $prepayment['summary']['prepaymentTotal']);
        $this->assertSame('topup', $this->service->leads($this->account, now()->startOfMonth(), now(), $this->config)['leads'][0]['id']);
        $this->assertSame('prepayment', $this->service->prepaymentLeads($this->account, now()->startOfMonth(), now(), $this->config)['leads'][0]['id']);
    }

    private function createUser(int $id, string $name, ?AmoAccount $account = null): void
    {
        AmoUsersSnapshot::query()->create([
            'amo_account_id' => ($account ?? $this->account)->id, 'amo_user_id' => $id, 'name' => $name,
            'rights' => [], 'raw' => [], 'synced_at' => now(),
        ]);
    }

    private function createLead(
        string $id,
        ?int $responsibleId = 101,
        ?string $customManager = 'Поле сделки',
        float $price = 100000,
        float $prepayment = 20000,
        ?Carbon $topupDate = null,
        ?Carbon $prepaymentDate = null,
    ): CrmEntitySnapshot {
        $fields = [
            ['field_id' => 845975, 'values' => [['value' => (string) $prepayment]]],
            ['field_id' => 845843, 'values' => [['value' => (string) ($topupDate ?? now())->timestamp]]],
            ['field_id' => 845841, 'values' => [['value' => (string) ($prepaymentDate ?? now())->timestamp]]],
        ];
        if ($customManager !== null) {
            $fields[] = ['field_id' => 845835, 'values' => [['value' => $customManager]]];
        }

        return CrmEntitySnapshot::query()->create([
            'amo_account_id' => $this->account->id, 'entity_type' => 'leads', 'external_id' => $id,
            'name' => 'Lead '.$id, 'pipeline_id' => 10904262, 'status_id' => 100,
            'responsible_user_id' => $responsibleId, 'entity_created_at' => now(),
            'custom_fields_values' => $fields, 'raw' => ['price' => $price], 'synced_at' => now(),
        ]);
    }
}
