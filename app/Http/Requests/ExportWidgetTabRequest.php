<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ExportWidgetTabRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Access to the enabled widget is checked by its public key in the controller.
        return true;
    }

    public function rules(): array
    {
        $reports = match ($this->input('tab')) {
            'recruiters' => ['recruiterLeads', 'recruiterSchedule', 'recruiterTeamCityBreakdown'],
            'managers' => ['managerLeads'],
            'tasks' => ['taskStatistics'],
            'projects' => ['projectCityVacancy', 'shiftDateLeads'],
            'sources' => ['avitoCabinetBreakdown', 'massRecruitmentFunnel', 'massRecruitmentLossReasons'],
            default => [],
        };
        $rules = [
            'tab' => ['required', Rule::in(['recruiters', 'managers', 'tasks', 'projects', 'sources'])],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'data' => ['present', $reports ? 'array:'.implode(',', $reports) : 'array'],
        ];
        foreach ($reports as $report) {
            $rules['data.'.$report] = ['present', 'array'];
        }

        $text = 'present|string|max:32767';
        $nullableText = 'present|nullable|string|max:32767';
        $count = 'present|integer|min:0';
        $number = 'present|numeric|min:0';
        $nullableNumber = 'present|nullable|numeric|min:0';
        $rows = match ($this->input('tab')) {
            'recruiters' => [
                'recruiterLeads.recruiters' => ['name' => $text, 'leads_count' => $count, 'transferred_to_manager_count' => $count, 'plan_total' => $nullableNumber, 'plan_completion_percent' => $nullableNumber],
                'recruiterSchedule.recruiters' => ['name' => $text, 'schedule_count' => $count],
                'recruiterTeamCityBreakdown.source_columns' => null,
                'recruiterTeamCityBreakdown.recruiters' => ['name' => $text],
                'recruiterTeamCityBreakdown.recruiters.*.teams' => ['name' => $text, 'total_leads_count' => $count],
                'recruiterTeamCityBreakdown.recruiters.*.teams.*.cities' => ['name' => $text, 'leads_count' => $count, 'sources' => 'present|array', 'sources.*' => $count],
            ],
            'managers' => [
                'managerLeads.managers' => ['name' => $text, 'received_count' => $count, 'scheduled_count' => $count, 'plan_total' => $nullableNumber, 'plan_completion_percent' => $nullableNumber],
                'managerLeads.managers.*.projects' => ['name' => $text],
                'managerLeads.managers.*.projects.*.cities' => ['name' => $text],
                'managerLeads.managers.*.projects.*.cities.*.vacancies' => ['name' => $text, 'received_count' => $count, 'scheduled_count' => $count],
            ],
            'tasks' => [
                'taskStatistics' => ['group_name' => $text],
                'taskStatistics.*.users' => ['responsible_user_id' => $count, 'responsible_name' => $nullableText, 'completed_count' => $count, 'completed_overdue_count' => $count, 'open_count' => $count, 'open_overdue_count' => $count, 'overdue_rate' => $number],
            ],
            'projects' => [
                'projectCityVacancy.source_columns' => null,
                'projectCityVacancy.teams' => ['name' => $text],
                'projectCityVacancy.teams.*.projects' => ['name' => $text],
                'projectCityVacancy.teams.*.projects.*.cities' => ['name' => $text],
                'projectCityVacancy.teams.*.projects.*.cities.*.vacancies' => ['name' => $text, 'leads_count' => $count, 'sources' => 'present|array', 'sources.*' => $count],
                'projectCityVacancy.projects' => ['name' => $text],
                'projectCityVacancy.projects.*.cities' => ['name' => $text],
                'projectCityVacancy.projects.*.cities.*.vacancies' => ['name' => $text, 'leads_count' => $count, 'sources' => 'present|array', 'sources.*' => $count],
                'shiftDateLeads.leads' => ['name' => $text, 'shift_date' => $text, 'city' => $nullableText, 'team' => $nullableText, 'manager' => $nullableText, 'recruiter' => $nullableText],
            ],
            'sources' => [
                'avitoCabinetBreakdown.cabinets' => ['name' => $text, 'total_count' => $count, 'success_count' => $count],
                'massRecruitmentFunnel.rows' => ['name' => $text, 'count' => $count, 'percent' => $number, 'exit_not_realized_count' => $count, 'exit_not_realized_percent' => $number],
                'massRecruitmentLossReasons.rows' => ['name' => $text, 'count' => $count, 'percent' => $number],
                'massRecruitmentLossReasons.rows.*.projects' => ['name' => $text],
                'massRecruitmentLossReasons.rows.*.projects.*.cities' => ['name' => $text],
                'massRecruitmentLossReasons.rows.*.projects.*.cities.*.vacancies' => ['name' => $text, 'count' => $count],
            ],
            default => [],
        };
        foreach ($rows as $path => $fields) {
            $rules['data.'.$path] = ['present', 'array', 'list'];
            $rules['data.'.$path.'.*'] = $fields === null ? $text : 'array';
            foreach ($fields ?? [] as $field => $rule) {
                $rules['data.'.$path.'.*.'.$field] = $rule;
            }
        }
        $fields = match ($this->input('tab')) {
            'recruiters' => ['recruiterLeads.assigned_leads_count' => $count, 'recruiterLeads.transferred_to_manager_count' => $count, 'recruiterTeamCityBreakdown.without_team_count' => $count],
            'managers' => ['managerLeads.total_received_count' => $count, 'managerLeads.total_scheduled_count' => $count],
            default => [],
        };
        foreach ($fields as $field => $rule) {
            $rules['data.'.$field] = $rule;
        }
        foreach (match ($this->input('tab')) {
            'managers' => ['managerLeads'],
            'sources' => ['massRecruitmentLossReasons'],
            default => [],
        } as $report) {
            foreach (['project_field_name', 'city_field_name', 'vacancy_field_name'] as $field) {
                $rules['data.'.$report.'.'.$field] = $text;
            }
        }

        return $rules;
    }
}
