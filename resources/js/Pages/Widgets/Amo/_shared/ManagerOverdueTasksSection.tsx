import { createPortal } from 'react-dom';
import { Fragment, useCallback, useEffect, useRef, useState } from 'react';
import { X } from 'lucide-react';
import { AccentSummary, buildUrl, EmptyState, type LoadState, ReportSection, SectionError, SectionSkeleton, useApiData } from './uiKit';

export type TaskStatisticsGroup = {
    group_id: number | null;
    group_name: string;
    completed_count: number;
    completed_overdue_count: number;
    overdue_rate: number;
    users: {
        responsible_user_id: number;
        responsible_name: string | null;
        completed_count: number;
        completed_overdue_count: number;
        overdue_rate: number;
    }[];
};

type OverdueTask = { text: string | null; complete_till: string; completed_at: string; days_overdue: number; lead_id: number | null };

function OverdueTasksModal({ user, url, params, baseDomain, onClose }: {
    user: { id: number; name: string };
    url: string;
    params: Record<string, string | undefined>;
    baseDomain: string;
    onClose: () => void;
}) {
    const state = useApiData<OverdueTask[]>(url, { ...params, user_id: String(user.id) });
    const closeButton = useRef<HTMLButtonElement>(null);
    const dialog = useRef<HTMLDivElement>(null);
    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        closeButton.current?.focus();
        const handleKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') onClose();
            if (event.key !== 'Tab') return;
            const controls = dialog.current?.querySelectorAll<HTMLElement>('button, a[href]');
            if (!controls?.length) return;
            const first = controls[0], last = controls[controls.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        };
        document.addEventListener('keydown', handleKey);
        return () => { document.removeEventListener('keydown', handleKey); previousFocus?.focus(); };
    }, [onClose]);

    return createPortal(
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="manager-overdue-modal-title">
            <div className="absolute inset-0 bg-black/40 backdrop-blur-sm" onClick={onClose} aria-hidden="true" />
            <div ref={dialog} className="relative z-10 max-h-[85vh] w-full max-w-4xl overflow-auto rounded-2xl bg-white shadow-2xl">
                <div className="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4">
                    <div className="min-w-0 break-words">
                        <p className="text-xs font-semibold uppercase tracking-wider text-red-500">Просроченные задачи</p>
                        <h2 id="manager-overdue-modal-title" className="mt-1 font-bold text-gray-900">{user.name}</h2>
                    </div>
                    <button ref={closeButton} type="button" aria-label="Закрыть" onClick={onClose} className="shrink-0 rounded-lg p-2 text-slate-500 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-violet-600"><X className="size-5" /></button>
                </div>
                <div className="overflow-auto">
                    {state.status === 'loading' ? <p className="px-5 py-8 text-slate-500" role="status">Загрузка задач…</p>
                        : state.status === 'error' ? <p className="px-5 py-8 text-red-700" role="alert">Не удалось загрузить задачи: {state.message}</p>
                        : state.data.length === 0 ? <div className="px-5 py-8"><EmptyState>Нет просроченных задач за выбранный период</EmptyState></div>
                        : <table className="w-full min-w-[42rem] text-left text-sm">
                            <thead className="sticky top-0 bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500">
                                <tr>{['Задача', 'Дедлайн', 'Закрыта', 'Просрочка', 'Сделка'].map((label) => <th key={label} className="px-4 py-3">{label}</th>)}</tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {[...state.data].sort((a, b) => Math.abs(b.days_overdue) - Math.abs(a.days_overdue)).map((task, index) => (
                                    <tr key={index}>
                                        <td className="min-w-52 max-w-sm break-words px-4 py-3 [overflow-wrap:anywhere]">{task.text ?? '—'}</td>
                                        <td className="px-4 py-3 tabular-nums text-slate-500">{task.complete_till}</td>
                                        <td className="px-4 py-3 tabular-nums text-slate-500">{task.completed_at}</td>
                                        <td className="px-4 py-3 font-semibold tabular-nums text-red-700">{Math.abs(task.days_overdue)} дн.</td>
                                        <td className="px-4 py-3">{task.lead_id !== null
                                            ? <a href={`https://${baseDomain}/leads/detail/${task.lead_id}`} target="_blank" rel="noopener noreferrer" className="text-violet-700 underline-offset-2 hover:underline">Открыть сделку</a>
                                            : <span className="text-slate-400">—</span>}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>}
                </div>
                {state.status === 'loaded' && <p className="border-t border-slate-100 px-5 py-3 text-xs text-slate-500">{state.data.length} задач · по убыванию просрочки</p>}
            </div>
        </div>, document.body,
    );
}

export function ManagerOverdueTasksSection({ state, userOverdueTasksUrl, params, baseDomain }: {
    state: LoadState<TaskStatisticsGroup[]>;
    userOverdueTasksUrl: string;
    params: Record<string, string | undefined>;
    baseDomain: string;
}) {
    const [selectedUser, setSelectedUser] = useState<{ id: number; name: string } | null>(null);
    const closeModal = useCallback(() => setSelectedUser(null), []);
    if (state.status === 'loading') return <SectionSkeleton rows={4} />;
    if (state.status === 'error') return <SectionError message={state.message} />;
    const groups = state.data;
    const total = groups.reduce((sum, group) => sum + group.completed_count, 0);
    const late = groups.reduce((sum, group) => sum + group.completed_overdue_count, 0);
    return (
        <>
            <ReportSection eyebrow="Отчёт по задачам" title="Просроченные задачи сотрудников"
                description="Выполненные задачи, созданные в выбранном периоде. Просрочено — закрыты позже дедлайна; доля считается от выполненных. Состав сотрудников и расчёт — как в исходном отчёте задач. Команда определяется по текущей группе ответственного за задачу, без ограничения по сделкам воронки. Нажмите на число просроченных задач, чтобы открыть список."
                aside={<AccentSummary label="Выполнено" value={total} note={`просрочено: ${late}`} tone="warning" />}>
                {groups.length === 0 ? <div className="px-5 py-8"><EmptyState>Нет сотрудников выбранной команды в отчёте задач</EmptyState></div>
                    : <div className="overflow-x-auto">
                        <table className="w-full min-w-[34rem] text-left text-sm">
                            <thead className="bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500">
                                <tr><th className="px-5 py-3.5">Сотрудник</th><th className="px-4 py-3.5 text-right">Выполнено</th><th className="px-4 py-3.5 text-right">Просрочено</th><th className="px-4 py-3.5 text-right">% просрочки</th></tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {groups.map((group) => <Fragment key={group.group_id ?? 'none'}>
                                    <tr className="bg-slate-50 font-semibold text-slate-600">
                                        <td className="px-5 py-3">{group.group_name}</td>
                                        <td className="px-4 py-3 text-right tabular-nums">{group.completed_count}</td>
                                        <td className="px-4 py-3 text-right tabular-nums text-red-700">{group.completed_overdue_count}</td>
                                        <td className="px-4 py-3 text-right tabular-nums">{group.overdue_rate}%</td>
                                    </tr>
                                    {group.users.map((user) => <tr key={user.responsible_user_id} className="hover:bg-violet-50/50">
                                        <td className="max-w-xs break-words px-5 py-3 font-semibold [overflow-wrap:anywhere]">{user.responsible_name ?? `ID ${user.responsible_user_id}`}</td>
                                        <td className="px-4 py-3 text-right tabular-nums">{user.completed_count}</td>
                                        <td className="px-4 py-3 text-right tabular-nums">{user.completed_overdue_count > 0
                                            ? <button type="button" title="Показать просроченные задачи" className="min-h-9 rounded-full bg-red-50 px-3 py-1.5 font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-violet-600"
                                                onClick={() => setSelectedUser({ id: user.responsible_user_id, name: user.responsible_name ?? `ID ${user.responsible_user_id}` })}>{user.completed_overdue_count}</button>
                                            : <span className="text-slate-400">0</span>}</td>
                                        <td className="px-4 py-3 text-right tabular-nums">{user.overdue_rate}%</td>
                                    </tr>)}
                                </Fragment>)}
                            </tbody>
                        </table>
                    </div>}
            </ReportSection>
            {selectedUser && <OverdueTasksModal key={buildUrl(userOverdueTasksUrl, { ...params, user_id: String(selectedUser.id) })}
                user={selectedUser} url={userOverdueTasksUrl} params={params} baseDomain={baseDomain} onClose={closeModal} />}
        </>
    );
}
