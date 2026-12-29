/**
 * How a request failed: its HTTP status, 0 when nothing answered. Null means it
 * did not fail.
 *
 * 🚨 A failed load is kept as this, shown with LoadFailed, and never asked again
 * by itself. The leaderboard used to ask again from its own `catch`, so a forum
 * that keeps Picks to members had every guest on that tab sending requests
 * without end.
 */
export type Failure = number | null;

export function failureOf(error: any): number {
  return Number(error?.status) || 0;
}

/** The server said no. Asking again gives the same answer. */
export function refused(failure: Failure): boolean {
  return failure === 401 || failure === 403;
}

/** The page says it in place, so Flarum's red banner on top isn't needed too. */
export const quietly = { errorHandler: () => {} };
