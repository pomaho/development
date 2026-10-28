<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Alerts\TelegramNotifier;
use App\Services\Monitoring\ReportDataFreshness;
use Illuminate\Console\Command;

/**
 * A daily "all reports are current" (or "these aren't") message. Alerts alone make
 * silence ambiguous — it means "nothing wrong" only as long as the checks themselves
 * still run — so this states the status explicitly once a day.
 */
class AmoReportFreshnessDigestCommand extends Command
{
    protected $signature = 'amo:report-freshness-digest';

    protected $description = 'Send a daily Telegram summary of whether client reports are built on current data';

    public function handle(ReportDataFreshness $freshness, TelegramNotifier $notifier): int
    {
        $sources = $freshness->sources();
        $stale = array_filter($sources, fn (array $source): bool => $source['stale']);
        $reports = collect($sources)->pluck('reports')->flatten()->unique()->count();

        if ($stale === []) {
            $message = "✅ Отчёты актуальны\n\n".
                "Проверено отчётов: {$reports}, источников данных: ".count($sources).'. Все обновлялись в допустимые сроки.';
        } else {
            $lines = array_map(fn (array $source): string => sprintf(
                '• %s — %s: обновлялись %s; отчёты: %s',
                $source['account']->base_domain,
                $source['label'],
                $source['fresh_at']?->format('d.m H:i') ?? 'никогда',
                implode(', ', $source['reports']),
            ), $stale);
            $message = "⚠️ Часть отчётов построена на устаревших данных\n\n".implode("\n", $lines);
        }

        $notifier->send($message);
        $this->line($message);

        return self::SUCCESS;
    }
}
