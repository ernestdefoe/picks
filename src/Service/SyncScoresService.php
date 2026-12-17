<?php

namespace Resofire\Picks\Service;

use Carbon\Carbon;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Support\Arr;
use Psr\Log\LoggerInterface;
use Resofire\Picks\Confidence\ConfidenceContest;
use Resofire\Picks\Confidence\ConfidenceGame;
use Resofire\Picks\Confidence\ConfidencePick;
use Resofire\Picks\Jobs\ScorePicksJob;
use Resofire\Picks\Pick;
use Resofire\Picks\PickEvent;
use Resofire\Picks\Service\Leagues\Leagues;
use Resofire\Picks\Service\Providers\EspnProvider;
use Resofire\Picks\Week;

class SyncScoresService
{
    /** ESPN scoreboard fetch timeout (seconds). */
    private const ESPN_TIMEOUT = 15;

    /** A game that kicked off this long ago without a final is overdue... */
    public const OVERDUE_AFTER_HOURS = 3;

    /** ...until this long after kickoff; past that it is a postponement for an admin, not a sync. */
    public const OVERDUE_WITHIN_HOURS = 36;

    /** CFBD's free plan is about 1,000 calls a month: one call per week per half hour, at most. */
    private const CFBD_FALLBACK_SECONDS = 1800;

    /** The last time ESPN refused the live poll, for the settings page; cleared when it gets through. */
    public const ESPN_ERROR_SETTING = 'ernestdefoe-picks.espn_last_error';

    /** How often a refused poll is written to the log: it runs every minute. */
    private const ESPN_FAILURE_LOG_SECONDS = 3600;

    public function __construct(
        protected CfbdService $cfbd,
        protected SettingsRepositoryInterface $settings,
        protected Queue $queue,
        protected HttpClient $http,
        protected TranslatorInterface $translator,
        protected ConfidenceContest $contest,
        protected LoggerInterface $log,
        protected ?Cache $cache = null
    ) {
    }

