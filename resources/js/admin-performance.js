export async function measurePage(fetchPage, url, json, { now = () => performance.now(), timeout = 10000 } = {}) {
    const control = new AbortController();
    const timer = setTimeout(() => control.abort(), timeout);
    const started = now();

    try {
        const response = await fetchPage(url, {
            method: 'GET',
            cache: 'no-store',
            credentials: 'same-origin',
            redirect: 'manual',
            headers: { Accept: json ? 'application/json' : 'text/html' },
            signal: control.signal,
        });
        const headers = Math.round(now() - started);
        if (response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)) {
            return { text: 'Redirection non suivie', stop: true };
        }

        if (response.body) {
            // Read the transfer without retaining the page or running its scripts.
            const reader = response.body.getReader();
            try {
                while (!(await reader.read()).done) { /* drain */ }
            } finally {
                reader.releaseLock();
            }
        }
        const total = Math.round(now() - started);

        return {
            text: `HTTP ${response.status} · en-têtes ${headers} ms · réponse complète ${total} ms`,
            stop: response.status >= 500 || [401, 403, 429].includes(response.status),
        };
    } catch {
        return { text: control.signal.aborted ? 'Délai dépassé' : 'Erreur réseau', stop: true };
    } finally {
        clearTimeout(timer);
    }
}

if (typeof document !== 'undefined') {
    const panel = document.querySelector('[data-performance-probes]');
    if (panel) {
        const run = panel.querySelector('[data-performance-run]');
        const status = panel.querySelector('[data-performance-status]');
        const probes = [...panel.querySelectorAll('[data-performance-probe]')];
        run.hidden = false;
        run.disabled = false;
        run.addEventListener('click', async () => {
            if (run.disabled) return;
            run.disabled = true;
            try {
                for (const probe of probes) probe.querySelector('[data-performance-result]').textContent = 'Non testé';

                for (const [index, probe] of probes.entries()) {
                    status.textContent = `Test ${index + 1} sur ${probes.length}…`;
                    const url = new URL(probe.dataset.performanceProbe, window.location.origin);
                    if (url.origin !== window.location.origin) {
                        status.textContent = 'Test interrompu : page hors CRM.';
                        return;
                    }

                    const result = await measurePage(window.fetch.bind(window), url, probe.dataset.probeJson === '1');
                    probe.querySelector('[data-performance-result]').textContent = result.text;
                    if (result.stop) {
                        status.textContent = 'Test interrompu pour ne pas ajouter de charge inutile.';
                        return;
                    }
                    if (index < probes.length - 1) await new Promise(resolve => setTimeout(resolve, 350));
                }
                status.textContent = 'Test terminé.';
            } finally {
                run.disabled = false;
            }
        });
    }
}
