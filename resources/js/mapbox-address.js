// Only the confirmed selection may populate fields that are saved by the CRM.
export async function searchMapbox(query, token, signal, selectedId = null) {
    const url = new URL('https://api.mapbox.com/search/geocode/v6/forward');
    url.search = new URLSearchParams({
        access_token: token, q: query, format: 'v5', language: 'fr', country: 'fr',
        autocomplete: 'true', limit: '5', permanent: String(selectedId !== null),
    });
    const requestSignal = AbortSignal.any && AbortSignal.timeout
        ? AbortSignal.any([signal, AbortSignal.timeout(10000)]) : signal;
    const response = await fetch(url, { signal: requestSignal, cache: 'no-store', referrerPolicy: 'strict-origin' });
    if (!response.ok) throw new Error('Recherche d’adresse indisponible.');
    const { features } = await response.json();
    const candidates = features.filter(({ id, place_name, center }) =>
        typeof id === 'string' && id && typeof place_name === 'string' && place_name.trim()
        && Array.isArray(center) && Number.isFinite(center[0]) && Number.isFinite(center[1])
        && Math.abs(center[0]) <= 180 && Math.abs(center[1]) <= 90 && (center[0] || center[1]));
    if (selectedId === null) return candidates;
    const selected = candidates.find(({ id }) => id === selectedId);
    if (!selected) throw new Error('Adresse non confirmée. Veuillez relancer la recherche.');
    return selected;
}

const bindings = new WeakMap();

export function bindMapboxAddress({ addressInput, latInput, lngInput, token, departmentCodeInput, extractDepartmentCode, onClear, onSelect }) {
    // The edit dialogs reuse the same inputs for different records.
    bindings.get(addressInput)?.();
    const list = addressInput.parentElement.querySelector('.gc-mapbox-suggestions') || document.createElement('div');
    if (!list.parentElement) addressInput.parentElement.appendChild(list);
    list.className = 'gc-mapbox-suggestions hidden';
    list.setAttribute('aria-live', 'polite');
    let timer;
    let controller;
    const hide = () => {
        list.replaceChildren();
        list.classList.add('hidden');
    };
    const show = (message) => {
        list.textContent = message;
        list.classList.remove('hidden');
    };
    const reset = () => {
        clearTimeout(timer);
        controller?.abort();
        addressInput.setCustomValidity('');
        hide();
    };
    const input = () => {
        reset();
        latInput.value = lngInput.value = '';
        if (departmentCodeInput) departmentCodeInput.value = '';
        onClear?.();
        const query = addressInput.value.trim();
        if (query.length < 3) return;
        controller = new AbortController();
        const { signal } = controller;
        const current = () => !signal.aborted && addressInput.value.trim() === query;
        const select = async (id) => {
            if (!current()) return;
            show('Vérification de l’adresse…');
            addressInput.setCustomValidity('Vérification de l’adresse en cours.');
            let result;
            try {
                result = await searchMapbox(query, token, signal, id);
            } catch {
                if (!current()) return;
                const message = 'Adresse non confirmée. Veuillez relancer la recherche.';
                addressInput.setCustomValidity(message);
                show(message);
                return;
            }
            if (!current()) return;
            addressInput.value = result.place_name;
            [lngInput.value, latInput.value] = result.center;
            if (departmentCodeInput) departmentCodeInput.value = extractDepartmentCode(result);
            addressInput.setCustomValidity('');
            hide();
            onSelect?.(result);
            window.TechCalendarForms?.refresh(addressInput.form);
        };
        timer = setTimeout(async () => {
            try {
                const features = await searchMapbox(query, token, signal);
                if (!current() || !features.length) return;
                for (const feature of features) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'gc-mapbox-item';
                    button.textContent = feature.place_name;
                    button.addEventListener('click', () => select(feature.id), { once: true });
                    list.appendChild(button);
                }
                list.classList.remove('hidden');
            } catch {
                if (current()) show('Recherche d’adresse momentanément indisponible.');
            }
        }, 280);
    };
    addressInput.addEventListener('input', input);
    bindings.set(addressInput, () => {
        reset();
        addressInput.removeEventListener('input', input);
    });
}
