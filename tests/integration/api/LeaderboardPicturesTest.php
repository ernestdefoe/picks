<?php

namespace Resofire\Picks\Tests\integration\api;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use Resofire\Picks\Confidence\ConfidenceContest;
use Resofire\Picks\Tests\integration\SeedsPicks;

/** Member 2 has no picture, member 3 uploaded one: every leaderboard shows what the user resource shows. */
class LeaderboardPicturesTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use SeedsPicks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extension('ernestdefoe-picks');
        $this->seedPicks();

        // Season 2 is over, so it is in the history; season 1 is being played.
        $rows = fn (?int $season, array $extra = []) => array_map(
            fn (int $user) => ['user_id' => $user, 'season_id' => $season, 'week_id' => null, 'total_points' => 10 * $user, 'total_picks' => 12, 'correct_picks' => 9, 'accuracy' => 75] + $extra,
            [2, 3]
        );
        $this->prepareDatabase([
            'picks_seasons' => [['id' => 2, 'name' => '2025', 'slug' => '2025', 'year' => 2025]],
            'picks_user_scores' => [...$rows(null), ...$rows(2)],
            'picks_confidence_scores' => $rows(1, ['scope' => 's1']),
        ]);
    }

    /** @return array<string, array<int, string|null>> each leaderboard's pictures by member id */
    private function leaderboards(): array
    {
        $this->app();
        User::query()->whereKey(2)->update(['avatar_url' => null]); // the test factory invents one
        User::query()->whereKey(3)->update(['avatar_url' => 'own.png']);
        $get = function (string $path, array $query = []): array {
            $response = $this->call('GET', $path, 2, null, $query);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

            return $this->body($response);
        };
        $contest = $this->app()->getContainer()->make(ConfidenceContest::class);
        $pictures = fn (array $rows) => array_column($rows, 'avatar_url', 'user_id');

        return [
            'leaderboard' => $pictures($get('/api/picks/leaderboard', ['scope' => 'alltime'])['data']),
            'history' => $pictures($get('/api/picks/leaderboard-history')['seasons'][0]['standings']),
            'season leader' => [3 => $get('/api/picks/public-stats')['season_leader']['avatar_url']],
            'confidence' => $pictures($contest->standings('s1')),
            'confidence, all time' => $pictures($contest->allTimeStandings()),
        ];
    }

    #[Test]
    public function uploaded_pictures_show()
    {
        foreach ($this->leaderboards() as $name => $pictures) {
            $this->assertStringEndsWith('/assets/avatars/own.png', (string) $pictures[3], $name);
            $this->assertNull($pictures[2] ?? null, $name);
        }
    }
}
