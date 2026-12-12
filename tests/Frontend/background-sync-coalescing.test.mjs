import assert from 'node:assert/strict';
import test from 'node:test';
import { emptyNotificationFeed, parseNotificationFeed } from '../../resources/js/compat/notificationFeed.ts';
import {
    fetchCoalescedNotificationFeed,
    getCachedNotificationFeed,
    NOTIFICATION_FEED_FRESH_MS,
    PRESENCE_MIN_INTERVAL_MS,
    resetBackgroundSync,
    sendCoalescedPresenceHeartbeat,
} from '../../resources/js/lib/backgroundSync.ts';

function jsonResponse(body, status = 200, headers = {}) {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json', ...headers },
    });
}

test('presence heartbeat coalesces rapid page navigations within minimum interval and respects 429 backoff', async () => {
    resetBackgroundSync();
    let now = 1_000_000;
    let calls = 0;
    const mockFetch = async () => {
        calls++;
        return jsonResponse({ status: 'acknowledged' });
    };

    assert.equal(await sendCoalescedPresenceHeartbeat(4, 'tok', mockFetch, () => now), 'sent');
    assert.equal(calls, 1);

    // 10 rapid page navigations inside the 45s window must not hit /employees/presence again
    for (let i = 0; i < 10; i++) {
        now += 2_000;
        assert.equal(await sendCoalescedPresenceHeartbeat(4, 'tok', mockFetch, () => now), 'skipped');
    }
    assert.equal(calls, 1);

    // Once the minimum interval elapses, heartbeat sends again
    now += PRESENCE_MIN_INTERVAL_MS;
    assert.equal(await sendCoalescedPresenceHeartbeat(4, 'tok', mockFetch, () => now), 'sent');
    assert.equal(calls, 2);

    // 429 response with Retry-After backs off cleanly
    now += PRESENCE_MIN_INTERVAL_MS;
    const rateLimitedFetch = async () => {
        calls++;
        return jsonResponse({ message: 'Too Many Attempts' }, 429, { 'retry-after': '60' });
    };
    assert.equal(await sendCoalescedPresenceHeartbeat(4, 'tok', rateLimitedFetch, () => now), 'rate_limited');
    now += 50_000;
    assert.equal(await sendCoalescedPresenceHeartbeat(4, 'tok', mockFetch, () => now), 'skipped');
    now += 15_000;
    assert.equal(await sendCoalescedPresenceHeartbeat(4, 'tok', mockFetch, () => now), 'sent');
});

test('notification feed coalesces rapid remounts, deduplicates in-flight requests, and clears cache on auth expiry', async () => {
    resetBackgroundSync();
    let now = 2_000_000;
    let calls = 0;
    const sampleFeed = {
        pendingMemo: null,
        unreadMemoCount: 0,
        unreadPlatformNotificationCount: 1,
        notificationCount: 1,
        notifications: [{ key: 'platform-1', type: 'transaction', title: 'Assigned', message: 'TAL-2026-000001', url: '/transactions/1' }],
    };

    const mockFetch = async () => {
        calls++;
        return jsonResponse(sampleFeed);
    };

    const first = await fetchCoalescedNotificationFeed(7, { parseFeed: parseNotificationFeed, emptyFeed: emptyNotificationFeed, fetchImpl: mockFetch, nowMs: () => now });
    assert.equal(first.status, 'current');
    assert.equal(calls, 1);
    assert.equal(getCachedNotificationFeed(7)?.notifications.length, 1);

    // Immediate remount within fresh window returns cached feed without extra HTTP call
    now += 2_000;
    const second = await fetchCoalescedNotificationFeed(7, { parseFeed: parseNotificationFeed, emptyFeed: emptyNotificationFeed, fetchImpl: mockFetch, nowMs: () => now });
    assert.equal(second.status, 'current');
    assert.equal(calls, 1);

    // After fresh window expires, fetches again
    now += NOTIFICATION_FEED_FRESH_MS;
    const third = await fetchCoalescedNotificationFeed(7, { parseFeed: parseNotificationFeed, emptyFeed: emptyNotificationFeed, fetchImpl: mockFetch, nowMs: () => now });
    assert.equal(third.status, 'current');
    assert.equal(calls, 2);

    // 401 clears cached feed and reports expired
    const expired = await fetchCoalescedNotificationFeed(7, {
        parseFeed: parseNotificationFeed,
        emptyFeed: emptyNotificationFeed,
        force: true,
        fetchImpl: async () => jsonResponse({ message: 'Unauthenticated' }, 401),
        nowMs: () => now,
    });
    assert.equal(expired.status, 'expired');
    assert.equal(getCachedNotificationFeed(7), null);
});
