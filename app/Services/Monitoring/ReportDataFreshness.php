<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Models\AmoAccount;
use App\Models\AmoAccountDashboardWidget;
use App\Models\AmoUsersSnapshot;
use App\Models\AmoWebhookEvent;
use App\Models\CrmCustomFieldSnapshot;
use App\Models\CrmEntitySnapshot;
use App\Models\CrmPipelineSnapshot;
use App\Models\LeadSyncSchedule;
use Illuminate\Support\Carbon;

/**
 * Which data each client report is built from, and whether that data is still being
 * kept up to date. Checked against the data and its delivery channels themselves —
 * not against whether sync jobs "completed", which stayed green through both the
 * 2026-09-16..10-25 lead-status-events outage and a month of unsynced amoCRM users.
 */
class ReportDataFreshness
{
    /**
     * Report (widget code) => data sources it reads. "leads" uses the installation's
     * configured pipeline_id (none = every pipeline); "leads@<name>" a pipeline by name.
     */
    private const REPORT_SOURCES = [
        'task_overdue_dashboard' => ['leads', 'tasks', 'users', 'structure'],
        'task_overdue_dashboard_v2' => ['leads', 'tasks', 'lead_status_events', 'users', 'structure'],
        'task_overdue_dashboard_v2_dev' => ['leads', 'tasks', 'lead_status_events', 'users', 'structure'],
        'manager_pipeline_dashboard' => ['leads@Менеджеры подбор', 'lead_status_events', 'users', 'structure'],
        'manager_topup_dashboard' => ['leads', 'structure'],
        'product_group_dashboard' => ['leads', 'structure'],
        'supplier_dashboard' => ['leads', 'structure'],
        'budget_segment_dashboard' => ['leads', 'structure'],
        'designer_category_dashboard' => ['leads', 'contacts', 'structure'],
        // eurohome_client_dashboard reads no data of its own — it only embeds the
        // reports above on one page, so their sources already cover it.
    ];

    /** How long each kind of source may go without confirmed updates. */
    private const MAX_AGE_HOURS = [
        'leads' => 6,
        'tasks' => 3,
        'lead_status_events' => 3,
        'contacts' => 12,
        'users' => 30,
        'structure' => 30,
    ];

    /**
     * Every data source used by an enabled report of an active account, with when it
     * was last confirmed fresh. One entry per (account, source), listing the reports
     * that depend on it.
     *
     * @return list<array{account: AmoAccount, source: string, label: string, fresh_at: ?Carbon, max_age_hours: int, stale: bool, reports: list<string>}>
     */
    public function sources(): array
    {
        $installations = AmoAccountDashboardWidget::query()
            ->with(['account', 'widget'])
            ->where('is_enabled', true)
            ->whereHas('account', fn ($accounts) => $accounts->active())
            ->get()
            ->filter(fn (AmoAccountDashboardWidget $installation): bool => isset(self::REPORT_SOURCES[$installation->widget?->code]));

        $sources = [];

        foreach ($installations as $installation) {
            foreach (self::REPORT_SOURCES[$installation->widget->code] as $spec) {
                [$kind, $pipelineName] = array_pad(explode('@', $spec, 2), 2, null);
                $pipelineIds = $kind === 'leads' ? $this->pipelineIds($installation, $pipelineName) : null;
                $key = $installation->amo_account_id.':'.$kind.':'.($pipelineIds === null ? 'all' : implode(',', $pipelineIds));

                $sources[$key] ??= [
                    'account' => $installation->account,
                    'kind' => $kind,
                    'pipeline_ids' => $pipelineIds,
                    'reports' => [],
                ];
                $sources[$key]['reports'][] = $installation->widget->name;
            }
        }

        return array_values(array_map(function (array $source): array {
            $freshAt = $this->freshAt($source['account'], $source['kind'], $source['pipeline_ids']);
            $maxAgeHours = self::MAX_AGE_HOURS[$source['kind']];

            return [
                'account' => $source['account'],
                'source' => $source['kind'],
                'label' => $this->label($source['account'], $source['kind'], $source['pipeline_ids']),
                'fresh_at' => $freshAt,
                'max_age_hours' => $maxAgeHours,
                'stale' => $freshAt === null || $freshAt->lt(now()->subHours($maxAgeHours)),
                'reports' => array_values(array_unique($source['reports'])),
            ];
        }, $sources));
    }

