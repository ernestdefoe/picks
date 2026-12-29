import { afterEach, beforeEach, mock, test } from 'node:test';
import assert from 'node:assert/strict';
import PicksState from '../src/forum/components/picks/PicksState.ts';
import ConfidenceState from '../src/forum/components/picks/ConfidenceState.ts';

const app = (globalThis as any).app;

/** Every request the page sent, as "METHOD /path". */
let sent: string[] = [];
let answer: (path: string) => any;

const failing = (status: number) => () => {
  throw { status, response: null };
};

const request = async (options: any) => {
  const path = options.url.replace('/api', '');
  sent.push(options.method + ' ' + path);
  // A page that asks without end would hang the test instead of failing it.
  if (sent.length > 50) return new Promise(() => {});
  return answer(path);
};

/** Lets every answer arrive, and whatever is asked because of it. */
const settle = async () => {
  for (let i = 0; i < 500; i++) await Promise.resolve();
};

const board = (week: number) => ({
  week_id: week,
  size: 1,
  games: [{ id: week * 10, position: 1, can_pick: true, my_pick: null }],
  tiebreaker: null,
});

beforeEach(() => {
  sent = [];
  app.request = request;
  app.store = { find: () => request({ method: 'GET', url: '/api/picks-weeks' }), all: () => [] };
  mock.timers.enable({ apis: ['setTimeout'] });
});
afterEach(() => mock.timers.reset());

for (const status of [0, 401, 403, 500]) {
  test(`a load that fails with ${status} is asked once, and says so`, async () => {
    answer = failing(status);

    const loads: [string, (s: PicksState) => void, (s: PicksState) => unknown][] = [
      ['weeks', (s) => s.init(NaN), (s) => s.weeksFailed],
      ['games', (s) => ((s.currentWeekId = 1), s.loadGames()), (s) => s.gamesFailed],
      ['leaderboard without a week', (s) => s.loadLeaderboard(), (s) => s.lbFailed],
      ['leaderboard', (s) => ((s.currentWeekId = 1), s.loadLeaderboard()), (s) => s.lbFailed],
      ['history', (s) => s.loadLeaderboardHistory(), (s) => s.lbHistoryFailed],
      ['Confidence board', (s) => s.c10.load(1), (s) => s.c10.failed],
      ['Confidence standings', (s) => s.c10.loadLeaderboard('alltime', null, null), (s) => s.c10.lbFailed],
      ['Confidence history', (s) => s.c10.loadHistory(), (s) => s.c10.historyFailed],
    ];

    for (const [name, load, failed] of loads) {
      sent = [];
      const state = new PicksState();
      load(state);
      await settle();
      mock.timers.tick(60000);
      await settle();

      assert.equal(sent.length, 1, `${name}: ${sent.length} requests`);
      assert.equal(failed(state), status, name);

      load(state);
      await settle();
      assert.equal(sent.length, 2, `${name}: "Try again" asks once more`);
    }
  });
}

test('the leaderboard without a week asks for the context, then for the board', async () => {
  answer = (path) => (path === '/picks/leaderboard-context' ? { last_week_id: 7, is_off_season: true } : { data: [{ user_id: 1 }] });

  const state = new PicksState();
  state.loadLeaderboard();
  await settle();

  assert.deepEqual(sent, ['GET /picks/leaderboard-context', 'GET /picks/leaderboard']);
  assert.equal(state.leaderboard.length, 1);
  assert.equal(state.lbLoading, false);
});

const playing = (week = 1) => {
  const c10 = new ConfidenceState();
  c10.weekId = week;
  c10.adopt(board(week) as any);
  return c10;
};

/** Ten minutes on the page, four seconds at a time. */
const wait = async () => {
  for (let i = 0; i < 150; i++) {
    mock.timers.tick(4000);
    await settle();
  }
};

for (const status of [0, 500]) {
  test(`a board that does not save (${status}) is sent again once, then by the button`, async () => {
    answer = failing(status);
    const c10 = playing();

    c10.pick(10, 'home');
    mock.timers.tick(600);
    await settle();
    assert.equal(c10.error, 'offline');
    assert.equal(c10.pending(), true);

    await wait();
    assert.equal(sent.length, 2);
    assert.equal(c10.error, 'not_saved');
    assert.equal(c10.outcomes[10], 'home', "the member's pick stays on screen");

    answer = () => ({ data: board(1) });
    c10.retry();
    await settle();
    assert.equal(sent.length, 3);
    assert.equal(c10.saved, true);
    assert.equal(c10.error, null);
  });
}

for (const status of [401, 403]) {
  test(`a board the server refuses (${status}) is sent once`, async () => {
    answer = failing(status);
    const c10 = playing();

    c10.pick(10, 'home');
    await wait();
    assert.equal(sent.length, 1);
    assert.equal(c10.error, 'refused');
  });
}

test('a change to one week that failed is still sent after moving to another week', async () => {
  const bodies: any[] = [];
  app.request = (options: any) => {
    if (options.body) bodies.push(options.body);
    return request(options);
  };
  answer = failing(0);
  const c10 = playing(1);
  c10.pick(10, 'home');
  mock.timers.tick(600);
  await settle();

  c10.weekId = 2;
  c10.adopt(board(2) as any);
  answer = () => ({ data: board(1) });
  await wait();

  assert.equal(bodies.filter((b) => b.week_id === 1 && b.picks[0].selected_outcome === 'home').length, 2);
  assert.equal(c10.error, null);
});
