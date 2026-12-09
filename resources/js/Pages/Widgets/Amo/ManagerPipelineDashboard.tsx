import { createPortal } from 'react-dom';
import { createContext, Fragment, useContext, useEffect, useState, type ReactNode } from 'react';
import { router, usePage } from '@inertiajs/react';
import { ChevronDown, Download, X } from 'lucide-react';
import {
    AccentSummary, buildUrl, EmptyState, type LoadState, ReportSection,
    SectionError, SectionSkeleton, useApiData, WidgetHeader,
} from './_shared/uiKit';
import { LocationBreakdownTable, type LocationBreakdownProject, type LocationFieldNames } from './_shared/LocationBreakdownTable';
import { ManagerOverdueTasksSection, type TaskStatisticsGroup } from './_shared/ManagerOverdueTasksSection';

// ─── Types ────────────────────────────────────────────────────────────────────

type Account = { name: string; base_domain: string };

type Period = { from: string; to: string; source: string; preset: string | null; label: string };

type StageCount = { status_id: number; count: number; percent: number };
type StageConversion = { count: number; base_count: number; percent: number | null; bypass_count: number; available: boolean };

type OverviewRow = {
    name: string;
    total_count: number;
    success_count: number;
    conversion_rate: number;
    qualified_to_ss: StageConversion;
    ss_to_schedule: StageConversion;
    stage_counts: StageCount[];
    projects: LocationBreakdownProject<'total_count' | 'success_count'>[];
};

type PipelineStage = { status_id: number; name: string };

type OverviewData = LocationFieldNames & {
    pipeline_found: boolean;
    pipeline_name: string;
    manager_field_found: boolean;
    manager_field_name: string;
    success_status_name: string;
    total_count: number;
    success_count: number;
    stages: PipelineStage[];
    rows: OverviewRow[];
};

type ShiftRow = {
    name: string;
    shift_count: number;
    fifth_shift_count: number;
};

type ShiftData = {
    pipeline_found: boolean;
    pipeline_name: string;
    manager_field_found: boolean;
    manager_field_name: string;
    success_status_name: string;
    fifth_shift_field_found: boolean;
    fifth_shift_field_name: string;
    shift_count: number;
    fifth_shift_count: number;
    rows: ShiftRow[];
};

type AvitoCabinetRow = {
    name: string;
    total_count: number;
    success_count: number;
};

type AvitoCabinetData = {
    pipeline_found: boolean;
    pipeline_name: string;
    success_status_name: string;
    cabinets: AvitoCabinetRow[];
};

type FunnelRow = {
    status_id: number;
    name: string;
    funnel_count: number;
    funnel_rate: number;
    avg_seconds_in_stage: number | null;
    transitions_observed: number;
    exit_success_count: number;
    exit_fail_count: number;
    exit_other_count: number;
    exit_success_rate: number;
    exit_fail_rate: number;
};

type FunnelData = {
    pipeline_found: boolean;
    pipeline_name: string;
    total_count: number;
    rows: FunnelRow[];
};

type LossReasonRow = {
    reason: string | null;
    name: string;
    count: number;
    percent: number;
    projects: LocationBreakdownProject<'count'>[];
};

type LossReasonsData = LocationFieldNames & {
    pipeline_found: boolean;
    pipeline_name: string;
    field_found: boolean;
    total_count: number;
    rows: LossReasonRow[];
};

type LeadItem = { id: string | number; name: string; created_at: string | null };
type LeadsResult = { leads: LeadItem[]; total: number; limited: boolean; limit: number };

type Links = {
    self: string;
    overview: string;
    overviewLeads: string;
    shiftBreakdown: string;
    shiftLeads: string;
    avitoCabinetBreakdown: string;
    avitoCabinetLeads: string;
    funnel: string;
    funnelLeads: string;
    lossReasons: string;
    lossReasonLeads: string;
    taskStatistics: string;
    userOverdueTasks: string;
    export: string;
};

type Team = { id: number; name: string };
type Props = { account: Account; period: Period; links: Links; teams: Team[]; team: number | null };

type ReportRequestCache = Map<string, Promise<unknown>>;
const ReportRequestCacheContext = createContext<ReportRequestCache | null>(null);

function ManagerReportLayout({ children }: { children: ReactNode }) {
    const [cache] = useState<ReportRequestCache>(() => new Map());
    return <ReportRequestCacheContext.Provider value={cache}>{children}</ReportRequestCacheContext.Provider>;
}

function useReportData<T>(url: string, params: Record<string, string | undefined>): LoadState<T> {
    const cache = useContext(ReportRequestCacheContext)!;
    const key = buildUrl(url, params);
    const [result, setResult] = useState<{ key: string; state: LoadState<T> }>({ key, state: { status: 'loading' } });
    useEffect(() => {
        let cancelled = false;
        let request = cache.get(key);
        if (!request) {
            request = fetch(key).then(async (response) => {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return (await response.json()).data;
            });
            cache.set(key, request);
        }
        request.then((data) => {
            if (!cancelled) setResult({ key, state: { status: 'loaded', data: data as T } });
        }).catch((error: unknown) => {
            cache.delete(key);
            if (!cancelled) setResult({ key, state: { status: 'error', message: String(error) } });
        });
        return () => { cancelled = true; };
    }, [key, cache]);
    return result.key === key ? result.state : { status: 'loading' };
}