    /**
     * @return list<int>|null null means every pipeline of the account
     */
    private function pipelineIds(AmoAccountDashboardWidget $installation, ?string $pipelineName): ?array
    {
        if ($pipelineName !== null) {
            return CrmPipelineSnapshot::query()
                ->where('amo_account_id', $installation->amo_account_id)
                ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($pipelineName).'%'])
                ->pluck('amo_pipeline_id')
                ->map(fn ($pipelineId): int => (int) $pipelineId)
                ->all();
        }

        $configured = (int) data_get($installation->config, 'pipeline_id', 0);

        return $configured > 0 ? [$configured] : null;
    }

    /**
     * The latest moment the source is known to have been up to date: its newest synced
     * row, or the latest proof its delivery channel worked (a completed sync schedule
     * covering it, or webhooks for that entity type still arriving) — so a quiet
     * weekend with nothing new to sync doesn't read as stale.
     */
    private function freshAt(AmoAccount $account, string $kind, ?array $pipelineIds): ?Carbon
    {
        $candidates = match ($kind) {
            'leads' => [
                $this->latestSynced($account, 'leads', $pipelineIds),
                $this->latestCompletedSchedule($account, LeadSyncSchedule::ENTITY_TYPE_LEADS, $pipelineIds),
                $this->latestWebhook($account, 'leads'),
            ],
            'contacts' => [
                $this->latestSynced($account, 'contacts'),
                $this->latestCompletedSchedule($account, LeadSyncSchedule::ENTITY_TYPE_CONTACTS),
                $this->latestWebhook($account, 'contacts'),
            ],
            // Tasks and lead status events come from the same incremental sync, whose
            // watermark only advances on success and never past the sync's start.
            'tasks', 'lead_status_events' => [$account->taskStatisticsLastSuccessfulSyncAt()],
            'users' => [$this->parse(AmoUsersSnapshot::query()->where('amo_account_id', $account->id)->max('synced_at'))],
            'structure' => [$this->parse(CrmCustomFieldSnapshot::query()->where('amo_account_id', $account->id)->max('synced_at'))],
        };

        return collect($candidates)->filter()->sortDesc()->first();
    }

    private function latestSynced(AmoAccount $account, string $entityType, ?array $pipelineIds = null): ?Carbon
    {
        return $this->parse(CrmEntitySnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', $entityType)
            ->when($pipelineIds !== null, fn ($query) => $query->whereIn('pipeline_id', $pipelineIds))
            ->max('synced_at'));
    }

    private function latestCompletedSchedule(AmoAccount $account, string $entityType, ?array $pipelineIds = null): ?Carbon
    {
        return $this->parse(LeadSyncSchedule::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', $entityType)
            ->where('is_enabled', true)
            ->where('last_status', LeadSyncSchedule::STATUS_COMPLETED)
            // A schedule without a pipeline covers all of them; one for a specific pipeline
            // only vouches for a report that reads exactly that pipeline.
            ->where(fn ($query) => $query
                ->whereNull('amo_pipeline_id')
                ->when($pipelineIds !== null, fn ($query) => $query->orWhereIn('amo_pipeline_id', $pipelineIds)))
            ->max('last_finished_at'));
    }

    private function latestWebhook(AmoAccount $account, string $entityType): ?Carbon
    {
        return $this->parse(AmoWebhookEvent::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', $entityType)
            ->max('received_at'));
    }

    private function parse(mixed $value): ?Carbon
    {
        return $value ? Carbon::parse($value) : null;
    }

    private function label(AmoAccount $account, string $kind, ?array $pipelineIds): string
    {
        return match ($kind) {
            'leads' => $pipelineIds === null
                ? 'Сделки (все воронки)'
                : 'Сделки ('.CrmPipelineSnapshot::query()
                    ->where('amo_account_id', $account->id)
                    ->whereIn('amo_pipeline_id', $pipelineIds)
                    ->pluck('name')
                    ->unique()
                    ->implode(', ').')',
            'tasks' => 'Задачи',
            'lead_status_events' => 'События смены этапа сделок',
            'contacts' => 'Контакты',
            'users' => 'Сотрудники amoCRM',
            'structure' => 'Структура CRM (поля, воронки)',
        };
    }
}
