<?php

namespace Tests\Unit;

use App\Models\AmoAccount;
use App\Models\AmoAccountDashboardWidget;
use App\Models\AmoUsersSnapshot;
use App\Models\AmoWebhookEvent;
use App\Models\CrmCustomFieldSnapshot;
use App\Models\CrmEntitySnapshot;
use App\Models\CrmPipelineSnapshot;
use App\Models\DashboardWidget;
use App\Models\LeadSyncSchedule;
use App\Services\Monitoring\ReportDataFreshness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportDataFreshnessTest extends TestCase
{
    use RefreshDatabase;

    public function test_quiet_pipeline_is_fresh_while_its_sync_schedule_keeps_completing(): void
    {
        $account = $this->account();
        $this->install($account, 'manager_topup_dashboard', 'Доплаты', ['pipeline_id' => 10]);
        $this->lead($account, 10, syncedHoursAgo: 40);
        $this->schedule($account, 'leads', 10, finishedHoursAgo: 1);

        $leads = $this->source('leads');

        $this->assertFalse($leads['stale']);
        $this->assertSame(['Доплаты'], $leads['reports']);
    }

    public function test_leads_go_stale_when_neither_data_schedule_nor_webhooks_move(): void
    {
        $account = $this->account();
        $this->install($account, 'manager_topup_dashboard', 'Доплаты', ['pipeline_id' => 10]);
        $this->lead($account, 10, syncedHoursAgo: 40);
        // A schedule for another pipeline doesn't vouch for this one.
        $this->schedule($account, 'leads', 99, finishedHoursAgo: 1);

        $leads = $this->source('leads');

        $this->assertTrue($leads['stale']);
        $this->assertSame(40, (int) round($leads['fresh_at']->diffInHours(now())));
    }

    public function test_webhook_fed_pipeline_found_by_name_is_fresh_while_lead_webhooks_arrive(): void
    {
        $account = $this->account();
        CrmPipelineSnapshot::query()->create(['amo_account_id' => $account->id, 'amo_pipeline_id' => 20, 'name' => 'Менеджеры подбор', 'raw' => [], 'synced_at' => now()]);
        $this->install($account, 'manager_pipeline_dashboard', 'Менеджеры подбор');
        $this->lead($account, 20, syncedHoursAgo: 30);
        AmoWebhookEvent::query()->create([
            'amo_account_id' => $account->id,
            'event_type' => 'leads.update',
            'entity_type' => 'leads',
            'entity_id' => '1',
            'payload' => [],
            'status' => AmoWebhookEvent::STATUS_PROCESSED,
            'received_at' => now()->subMinutes(10),
        ]);

        $leads = $this->source('leads');

        $this->assertFalse($leads['stale']);
        $this->assertSame('Сделки (Менеджеры подбор)', $leads['label']);
    }

    public function test_shared_source_is_reported_once_with_every_report_that_uses_it(): void
    {
        $account = $this->account();
        $this->install($account, 'task_overdue_dashboard_v2', 'Рекрутинг');
        $this->install($account, 'manager_pipeline_dashboard', 'Менеджеры подбор');
        AmoUsersSnapshot::query()->create(['amo_account_id' => $account->id, 'amo_user_id' => 1, 'name' => 'A', 'rights' => [], 'is_admin' => false, 'is_active' => true, 'raw' => [], 'synced_at' => now()->subHours(50)]);

        $users = $this->source('users');

        $this->assertTrue($users['stale']);
        $this->assertSame(['Рекрутинг', 'Менеджеры подбор'], $users['reports']);
    }

    public function test_disabled_reports_and_inactive_accounts_are_not_checked(): void
    {
        $this->install($this->account(), 'manager_topup_dashboard', 'Доплаты', enabled: false);
        $inactive = $this->account();
        $inactive->forceFill(['is_active' => false])->save();
        $this->install($inactive, 'supplier_dashboard', 'Поставщики');

        $this->assertSame([], app(ReportDataFreshness::class)->sources());
    }

    public function test_structure_freshness_comes_from_the_daily_structure_sync(): void
    {
        $account = $this->account();
        $this->install($account, 'supplier_dashboard', 'Поставщики', ['pipeline_id' => 10]);
        CrmCustomFieldSnapshot::query()->create(['amo_account_id' => $account->id, 'entity_type' => 'leads', 'amo_field_id' => 1, 'name' => 'Поле', 'field_type' => 'text', 'raw' => [], 'synced_at' => now()->subHours(2)]);

        $this->assertFalse($this->source('structure')['stale']);
    }

    private function source(string $kind): array
    {
        return collect(app(ReportDataFreshness::class)->sources())->firstWhere('source', $kind);
    }

    private function account(): AmoAccount
    {
        return AmoAccount::query()->create(['name' => 'Client', 'base_domain' => Str::random(8).'.amocrm.ru', 'is_active' => true]);
    }

    private function install(AmoAccount $account, string $code, string $name, ?array $config = null, bool $enabled = true): void
    {
        $widget = DashboardWidget::query()->firstOrCreate(['code' => $code], ['name' => $name, 'component_key' => $code, 'is_enabled' => true]);
        AmoAccountDashboardWidget::query()->create([
            'amo_account_id' => $account->id,
            'dashboard_widget_id' => $widget->id,
            'public_key' => Str::random(32),
            'is_enabled' => $enabled,
            'config' => $config,
        ]);
    }

    private function lead(AmoAccount $account, int $pipelineId, int $syncedHoursAgo): void
    {
        CrmEntitySnapshot::query()->create([
            'amo_account_id' => $account->id,
            'entity_type' => 'leads',
            'external_id' => Str::random(10),
            'pipeline_id' => $pipelineId,
            'raw' => [],
            'synced_at' => now()->subHours($syncedHoursAgo),
        ]);
    }

    private function schedule(AmoAccount $account, string $entityType, ?int $pipelineId, int $finishedHoursAgo): void
    {
        LeadSyncSchedule::query()->create([
            'amo_account_id' => $account->id,
            'entity_type' => $entityType,
            'amo_pipeline_id' => $pipelineId,
            'interval_minutes' => 180,
            'lookback_days' => 2,
            'is_enabled' => true,
        ])->forceFill([
            'last_status' => LeadSyncSchedule::STATUS_COMPLETED,
            'last_finished_at' => now()->subHours($finishedHoursAgo),
        ])->save();
    }
}