    /**
     * Fetch completed game scores from CFBD and update picks_events.
     *
     * For each game that CFBD marks as completed with scores:
     * - Updates home_score, away_score, status, result on the event
     * - Dispatches ScorePicksJob for events that have picks and just became finished
     *
     * Returns a summary of what changed.
     */
    public function sync(): array
    {
        $year = (int) $this->settings->get('ernestdefoe-picks.season_year', (int) date('Y'));
        $syncRegular = (bool) $this->settings->get('ernestdefoe-picks.sync_regular_season', true);
        $syncPostseason = (bool) $this->settings->get('ernestdefoe-picks.sync_postseason', true);

        $updated = 0;
        $scored = 0;
        $skipped = 0;

        // Fetch all weeks for this year so we know which week numbers exist
        $seasonTypes = [];
        if ($syncRegular) {
            $seasonTypes[] = 'regular';
        }
        if ($syncPostseason) {
            $seasonTypes[] = 'postseason';
        }

        $weekIdsToCheck = [];

        // Preload every known event keyed by cfbd_id and the set of event ids
        // that already have at least one pick, so the per-game inner loop reads
        // from memory instead of firing two queries (a PickEvent lookup + a Pick
        // existence check) for each of a full season's ~900 games.
        $eventsByCfbdId = PickEvent::query()
            ->whereNotNull('cfbd_id')
            ->get()
            ->keyBy('cfbd_id');

        // A game in a Confidence contest is scored too, picked or not: its
        // final can settle the week's tiebreaker.
        $eventIdsWithPicks = Pick::query()
            ->distinct()
            ->pluck('event_id')
            ->merge(ConfidenceGame::query()->pluck('event_id'))
            ->merge(ConfidencePick::query()->distinct()->pluck('event_id'))
            ->unique()
            ->flip();

        foreach ($seasonTypes as $seasonType) {
            $weekNumbers = $this->getWeekNumbers($seasonType);

            foreach ($weekNumbers as $weekNumber) {
                $apiGames = $this->cfbd->fetchGames($year, $seasonType, $weekNumber);

                foreach ($apiGames as $apiGame) {
                    $cfbdId = Arr::get($apiGame, 'id');
                    $completed = (bool) Arr::get($apiGame, 'completed', false);
                    $homePts = Arr::get($apiGame, 'homePoints');
                    $awayPts = Arr::get($apiGame, 'awayPoints');

                    if (! $completed || $homePts === null || $awayPts === null) {
                        $skipped++;
                        continue;
                    }

                    $event = $eventsByCfbdId->get($cfbdId);

                    if (! $event) {
                        $skipped++;
                        continue;
                    }

                    if (
                        $event->status === PickEvent::STATUS_FINISHED
                        && $event->home_score === (int) $homePts
                        && $event->away_score === (int) $awayPts
                    ) {
                        $skipped++;
                        continue;
                    }

                    $wasAlreadyFinished = $event->status === PickEvent::STATUS_FINISHED;

                    $event->home_score = (int) $homePts;
                    $event->away_score = (int) $awayPts;
                    $event->status = PickEvent::STATUS_FINISHED;
                    $event->result = $event->calculateResult();
                    $event->save();

                    $updated++;

                    $hasPicks = $eventIdsWithPicks->has($event->id);
                    if ($hasPicks) {
                        $this->queue->push(new ScorePicksJob($event->id));
                        $scored++;
                    }

                    // Collect week IDs that need auto-unlock check after all games processed
                    if (! $wasAlreadyFinished && $event->week_id) {
                        $weekIdsToCheck[$event->week_id] = true;
                    }
                }
            }
        }

        // Check auto-unlock once per affected week, not once per game
        foreach (array_keys($weekIdsToCheck) as $weekId) {
            $this->maybeUnlockNextWeek($weekId);
        }

        $this->settings->set(
            'ernestdefoe-picks.last_scores_sync',
            Carbon::now()->toIso8601String()
        );

        return compact('updated', 'scored', 'skipped');
    }

