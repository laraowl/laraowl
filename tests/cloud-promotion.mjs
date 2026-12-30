import assert from 'node:assert/strict';
import test from 'node:test';
import {
    cloudLink,
    dismissPromotion,
    isDismissed,
    subscribeToDismissal,
} from '../resources/js/lib/cloud-promotion.ts';

test('all trial links go directly to signup with static attribution only', () => {
    for (const placement of ['dashboard', 'storage', 'settings']) {
        const url = new URL(cloudLink(placement));
        assert.equal(
            url.origin + url.pathname,
            'https://app.laraowl.com/register',
        );
        assert.deepEqual(Object.fromEntries(url.searchParams), {
            utm_source: 'community',
            utm_medium: 'referral',
            utm_campaign: 'cloud_trial',
            utm_content: placement + '_trial',
        });
        const info = new URL(cloudLink(placement, 'details'));
        assert.equal(
            info.origin + info.pathname,
            'https://laraowl.com/pricing/',
        );
        assert.equal(
            info.searchParams.get('utm_content'),
            placement + '_details',
        );
    }
});

test('dismissal follows one account across pages, tabs and reloads', async () => {
    const data = new Map();
    globalThis.window = new EventTarget();
    globalThis.localStorage = {
        getItem: (key) => data.get(key),
        setItem: (key, value) => data.set(key, value),
    };
    let changes = 0;
    const unsubscribe = subscribeToDismissal(() => changes++);
    try {
        assert.equal(isDismissed(1), false);
        dismissPromotion(1);
        assert.equal(isDismissed(1), true);
        assert.equal(isDismissed(2), false);
        assert.equal(changes, 1);
        const fresh =
            await import('../resources/js/lib/cloud-promotion.ts?reload');
        assert.equal(fresh.isDismissed(1), true);
        window.dispatchEvent(new Event('storage'));
        assert.equal(changes, 2);
        unsubscribe();
        window.dispatchEvent(new Event('storage'));
        assert.equal(changes, 2);
        delete globalThis.localStorage;
        assert.equal(isDismissed(3), false);
        dismissPromotion(3);
        assert.equal(isDismissed(3), true);
    } finally {
        unsubscribe();
        delete globalThis.window;
        delete globalThis.localStorage;
    }
});
