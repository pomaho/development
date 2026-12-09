<?php

namespace App\Services\Amo\Analytics;

use App\Models\AmoAccount;
use App\Models\AmoUsersSnapshot;
use App\Models\CrmCustomFieldSnapshot;
use App\Models\CrmEntitySnapshot;
use App\Models\CrmPipelineSnapshot;
use App\Models\CrmPipelineStatusSnapshot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class AmoTaskStatisticsService
{
    private const RECRUITER_FIELD_NAME = 'Рекрутер';
    // Former employees whose "Рекрутер" enum option is still configured in amoCRM (nobody
    // removed it there) but who shouldn't appear in the recruiter lead-distribution report.
    private const EXCLUDED_RECRUITER_NAMES = ['Лапыга Виктория'];
    private const MANAGER_FIELD_NAME = 'Менеджер';
    private const TEAM_FIELD_NAME = 'Команда';
    private const CITY_FIELD_NAME = 'Город';
    private const SOURCE_FIELD_NAME = 'Источник';
    private const PROJECT_FIELD_NAME = 'Проект';
    private const VACANCY_FIELD_NAME = 'Вакансия';
    private const TAKEN_TO_WORK_FIELD_ID = 1435399;  // "Взято в работу"
    private const TRANSFER_DATE_FIELD_ID = 1435403;   // "Дата передачи менеджеру"
    private const MISSING_DATES_LEAD_LIMIT = 300;
    private const DEFAULT_LEADS_PLAN_PER_DAY = 8.5;
    private const DEFAULT_MANAGER_PLAN_PERCENT = 25.0;
    private const AVITO_CABINET_TAGS = ['Берем Всех', 'СуперПрофи', 'ПартнерСервис', 'Твой Доход', 'Твоя Работа'];
    private const SHIFT_DATE_FIELD_NAME = 'Дата смены';
    private const SHIFT_DATE_PIPELINE_NAME = 'Массовый подбор';
    private const MANAGER_PIPELINE_NAME = 'Менеджеры подбор';

    // lead_status_changed events are only reliably captured for this pipeline from
    // this date onward — anything before it is missing transition history entirely,
    // so "which stages did this lead actually visit" can only be trusted from here on.
    private const MANAGER_PIPELINE_EVENTS_RELIABLE_FROM = '2026-08-01';
    private const FIFTH_SHIFT_FIELD_NAME = 'Вышел на 5 смену';
    private const MANAGER_PIPELINE_AVITO_CABINET_TAGS = ['Вакансии здесь', 'Работа Бета', 'Профессионал'];
    private const LOSS_REASON_FIELD_NAME = 'Причины отказа';


    /**
     * Hardcoded РП → команда hierarchy for account_id=2 (anyservice), keyed by amo_user_id.
     * amoCRM's own "group" field does not reliably reflect real team leadership (several
     * distinct РП share one amoCRM group), so this mapping was compiled manually from the
     * list provided by the client on 2026-07-23 and matched against amo_users_snapshots.
     */
    private function managerHierarchy(AmoAccount $account): array
    {
        if ($account->id !== 2) {
            return [];
        }

        return [
            12981002 => ['label' => 'Жукова Гаян', 'members' => [13848434, 13886858, 12950366, 13073270, 12982050]],
            13004058 => ['label' => 'Александр Ли', 'members' => [13115030, 13001706, 13001902]],
            12950278 => ['label' => 'Маджидов Тохир', 'members' => [12979762, 14056542, 11721374]],
            11781154 => ['label' => 'Слуцкий Даниил', 'members' => [11762974, 12980990, 13248546]],
            14056554 => ['label' => 'Беканов Азиз', 'members' => [14056558, 14056566, 14056574, 14056582]],
        ];
    }

    public function statistics(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null): array
    {
        return Cache::remember(
            $this->statisticsCacheKey($account, $from, $to),
            now()->addMinutes(10),
            fn (): array => $this->buildStatistics($account, $from, $to),
        );
    }

    private function buildStatistics(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $users = AmoUsersSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('is_active', true)
            ->get()
            ->keyBy('amo_user_id');
        $now = now();

        $rows = $users->mapWithKeys(fn (AmoUsersSnapshot $user): array => [
            $user->amo_user_id => [
                'responsible_user_id' => $user->amo_user_id,
                'responsible_name' => $user->name,
                'completed_count' => 0,
                'completed_overdue_count' => 0,
                'open_count' => 0,
                'open_overdue_count' => 0,
                'overdue_count' => 0,
                'total_count' => 0,
            ],
        ])->all();

        $processTask = function ($task) use (&$rows, $users, $from, $to, $now): void {
            $raw = $task->raw ?? [];
            $responsibleId = (int) ($task->responsible_user_id ?? 0);

            if ($responsibleId <= 0 || ! $users->has($responsibleId)) {
                return;
            }

            $isCompleted = (bool) ($raw['is_completed'] ?? false);
            $completeTill = $this->timestamp($raw['complete_till'] ?? null);
            $completedAt = $this->completionTime($raw) ?? $completeTill;

            if ($isCompleted && $this->inPeriod($task->entity_created_at, $from, $to)) {
                $rows[$responsibleId]['completed_count']++;
                $rows[$responsibleId]['total_count']++;

                if ($completeTill !== null && $completedAt !== null && $completedAt->greaterThan($completeTill)) {
                    $rows[$responsibleId]['completed_overdue_count']++;
                    $rows[$responsibleId]['overdue_count']++;
                }
            }

            if (! $isCompleted) {
                $rows[$responsibleId]['open_count']++;
                $rows[$responsibleId]['total_count']++;

                if ($completeTill !== null && $completeTill->lessThan($now)) {
                    $rows[$responsibleId]['open_overdue_count']++;
                    $rows[$responsibleId]['overdue_count']++;
                }
            }
        };

        // Split into two SQL-filtered passes instead of one unbounded scan of every task
        // ever synced (124k+ rows on a busy account, ~27s just to hydrate/cast them all):
        // "completed" only needs tasks created in the period (matches the inPeriod() check
        // inside $processTask), and "open" only needs the currently-open subset. Both
        // filter on the generated task_is_completed column (indexed alongside
        // entity_created_at) instead of JSON_EXTRACT(raw,'$.is_completed') — the open
        // query alone dropped from ~60k rows scanned to an exact ~700-row index lookup.
        CrmEntitySnapshot::query()
            ->select(['id', 'responsible_user_id', 'entity_created_at', 'raw'])
            ->forceIndex('ces_account_type_taskcompleted_created')
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'tasks')
            ->where('task_is_completed', true)
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
            ->orderBy('id')
            ->chunkById(500, function ($tasks) use ($processTask): void {
                foreach ($tasks as $task) {
                    $processTask($task);
                }
            });

        CrmEntitySnapshot::query()
            ->select(['id', 'responsible_user_id', 'entity_created_at', 'raw'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'tasks')
            ->where('task_is_completed', false)
            ->orderBy('id')
            ->chunkById(500, function ($tasks) use ($processTask): void {
                foreach ($tasks as $task) {
                    $processTask($task);
                }
            });

        $userRows = collect($rows)
            ->map(function (array $row): array {
                $row['overdue_rate'] = $row['completed_count'] > 0
                    ? round($row['completed_overdue_count'] / $row['completed_count'] * 100, 1)
                    : 0.0;

                return $row;
            })
            ->all();

        $hierarchy = $this->managerHierarchy($account);
        $memberToRp = [];

        foreach ($hierarchy as $rpId => $team) {
            foreach ($team['members'] as $memberId) {
                $memberToRp[$memberId] = $rpId;
            }
        }

        $groups = [];

        foreach ($userRows as $responsibleId => $row) {
            if (isset($hierarchy[$responsibleId])) {
                // РП сам не выводится отдельной строкой — только агрегат по его команде.
                continue;
            }

            if (isset($memberToRp[$responsibleId])) {
                $rpId = $memberToRp[$responsibleId];
                $groupKey = 'rp_'.$rpId;
                $groups[$groupKey] ??= [
                    'group_id' => $rpId,
                    'group_name' => $hierarchy[$rpId]['label'].' — РП',
                    'is_rp_team' => true,
                    'users' => [],
                ];
                $groups[$groupKey]['users'][] = $row;
                continue;
            }

            $user = $users->get($responsibleId);
            $groupId = $user?->group_id ? (int) $user->group_id : 0;
            $groups[$groupId] ??= [
                'group_id' => $groupId ?: null,
                'group_name' => $user ? $this->groupName($user) : 'Без группы',
                'is_rp_team' => false,
                'users' => [],
            ];
            $groups[$groupId]['users'][] = $row;
        }

        return collect($groups)
            ->map(function (array $group): array {
                $group['users'] = collect($group['users'])
                    ->sortByDesc('completed_count')
                    ->values()
                    ->all();
                $group['completed_count'] = collect($group['users'])->sum('completed_count');
                $group['completed_overdue_count'] = collect($group['users'])->sum('completed_overdue_count');
                $group['overdue_rate'] = $group['completed_count'] > 0
                    ? round($group['completed_overdue_count'] / $group['completed_count'] * 100, 1)
                    : 0.0;

                return $group;
            })
            ->sortBy(fn (array $group): string => ($group['is_rp_team'] ? '0_' : '1_').$group['group_name'])
            ->values()
            ->all();
    }

    public function userOverdueTasks(AmoAccount $account, int $userId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        return Cache::remember(
            $this->userOverdueTasksCacheKey($account, $userId, $from, $to),
            now()->addMinutes(10),
            fn (): array => $this->buildUserOverdueTasks($account, $userId, $from, $to),
        );
    }

    private function buildUserOverdueTasks(AmoAccount $account, int $userId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $tasks = [];

        CrmEntitySnapshot::query()
            ->select(['id', 'entity_created_at', 'raw', 'embedded', 'name'])
            ->forceIndex('ces_account_type_taskcompleted_created')
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'tasks')
            ->where('task_is_completed', true)
            ->where('responsible_user_id', $userId)
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$tasks, $from, $to): void {
                foreach ($chunk as $task) {
                    $raw = $task->raw ?? [];

                    if (! (bool) ($raw['is_completed'] ?? false)) {
                        continue;
                    }

                    if (! $this->inPeriod($task->entity_created_at, $from, $to)) {
                        continue;
                    }

                    $completeTill = $this->timestamp($raw['complete_till'] ?? null);
                    $completedAt = $this->completionTime($raw) ?? $completeTill;

                    if ($completeTill === null || $completedAt === null || ! $completedAt->greaterThan($completeTill)) {
                        continue;
                    }

                    // Webhooks store the relation in raw; scheduled task sync keeps it in embedded.
                    // Use one complete source: an explicit raw relation may detach or move the task.
                    $relation = array_key_exists('entity_type', $raw) || array_key_exists('entity_id', $raw)
                        ? $raw
                        : ($task->embedded ?? []);
                    $entityId = (int) ($relation['entity_id'] ?? 0);
                    $leadId = ($relation['entity_type'] ?? null) === 'leads' && $entityId > 0 ? $entityId : null;

                    $tasks[] = [
                        'text' => $raw['text'] ?? $task->name,
                        'complete_till' => $completeTill->format('d.m.Y'),
                        'completed_at' => $completedAt->format('d.m.Y'),
                        'days_overdue' => (int) $completedAt->diffInDays($completeTill),
                        'lead_id' => $leadId,
                    ];
                }
            });

        usort($tasks, fn (array $a, array $b): int => $b['days_overdue'] - $a['days_overdue']);

        return $tasks;
    }

    public function completedOverdueDashboard(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null): array
    {
        return Cache::remember(
            $this->dashboardCacheKey($account, $from, $to),
            now()->addMinutes(10),
            fn (): array => $this->buildCompletedOverdueDashboard($account, $from, $to),
        );
    }

    public function refreshDashboardCacheVersion(AmoAccount $account, ?string $entityType = null): void
    {
        Cache::put($this->dashboardCacheVersionKey($account, $entityType), (string) Str::uuid(), now()->addDays(2));
    }

    public function refreshLeadCacheVersion(AmoAccount $account, ?CrmEntitySnapshot $before, ?CrmEntitySnapshot $after): void
    {
        if ($before === null || $after === null) {
            $this->refreshDashboardCacheVersion($account, 'leads');

            return;
        }

        $scopes = [];
        foreach (['pipeline_id', 'status_id', 'responsible_user_id', 'entity_created_at', 'name'] as $column) {
            $value = static fn (CrmEntitySnapshot $lead) => match ($column) {
                'entity_created_at' => $lead->entity_created_at?->timestamp,
                'pipeline_id', 'status_id', 'responsible_user_id' => (int) $lead->{$column},
                default => $lead->{$column},
            };
            if ($value($before) !== $value($after)) {
                $scopes[] = 'leads:'.$column;
            }
        }
        $tags = static fn (CrmEntitySnapshot $lead): array => collect($lead->embedded['tags'] ?? [])->pluck('name')->sort()->values()->all();
        if ($tags($before) !== $tags($after)) {
            $scopes[] = 'leads:tags';
        }

        // MySQL JSON reorders object keys, while the API payload keeps its own order.
        // Preserve value-list ordering (date/reason readers use the first value).
        $normalise = static function (array $value) use (&$normalise): array {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $normalise($item);
                }
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        };
        $fields = static fn (CrmEntitySnapshot $lead): array => collect($lead->custom_fields_values ?? [])
            ->map($normalise)
            ->keyBy(fn (array $field) => (int) ($field['field_id'] ?? $field['id'] ?? 0) ?: ($field['field_name'] ?? $field['name'] ?? ''))
            ->all();
        $oldFields = $fields($before);
        $newFields = $fields($after);
        $unnamedIds = [];
        foreach (array_unique([...array_keys($oldFields), ...array_keys($newFields)]) as $key) {
            if (($oldFields[$key] ?? null) === ($newFields[$key] ?? null)) {
                continue;
            }
            foreach ([$oldFields[$key] ?? null, $newFields[$key] ?? null] as $field) {
                if ($field === null) {
                    continue;
                }
                $id = (int) ($field['field_id'] ?? $field['id'] ?? 0);
                $name = (string) ($field['field_name'] ?? $field['name'] ?? '');
                if ($id > 0) {
                    $scopes[] = $this->leadFieldCacheScope($id);
                    if ($name === '') {
                        $unnamedIds[] = $id;
                    }
                }
                if ($name !== '') {
                    $scopes[] = $this->leadFieldCacheScope($name);
                }
            }
        }
        if ($unnamedIds !== []) {
            foreach (CrmCustomFieldSnapshot::query()->where('amo_account_id', $account->id)->where('entity_type', 'leads')->whereIn('amo_field_id', $unnamedIds)->pluck('name') as $name) {
                $scopes[] = $this->leadFieldCacheScope($name);
            }
        }
        $versions = [];
        $version = (string) Str::uuid();
        foreach (array_unique($scopes) as $scope) {
            $versions[$this->dashboardCacheVersionKey($account, $scope)] = $version;
            foreach (array_unique([(int) $before->pipeline_id, (int) $after->pipeline_id]) as $pipelineId) {
                $pipelineScope = 'leads:pipeline:'.$pipelineId.':'.substr($scope, strlen('leads:'));
                $versions[$this->dashboardCacheVersionKey($account, $pipelineScope)] = $version;
            }
        }
        if ($versions !== []) {
            ksort($versions);
            Cache::putMany($versions, now()->addDays(2));
        }
    }

    private function leadFieldCacheScope(int|string $field): string
    {
        return is_int($field) ? 'leads:field:'.$field : 'leads:field-name:'.hash('sha256', $field);
    }

    private function leadReportCacheVersion(AmoAccount $account, array $config, array $columns, array $fields = [], bool $events = false): string
    {
        $scopes = ['leads', 'leads:pipeline_id', 'leads:entity_created_at'];
        foreach ($columns as $column) {
            $scopes[] = 'leads:'.$column;
        }
        foreach ($fields as $key => $fallback) {
            $field = $fallback;
            if (is_string($key)) {
                $field = is_int($fallback)
                    ? (int) data_get($config, $key, $fallback)
                    : ((int) data_get($config, $key.'_field_id', 0) ?: (string) (data_get($config, $key.'_field_name') ?: $fallback));
            }
            $scopes[] = $this->leadFieldCacheScope($field);
        }
        if ($events) {
            $scopes[] = 'events';
        }

        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        if ($pipelineId > 0) {
            $scopes = array_map(fn (string $scope): string => str_starts_with($scope, 'leads:')
                ? 'leads:pipeline:'.$pipelineId.':'.substr($scope, strlen('leads:'))
                : $scope, $scopes);
        }

        return $this->dashboardCacheVersion($account, ...$scopes);
    }

    public function recruiterLeadDistribution(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        return Cache::remember(
            $this->recruiterLeadDistributionCacheKey($account, $from, $to, $config, $timezone),
            now()->addMinutes(10),
            fn (): array => $this->buildRecruiterLeadDistribution($account, $from, $to, $config, $timezone),
        );
    }

    public function managerLeadDistribution(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        return Cache::remember(
            $this->managerLeadDistributionCacheKey($account, $from, $to, $config, $timezone),
            now()->addMinutes(10),
            fn (): array => $this->buildManagerLeadDistribution($account, $from, $to, $config, $timezone),
        );
    }

    public function recruiterTeamCityBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        return Cache::remember(
            $this->recruiterTeamCityBreakdownCacheKey($account, $from, $to, $config, $timezone),
            now()->addMinutes(10),
            fn (): array => $this->buildRecruiterTeamCityBreakdown($account, $from, $to, $config, $timezone),
        );
    }

    public function projectCityVacancyBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        return Cache::remember(
            $this->projectCityVacancyBreakdownCacheKey($account, $from, $to, $config, $timezone),
            now()->addMinutes(10),
            fn (): array => $this->buildProjectCityVacancyBreakdown($account, $from, $to, $config, $timezone),
        );
    }

    public function recruiterScheduleBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        return Cache::remember(
            $this->recruiterScheduleBreakdownCacheKey($account, $from, $to, $config, $timezone),
            now()->addMinutes(10),
            fn (): array => $this->buildRecruiterScheduleBreakdown($account, $from, $to, $config, $timezone),
        );
    }

    public function avitoCabinetBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null): array
    {
        return Cache::remember(
            $this->avitoCabinetBreakdownCacheKey($account, $from, $to),
            now()->addMinutes(10),
            fn (): array => $this->buildAvitoCabinetBreakdown($account, $from, $to),
        );
    }

    public function shiftDateLeads(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        return Cache::remember(
            $this->shiftDateLeadsCacheKey($account, $from, $to, $config, $timezone),
            now()->addMinutes(10),
            fn (): array => $this->buildShiftDateLeads($account, $from, $to, $config, $timezone),
        );
    }

    public function avitoCabinetLeads(AmoAccount $account, ?Carbon $from, ?Carbon $to, string $cabinetName, bool $successOnly = false, int $limit = 200): array
    {
        $successPairs = CrmPipelineStatusSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereRaw('LOWER(name) LIKE ?', ['%встал в график%'])
            ->get(['amo_pipeline_id', 'amo_status_id'])
            ->map(fn ($status): string => "{$status->amo_pipeline_id}:{$status->amo_status_id}")
            ->flip()
            ->all();

        $normalisedCabinet = mb_strtolower(trim($cabinetName));
        $leads = [];
        $total = 0;

        CrmEntitySnapshot::query()
            ->select(['id', 'external_id', 'name', 'pipeline_id', 'status_id', 'entity_created_at', 'embedded'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$leads, &$total, $limit, $normalisedCabinet, $successOnly, $successPairs): void {
                foreach ($chunk as $lead) {
                    $tags = collect($lead->embedded['tags'] ?? [])->pluck('name');
                    $matchesCabinet = $tags->contains(fn ($tagName): bool => mb_strtolower(trim((string) $tagName)) === $normalisedCabinet);
                    if (!$matchesCabinet) {
                        continue;
                    }

                    if ($successOnly && !isset($successPairs["{$lead->pipeline_id}:{$lead->status_id}"])) {
                        continue;
                    }

                    $total++;
                    if (count($leads) < $limit) {
                        $leads[] = [
                            'id' => $lead->external_id,
                            'name' => $lead->name ?: 'Без названия',
                            'created_at' => $lead->entity_created_at?->toDateString(),
                        ];
                    }
                }
            });

        return ['leads' => $leads, 'total' => $total, 'limited' => $total > $limit, 'limit' => $limit];
    }

    public function managerPipelineTaskStatistics(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = []): array
    {
        // Reuse the source report's task cache; switching teams only regroups its user rows.
        $users = AmoUsersSnapshot::query()->where('amo_account_id', $account->id)->where('is_active', true)
            ->when(isset($config['manager_team_id']), function ($query) use ($config): void {
                $teamId = (int) $config['manager_team_id'];
                $teamId > 0 ? $query->where('group_id', $teamId) : $query->where(fn ($q) => $q->whereNull('group_id')->orWhere('group_id', 0));
            })->get()->keyBy('amo_user_id');
        $groups = [];
        foreach ($this->statistics($account, $from, $to) as $sourceGroup) {
            foreach ($sourceGroup['users'] as $row) {
                $user = $users->get($row['responsible_user_id']);
                if ($user === null) {
                    continue;
                }
                $groupId = (int) $user->group_id;
                $groups[$groupId] ??= ['group_id' => $groupId ?: null, 'group_name' => $this->groupName($user), 'users' => []];
                $row['responsible_name'] = $user->name;
                $groups[$groupId]['users'][] = $row;
            }
        }

        return collect($groups)->map(function (array $group): array {
            $group['users'] = collect($group['users'])->sortByDesc('completed_count')->values()->all();
            $group['completed_count'] = array_sum(array_column($group['users'], 'completed_count'));
            $group['completed_overdue_count'] = array_sum(array_column($group['users'], 'completed_overdue_count'));
            $group['overdue_rate'] = $group['completed_count'] > 0 ? round($group['completed_overdue_count'] / $group['completed_count'] * 100, 1) : 0.0;

            return $group;
        })->sortBy('group_name')->values()->all();
    }

    public function managerPipelineTeams(AmoAccount $account): array
    {
        return AmoUsersSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('group_id', '>', 0)
            ->get()
            ->unique('group_id')
            ->map(fn (AmoUsersSnapshot $user): array => ['id' => (int) $user->group_id, 'name' => $this->groupName($user)])
            ->sortBy('name')
            ->values()
            ->all();
    }

    private function scopeManagerPipelineTeam(Builder $query, AmoAccount $account, array $config): void
    {
        if (!isset($config['manager_team_id'])) {
            return;
        }

        $teamId = (int) $config['manager_team_id'];
        $users = AmoUsersSnapshot::query()->where('amo_account_id', $account->id);
        if ($teamId === 0) {
            $users->where('group_id', '>', 0);
            $query->where(fn ($q) => $q->whereNull('responsible_user_id')
                ->orWhereNotIn('responsible_user_id', $users->select('amo_user_id')));
        } else {
            $query->whereIn('responsible_user_id', $users->where('group_id', $teamId)->select('amo_user_id'));
        }
    }

    private function managerPipelineTeamCacheSuffix(AmoAccount $account, array $config): array
    {
        if (!isset($config['manager_team_id'])) {
            return [];
        }

        // Membership and names can change without any deal update or cache invalidation.
        $users = AmoUsersSnapshot::query()->where('amo_account_id', $account->id)
            ->orderBy('amo_user_id')->get(['amo_user_id', 'group_id', 'name'])->toJson();

        return ['team', (int) $config['manager_team_id'], hash('sha256', $users)];
    }

    public function managerPipelineOverview(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = []): array
    {
        $stats = $this->managerPipelineStats($account, $from, $to, $config);

        $rows = collect($stats['managers'])
            ->map(fn (array $m): array => [
                'name' => $m['name'],
                'total_count' => $m['total_count'],
                'success_count' => $m['success_count'],
                'conversion_rate' => $m['total_count'] > 0 ? round($m['success_count'] / $m['total_count'] * 100, 1) : 0.0,
                'qualified_to_ss' => $m['qualified_to_ss'],
                'ss_to_schedule' => $m['ss_to_schedule'],
                'stage_counts' => collect($m['stage_counts'])
                    ->map(fn (int $count, int $statusId): array => [
                        'status_id' => $statusId,
                        'count' => $count,
                        'percent' => $m['total_count'] > 0 ? round($count / $m['total_count'] * 100, 1) : 0.0,
                    ])
                    ->values()
                    ->all(),
                'projects' => $m['projects'],
            ])
            ->sortByDesc('total_count')
            ->values()
            ->all();

        return [
            'pipeline_found' => $stats['pipeline_found'],
            'pipeline_name' => $stats['pipeline_name'],
            'manager_field_found' => $stats['manager_field_found'],
            'manager_field_name' => 'Ответственный',
            'project_field_name' => $stats['project_field_name'],
            'city_field_name' => $stats['city_field_name'],
            'vacancy_field_name' => $stats['vacancy_field_name'],
            'success_status_name' => $stats['success_status_name'],
            'total_count' => (int) collect($rows)->sum('total_count'),
            'success_count' => (int) collect($rows)->sum('success_count'),
            'stages' => $stats['stages'] ?? [],
            'rows' => $rows,
        ];
    }

    public function managerPipelineShiftBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = []): array
    {
        // Same $config as managerPipelineOverview() so both share one cached stats build.
        $stats = $this->managerPipelineStats($account, $from, $to, $config);

        $rows = collect($stats['managers'])
            ->filter(fn (array $m): bool => $m['success_count'] > 0)
            ->map(fn (array $m): array => [
                'name' => $m['name'],
                'shift_count' => $m['success_count'],
                'fifth_shift_count' => $m['fifth_shift_count'],
            ])
            ->sortByDesc('shift_count')
            ->values()
            ->all();

        return [
            'pipeline_found' => $stats['pipeline_found'],
            'pipeline_name' => $stats['pipeline_name'],
            'manager_field_found' => $stats['manager_field_found'],
            'manager_field_name' => 'Ответственный',
            'success_status_name' => $stats['success_status_name'],
            'fifth_shift_field_found' => $stats['fifth_shift_field_found'],
            'fifth_shift_field_name' => self::FIFTH_SHIFT_FIELD_NAME,
            'shift_count' => (int) collect($rows)->sum('shift_count'),
            'fifth_shift_count' => (int) collect($rows)->sum('fifth_shift_count'),
            'rows' => $rows,
        ];
    }

    public function managerPipelineLeads(
        AmoAccount $account,
        ?Carbon $from,
        ?Carbon $to,
        string $managerName,
        bool $successOnly = false,
        bool $fifthShiftOnly = false,
        int $limit = 300,
        array $config = [],
        string $project = '',
        string $city = '',
        string $vacancy = '',
        string $conversion = ''
    ): array {
        [$pipelineIds, $successPairs, $fifthShiftFieldId] = $this->managerPipelineResolve($account);
        $locationFields = $this->projectCityVacancyFields(
            CrmCustomFieldSnapshot::query()->where('amo_account_id', $account->id)->where('entity_type', 'leads'),
            $config,
        );

        $users = AmoUsersSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->get()
            ->keyBy('amo_user_id');

        $normalisedManager = mb_strtolower(trim($managerName));
        $leads = [];
        $total = 0;

        $conversionIds = null;
        if ($conversion !== '') {
            $stats = $this->managerPipelineStats($account, $from, $to, $config);
            $conversionIds = [];
            foreach ($stats['managers'] as $manager) {
                if (mb_strtolower(trim($manager['name'])) === $normalisedManager) {
                    $conversionIds += $manager['conversion_lead_ids'][$conversion] ?? [];
                }
            }
        }

        if ($pipelineIds->isNotEmpty()) {
            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'name', 'pipeline_id', 'status_id', 'responsible_user_id', 'entity_created_at', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->whereIn('pipeline_id', $pipelineIds)
                ->tap(fn (Builder $query) => $this->scopeManagerPipelineTeam($query, $account, $config))
                // Overview/shift reports only cover closed deals (142 "Встал в график" /
                // 143 "Закрыто и не реализовано") — leads still in progress are excluded
                // so totals equal success + closed-fail, not everything ever created.
                ->whereIn('status_id', [142, 143])
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($chunk) use (&$leads, &$total, $limit, $normalisedManager, $successOnly, $fifthShiftOnly, $successPairs, $users, $fifthShiftFieldId, $locationFields, $project, $city, $vacancy, $conversionIds): void {
                    foreach ($chunk as $lead) {
                        if ($conversionIds !== null && !isset($conversionIds[(string) $lead->external_id])) {
                            continue;
                        }
                        $responsibleId = (int) ($lead->responsible_user_id ?? 0);
                        $leadManager = mb_strtolower(trim($users->get($responsibleId)?->name ?? 'Без ответственного'));

                        if ($leadManager !== $normalisedManager) {
                            continue;
                        }

                        $customFields = $lead->custom_fields_values ?? [];

                        $isSuccess = isset($successPairs["{$lead->pipeline_id}:{$lead->status_id}"]);
                        if (($successOnly || $fifthShiftOnly) && !$isSuccess) {
                            continue;
                        }

                        if ($fifthShiftOnly && (!$fifthShiftFieldId || !$this->checkboxFieldValue($customFields, $fifthShiftFieldId))) {
                            continue;
                        }

                        if (!$this->matchesLocation($locationFields, $customFields, $project, $city, $vacancy)) {
                            continue;
                        }

                        $total++;
                        if (count($leads) < $limit) {
                            $leads[] = [
                                'id' => $lead->external_id,
                                'name' => $lead->name ?: 'Без названия',
                                'created_at' => $lead->entity_created_at?->toDateString(),
                            ];
                        }
                    }
                });
        }

        return ['leads' => $leads, 'total' => $total, 'limited' => $total > $limit, 'limit' => $limit];
    }

    public function managerPipelineAvitoCabinetBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = []): array
    {
        return Cache::remember(
            $this->managerPipelineAvitoCabinetCacheKey($account, $from, $to, $config),
            now()->addMinutes(10),
            fn (): array => $this->buildManagerPipelineAvitoCabinetBreakdown($account, $from, $to, $config),
        );
    }

    private function buildManagerPipelineAvitoCabinetBreakdown(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config = []): array
    {
        [$pipelineIds, $successPairs] = $this->managerPipelineResolve($account);

        $pipelineFound = $pipelineIds->isNotEmpty();
        $pipelineName = $pipelineFound
            ? (string) CrmPipelineSnapshot::query()->where('amo_account_id', $account->id)->whereIn('amo_pipeline_id', $pipelineIds)->value('name')
            : self::MANAGER_PIPELINE_NAME;

        $counts = [];
        foreach (self::MANAGER_PIPELINE_AVITO_CABINET_TAGS as $cabinetName) {
            $counts[$cabinetName] = ['total' => 0, 'success' => 0];
        }
        $normalisedCabinets = collect(self::MANAGER_PIPELINE_AVITO_CABINET_TAGS)
            ->mapWithKeys(fn (string $name): array => [mb_strtolower(trim($name)) => $name])
            ->all();

        if ($pipelineFound) {
            CrmEntitySnapshot::query()
                ->select(['id', 'pipeline_id', 'status_id', 'entity_created_at', 'embedded'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->whereIn('pipeline_id', $pipelineIds)
                ->tap(fn (Builder $query) => $this->scopeManagerPipelineTeam($query, $account, $config))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$counts, $normalisedCabinets, $successPairs): void {
                    foreach ($leads as $lead) {
                        $tags = collect($lead->embedded['tags'] ?? [])->pluck('name');
                        $isSuccess = isset($successPairs["{$lead->pipeline_id}:{$lead->status_id}"]);

                        foreach ($tags as $tagName) {
                            $cabinetName = $normalisedCabinets[mb_strtolower(trim((string) $tagName))] ?? null;
                            if ($cabinetName === null) {
                                continue;
                            }
                            $counts[$cabinetName]['total']++;
                            if ($isSuccess) {
                                $counts[$cabinetName]['success']++;
                            }
                        }
                    }
                });
        }

        $cabinets = [];
        foreach (self::MANAGER_PIPELINE_AVITO_CABINET_TAGS as $cabinetName) {
            $cabinets[] = [
                'name' => $cabinetName,
                'total_count' => $counts[$cabinetName]['total'],
                'success_count' => $counts[$cabinetName]['success'],
            ];
        }

        return [
            'pipeline_found' => $pipelineFound,
            'pipeline_name' => $pipelineName,
            'success_status_name' => 'Встал в график',
            'cabinets' => $cabinets,
        ];
    }

    public function managerPipelineAvitoCabinetLeads(AmoAccount $account, ?Carbon $from, ?Carbon $to, string $cabinetName, bool $successOnly = false, int $limit = 300, array $config = []): array
    {
        [$pipelineIds, $successPairs] = $this->managerPipelineResolve($account);

        $normalisedCabinet = mb_strtolower(trim($cabinetName));
        $leads = [];
        $total = 0;

        if ($pipelineIds->isNotEmpty()) {
            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'name', 'pipeline_id', 'status_id', 'entity_created_at', 'embedded'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->whereIn('pipeline_id', $pipelineIds)
                ->tap(fn (Builder $query) => $this->scopeManagerPipelineTeam($query, $account, $config))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($chunk) use (&$leads, &$total, $limit, $normalisedCabinet, $successOnly, $successPairs): void {
                    foreach ($chunk as $lead) {
                        $tags = collect($lead->embedded['tags'] ?? [])->pluck('name');
                        $matchesCabinet = $tags->contains(fn ($tagName): bool => mb_strtolower(trim((string) $tagName)) === $normalisedCabinet);
                        if (!$matchesCabinet) {
                            continue;
                        }

                        if ($successOnly && !isset($successPairs["{$lead->pipeline_id}:{$lead->status_id}"])) {
                            continue;
                        }

                        $total++;
                        if (count($leads) < $limit) {
                            $leads[] = [
                                'id' => $lead->external_id,
                                'name' => $lead->name ?: 'Без названия',
                                'created_at' => $lead->entity_created_at?->toDateString(),
                            ];
                        }
                    }
                });
        }

        return ['leads' => $leads, 'total' => $total, 'limited' => $total > $limit, 'limit' => $limit];
    }

    public function managerPipelineFunnel(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = []): array
    {
        return Cache::remember(
            $this->managerPipelineFunnelCacheKey($account, $from, $to, $config),
            now()->addMinutes(10),
            fn (): array => $this->buildManagerPipelineFunnel($account, $from, $to, $config),
        );
    }

    /**
     * Per-stage funnel analytics for the "Менеджеры подбор" pipeline, built from
     * lead_status_changed events (see AmoAccountWidgetsController-adjacent sync
     * fixes this session — these are only reliably captured from ~2026-08-01
     * onward for this pipeline, so figures before that date are incomplete):
     *
     * - funnel_count / funnel_rate: how many of the period's leads have *ever*
     *   reached at least this stage, approximated from each lead's *current*
     *   status and the pipeline's status sort order (a lead currently further
     *   along, including the two terminal statuses, is assumed to have passed
     *   through every earlier stage — the standard funnel simplification,
     *   ignoring backward moves). This needs no event history at all, so it's
     *   accurate even for leads whose transition history predates our data.
     * - avg_seconds_in_stage / transitions_observed / exit_*: built only from
     *   *observed* consecutive pairs of lead_status_changed events per lead
     *   (entry of event N to entry of event N+1 = one fully-closed dwell time
     *   in the stage event N moved the lead into). A lead's current (last
     *   observed) stage never contributes a sample, since we don't know yet
     *   how long it'll stay — avoids biasing averages with still-open dwells.
     */
    private function buildManagerPipelineFunnel(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config = []): array
    {
        // See buildMassRecruitmentFunnel()'s set_time_limit note: now that saveEvent()
        // stores real payloads instead of the empty-raw placeholder it used to, the
        // unscoped events query below hydrates far more data than it used to and can
        // run past PHP's default 30s limit on a wide date range.
        set_time_limit(120);

        [$pipelineIds] = $this->managerPipelineResolve($account);

        $pipelineFound = $pipelineIds->isNotEmpty();
        $pipelineName = $pipelineFound
            ? (string) CrmPipelineSnapshot::query()->where('amo_account_id', $account->id)->whereIn('amo_pipeline_id', $pipelineIds)->value('name')
            : self::MANAGER_PIPELINE_NAME;

        if (!$pipelineFound) {
            return ['pipeline_found' => false, 'pipeline_name' => $pipelineName, 'total_count' => 0, 'rows' => []];
        }

        $statuses = CrmPipelineStatusSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereIn('amo_pipeline_id', $pipelineIds)
            ->orderBy('sort')
            ->get(['amo_status_id', 'name', 'sort']);
        $sortByStatus = $statuses->pluck('sort', 'amo_status_id')->all();

        $leadCurrentStatus = [];
        CrmEntitySnapshot::query()
            ->select(['id', 'external_id', 'status_id'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->whereIn('pipeline_id', $pipelineIds)
            ->tap(fn (Builder $query) => $this->scopeManagerPipelineTeam($query, $account, $config))
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
            ->orderBy('id')
            ->chunkById(500, function ($leads) use (&$leadCurrentStatus): void {
                foreach ($leads as $lead) {
                    $leadCurrentStatus[(string) $lead->external_id] = (int) $lead->status_id;
                }
            });

        $totalLeads = count($leadCurrentStatus);
        $funnelCounts = [];
        foreach ($statuses as $status) {
            // 142/143 are amoCRM's reserved terminal statuses — parallel success/failure
            // branches, not further steps in the sort-order sequence (143's sort happens
            // to be higher than 142's, but reaching 143 doesn't imply 142 was visited) —
            // so they're counted by exact current status instead of "reached at least
            // this far", unlike every other (genuinely sequential) stage in the funnel.
            $funnelCounts[$status->amo_status_id] = in_array($status->amo_status_id, [142, 143], true)
                ? collect($leadCurrentStatus)->filter(fn (int $sid): bool => $sid === $status->amo_status_id)->count()
                : collect($leadCurrentStatus)->filter(fn (int $sid): bool => ($sortByStatus[$sid] ?? 0) >= $status->sort)->count();
        }

        // Not bounded by $to: a lead created near the end of the period can still
        // transition after $to, and that transition should still count instead of being
        // silently dropped by a redundant filter. Bounding by $from IS safe and done
        // below though — every lead in $leadCurrentStatus was created at/after $from,
        // so none of its events can predate that either.
        $pipelineIdSet = $pipelineIds->all();
        $events = CrmEntitySnapshot::query()
            ->select(['entity_created_at', 'raw'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'events')
            ->where('event_type', 'lead_status_changed')
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->get();

        $eventsByLead = [];
        foreach ($events as $event) {
            $raw = $event->raw ?? [];
            $entityId = (string) ($raw['entity_id'] ?? '');
            if (!isset($leadCurrentStatus[$entityId])) {
                continue;
            }
            $afterPipeline = (int) ($raw['value_after'][0]['lead_status']['pipeline_id'] ?? 0);
            if (!in_array($afterPipeline, $pipelineIdSet, true)) {
                continue;
            }
            $eventsByLead[$entityId][] = [
                'status_id' => (int) ($raw['value_after'][0]['lead_status']['id'] ?? 0),
                'at' => $event->entity_created_at,
            ];
        }

        $stageDurationTotals = [];
        $stageDurationCounts = [];
        $stageExits = [];

        foreach ($eventsByLead as $transitions) {
            usort($transitions, fn (array $a, array $b): int => $a['at']->timestamp <=> $b['at']->timestamp);
            $count = count($transitions);

            for ($i = 0; $i < $count - 1; $i++) {
                $fromStatus = $transitions[$i]['status_id'];
                $toStatus = $transitions[$i + 1]['status_id'];
                $seconds = $transitions[$i + 1]['at']->diffInSeconds($transitions[$i]['at'], true);

                $stageDurationTotals[$fromStatus] = ($stageDurationTotals[$fromStatus] ?? 0) + $seconds;
                $stageDurationCounts[$fromStatus] = ($stageDurationCounts[$fromStatus] ?? 0) + 1;

                $stageExits[$fromStatus] ??= ['success' => 0, 'fail' => 0, 'other' => 0, 'total' => 0];
                $stageExits[$fromStatus]['total']++;
                if ($toStatus === 142) {
                    $stageExits[$fromStatus]['success']++;
                } elseif ($toStatus === 143) {
                    $stageExits[$fromStatus]['fail']++;
                } else {
                    $stageExits[$fromStatus]['other']++;
                }
            }
        }

        $rows = $statuses->map(function ($status) use ($funnelCounts, $totalLeads, $stageDurationTotals, $stageDurationCounts, $stageExits): array {
            $sid = $status->amo_status_id;
            $exits = $stageExits[$sid] ?? ['success' => 0, 'fail' => 0, 'other' => 0, 'total' => 0];
            $durationCount = $stageDurationCounts[$sid] ?? 0;

            return [
                'status_id' => $sid,
                'name' => $status->name,
                'funnel_count' => $funnelCounts[$sid] ?? 0,
                'funnel_rate' => $totalLeads > 0 ? round(($funnelCounts[$sid] ?? 0) / $totalLeads * 100, 1) : 0.0,
                'avg_seconds_in_stage' => $durationCount > 0 ? (int) round($stageDurationTotals[$sid] / $durationCount) : null,
                'transitions_observed' => $exits['total'],
                'exit_success_count' => $exits['success'],
                'exit_fail_count' => $exits['fail'],
                'exit_other_count' => $exits['other'],
                'exit_success_rate' => $exits['total'] > 0 ? round($exits['success'] / $exits['total'] * 100, 1) : 0.0,
                'exit_fail_rate' => $exits['total'] > 0 ? round($exits['fail'] / $exits['total'] * 100, 1) : 0.0,
            ];
        })->values()->all();

        return [
            'pipeline_found' => true,
            'pipeline_name' => $pipelineName,
            'total_count' => $totalLeads,
            'rows' => $rows,
        ];
    }

    /**
     * Drill-down lead list behind one funnel cell.
     *
     * $mode 'reached': leads that reached at least $statusId (same rule as the funnel
     * count — exact match for the terminal 142/143 pair, "sort order at least this far"
     * for every other stage).
     * $mode 'success'|'fail'|'other': leads with an observed lead_status_changed
     * transition FROM $statusId TO 142 / 143 / anything else, matching one row's
     * exit_success_count / exit_fail_count / exit_other_count.
     */
    public function managerPipelineFunnelLeads(AmoAccount $account, ?Carbon $from, ?Carbon $to, int $statusId, string $mode, string $managerName = '', int $limit = 300, array $config = []): array
    {
        set_time_limit(120);

        [$pipelineIds] = $this->managerPipelineResolve($account);

        $leads = [];
        $total = 0;

        if ($pipelineIds->isNotEmpty()) {
            $leadRows = CrmEntitySnapshot::query()
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->whereIn('pipeline_id', $pipelineIds)
                ->tap(fn (Builder $query) => $this->scopeManagerPipelineTeam($query, $account, $config))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->get(['external_id', 'name', 'status_id', 'entity_created_at', 'responsible_user_id']);

            if ($managerName !== '') {
                $users = AmoUsersSnapshot::query()->where('amo_account_id', $account->id)->get()->keyBy('amo_user_id');
                $normalisedManager = mb_strtolower(trim($managerName));
                $leadRows = $leadRows->filter(function ($lead) use ($users, $normalisedManager): bool {
                    $responsibleId = (int) ($lead->responsible_user_id ?? 0);
                    $leadManager = mb_strtolower(trim($users->get($responsibleId)?->name ?? 'Без ответственного'));

                    return $leadManager === $normalisedManager;
                })->values();
            }

            if ($mode === 'visited') {
                // Matches buildManagerPipelineStats: the per-manager stage table only
                // covers closed deals (142/143), so its drill-down must too.
                $leadRows = $leadRows->filter(fn ($lead): bool => in_array((int) $lead->status_id, [142, 143], true))->values();
            }

            $leadCurrentStatus = $leadRows->mapWithKeys(fn ($lead): array => [(string) $lead->external_id => (int) $lead->status_id])->all();
            $leadMeta = $leadRows->keyBy(fn ($lead): string => (string) $lead->external_id);

            if ($mode === 'reached') {
                $sortByStatus = CrmPipelineStatusSnapshot::query()
                    ->where('amo_account_id', $account->id)
                    ->whereIn('amo_pipeline_id', $pipelineIds)
                    ->pluck('sort', 'amo_status_id')
                    ->all();
                $targetSort = $sortByStatus[$statusId] ?? 0;

                $matchingIds = collect($leadCurrentStatus)
                    ->filter(fn (int $sid): bool => in_array($statusId, [142, 143], true)
                        ? $sid === $statusId
                        : ($sortByStatus[$sid] ?? 0) >= $targetSort)
                    ->keys();
            } elseif ($mode === 'visited') {
                $visitedByLead = $this->visitedStatusesByLead($account, $pipelineIds);

                $matchingIds = collect($leadCurrentStatus)
                    ->filter(fn (int $sid, string $entityId): bool => $sid === $statusId || isset($visitedByLead[$entityId][$statusId]))
                    ->keys();
            } else {
                $pipelineIdSet = $pipelineIds->all();
                $events = CrmEntitySnapshot::query()
                    ->select(['entity_created_at', 'raw'])
                    ->where('amo_account_id', $account->id)
                    ->where('entity_type', 'events')
                    ->where('event_type', 'lead_status_changed')
                    ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                    ->get();

                $eventsByLead = [];
                foreach ($events as $event) {
                    $raw = $event->raw ?? [];
                    $entityId = (string) ($raw['entity_id'] ?? '');
                    if (!isset($leadCurrentStatus[$entityId])) {
                        continue;
                    }
                    $afterPipeline = (int) ($raw['value_after'][0]['lead_status']['pipeline_id'] ?? 0);
                    if (!in_array($afterPipeline, $pipelineIdSet, true)) {
                        continue;
                    }
                    $eventsByLead[$entityId][] = [
                        'status_id' => (int) ($raw['value_after'][0]['lead_status']['id'] ?? 0),
                        'at' => $event->entity_created_at,
                    ];
                }

                $matchingIds = collect();
                foreach ($eventsByLead as $entityId => $transitions) {
                    usort($transitions, fn (array $a, array $b): int => $a['at']->timestamp <=> $b['at']->timestamp);
                    $count = count($transitions);

                    for ($i = 0; $i < $count - 1; $i++) {
                        if ($transitions[$i]['status_id'] !== $statusId) {
                            continue;
                        }
                        $toStatus = $transitions[$i + 1]['status_id'];
                        $matches = match ($mode) {
                            'success' => $toStatus === 142,
                            'fail' => $toStatus === 143,
                            'other' => $toStatus !== 142 && $toStatus !== 143,
                            default => false,
                        };
                        if ($matches) {
                            $matchingIds->push($entityId);
                            break;
                        }
                    }
                }
            }

            $total = $matchingIds->count();
            foreach ($matchingIds->take($limit) as $id) {
                $meta = $leadMeta->get($id);
                if ($meta === null) {
                    continue;
                }
                $leads[] = [
                    'id' => $meta->external_id,
                    'name' => $meta->name ?: 'Без названия',
                    'created_at' => $meta->entity_created_at?->toDateString(),
                ];
            }
        }

        return ['leads' => $leads, 'total' => $total, 'limited' => $total > $limit, 'limit' => $limit];
    }

    private function managerPipelineFunnelCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config = []): string
    {
        $version = $this->leadReportCacheVersion($account, [], isset($config['manager_team_id']) ? ['status_id', 'responsible_user_id'] : ['status_id'], [], true);

        return implode(':', [
            'amo_manager_pipeline_funnel',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            ...$this->managerPipelineTeamCacheSuffix($account, $config),
        ]);
    }

    public function massRecruitmentFunnel(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null): array
    {
        return Cache::remember(
            $this->massRecruitmentFunnelCacheKey($account, $from, $to),
            now()->addMinutes(10),
            fn (): array => $this->buildMassRecruitmentFunnel($account, $from, $to),
        );
    }

    /**
     * Per-stage funnel for the "Массовый подбор" pipeline: how many deals *actually
     * visited* each stage (including both reserved terminal statuses — success and
     * closed-not-realized), as a percentage of the period's total. Built from real
     * lead_status_changed transition history via massRecruitmentEventData(), unioned
     * with each lead's current status (always accurate, even with no event history) —
     * not the sort-order "reached at least this far" approximation used elsewhere.
     *
     * Only closed deals (142 "Встал в график" / 143 "Закрыто и не реализовано") count —
     * matching managerPipelineStats()'s scoping — so total_count always equals
     * success + closed-fail; deals still in progress aren't included at all.
     *
     * Unlike the "Менеджеры подбор" reports, no reliable-from cutoff is applied here: this
     * pipeline's event history has no known unreliable window. It does, however, currently
     * stop entirely on `events_synced_through` (lead_status_changed events for this account
     * were last synced then) — deals that changed stage after that date only count at their
     * current stage until the next full events sync.
     */
    private function buildMassRecruitmentFunnel(AmoAccount $account, ?Carbon $from, ?Carbon $to): array
    {
        // The events table has no usable index for its JSON event-type field (~780k
        // rows/account) — a cold, uncached run of the two scans below (visited statuses +
        // events-synced-through) can take 20-30s+ each on a wide date range, well past
        // PHP's default 30s limit. Both are cached afterward (10 min / 1 day), so this
        // only matters for the first hit.
        set_time_limit(120);

        $pipelineIds = $this->massRecruitmentPipelineIds($account);

        $pipelineFound = $pipelineIds->isNotEmpty();
        $pipelineName = $pipelineFound
            ? (string) CrmPipelineSnapshot::query()->where('amo_account_id', $account->id)->whereIn('amo_pipeline_id', $pipelineIds)->value('name')
            : self::SHIFT_DATE_PIPELINE_NAME;

        if (!$pipelineFound) {
            return ['pipeline_found' => false, 'pipeline_name' => $pipelineName, 'total_count' => 0, 'events_synced_through' => null, 'rows' => []];
        }

        $statuses = CrmPipelineStatusSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereIn('amo_pipeline_id', $pipelineIds)
            ->orderBy('sort')
            ->get(['amo_status_id', 'name', 'sort']);

        $leadCurrentStatus = [];
        CrmEntitySnapshot::query()
            ->select(['id', 'external_id', 'status_id'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->whereIn('pipeline_id', $pipelineIds)
            // Only closed deals (142/143) — see class docblock above.
            ->whereIn('status_id', [142, 143])
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
            ->orderBy('id')
            ->chunkById(500, function ($leads) use (&$leadCurrentStatus): void {
                foreach ($leads as $lead) {
                    $leadCurrentStatus[(string) $lead->external_id] = (int) $lead->status_id;
                }
            });

        $totalLeads = count($leadCurrentStatus);
        // Safe to bound by $from, not unfiltered: every lead in $leadCurrentStatus was
        // created at/after $from, so none of its status-change events can predate that —
        // this turns an unindexed full scan of the events table into one that can use the
        // (amo_account_id, entity_type, entity_created_at) index.
        [$visitedByLead, $transitionsByLead] = $this->massRecruitmentEventData($account, $pipelineIds, $from);
        $eventsSyncedThrough = $this->leadStatusEventsSyncedThrough($account);

        // How many deals moved directly from a stage into 143 ("Закрыто и не
        // реализовано") — the very next observed transition after being on that stage,
        // not just "currently at 143 after having visited it at some point".
        $exitToNotRealized = [];
        foreach ($transitionsByLead as $entityId => $transitions) {
            if (!isset($leadCurrentStatus[$entityId])) {
                continue;
            }
            $count = count($transitions);
            for ($i = 0; $i < $count - 1; $i++) {
                if ($transitions[$i + 1]['status_id'] === 143) {
                    $fromStatus = $transitions[$i]['status_id'];
                    $exitToNotRealized[$fromStatus] = ($exitToNotRealized[$fromStatus] ?? 0) + 1;
                }
            }
        }

        $rows = $statuses->map(function ($status) use ($leadCurrentStatus, $visitedByLead, $totalLeads, $exitToNotRealized): array {
            $sid = $status->amo_status_id;
            $count = 0;
            foreach ($leadCurrentStatus as $entityId => $currentStatusId) {
                if ($currentStatusId === $sid || isset($visitedByLead[$entityId][$sid])) {
                    $count++;
                }
            }
            $exitCount = $exitToNotRealized[$sid] ?? 0;

            return [
                'status_id' => $sid,
                'name' => $status->name,
                'count' => $count,
                'percent' => $totalLeads > 0 ? round($count / $totalLeads * 100, 1) : 0.0,
                'exit_not_realized_count' => $exitCount,
                'exit_not_realized_percent' => $totalLeads > 0 ? round($exitCount / $totalLeads * 100, 1) : 0.0,
            ];
        })->values()->all();

        return [
            'pipeline_found' => true,
            'pipeline_name' => $pipelineName,
            'total_count' => $totalLeads,
            'events_synced_through' => $eventsSyncedThrough ? Carbon::parse($eventsSyncedThrough)->toDateString() : null,
            'rows' => $rows,
        ];
    }

    /**
     * Drill-down lead list behind one "Массовый подбор" funnel cell.
     *
     * $mode 'visited' (default): deals that visited $statusId (current status, or an
     * observed lead_status_changed transition through it).
     * $mode 'exit_not_realized': deals whose next observed transition after $statusId
     * was directly into 143 ("Закрыто и не реализовано") — matches exit_not_realized_count.
     */
    public function massRecruitmentFunnelLeads(AmoAccount $account, ?Carbon $from, ?Carbon $to, int $statusId, string $mode = 'visited', int $limit = 300): array
    {
        // Same unindexed-scan cost as buildMassRecruitmentFunnel() above, and this
        // drill-down is never cached (matches every other funnel-cell modal in this file).
        set_time_limit(120);

        $pipelineIds = $this->massRecruitmentPipelineIds($account);

        $leads = [];
        $total = 0;

        if ($pipelineIds->isNotEmpty()) {
            $leadRows = CrmEntitySnapshot::query()
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->whereIn('pipeline_id', $pipelineIds)
                // Matches buildMassRecruitmentFunnel()'s scoping to closed deals only.
                ->whereIn('status_id', [142, 143])
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->get(['external_id', 'name', 'status_id', 'entity_created_at']);

            [$visitedByLead, $transitionsByLead] = $this->massRecruitmentEventData($account, $pipelineIds, $from);

            if ($mode === 'exit_not_realized') {
                $matchingIds = [];
                foreach ($transitionsByLead as $entityId => $transitions) {
                    $count = count($transitions);
                    for ($i = 0; $i < $count - 1; $i++) {
                        if ($transitions[$i]['status_id'] === $statusId && $transitions[$i + 1]['status_id'] === 143) {
                            $matchingIds[$entityId] = true;
                            break;
                        }
                    }
                }
                $matching = $leadRows->filter(fn ($lead): bool => isset($matchingIds[(string) $lead->external_id]));
            } else {
                $matching = $leadRows->filter(fn ($lead): bool => (int) $lead->status_id === $statusId
                    || isset($visitedByLead[(string) $lead->external_id][$statusId]));
            }

            $total = $matching->count();
            foreach ($matching->take($limit) as $lead) {
                $leads[] = [
                    'id' => $lead->external_id,
                    'name' => $lead->name ?: 'Без названия',
                    'created_at' => $lead->entity_created_at?->toDateString(),
                ];
            }
        }

        return ['leads' => $leads, 'total' => $total, 'limited' => $total > $limit, 'limit' => $limit];
    }

    /**
     * Latest entity_created_at across every lead_status_changed event for the account.
     * Backed by the generated event_type column + ces_account_type_eventtype_created
     * index (MySQL answers this via "Select tables optimized away" — no row scan at
     * all), so still cheap uncached; kept cached anyway (a day, keyed on the dashboard
     * events cache version so a real resync invalidates it immediately) since there's no
     * reason to hit the DB for a value that only changes on resync.
     */
    private function leadStatusEventsSyncedThrough(AmoAccount $account): ?string
    {
        $version = $this->dashboardCacheVersion($account, 'events');

        return Cache::remember(
            "amo_lead_status_events_synced_through:{$account->id}:{$version}",
            now()->addDay(),
            fn (): ?string => CrmEntitySnapshot::query()
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'events')
                ->where('event_type', 'lead_status_changed')
                ->max('entity_created_at'),
        );
    }

    /**
     * Pipelines whose lead_status_changed events some report reads: "Массовый подбор"
     * (stage funnel) and "Менеджеры подбор" (manager pipeline reports), matched by name
     * the same way those reports do. The events sync keeps only status changes that
     * touch one of these, so every other pipeline's stage moves aren't stored at all.
     *
     * @return list<int>
     */
    public function leadStatusEventPipelineIds(AmoAccount $account): array
    {
        return CrmPipelineSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where(fn ($query) => $query
                ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower(self::SHIFT_DATE_PIPELINE_NAME).'%'])
                ->orWhereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower(self::MANAGER_PIPELINE_NAME).'%']))
            ->pluck('amo_pipeline_id')
            ->map(fn ($pipelineId): int => (int) $pipelineId)
            ->values()
            ->all();
    }

    /**
     * amoCRM account 2 (anyservice) has two pipelines named "Массовый подбор" — one
     * live (all leads and recent activity) and one stale near-duplicate with zero
     * leads but its own copy of every status, including the two reserved terminal
     * ones (142/143). A plain name-LIKE match merges both, producing duplicate rows
     * (two "Встал в график" stages, plus a batch of always-zero stages from the
     * stale pipeline) in the funnel table — so this excludes any matched pipeline
     * that has never had a single lead.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function massRecruitmentPipelineIds(AmoAccount $account): \Illuminate\Support\Collection
    {
        return CrmPipelineSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower(self::SHIFT_DATE_PIPELINE_NAME).'%'])
            ->pluck('amo_pipeline_id')
            ->filter(fn (int $pipelineId): bool => CrmEntitySnapshot::query()
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->where('pipeline_id', $pipelineId)
                ->exists())
            ->values();
    }

    /**
     * Single pass over lead_status_changed events for the given "Массовый подбор"
     * pipeline(s): builds both the per-lead visited-status membership set (same
     * shape/semantics as visitedStatusesByLead()) and, from the same rows, each lead's
     * status history ordered by time — used to count deals that moved directly from a
     * stage into 143. Kept as one query instead of two separate scans of the same
     * events table.
     *
     * @return array{0: array<string, array<int, true>>, 1: array<string, array<int, array{status_id: int, at: Carbon}>>}
     */
    private function massRecruitmentEventData(AmoAccount $account, \Illuminate\Support\Collection $pipelineIds, ?Carbon $from): array
    {
        $pipelineIdSet = $pipelineIds->all();
        $visited = [];
        $transitions = [];

        CrmEntitySnapshot::query()
            ->select(['entity_created_at', 'raw'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'events')
            ->where('event_type', 'lead_status_changed')
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->get()
            ->each(function ($event) use (&$visited, &$transitions, $pipelineIdSet): void {
                $raw = $event->raw ?? [];
                $entityId = (string) ($raw['entity_id'] ?? '');
                if ($entityId === '') {
                    return;
                }

                $beforeStatus = (int) ($raw['value_before'][0]['lead_status']['id'] ?? 0);
                $beforePipeline = (int) ($raw['value_before'][0]['lead_status']['pipeline_id'] ?? 0);
                if ($beforeStatus > 0 && in_array($beforePipeline, $pipelineIdSet, true)) {
                    $visited[$entityId][$beforeStatus] = true;
                }

                $afterStatus = (int) ($raw['value_after'][0]['lead_status']['id'] ?? 0);
                $afterPipeline = (int) ($raw['value_after'][0]['lead_status']['pipeline_id'] ?? 0);
                if ($afterStatus > 0 && in_array($afterPipeline, $pipelineIdSet, true)) {
                    $visited[$entityId][$afterStatus] = true;
                    $transitions[$entityId][] = ['status_id' => $afterStatus, 'at' => $event->entity_created_at];
                }
            });

        foreach ($transitions as &$leadTransitions) {
            usort($leadTransitions, fn (array $a, array $b): int => $a['at']->timestamp <=> $b['at']->timestamp);
        }
        unset($leadTransitions);

        return [$visited, $transitions];
    }

    private function massRecruitmentFunnelCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to): string
    {
        $version = $this->leadReportCacheVersion($account, [], ['status_id'], [], true);

        return implode(':', [
            'amo_mass_recruitment_funnel',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
        ]);
    }

    public function massRecruitmentLossReasons(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = []): array
    {
        return Cache::remember(
            $this->lossReasonsCacheKey('amo_mass_recruitment_loss_reasons', $account, $from, $to, $config),
            now()->addMinutes(10),
            fn (): array => $this->buildLossReasons($account, $this->massRecruitmentPipelineIds($account), self::SHIFT_DATE_PIPELINE_NAME, $from, $to, $config),
        );
    }

    /**
     * Same "Причины отказа" report as massRecruitmentLossReasons(), for the
     * "Менеджеры подбор" pipeline (manager pipeline dashboard).
     */
    public function managerPipelineLossReasons(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = []): array
    {
        return Cache::remember(
            $this->lossReasonsCacheKey('amo_manager_pipeline_loss_reasons', $account, $from, $to, $config),
            now()->addMinutes(10),
            fn (): array => $this->buildLossReasons($account, $this->managerPipelineResolve($account)[0], self::MANAGER_PIPELINE_NAME, $from, $to, $config),
        );
    }

    /**
     * Breakdown of the "Причины отказа" custom field across the given pipelines' deals
     * closed as 143 ("Закрыто и не реализовано") in the period — matches the funnel
     * table's closed-deals scoping (142 has no rejection reason by definition, so it's
     * excluded rather than always contributing a zero-value row). Deals with the field
     * unset get grouped under a "Без причины" row instead of being dropped.
     */
    private function buildLossReasons(AmoAccount $account, \Illuminate\Support\Collection $pipelineIds, string $fallbackPipelineName, ?Carbon $from, ?Carbon $to, array $config = []): array
    {
        $pipelineFound = $pipelineIds->isNotEmpty();
        $pipelineName = $pipelineFound
            ? (string) CrmPipelineSnapshot::query()->where('amo_account_id', $account->id)->whereIn('amo_pipeline_id', $pipelineIds)->value('name')
            : $fallbackPipelineName;

        if (!$pipelineFound) {
            return ['pipeline_found' => false, 'pipeline_name' => $pipelineName, 'field_found' => false, 'total_count' => 0, 'rows' => []];
        }

        $fieldQuery = CrmCustomFieldSnapshot::query()->where('amo_account_id', $account->id)->where('entity_type', 'leads');
        $field = $this->leadField($fieldQuery, 0, self::LOSS_REASON_FIELD_NAME);
        $fieldId = (int) ($field?->amo_field_id ?? 0);

        if ($field === null) {
            return ['pipeline_found' => true, 'pipeline_name' => $pipelineName, 'field_found' => false, 'total_count' => 0, 'rows' => []];
        }

        $enumIdsByValue = $this->enumIdsByValue($field);
        $locationFields = $this->projectCityVacancyFields($fieldQuery, $config);

        $counts = [];
        // Per-reason project → city → vacancy drill-down, from the same leads as the row.
        $breakdownByKey = [];
        $totalCount = 0;
        CrmEntitySnapshot::query()
            ->select(['id', 'custom_fields_values'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->whereIn('pipeline_id', $pipelineIds)
            ->tap(fn (Builder $query) => $this->scopeManagerPipelineTeam($query, $account, $config))
            ->where('status_id', 143)
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
            ->orderBy('id')
            ->chunkById(500, function ($leads) use (&$counts, &$breakdownByKey, &$totalCount, $fieldId, $enumIdsByValue, $locationFields): void {
                foreach ($leads as $lead) {
                    $totalCount++;
                    $customFields = $lead->custom_fields_values ?? [];
                    $values = $this->recruiterFieldValues($customFields, $fieldId, self::LOSS_REASON_FIELD_NAME, $enumIdsByValue);
                    $reason = trim((string) ($values[0]['value'] ?? ''));

                    $key = $reason !== '' ? $reason : '__none__';
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $breakdownByKey[$key] ??= [];
                    $this->addToLocationBreakdown($breakdownByKey[$key], $this->projectCityVacancyKeys($locationFields, $customFields), ['count' => 1]);
                }
            });

        $rows = collect($counts)
            ->map(fn (int $count, string $key): array => [
                'reason' => $key === '__none__' ? null : $key,
                'name' => $key === '__none__' ? 'Без причины' : $key,
                'count' => $count,
                'percent' => $totalCount > 0 ? round($count / $totalCount * 100, 1) : 0.0,
                'projects' => $this->locationBreakdownList($breakdownByKey[$key] ?? [], 'count'),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();

        return [
            'pipeline_found' => true,
            'pipeline_name' => $pipelineName,
            'field_found' => true,
            'project_field_name' => $locationFields[0]['name'],
            'city_field_name' => $locationFields[1]['name'],
            'vacancy_field_name' => $locationFields[2]['name'],
            'total_count' => $totalCount,
            'rows' => $rows,
        ];
    }

    /**
     * Drill-down lead list behind one "Причины отказа" row. $reason null (or '')
     * matches the "Без причины" row — deals closed as 143 with the field unset.
     */
    public function massRecruitmentLossReasonLeads(
        AmoAccount $account,
        ?Carbon $from,
        ?Carbon $to,
        ?string $reason,
        int $limit = 300,
        array $config = [],
        string $project = '',
        string $city = '',
        string $vacancy = ''
    ): array {
        return $this->lossReasonLeads($account, $this->massRecruitmentPipelineIds($account), $from, $to, $reason, $limit, $config, $project, $city, $vacancy);
    }

    public function managerPipelineLossReasonLeads(
        AmoAccount $account,
        ?Carbon $from,
        ?Carbon $to,
        ?string $reason,
        int $limit = 300,
        array $config = [],
        string $project = '',
        string $city = '',
        string $vacancy = ''
    ): array {
        return $this->lossReasonLeads($account, $this->managerPipelineResolve($account)[0], $from, $to, $reason, $limit, $config, $project, $city, $vacancy);
    }

    private function lossReasonLeads(
        AmoAccount $account,
        \Illuminate\Support\Collection $pipelineIds,
        ?Carbon $from,
        ?Carbon $to,
        ?string $reason,
        int $limit,
        array $config,
        string $project,
        string $city,
        string $vacancy
    ): array {
        $leads = [];
        $total = 0;

        if ($pipelineIds->isNotEmpty()) {
            $fieldQuery = CrmCustomFieldSnapshot::query()->where('amo_account_id', $account->id)->where('entity_type', 'leads');
            $field = $this->leadField($fieldQuery, 0, self::LOSS_REASON_FIELD_NAME);
            $fieldId = (int) ($field?->amo_field_id ?? 0);
            $enumIdsByValue = $field !== null ? $this->enumIdsByValue($field) : [];
            $wantReason = trim((string) $reason);
            $locationFields = $this->projectCityVacancyFields($fieldQuery, $config);

            $leadRows = CrmEntitySnapshot::query()
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->whereIn('pipeline_id', $pipelineIds)
                ->tap(fn (Builder $query) => $this->scopeManagerPipelineTeam($query, $account, $config))
                ->where('status_id', 143)
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->get(['external_id', 'name', 'entity_created_at', 'custom_fields_values']);

            $matching = $leadRows->filter(function ($lead) use ($fieldId, $enumIdsByValue, $wantReason, $locationFields, $project, $city, $vacancy): bool {
                $customFields = $lead->custom_fields_values ?? [];
                $values = $this->recruiterFieldValues($customFields, $fieldId, self::LOSS_REASON_FIELD_NAME, $enumIdsByValue);
                $leadReason = trim((string) ($values[0]['value'] ?? ''));

                return ($wantReason === '' ? $leadReason === '' : $leadReason === $wantReason)
                    && $this->matchesLocation($locationFields, $customFields, $project, $city, $vacancy);
            });

            $total = $matching->count();
            foreach ($matching->take($limit) as $lead) {
                $leads[] = [
                    'id' => $lead->external_id,
                    'name' => $lead->name ?: 'Без названия',
                    'created_at' => $lead->entity_created_at?->toDateString(),
                ];
            }
        }

        return ['leads' => $leads, 'total' => $total, 'limited' => $total > $limit, 'limit' => $limit];
    }

    private function lossReasonsCacheKey(string $prefix, AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config = []): string
    {
        $version = $this->leadReportCacheVersion(
            $account,
            [...$config, 'pipeline_id' => 0],
            isset($config['manager_team_id']) ? ['status_id', 'responsible_user_id'] : ['status_id'],
            [
                self::LOSS_REASON_FIELD_NAME,
                'project' => self::PROJECT_FIELD_NAME,
                'city' => self::CITY_FIELD_NAME,
                'vacancy' => self::VACANCY_FIELD_NAME,
            ],
        );

        return implode(':', [
            $prefix,
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            data_get($config, 'project_field_id') ?: data_get($config, 'project_field_name', self::PROJECT_FIELD_NAME),
            data_get($config, 'city_field_id') ?: data_get($config, 'city_field_name', self::CITY_FIELD_NAME),
            data_get($config, 'vacancy_field_id') ?: data_get($config, 'vacancy_field_name', self::VACANCY_FIELD_NAME),
            ...$this->managerPipelineTeamCacheSuffix($account, $config),
        ]);
    }

    public function projectCityVacancyLeads(
        AmoAccount $account,
        ?Carbon $from,
        ?Carbon $to,
        array $config,
        string $projectFilter,
        string $cityFilter,
        string $vacancyFilter,
        string $sourceFilter = '',
        string $teamFilter = '',
        int $recruiterEnumId = 0,
        bool $managerRequired = true,
        int $statusId = 0,
        int $limit = 200,
        string $timezone = 'UTC'
    ): array {
        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');

        $recruiterField = $this->leadField($fieldQuery, (int) data_get($config, 'recruiter_field_id', 0), (string) (data_get($config, 'recruiter_field_name') ?: self::RECRUITER_FIELD_NAME));
        $managerField = $this->leadField($fieldQuery, (int) data_get($config, 'manager_field_id', 0), (string) (data_get($config, 'manager_field_name') ?: self::MANAGER_FIELD_NAME));
        $teamField = $this->leadField($fieldQuery, (int) data_get($config, 'team_field_id', 0), (string) (data_get($config, 'team_field_name') ?: self::TEAM_FIELD_NAME));
        $projectField = $this->leadField($fieldQuery, (int) data_get($config, 'project_field_id', 0), (string) (data_get($config, 'project_field_name') ?: self::PROJECT_FIELD_NAME));
        $cityField = $this->leadField($fieldQuery, (int) data_get($config, 'city_field_id', 0), (string) (data_get($config, 'city_field_name') ?: self::CITY_FIELD_NAME));
        $vacancyField = $this->leadField($fieldQuery, (int) data_get($config, 'vacancy_field_id', 0), (string) (data_get($config, 'vacancy_field_name') ?: self::VACANCY_FIELD_NAME));
        $sourceField = $this->leadField($fieldQuery, (int) data_get($config, 'source_field_id', 0), (string) (data_get($config, 'source_field_name') ?: self::SOURCE_FIELD_NAME));

        $recruiterEnumIdsByValue = $recruiterField ? $this->enumIdsByValue($recruiterField) : [];
        $managerEnumIdsByValue = $managerField ? $this->enumIdsByValue($managerField) : [];
        $teamEnumIdsByValue = $teamField ? $this->enumIdsByValue($teamField) : [];
        $projectEnumIdsByValue = $projectField ? $this->enumIdsByValue($projectField) : [];
        $cityEnumIdsByValue = $cityField ? $this->enumIdsByValue($cityField) : [];
        $vacancyEnumIdsByValue = $vacancyField ? $this->enumIdsByValue($vacancyField) : [];
        $sourceEnumIdsByValue = $sourceField ? $this->enumIdsByValue($sourceField) : [];

        $leads = [];
        $total = 0;
        $useCustomDateFields = (bool) data_get($config, 'use_custom_date_fields', false);
        $transferDateFieldId = (int) data_get($config, 'transfer_date_field_id', self::TRANSFER_DATE_FIELD_ID);
        $fromDate = $from?->toDateString();
        $toDate = $to?->toDateString();

        CrmEntitySnapshot::query()
            ->select(['id', 'external_id', 'name', 'entity_created_at', 'custom_fields_values'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
            ->when($statusId > 0, fn ($q) => $q->where('status_id', $statusId))
            ->when(!$useCustomDateFields && $from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->when(!$useCustomDateFields && $to, fn ($q) => $q->where('entity_created_at', '<=', $to))
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$leads, &$total, $limit, $recruiterField, $managerField, $teamField, $projectField, $cityField, $vacancyField, $sourceField, $recruiterEnumIdsByValue, $managerEnumIdsByValue, $teamEnumIdsByValue, $projectEnumIdsByValue, $cityEnumIdsByValue, $vacancyEnumIdsByValue, $sourceEnumIdsByValue, $projectFilter, $cityFilter, $vacancyFilter, $sourceFilter, $teamFilter, $recruiterEnumId, $managerRequired, $useCustomDateFields, $transferDateFieldId, $fromDate, $toDate, $timezone): void {
                foreach ($chunk as $lead) {
                    $customFields = $lead->custom_fields_values ?? [];
                    $transferDate = null;

                    if ($useCustomDateFields) {
                        $managerFieldId = (int) ($managerField?->amo_field_id ?? 0);
                        $transferDate = $this->transferEffectiveDate($customFields, $transferDateFieldId, $managerFieldId, self::MANAGER_FIELD_NAME, $managerEnumIdsByValue, $lead->entity_created_at, $timezone);
                        if (!$this->dateInPeriod($transferDate, $fromDate, $toDate)) {
                            continue;
                        }
                    }

                    // Recruiter must be set
                    $leadRecruiterIds = $recruiterField !== null
                        ? $this->recruiterEnumIds($customFields, (int) $recruiterField->amo_field_id, $recruiterField->name, $recruiterEnumIdsByValue)
                        : [];

                    if ($recruiterField !== null && $leadRecruiterIds === []) {
                        continue;
                    }

                    if ($recruiterEnumId > 0 && !in_array($recruiterEnumId, $leadRecruiterIds, true)) {
                        continue;
                    }

                    // In dev mode, "transferred" is determined by the transfer date field — manager presence is irrelevant
                    if (!$useCustomDateFields && $managerRequired && $managerField !== null && ! $this->fieldHasAnyValue($customFields, (int) $managerField->amo_field_id, $managerField->name, $managerEnumIdsByValue)) {
                        continue;
                    }

                    $cityValues = $cityField
                        ? $this->fieldValueLabels($customFields, (int) $cityField->amo_field_id, $cityField->name, $cityEnumIdsByValue)
                        : [];

                    if ($cityFilter !== '') {
                        $matchesCity = $cityFilter === '—'
                            ? $cityValues === []
                            : in_array($cityFilter, $cityValues, true);
                        if (!$matchesCity) {
                            continue;
                        }
                    }

                    $projectValues = $projectField
                        ? $this->fieldValueLabels($customFields, (int) $projectField->amo_field_id, $projectField->name, $projectEnumIdsByValue)
                        : [];

                    $matchesProject = $projectFilter === 'Без проекта'
                        ? $projectValues === []
                        : ($projectFilter === '' || in_array($projectFilter, $projectValues, true));

                    if (!$matchesProject) {
                        continue;
                    }

                    if ($vacancyFilter !== '') {
                        $vacancyValues = $vacancyField
                            ? $this->fieldValueLabels($customFields, (int) $vacancyField->amo_field_id, $vacancyField->name, $vacancyEnumIdsByValue)
                            : [];

                        $matchesVacancy = $vacancyFilter === '—'
                            ? $vacancyValues === []
                            : in_array($vacancyFilter, $vacancyValues, true);

                        if (!$matchesVacancy) {
                            continue;
                        }
                    }

                    if ($sourceFilter !== '') {
                        $sourceValues = $sourceField
                            ? $this->fieldValueLabels($customFields, (int) $sourceField->amo_field_id, $sourceField->name, $sourceEnumIdsByValue)
                            : [];

                        $matchesSource = $sourceFilter === '—'
                            ? $sourceValues === []
                            : in_array($sourceFilter, $sourceValues, true);

                        if (!$matchesSource) {
                            continue;
                        }
                    }

                    if ($teamFilter !== '') {
                        $teamValues = $teamField
                            ? $this->fieldValueLabels($customFields, (int) $teamField->amo_field_id, $teamField->name, $teamEnumIdsByValue)
                            : [];

                        $matchesTeam = $teamFilter === '—'
                            ? $teamValues === []
                            : in_array($teamFilter, $teamValues, true);

                        if (!$matchesTeam) {
                            continue;
                        }
                    }

                    $total++;
                    if (count($leads) < $limit) {
                        $leads[] = [
                            'id' => $lead->external_id,
                            'name' => $lead->name ?: 'Без названия',
                            'created_at' => $lead->entity_created_at?->toDateString(),
                            'transfer_date' => $transferDate?->toDateString(),
                        ];
                    }
                }
            });

        return [
            'leads' => $leads,
            'total' => $total,
            'limited' => $total > $limit,
            'limit' => $limit,
        ];
    }

    /**
     * Lead list for the manager-leads report drill-down popup. $managerEnumId = 0 means
     * the "Менеджер не указан" bucket (transferred per the transfer-date field, but the
     * "Менеджер" field is currently empty) — mirrors the cohort logic in
     * buildManagerLeadDistribution() exactly, so the counts always match.
     */
    public function managerLeads(
        AmoAccount $account,
        ?Carbon $from,
        ?Carbon $to,
        array $config,
        int $managerEnumId,
        bool $scheduledOnly = false,
        int $limit = 200,
        string $timezone = 'UTC',
        string $project = '',
        string $city = '',
        string $vacancy = ''
    ): array {
        $managerFieldId = (int) data_get($config, 'manager_field_id', 0);
        $managerFieldName = (string) (data_get($config, 'manager_field_name') ?: self::MANAGER_FIELD_NAME);
        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        $successStatusId = (int) data_get($config, 'success_status_id', 0);

        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');

        $managerField = $managerFieldId > 0
            ? (clone $fieldQuery)->where('amo_field_id', $managerFieldId)->first()
            : (clone $fieldQuery)->where('name', $managerFieldName)->first();

        if ($managerField === null) {
            return ['leads' => [], 'total' => 0, 'limited' => false, 'limit' => $limit];
        }

        $managerEnumIdsByValue = $this->enumIdsByValue($managerField);
        $managerFieldIdInt = (int) $managerField->amo_field_id;
        $locationFields = $this->projectCityVacancyFields($fieldQuery, $config);
        $matchesLocation = fn (array $customFields): bool => $this->matchesLocation($locationFields, $customFields, $project, $city, $vacancy);

        $leads = [];
        $total = 0;
        $useCustomDateFields = (bool) data_get($config, 'use_custom_date_fields', false);

        if (!$useCustomDateFields) {
            // The "Менеджер не указан" bucket only exists in dev mode (it relies on the
            // transfer-date field being independent from the manager field); in prod mode
            // a lead is only ever "transferred" when the manager field itself is filled.
            if ($managerEnumId === 0) {
                return ['leads' => [], 'total' => 0, 'limited' => false, 'limit' => $limit];
            }

            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'name', 'status_id', 'entity_created_at', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($chunk) use (&$leads, &$total, $limit, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue, $managerEnumId, $scheduledOnly, $successStatusId, $matchesLocation): void {
                    foreach ($chunk as $lead) {
                        $customFields = $lead->custom_fields_values ?? [];
                        $managerEnumIds = $this->recruiterEnumIds($customFields, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue);

                        if (!in_array($managerEnumId, $managerEnumIds, true)) {
                            continue;
                        }

                        if ($scheduledOnly && (int) $lead->status_id !== $successStatusId) {
                            continue;
                        }

                        if (!$matchesLocation($customFields)) {
                            continue;
                        }

                        $total++;
                        if (count($leads) < $limit) {
                            $leads[] = [
                                'id' => $lead->external_id,
                                'name' => $lead->name ?: 'Без названия',
                                'created_at' => $lead->entity_created_at?->toDateString(),
                            ];
                        }
                    }
                });

            return ['leads' => $leads, 'total' => $total, 'limited' => $total > $limit, 'limit' => $limit];
        }

        $transferDateFieldId = (int) data_get($config, 'transfer_date_field_id', self::TRANSFER_DATE_FIELD_ID);
        $fromDate = $from?->toDateString();
        $toDate = $to?->toDateString();

        CrmEntitySnapshot::query()
            ->select(['id', 'external_id', 'name', 'status_id', 'entity_created_at', 'custom_fields_values'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$leads, &$total, $limit, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue, $transferDateFieldId, $fromDate, $toDate, $timezone, $managerEnumId, $scheduledOnly, $successStatusId, $matchesLocation): void {
                foreach ($chunk as $lead) {
                    $customFields = $lead->custom_fields_values ?? [];
                    $managerEnumIds = $this->recruiterEnumIds($customFields, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue);

                    $transferDate = $this->transferEffectiveDate($customFields, $transferDateFieldId, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue, $lead->entity_created_at, $timezone);

                    if (!$this->dateInPeriod($transferDate, $fromDate, $toDate)) {
                        continue;
                    }

                    $matches = $managerEnumId === 0
                        ? $managerEnumIds === []
                        : in_array($managerEnumId, $managerEnumIds, true);

                    if (!$matches) {
                        continue;
                    }

                    if ($scheduledOnly && (int) $lead->status_id !== $successStatusId) {
                        continue;
                    }

                    if (!$matchesLocation($customFields)) {
                        continue;
                    }

                    $total++;
                    if (count($leads) < $limit) {
                        $leads[] = [
                            'id' => $lead->external_id,
                            'name' => $lead->name ?: 'Без названия',
                            'created_at' => $lead->entity_created_at?->toDateString(),
                        ];
                    }
                }
            });

        return ['leads' => $leads, 'total' => $total, 'limited' => $total > $limit, 'limit' => $limit];
    }

    public function recruiterLeadDistributionDiagnostics(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = []): array
    {
        $fieldId = (int) data_get($config, 'recruiter_field_id', 0);
        $fieldName = (string) (data_get($config, 'recruiter_field_name') ?: self::RECRUITER_FIELD_NAME);
        $managerFieldId = (int) data_get($config, 'manager_field_id', 0);
        $managerFieldName = (string) (data_get($config, 'manager_field_name') ?: self::MANAGER_FIELD_NAME);
        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        $pipelineName = data_get($config, 'pipeline_name');
        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');
        $field = $fieldId > 0
            ? (clone $fieldQuery)->where('amo_field_id', $fieldId)->first()
            : (clone $fieldQuery)->where('name', $fieldName)->first();
        $enumIdsByValue = collect($field?->enums ?? [])
            ->filter(fn (array $enum): bool => isset($enum['id']) && isset($enum['value']))
            ->mapWithKeys(fn (array $enum): array => [$this->normaliseRecruiterValue($enum['value']) => (int) $enum['id']])
            ->all();
        $baseLeadsQuery = CrmEntitySnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');
        $periodLeadsQuery = (clone $baseLeadsQuery)
            ->when($from, fn ($query) => $query->where('entity_created_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('entity_created_at', '<=', $to));
        $pipelineLeadsQuery = (clone $periodLeadsQuery)
            ->when($pipelineId > 0, fn ($query) => $query->where('pipeline_id', $pipelineId));
        $pipelineAllTimeQuery = (clone $baseLeadsQuery)
            ->when($pipelineId > 0, fn ($query) => $query->where('pipeline_id', $pipelineId));
        $fieldValues = [];
        $sampleLeads = [];
        $leadsWithField = 0;
        $assignedLeads = 0;
        $scannedLeads = 0;

        $pipelineLeadsQuery
            ->orderBy('id')
            ->chunkById(500, function ($leads) use (&$fieldValues, &$sampleLeads, &$leadsWithField, &$assignedLeads, &$scannedLeads, $field, $fieldName, $enumIdsByValue): void {
                foreach ($leads as $lead) {
                    $scannedLeads++;

                    if ($field === null) {
                        continue;
                    }

                    $values = $this->recruiterFieldValues($lead->custom_fields_values ?? [], (int) $field->amo_field_id, $fieldName, $enumIdsByValue);

                    if ($values === []) {
                        continue;
                    }

                    $leadsWithField++;

                    if (collect($values)->contains(fn (array $value): bool => (int) $value['enum_id'] > 0)) {
                        $assignedLeads++;
                    }

                    foreach ($values as $value) {
                        $key = (int) $value['enum_id'] > 0
                            ? 'enum:'.$value['enum_id']
                            : 'value:'.$this->normaliseRecruiterValue($value['value']);
                        $fieldValues[$key] ??= [
                            'enum_id' => (int) $value['enum_id'] ?: null,
                            'value' => $value['value'],
                            'count' => 0,
                            'matched_enum' => (int) $value['enum_id'] > 0,
                        ];
                        $fieldValues[$key]['count']++;
                    }

                    if (count($sampleLeads) < 10) {
                        $sampleLeads[] = [
                            'id' => $lead->external_id,
                            'name' => $lead->name,
                            'pipeline_id' => $lead->pipeline_id,
                            'status_id' => $lead->status_id,
                            'created_at' => $lead->entity_created_at?->toDateTimeString(),
                            'field_values' => $values,
                        ];
                    }
                }
            });

        return [
            'pipeline_id' => $pipelineId ?: null,
            'pipeline_name' => $pipelineName,
            'field_id' => $field?->amo_field_id,
            'field_name' => $field?->name ?? $fieldName,
            'field_found' => $field !== null,
            'field_type' => $field?->field_type,
            'field_enum_count' => count($field?->enums ?? []),
            'synced_leads_total' => (clone $baseLeadsQuery)->count(),
            'period_leads_total' => (clone $periodLeadsQuery)->count(),
            'pipeline_leads_total' => (clone $pipelineAllTimeQuery)->count(),
            'pipeline_period_leads_total' => $scannedLeads,
            'pipeline_first_lead_created_at' => (clone $pipelineAllTimeQuery)->min('entity_created_at'),
            'pipeline_last_lead_created_at' => (clone $pipelineAllTimeQuery)->max('entity_created_at'),
            'leads_with_field' => $leadsWithField,
            'assigned_leads' => $assignedLeads,
            'field_values' => collect($fieldValues)->sortByDesc('count')->values()->all(),
            'sample_leads' => $sampleLeads,
        ];
    }

    private function buildRecruiterScheduleBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        $pipelineName = data_get($config, 'pipeline_name');
        $successStatusId = (int) data_get($config, 'success_status_id', 0);
        $successStatusName = (string) (data_get($config, 'success_status_name') ?: 'Встал в график');

        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');

        $recruiterField = $this->leadField($fieldQuery, (int) data_get($config, 'recruiter_field_id', 0), (string) (data_get($config, 'recruiter_field_name') ?: self::RECRUITER_FIELD_NAME));
        $managerField = $this->leadField($fieldQuery, (int) data_get($config, 'manager_field_id', 0), (string) (data_get($config, 'manager_field_name') ?: self::MANAGER_FIELD_NAME));

        $recruiterEnumIdsByValue = collect($recruiterField?->enums ?? [])
            ->filter(fn (array $e): bool => isset($e['id']) && isset($e['value']))
            ->mapWithKeys(fn (array $e): array => [$this->normaliseRecruiterValue($e['value']) => (int) $e['id']])
            ->all();

        $managerEnumIdsByValue = collect($managerField?->enums ?? [])
            ->filter(fn (array $e): bool => isset($e['id']) && isset($e['value']))
            ->mapWithKeys(fn (array $e): array => [$this->normaliseRecruiterValue($e['value']) => (int) $e['id']])
            ->all();

        $recruiterNames = collect($recruiterField?->enums ?? [])
            ->filter(fn (array $e): bool => isset($e['id']) && isset($e['value']))
            ->mapWithKeys(fn (array $e): array => [(int) $e['id'] => (string) $e['value']])
            ->all();

        $countsByEnum = [];
        $totalCount = 0;

        $recruiterFieldId = (int) ($recruiterField?->amo_field_id ?? 0);
        $recruiterFieldName = $recruiterField?->name ?? self::RECRUITER_FIELD_NAME;
        $useCustomDateFields = (bool) data_get($config, 'use_custom_date_fields', false);

        if (!$useCustomDateFields) {
            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
                ->when($successStatusId > 0, fn ($q) => $q->where('status_id', $successStatusId))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$countsByEnum, &$totalCount, $recruiterField, $recruiterFieldId, $recruiterFieldName, $recruiterEnumIdsByValue, $managerField, $managerEnumIdsByValue): void {
                    foreach ($leads as $lead) {
                        $customFields = $lead->custom_fields_values ?? [];
                        $rIds = $this->recruiterEnumIds($customFields, $recruiterFieldId, $recruiterFieldName, $recruiterEnumIdsByValue);
                        if ($rIds === [] || !$this->fieldHasAnyValue($customFields, (int) ($managerField?->amo_field_id ?? 0), self::MANAGER_FIELD_NAME, $managerEnumIdsByValue)) {
                            continue;
                        }
                        $totalCount++;
                        $leadId = (string) $lead->external_id;
                        foreach ($rIds as $enumId) {
                            $countsByEnum[$enumId][$leadId] = true;
                        }
                    }
                });
        } else {
            $transferDateFieldId = (int) data_get($config, 'transfer_date_field_id', self::TRANSFER_DATE_FIELD_ID);
            $fromDate = $from?->toDateString();
            $toDate = $to?->toDateString();

            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'name', 'entity_created_at', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
                ->when($successStatusId > 0, fn ($q) => $q->where('status_id', $successStatusId))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$countsByEnum, &$totalCount, $recruiterField, $recruiterFieldId, $recruiterFieldName, $recruiterEnumIdsByValue, $managerField, $managerEnumIdsByValue, $transferDateFieldId, $fromDate, $toDate, $timezone): void {
                    foreach ($leads as $lead) {
                        $customFields = $lead->custom_fields_values ?? [];
                        $rIds = $this->recruiterEnumIds($customFields, $recruiterFieldId, $recruiterFieldName, $recruiterEnumIdsByValue);
                        if ($rIds === []) {
                            continue;
                        }
                        $managerFieldId = (int) ($managerField?->amo_field_id ?? 0);
                        $transferDate = $this->transferEffectiveDate($customFields, $transferDateFieldId, $managerFieldId, self::MANAGER_FIELD_NAME, $managerEnumIdsByValue, $lead->entity_created_at, $timezone);
                        if (!$this->dateInPeriod($transferDate, $fromDate, $toDate)) {
                            continue;
                        }
                        $totalCount++;
                        $leadId = (string) $lead->external_id;
                        foreach ($rIds as $enumId) {
                            $countsByEnum[$enumId][$leadId] = true;
                        }
                    }
                });
        }

        $recruiters = [];
        foreach ($countsByEnum as $enumId => $leadIds) {
            $recruiters[] = [
                'enum_id' => $enumId,
                'name' => $recruiterNames[$enumId] ?? "Рекрутер {$enumId}",
                'schedule_count' => count($leadIds),
            ];
        }

        usort($recruiters, fn (array $a, array $b): int => $b['schedule_count'] <=> $a['schedule_count']);

        return [
            'field_name' => $recruiterField?->name ?? self::RECRUITER_FIELD_NAME,
            'field_found' => $recruiterField !== null,
            'success_status_id' => $successStatusId ?: null,
            'success_status_name' => $successStatusName,
            'pipeline_id' => $pipelineId ?: null,
            'pipeline_name' => $pipelineName,
            'total_count' => $totalCount,
            'recruiters' => $recruiters,
        ];
    }

    private function buildShiftDateLeads(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');

        $shiftDateField = $this->leadField($fieldQuery, (int) data_get($config, 'shift_date_field_id', 0), (string) (data_get($config, 'shift_date_field_name') ?: self::SHIFT_DATE_FIELD_NAME));

        if ($shiftDateField === null) {
            return ['field_found' => false, 'field_name' => self::SHIFT_DATE_FIELD_NAME, 'leads' => []];
        }

        $cityField = $this->leadField($fieldQuery, 0, self::CITY_FIELD_NAME);
        $teamField = $this->leadField($fieldQuery, 0, self::TEAM_FIELD_NAME);
        $managerField = $this->leadField($fieldQuery, 0, self::MANAGER_FIELD_NAME);
        $recruiterField = $this->leadField($fieldQuery, 0, self::RECRUITER_FIELD_NAME);

        $shiftDateFieldId = (int) $shiftDateField->amo_field_id;
        $cityFieldId = (int) ($cityField?->amo_field_id ?? 0);
        $teamFieldId = (int) ($teamField?->amo_field_id ?? 0);
        $managerFieldId = (int) ($managerField?->amo_field_id ?? 0);
        $recruiterFieldId = (int) ($recruiterField?->amo_field_id ?? 0);

        $fromDate = $from?->toDateString();
        $toDate = $to?->toDateString();
        $leads = [];

        $successPipelineIds = CrmPipelineSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower(self::SHIFT_DATE_PIPELINE_NAME) . '%'])
            ->pluck('amo_pipeline_id');

        $successPairs = CrmPipelineStatusSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereIn('amo_pipeline_id', $successPipelineIds)
            ->whereRaw('LOWER(name) LIKE ?', ['%встал в график%'])
            ->get(['amo_pipeline_id', 'amo_status_id'])
            ->map(fn ($status): string => "{$status->amo_pipeline_id}:{$status->amo_status_id}")
            ->flip()
            ->all();

        // Every kept lead below must match $successPairs, whose keys are always
        // "{pipeline from $successPipelineIds}:{status}" — so a lead from any other
        // pipeline can never survive the isset() check further down. Restricting the
        // scan to those pipelines up front is behavior-preserving, not an approximation:
        // without it, this scans every lead the account has ever had (163k+ rows, ~46s)
        // just to discard almost all of them.
        CrmEntitySnapshot::query()
            ->select(['id', 'external_id', 'name', 'pipeline_id', 'status_id', 'custom_fields_values'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->whereIn('pipeline_id', $successPipelineIds)
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$leads, $shiftDateFieldId, $cityFieldId, $teamFieldId, $managerFieldId, $recruiterFieldId, $fromDate, $toDate, $timezone, $successPairs): void {
                foreach ($chunk as $lead) {
                    $customFields = $lead->custom_fields_values ?? [];
                    $shiftDate = $this->customDateFieldValue($customFields, $shiftDateFieldId, $timezone);

                    if ($shiftDate === null || !$this->dateInPeriod($shiftDate, $fromDate, $toDate)) {
                        continue;
                    }

                    if (!isset($successPairs["{$lead->pipeline_id}:{$lead->status_id}"])) {
                        continue;
                    }

                    $leads[] = [
                        'id' => $lead->external_id,
                        'name' => $lead->name ?: 'Без названия',
                        'shift_date' => $shiftDate->toDateString(),
                        'city' => implode(', ', $this->fieldValueLabels($customFields, $cityFieldId, self::CITY_FIELD_NAME, [])) ?: null,
                        'team' => implode(', ', $this->fieldValueLabels($customFields, $teamFieldId, self::TEAM_FIELD_NAME, [])) ?: null,
                        'manager' => implode(', ', $this->fieldValueLabels($customFields, $managerFieldId, self::MANAGER_FIELD_NAME, [])) ?: null,
                        'recruiter' => implode(', ', $this->fieldValueLabels($customFields, $recruiterFieldId, self::RECRUITER_FIELD_NAME, [])) ?: null,
                    ];
                }
            });

        usort($leads, fn (array $a, array $b): int => $b['shift_date'] <=> $a['shift_date']);

        return [
            'field_found' => true,
            'field_name' => $shiftDateField->name,
            'leads' => $leads,
        ];
    }

    private function buildAvitoCabinetBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $successPairs = CrmPipelineStatusSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereRaw('LOWER(name) LIKE ?', ['%встал в график%'])
            ->get(['amo_pipeline_id', 'amo_status_id'])
            ->map(fn ($status): string => "{$status->amo_pipeline_id}:{$status->amo_status_id}")
            ->flip()
            ->all();

        $counts = [];
        foreach (self::AVITO_CABINET_TAGS as $cabinetName) {
            $counts[$cabinetName] = ['total' => 0, 'success' => 0];
        }
        $normalisedCabinets = collect(self::AVITO_CABINET_TAGS)
            ->mapWithKeys(fn (string $name): array => [mb_strtolower(trim($name)) => $name])
            ->all();

        CrmEntitySnapshot::query()
            ->select(['id', 'pipeline_id', 'status_id', 'entity_created_at', 'embedded'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
            ->orderBy('id')
            ->chunkById(500, function ($leads) use (&$counts, $normalisedCabinets, $successPairs): void {
                foreach ($leads as $lead) {
                    $tags = collect($lead->embedded['tags'] ?? [])->pluck('name');
                    $isSuccess = isset($successPairs["{$lead->pipeline_id}:{$lead->status_id}"]);

                    foreach ($tags as $tagName) {
                        $cabinetName = $normalisedCabinets[mb_strtolower(trim((string) $tagName))] ?? null;
                        if ($cabinetName === null) {
                            continue;
                        }
                        $counts[$cabinetName]['total']++;
                        if ($isSuccess) {
                            $counts[$cabinetName]['success']++;
                        }
                    }
                }
            });

        $cabinets = [];
        foreach (self::AVITO_CABINET_TAGS as $cabinetName) {
            $cabinets[] = [
                'name' => $cabinetName,
                'total_count' => $counts[$cabinetName]['total'],
                'success_count' => $counts[$cabinetName]['success'],
            ];
        }

        return ['cabinets' => $cabinets];
    }

    /**
     * @return array{0: \Illuminate\Support\Collection<int, int>, 1: array<string, int>, 2: int}
     */
    private function managerPipelineResolve(AmoAccount $account): array
    {
        $pipelineIds = CrmPipelineSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower(self::MANAGER_PIPELINE_NAME) . '%'])
            ->pluck('amo_pipeline_id');

        $successPairs = CrmPipelineStatusSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->whereIn('amo_pipeline_id', $pipelineIds)
            ->whereRaw('LOWER(name) LIKE ?', ['%встал в график%'])
            ->get(['amo_pipeline_id', 'amo_status_id'])
            ->map(fn ($status): string => "{$status->amo_pipeline_id}:{$status->amo_status_id}")
            ->flip()
            ->all();

        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');

        $fifthShiftFieldId = (int) ($this->leadField($fieldQuery, 0, self::FIFTH_SHIFT_FIELD_NAME)?->amo_field_id ?? 0);

        return [$pipelineIds, $successPairs, $fifthShiftFieldId];
    }

    /**
     * Per-lead set of status ids the lead has *actually* been observed at, built from
     * value_before/value_after on every lead_status_changed event for the given
     * pipeline(s) (pipeline-agnostic — used for both "Менеджеры подбор" and "Массовый
     * подбор"). Keyed by lead external_id (string), value is a [status_id => true]
     * membership set. Callers should also always treat a lead's *current* status as
     * visited — that's accurate even for leads with no (or partial) event history.
     *
     * $reliableFrom optionally drops events before a known-unreliable window (see
     * self::MANAGER_PIPELINE_EVENTS_RELIABLE_FROM); pass null to use all available
     * event history unfiltered.
     *
     * @return array<string, array<int, true>>
     */
    private function visitedStatusesByLead(AmoAccount $account, \Illuminate\Support\Collection $pipelineIds, ?string $reliableFrom = self::MANAGER_PIPELINE_EVENTS_RELIABLE_FROM, ?array &$conversionHistory = null, array $conversionStages = []): array
    {
        $pipelineIdSet = $pipelineIds->all();
        $visited = [];

        CrmEntitySnapshot::query()
            ->select(['raw'])
            ->when($conversionHistory !== null, fn ($q) => $q->addSelect(['id', 'entity_created_at']))
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'events')
            ->where('event_type', 'lead_status_changed')
            ->when($reliableFrom !== null, fn ($q) => $q->where('entity_created_at', '>=', $reliableFrom))
            ->get()
            ->each(function ($event) use (&$visited, $pipelineIdSet, &$conversionHistory, $conversionStages): void {
                $raw = $event->raw ?? [];
                $entityId = (string) ($raw['entity_id'] ?? '');
                if ($entityId === '') {
                    return;
                }

                $beforeStatus = (int) ($raw['value_before'][0]['lead_status']['id'] ?? 0);
                $beforePipeline = (int) ($raw['value_before'][0]['lead_status']['pipeline_id'] ?? 0);
                if ($beforeStatus > 0 && in_array($beforePipeline, $pipelineIdSet, true)) {
                    $visited[$entityId][$beforeStatus] = true;
                }

                $afterStatus = (int) ($raw['value_after'][0]['lead_status']['id'] ?? 0);
                $afterPipeline = (int) ($raw['value_after'][0]['lead_status']['pipeline_id'] ?? 0);
                if ($afterStatus > 0 && in_array($afterPipeline, $pipelineIdSet, true)) {
                    $visited[$entityId][$afterStatus] = true;
                }

                if ($conversionHistory !== null) {
                    foreach ([[$beforePipeline, $beforeStatus], [$afterPipeline, $afterStatus]] as $side => [$pipeline, $status]) {
                        if (in_array($status, $conversionStages[$pipeline] ?? [], true)) {
                            $conversionHistory[$entityId][$pipeline][] = [
                                (int) ($raw['created_at'] ?? $event->entity_created_at?->timestamp ?? 0),
                                $event->id, $side, $status,
                            ];
                        }
                    }
                }
            });

        return $visited;
    }

    private function managerPipelineStats(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config = []): array
    {
        return Cache::remember(
            $this->managerPipelineStatsCacheKey($account, $from, $to, $config),
            now()->addMinutes(10),
            fn (): array => $this->buildManagerPipelineStats($account, $from, $to, $config),
        );
    }

    private function buildManagerPipelineStats(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config = []): array
    {
        set_time_limit(120);

        [$pipelineIds, $successPairs, $fifthShiftFieldId] = $this->managerPipelineResolve($account);

        $pipelineFound = $pipelineIds->isNotEmpty();
        $pipelineName = $pipelineFound
            ? (string) CrmPipelineSnapshot::query()->where('amo_account_id', $account->id)->whereIn('amo_pipeline_id', $pipelineIds)->value('name')
            : self::MANAGER_PIPELINE_NAME;

        $users = AmoUsersSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->get()
            ->keyBy('amo_user_id');

        // Same stage list/order used by the per-stage funnel table (buildManagerPipelineFunnel),
        // reused here to break that funnel down per manager instead of account-wide.
        $statuses = $pipelineFound
            ? CrmPipelineStatusSnapshot::query()
                ->where('amo_account_id', $account->id)
                ->whereIn('amo_pipeline_id', $pipelineIds)
                ->orderBy('sort')
                ->get(['amo_pipeline_id', 'amo_status_id', 'name', 'sort'])
            : collect();
        $emptyStageCounts = $statuses->mapWithKeys(fn ($status): array => [$status->amo_status_id => 0])->all();
        $conversionStages = [];
        foreach ($statuses as $status) {
            $key = match (mb_strtolower(trim($status->name))) {
                'квалифицировать лида' => 'qualified',
                'направлен на сс' => 'ss',
                'встал в график' => 'schedule',
                default => null,
            };
            if ($key !== null) {
                $conversionStages[$status->amo_pipeline_id][$key] = (int) $status->amo_status_id;
            }
        }
        $conversionHistory = [];
        $visitedByLead = $pipelineFound ? $this->visitedStatusesByLead($account, $pipelineIds, self::MANAGER_PIPELINE_EVENTS_RELIABLE_FROM, $conversionHistory, $conversionStages) : [];
        $locationFields = $this->projectCityVacancyFields(
            CrmCustomFieldSnapshot::query()->where('amo_account_id', $account->id)->where('entity_type', 'leads'),
            $config,
        );

        $managers = [];

        if ($pipelineFound) {
            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'pipeline_id', 'status_id', 'responsible_user_id', 'entity_created_at', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->whereIn('pipeline_id', $pipelineIds)
                ->tap(fn (Builder $query) => $this->scopeManagerPipelineTeam($query, $account, $config))
                // Only closed deals (142 "Встал в график" / 143 "Закрыто и не реализовано") —
                // leads still in progress are excluded, so total_count always equals
                // success_count + the closed-fail count, not everything ever created.
                ->whereIn('status_id', [142, 143])
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$managers, $users, $fifthShiftFieldId, $successPairs, $statuses, $emptyStageCounts, $visitedByLead, $locationFields, $conversionStages, $conversionHistory): void {
                    foreach ($leads as $lead) {
                        $responsibleId = (int) ($lead->responsible_user_id ?? 0);
                        $managerName = $users->get($responsibleId)?->name ?? 'Без ответственного';

                        $managers[$managerName] ??= [
                            'name' => $managerName,
                            'total_count' => 0,
                            'success_count' => 0,
                            'fifth_shift_count' => 0,
                            'stage_counts' => $emptyStageCounts,
                            'qualified_to_ss' => ['count' => 0, 'base_count' => 0, 'percent' => null, 'bypass_count' => 0, 'available' => true],
                            'ss_to_schedule' => ['count' => 0, 'base_count' => 0, 'percent' => null, 'bypass_count' => 0, 'available' => true],
                            'conversion_lead_ids' => [],
                            // Project → city → vacancy drill-down, from the same leads as the row.
                            'projects' => [],
                        ];
                        $managers[$managerName]['total_count']++;

                        $history = $conversionHistory[(string) $lead->external_id][$lead->pipeline_id] ?? [];
                        $stages = $conversionStages[$lead->pipeline_id] ?? [];
                        if (in_array((int) $lead->status_id, $stages, true)) {
                            // The current status is the latest observation; unrelated timestamp updates must not affect cached metrics.
                            $history[] = [PHP_INT_MAX, PHP_INT_MAX, 1, (int) $lead->status_id];
                        }
                        foreach ($this->managerPipelineStageConversions($history, $stages) as $key => $metric) {
                            $managers[$managerName][$key]['available'] = $managers[$managerName][$key]['available'] && $metric['available'];
                            foreach (['count', 'base_count', 'bypass_count'] as $field) {
                                $managers[$managerName][$key][$field] += $metric[$field];
                            }
                            if ($metric['count']) {
                                $managers[$managerName]['conversion_lead_ids'][$key][(string) $lead->external_id] = true;
                            }
                            if ($metric['bypass_count']) {
                                $managers[$managerName]['conversion_lead_ids'][$key.'_bypass'][(string) $lead->external_id] = true;
                            }
                        }

                        $customFields = $lead->custom_fields_values ?? [];
                        $isSuccess = isset($successPairs["{$lead->pipeline_id}:{$lead->status_id}"]);
                        $this->addToLocationBreakdown(
                            $managers[$managerName]['projects'],
                            $this->projectCityVacancyKeys($locationFields, $customFields),
                            ['total_count' => 1, 'success_count' => $isSuccess ? 1 : 0],
                        );
                        if ($isSuccess) {
                            $managers[$managerName]['success_count']++;
                            if ($fifthShiftFieldId > 0 && $this->checkboxFieldValue($customFields, $fifthShiftFieldId)) {
                                $managers[$managerName]['fifth_shift_count']++;
                            }
                        }

                        // A lead's current status is always accurate, even if its transition
                        // history predates the reliable-events window — union it in so leads
                        // with no (or partial) event history still count at their current stage.
                        $visited = $visitedByLead[(string) $lead->external_id] ?? [];
                        $visited[(int) $lead->status_id] = true;

                        foreach ($statuses as $status) {
                            if (isset($visited[$status->amo_status_id])) {
                                $managers[$managerName]['stage_counts'][$status->amo_status_id]++;
                            }
                        }
                    }
                });
        }

        return [
            'pipeline_found' => $pipelineFound,
            'pipeline_name' => $pipelineName,
            'manager_field_found' => true,
            'success_status_name' => 'Встал в график',
            'fifth_shift_field_found' => $fifthShiftFieldId > 0,
            'stages' => $statuses->map(fn ($status): array => [
                'status_id' => $status->amo_status_id,
                'name' => $status->name,
            ])->values()->all(),
            'project_field_name' => $locationFields[0]['name'],
            'city_field_name' => $locationFields[1]['name'],
            'vacancy_field_name' => $locationFields[2]['name'],
            'managers' => array_map(function (array $manager): array {
                foreach (['qualified_to_ss', 'ss_to_schedule'] as $key) {
                    $metric = &$manager[$key];
                    $metric['percent'] = $metric['available'] && $metric['base_count'] > 0
                        ? round($metric['count'] / $metric['base_count'] * 100, 1) : null;
                    unset($metric);
                }
                $manager['projects'] = $this->locationBreakdownList($manager['projects'], 'total_count');

                return $manager;
            }, array_values($managers)),
        ];
    }

    private function managerPipelineStageConversions(array $history, array $stages): array
    {
        sort($history);
        $qualified = $ss = $scheduled = $qualifiedConverted = $qualifiedBypass = $bypass = false;
        foreach ($history as [, , , $status]) {
            if ($status === ($stages['qualified'] ?? null)) {
                $qualified = true;
            } elseif ($status === ($stages['ss'] ?? null)) {
                $ss = true;
                $qualifiedConverted = $qualifiedConverted || $qualified;
            } elseif ($status === ($stages['schedule'] ?? null)) {
                $scheduled = true;
                $qualifiedConverted = $qualifiedConverted || $qualified;
                $qualifiedBypass = $qualifiedBypass || ($qualified && !$ss);
                $bypass = $bypass || !$ss;
            }
        }

        return [
            'qualified_to_ss' => [
                'count' => (int) $qualifiedConverted, 'base_count' => (int) $qualified,
                'bypass_count' => (int) $qualifiedBypass,
                'available' => isset($stages['qualified'], $stages['ss'], $stages['schedule']),
            ],
            'ss_to_schedule' => [
                'count' => (int) $scheduled, 'base_count' => (int) ($ss || $scheduled),
                'bypass_count' => (int) $bypass,
                'available' => isset($stages['ss'], $stages['schedule']),
            ],
        ];
    }

    private function checkboxFieldValue(array $customFields, int $fieldId): bool
    {
        foreach ($customFields as $field) {
            $fId = (int) ($field['field_id'] ?? $field['id'] ?? 0);
            if ($fId !== $fieldId) {
                continue;
            }
            $value = $field['values'][0]['value'] ?? null;

            return $value === true || $value === 'true' || $value === 1 || $value === '1';
        }

        return false;
    }

    private function buildRecruiterLeadDistribution(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        $fieldId = (int) data_get($config, 'recruiter_field_id', 0);
        $fieldName = (string) (data_get($config, 'recruiter_field_name') ?: self::RECRUITER_FIELD_NAME);
        $managerFieldId = (int) data_get($config, 'manager_field_id', 0);
        $managerFieldName = (string) (data_get($config, 'manager_field_name') ?: self::MANAGER_FIELD_NAME);
        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        $pipelineName = data_get($config, 'pipeline_name');
        $leadsPlanPerDay = (float) data_get($config, 'leads_plan_per_day', self::DEFAULT_LEADS_PLAN_PER_DAY);
        // diffInDays() on Carbon 3 returns a precise float (e.g. 21.999999999988 for a
        // period ending at 23:59:59), so compare calendar-day boundaries to get a clean int.
        $daysInPeriod = ($from !== null && $to !== null)
            ? (int) round($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay())) + 1
            : null;
        $planTotal = $daysInPeriod !== null ? round($daysInPeriod * $leadsPlanPerDay, 2) : null;
        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');
        $field = $fieldId > 0
            ? (clone $fieldQuery)->where('amo_field_id', $fieldId)->first()
            : (clone $fieldQuery)->where('name', $fieldName)->first();
        $excludedNames = collect(self::EXCLUDED_RECRUITER_NAMES)->map(fn (string $name): string => $this->normaliseRecruiterValue($name));
        $excludedRecruiterEnumIds = collect($field?->enums ?? [])
            ->filter(fn (array $enum): bool => isset($enum['id']) && isset($enum['value'])
                && $excludedNames->contains($this->normaliseRecruiterValue($enum['value'])))
            ->mapWithKeys(fn (array $enum): array => [(int) $enum['id'] => true])
            ->all();
        $enums = collect($field?->enums ?? [])
            ->filter(fn (array $enum): bool => isset($enum['id']) && isset($enum['value']))
            ->filter(fn (array $enum): bool => !isset($excludedRecruiterEnumIds[(int) $enum['id']]))
            ->mapWithKeys(fn (array $enum): array => [(int) $enum['id'] => [
                'enum_id' => (int) $enum['id'],
                'name' => (string) $enum['value'],
                'leads_count' => 0,
                'transferred_to_manager_count' => 0,
            ]])
            ->all();
        $enumIdsByValue = collect($field?->enums ?? [])
            ->filter(fn (array $enum): bool => isset($enum['id']) && isset($enum['value']))
            ->mapWithKeys(fn (array $enum): array => [$this->normaliseRecruiterValue($enum['value']) => (int) $enum['id']])
            ->all();
        $managerField = $managerFieldId > 0
            ? (clone $fieldQuery)->where('amo_field_id', $managerFieldId)->first()
            : (clone $fieldQuery)->where('name', $managerFieldName)->first();
        $managerEnumIdsByValue = collect($managerField?->enums ?? [])
            ->filter(fn (array $enum): bool => isset($enum['id']) && isset($enum['value']))
            ->mapWithKeys(fn (array $enum): array => [$this->normaliseRecruiterValue($enum['value']) => (int) $enum['id']])
            ->all();

        $emptyResult = [
            'field_name' => $fieldName,
            'field_id' => null,
            'field_found' => false,
            'manager_field_name' => $managerFieldName,
            'manager_field_id' => null,
            'manager_field_found' => false,
            'pipeline_id' => $pipelineId ?: null,
            'pipeline_name' => $pipelineName,
            'total_leads_count' => 0,
            'assigned_leads_count' => 0,
            'transferred_to_manager_count' => 0,
            'days_in_period' => $daysInPeriod,
            'leads_plan_per_day' => $leadsPlanPerDay,
            'plan_total' => $planTotal,
            'recruiters' => [],
        ];

        if ($field === null) {
            return $emptyResult;
        }

        $useCustomDateFields = (bool) data_get($config, 'use_custom_date_fields', false);
        $intakeLeadIdsByEnum = [];
        $transferLeadIdsByEnum = [];
        $allIntakeLeadIds = [];
        $missingIntakeLeads = [];
        $missingIntakeCount = 0;

        if (!$useCustomDateFields) {
            // Prod: DB-level date filter on entity_created_at, manager required for transfer
            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$intakeLeadIdsByEnum, &$transferLeadIdsByEnum, &$allIntakeLeadIds, $field, $fieldName, $enumIdsByValue, $managerField, $managerFieldName, $managerEnumIdsByValue): void {
                    foreach ($leads as $lead) {
                        $customFields = $lead->custom_fields_values ?? [];
                        $leadId = (string) $lead->external_id;
                        $allIntakeLeadIds[$leadId] = true;
                        $hasManager = $managerField !== null && $this->fieldHasAnyValue($customFields, (int) $managerField->amo_field_id, $managerFieldName, $managerEnumIdsByValue);
                        foreach ($this->recruiterEnumIds($customFields, (int) $field->amo_field_id, $fieldName, $enumIdsByValue) as $enumId) {
                            $intakeLeadIdsByEnum[$enumId][$leadId] = true;
                            if ($hasManager) {
                                $transferLeadIdsByEnum[$enumId][$leadId] = true;
                            }
                        }
                    }
                });
        } else {
            $takenToWorkFieldId = (int) data_get($config, 'taken_to_work_field_id', self::TAKEN_TO_WORK_FIELD_ID);
            $transferDateFieldId = (int) data_get($config, 'transfer_date_field_id', self::TRANSFER_DATE_FIELD_ID);
            $fromDate = $from?->toDateString();
            $toDate = $to?->toDateString();

            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'name', 'entity_created_at', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($query) => $query->where('pipeline_id', $pipelineId)->forceIndex('crm_entity_snapshots_pipeline_id_index'))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$intakeLeadIdsByEnum, &$transferLeadIdsByEnum, &$allIntakeLeadIds, &$missingIntakeLeads, &$missingIntakeCount, $field, $fieldName, $enumIdsByValue, $managerField, $managerFieldName, $managerEnumIdsByValue, $takenToWorkFieldId, $transferDateFieldId, $fromDate, $toDate, $timezone): void {
                    foreach ($leads as $lead) {
                        $customFields = $lead->custom_fields_values ?? [];
                        $leadId = (string) $lead->external_id;

                        $recruiterEnumIds = $this->recruiterEnumIds($customFields, (int) $field->amo_field_id, $fieldName, $enumIdsByValue);
                        $hasRecruiter = $recruiterEnumIds !== [];

                        $intakeCustomDate = $this->customDateFieldValue($customFields, $takenToWorkFieldId, $timezone);
                        $createdAtInTz = $lead->entity_created_at?->copy()->setTimezone($timezone);

                        if ($intakeCustomDate === null && $this->dateInPeriod($createdAtInTz, $fromDate, $toDate)) {
                            $missingIntakeCount++;
                            if (count($missingIntakeLeads) < self::MISSING_DATES_LEAD_LIMIT) {
                                $missingIntakeLeads[] = [
                                    'id' => (int) $lead->external_id,
                                    'name' => $lead->name ?: 'Без названия',
                                    'created_at' => $createdAtInTz?->toDateString(),
                                ];
                            }
                        }

                        $intakeDate = $intakeCustomDate ?? $createdAtInTz;
                        $managerFieldId = (int) ($managerField?->amo_field_id ?? 0);
                        $transferDate = $this->transferEffectiveDate($customFields, $transferDateFieldId, $managerFieldId, $managerFieldName, $managerEnumIdsByValue, $lead->entity_created_at, $timezone);

                    if ($this->dateInPeriod($intakeDate, $fromDate, $toDate)) {
                        $allIntakeLeadIds[$leadId] = true;
                        if ($hasRecruiter) {
                            foreach ($recruiterEnumIds as $enumId) {
                                $intakeLeadIdsByEnum[$enumId][$leadId] = true;
                            }
                        }
                    }

                    if ($this->dateInPeriod($transferDate, $fromDate, $toDate) && $hasRecruiter) {
                        foreach ($recruiterEnumIds as $enumId) {
                            $transferLeadIdsByEnum[$enumId][$leadId] = true;
                        }
                    }
                }
            });
        } // end else (use_custom_date_fields)

        foreach ($intakeLeadIdsByEnum as $enumId => $leadIds) {
            if (isset($excludedRecruiterEnumIds[$enumId])) {
                continue;
            }
            $enums[$enumId] ??= ['enum_id' => $enumId, 'name' => "Значение {$enumId}", 'leads_count' => 0, 'transferred_to_manager_count' => 0];
            $enums[$enumId]['leads_count'] = count($leadIds);
        }
        foreach ($transferLeadIdsByEnum as $enumId => $leadIds) {
            if (isset($excludedRecruiterEnumIds[$enumId])) {
                continue;
            }
            $enums[$enumId] ??= ['enum_id' => $enumId, 'name' => "Значение {$enumId}", 'leads_count' => 0, 'transferred_to_manager_count' => 0];
            $enums[$enumId]['transferred_to_manager_count'] = count($leadIds);
        }

        foreach ($enums as $enumId => $enum) {
            $enums[$enumId]['plan_total'] = $planTotal;
            $enums[$enumId]['plan_completion_percent'] = ($planTotal !== null && $planTotal > 0)
                ? round($enum['leads_count'] / $planTotal * 100, 1)
                : null;
        }

        $rows = collect($enums)
            ->sortByDesc('leads_count')
            ->values()
            ->all();

        return [
            'field_name' => $field->name,
            'field_id' => (int) $field->amo_field_id,
            'field_found' => true,
            'manager_field_name' => $managerField?->name ?? $managerFieldName,
            'manager_field_id' => $managerField?->amo_field_id,
            'manager_field_found' => $managerField !== null,
            'pipeline_id' => $pipelineId ?: null,
            'pipeline_name' => $pipelineName,
            'total_leads_count' => count($allIntakeLeadIds),
            'assigned_leads_count' => collect($intakeLeadIdsByEnum)
                ->flatMap(fn (array $ids): array => array_keys($ids))
                ->unique()
                ->count(),
            'transferred_to_manager_count' => collect($transferLeadIdsByEnum)
                ->flatMap(fn (array $ids): array => array_keys($ids))
                ->unique()
                ->count(),
            'days_in_period' => $daysInPeriod,
            'leads_plan_per_day' => $leadsPlanPerDay,
            'plan_total' => $planTotal,
            'recruiters' => $rows,
            'missing_intake_dates' => [
                'count' => $missingIntakeCount,
                'truncated' => $missingIntakeCount > count($missingIntakeLeads),
                'leads' => $missingIntakeLeads,
            ],
        ];
    }

    private function buildManagerLeadDistribution(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        $managerFieldId = (int) data_get($config, 'manager_field_id', 0);
        $managerFieldName = (string) (data_get($config, 'manager_field_name') ?: self::MANAGER_FIELD_NAME);
        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        $pipelineName = data_get($config, 'pipeline_name');
        $successStatusId = (int) data_get($config, 'success_status_id', 0);
        $successStatusName = (string) (data_get($config, 'success_status_name') ?: 'Встал в график');
        $managerPlanPercent = (float) data_get($config, 'manager_plan_percent', self::DEFAULT_MANAGER_PLAN_PERCENT);

        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');

        $managerField = $managerFieldId > 0
            ? (clone $fieldQuery)->where('amo_field_id', $managerFieldId)->first()
            : (clone $fieldQuery)->where('name', $managerFieldName)->first();

        $emptyResult = [
            'manager_field_name' => $managerFieldName,
            'manager_field_id' => null,
            'manager_field_found' => false,
            'success_status_id' => $successStatusId ?: null,
            'success_status_name' => $successStatusName,
            'pipeline_id' => $pipelineId ?: null,
            'pipeline_name' => $pipelineName,
            'manager_plan_percent' => $managerPlanPercent,
            'total_received_count' => 0,
            'total_scheduled_count' => 0,
            'managers' => [],
        ];

        if ($managerField === null) {
            return $emptyResult;
        }

        $managerEnumIdsByValue = $this->enumIdsByValue($managerField);
        $managerNames = $this->enumNamesById($managerField);
        $managerFieldIdInt = (int) $managerField->amo_field_id;
        $locationFields = $this->projectCityVacancyFields($fieldQuery, $config);

        $receivedLeadIdsByEnum = [];
        $scheduledLeadIdsByEnum = [];
        // Per-manager project → city → vacancy drill-down, built from the very same leads
        // as the manager row so the expanded rows always add up to the row's counts.
        $breakdownByEnum = [];
        // Leads whose "Дата передачи менеджеру" is filled (so they were transferred),
        // but the "Менеджер" field is currently empty — e.g. the manager was later
        // unassigned. Tracked separately as an explicit "Менеджер не указан" row instead
        // of being silently dropped, so the total matches the recruiter report's
        // "передано менеджеру" count.
        $unassignedLeadIds = [];
        $unassignedScheduledLeadIds = [];

        $useCustomDateFields = (bool) data_get($config, 'use_custom_date_fields', false);

        if (!$useCustomDateFields) {
            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'status_id', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$receivedLeadIdsByEnum, &$scheduledLeadIdsByEnum, &$breakdownByEnum, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue, $successStatusId, $locationFields): void {
                    foreach ($leads as $lead) {
                        $customFields = $lead->custom_fields_values ?? [];
                        $leadId = (string) $lead->external_id;
                        $managerEnumIds = $this->recruiterEnumIds($customFields, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue);

                        if ($managerEnumIds === []) {
                            continue;
                        }

                        $isScheduled = $successStatusId > 0 && (int) $lead->status_id === $successStatusId;
                        $locationKeys = $this->projectCityVacancyKeys($locationFields, $customFields);

                        foreach ($managerEnumIds as $enumId) {
                            $receivedLeadIdsByEnum[$enumId][$leadId] = true;

                            if ($isScheduled) {
                                $scheduledLeadIdsByEnum[$enumId][$leadId] = true;
                            }

                            $breakdownByEnum[$enumId] ??= [];
                            $this->addToLocationBreakdown($breakdownByEnum[$enumId], $locationKeys, ['received_count' => 1, 'scheduled_count' => $isScheduled ? 1 : 0]);
                        }
                    }
                });
        } else {
            $transferDateFieldId = (int) data_get($config, 'transfer_date_field_id', self::TRANSFER_DATE_FIELD_ID);
            $fromDate = $from?->toDateString();
            $toDate = $to?->toDateString();

            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'status_id', 'entity_created_at', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId)->forceIndex('crm_entity_snapshots_pipeline_id_index'))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$receivedLeadIdsByEnum, &$scheduledLeadIdsByEnum, &$unassignedLeadIds, &$unassignedScheduledLeadIds, &$breakdownByEnum, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue, $transferDateFieldId, $fromDate, $toDate, $timezone, $successStatusId, $locationFields): void {
                    foreach ($leads as $lead) {
                        $customFields = $lead->custom_fields_values ?? [];
                        $leadId = (string) $lead->external_id;
                        $managerEnumIds = $this->recruiterEnumIds($customFields, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue);

                        $transferDate = $this->transferEffectiveDate($customFields, $transferDateFieldId, $managerFieldIdInt, $managerFieldName, $managerEnumIdsByValue, $lead->entity_created_at, $timezone);

                        if (!$this->dateInPeriod($transferDate, $fromDate, $toDate)) {
                            continue;
                        }

                        $isScheduled = $successStatusId > 0 && (int) $lead->status_id === $successStatusId;
                        $locationKeys = $this->projectCityVacancyKeys($locationFields, $customFields);

                        if ($managerEnumIds === []) {
                            $unassignedLeadIds[$leadId] = true;
                            if ($isScheduled) {
                                $unassignedScheduledLeadIds[$leadId] = true;
                            }
                            $breakdownByEnum[0] ??= [];
                            $this->addToLocationBreakdown($breakdownByEnum[0], $locationKeys, ['received_count' => 1, 'scheduled_count' => $isScheduled ? 1 : 0]);
                            continue;
                        }

                        foreach ($managerEnumIds as $enumId) {
                            $receivedLeadIdsByEnum[$enumId][$leadId] = true;

                            if ($isScheduled) {
                                $scheduledLeadIdsByEnum[$enumId][$leadId] = true;
                            }

                            $breakdownByEnum[$enumId] ??= [];
                            $this->addToLocationBreakdown($breakdownByEnum[$enumId], $locationKeys, ['received_count' => 1, 'scheduled_count' => $isScheduled ? 1 : 0]);
                        }
                    }
                });
        }

        // Managers with zero deals received during the period are intentionally omitted from the report.
        $managers = [];

        foreach ($receivedLeadIdsByEnum as $enumId => $leadIds) {
            $receivedCount = count($leadIds);
            $scheduledCount = count($scheduledLeadIdsByEnum[$enumId] ?? []);
            $planTotal = round($receivedCount * $managerPlanPercent / 100, 2);

            $managers[$enumId] = [
                'enum_id' => $enumId,
                'name' => $managerNames[$enumId] ?? "Менеджер {$enumId}",
                'received_count' => $receivedCount,
                'scheduled_count' => $scheduledCount,
                'plan_total' => $planTotal,
                'plan_completion_percent' => $planTotal > 0 ? round($scheduledCount / $planTotal * 100, 1) : null,
                'projects' => $this->locationBreakdownList($breakdownByEnum[$enumId] ?? [], 'received_count'),
            ];
        }

        $rows = collect($managers)
            ->sortByDesc('received_count')
            ->values()
            ->all();

        if ($unassignedLeadIds !== []) {
            // No accountable person for this bucket, so it carries no plan expectation.
            $rows[] = [
                'enum_id' => 0,
                'name' => 'Менеджер не указан',
                'received_count' => count($unassignedLeadIds),
                'scheduled_count' => count($unassignedScheduledLeadIds),
                'plan_total' => null,
                'plan_completion_percent' => null,
                'projects' => $this->locationBreakdownList($breakdownByEnum[0] ?? [], 'received_count'),
            ];
        }

        return [
            'manager_field_name' => $managerField->name,
            'manager_field_id' => $managerFieldIdInt,
            'manager_field_found' => true,
            'project_field_name' => $locationFields[0]['name'],
            'city_field_name' => $locationFields[1]['name'],
            'vacancy_field_name' => $locationFields[2]['name'],
            'success_status_id' => $successStatusId ?: null,
            'success_status_name' => $successStatusName,
            'pipeline_id' => $pipelineId ?: null,
            'pipeline_name' => $pipelineName,
            'manager_plan_percent' => $managerPlanPercent,
            'total_received_count' => collect($receivedLeadIdsByEnum)
                ->flatMap(fn (array $ids): array => array_keys($ids))
                ->merge(array_keys($unassignedLeadIds))
                ->unique()
                ->count(),
            'total_scheduled_count' => collect($scheduledLeadIdsByEnum)
                ->flatMap(fn (array $ids): array => array_keys($ids))
                ->merge(array_keys($unassignedScheduledLeadIds))
                ->unique()
                ->count(),
            'managers' => $rows,
        ];
    }

    /**
     * Resolves the "Проект", "Город" and "Вакансия" lead fields, in that order, with the
     * placeholders the project/city/vacancy breakdown uses for leads where they're empty.
     *
     * @return array<int, array{field: ?CrmCustomFieldSnapshot, name: string, enums: array<string, int>, placeholder: string}>
     */
    private function projectCityVacancyFields($fieldQuery, array $config): array
    {
        $fields = [];

        foreach ([['project', self::PROJECT_FIELD_NAME, 'Без проекта'], ['city', self::CITY_FIELD_NAME, '—'], ['vacancy', self::VACANCY_FIELD_NAME, '—']] as [$key, $defaultName, $placeholder]) {
            $field = $this->leadField($fieldQuery, (int) data_get($config, "{$key}_field_id", 0), (string) (data_get($config, "{$key}_field_name") ?: $defaultName));
            $fields[] = [
                'field' => $field,
                'name' => $field?->name ?? $defaultName,
                'enums' => $field ? $this->enumIdsByValue($field) : [],
                'placeholder' => $placeholder,
            ];
        }

        return $fields;
    }

    /**
     * @return array{0: list<string>, 1: list<string>, 2: list<string>} project, city and vacancy labels
     */
    private function projectCityVacancyKeys(array $locationFields, array $customFields): array
    {
        return array_map(
            fn (array $location): array => ($location['field']
                ? $this->fieldValueLabels($customFields, (int) $location['field']->amo_field_id, $location['field']->name, $location['enums'])
                : []) ?: [$location['placeholder']],
            $locationFields,
        );
    }

    /**
     * Narrows a lead list to one row of a project → city → vacancy drill-down; an empty
     * value means "any", same as projectCityVacancyLeads().
     */
    private function matchesLocation(array $locationFields, array $customFields, string $project, string $city, string $vacancy): bool
    {
        if ($project === '' && $city === '' && $vacancy === '') {
            return true;
        }

        [$projectKeys, $cityKeys, $vacancyKeys] = $this->projectCityVacancyKeys($locationFields, $customFields);

        return ($project === '' || in_array($project, $projectKeys, true))
            && ($city === '' || in_array($city, $cityKeys, true))
            && ($vacancy === '' || in_array($vacancy, $vacancyKeys, true));
    }

    /**
     * Adds one lead to a project → city → vacancy tree. $increments names the counters
     * every node carries and how much this lead adds to each, e.g. ['count' => 1].
     */
    private function addToLocationBreakdown(array &$projects, array $locationKeys, array $increments): void
    {
        [$projectKeys, $cityKeys, $vacancyKeys] = $locationKeys;
        $zero = array_fill_keys(array_keys($increments), 0);
        $add = function (array &$node) use ($increments): void {
            foreach ($increments as $counter => $increment) {
                $node[$counter] += $increment;
            }
        };

        foreach ($projectKeys as $projectName) {
            $projects[$projectName] ??= ['name' => $projectName] + $zero + ['cities' => []];
            $add($projects[$projectName]);

            foreach ($cityKeys as $cityName) {
                $projects[$projectName]['cities'][$cityName] ??= ['name' => $cityName] + $zero + ['vacancies' => []];
                $add($projects[$projectName]['cities'][$cityName]);

                foreach ($vacancyKeys as $vacancyName) {
                    $projects[$projectName]['cities'][$cityName]['vacancies'][$vacancyName] ??= ['name' => $vacancyName] + $zero;
                    $add($projects[$projectName]['cities'][$cityName]['vacancies'][$vacancyName]);
                }
            }
        }
    }

    private function locationBreakdownList(array $projects, string $sortCounter): array
    {
        $sorted = fn (array $nodes): array => collect($nodes)->sortByDesc($sortCounter)->values()->all();

        return $sorted(array_map(function (array $project) use ($sorted): array {
            $project['cities'] = $sorted(array_map(function (array $city) use ($sorted): array {
                $city['vacancies'] = $sorted($city['vacancies']);

                return $city;
            }, $project['cities']));

            return $project;
        }, $projects));
    }

    private function buildRecruiterTeamCityBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        $pipelineName = data_get($config, 'pipeline_name');
        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');
        $recruiterField = $this->leadField($fieldQuery, (int) data_get($config, 'recruiter_field_id', 0), (string) (data_get($config, 'recruiter_field_name') ?: self::RECRUITER_FIELD_NAME));
        $managerField = $this->leadField($fieldQuery, (int) data_get($config, 'manager_field_id', 0), (string) (data_get($config, 'manager_field_name') ?: self::MANAGER_FIELD_NAME));
        $teamField = $this->leadField($fieldQuery, (int) data_get($config, 'team_field_id', 0), (string) (data_get($config, 'team_field_name') ?: self::TEAM_FIELD_NAME));
        $cityField = $this->leadField($fieldQuery, (int) data_get($config, 'city_field_id', 0), (string) (data_get($config, 'city_field_name') ?: self::CITY_FIELD_NAME));
        $sourceField = $this->leadField($fieldQuery, (int) data_get($config, 'source_field_id', 0), (string) (data_get($config, 'source_field_name') ?: self::SOURCE_FIELD_NAME));
        $managerEnumIdsByValue = $this->enumIdsByValue($managerField);

        if ($recruiterField === null || $teamField === null || $cityField === null) {
            return [
                'pipeline_id' => $pipelineId ?: null,
                'pipeline_name' => $pipelineName,
                'recruiter_field_found' => $recruiterField !== null,
                'manager_field_found' => false,
                'team_field_found' => $teamField !== null,
                'city_field_found' => $cityField !== null,
                'source_field_found' => $sourceField !== null,
                'team_field_name' => $teamField?->name ?? self::TEAM_FIELD_NAME,
                'city_field_name' => $cityField?->name ?? self::CITY_FIELD_NAME,
                'source_field_name' => $sourceField?->name ?? self::SOURCE_FIELD_NAME,
                'total_leads_count' => 0,
                'source_columns' => [],
                'recruiters' => [],
            ];
        }

        $recruiterNames = $this->enumNamesById($recruiterField);
        $recruiterEnumIdsByValue = $this->enumIdsByValue($recruiterField);
        $teamEnumIdsByValue = $this->enumIdsByValue($teamField);
        $cityEnumIdsByValue = $this->enumIdsByValue($cityField);
        $sourceEnumIdsByValue = $sourceField !== null ? $this->enumIdsByValue($sourceField) : [];
        $sourceColumns = $sourceField !== null
            ? collect($sourceField->enums ?? [])
                ->filter(fn (array $enum): bool => isset($enum['value']))
                ->map(fn (array $enum): string => (string) $enum['value'])
                ->filter(fn (string $value): bool => trim($value) !== '')
                ->unique()
                ->values()
                ->all()
            : [];
        $rows = [];
        $totalLeads = 0;
        $withoutTeamCount = 0;

        $useCustomDateFields = (bool) data_get($config, 'use_custom_date_fields', false);

        if (!$useCustomDateFields) {
            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$rows, &$totalLeads, &$withoutTeamCount, &$sourceColumns, $recruiterField, $managerField, $teamField, $cityField, $sourceField, $recruiterNames, $recruiterEnumIdsByValue, $managerEnumIdsByValue, $teamEnumIdsByValue, $cityEnumIdsByValue, $sourceEnumIdsByValue): void {
                    foreach ($leads as $lead) {
                        $customFields = $lead->custom_fields_values ?? [];
                        $recruiterIds = $this->recruiterEnumIds($customFields, (int) $recruiterField->amo_field_id, $recruiterField->name, $recruiterEnumIdsByValue);
                        if ($recruiterIds === []) {
                            continue;
                        }
                        if ($managerField !== null && !$this->fieldHasAnyValue($customFields, (int) $managerField->amo_field_id, $managerField->name, $managerEnumIdsByValue)) {
                            continue;
                        }
                        $teamValues = $this->fieldValueLabels($customFields, (int) $teamField->amo_field_id, $teamField->name, $teamEnumIdsByValue);
                        $cityValues = $this->fieldValueLabels($customFields, (int) $cityField->amo_field_id, $cityField->name, $cityEnumIdsByValue);
                        $sourceValues = $sourceField !== null
                            ? $this->fieldValueLabels($customFields, (int) $sourceField->amo_field_id, $sourceField->name, $sourceEnumIdsByValue)
                            : [];
                        $totalLeads++;
                        if ($teamValues === []) { $withoutTeamCount++; continue; }
                        if ($cityValues === []) { continue; }
                        foreach ($recruiterIds as $recruiterId) {
                            $rows[$recruiterId] ??= ['enum_id' => $recruiterId, 'name' => $recruiterNames[$recruiterId] ?? "Значение {$recruiterId}", 'total_leads_count' => 0, 'teams' => []];
                            $rows[$recruiterId]['total_leads_count']++;
                            foreach ($teamValues as $teamValue) {
                                $rows[$recruiterId]['teams'][$teamValue] ??= ['name' => $teamValue, 'total_leads_count' => 0, 'cities' => []];
                                $rows[$recruiterId]['teams'][$teamValue]['total_leads_count']++;
                                foreach ($cityValues as $cityValue) {
                                    $rows[$recruiterId]['teams'][$teamValue]['cities'][$cityValue] ??= ['name' => $cityValue, 'leads_count' => 0, 'sources' => []];
                                    $rows[$recruiterId]['teams'][$teamValue]['cities'][$cityValue]['leads_count']++;
                                    foreach ($sourceValues as $sourceValue) {
                                        if (! in_array($sourceValue, $sourceColumns, true)) { $sourceColumns[] = $sourceValue; }
                                        $rows[$recruiterId]['teams'][$teamValue]['cities'][$cityValue]['sources'][$sourceValue] ??= 0;
                                        $rows[$recruiterId]['teams'][$teamValue]['cities'][$cityValue]['sources'][$sourceValue]++;
                                    }
                                }
                            }
                        }
                    }
                });
        } else {
            $transferDateFieldId = (int) data_get($config, 'transfer_date_field_id', self::TRANSFER_DATE_FIELD_ID);
            $fromDate = $from?->toDateString();
            $toDate = $to?->toDateString();

            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'name', 'entity_created_at', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($query) => $query->where('pipeline_id', $pipelineId)->forceIndex('crm_entity_snapshots_pipeline_id_index'))
                ->orderBy('id')
                ->chunkById(500, function ($leads) use (&$rows, &$totalLeads, &$withoutTeamCount, &$sourceColumns, $recruiterField, $managerField, $managerEnumIdsByValue, $teamField, $cityField, $sourceField, $recruiterNames, $recruiterEnumIdsByValue, $teamEnumIdsByValue, $cityEnumIdsByValue, $sourceEnumIdsByValue, $transferDateFieldId, $fromDate, $toDate, $timezone): void {
                    foreach ($leads as $lead) {

                        $customFields = $lead->custom_fields_values ?? [];

                        $recruiterIds = $this->recruiterEnumIds($customFields, (int) $recruiterField->amo_field_id, $recruiterField->name, $recruiterEnumIdsByValue);

                        if ($recruiterIds === []) {
                            continue;
                        }

                        $managerFieldId = (int) ($managerField?->amo_field_id ?? 0);
                        $transferDate = $this->transferEffectiveDate($customFields, $transferDateFieldId, $managerFieldId, self::MANAGER_FIELD_NAME, $managerEnumIdsByValue, $lead->entity_created_at, $timezone);
                        if (!$this->dateInPeriod($transferDate, $fromDate, $toDate)) {
                            continue;
                        }

                    $teamValues = $this->fieldValueLabels($customFields, (int) $teamField->amo_field_id, $teamField->name, $teamEnumIdsByValue);
                    $cityValues = $this->fieldValueLabels($customFields, (int) $cityField->amo_field_id, $cityField->name, $cityEnumIdsByValue);
                    $sourceValues = $sourceField !== null
                        ? $this->fieldValueLabels($customFields, (int) $sourceField->amo_field_id, $sourceField->name, $sourceEnumIdsByValue)
                        : [];

                    $totalLeads++;

                    if ($teamValues === []) {
                        $withoutTeamCount++;
                        continue;
                    }

                    if ($cityValues === []) {
                        continue;
                    }

                    foreach ($recruiterIds as $recruiterId) {
                        $rows[$recruiterId] ??= [
                            'enum_id' => $recruiterId,
                            'name' => $recruiterNames[$recruiterId] ?? "Значение {$recruiterId}",
                            'total_leads_count' => 0,
                            'teams' => [],
                        ];
                        $rows[$recruiterId]['total_leads_count']++;

                        foreach ($teamValues as $teamValue) {
                            $rows[$recruiterId]['teams'][$teamValue] ??= [
                                'name' => $teamValue,
                                'total_leads_count' => 0,
                                'cities' => [],
                            ];
                            $rows[$recruiterId]['teams'][$teamValue]['total_leads_count']++;

                            foreach ($cityValues as $cityValue) {
                                $rows[$recruiterId]['teams'][$teamValue]['cities'][$cityValue] ??= [
                                    'name' => $cityValue,
                                    'leads_count' => 0,
                                    'sources' => [],
                                ];
                                $rows[$recruiterId]['teams'][$teamValue]['cities'][$cityValue]['leads_count']++;

                                foreach ($sourceValues as $sourceValue) {
                                    if (! in_array($sourceValue, $sourceColumns, true)) {
                                        $sourceColumns[] = $sourceValue;
                                    }

                                    $rows[$recruiterId]['teams'][$teamValue]['cities'][$cityValue]['sources'][$sourceValue] ??= 0;
                                    $rows[$recruiterId]['teams'][$teamValue]['cities'][$cityValue]['sources'][$sourceValue]++;
                                }
                            }
                        }
                    }
                }
            });
        } // end else (use_custom_date_fields) for TeamCity

        $sourceColumns = collect($sourceColumns)
            ->filter(fn (string $value): bool => trim($value) !== '')
            ->unique()
            ->values()
            ->all();
        $recruiters = collect($rows)
            ->map(function (array $recruiter) use ($sourceColumns): array {
                $recruiter['teams'] = collect($recruiter['teams'])
                    ->map(function (array $team) use ($sourceColumns): array {
                        $team['cities'] = collect($team['cities'])
                            ->map(function (array $city) use ($sourceColumns): array {
                                $city['sources'] = collect($sourceColumns)
                                    ->mapWithKeys(fn (string $source): array => [$source => (int) ($city['sources'][$source] ?? 0)])
                                    ->all();

                                return $city;
                            })
                            ->sortByDesc('leads_count')
                            ->values()
                            ->all();

                        return $team;
                    })
                    ->sortByDesc('total_leads_count')
                    ->values()
                    ->all();

                return $recruiter;
            })
            ->sortByDesc('total_leads_count')
            ->values()
            ->all();

        return [
            'pipeline_id' => $pipelineId ?: null,
            'pipeline_name' => $pipelineName,
            'recruiter_field_found' => true,
            'manager_field_found' => true,
            'team_field_found' => true,
            'city_field_found' => true,
            'source_field_found' => $sourceField !== null,
            'team_field_name' => $teamField->name,
            'city_field_name' => $cityField->name,
            'source_field_name' => $sourceField?->name ?? self::SOURCE_FIELD_NAME,
            'total_leads_count' => $totalLeads,
            'without_team_count' => $withoutTeamCount,
            'source_columns' => $sourceColumns,
            'recruiters' => $recruiters,
        ];
    }

    private function buildProjectCityVacancyBreakdown(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null, array $config = [], string $timezone = 'UTC'): array
    {
        $pipelineId = (int) data_get($config, 'pipeline_id', 0);
        $pipelineName = data_get($config, 'pipeline_name');
        $fieldQuery = CrmCustomFieldSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads');

        $recruiterField = $this->leadField($fieldQuery, (int) data_get($config, 'recruiter_field_id', 0), (string) (data_get($config, 'recruiter_field_name') ?: self::RECRUITER_FIELD_NAME));
        $managerField = $this->leadField($fieldQuery, (int) data_get($config, 'manager_field_id', 0), (string) (data_get($config, 'manager_field_name') ?: self::MANAGER_FIELD_NAME));
        $teamField = $this->leadField($fieldQuery, (int) data_get($config, 'team_field_id', 0), (string) (data_get($config, 'team_field_name') ?: self::TEAM_FIELD_NAME));
        $projectField = $this->leadField($fieldQuery, (int) data_get($config, 'project_field_id', 0), (string) (data_get($config, 'project_field_name') ?: self::PROJECT_FIELD_NAME));
        $cityField = $this->leadField($fieldQuery, (int) data_get($config, 'city_field_id', 0), (string) (data_get($config, 'city_field_name') ?: self::CITY_FIELD_NAME));
        $vacancyField = $this->leadField($fieldQuery, (int) data_get($config, 'vacancy_field_id', 0), (string) (data_get($config, 'vacancy_field_name') ?: self::VACANCY_FIELD_NAME));
        $sourceField = $this->leadField($fieldQuery, (int) data_get($config, 'source_field_id', 0), (string) (data_get($config, 'source_field_name') ?: self::SOURCE_FIELD_NAME));

        $recruiterEnumIdsByValue = $recruiterField ? $this->enumIdsByValue($recruiterField) : [];
        $managerEnumIdsByValue = $managerField ? $this->enumIdsByValue($managerField) : [];
        $teamEnumIdsByValue = $teamField ? $this->enumIdsByValue($teamField) : [];
        $projectEnumIdsByValue = $projectField ? $this->enumIdsByValue($projectField) : [];
        $cityEnumIdsByValue = $cityField ? $this->enumIdsByValue($cityField) : [];
        $vacancyEnumIdsByValue = $vacancyField ? $this->enumIdsByValue($vacancyField) : [];
        $sourceEnumIdsByValue = $sourceField ? $this->enumIdsByValue($sourceField) : [];

        $allSourceNames = [];
        $totalLeads = 0;
        $useCustomDateFields = (bool) data_get($config, 'use_custom_date_fields', false);

        $commonReturn = [
            'pipeline_id' => $pipelineId ?: null,
            'pipeline_name' => $pipelineName,
            'manager_field_found' => $managerField !== null,
            'manager_field_name' => $managerField?->name ?? self::MANAGER_FIELD_NAME,
            'recruiter_field_found' => $recruiterField !== null,
            'recruiter_field_name' => $recruiterField?->name ?? self::RECRUITER_FIELD_NAME,
            'team_field_found' => $teamField !== null,
            'team_field_name' => $teamField?->name ?? self::TEAM_FIELD_NAME,
            'project_field_found' => $projectField !== null,
            'project_field_name' => $projectField?->name ?? self::PROJECT_FIELD_NAME,
            'city_field_found' => $cityField !== null,
            'city_field_name' => $cityField?->name ?? self::CITY_FIELD_NAME,
            'vacancy_field_found' => $vacancyField !== null,
            'vacancy_field_name' => $vacancyField?->name ?? self::VACANCY_FIELD_NAME,
            'source_field_found' => $sourceField !== null,
            'source_field_name' => $sourceField?->name ?? self::SOURCE_FIELD_NAME,
        ];

        if (!$useCustomDateFields) {
            // PROD: group by project → city → vacancy
            $projects = [];

            $prodCallback = function ($leads) use (&$projects, &$allSourceNames, &$totalLeads, $recruiterField, $projectField, $cityField, $vacancyField, $sourceField, $recruiterEnumIdsByValue, $projectEnumIdsByValue, $cityEnumIdsByValue, $vacancyEnumIdsByValue, $sourceEnumIdsByValue): void {
                foreach ($leads as $lead) {
                    $customFields = $lead->custom_fields_values ?? [];
                    if ($recruiterField !== null && $this->recruiterEnumIds($customFields, (int) $recruiterField->amo_field_id, $recruiterField->name, $recruiterEnumIdsByValue) === []) {
                        continue;
                    }
                    $cityValues = $cityField ? $this->fieldValueLabels($customFields, (int) $cityField->amo_field_id, $cityField->name, $cityEnumIdsByValue) : [];
                    $projectValues = $projectField ? $this->fieldValueLabels($customFields, (int) $projectField->amo_field_id, $projectField->name, $projectEnumIdsByValue) : [];
                    $vacancyValues = $vacancyField ? $this->fieldValueLabels($customFields, (int) $vacancyField->amo_field_id, $vacancyField->name, $vacancyEnumIdsByValue) : [];
                    $sourceValues = $sourceField ? $this->fieldValueLabels($customFields, (int) $sourceField->amo_field_id, $sourceField->name, $sourceEnumIdsByValue) : [];
                    $projectKeys = $projectValues ?: ['Без проекта'];
                    $cityKeys = $cityValues ?: ['—'];
                    $vacancyKeys = $vacancyValues ?: ['—'];
                    $sourceKeys = $sourceValues ?: ['—'];
                    foreach ($sourceKeys as $sourceName) { $allSourceNames[$sourceName] = true; }
                    $totalLeads++;
                    foreach ($projectKeys as $projectName) {
                        $projects[$projectName] ??= ['name' => $projectName, 'total_leads_count' => 0, 'cities' => []];
                        $projects[$projectName]['total_leads_count']++;
                        foreach ($cityKeys as $cityName) {
                            $projects[$projectName]['cities'][$cityName] ??= ['name' => $cityName, 'leads_count' => 0, 'vacancies' => []];
                            $projects[$projectName]['cities'][$cityName]['leads_count']++;
                            foreach ($vacancyKeys as $vacancyName) {
                                $projects[$projectName]['cities'][$cityName]['vacancies'][$vacancyName] ??= ['leads_count' => 0, 'sources' => []];
                                $projects[$projectName]['cities'][$cityName]['vacancies'][$vacancyName]['leads_count']++;
                                foreach ($sourceKeys as $sourceName) {
                                    $projects[$projectName]['cities'][$cityName]['vacancies'][$vacancyName]['sources'][$sourceName] ??= 0;
                                    $projects[$projectName]['cities'][$cityName]['vacancies'][$vacancyName]['sources'][$sourceName]++;
                                }
                            }
                        }
                    }
                }
            };

            CrmEntitySnapshot::query()
                ->select(['id', 'external_id', 'custom_fields_values'])
                ->where('amo_account_id', $account->id)
                ->where('entity_type', 'leads')
                ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId))
                ->when($from, fn ($q) => $q->where('entity_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('entity_created_at', '<=', $to))
                ->orderBy('id')
                ->chunkById(500, $prodCallback);

            $sourceColumns = array_keys($allSourceNames);

            $projectsList = collect($projects)
                ->map(function (array $project): array {
                    $project['cities'] = collect($project['cities'])
                        ->map(function (array $city): array {
                            $city['vacancies'] = collect($city['vacancies'])
                                ->map(fn ($data, $name) => ['name' => $name, 'leads_count' => $data['leads_count'], 'sources' => $data['sources']])
                                ->sortByDesc('leads_count')
                                ->values()
                                ->all();
                            return $city;
                        })
                        ->sortByDesc('leads_count')
                        ->values()
                        ->all();
                    return $project;
                })
                ->sortByDesc('total_leads_count')
                ->values()
                ->all();

            return array_merge($commonReturn, [
                'source_columns' => $sourceColumns,
                'total_leads_count' => $totalLeads,
                'projects' => $projectsList,
                'teams' => [],
            ]);
        }

        // DEV: group by team → project → city → vacancy
        $teams = [];
        $transferDateFieldId = (int) data_get($config, 'transfer_date_field_id', self::TRANSFER_DATE_FIELD_ID);
        $fromDate = $from?->toDateString();
        $toDate = $to?->toDateString();

        $devCallback = function ($leads) use (&$teams, &$allSourceNames, &$totalLeads, $recruiterField, $teamField, $projectField, $cityField, $vacancyField, $sourceField, $recruiterEnumIdsByValue, $teamEnumIdsByValue, $projectEnumIdsByValue, $cityEnumIdsByValue, $vacancyEnumIdsByValue, $sourceEnumIdsByValue): void {
            foreach ($leads as $lead) {
                $customFields = $lead->custom_fields_values ?? [];
                if ($recruiterField !== null && $this->recruiterEnumIds($customFields, (int) $recruiterField->amo_field_id, $recruiterField->name, $recruiterEnumIdsByValue) === []) {
                    continue;
                }
                $teamValues = $teamField ? $this->fieldValueLabels($customFields, (int) $teamField->amo_field_id, $teamField->name, $teamEnumIdsByValue) : [];
                $cityValues = $cityField ? $this->fieldValueLabels($customFields, (int) $cityField->amo_field_id, $cityField->name, $cityEnumIdsByValue) : [];
                $projectValues = $projectField ? $this->fieldValueLabels($customFields, (int) $projectField->amo_field_id, $projectField->name, $projectEnumIdsByValue) : [];
                $vacancyValues = $vacancyField ? $this->fieldValueLabels($customFields, (int) $vacancyField->amo_field_id, $vacancyField->name, $vacancyEnumIdsByValue) : [];
                $sourceValues = $sourceField ? $this->fieldValueLabels($customFields, (int) $sourceField->amo_field_id, $sourceField->name, $sourceEnumIdsByValue) : [];
                $teamKeys = $teamValues ?: ['—'];
                $projectKeys = $projectValues ?: ['Без проекта'];
                $cityKeys = $cityValues ?: ['—'];
                $vacancyKeys = $vacancyValues ?: ['—'];
                $sourceKeys = $sourceValues ?: ['—'];
                foreach ($sourceKeys as $sourceName) { $allSourceNames[$sourceName] = true; }
                $totalLeads++;
                foreach ($teamKeys as $teamName) {
                    $teams[$teamName] ??= ['name' => $teamName, 'total_leads_count' => 0, 'projects' => []];
                    $teams[$teamName]['total_leads_count']++;
                    foreach ($projectKeys as $projectName) {
                        $teams[$teamName]['projects'][$projectName] ??= ['name' => $projectName, 'total_leads_count' => 0, 'cities' => []];
                        $teams[$teamName]['projects'][$projectName]['total_leads_count']++;
                        foreach ($cityKeys as $cityName) {
                            $teams[$teamName]['projects'][$projectName]['cities'][$cityName] ??= ['name' => $cityName, 'leads_count' => 0, 'vacancies' => []];
                            $teams[$teamName]['projects'][$projectName]['cities'][$cityName]['leads_count']++;
                            foreach ($vacancyKeys as $vacancyName) {
                                $teams[$teamName]['projects'][$projectName]['cities'][$cityName]['vacancies'][$vacancyName] ??= ['leads_count' => 0, 'sources' => []];
                                $teams[$teamName]['projects'][$projectName]['cities'][$cityName]['vacancies'][$vacancyName]['leads_count']++;
                                foreach ($sourceKeys as $sourceName) {
                                    $teams[$teamName]['projects'][$projectName]['cities'][$cityName]['vacancies'][$vacancyName]['sources'][$sourceName] ??= 0;
                                    $teams[$teamName]['projects'][$projectName]['cities'][$cityName]['vacancies'][$vacancyName]['sources'][$sourceName]++;
                                }
                            }
                        }
                    }
                }
            }
        };

        CrmEntitySnapshot::query()
            ->select(['id', 'external_id', 'name', 'entity_created_at', 'custom_fields_values'])
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'leads')
            ->when($pipelineId > 0, fn ($q) => $q->where('pipeline_id', $pipelineId)->forceIndex('crm_entity_snapshots_pipeline_id_index'))
            ->orderBy('id')
            ->chunkById(500, function ($leads) use ($devCallback, $transferDateFieldId, $fromDate, $toDate, $timezone, $recruiterField, $recruiterEnumIdsByValue, $managerField, $managerEnumIdsByValue): void {
                $filtered = $leads->filter(function ($lead) use ($transferDateFieldId, $fromDate, $toDate, $timezone, $recruiterField, $recruiterEnumIdsByValue, $managerField, $managerEnumIdsByValue): bool {
                    $customFields = $lead->custom_fields_values ?? [];
                    if ($recruiterField !== null && $this->recruiterEnumIds($customFields, (int) $recruiterField->amo_field_id, $recruiterField->name, $recruiterEnumIdsByValue) === []) {
                        return false;
                    }
                    $managerFieldId = (int) ($managerField?->amo_field_id ?? 0);
                    $transferDate = $this->transferEffectiveDate($customFields, $transferDateFieldId, $managerFieldId, self::MANAGER_FIELD_NAME, $managerEnumIdsByValue, $lead->entity_created_at, $timezone);
                    return $this->dateInPeriod($transferDate, $fromDate, $toDate);
                });
                $devCallback($filtered);
            });

        $sourceColumns = array_keys($allSourceNames);

        $teamsList = collect($teams)
            ->map(function (array $team): array {
                $team['projects'] = collect($team['projects'])
                    ->map(function (array $project): array {
                        $project['cities'] = collect($project['cities'])
                            ->map(function (array $city): array {
                                $city['vacancies'] = collect($city['vacancies'])
                                    ->map(fn ($data, $name) => ['name' => $name, 'leads_count' => $data['leads_count'], 'sources' => $data['sources']])
                                    ->sortByDesc('leads_count')
                                    ->values()
                                    ->all();
                                return $city;
                            })
                            ->sortByDesc('leads_count')
                            ->values()
                            ->all();
                        return $project;
                    })
                    ->sortByDesc('total_leads_count')
                    ->values()
                    ->all();
                return $team;
            })
            ->sortByDesc('total_leads_count')
            ->values()
            ->all();

        return array_merge($commonReturn, [
            'source_columns' => $sourceColumns,
            'total_leads_count' => $totalLeads,
            'projects' => [],
            'teams' => $teamsList,
        ]);
    }

    private function projectCityVacancyBreakdownCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config, string $timezone = 'UTC'): string
    {
        $version = $this->leadReportCacheVersion(
            $account,
            $config,
            [],
            [
                'recruiter' => self::RECRUITER_FIELD_NAME,
                'project' => self::PROJECT_FIELD_NAME,
                'city' => self::CITY_FIELD_NAME,
                'vacancy' => self::VACANCY_FIELD_NAME,
                'source' => self::SOURCE_FIELD_NAME,
                ...(data_get($config, 'use_custom_date_fields') ? ['manager' => self::MANAGER_FIELD_NAME, 'team' => self::TEAM_FIELD_NAME, 'transfer_date_field_id' => self::TRANSFER_DATE_FIELD_ID] : []),
            ],
        );

        return implode(':', [
            'amo_project_city_vacancy_breakdown',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            $timezone,
            data_get($config, 'pipeline_id') ?: 'all',
            data_get($config, 'project_field_id') ?: data_get($config, 'project_field_name', self::PROJECT_FIELD_NAME),
            data_get($config, 'city_field_id') ?: data_get($config, 'city_field_name', self::CITY_FIELD_NAME),
            data_get($config, 'vacancy_field_id') ?: data_get($config, 'vacancy_field_name', self::VACANCY_FIELD_NAME),
            data_get($config, 'source_field_id') ?: data_get($config, 'source_field_name', self::SOURCE_FIELD_NAME),
            data_get($config, 'use_custom_date_fields') ? 'dev' : 'prod',
        ]);
    }

    private function recruiterScheduleBreakdownCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config, string $timezone = 'UTC'): string
    {
        $version = $this->leadReportCacheVersion(
            $account,
            $config,
            ['status_id'],
            [
                'recruiter' => self::RECRUITER_FIELD_NAME,
                'manager' => self::MANAGER_FIELD_NAME,
                ...(data_get($config, 'use_custom_date_fields') ? ['transfer_date_field_id' => self::TRANSFER_DATE_FIELD_ID] : []),
            ],
        );

        return implode(':', [
            'amo_recruiter_schedule_breakdown',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            $timezone,
            data_get($config, 'pipeline_id') ?: 'all',
            data_get($config, 'success_status_id') ?: 'none',
            data_get($config, 'recruiter_field_id') ?: data_get($config, 'recruiter_field_name', self::RECRUITER_FIELD_NAME),
            data_get($config, 'use_custom_date_fields') ? 'dev' : 'prod',
        ]);
    }

    private function shiftDateLeadsCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config, string $timezone = 'UTC'): string
    {
        $version = $this->leadReportCacheVersion(
            $account,
            [...$config, 'pipeline_id' => 0],
            ['name', 'status_id'],
            [
                'shift_date' => self::SHIFT_DATE_FIELD_NAME,
                self::CITY_FIELD_NAME,
                self::TEAM_FIELD_NAME,
                self::MANAGER_FIELD_NAME,
                self::RECRUITER_FIELD_NAME,
            ],
        );

        return implode(':', [
            'amo_shift_date_leads',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            $timezone,
            data_get($config, 'shift_date_field_id') ?: data_get($config, 'shift_date_field_name', self::SHIFT_DATE_FIELD_NAME),
        ]);
    }

    private function avitoCabinetBreakdownCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to): string
    {
        $version = $this->leadReportCacheVersion($account, [], ['status_id', 'tags']);

        return implode(':', [
            'amo_avito_cabinet_breakdown',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
        ]);
    }

    private function managerPipelineStatsCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config = []): string
    {
        $version = $this->leadReportCacheVersion(
            $account,
            [...$config, 'pipeline_id' => 0],
            ['status_id', 'responsible_user_id'],
            [
                'project' => self::PROJECT_FIELD_NAME,
                'city' => self::CITY_FIELD_NAME,
                'vacancy' => self::VACANCY_FIELD_NAME,
                self::FIFTH_SHIFT_FIELD_NAME,
            ],
            true,
        );

        return implode(':', [
            'amo_manager_pipeline_stats_v3',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            data_get($config, 'project_field_id') ?: data_get($config, 'project_field_name', self::PROJECT_FIELD_NAME),
            data_get($config, 'city_field_id') ?: data_get($config, 'city_field_name', self::CITY_FIELD_NAME),
            data_get($config, 'vacancy_field_id') ?: data_get($config, 'vacancy_field_name', self::VACANCY_FIELD_NAME),
            ...$this->managerPipelineTeamCacheSuffix($account, $config),
        ]);
    }

    private function managerPipelineAvitoCabinetCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config = []): string
    {
        $version = $this->leadReportCacheVersion($account, [], isset($config['manager_team_id']) ? ['status_id', 'tags', 'responsible_user_id'] : ['status_id', 'tags']);

        return implode(':', [
            'amo_manager_pipeline_avito_cabinet',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            ...$this->managerPipelineTeamCacheSuffix($account, $config),
        ]);
    }

    private function managerLeadDistributionCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config, string $timezone = 'UTC'): string
    {
        $version = $this->leadReportCacheVersion(
            $account,
            $config,
            ['status_id'],
            [
                'manager' => self::MANAGER_FIELD_NAME,
                'project' => self::PROJECT_FIELD_NAME,
                'city' => self::CITY_FIELD_NAME,
                'vacancy' => self::VACANCY_FIELD_NAME,
                ...(data_get($config, 'use_custom_date_fields') ? ['transfer_date_field_id' => self::TRANSFER_DATE_FIELD_ID] : []),
            ],
        );

        return implode(':', [
            'amo_manager_lead_distribution',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            $timezone,
            data_get($config, 'pipeline_id') ?: 'all',
            data_get($config, 'manager_field_id') ?: data_get($config, 'manager_field_name', self::MANAGER_FIELD_NAME),
            data_get($config, 'success_status_id') ?: 'none',
            data_get($config, 'manager_plan_percent') ?: self::DEFAULT_MANAGER_PLAN_PERCENT,
            data_get($config, 'project_field_id') ?: data_get($config, 'project_field_name', self::PROJECT_FIELD_NAME),
            data_get($config, 'city_field_id') ?: data_get($config, 'city_field_name', self::CITY_FIELD_NAME),
            data_get($config, 'vacancy_field_id') ?: data_get($config, 'vacancy_field_name', self::VACANCY_FIELD_NAME),
            data_get($config, 'use_custom_date_fields') ? 'dev' : 'prod',
        ]);
    }

    private function recruiterLeadDistributionCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config, string $timezone = 'UTC'): string
    {
        $version = $this->leadReportCacheVersion(
            $account,
            $config,
            data_get($config, 'use_custom_date_fields') ? ['name'] : [],
            [
                'recruiter' => self::RECRUITER_FIELD_NAME,
                'manager' => self::MANAGER_FIELD_NAME,
                ...(data_get($config, 'use_custom_date_fields') ? ['taken_to_work_field_id' => self::TAKEN_TO_WORK_FIELD_ID, 'transfer_date_field_id' => self::TRANSFER_DATE_FIELD_ID] : []),
            ],
        );

        return implode(':', [
            'amo_recruiter_lead_distribution',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            $timezone,
            data_get($config, 'pipeline_id') ?: 'all',
            data_get($config, 'recruiter_field_id') ?: data_get($config, 'recruiter_field_name', self::RECRUITER_FIELD_NAME),
            data_get($config, 'manager_field_id') ?: data_get($config, 'manager_field_name', self::MANAGER_FIELD_NAME),
            data_get($config, 'use_custom_date_fields') ? 'dev' : 'prod',
        ]);
    }

    private function recruiterTeamCityBreakdownCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to, array $config, string $timezone = 'UTC'): string
    {
        $version = $this->leadReportCacheVersion(
            $account,
            $config,
            [],
            [
                'recruiter' => self::RECRUITER_FIELD_NAME,
                'manager' => self::MANAGER_FIELD_NAME,
                'team' => self::TEAM_FIELD_NAME,
                'city' => self::CITY_FIELD_NAME,
                'source' => self::SOURCE_FIELD_NAME,
                ...(data_get($config, 'use_custom_date_fields') ? ['transfer_date_field_id' => self::TRANSFER_DATE_FIELD_ID] : []),
            ],
        );

        return implode(':', [
            'amo_recruiter_team_city_breakdown',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
            $timezone,
            data_get($config, 'pipeline_id') ?: 'all',
            data_get($config, 'recruiter_field_id') ?: data_get($config, 'recruiter_field_name', self::RECRUITER_FIELD_NAME),
            data_get($config, 'team_field_id') ?: data_get($config, 'team_field_name', self::TEAM_FIELD_NAME),
            data_get($config, 'city_field_id') ?: data_get($config, 'city_field_name', self::CITY_FIELD_NAME),
            data_get($config, 'source_field_id') ?: data_get($config, 'source_field_name', self::SOURCE_FIELD_NAME),
            data_get($config, 'use_custom_date_fields') ? 'dev' : 'prod',
        ]);
    }

    private function recruiterEnumIds(array $customFields, int $fieldId, string $fieldName, array $enumIdsByValue): array
    {
        $enumIds = [];

        foreach ($this->recruiterFieldValues($customFields, $fieldId, $fieldName, $enumIdsByValue) as $value) {
            $enumId = (int) $value['enum_id'];

            if ($enumId > 0) {
                $enumIds[$enumId] = true;
            }
        }

        return array_keys($enumIds);
    }

    private function recruiterFieldValues(array $customFields, int $fieldId, string $fieldName, array $enumIdsByValue): array
    {
        $fieldValues = [];

        foreach ($customFields as $customField) {
            $currentFieldId = (int) ($customField['field_id'] ?? $customField['id'] ?? 0);
            $currentFieldName = (string) ($customField['field_name'] ?? $customField['name'] ?? '');

            if ($currentFieldId !== $fieldId && $currentFieldName !== $fieldName) {
                continue;
            }

            foreach (($customField['values'] ?? []) as $value) {
                $enumId = (int) ($value['enum_id'] ?? $value['enum'] ?? 0);

                if ($enumId <= 0 && isset($value['value'])) {
                    $enumId = $enumIdsByValue[$this->normaliseRecruiterValue($value['value'])] ?? 0;
                }

                $fieldValues[] = [
                    'enum_id' => $enumId ?: null,
                    'value' => (string) ($value['value'] ?? ''),
                ];
            }
        }

        return $fieldValues;
    }

    private function fieldHasAnyValue(array $customFields, int $fieldId, string $fieldName, array $enumIdsByValue): bool
    {
        return collect($this->recruiterFieldValues($customFields, $fieldId, $fieldName, $enumIdsByValue))
            ->contains(fn (array $value): bool => (int) $value['enum_id'] > 0 || trim((string) $value['value']) !== '');
    }

    private function leadField($fieldQuery, int $fieldId, string $fieldName): ?CrmCustomFieldSnapshot
    {
        return $fieldId > 0
            ? (clone $fieldQuery)->where('amo_field_id', $fieldId)->first()
            : (clone $fieldQuery)->where('name', $fieldName)->first();
    }

    private function enumIdsByValue(CrmCustomFieldSnapshot $field): array
    {
        return collect($field->enums ?? [])
            ->filter(fn (array $enum): bool => isset($enum['id']) && isset($enum['value']))
            ->mapWithKeys(fn (array $enum): array => [$this->normaliseRecruiterValue($enum['value']) => (int) $enum['id']])
            ->all();
    }

    private function enumNamesById(CrmCustomFieldSnapshot $field): array
    {
        return collect($field->enums ?? [])
            ->filter(fn (array $enum): bool => isset($enum['id']) && isset($enum['value']))
            ->mapWithKeys(fn (array $enum): array => [(int) $enum['id'] => (string) $enum['value']])
            ->all();
    }

    private function fieldValueLabels(array $customFields, int $fieldId, string $fieldName, array $enumIdsByValue): array
    {
        return collect($this->recruiterFieldValues($customFields, $fieldId, $fieldName, $enumIdsByValue))
            ->map(fn (array $value): string => trim((string) $value['value']))
            ->filter(fn (string $value): bool => $value !== '')
            ->unique()
            ->values()
            ->all();
    }

    private function normaliseRecruiterValue(mixed $value): string
    {
        return mb_strtolower(trim((string) $value));
    }

    // Parse a date custom field (stored as Unix timestamp = midnight in account timezone).
    private function customDateFieldValue(array $customFields, int $fieldId, string $timezone): ?Carbon
    {
        foreach ($customFields as $field) {
            $fId = (int) ($field['field_id'] ?? $field['id'] ?? 0);
            if ($fId !== $fieldId) {
                continue;
            }
            $value = $field['values'][0]['value'] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            return is_numeric($value)
                ? Carbon::createFromTimestamp((int) $value, $timezone)
                : Carbon::parse((string) $value, $timezone);
        }
        return null;
    }

    // Y-m-d string comparison to avoid DST edge cases.
    private function dateInPeriod(?Carbon $date, ?string $fromDate, ?string $toDate): bool
    {
        if ($date === null) {
            return false;
        }
        $d = $date->toDateString();
        if ($fromDate !== null && $d < $fromDate) {
            return false;
        }
        if ($toDate !== null && $d > $toDate) {
            return false;
        }
        return true;
    }

    private function effectiveDate(array $customFields, int $fieldId, ?Carbon $entityCreatedAt, string $timezone): ?Carbon
    {
        $fieldDate = $this->customDateFieldValue($customFields, $fieldId, $timezone);
        if ($fieldDate !== null) {
            return $fieldDate;
        }
        return $entityCreatedAt?->copy()->setTimezone($timezone);
    }

    /**
     * Effective transfer date:
     * - field 1435403 filled → use it
     * - field not filled but manager is set → fall back to entity_created_at
     * - neither → null (not transferred)
     */
    private function transferEffectiveDate(array $customFields, int $transferFieldId, int $managerFieldId, string $managerFieldName, array $managerEnumIdsByValue, ?Carbon $entityCreatedAt, string $timezone): ?Carbon
    {
        $fieldDate = $this->customDateFieldValue($customFields, $transferFieldId, $timezone);
        if ($fieldDate !== null) {
            return $fieldDate;
        }
        if ($managerFieldId > 0 && $this->fieldHasAnyValue($customFields, $managerFieldId, $managerFieldName, $managerEnumIdsByValue)) {
            return $entityCreatedAt?->copy()->setTimezone($timezone);
        }
        return null;
    }

    private function buildCompletedOverdueDashboard(AmoAccount $account, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $users = AmoUsersSnapshot::query()
            ->where('amo_account_id', $account->id)
            ->get()
            ->keyBy('amo_user_id');
        $rows = [];

        CrmEntitySnapshot::query()
            ->select(['id', 'responsible_user_id', 'entity_created_at', 'raw'])
            ->forceIndex('ces_account_type_id')
            ->where('amo_account_id', $account->id)
            ->where('entity_type', 'tasks')
            ->orderBy('id')
            ->chunkById(500, function ($tasks) use (&$rows, $users, $from, $to): void {
                foreach ($tasks as $task) {
                    $raw = $task->raw ?? [];
                    $responsibleId = (int) ($task->responsible_user_id ?? 0);
                    $user = $users->get($responsibleId);

                    if ($responsibleId <= 0 || $user === null || ! (bool) ($raw['is_completed'] ?? false)) {
                        continue;
                    }

                    $completeTill = $this->timestamp($raw['complete_till'] ?? null);
                    $completedAt = $this->completionTime($raw) ?? $completeTill;

                    if (! $this->inPeriod($task->entity_created_at, $from, $to)) {
                        continue;
                    }

                    $groupId = $user->group_id ? (int) $user->group_id : 0;
                    $rows[$groupId] ??= [
                        'group_id' => $groupId ?: null,
                        'group_name' => $this->groupName($user),
                        'users' => [],
                    ];
                    $rows[$groupId]['users'][$responsibleId] ??= [
                        'id' => $responsibleId,
                        'name' => $user->name,
                        'completed_count' => 0,
                        'completed_overdue_count' => 0,
                        'overdue_rate' => 0.0,
                    ];

                    $rows[$groupId]['users'][$responsibleId]['completed_count']++;

                    if ($completeTill !== null && $completedAt !== null && $completedAt->greaterThan($completeTill)) {
                        $rows[$groupId]['users'][$responsibleId]['completed_overdue_count']++;
                    }
                }
            });

        return collect($rows)
            ->map(function (array $group): array {
                $group['users'] = collect($group['users'])
                    ->map(function (array $user): array {
                        $user['overdue_rate'] = $user['completed_count'] > 0
                            ? round($user['completed_overdue_count'] / $user['completed_count'] * 100, 1)
                            : 0.0;

                        return $user;
                    })
                    ->sortByDesc('completed_overdue_count')
                    ->values()
                    ->all();

                $group['completed_count'] = collect($group['users'])->sum('completed_count');
                $group['completed_overdue_count'] = collect($group['users'])->sum('completed_overdue_count');

                return $group;
            })
            ->sortBy('group_name')
            ->values()
            ->all();
    }

    private function statisticsCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to): string
    {
        $version = $this->dashboardCacheVersion($account, 'tasks');

        return implode(':', [
            'amo_task_statistics',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
        ]);
    }

    private function userOverdueTasksCacheKey(AmoAccount $account, int $userId, ?Carbon $from, ?Carbon $to): string
    {
        $version = $this->dashboardCacheVersion($account, 'tasks');

        return implode(':', [
            'amo_task_user_overdue_tasks_v2',
            $account->id,
            $userId,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
        ]);
    }

    private function dashboardCacheKey(AmoAccount $account, ?Carbon $from, ?Carbon $to): string
    {
        $version = $this->dashboardCacheVersion($account, 'tasks');

        return implode(':', [
            'amo_task_overdue_dashboard',
            $account->id,
            $version,
            $from?->timestamp ?? 'null',
            $to?->timestamp ?? 'null',
        ]);
    }

    private function dashboardCacheVersion(AmoAccount $account, string ...$entityTypes): string
    {
        // The global version still supports full refreshes after structure/settings changes.
        $keys = [$this->dashboardCacheVersionKey($account)];
        foreach ($entityTypes as $entityType) {
            $keys[] = $this->dashboardCacheVersionKey($account, $entityType);
        }
        $versions = Cache::many($keys);

        return hash('sha256', implode(':', array_map(fn (string $key): string => $versions[$key] ?? 'initial', $keys)));
    }

    private function dashboardCacheVersionKey(AmoAccount $account, ?string $entityType = null): string
    {
        return "amo_task_overdue_dashboard_version:{$account->id}".($entityType === null ? '' : ":{$entityType}");
    }

    private function inPeriod(?Carbon $date, ?Carbon $from, ?Carbon $to): bool
    {
        if ($date === null) {
            return false;
        }

        // amoCRM displays task dates in UTC, so compare UTC date strings
        // to match what amoCRM shows in its filters.
        $dateStr = $date->utc()->toDateString();

        if ($from !== null && $dateStr < $from->toDateString()) {
            return false;
        }

        if ($to !== null && $dateStr > $to->toDateString()) {
            return false;
        }

        return true;
    }

    private function timestamp(mixed $timestamp): ?Carbon
    {
        return $timestamp ? Carbon::createFromTimestamp((int) $timestamp) : null;
    }

    private function completionTime(array $raw): ?Carbon
    {
        return $this->timestamp(data_get($raw, '_task_statistics.completed_at'));
    }

    private function groupName(AmoUsersSnapshot $user): string
    {
        return data_get($user->raw, '_embedded.groups.0.name')
            ?: data_get($user->raw, '_embedded.group.name')
            ?: data_get($user->raw, 'group.name')
            ?: ($user->group_id ? "Группа {$user->group_id}" : 'Отдел продаж');
    }

}