    /**
     * Sync live and completed scores from the ESPN scoreboard API.
     * No auth required — ESPN's scoreboard is public.
     *
     * Handles three states based on status.type.state:
     * - "pre"  → skip (not started)
     * - "in"   → update scores on event, mark as in_progress, no scoring job
     * - "post" → update scores, mark as finished, dispatch ScorePicksJob if picks exist
     *
     * Returns summary counts.
     */
    public function syncFromEspn(): array
    {
        /*
         * 🚨 groups=80&limit=300, not the bare scoreboard URL.
         *
         * The bare endpoint returns a FEATURED subset — 24 games on the night
         * this was found, out of 86 being played. Every game outside that
         * subset simply never appeared in the payload, so its row was never
         * matched and never updated: the thread sat on "Kickoff" with the game
         * well under way, and nothing logged, because from the sync's point of
         * view there was no such game. Rutgers at Boston College was one.
         *
         * groups=80 is FBS; limit=300 covers a full Saturday.
         */
        $url = 'https://site.api.espn.com/apis/site/v2/sports/football/college-football/scoreboard'
            .'?groups=80&limit=300';
        $response = $this->fetchJson($url);

        if ($response === null) {
            throw new \RuntimeException($this->translator->trans('ernestdefoe-picks.api.errors.espn_scoreboard_failed', ['error' => $this->lastError ?? $this->translator->trans('ernestdefoe-picks.api.errors.no_detail')]));
        }

        if ($this->settings->get(self::ESPN_ERROR_SETTING)) {
            $this->settings->delete(self::ESPN_ERROR_SETTING);
        }

        $events = $response['events'] ?? [];
        $updated = 0;
        $finished = 0;
        $skipped = 0;

        // Bulk-load every event referenced in this scoreboard payload in ONE
        // query (keyed by cfbd_id) rather than a SELECT per game. This command
        // runs every 5 minutes via the scheduler; on a game Saturday with 30+
        // concurrent games that was 30+ indexed lookups per tick.
        $espnIds = [];
        foreach ($events as $espnEvent) {
            if (isset($espnEvent['id'])) {
                $espnIds[] = (int) $espnEvent['id'];
            }
        }

        $eventsByCfbdId = PickEvent::query()
            ->whereIn('cfbd_id', array_values(array_unique($espnIds)))
            ->get()
            ->keyBy('cfbd_id');

        // Pre-build the set of event ids that already have at least one pick so
        // the per-game "did anyone pick this?" check reads from memory instead
        // of firing a Pick::exists() query for each newly-completed game —
        // matching the CFBD sync path above.
        $eventIdsWithPicks = Pick::query()
            ->whereIn('event_id', $eventsByCfbdId->pluck('id'))
            ->distinct()
            ->pluck('event_id')
            ->merge(ConfidenceGame::query()->whereIn('event_id', $eventsByCfbdId->pluck('id'))->pluck('event_id'))
            ->merge(ConfidencePick::query()->whereIn('event_id', $eventsByCfbdId->pluck('id'))->distinct()->pluck('event_id'))
            ->unique()
            ->flip();

        foreach ($events as $espnEvent) {
            $espnId = $espnEvent['id'] ?? null;
            $competition = $espnEvent['competitions'][0] ?? null;

            if (! $espnId || ! $competition) {
                $skipped++;
                continue;
            }

            $statusType = $competition['status']['type'] ?? [];
            $state = $statusType['state'] ?? 'pre';
            $completed = (bool) ($statusType['completed'] ?? false);

            // Match to our event by cfbd_id (ESPN event id = CFBD game id)
            $event = $eventsByCfbdId->get((int) $espnId);

            if (! $event) {
                $skipped++;
                continue;
            }

            /*
             * 🚨 The lead-in is written for EVERY game in the payload, a game
             * that has not started included — which is the whole reason this
             * block sits above the `pre` check rather than below it.
             *
             * Rank, record, venue and channel are worth most in the hours
             * BEFORE kickoff: they are what a game thread's opening post is
             * built from, and Game Day opens that thread three hours early. A
             * sync that skipped straight past every scheduled game — as this
             * one did — could only ever fill them in once the game was already
             * being played, which is an hour after the only post that wanted
             * them had been written.
             *
             * It costs nothing: this payload is already in hand, and an
             * unchanged fixture is not dirty, so Eloquent issues no UPDATE for
             * it.
             */
            /*
             * 🚨 And it STOPS at the final whistle. A finished game keeps
             * appearing in the scoreboard payload until midnight, and by then
             * the feed's records have the game itself in them — so a board left
             * to keep writing would quietly turn "1-0 at 1-0" into "2-0 at 1-1"
             * on a final everybody had already read. Worse for a thread title,
             * which is built from the rank once and never again.
             *
             * The lead-in is what the two sides brought INTO the game. Once
             * they have played it, it is history, and history is not a thing a
             * sync gets to revise.
             */
            /*
             * 🚨 `$completed` as well as the stored status, because the poll
             * that SEES a game finish has not written that status yet — the
             * score block below does, a few lines later. Checking only the row
             * would let exactly one last poll through, and that one is the
             * dangerous one: it is the first payload in which the feed's
             * records include the game that has just been played.
             */
            if (! $completed && $event->status !== PickEvent::STATUS_FINISHED) {
                $event->home_rank = EspnProvider::rank($this->competitor($competition, 'home'));
                $event->away_rank = EspnProvider::rank($this->competitor($competition, 'away'));
                $event->home_record = EspnProvider::record($this->competitor($competition, 'home'));
                $event->away_record = EspnProvider::record($this->competitor($competition, 'away'));
                $event->venue = trim((string) (((array) ($competition['venue'] ?? []))['fullName'] ?? ''));
                $event->venue_city = EspnProvider::venueCity((array) ($competition['venue'] ?? []));
                $event->broadcast = EspnProvider::broadcast($competition);
                $event->broadcasts = EspnProvider::broadcasts($espnEvent);
            }

            // A game that has not started has no score, no clock and no result
            // — but it does now have everything above, and its kickoff time,
            // which is often announced only days out (see Kickoff).
            if ($state === 'pre') {
                Kickoff::apply($event, $competition, $this->lockOffset());
                if ($event->isDirty()) {
                    $event->save();
                    $updated++;
                } else {
                    $skipped++;
                }

                continue;
            }

            // Parse scores from competitors
            $homeScore = null;
            $awayScore = null;

            foreach ($competition['competitors'] ?? [] as $competitor) {
                $side = $competitor['homeAway'] ?? null;
                $score = isset($competitor['score']) ? (int) $competitor['score'] : null;

                if ($side === 'home') {
                    $homeScore = $score;
                }
                if ($side === 'away') {
                    $awayScore = $score;
                }
            }

            if ($homeScore === null || $awayScore === null) {
                $skipped++;
                continue;
            }

            $wasFinished = $event->status === PickEvent::STATUS_FINISHED;

            $event->home_score = $homeScore;
            $event->away_score = $awayScore;

            if ($completed) {
                $event->status = PickEvent::STATUS_FINISHED;
                $event->result = $event->calculateResult();
            } else {
                // In progress — update score but don't finalize
                $event->status = 'in_progress';
            }

            /*
             * 🚨 The live clock, from the payload already in hand.
             *
             * These columns exist for the scoreboard strip, and on this site
             * nothing was filling them: the other sync path writes them, but it
             * only runs for an ESPN-backed LEAGUE, and this forum has none — it
             * exits with "No seasons on an ESPN-backed league" and does nothing.
             * So the score arrived and the clock never did, and a thread with a
             * 7-0 game on it still read "Kickoff", which is what period 0 with
             * an empty clock means to the panel.
             *
             * The fields are read exactly as EspnProvider reads them so the two
             * paths cannot drift into disagreeing about the same game, and
             * downAndDistance is CALLED rather than copied — it carries a guard
             * against ESPN's momentary "4th & -1" that is worth having once.
             */
            $statusBlock = (array) ($competition['status'] ?? $espnEvent['status'] ?? []);
            $situation = (array) ($competition['situation'] ?? []);

            $possession = '';
            $hasBall = (string) ($situation['possession'] ?? '');

            if ($hasBall !== '') {
                foreach ($competition['competitors'] ?? [] as $competitor) {
                    $teamId = (string) (($competitor['team'] ?? [])['id'] ?? $competitor['id'] ?? '');
                    if ($teamId === $hasBall) {
                        $possession = (string) ($competitor['homeAway'] ?? '');
                    }
                }
            }

            $clock = trim((string) ($statusBlock['displayClock'] ?? ''));
            $period = (int) ($statusBlock['period'] ?? 0);

            $event->period = $period;
            $event->clock = $clock;
            $event->clock_detail = trim((string) ($statusType['shortDetail'] ?? $statusType['detail'] ?? ''));
            // Stamped here, not defaulted in the database: the panel needs to
            // know how old the clock is before it shows a number that moves
            // every second.
            $event->clock_at = ($clock !== '' || $period > 0) ? time() : 0;
            $event->possession = $possession;
            $event->down_distance = EspnProvider::downAndDistance($situation);
            // The feed's own text - "BC 49", "50" - printed as sent. See the
            // migration for why this is not stored as a number.
            $event->ball_on = trim((string) ($situation['possessionText'] ?? ''));
            $event->red_zone = ! empty($situation['isRedZone']);

            $event->save();
            $updated++;

            // Only dispatch scoring job when a game just became finished
            if ($completed && ! $wasFinished) {
                $hasPicks = $eventIdsWithPicks->has($event->id);
                if ($hasPicks) {
                    $this->queue->push(new ScorePicksJob($event->id));
                    $finished++;
                }

                // Auto-unlock next week if enabled
                if ($event->week_id) {
                    $this->maybeUnlockNextWeek($event->week_id);
                }
            }
        }

        $this->settings->set(
            'ernestdefoe-picks.last_scores_sync',
            Carbon::now()->toIso8601String()
        );

        return compact('updated', 'finished', 'skipped');
    }

