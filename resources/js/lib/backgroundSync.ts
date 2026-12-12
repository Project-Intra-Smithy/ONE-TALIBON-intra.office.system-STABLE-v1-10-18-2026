import type { NotificationFeed } from '../types';

export const PRESENCE_MIN_INTERVAL_MS = 45_000;
export const NOTIFICATION_FEED_FRESH_MS = 8_000;
export const DEFAULT_RATE_LIMIT_BACKOFF_MS = 30_000;

type PresenceState = {
    lastSentAt: number;
    blockedUntil: number;
    inFlight: boolean;
};

type FeedCacheEntry = {
    fetchedAt: number;
    blockedUntil: number;
    feed: NotificationFeed;
    inFlight: Promise<FeedFetchResult> | null;
};

export type FeedFetchResult =
    | { status: 'current'; feed: NotificationFeed }
    | { status: 'expired'; feed: NotificationFeed }
    | { status: 'rate_limited'; feed: NotificationFeed | null }
    | { status: 'unavailable' };

const presenceByUser = new Map<number, PresenceState>();
const feedByUser = new Map<number, FeedCacheEntry>();

function parseRetryAfterMs(header: string | null): number {
    if (!header) return DEFAULT_RATE_LIMIT_BACKOFF_MS;
    const seconds = Number.parseInt(header, 10);
    if (Number.isFinite(seconds) && seconds > 0) {
        return Math.min(seconds * 1000, 120_000);
    }
    return DEFAULT_RATE_LIMIT_BACKOFF_MS;
}

export function resetBackgroundSync(userId?: number): void {
    if (typeof userId === 'number') {
        presenceByUser.delete(userId);
        feedByUser.delete(userId);
        return;
    }
    presenceByUser.clear();
    feedByUser.clear();
}

export async function sendCoalescedPresenceHeartbeat(
    userId: number,
    xsrfToken: string,
    fetchImpl: typeof fetch = fetch,
    nowMs: () => number = () => Date.now(),
): Promise<'sent' | 'skipped' | 'rate_limited'> {
    const now = nowMs();
    const state = presenceByUser.get(userId) ?? { lastSentAt: 0, blockedUntil: 0, inFlight: false };
    if (state.inFlight || now < state.blockedUntil || (state.lastSentAt > 0 && now - state.lastSentAt < PRESENCE_MIN_INTERVAL_MS)) {
        return 'skipped';
    }

    state.inFlight = true;
    presenceByUser.set(userId, state);

    try {
        const response = await fetchImpl('/employees/presence', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken },
        });
        const doneAt = nowMs();
        if (response.status === 429) {
            state.blockedUntil = doneAt + parseRetryAfterMs(response.headers.get('retry-after'));
            return 'rate_limited';
        }
        state.lastSentAt = doneAt;
        return 'sent';
    } catch {
        return 'skipped';
    } finally {
        state.inFlight = false;
    }
}

export function getCachedNotificationFeed(userId: number): NotificationFeed | null {
    return feedByUser.get(userId)?.feed ?? null;
}

export async function fetchCoalescedNotificationFeed(
    userId: number,
    options: {
        endpoint?: string;
        parseFeed: (value: unknown) => NotificationFeed;
        emptyFeed: () => NotificationFeed;
        signal?: AbortSignal;
        force?: boolean;
        fetchImpl?: typeof fetch;
        nowMs?: () => number;
    },
): Promise<FeedFetchResult> {
    const fetchImpl = options.fetchImpl ?? fetch;
    const nowMs = options.nowMs ?? (() => Date.now());
    const now = nowMs();
    const existing = feedByUser.get(userId);

    if (existing?.inFlight) {
        return existing.inFlight;
    }
    if (existing && now < existing.blockedUntil) {
        return { status: 'rate_limited', feed: existing.feed };
    }
    if (!options.force && existing && existing.fetchedAt > 0 && now - existing.fetchedAt < NOTIFICATION_FEED_FRESH_MS) {
        return { status: 'current', feed: existing.feed };
    }

    const entry: FeedCacheEntry = existing ?? {
        fetchedAt: 0,
        blockedUntil: 0,
        feed: options.emptyFeed(),
        inFlight: null,
    };

    const request = (async (): Promise<FeedFetchResult> => {
        try {
            const response = await fetchImpl(options.endpoint ?? '/notifications/feed', {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: options.signal,
            });
            if (response.status === 401 || response.status === 403 || response.status === 419) {
                feedByUser.delete(userId);
                return { status: 'expired', feed: options.emptyFeed() };
            }
            if (response.status === 429) {
                entry.blockedUntil = nowMs() + parseRetryAfterMs(response.headers.get('retry-after'));
                return { status: 'rate_limited', feed: entry.fetchedAt > 0 ? entry.feed : null };
            }
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) {
                return { status: 'unavailable' };
            }
            const parsed = options.parseFeed(await response.json());
            entry.feed = parsed;
            entry.fetchedAt = nowMs();
            entry.blockedUntil = 0;
            return { status: 'current', feed: parsed };
        } catch (error) {
            if (error instanceof DOMException && error.name === 'AbortError') {
                throw error;
            }
            return { status: 'unavailable' };
        } finally {
            entry.inFlight = null;
        }
    })();

    entry.inFlight = request;
    feedByUser.set(userId, entry);
    return request;
}
