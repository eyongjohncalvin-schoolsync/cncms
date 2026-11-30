import { Link } from '@inertiajs/react';
import { IconAlertTriangle, IconArrowRight } from '@tabler/icons-react';
import type { WaitingManuscriptRun } from '@/types';

interface WaitingRunsBannerProps {
    runs: WaitingManuscriptRun[];
}

/**
 * Manuscript runs nobody has finished (owner, 2026-11-30): a scheduled
 * December run sat unreviewed for five days and blocked every new run for
 * the month. Shown on the Manuscripts page and the Dashboard to whoever can
 * run or publish a calculation (App\Services\ManuscriptRunAlertService).
 */
export function WaitingRunsBanner({ runs }: WaitingRunsBannerProps) {
    if (runs.length === 0) {
        return null;
    }

    return (
        <div className="space-y-2">
            {runs.map((run) => {
                const since = new Date(run.since).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
                const scheduled = run.trigger === 'scheduled' ? 'scheduled ' : '';
                const waiting = run.status === 'pending_review';

                return (
                    <div
                        key={run.uuid}
                        className={`flex flex-col gap-3 rounded-lg p-4 ring-1 ring-inset sm:flex-row sm:items-center sm:justify-between ${
                            waiting ? 'bg-amber-50 ring-amber-300 dark:bg-amber-500/10 dark:ring-amber-500/40' : 'bg-blue-50 ring-blue-200 dark:bg-blue-500/10 dark:ring-blue-500/40'
                        }`}
                    >
                        <div className="flex items-start gap-3">
                            <IconAlertTriangle size={20} stroke={1.75} className={`mt-0.5 shrink-0 ${waiting ? 'text-amber-600' : 'text-blue-600'}`} />
                            <p className="text-sm text-slate-800 dark:text-slate-100">
                                {waiting ? (
                                    <>
                                        The {scheduled}<strong>{run.period_label}</strong> calculation finished on {since} and is{' '}
                                        <strong>waiting for your review</strong>. Bills for {run.period_label} can't be generated, and no new run can start,
                                        until it is published or cancelled.
                                    </>
                                ) : (
                                    <>
                                        The {scheduled}<strong>{run.period_label}</strong> calculation started on {since} and is still computing. If it
                                        stays here, check that the queue worker is running.
                                    </>
                                )}
                            </p>
                        </div>
                        <Link
                            href={`/manuscripts/runs/${run.uuid}`}
                            className={`inline-flex shrink-0 items-center justify-center gap-1 rounded-lg px-3 py-2 text-sm font-semibold text-white ${
                                waiting ? 'bg-amber-600 hover:bg-amber-700' : 'bg-blue-600 hover:bg-blue-700'
                            }`}
                        >
                            {waiting ? 'Review & publish' : 'Open run'}
                            <IconArrowRight size={16} stroke={1.75} />
                        </Link>
                    </div>
                );
            })}
        </div>
    );
}