    /**
     * The live poll could not read ESPN: say so, and take the finals from CFBD.
     *
     * 🚨 ESPN's CDN refuses some hosts outright (HTTP 403): an Oracle Cloud
     * server for the ESPN ticker, a Fasthosts one for this board (Wil Vincent,
     * 2026-12-16). The poll then failed every minute into the scheduler's
     * /dev/null, and bowl games sat on "scheduled" long after the final
     * whistle, with nothing anywhere saying why. The log now says why, once an
     * hour, and CFBD, a different host the board already has a key for,
     * supplies the finals.
     *
     * @return int games finished from CFBD
     */
    public function espnFailed(string $why): int
    {
        if ($this->cache && ! $this->cache->has('picks.espn.failure_logged')) {
            $this->cache->put('picks.espn.failure_logged', true, self::ESPN_FAILURE_LOG_SECONDS);
            $this->log->warning('[picks] the live score poll could not read ESPN ('.$why.'); finished games are taken from CFBD instead while this lasts.');
            // Shown on the settings page until the poll gets through again.
            $this->settings->set(self::ESPN_ERROR_SETTING, json_encode(['at' => Carbon::now()->toIso8601String(), 'why' => mb_substr((string) preg_replace('~ from https?://\S+~', '', $why), 0, 200)]));
        }

        return $this->finalsFromCfbd();
    }

