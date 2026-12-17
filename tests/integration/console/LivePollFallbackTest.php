<?php

namespace Resofire\Picks\Tests\integration\console;

use Carbon\Carbon;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\Queue;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Resofire\Picks\Confidence\ConfidenceContest;
use Resofire\Picks\Service\CfbdService;
use Resofire\Picks\Service\SyncScoresService;

/**
 * Bowl finals on a board whose host ESPN refuses (Wil Vincent, 2026-12-16):
 * the poll gave up silently every minute, and once a game's kickoff date had
 * passed in UTC it stopped polling at all, so its final never arrived.
 */
class LivePollFallbackTest extends ConsoleTestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-picks');
        $this->setting('ernestdefoe-picks.cfbd_api_key', 'test-key');
        $this->setting('ernestdefoe-picks.espn_polling_enabled', '1');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            'picks_seasons' => [['id' => 1, 'name' => '2026', 'slug' => '2026', 'year' => 2026]],
            'picks_weeks' => [['id' => 1, 'season_id' => 1, 'name' => 'Bowl Season', 'week_number' => 1, 'season_type' => 'postseason', 'is_open' => true]],
            'picks_teams' => [
                ['id' => 1, 'name' => 'Tulsa', 'slug' => 'tulsa', 'abbreviation' => 'TLSA'],
                ['id' => 2, 'name' => 'Kennesaw State', 'slug' => 'kennesaw-state', 'abbreviation' => 'KENN'],
            ],
            'picks_events' => [
                // Kicked off 30 hours ago: yesterday in UTC, whatever the time now.
                ['id' => 1, 'cfbd_id' => 401874403, 'week_id' => 1, 'home_team_id' => 1, 'away_team_id' => 2, 'match_date' => Carbon::now()->subHours(30), 'cutoff_date' => Carbon::now()->subHours(30), 'status' => 'scheduled'],
                // Kicked off an hour ago: still being played, not overdue.
                ['id' => 2, 'cfbd_id' => 401874404, 'week_id' => 1, 'home_team_id' => 2, 'away_team_id' => 1, 'match_date' => Carbon::now()->subHour(), 'cutoff_date' => Carbon::now()->subHour(), 'status' => 'closed'],
            ],
            'picks_picks' => [['id' => 1, 'user_id' => 2, 'event_id' => 1, 'selected_outcome' => 'home']],
        ]);
    }

    private function cfbdGames(): string
    {
        return json_encode([
            ['id' => 401874403, 'completed' => true, 'homePoints' => 29, 'awayPoints' => 23],
            ['id' => 401874404, 'completed' => true, 'homePoints' => 44, 'awayPoints' => 35],
        ]);
    }

    private function service(MockHandler $espn, MockHandler $cfbd): SyncScoresService
    {
        $c = $this->app()->getContainer();
        $service = new SyncScoresService(
            new CfbdService($c->make(SettingsRepositoryInterface::class), new Client(['handler' => HandlerStack::create($cfbd)]), $c->make(TranslatorInterface::class), $c->make(Cache::class)),
            $c->make(SettingsRepositoryInterface::class),
            $c->make(Queue::class),
            new Client(['handler' => HandlerStack::create($espn)]),
            $c->make(TranslatorInterface::class),
            $c->make(ConfidenceContest::class),
            $c->make(LoggerInterface::class),
            $c->make(Cache::class)
        );
        $c->instance(SyncScoresService::class, $service);

        return $service;
    }

    private function event(int $id): object
    {
        return $this->database()->table('picks_events')->where('id', $id)->first();
    }

    #[Test]
    public function espn_refusing_the_host_takes_the_finals_from_cfbd_once_per_half_hour(): void
    {
        $cfbd = new MockHandler([new Response(200, [], $this->cfbdGames())]);
        $this->service(new MockHandler([new Response(403), new Response(403)]), $cfbd);

        $this->runCommand(['command' => 'picks:poll-scores']);

        $game = $this->event(1);
        $this->assertSame('finished', $game->status);
        $this->assertSame([29, 23, 'home'], [(int) $game->home_score, (int) $game->away_score, $game->result]);
        $this->assertSame(1, (int) $this->database()->table('picks_picks')->where('id', 1)->value('is_correct'), 'the pick was scored');

        // The settings page says when ESPN refused, and why.
        $refused = json_decode((string) $this->database()->table('settings')->where('key', 'ernestdefoe-picks.espn_last_error')->value('value'), true);
        $this->assertStringContainsString('HTTP 403', $refused['why'] ?? '');

        // A game still being played is left for the live poll, whatever CFBD says.
        $this->assertSame('closed', $this->event(2)->status);
        $this->assertNull($this->event(2)->home_score);

        // A minute later ESPN still refuses: no second CFBD call inside the half hour.
        $this->runCommand(['command' => 'picks:poll-scores']);
        $this->assertSame(0, $cfbd->count(), 'the one CFBD answer was used');
    }

    #[Test]
    public function a_game_that_kicked_off_yesterday_keeps_the_poll_running_until_it_is_final(): void
    {
        $this->database()->table('picks_events')->where('id', 2)->delete();

        $scoreboard = json_encode(['events' => [[
            'id' => '401874403',
            'competitions' => [[
                'status' => ['period' => 4, 'displayClock' => '0:00', 'type' => ['state' => 'post', 'completed' => true, 'shortDetail' => 'Final']],
                'competitors' => [
                    ['homeAway' => 'home', 'score' => '29', 'team' => ['id' => '202']],
                    ['homeAway' => 'away', 'score' => '23', 'team' => ['id' => '338']],
                ],
            ]],
        ]]]);
        $this->setting('ernestdefoe-picks.espn_last_error', '{"at":"2026-12-17T00:00:00+00:00","why":"HTTP 403"}');
        $this->service(new MockHandler([new Response(200, [], $scoreboard)]), new MockHandler([]));

        $output = $this->runCommand(['command' => 'picks:poll-scores']);

        $this->assertStringNotContainsString('No active games', $output);
        $this->assertSame('finished', $this->event(1)->status);
        $this->assertNull($this->database()->table('settings')->where('key', 'ernestdefoe-picks.espn_last_error')->value('value'), 'ESPN answered: the notice goes');
    }
}
