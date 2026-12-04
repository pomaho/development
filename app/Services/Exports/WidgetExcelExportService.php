<?php

declare(strict_types=1);

namespace App\Services\Exports;

use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WidgetExcelExportService
{
    private const HEADER_BG = 'FF1E293B';
    private const HEADER_FG = 'FFFFFFFF';
    private const TOTAL_BG  = 'FFE2E8F0';
    private const ALT_BG    = 'FFF8FAFC';

    /**
     * @param array<int, array{title: string, columns: array<string, string>, rows: array, totals?: bool}> $flatReports
     *   Additional simple (flat, non-nested) reports to append as sheets, e.g.:
     *   ['title' => 'Кабинеты Авито', 'columns' => ['name' => 'Кабинет', 'total_count' => 'Лидов'], 'rows' => [...], 'totals' => true]
     *   Each entry becomes one sheet with no code changes needed in this service —
     *   register a new flat report by adding an entry to this array at the call site.
     */
    public function export(
        string $filename,
        array $recruiterLeads,
        array $managerLeads,
        array $breakdown,
        array $projectCityVacancy,
        array $taskStatistics,
        array $flatReports = [],
    ): StreamedResponse {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        $this->recruiterLeadsSheet($spreadsheet, $recruiterLeads);
        $this->managerLeadsSheet($spreadsheet, $managerLeads);
        $this->managerProjectCityVacancySheet($spreadsheet, $managerLeads);
        $this->sourceBreakdownSheet($spreadsheet, $breakdown);
        $this->teamCitySheet($spreadsheet, $breakdown);
        $this->projectCityVacancySheet($spreadsheet, $projectCityVacancy);
        $this->taskStatisticsSheet($spreadsheet, $taskStatistics);

        foreach ($flatReports as $report) {
            $this->flatReportSheet($spreadsheet, $report);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Build the selected tab from the exact API responses already displayed by the browser. */
    public function exportTab(string $filename, string $tab, array $data): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);
        // Submitted text stays text, including strings beginning with '='; JSON numbers stay numeric.
        $spreadsheet->setValueBinder((new \PhpOffice\PhpSpreadsheet\Cell\StringValueBinder())
            ->setNumericConversion(false)->setNullConversion(false)->setBooleanConversion(false));

        switch ($tab) {
            case 'recruiters':
                $leads = $data['recruiterLeads'];
                $leads['total_leads_count'] = $leads['assigned_leads_count'];
                $this->recruiterLeadsSheet($spreadsheet, $leads);
                $this->flatReportSheet($spreadsheet, [
                    'title' => 'Встал в график',
                    'columns' => ['name' => 'Рекрутер', 'schedule_count' => 'Встал в график'],
                    'rows' => $data['recruiterSchedule']['recruiters'],
                    'totals' => true,
                ]);
                $teams = [];
                $cities = [];
                $breakdown = $data['recruiterTeamCityBreakdown'];
                foreach ($breakdown['recruiters'] as $recruiter) {
                    foreach ($recruiter['teams'] as $team) {
                        $teams[$team['name']] = ($teams[$team['name']] ?? 0) + $team['total_leads_count'];
                        foreach ($team['cities'] as $city) {
                            $cities[$city['name']] = ($cities[$city['name']] ?? 0) + $city['leads_count'];
                        }
                    }
                }
                arsort($teams);
                arsort($cities);
                $rows = fn (array $counts): array => array_map(fn ($name, $count) => ['name' => (string) $name, 'count' => $count], array_keys($counts), array_values($counts));
                $teamRows = $rows($teams);
                if ($breakdown['without_team_count'] > 0) {
                    $teamRows[] = ['name' => '—', 'count' => $breakdown['without_team_count']];
                }
                foreach (['По командам' => $teamRows, 'По городам' => $rows($cities)] as $title => $reportRows) {
                    $this->flatReportSheet($spreadsheet, [
                        'title' => $title,
                        'columns' => ['name' => $title === 'По командам' ? 'Команда' : 'Город', 'count' => 'Передано менеджерам'],
                        'rows' => $reportRows,
                        'totals' => true,
                    ]);
                }
                $this->sourceBreakdownSheet($spreadsheet, $breakdown);
                $this->teamCitySheet($spreadsheet, $breakdown);
                break;
            case 'managers':
                $this->managerLeadsSheet($spreadsheet, $data['managerLeads']);
                $this->managerProjectCityVacancySheet($spreadsheet, $data['managerLeads']);
                break;
            case 'tasks':
                $this->taskStatisticsSheet($spreadsheet, $data['taskStatistics']);
                break;
            case 'projects':
                $this->projectCityVacancySheet($spreadsheet, $data['projectCityVacancy']);
                $this->flatReportSheet($spreadsheet, [
                    'title' => 'Вышедшие в смену',
                    'columns' => ['name' => 'Сделка', 'shift_date' => 'Дата смены', 'city' => 'Город', 'team' => 'Команда', 'manager' => 'Менеджер', 'recruiter' => 'Рекрутер'],
                    'rows' => $data['shiftDateLeads']['leads'],
                ]);
                break;
            case 'sources':
                $this->flatReportSheet($spreadsheet, [
                    'title' => 'Кабинеты Авито',
                    'columns' => ['name' => 'Кабинет Авито', 'total_count' => 'Лидов', 'success_count' => 'Встал в график'],
                    'rows' => $data['avitoCabinetBreakdown']['cabinets'],
                    'totals' => true,
                ]);
                $this->flatReportSheet($spreadsheet, [
                    'title' => 'Воронка Массовый подбор',
                    'columns' => ['name' => 'Этап', 'count' => 'Сделок побывало', 'percent' => 'Доля от всех сделок, %', 'exit_not_realized_count' => 'Ушло в "Закрыто и не реализовано"', 'exit_not_realized_percent' => 'Доля от всех сделок, %'],
                    'rows' => $data['massRecruitmentFunnel']['rows'],
                ]);
                foreach (self::lossReasonSheets($data['massRecruitmentLossReasons'], 'Причины отказа Массовый подбор') as $report) {
                    $this->flatReportSheet($spreadsheet, $report);
                }
                break;
        }
        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet): void {
            try {
                (new Xlsx($spreadsheet))->save('php://output');
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function recruiterLeadsSheet(Spreadsheet $spreadsheet, array $data): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Рекрутеры');

        $headers = ['Рекрутер', 'Назначено лидов', 'Передано менеджеру', 'План', '% выполнения плана'];
        $this->writeHeader($sheet, $headers, 1);

        $row = 2;
        foreach ($data['recruiters'] ?? [] as $recruiter) {
            $sheet->setCellValue("A{$row}", $recruiter['name']);
            $sheet->setCellValue("B{$row}", $recruiter['leads_count']);
            $sheet->setCellValue("C{$row}", $recruiter['transferred_to_manager_count']);
            $sheet->setCellValue("D{$row}", $recruiter['plan_total']);
            $sheet->setCellValue("E{$row}", $recruiter['plan_completion_percent']);
            if ($row % 2 === 0) {
                $this->fillRow($sheet, $row, count($headers), self::ALT_BG);
            }
            $row++;
        }

        // Plan totals are safe to sum (a count), but plan_completion_percent is a rate —
        // summing rates across rows produces a meaningless number, not a blended rate.
        $this->writeTotalRow($sheet, $row, [
            'Итого',
            $data['total_leads_count'] ?? 0,
            $data['transferred_to_manager_count'] ?? 0,
            collect($data['recruiters'] ?? [])->sum('plan_total'),
            '',
        ]);

        $this->autoWidth($sheet, count($headers));
    }

    private function managerLeadsSheet(Spreadsheet $spreadsheet, array $data): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Менеджеры');

        // Matches the static "Вывел на смену" header used on the dashboard page's
        // ManagerLeadsSection table, rather than the account's configurable
        // success_status_name (e.g. "Договор подписан") — same metric, same label.
        $headers = ['Менеджер', 'Получено лидов', 'Вывел на смену', 'План', '% выполнения плана'];
        $this->writeHeader($sheet, $headers, 1);

        $row = 2;
        foreach ($data['managers'] ?? [] as $manager) {
            $sheet->setCellValue("A{$row}", $manager['name']);
            $sheet->setCellValue("B{$row}", $manager['received_count']);
            $sheet->setCellValue("C{$row}", $manager['scheduled_count']);
            $sheet->setCellValue("D{$row}", $manager['plan_total']);
            $sheet->setCellValue("E{$row}", $manager['plan_completion_percent']);
            if ($row % 2 === 0) {
                $this->fillRow($sheet, $row, count($headers), self::ALT_BG);
            }
            $row++;
        }

        $this->writeTotalRow($sheet, $row, [
            'Итого',
            $data['total_received_count'] ?? 0,
            $data['total_scheduled_count'] ?? 0,
            collect($data['managers'] ?? [])->sum('plan_total'),
            '',
        ]);

        $this->autoWidth($sheet, count($headers));
    }

    private function managerProjectCityVacancySheet(Spreadsheet $spreadsheet, array $data): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Менеджеры по проектам');

        $headers = [
            'Менеджер',
            $data['project_field_name'] ?? 'Проект',
            $data['city_field_name'] ?? 'Город',
            $data['vacancy_field_name'] ?? 'Вакансия',
            'Обработано',
            'Вывел на смену',
        ];
        $this->writeHeader($sheet, $headers, 1);

        $row = 2;
        foreach ($data['managers'] ?? [] as $manager) {
            foreach ($manager['projects'] ?? [] as $project) {
                foreach ($project['cities'] ?? [] as $city) {
                    foreach ($city['vacancies'] ?? [] as $vacancy) {
                        $sheet->setCellValue("A{$row}", $manager['name']);
                        $sheet->setCellValue("B{$row}", $project['name']);
                        $sheet->setCellValue("C{$row}", $city['name']);
                        $sheet->setCellValue("D{$row}", $vacancy['name']);
                        $sheet->setCellValue("E{$row}", $vacancy['received_count']);
                        $sheet->setCellValue("F{$row}", $vacancy['scheduled_count']);
                        if ($row % 2 === 0) {
                            $this->fillRow($sheet, $row, count($headers), self::ALT_BG);
                        }
                        $row++;
                    }
                }
            }
        }

        $this->autoWidth($sheet, count($headers));
    }

    private function sourceBreakdownSheet(Spreadsheet $spreadsheet, array $data): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('По источникам');

        $sourceCols = $data['source_columns'] ?? [];
        $headers = ['Источник', 'Кол-во лидов'];
        $this->writeHeader($sheet, $headers, 1);

        $totals = [];
        foreach ($data['recruiters'] ?? [] as $recruiter) {
            foreach ($recruiter['teams'] ?? [] as $team) {
                foreach ($team['cities'] ?? [] as $city) {
                    foreach ($sourceCols as $src) {
                        $totals[$src] = ($totals[$src] ?? 0) + ($city['sources'][$src] ?? 0);
                    }
                }
            }
        }

        arsort($totals);

        $row = 2;
        foreach ($totals as $source => $count) {
            $sheet->setCellValue("A{$row}", $source);
            $sheet->setCellValue("B{$row}", $count);
            if ($row % 2 === 0) {
                $this->fillRow($sheet, $row, count($headers), self::ALT_BG);
            }
            $row++;
        }

        $this->writeTotalRow($sheet, $row, ['Итого', array_sum($totals)]);
        $this->autoWidth($sheet, count($headers));
    }

    private function teamCitySheet(Spreadsheet $spreadsheet, array $data): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Команды и города');

        $sourceCols = $data['source_columns'] ?? [];
        $headers = ['Рекрутер', 'Команда', 'Город', 'Кол-во лидов', ...$sourceCols];
        $this->writeHeader($sheet, $headers, 1);

        $row = 2;
        foreach ($data['recruiters'] ?? [] as $recruiter) {
            foreach ($recruiter['teams'] ?? [] as $team) {
                foreach ($team['cities'] ?? [] as $city) {
                    $sheet->setCellValue("A{$row}", $recruiter['name']);
                    $sheet->setCellValue("B{$row}", $team['name']);
                    $sheet->setCellValue("C{$row}", $city['name']);
                    $sheet->setCellValue("D{$row}", $city['leads_count']);
                    foreach ($sourceCols as $i => $src) {
                        $col = $this->colLetter(4 + $i);
                        $sheet->setCellValue("{$col}{$row}", $city['sources'][$src] ?? 0);
                    }
                    if ($row % 2 === 0) {
                        $this->fillRow($sheet, $row, count($headers), self::ALT_BG);
                    }
                    $row++;
                }
            }
        }

        $this->autoWidth($sheet, count($headers));
    }

    private function projectCityVacancySheet(Spreadsheet $spreadsheet, array $data): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Проект-Город-Вакансия');

        $sourceCols = $data['source_columns'] ?? [];
        $hasTeams = !empty($data['teams']);

        if ($hasTeams) {
            $headers = ['Команда', 'Проект', 'Город', 'Вакансия', 'Кол-во лидов', ...$sourceCols];
        } else {
            $headers = ['Проект', 'Город', 'Вакансия', 'Кол-во лидов', ...$sourceCols];
        }
        $this->writeHeader($sheet, $headers, 1);

        $row = 2;
        $items = $hasTeams ? ($data['teams'] ?? []) : ($data['projects'] ?? []);

        foreach ($items as $teamOrProject) {
            $projects = $hasTeams ? ($teamOrProject['projects'] ?? []) : [$teamOrProject];
            foreach ($projects as $project) {
                foreach ($project['cities'] ?? [] as $city) {
                    foreach ($city['vacancies'] ?? [] as $vacancy) {
                        $col = 'A';
                        if ($hasTeams) {
                            $sheet->setCellValue("{$col}{$row}", $teamOrProject['name']);
                            $col = 'B';
                        }
                        $sheet->setCellValue("{$col}{$row}", $project['name']);
                        $col = $hasTeams ? 'C' : 'B';
                        $sheet->setCellValue("{$col}{$row}", $city['name']);
                        $col = $hasTeams ? 'D' : 'C';
                        $sheet->setCellValue("{$col}{$row}", $vacancy['name']);
                        $col = $hasTeams ? 'E' : 'D';
                        $sheet->setCellValue("{$col}{$row}", $vacancy['leads_count']);
                        $offset = $hasTeams ? 5 : 4;
                        foreach ($sourceCols as $i => $src) {
                            $c = $this->colLetter($offset + $i);
                            $sheet->setCellValue("{$c}{$row}", $vacancy['sources'][$src] ?? 0);
                        }
                        if ($row % 2 === 0) {
                            $this->fillRow($sheet, $row, count($headers), self::ALT_BG);
                        }
                        $row++;
                    }
                }
            }
        }

        $this->autoWidth($sheet, count($headers));
    }

    private function taskStatisticsSheet(Spreadsheet $spreadsheet, array $data): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Задачи');

        $headers = ['Группа', 'Сотрудник', 'Закрыто', 'Просрочено (закрытые)', 'Открыто', 'Просрочено (открытые)', '% просроченных'];
        $this->writeHeader($sheet, $headers, 1);

        $row = 2;
        foreach ($data as $group) {
            foreach ($group['users'] ?? [] as $user) {
                $sheet->setCellValue("A{$row}", $group['group_name']);
                $sheet->setCellValue("B{$row}", $user['responsible_name'] ?? "ID {$user['responsible_user_id']}");
                $sheet->setCellValue("C{$row}", $user['completed_count']);
                $sheet->setCellValue("D{$row}", $user['completed_overdue_count']);
                $sheet->setCellValue("E{$row}", $user['open_count']);
                $sheet->setCellValue("F{$row}", $user['open_overdue_count']);
                $sheet->setCellValue("G{$row}", $user['overdue_rate']);
                if ($row % 2 === 0) {
                    $this->fillRow($sheet, $row, count($headers), self::ALT_BG);
                }
                $row++;
            }
        }

        $this->autoWidth($sheet, count($headers));
    }

    /**
     * Generic sheet builder for flat (non-nested) reports: a list of associative
     * rows plus a column-key => header-label map. Used for any report registered
     * via the $flatReports argument of export() — see its docblock.
     */
    private function flatReportSheet(Spreadsheet $spreadsheet, array $report): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle($report['title']);

        $columns = $report['columns'];
        $keys = array_keys($columns);
        $headers = array_values($columns);
        $this->writeHeader($sheet, $headers, 1);

        $row = 2;
        $totals = array_fill(0, count($keys), 0);
        foreach ($report['rows'] as $item) {
            foreach ($keys as $i => $key) {
                $col = $this->colLetter($i);
                $value = $item[$key] ?? null;
                $sheet->setCellValue("{$col}{$row}", $value);
                if (is_int($value) || is_float($value)) {
                    $totals[$i] += $value;
                }
            }
            if ($row % 2 === 0) {
                $this->fillRow($sheet, $row, count($headers), self::ALT_BG);
            }
            $row++;
        }

        if ($report['totals'] ?? false) {
            $totalRow = ['Итого'];
            for ($i = 1; $i < count($keys); $i++) {
                $totalRow[] = $totals[$i];
            }
            $this->writeTotalRow($sheet, $row, $totalRow);
        }

        $this->autoWidth($sheet, count($headers));
    }

    private function writeHeader(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, array $headers, int $row): void
    {
        foreach ($headers as $i => $header) {
            $col = $this->colLetter($i);
            $cell = $sheet->setCellValue("{$col}{$row}", $header);
            $sheet->getStyle("{$col}{$row}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['argb' => self::HEADER_FG]],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => self::HEADER_BG]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT],
            ]);
        }
        $sheet->getRowDimension($row)->setRowHeight(20);
    }

    private function writeTotalRow(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $row, array $values): void
    {
        foreach ($values as $i => $value) {
            $col = $this->colLetter($i);
            $sheet->setCellValue("{$col}{$row}", $value);
            $sheet->getStyle("{$col}{$row}")->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => self::TOTAL_BG]],
            ]);
        }
    }

    private function fillRow(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $row, int $colCount, string $argb): void
    {
        $lastCol = $this->colLetter($colCount - 1);
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $argb]],
        ]);
    }

    private function autoWidth(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $colCount): void
    {
        for ($i = 0; $i < $colCount; $i++) {
            $sheet->getColumnDimension($this->colLetter($i))->setAutoSize(true);
        }
    }

    private function colLetter(int $index): string
    {
        $letter = '';
        $index++;
        while ($index > 0) {
            $index--;
            $letter = chr(65 + ($index % 26)) . $letter;
            $index = intdiv($index, 26);
        }
        return $letter;
    }

    /**
     * The two "Причины отказа" sheets (per reason, and per reason → project → city →
     * vacancy) as flat reports, shared by the task-overdue and manager-pipeline exports.
     *
     * @return array<int, array{title: string, columns: array<string, string>, rows: array, totals: bool}>
     */
    public static function lossReasonSheets(array $lossReasons, string $title = 'Причины отказа'): array
    {
        $locationRows = [];
        foreach ($lossReasons['rows'] ?? [] as $reason) {
            foreach ($reason['projects'] ?? [] as $project) {
                foreach ($project['cities'] as $city) {
                    foreach ($city['vacancies'] as $vacancy) {
                        $locationRows[] = [
                            'reason' => $reason['name'],
                            'project' => $project['name'],
                            'city' => $city['name'],
                            'vacancy' => $vacancy['name'],
                            'count' => $vacancy['count'],
                        ];
                    }
                }
            }
        }

        return [
            [
                'title' => $title,
                'columns' => [
                    'name' => 'Причина',
                    'count' => 'Сделок',
                    'percent' => 'Доля, %',
                ],
                'rows' => $lossReasons['rows'] ?? [],
                'totals' => true,
            ],
            [
                'title' => 'Причины отказа по проектам',
                'columns' => [
                    'reason' => 'Причина',
                    'project' => $lossReasons['project_field_name'] ?? 'Проект',
                    'city' => $lossReasons['city_field_name'] ?? 'Город',
                    'vacancy' => $lossReasons['vacancy_field_name'] ?? 'Вакансия',
                    'count' => 'Сделок',
                ],
                'rows' => $locationRows,
                // A lead with several cities/vacancies sits in several rows, so a sum would overcount.
                'totals' => false,
            ],
        ];
    }

    public static function filename(Carbon $from, Carbon $to): string
    {
        return "otchet-{$from->format('d.m.Y')}-{$to->format('d.m.Y')}.xlsx";
    }

    /**
     * @param array<int, array{title: string, columns: array<string, string>, rows: array, totals?: bool}> $flatReports
     */
    public function exportFlatOnly(string $filename, array $flatReports): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        foreach ($flatReports as $report) {
            $this->flatReportSheet($spreadsheet, $report);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
