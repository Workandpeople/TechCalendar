// Share only a change signal. Each tab reloads its own authorized totals.
export function bindCounterUpdates(root, browser, key, events, refresh) {
    const changed = () => {
        try { browser.localStorage.setItem(key, String(Date.now())); } catch { /* Local refresh still works. */ }
        return refresh();
    };
    for (const event of events) root.addEventListener(event, changed);
    browser.addEventListener('storage', event => { if (event.key === key) return refresh(); });
    return changed;
}

export function countRetryDelay(response) {
    const seconds = Number(response.headers?.get('Retry-After'));
    return Number.isSafeInteger(seconds) && seconds > 0 ? Math.min(seconds, 300) * 1000 : 60000;
}
