<?php

namespace Resofire\Picks\Console;

use Carbon\Carbon;
use Flarum\Console\AbstractCommand;
use Flarum\Settings\SettingsRepositoryInterface;
use Resofire\Picks\PickEvent;
use Resofire\Picks\Service\SyncScoresService;
use Symfony\Component\Console\Input\InputOption;

class PollLiveScoresCommand extends AbstractCommand
{
    public function __construct(
        protected SyncScoresService $syncScoresService,
        protected SettingsRepositoryInterface $settings
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('picks:poll-scores')
            ->setDescription('Poll ESPN scoreboard for live and completed game scores.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Run even if polling is disabled or no games are active today.');
    }

    protected function fire(): int
    {
        $force = $this->input->getOption('force');

        // Check admin toggle unless forced
        if (! $force && ! $this->settings->get('ernestdefoe-picks.espn_polling_enabled', false)) {
            $this->info('ESPN score polling is disabled. Enable it in Picks Settings.');

            return 0;
        }

        // Only run if there are games today or in-progress games
        if (! $force && ! $this->hasActiveGamesToday()) {
            $this->info('No active games today. Skipping poll.');

            return 0;
        }

        $this->info('Polling ESPN scoreboard...');

        try {
            $result = $this->syncScoresService->syncFromEspn();
        } catch (\RuntimeException $e) {
            $this->output->writeln('<error>'.$e->getMessage().'</error>');
            $this->info('Finished from CFBD instead: '.$this->syncScoresService->espnFailed($e->getMessage()).'.');

            return 1;
        }

        $this->info(
            "Done. Updated: {$result['updated']}, ".
            "Newly finished: {$result['finished']}, ".
            "Skipped: {$result['skipped']}."
        );

        return 0;
    }

    /**
     * Returns true if there are any games scheduled for today or currently in-progress.
     * This prevents unnecessary ESPN API calls on non-game days.
     */
    /**
     * Whether a game is on today, under way, or should have finished and has not.
     *
     * 🚨 The last of those is what kept a final from ever arriving. A game the
     * poll never saw start (ESPN refusing this host, or ESPN late to flip it to
     * "in") is still "scheduled" or "closed" after midnight UTC, so it was no
     * longer "today", the poll stopped, and the game stayed unfinished for good
     * (Wil Vincent's bowls, 2026-12-16). A closed game today did not count
     * either. Both now keep the poll running, for a day and a half at most.
     */
    private function hasActiveGamesToday(): bool
    {
        $now = Carbon::now();
        $waiting = [PickEvent::STATUS_SCHEDULED, PickEvent::STATUS_CLOSED];

        return PickEvent::query()
            ->where(fn ($q) => $q->whereIn('status', $waiting)->where(
                fn ($q) => $q->whereDate('match_date', $now->toDateString())
                    ->orWhereBetween('match_date', [$now->copy()->subHours(SyncScoresService::OVERDUE_WITHIN_HOURS), $now])
            ))
            ->orWhere('status', PickEvent::STATUS_IN_PROGRESS)
            ->exists();
    }
}