    /**
     * Finals from CFBD for college games that should be over and are not.
     *
     * Only games between OVERDUE_AFTER_HOURS and OVERDUE_WITHIN_HOURS past
     * kickoff, and only one CFBD call per week per half hour, so a board that
     * ESPN refuses all season stays inside CFBD's free plan. Without a CFBD key
     * there is nothing to ask.
     *
     * @return int games finished
     */
    public function finalsFromCfbd(?Carbon $now = null): int
    {
        if (trim((string) $this->settings->get('ernestdefoe-picks.cfbd_api_key', '')) === '') {
            return 0;
        }

        $now = ($now ?? Carbon::now())->copy()->utc();

        $overdue = PickEvent::query()
            ->with('week.season')
            ->whereIn('status', [PickEvent::STATUS_SCHEDULED, PickEvent::STATUS_CLOSED, PickEvent::STATUS_IN_PROGRESS])
            ->whereNotNull('cfbd_id')
            ->whereBetween('match_date', [$now->copy()->subHours(self::OVERDUE_WITHIN_HOURS), $now->copy()->subHours(self::OVERDUE_AFTER_HOURS)])
            ->get()
            // CFBD is college football only; a season from before the league column is college too.
            ->filter(fn (PickEvent $e) => $e->week && $e->week->season && in_array((string) $e->week->season->league, [Leagues::DEFAULT, ''], true))
            ->groupBy(fn (PickEvent $e) => $e->week->season->year.'.'.$e->week->season_type.'.'.$e->week->week_number);

        if ($overdue->isEmpty()) {
            return 0;
        }

        // Scored when picked, or when in a Confidence contest (its final can settle the tiebreaker).
        $ids = $overdue->flatten()->pluck('id');
        $withPicks = Pick::query()->whereIn('event_id', $ids)->distinct()->pluck('event_id')
            ->merge(ConfidenceGame::query()->whereIn('event_id', $ids)->pluck('event_id'))
            ->merge(ConfidencePick::query()->whereIn('event_id', $ids)->distinct()->pluck('event_id'))
            ->unique()
            ->flip();
        $finished = 0;
        $weekIds = [];

        foreach ($overdue as $key => $events) {
            if ($this->cache) {
                if ($this->cache->has('picks.cfbd.finals.'.$key)) {
                    continue;
                }
                $this->cache->put('picks.cfbd.finals.'.$key, true, self::CFBD_FALLBACK_SECONDS);
            }

            $week = $events->first()->week;

            try {
                $games = $this->cfbd->fetchGames((int) $week->season->year, (string) $week->season_type, (int) $week->week_number);
            } catch (CfbdPausedException) {
                break;
            } catch (\RuntimeException $e) {
                $this->log->warning('[picks] CFBD finals for '.$key.' failed: '.$e->getMessage());
                continue;
            }

            $byCfbdId = $events->keyBy('cfbd_id');

            foreach ($games as $game) {
                $event = $byCfbdId->get(Arr::get($game, 'id'));
                $home = Arr::get($game, 'homePoints');
                $away = Arr::get($game, 'awayPoints');

                if (! $event || ! Arr::get($game, 'completed') || $home === null || $away === null) {
                    continue;
                }

                $event->home_score = (int) $home;
                $event->away_score = (int) $away;
                $event->status = PickEvent::STATUS_FINISHED;
                $event->result = $event->calculateResult();
                $event->save();
                $finished++;
                $weekIds[$event->week_id] = true;

                if ($withPicks->has($event->id)) {
                    $this->queue->push(new ScorePicksJob($event->id));
                }
            }
        }

        foreach (array_keys($weekIds) as $weekId) {
            $this->maybeUnlockNextWeek($weekId);
        }

        return $finished;
    }