function clampPercent(value: number): number {
    return Math.min(Math.max(value, 0), 100);
}

// ─── Leads modal (shared by both tables) ───────────────────────────────────────

type LeadsFilter = {
    leadsUrl: string;
    manager: string;
    extraParams: Record<string, string>;
    label: string;
};

function LeadsModal({ filter, from, to, baseDomain, onClose }: {
    filter: LeadsFilter;
    from: string;
    to: string;
    baseDomain: string;
    onClose: () => void;
}) {
    const state = useApiData<LeadsResult>(filter.leadsUrl, { from, to, manager: filter.manager, ...filter.extraParams });

    useEffect(() => {
        const handleKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
        document.addEventListener('keydown', handleKey);
        return () => document.removeEventListener('keydown', handleKey);
    }, [onClose]);

    return createPortal(
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true">
            <div className="absolute inset-0 bg-black/40 backdrop-blur-sm" onClick={onClose} aria-hidden="true" />
            <div className="relative z-10 flex max-h-[80vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-slate-200">
                <div className="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div>
                        <p className="text-xs font-semibold uppercase tracking-wider text-violet-500">Сделки</p>
                        <h2 className="mt-0.5 font-bold text-gray-900">{filter.label}</h2>
                    </div>
                    <button type="button" onClick={onClose} className="rounded-lg p-1.5 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600" aria-label="Закрыть">
                        <X className="size-5" />
                    </button>
                </div>
                {state.status === 'loading' && (
                    <div className="flex items-center justify-center py-16 text-slate-400">
                        <svg className="mr-2 size-5 animate-spin" viewBox="0 0 24 24" fill="none"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" /><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8z" /></svg>
                        Загрузка...
                    </div>
                )}
                {state.status === 'error' && (
                    <div className="px-6 py-8 text-center text-sm text-red-500">Ошибка загрузки: {state.message}</div>
                )}
                {state.status === 'loaded' && (
                    <>
                        {state.data.limited && (
                            <div className="border-b border-amber-100 bg-amber-50 px-6 py-2 text-xs text-amber-700">
                                Показаны первые {state.data.limit} из {state.data.total} сделок
                            </div>
                        )}
                        <div className="overflow-y-auto">
                            {state.data.leads.length === 0 ? (
                                <div className="px-6 py-8 text-center text-sm text-slate-400">Нет сделок</div>
                            ) : (
                                <table className="w-full text-left text-sm">
                                    <thead className="sticky top-0 bg-slate-50">
                                        <tr>
                                            <th className="px-6 py-3 text-xs font-semibold uppercase tracking-wider text-slate-500">Сделка</th>
                                            <th className="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-500">Дата создания</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {state.data.leads.map((lead) => (
                                            <tr key={lead.id} className="transition-colors hover:bg-violet-50/50">
                                                <td className="px-6 py-3">
                                                    <a
                                                        href={`https://${baseDomain}/leads/detail/${lead.id}`}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="font-medium text-violet-700 hover:underline"
                                                    >
                                                        {lead.name}
                                                    </a>
                                                </td>
                                                <td className="px-4 py-3 text-slate-500">{lead.created_at ?? '—'}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            )}
                        </div>
                        <div className="border-t border-slate-100 px-6 py-3 text-right text-xs text-slate-400">
                            Итого: {state.data.total} сделок
                        </div>
                    </>
                )}
            </div>
        </div>,
        document.body,
    );
}

function CountButton({ value, tone, onClick }: { value: number; tone?: 'default' | 'success'; onClick: () => void }) {
    const cls = tone === 'success'
        ? 'text-emerald-700 hover:text-emerald-900'
        : 'text-indigo-700 hover:text-indigo-900';
    return (
        <button type="button" className={`font-mono font-semibold tabular-nums underline-offset-2 hover:underline ${cls}`} onClick={onClick}>
            {value}
        </button>
    );
}

// ─── Overview section ───────────────────────────────────────────────────────

function StageConversionCell({ metric, onOpen, onBypass }: { metric: StageConversion; onOpen: () => void; onBypass: () => void }) {
    if (!metric.available) return <td className="px-4 py-3.5 text-right text-slate-400" title="В воронке не найдены необходимые этапы">—</td>;
    return (
        <td className="px-4 py-3.5 text-right">
            <div className="whitespace-nowrap">
                <CountButton value={metric.count} onClick={onOpen} />
                <span className="ml-1.5 text-xs text-slate-500">из {metric.base_count} · {metric.percent === null ? '—' : `${metric.percent}%`}</span>
            </div>
            {metric.bypass_count > 0 && (
                <button type="button" className="mt-1 whitespace-nowrap text-xs text-amber-700 underline-offset-2 hover:underline" onClick={onBypass}
                    title="Встал в график без ранее зафиксированного СС в доступной истории. При неполной истории фактический маршрут неизвестен.">
                    Обход СС: {metric.bypass_count}
                </button>
            )}
        </td>
    );
}

function OverviewSection({ state, leadsUrl, funnelLeadsUrl, onOpenLeads }: {
    state: LoadState<OverviewData>;
    leadsUrl: string;
    funnelLeadsUrl: string;
    onOpenLeads: (filter: LeadsFilter) => void;
}) {
    const [expandedManagers, setExpandedManagers] = useState<Set<string>>(() => new Set());
    const toggleExpanded = (name: string) => setExpandedManagers((prev) => {
        const next = new Set(prev);
        if (next.has(name)) next.delete(name); else next.add(name);
        return next;
    });

    if (state.status === 'loading') return <SectionSkeleton rows={4} />;
    if (state.status === 'error') return <SectionError message={state.message} />;
    const data = state.data;

    if (!data.pipeline_found) {
        return (
            <ReportSection eyebrow="Менеджеры подбор" title="Общее количество сделок по менеджерам">
                <div className="px-5 py-8">
                    <EmptyState>Воронка «Менеджеры подбор» не найдена. Запустите синхронизацию структуры CRM.</EmptyState>
                </div>
            </ReportSection>
        );
    }

    return (
        <ReportSection
            eyebrow="Менеджеры подбор"
            title={`Сделки по полю "${data.manager_field_name}" и конверсия в «${data.success_status_name}»`}
            description={`Воронка: ${data.pipeline_name}. Только закрытые сделки, созданные в выбранном периоде («${data.success_status_name}» + «Закрыто и не реализовано») — сделки в работе не учитываются, поэтому «Сделок за период» = «${data.success_status_name}» + отказы. Колонки по этапам — реально ли сделка была на этом статусе (по истории переходов и текущему статусу; переходы фиксируются примерно с 1 августа 2026, более ранние — только по текущему статусу). Нажмите на число — откроется список сделок.`}
            aside={<AccentSummary label="Всего сделок" value={data.total_count} note={`Встал в график: ${data.success_count}`} tone="brand" />}
        >
            <p className="border-b border-slate-100 px-5 py-3 text-xs leading-relaxed text-slate-500">
                В новых конверсиях прямой выход в график учитывается как прохождение СС. База второй конверсии — сделки на СС и прямые выходы в график без дублей.
                {' '}«Обход СС» означает выход в график без ранее зафиксированного СС в доступной истории; история до 1 августа 2026 может быть неполной.
                {' '}При пустой базе процент не рассчитывается (—). Учитывается достижение этапа по истории, даже если сделка позднее закрыта с отказом.
            </p>
            {data.rows.length > 0 ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-gradient-to-r from-slate-50 to-slate-100/50">
                            <tr>
                                <th className="bg-slate-50 px-5 py-3.5 text-xs font-semibold uppercase tracking-wider text-slate-500 sm:sticky sm:left-0">Менеджер</th>
                                <th className="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Сделок за период</th>
                                <th className="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Встал в график</th>
                                <th className="px-4 py-3.5 text-xs font-semibold uppercase tracking-wider text-slate-500">Конверсия</th>
                                <th className="min-w-52 px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500"
                                    title="Из сделок с зафиксированной квалификацией: дошли до СС или напрямую в график после квалификации.">Конверсия Квал. лид в Направлен на СС</th>
                                <th className="min-w-52 px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500"
                                    title="Достигли графика / (были на СС или вышли в график напрямую). Каждая сделка считается один раз.">Конверсия Направлен на СС в Встал в график</th>
                                {data.stages.map((stage) => (
                                    <th key={stage.status_id} className="whitespace-nowrap px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">
                                        {stage.name}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {data.rows.map((row) => {
                                const isExpanded = expandedManagers.has(row.name);
                                return (
                                <Fragment key={row.name}>
                                <tr className="transition-colors hover:bg-violet-50/50">
                                    <td className="bg-white px-5 py-3.5 font-semibold text-gray-900 sm:sticky sm:left-0">
                                        <button
                                            type="button"
                                            onClick={() => toggleExpanded(row.name)}
                                            className="inline-flex items-center gap-1.5 whitespace-nowrap text-left hover:text-violet-700"
                                            aria-expanded={isExpanded}
                                        >
                                            <ChevronDown className={`size-4 shrink-0 text-slate-400 transition-transform ${isExpanded ? '' : '-rotate-90'}`} />
                                            {row.name}
                                        </button>
                                    </td>
                                    <td className="px-4 py-3.5 text-right">
                                        <CountButton
                                            value={row.total_count}
                                            onClick={() => onOpenLeads({ leadsUrl, manager: row.name, extraParams: { success_only: '0' }, label: `${row.name} — все сделки` })}
                                        />
                                    </td>
                                    <td className="px-4 py-3.5 text-right">
                                        <CountButton
                                            value={row.success_count}
                                            tone="success"
                                            onClick={() => onOpenLeads({ leadsUrl, manager: row.name, extraParams: { success_only: '1' }, label: `${row.name} — встал в график` })}
                                        />
                                    </td>
                                    <td className="px-4 py-3.5">
                                        <div className="flex min-w-40 items-center gap-2.5">
                                            <div className="h-2 flex-1 overflow-hidden rounded-full bg-slate-100">
                                                <div className="h-2 rounded-full bg-gradient-to-r from-violet-400 to-indigo-600" style={{ width: `${clampPercent(row.conversion_rate)}%` }} />
                                            </div>
                                            <span className="w-12 text-right text-sm font-semibold tabular-nums text-slate-600">{clampPercent(row.conversion_rate)}%</span>
                                        </div>
                                    </td>
                                    {(['qualified_to_ss', 'ss_to_schedule'] as const).map((key) => (
                                        <StageConversionCell key={key} metric={row[key]}
                                            onOpen={() => onOpenLeads({ leadsUrl, manager: row.name, extraParams: { conversion: key }, label: `${row.name} — ${key === 'qualified_to_ss' ? 'Квал. лид → СС (включая прямой выход в график)' : 'СС → Встал в график'}` })}
                                            onBypass={() => onOpenLeads({ leadsUrl, manager: row.name, extraParams: { conversion: `${key}_bypass` }, label: `${row.name} — Обход СС (без ранее зафиксированного СС)` })}
                                        />
                                    ))}
                                    {row.stage_counts.map((stage) => {
                                        const stageName = data.stages.find((s) => s.status_id === stage.status_id)?.name ?? '';
                                        return (
                                            <td key={stage.status_id} className="whitespace-nowrap px-4 py-3.5 text-right">
                                                <CountButton
                                                    value={stage.count}
                                                    onClick={() => onOpenLeads({
                                                        leadsUrl: funnelLeadsUrl,
                                                        manager: row.name,
                                                        extraParams: { status_id: String(stage.status_id), mode: 'visited' },
                                                        label: `${row.name} — ${stageName}`,
                                                    })}
                                                />
                                                <span className="ml-1.5 text-xs font-medium text-slate-400">{stage.percent}%</span>
                                            </td>
                                        );
                                    })}
                                </tr>
                                {isExpanded && (
                                    <tr>
                                        <td className="bg-slate-50/60 px-5 py-3" colSpan={6 + data.stages.length}>
                                            {/* The table scrolls sideways (one column per stage); keep the drill-down pinned to the visible left part. */}
                                            <div className="sticky left-5 max-w-5xl">
                                                <LocationBreakdownTable
                                                    projects={row.projects}
                                                    fieldNames={data}
                                                    columns={[{ key: 'total_count', label: 'Сделок' }, { key: 'success_count', label: 'Встал в график' }]}
                                                    rate={{ label: 'Конверсия', numerator: 'success_count', denominator: 'total_count' }}
                                                    onOpen={(key, location, path) => onOpenLeads({
                                                        leadsUrl,
                                                        manager: row.name,
                                                        extraParams: {
                                                            success_only: key === 'success_count' ? '1' : '0',
                                                            project: location.project,
                                                            city: location.city ?? '',
                                                            vacancy: location.vacancy ?? '',
                                                        },
                                                        label: `${row.name} / ${path} — ${key === 'success_count' ? 'встал в график' : 'все сделки'}`,
                                                    })}
                                                />
                                            </div>
                                        </td>
                                    </tr>
                                )}
                                </Fragment>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="px-5 py-8">
                    <EmptyState>Нет сделок за выбранный период</EmptyState>
                </div>
            )}
        </ReportSection>
    );
}

// ─── Shift breakdown section ────────────────────────────────────────────────

function ShiftSection({ state, leadsUrl, onOpenLeads }: {
    state: LoadState<ShiftData>;
    leadsUrl: string;
    onOpenLeads: (filter: LeadsFilter) => void;
}) {
    if (state.status === 'loading') return <SectionSkeleton rows={4} />;
    if (state.status === 'error') return <SectionError message={state.message} />;
    const data = state.data;

    if (!data.pipeline_found) {
        return null;
    }

    return (
        <ReportSection
            eyebrow="Менеджеры подбор"
            title="Выведено на смену и вышло на 5-ю смену"
            description={`Сделки в статусе «${data.success_status_name}» воронки «${data.pipeline_name}», с признаком «${data.fifth_shift_field_name}».`}
            aside={<AccentSummary label="Выведено на смену" value={data.shift_count} note={`Вышло на 5 смену: ${data.fifth_shift_count}`} tone="success" />}
        >
            {!data.fifth_shift_field_found ? (
                <div className="px-5 py-8">
                    <EmptyState>Поле «{data.fifth_shift_field_name}» не найдено. Запустите синхронизацию структуры CRM.</EmptyState>
                </div>
            ) : data.rows.length > 0 ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-gradient-to-r from-slate-50 to-slate-100/50">
                            <tr>
                                <th className="px-5 py-3.5 text-xs font-semibold uppercase tracking-wider text-slate-500">Менеджер</th>
                                <th className="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Выведено на смену</th>
                                <th className="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Вышло на 5 смену</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {data.rows.map((row) => (
                                <tr key={row.name} className="transition-colors hover:bg-violet-50/50">
                                    <td className="px-5 py-3.5 font-semibold text-gray-900">{row.name}</td>
                                    <td className="px-4 py-3.5 text-right">
                                        <CountButton
                                            value={row.shift_count}
                                            onClick={() => onOpenLeads({ leadsUrl, manager: row.name, extraParams: { fifth_shift_only: '0' }, label: `${row.name} — выведено на смену` })}
                                        />
                                    </td>
                                    <td className="px-4 py-3.5 text-right">
                                        <CountButton
                                            value={row.fifth_shift_count}
                                            tone="success"
                                            onClick={() => onOpenLeads({ leadsUrl, manager: row.name, extraParams: { fifth_shift_only: '1' }, label: `${row.name} — вышло на 5 смену` })}
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="px-5 py-8">
                    <EmptyState>Нет сделок в статусе «{data.success_status_name}» за выбранный период</EmptyState>
                </div>
            )}
        </ReportSection>
    );
}

// ─── Avito cabinet section ──────────────────────────────────────────────────

function AvitoCabinetSection({ state, leadsUrl, onOpenLeads }: {
    state: LoadState<AvitoCabinetData>;
    leadsUrl: string;
    onOpenLeads: (filter: LeadsFilter) => void;
}) {
    if (state.status === 'loading') return <SectionSkeleton rows={2} />;
    if (state.status === 'error') return <SectionError message={state.message} />;
    const data = state.data;

    if (!data.pipeline_found) {
        return null;
    }

    return (
        <ReportSection
            eyebrow="Менеджеры подбор"
            title="Кабинеты Авито"
            description={`Лиды за выбранный период по каждому кабинету Авито (определяется по тегу лида) в воронке «${data.pipeline_name}» и сколько из них дошло до этапа «${data.success_status_name}». Нажмите на число — откроется список сделок.`}
        >
            {data.cabinets.length > 0 ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="bg-gradient-to-r from-slate-50 to-white text-left text-xs font-bold uppercase tracking-wider text-slate-500">
                                <th className="px-5 py-3">Кабинет Авито</th>
                                <th className="px-5 py-3 text-right">Лидов</th>
                                <th className="px-5 py-3 text-right">Встал в график</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {data.cabinets.map((cabinet) => (
                                <tr key={cabinet.name}>
                                    <td className="px-5 py-3 font-semibold text-gray-900">{cabinet.name}</td>
                                    <td className="px-5 py-3 text-right">
                                        <CountButton
                                            value={cabinet.total_count}
                                            onClick={() => onOpenLeads({ leadsUrl, manager: '', extraParams: { cabinet: cabinet.name, success_only: '0' }, label: `${cabinet.name} — все лиды` })}
                                        />
                                    </td>
                                    <td className="px-5 py-3 text-right">
                                        <CountButton
                                            value={cabinet.success_count}
                                            tone="success"
                                            onClick={() => onOpenLeads({ leadsUrl, manager: '', extraParams: { cabinet: cabinet.name, success_only: '1' }, label: `${cabinet.name} — встал в график` })}
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="px-5 py-8">
                    <EmptyState>Нет данных по кабинетам Авито за выбранный период</EmptyState>
                </div>
            )}
        </ReportSection>
    );
}

// ─── Funnel section ─────────────────────────────────────────────────────────

function formatDuration(seconds: number | null): string {
    if (seconds === null) return '—';
    const hours = seconds / 3600;
    if (hours < 1) return `${Math.round(seconds / 60)} мин`;
    if (hours < 48) return `${Math.round(hours * 10) / 10} ч`;
    return `${Math.round((hours / 24) * 10) / 10} дн`;
}

function FunnelSection({ state, leadsUrl, onOpenLeads }: {
    state: LoadState<FunnelData>;
    leadsUrl: string;
    onOpenLeads: (filter: LeadsFilter) => void;
}) {
    if (state.status === 'loading') return <SectionSkeleton rows={5} />;
    if (state.status === 'error') return <SectionError message={state.message} />;
    const data = state.data;

    if (!data.pipeline_found) {
        return null;
    }

    return (
        <ReportSection
            eyebrow="Менеджеры подбор"
            title="Воронка по этапам"
            description={`Воронка: ${data.pipeline_name}. «Дошло сделок» — сколько сделок за период когда-либо достигли этапа (по текущему статусу сделки). «Ушло со статуса» — только по наблюдаемым переходам между этапами (данные о переходах доступны примерно с 1 августа 2026, более ранние — неполные).`}
            aside={<AccentSummary label="Всего сделок в периоде" value={data.total_count} tone="brand" />}
        >
            {data.rows.length > 0 ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-gradient-to-r from-slate-50 to-slate-100/50">
                            <tr>
                                <th className="px-5 py-3.5 text-xs font-semibold uppercase tracking-wider text-slate-500">Этап</th>
                                <th className="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Дошло сделок</th>
                                <th className="px-4 py-3.5 text-xs font-semibold uppercase tracking-wider text-slate-500">Доля от старта</th>
                                <th className="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Ср. время на этапе</th>
                                <th className="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Куда уходят со статуса</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {data.rows.map((row) => (
                                <tr key={row.status_id} className="transition-colors hover:bg-violet-50/50">
                                    <td className="px-5 py-3.5 font-semibold text-gray-900">{row.name}</td>
                                    <td className="px-4 py-3.5 text-right">
                                        <CountButton
                                            value={row.funnel_count}
                                            onClick={() => onOpenLeads({ leadsUrl, manager: '', extraParams: { status_id: String(row.status_id), mode: 'reached' }, label: `${row.name} — дошло сделок` })}
                                        />
                                    </td>
                                    <td className="px-4 py-3.5">
                                        <div className="flex min-w-40 items-center gap-2.5">
                                            <div className="h-2 flex-1 overflow-hidden rounded-full bg-slate-100">
                                                <div className="h-2 rounded-full bg-gradient-to-r from-violet-400 to-indigo-600" style={{ width: `${clampPercent(row.funnel_rate)}%` }} />
                                            </div>
                                            <span className="w-14 text-right text-sm font-semibold tabular-nums text-slate-600">{clampPercent(row.funnel_rate)}%</span>
                                        </div>
                                    </td>
                                    <td className="px-4 py-3.5 text-right tabular-nums text-slate-700">{formatDuration(row.avg_seconds_in_stage)}</td>
                                    <td className="px-4 py-3.5 text-right">
                                        {row.transitions_observed > 0 ? (
                                            <div className="flex items-center justify-end gap-1.5 text-xs">
                                                <button
                                                    type="button"
                                                    className="rounded-full bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100"
                                                    onClick={() => onOpenLeads({ leadsUrl, manager: '', extraParams: { status_id: String(row.status_id), mode: 'success' }, label: `${row.name} — ушло в успех` })}
                                                >
                                                    ✓ {row.exit_success_count}
                                                </button>
                                                <button
                                                    type="button"
                                                    className="rounded-full bg-red-50 px-2 py-0.5 font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-100"
                                                    onClick={() => onOpenLeads({ leadsUrl, manager: '', extraParams: { status_id: String(row.status_id), mode: 'fail' }, label: `${row.name} — ушло в отказ` })}
                                                >
                                                    ✕ {row.exit_fail_count}
                                                </button>
                                                <button
                                                    type="button"
                                                    className="rounded-full bg-slate-100 px-2 py-0.5 font-semibold text-slate-600 ring-1 ring-slate-200 hover:bg-slate-200"
                                                    onClick={() => onOpenLeads({ leadsUrl, manager: '', extraParams: { status_id: String(row.status_id), mode: 'other' }, label: `${row.name} — ушло дальше` })}
                                                >
                                                    → {row.exit_other_count}
                                                </button>
                                            </div>
                                        ) : (
                                            <span className="text-xs text-slate-400">—</span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="px-5 py-8">
                    <EmptyState>Нет данных за выбранный период</EmptyState>
                </div>
            )}
        </ReportSection>
    );
}

// ─── Loss reasons section ───────────────────────────────────────────────────

function LossReasonsSection({ state, leadsUrl, onOpenLeads }: {
    state: LoadState<LossReasonsData>;
    leadsUrl: string;
    onOpenLeads: (filter: LeadsFilter) => void;
}) {
    const [expandedReasons, setExpandedReasons] = useState<Set<string>>(() => new Set());
    const toggleExpanded = (key: string) => setExpandedReasons((prev) => {
        const next = new Set(prev);
        if (next.has(key)) next.delete(key); else next.add(key);
        return next;
    });

    if (state.status === 'loading') return <SectionSkeleton rows={4} />;
    if (state.status === 'error') return <SectionError message={state.message} />;
    const data = state.data;

    if (!data.pipeline_found) {
        return null;
    }

    if (!data.field_found) {
        return (
            <ReportSection eyebrow="Менеджеры подбор" title="Причины отказа">
                <div className="px-5 py-8">
                    <EmptyState>Поле «Причины отказа» не найдено. Запустите синхронизацию структуры CRM.</EmptyState>
                </div>
            </ReportSection>
        );
    }

    const openLeads = (row: LossReasonRow, params: Record<string, string>, label: string) => onOpenLeads({
        leadsUrl,
        manager: '',
        extraParams: { reason: row.reason ?? '', ...params },
        label,
    });

    return (
        <ReportSection
            eyebrow="Менеджеры подбор"
            title="Причины отказа"
            description={`Воронка: ${data.pipeline_name}. Только закрытые сделки «Закрыто и не реализовано», созданные в выбранном периоде. Разбивка по значению поля «Причины отказа» — сделки без заполненного значения вынесены отдельной строкой «Без причины». Нажмите на причину — откроется разбивка по проектам, городам и вакансиям; на число — список сделок.`}
            aside={<AccentSummary label="Всего отказов" value={data.total_count} note="закрыто и не реализовано" tone="warning" />}
        >
            {data.rows.length > 0 ? (
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="bg-gradient-to-r from-slate-50 to-slate-100/50">
                            <tr>
                                <th className="px-5 py-3.5 text-xs font-semibold uppercase tracking-wider text-slate-500">Причина</th>
                                <th className="px-4 py-3.5 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Сделок</th>
                                <th className="px-4 py-3.5 text-xs font-semibold uppercase tracking-wider text-slate-500">Доля</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {data.rows.map((row) => {
                                const rowKey = row.reason ?? '__none__';
                                const isExpanded = expandedReasons.has(rowKey);
                                return (
                                    <Fragment key={rowKey}>
                                        <tr className="transition-colors hover:bg-violet-50/50">
                                            <td className="px-5 py-3.5 font-semibold text-gray-900">
                                                <button
                                                    type="button"
                                                    onClick={() => toggleExpanded(rowKey)}
                                                    className="inline-flex items-center gap-1.5 text-left hover:text-violet-700"
                                                    aria-expanded={isExpanded}
                                                >
                                                    <ChevronDown className={`size-4 shrink-0 text-slate-400 transition-transform ${isExpanded ? '' : '-rotate-90'}`} />
                                                    {row.name}
                                                </button>
                                            </td>
                                            <td className="px-4 py-3.5 text-right">
                                                <CountButton value={row.count} onClick={() => openLeads(row, {}, row.name)} />
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <div className="flex min-w-40 items-center gap-2.5">
                                                    <div className="h-2 flex-1 overflow-hidden rounded-full bg-slate-100">
                                                        <div className="h-2 rounded-full bg-gradient-to-r from-amber-400 to-red-500" style={{ width: `${clampPercent(row.percent)}%` }} />
                                                    </div>
                                                    <span className="w-14 text-right text-sm font-semibold tabular-nums text-slate-600">{clampPercent(row.percent)}%</span>
                                                </div>
                                            </td>
                                        </tr>
                                        {isExpanded && (
                                            <tr>
                                                <td className="bg-slate-50/60 px-5 py-3" colSpan={3}>
                                                    <LocationBreakdownTable
                                                        projects={row.projects}
                                                        fieldNames={data}
                                                        columns={[{ key: 'count', label: 'Сделок' }]}
                                                        onOpen={(_key, location, path) => openLeads(
                                                            row,
                                                            { project: location.project, city: location.city ?? '', vacancy: location.vacancy ?? '' },
                                                            `${row.name} / ${path}`,
                                                        )}
                                                    />
                                                </td>
                                            </tr>
                                        )}
                                    </Fragment>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="px-5 py-8">
                    <EmptyState>Нет отказных сделок за выбранный период</EmptyState>
                </div>
            )}
        </ReportSection>
    );
}

// ─── Page ────────────────────────────────────────────────────────────────────

export default function ManagerPipelineDashboard(props: Props) {
    const { url } = usePage();
    const teams = ['Альфа', 'Бета', 'Зета'].flatMap((name) => props.teams.filter((team) => team.name === name));
    const team = new URL(url, 'http://localhost').searchParams.get('tab') === 'all'
        ? 'all'
        : (teams.find((item) => item.id === props.team) ?? teams.find((item) => item.name === 'Альфа'))?.id;
    if (team === undefined) {
        return <div className="p-5"><EmptyState>Команда «Альфа» не найдена в списке пользователей amoCRM.</EmptyState></div>;
    }

    return <ManagerPipelineTeamReport {...props} teams={teams} team={team} />;
}

function ManagerPipelineTeamReport({ account, period, links, teams, team }: Omit<Props, 'team'> & { team: number | 'all' }) {
    const [from, setFrom] = useState(period.from);
    const [to, setTo] = useState(period.to);
    const [leadsFilter, setLeadsFilter] = useState<{ key: string; filter: LeadsFilter } | null>(null);
    const activeTeam = String(team);
    const teamTabs = [{ id: 'all', name: 'Все команды' }, ...teams.map((item) => ({ id: String(item.id), name: item.name }))];
    const selectionKey = `${links.self}:${period.from}:${period.to}:${activeTeam}`;
    const openLeads = (filter: LeadsFilter) => setLeadsFilter({ key: selectionKey, filter });

    useEffect(() => {
        setFrom(period.from);
        setTo(period.to);
        setLeadsFilter(null);
    }, [selectionKey]);

    const periodParams = { from: period.from, to: period.to, team: team === 'all' ? undefined : activeTeam };
    const overviewState = useReportData<OverviewData>(links.overview, periodParams);
    const shiftState = useReportData<ShiftData>(links.shiftBreakdown, periodParams);
    const avitoCabinetState = useReportData<AvitoCabinetData>(links.avitoCabinetBreakdown, periodParams);
    const funnelState = useReportData<FunnelData>(links.funnel, periodParams);
    const lossReasonsState = useReportData<LossReasonsData>(links.lossReasons, periodParams);
    const taskStatisticsState = useReportData<TaskStatisticsGroup[]>(links.taskStatistics, periodParams);

    const navigate = (nextTeam: string, nextFrom = period.from, nextTo = period.to) => {
        setLeadsFilter(null);
        const url = new URL(window.location.href);
        url.searchParams.set('from', nextFrom);
        url.searchParams.set('to', nextTo);
        if (nextTeam === 'all') {
            url.searchParams.set('tab', 'all');
            url.searchParams.delete('team');
        } else {
            url.searchParams.set('team', nextTeam);
            url.searchParams.delete('tab');
        }
        router.get(url.toString(), {}, { preserveState: true, preserveScroll: true });
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        navigate(activeTeam, from, to);
    };

    return (
        <div className="min-h-screen bg-slate-100 px-3 py-5 text-gray-900 sm:px-5">
            <div className="mx-auto max-w-7xl space-y-5">
                <WidgetHeader
                    title="Менеджеры подбор"
                    account={account}
                    period={period}
                    from={from}
                    to={to}
                    onFromChange={setFrom}
                    onToChange={setTo}
                    onSubmit={handleSubmit}
                />

                <div role="tablist" aria-label="Команды менеджеров" className="flex flex-wrap gap-2 rounded-2xl bg-white p-2 shadow-sm ring-1 ring-slate-200">
                    {teamTabs.map((item, index) => (
                        <button
                            key={item.id}
                            id={`manager-team-${item.id}`}
                            type="button"
                            role="tab"
                            aria-selected={activeTeam === item.id}
                            aria-controls="manager-team-panel"
                            tabIndex={activeTeam === item.id ? 0 : -1}
                            onClick={() => { if (item.id !== activeTeam) navigate(item.id); }}
                            onKeyDown={(event) => {
                                const next = event.key === 'ArrowRight' ? (index + 1) % teamTabs.length
                                    : event.key === 'ArrowLeft' ? (index + teamTabs.length - 1) % teamTabs.length
                                    : event.key === 'Home' ? 0
                                    : event.key === 'End' ? teamTabs.length - 1 : null;
                                if (next === null) return;
                                event.preventDefault();
                                const nextTeam = teamTabs[next].id;
                                navigate(nextTeam);
                                document.getElementById(`manager-team-${nextTeam}`)?.focus();
                            }}
                            className={`min-w-0 flex-1 basis-36 break-words rounded-xl px-4 py-3 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-600 ${activeTeam === item.id ? 'bg-violet-600 text-white shadow-sm' : 'text-slate-600 hover:bg-slate-100'}`}
                        >
                            {item.name}
                        </button>
                    ))}
                </div>

                <div id="manager-team-panel" role="tabpanel" aria-labelledby={`manager-team-${activeTeam}`} tabIndex={0} key={selectionKey} className="space-y-5 rounded-2xl focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-violet-600">
                    <div className="flex justify-end">
                        <a
                            href={buildUrl(links.export, periodParams)}
                            className="inline-flex h-9 items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700"
                        >
                            <Download className="size-3.5" />
                            Экспорт в Excel
                        </a>
                    </div>

                    <OverviewSection
                        state={overviewState}
                        leadsUrl={links.overviewLeads}
                        funnelLeadsUrl={links.funnelLeads}
                        onOpenLeads={openLeads}
                    />

                    <ShiftSection
                        state={shiftState}
                        leadsUrl={links.shiftLeads}
                        onOpenLeads={openLeads}
                    />

                    <ManagerOverdueTasksSection
                        state={taskStatisticsState}
                        userOverdueTasksUrl={links.userOverdueTasks}
                        params={periodParams}
                        baseDomain={account.base_domain}
                    />

                    <AvitoCabinetSection
                        state={avitoCabinetState}
                        leadsUrl={links.avitoCabinetLeads}
                        onOpenLeads={openLeads}
                    />

                    <FunnelSection state={funnelState} leadsUrl={links.funnelLeads} onOpenLeads={openLeads} />

                    <LossReasonsSection state={lossReasonsState} leadsUrl={links.lossReasonLeads} onOpenLeads={openLeads} />
                </div>
            </div>

            {leadsFilter?.key === selectionKey && (
                <LeadsModal
                    filter={{ ...leadsFilter.filter, extraParams: { ...leadsFilter.filter.extraParams, team: team === 'all' ? '' : activeTeam } }}
                    from={period.from}
                    to={period.to}
                    baseDomain={account.base_domain}
                    onClose={() => setLeadsFilter(null)}
                />
            )}
        </div>
    );
}

ManagerPipelineDashboard.layout = (page: ReactNode) => <ManagerReportLayout>{page}</ManagerReportLayout>;
