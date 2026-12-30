export type Placement = 'dashboard' | 'storage' | 'settings';

export function cloudLink(
    placement: Placement,
    action: 'trial' | 'details' = 'trial',
) {
    const url = new URL(
        action === 'trial'
            ? 'https://app.laraowl.com/register'
            : 'https://laraowl.com/pricing/',
    );
    url.search = new URLSearchParams({
        utm_source: 'community',
        utm_medium: 'referral',
        utm_campaign: 'cloud_trial',
        utm_content: placement + '_' + action,
    }).toString();

    return url.href;
}

// Keep the choice across navigation even when the browser blocks storage.
const dismissed = new Set<number>();
const key = (id: number) => 'laraowl:cloud-dismissed:' + id;

export function isDismissed(id: number) {
    if (dismissed.has(id)) {
        return true;
    }

    try {
        return localStorage.getItem(key(id)) === '1';
    } catch {
        return false;
    }
}

export function dismissPromotion(id: number) {
    dismissed.add(id);

    try {
        localStorage.setItem(key(id), '1');
    } catch {
        // The in-memory choice is still effective for this session.
    }

    window.dispatchEvent(new Event('laraowl:cloud-dismissed'));
}

export function subscribeToDismissal(refresh: () => void) {
    window.addEventListener('storage', refresh);
    window.addEventListener('laraowl:cloud-dismissed', refresh);

    return () => {
        window.removeEventListener('storage', refresh);
        window.removeEventListener('laraowl:cloud-dismissed', refresh);
    };
}