    /**
     * One side of a competition, by home or away.
     *
     * 🚨 Matched on `homeAway` rather than taken by position. ESPN orders the
     * competitors away-then-home almost everywhere and not quite everywhere,
     * and a rank read off the wrong index is the most plausible-looking mistake
     * on the board: the number is real, the team is wrong, and nothing about it
     * looks broken.
     *
     * @param  array<string, mixed> $competition
     * @return array<string, mixed>
     */
    private function competitor(array $competition, string $side): array
    {
        foreach ((array) ($competition['competitors'] ?? []) as $competitor) {
            if (is_array($competitor) && ($competitor['homeAway'] ?? '') === $side) {
                return $competitor;
            }
        }

        return [];
    }

    /**
     * Auto-unlock, after a game in this week has been finalised.
     *
     * 🚨 Not "every game in THIS week has status finished" any more. That rule
     * was kept shut for good by one postponed or cancelled game, and it only
     * ran at the instant a game flipped to finished — so a week completed
     * before the setting was switched on never opened the next. The rule now
     * lives in CurrentWeek::weekToUnlock() and is also run by
     * `picks:unlock-weeks` on the schedule and when the setting is turned on.
     */
    public function maybeUnlockNextWeek(int $weekId): bool
    {
        if (! $this->settings->get('ernestdefoe-picks.auto_unlock_weeks', false)) {
            return false;
        }

        $week = Week::find($weekId);

        return $week !== null && $this->unlockSeason((int) $week->season_id) !== null;
    }

    /**
     * Open whatever week is due in every season that has an open week.
     *
     * @return array<int, int> the ids of the weeks opened
     */
    public function unlockDueWeeks(?\DateTimeInterface $now = null): array
    {
        if (! $this->settings->get('ernestdefoe-picks.auto_unlock_weeks', false)) {
            return [];
        }

        $opened = [];

        foreach (Week::query()->where('is_open', true)->distinct()->pluck('season_id') as $seasonId) {
            $id = $this->unlockSeason((int) $seasonId, $now);
            if ($id !== null) {
                $opened[] = $id;
            }
        }

        return $opened;
    }

