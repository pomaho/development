<?php

namespace Tests\Unit;

use App\Models\AmoAccount;
use App\Models\AmoAccountDashboardWidget;
use App\Models\CrmCustomFieldSnapshot;
use App\Models\DashboardWidget;
use App\Services\Alerts\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AmoReportFreshnessDigestCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_reports_built_on_stale_data(): void
    {
        $account = $this->accountWithReport();

        $message = $this->digest();

        $this->assertStringContainsString('устаревших данных', $message);
        $this->assertStringContainsString("{$account->base_domain} — Сделки", $message);
        $this->assertStringContainsString('Поставщики', $message);
    }

    public function test_says_everything_is_current_when_it_is(): void
    {
        $account = $this->accountWithReport();
        // Leads of the report's pipeline and the CRM structure were both synced just now.
        \App\Models\CrmEntitySnapshot::query()->create(['amo_account_id' => $account->id, 'entity_type' => 'leads', 'external_id' => '1', 'pipeline_id' => 10, 'raw' => [], 'synced_at' => now()]);
        CrmCustomFieldSnapshot::query()->create(['amo_account_id' => $account->id, 'entity_type' => 'leads', 'amo_field_id' => 1, 'name' => 'Поле', 'field_type' => 'text', 'raw' => [], 'synced_at' => now()]);

        $this->assertStringContainsString('✅ Отчёты актуальны', $this->digest());
    }

    private function digest(): string
    {
        $sent = [];
        $notifier = Mockery::mock(TelegramNotifier::class);
        $notifier->shouldReceive('send')->once()->andReturnUsing(function (string $message) use (&$sent): bool {
            $sent[] = $message;

            return true;
        });
        $this->app->instance(TelegramNotifier::class, $notifier);

        $this->artisan('amo:report-freshness-digest')->assertSuccessful();

        return $sent[0];
    }

    private function accountWithReport(): AmoAccount
    {
        $account = AmoAccount::query()->create(['name' => 'Client', 'base_domain' => 'client.amocrm.ru', 'is_active' => true]);
        $widget = DashboardWidget::query()->create(['code' => 'supplier_dashboard', 'name' => 'Поставщики', 'component_key' => 'x', 'is_enabled' => true]);
        AmoAccountDashboardWidget::query()->create(['amo_account_id' => $account->id, 'dashboard_widget_id' => $widget->id, 'public_key' => 'key-1', 'is_enabled' => true, 'config' => ['pipeline_id' => 10]]);

        return $account;
    }
}
