<?php

namespace Resofire\Picks\Api\Controller;

use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Resofire\Picks\Pictures;
use Resofire\Picks\Season;
use Resofire\Picks\Service\CurrentSeasonService;
use Resofire\Picks\UserScore;

/**
 * GET /picks/leaderboard-history.
 *
 * Returns the final standings for every completed past season.
 * The current (in-progress) season is excluded — it belongs on the
 * Season tab of the live leaderboard, not the history stack.
 *
 * Uses Eloquent with('user') so display_name and avatar_url go through
 * Flarum's model accessors correctly, matching ListLeaderboardController.
 *
 * Permission: picks.view — same as the live leaderboard.
 */
class LeaderboardHistoryController implements RequestHandlerInterface
{
    public function __construct(
        protected CurrentSeasonService $currentSeason,
        protected LoggerInterface $log,
        protected TranslatorInterface $translator,
        protected Pictures $pictures
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertCan('picks.view');

        try {
            // The current season is the one owning the current (unfinished)
            // week — shared via CurrentSeasonService.
            $currentSeasonId = $this->currentSeason->getCurrentWeek()?->season_id;

            // ── Load all seasons except the current one, newest first ─────────
            $seasonsQuery = Season::query()->orderByDesc('year');

            if ($currentSeasonId) {
                $seasonsQuery->where('id', '!=', $currentSeasonId);
            }

            $seasons = $seasonsQuery->get();

            if ($seasons->isEmpty()) {
                return new JsonResponse(['seasons' => []]);
            }

            // Load season-level scores for ALL past seasons in one query
            // (eager-loading users), then group by season in PHP. The global
            // points ordering is preserved within each season's group, so per-
            // season rank assignment in the loop stays correct.
            $scoresBySeason = UserScore::with('user')
                ->whereIn('season_id', $seasons->pluck('id')->all())
                ->whereNull('week_id')
                ->where('total_picks', '>', 0)
                ->orderByDesc('total_points')
                ->orderByDesc('correct_picks')
                ->get()
                ->groupBy('season_id');

            $seasonsData = [];

            foreach ($seasons as $season) {
                $scores = $scoresBySeason->get($season->id, collect());

                $entries = [];
                $rank = 1;

                foreach ($scores as $score) {
                    $entries[] = [
                        'rank' => $rank,
                        'user_id' => (int) $score->user_id,
                        'username' => $score->user?->username,
                        'display_name' => $score->user->display_name ?? $score->user?->username,
                        'avatar_url' => $this->pictures->of($score->user),
                        'total_picks' => (int) $score->total_picks,
                        'correct_picks' => (int) $score->correct_picks,
                        'total_points' => (int) $score->total_points,
                        'accuracy' => (float) $score->accuracy,
                    ];
                    $rank++;
                }

                $seasonsData[] = [
                    'season_id' => (int) $season->id,
                    'name' => $season->name,
                    'year' => (int) $season->year,
                    'standings' => $entries,
                ];
            }

            return new JsonResponse(['seasons' => $seasonsData]);
        } catch (\Exception $e) {
            $this->log->error('[Picks] LeaderboardHistory failed: '.$e->getMessage(), ['exception' => $e]);

            return new JsonResponse(['error' => $this->translator->trans('ernestdefoe-picks.api.errors.leaderboard_history_failed')], 500);
        }
    }
}
