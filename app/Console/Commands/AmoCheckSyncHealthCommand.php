<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AmoAccount;
use App\Models\CrmEntitySnapshot;
use App\Models\LeadSyncSchedule;
use App\Models\TaskStatisticsSyncRun;
use App\Services\Alerts\TelegramNotifier;
use App\Services\Amo\Webhooks\AmoWebhooksRegistrationService;
use App\Services\Monitoring\ReportDataFreshness;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class AmoCheckSyncHealthCommand extends Command
{
    protected $signature = 'amo:check-sync-health';

    protected $description = 'Alert when sync schedules are failing or have gone quiet for longer than expected.';

    public function handle(TelegramNotifier $notifier, AmoWebhooksRegistrationService $webhooksService, ReportDataFreshness $freshness): int
    {
        $this->reportFailedRuns($notifier);
        $this->reportStaleSchedules($notifier);
        $this->reportFutureSyncWatermarks($notifier);
        $this->reportMissingLeadStatusEvents($notifier);
        $this->reportStaleReportData($notifier, $freshness);
        $this->reportDisabledWebhooks($notifier, $webhooksService);

        return self::SUCCESS;
    }

    private function reportFailedRuns(TelegramNotifier $notifier): void
    {
        $runs = TaskStatisticsSyncRun::query()
            ->with('amoAccount')
            ->where('status', TaskStatisticsSyncRun::STATUS_FAILED)
            ->where('created_at', '>=', now()->subMinutes(30))
            ->get();

        foreach ($runs as $run) {
            $domain = $run->amoAccount?->base_domain ?? "id {$run->amo_account_id}";

            $notifier->sendThrottled(
                "sync_run_failed:{$run->amo_account_id}:".mb_substr((string) $run->error_message, 0, 200),
                "🔴 Синхронизация задач упала\n\n".
                "Аккаунт: {$domain}\n".
                "Run #{$run->id}\n".
                'Ошибка: '.mb_substr((string) $run->error_message, 0, 500),
                minutes: 120,
            );
        }
    }

    private function reportStaleSchedules(TelegramNotifier $notifier): void
    {
        $multiplier = (int) config('alerts.stale_schedule_multiplier', 3);

        $schedules = LeadSyncSchedule::query()
            ->with('account')
            ->where('is_enabled', true)
            ->whereHas('account', fn ($accounts) => $accounts->active())
            ->get();

        foreach ($schedules as $schedule) {
            // For tasks/events, last_finished_at reflects when the async job was
            // *dispatched*, not when it actually completed — use the account's
            // tracked successful-sync cursor instead, which only advances on
            // genuine success (see SyncAmoTaskStatisticsJob::handle()).
            $lastFinished = in_array($schedule->entity_type, [LeadSyncSchedule::ENTITY_TYPE_TASKS, LeadSyncSchedule::ENTITY_TYPE_EVENTS], true)
                ? $schedule->account?->taskStatisticsLastSuccessfulSyncAt()
                : $schedule->last_finished_at;

            $expectedEvery = max(1, $schedule->interval_minutes);
            $overdueThreshold = Carbon::now()->subMinutes($expectedEvery * $multiplier);

            if ($lastFinished !== null && $lastFinished->greaterThan($overdueThreshold)) {
                continue;
            }

            $domain = $schedule->account?->base_domain ?? "id {$schedule->amo_account_id}";
            $sinceText = $lastFinished?->diffForHumans() ?? 'ни разу не запускалось';

            $notifier->sendThrottled(
                "schedule_stale:{$schedule->id}",
                "⚠️ Синхронизация зависла\n\n".
                "Аккаунт: {$domain}\n".
                "Тип: {$schedule->entity_type} (schedule #{$schedule->id})\n".
                "Ожидаемый интервал: {$expectedEvery} мин\n".
                "Последний успешный запуск: {$sinceText}",
                minutes: 360,
            );
        }
    }

    /**
     * The incremental task/event sync resumes from this watermark, so one in the future
     * makes every run query a window nothing has happened in yet while still reporting
     * success — how lead-status events went missing 2026-09-16..2026-10-25.
     */
    private function reportFutureSyncWatermarks(TelegramNotifier $notifier): void
    {
        foreach (AmoAccount::query()->active()->get() as $account) {
            $watermark = $account->taskStatisticsLastSuccessfulSyncAt();

            if ($watermark === null || $watermark->lte(now()->addMinutes(5))) {
                continue;
            }

            $domain = $account->base_domain ?? "id {$account->id}";
            $notifier->sendThrottled(
                "sync_watermark_future:{$account->id}",
                "🔴 Курсор синхронизации задач/событий в будущем\n\n".
                "Аккаунт: {$domain}\n".
                "Курсор: {$watermark->toDateTimeString()}\n".
                'Инкрементальная синхронизация ничего не загружает, хотя запуски числятся успешными.',
                minutes: 360,
            );
        }
    }

    /**
     * Data-level check, independent of any run/schedule bookkeeping: if leads are being
     * actively updated but almost no lead_status_changed events arrive, the events sync is
     * silently broken. On healthy days there are ~0.7-2 such events per updated lead; during
     * the 2026-09-16..2026-10-25 outage it was under 0.1 while every other check stayed green.
     * The window ends 2h ago so the hourly sync has had time to catch up.
     */
    private function reportMissingLeadStatusEvents(TelegramNotifier $notifier): void
    {
        $minUpdatedLeads = 30;
        $minEventsPerUpdatedLead = 0.2;
        $to = now()->subHours(2);
        $from = $to->copy()->subDay();

        $accounts = AmoAccount::query()
            ->active()
            ->whereIn('id', LeadSyncSchedule::query()
                ->where('is_enabled', true)
                ->whereIn('entity_type', [LeadSyncSchedule::ENTITY_TYPE_TASKS, LeadSyncSchedule::ENTITY_TYPE_EVENTS])
                ->select('amo_account_id'))
            ->get();

        foreach ($accounts as $account) {
            $updatedLeads = CrmEntitySnapshot::query()
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->whereBetween('entity_updated_at', [$from, $to])
                ->count();

            if ($updatedLeads < $minUpdatedLeads) {
                continue;
            }

            $events = CrmEntitySnapshot::query()
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'events')
                ->where('event_type', 'lead_status_changed')
                ->whereBetween('entity_created_at', [$from, $to])
                ->count();

            if ($events >= $updatedLeads * $minEventsPerUpdatedLead) {
                continue;
            }

            $domain = $account->base_domain ?? "id {$account->id}";
            $notifier->sendThrottled(
                "lead_status_events_missing:{$account->id}",
                "🔴 Не приходят события смены этапа сделок\n\n".
                "Аккаунт: {$domain}\n".
                "За сутки до {$to->toDateTimeString()}: обновлено сделок {$updatedLeads}, событий смены этапа {$events}.\n".
                'Воронки по этапам и отчёты по менеджерам будут занижены.',
                minutes: 360,
            );
        }
    }

    /**
     * One alert per stale data source, naming the reports it makes outdated — so the
     * question "can this report be trusted right now" is answered by the data itself.
     */
    private function reportStaleReportData(TelegramNotifier $notifier, ReportDataFreshness $freshness): void
    {
        foreach ($freshness->sources() as $source) {
            if (! $source['stale']) {
                continue;
            }

            $domain = $source['account']->base_domain ?? "id {$source['account']->id}";
            $since = $source['fresh_at']?->format('d.m.Y H:i') ?? 'никогда';

            $notifier->sendThrottled(
                "report_data_stale:{$source['account']->id}:{$source['label']}",
                "🟠 Данные для отчётов устарели\n\n".
                "Аккаунт: {$domain}\n".
                "Данные: {$source['label']}\n".
                "Последнее подтверждённое обновление: {$since} (допустимо до {$source['max_age_hours']} ч)\n".
                'Отчёты: '.implode(', ', $source['reports']),
                minutes: 360,
            );
        }
    }

    /**
     * amoCRM auto-disables a webhook subscription after enough consecutive
     * delivery failures — and this happened silently for weeks before it was
     * noticed (2026-07-01..2026-08-10 for anyservice), since a disabled
     * webhook just goes quiet rather than erroring anywhere visible. Poll
     * amoCRM's own webhook list so this gets caught the same day instead.
     */
    private function reportDisabledWebhooks(TelegramNotifier $notifier, AmoWebhooksRegistrationService $webhooksService): void
    {
        $accounts = AmoAccount::query()->active()->whereNotNull('webhook_key')->get();

        foreach ($accounts as $account) {
            try {
                $hooks = $webhooksService->list($account);
            } catch (Throwable $exception) {
                Log::warning('Failed to check webhook status.', [
                    'amo_account_id' => $account->id,
                    'exception' => $exception,
                ]);

                continue;
            }

            $ours = collect($hooks)->first(
                fn (array $hook): bool => str_contains((string) ($hook['destination'] ?? ''), $account->webhook_key)
            );

            $domain = $account->base_domain ?? "id {$account->id}";

            if ($ours === null) {
                $notifier->sendThrottled(
                    "webhook_missing:{$account->id}",
                    "🔴 Вебхук не найден в amoCRM\n\n".
                    "Аккаунт: {$domain}\n".
                    'Подписка отсутствует — данные обновляются только по расписанию, без реального времени.',
                    minutes: 360,
                );

                continue;
            }

            if ($ours['disabled'] ?? false) {
                try {
                    $webhooksService->unsubscribe($account, $ours['destination']);
                    $webhooksService->register($account, $ours['destination'], $ours['settings'] ?? []);

                    $notifier->sendThrottled(
                        "webhook_disabled:{$account->id}",
                        "🔄 Вебхук был отключён в amoCRM — автоматически переподключил\n\n".
                        "Аккаунт: {$domain}\n".
                        'amoCRM отключает подписку после серии сбоев доставки. Если это повторяется часто — стоит разобраться в причине сбоев доставки на нашей стороне.',
                        minutes: 360,
                    );
                } catch (Throwable $exception) {
                    Log::error('Failed to auto-reconnect a disabled webhook.', [
                        'amo_account_id' => $account->id,
                        'exception' => $exception,
                    ]);

                    $notifier->sendThrottled(
                        "webhook_reconnect_failed:{$account->id}",
                        "🔴 Вебхук отключён в amoCRM, автопереподключение не удалось\n\n".
                        "Аккаунт: {$domain}\n".
                        'Переподключить вручную: раздел вебхуков в настройках интеграции amoCRM.',
                        minutes: 360,
                    );
                }
            }
        }
    }
}