    private function unlockSeason(int $seasonId, ?\DateTimeInterface $now = null): ?int
    {
        $weeks = Week::query()
            ->where('season_id', $seasonId)
            ->orderByRaw(Week::seasonTypeOrder('regular'))
            ->orderBy('week_number')
            ->orderBy('id')
            ->get(['id', 'is_open']);

        $rows = [];
        foreach ($weeks as $week) {
            $rows[(int) $week->id] = ['id' => (int) $week->id, 'is_open' => (bool) $week->is_open, 'games' => []];
        }

        if ($rows === []) {
            return null;
        }

        foreach (PickEvent::query()->whereIn('week_id', array_keys($rows))->get(['week_id', 'match_date', 'status']) as $event) {
            $raw = $event->getRawOriginal('match_date');
            $rows[(int) $event->week_id]['games'][] = [
                $raw ? Carbon::parse((string) $raw, 'UTC')->utc()->format('Y-m-d H:i:s') : null,
                $event->status === PickEvent::STATUS_FINISHED,
            ];
        }

        $id = CurrentWeek::weekToUnlock(array_values($rows), $now ?? Carbon::now('UTC'));

        if ($id !== null) {
            Week::query()->whereKey($id)->update(['is_open' => true]);

            // The week's Confidence games are chosen as it opens.
            try {
                if ($week = Week::find($id)) {
                    $this->contest->ensureSelected($week);
                }
            } catch (\Throwable $e) {
                $this->log->warning('[picks] confidence selection on unlock failed: '.$e->getMessage());
            }
        }

        return $id;
    }

    /**
     * Fetch a URL via the container-managed Guzzle client and return decoded
     * JSON, or null on any transport / non-200 / parse failure. Uses the same
     * 'http_errors' => false convention as CfbdService so the host's proxy/SSL
     * config applies and the call is mockable in tests.
     */
    /** Why the last fetch failed, so the thrown message can say. */
    private ?string $lastError = null;

    private function fetchJson(string $url): ?array
    {
        try {
            /*
             * 🚨 NO User-Agent override. Guzzle's own default is what works.
             *
             * This used to send 'ernestdefoe/picks' and ESPN began answering
             * 403 to it, silently, for two days — every live score on the site
             * froze. Testing a spread of agents against the endpoint: curl/8.5.0
             * and GuzzleHttp/7 both get 200, while 'ernestdefoe/picks', an empty
             * agent, a descriptive bot string and 'Mozilla/5.0' all get 403. So
             * this is not ESPN turning away automated clients — it answers two
             * of the most obviously automated agents there are. It is the custom
             * string itself.
             *
             * Which is why the fix is to send NOTHING and let Guzzle identify
             * itself honestly, rather than to paste in a browser agent. A
             * spoofed browser is both a lie and, here, a 403 anyway.
             */
            $response = $this->http->request('GET', $url, [
                'timeout' => self::ESPN_TIMEOUT,
                'http_errors' => false,
            ]);
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();

            return null;
        }

        if ($response->getStatusCode() !== 200) {
            // 🚨 Keep the status. Returning a bare null turned "ESPN is
            // refusing us" into "Failed to fetch ESPN scoreboard.", which is
            // indistinguishable from the site being down and took a live
            // outage to diagnose.
            $this->lastError = 'HTTP '.$response->getStatusCode().' from '.$url;

            return null;
        }

        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Get the week numbers to sync for a given season type.
     * For regular season, reads weeks from picks_weeks in DB.
     * For postseason, always uses week 1 (all bowl games are week 1 in CFBD).
     */
    private function getWeekNumbers(string $seasonType): array
    {
        if ($seasonType === 'postseason') {
            return [1];
        }

        return Week::where('season_type', 'regular')
            ->whereHas('season', function ($q) {
                $year = (int) $this->settings->get('ernestdefoe-picks.season_year', (int) date('Y'));
                $q->where('year', $year);
            })
            ->pluck('week_number')
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->toArray();
    }

    private function lockOffset(): int
    {
        return (int) $this->settings->get('ernestdefoe-picks.picks_lock_offset_minutes', 0);
    }
}
