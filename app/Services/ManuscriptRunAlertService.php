<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Branch;
use App\Models\CommandRun;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Runs nobody has finished (owner, 2026-11-30): a scheduled December run
 * computed on the 25th sat in 'pending_review' for five days, unseen, and
 * blocked every manual run for the month. Now a run waiting for review —
 * or one still computing, or a scheduled one that failed — is announced
 * to whoever can publish runs, shown as a banner on the Manuscripts page
 * and the Dashboard, and escalated to the owners after 24 hours
 * (App\Console\Commands\AlertsEscalate).
 */
class ManuscriptRunAlertService
{
    public const string COMMAND = 'manuscript:calculate';

    public function __construct(
        private readonly ActionAlertService $alerts,
    ) {}

    /**
     * Rings everyone who can publish runs that a scheduled run is ready.
     */
    public function announceReady(CommandRun $run): int
    {
        $label = self::periodLabel($run->period);

        return $this->alerts->alert(
            $this->publishers(),
            'manuscript.review_ready',
            'urgent',
            "{$label} bills ready for review",
            "The {$label} manuscript calculation has finished. Review and publish it, or cancel it, before bills can be generated or another run can start.",
            "/manuscripts/runs/{$run->uuid}",
            'command_run',
            $run->uuid,
        );
    }

    /**
     * Rings the same people when a scheduled run failed — nobody clicked
     * Run, so nobody would otherwise look.
     */
    public function announceFailed(CommandRun $run): int
    {
        $label = self::periodLabel($run->period);

        return $this->alerts->alert(
            $this->publishers(),
            'manuscript.run_failed',
            'urgent',
            "{$label} calculation failed",
            "The scheduled {$label} manuscript calculation did not finish. Open Command Runs to see why and run it again.",
            '/settings/command-runs',
            'command_run',
            $run->uuid,
        );
    }

    /**
     * Unfinished runs for the banner, oldest first — empty for anyone who
     * can neither run nor publish a calculation.
     *
     * @return list<array{uuid: string, period: string, period_label: string, status: string, trigger: string, since: string}>
     */
    public function waiting(TenantContext $context): array
    {
        if (! $context->can('command_runs.publish') && ! $context->can('manuscripts.calculate')) {
            return [];
        }

        return CommandRun::query()
            ->where('command', self::COMMAND)
            ->whereIn('status', ['queued', 'pending_review'])
            ->orderBy('id')
            ->get(['uuid', 'period', 'status', 'metadata', 'ran_at', 'created_at'])
            ->map(fn (CommandRun $run): array => [
                'uuid' => $run->uuid,
                'period' => $run->period,
                'period_label' => self::periodLabel($run->period),
                'status' => $run->status,
                'trigger' => (string) ($run->metadata['trigger'] ?? 'manual'),
                'since' => ($run->ran_at ?? $run->created_at)->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Who can publish a run: the permission, acting for the whole company
     * (headquarters or unfenced — CommandRunPolicy::publish()).
     *
     * @return Collection<int, User>
     */
    public function publishers(): Collection
    {
        return $this->alerts->deciders('command_runs.publish', Branch::headquartersId(), officeOnly: true);
    }

    public static function periodLabel(string $period): string
    {
        return Carbon::createFromFormat('!Y-m', $period)->format('F Y');
    }
}
