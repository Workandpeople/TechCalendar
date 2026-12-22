const host = 'https://data.geopf.fr';

export function style(theme) {
    return {
        version: 8,
        sources: {
            plan: {
                type: 'raster', tileSize: 256, minzoom: 0, maxzoom: 19,
                tiles: [host + '/wmts?SERVICE=WMTS&REQUEST=GetTile&VERSION=1.0.0&LAYER=GEOGRAPHICALGRIDSYSTEMS.PLANIGNV2&STYLE=normal&FORMAT=image%2Fpng&TILEMATRIXSET=PM&TILEMATRIX={z}&TILEROW={y}&TILECOL={x}'],
                attribution: '<a href="https://www.ign.fr/" target="_blank" rel="noopener">© IGN</a> · Plan IGN',
            },
        },
        layers: [
            { id: 'background', type: 'background', paint: { 'background-color': '#edf2f6' } },
            { id: 'plan', type: 'raster', source: 'plan', paint: {
                'raster-saturation': theme === 'light' ? -0.65 : -0.1,
                'raster-contrast': theme === 'light' ? -0.1 : 0,
            } },
        ],
    };
}

async function request(path, params, signal) {
    const url = new URL(path, host);
    url.search = new URLSearchParams(params);
    const controller = new AbortController();
    const abort = () => controller.abort();
    signal?.throwIfAborted();
    signal?.addEventListener('abort', abort, { once: true });
    const timer = setTimeout(abort, 8000);
    try {
        const response = await fetch(url, {
            signal: controller.signal, credentials: 'omit', redirect: 'error', referrerPolicy: 'no-referrer',
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) throw new Error('Cartographie indisponible (' + response.status + ')');
        return { response, data: await response.json() };
    } finally {
        clearTimeout(timer);
        signal?.removeEventListener('abort', abort);
    }
}

const validPoint = p => Array.isArray(p) && Number.isFinite(p[0]) && Number.isFinite(p[1])
    && Math.abs(p[0]) <= 180 && Math.abs(p[1]) <= 90 && (p[0] !== 0 || p[1] !== 0);

export async function search(query, _token, { limit = 5, signal } = {}) {
    const { response, data } = await request('/geocodage/search', {
        q: query.trim(), index: 'address', autocomplete: 1, limit,
    }, signal);
    const features = (data.features ?? []).flatMap(item => {
        const p = item?.properties;
        const center = item?.geometry?.coordinates;
        if (!validPoint(center) || !p?.label || !/^\d{5}$/.test(p.postcode)) return [];
        const type = p.type === 'municipality' ? 'place' : 'address';
        return [{
            id: type + '.ign_' + p.id, place_type: [type], place_name: p.label, text: p.name, center,
            context: [{ id: 'postcode.ign', text: p.postcode }, { id: 'place.ign', text: p.city }],
        }];
    });
    return { response, data: { features } };
}

// Space out simultaneous route requests when the planning compares multiple technicians.
let nextRoute = Promise.resolve();
export async function directions(from, to, _token, signal) {
    const points = [from, to].map(p => [Number(p.lng), Number(p.lat)]);
    if (!points.every(validPoint)) throw new Error('Coordonnées invalides');
    const slot = nextRoute;
    nextRoute = slot.then(() => signal?.aborted ? undefined : new Promise(resolve => setTimeout(resolve, 125)));
    await slot;
    const { response, data } = await request('/navigation/itineraire', {
        resource: 'bdtopo-osrm', profile: 'car', optimization: 'fastest',
        start: points[0].join(','), end: points[1].join(','), getSteps: 'false',
        distanceUnit: 'meter', timeUnit: 'second', crs: 'EPSG:4326',
    }, signal);
    const { geometry, distance, duration } = data;
    if (geometry?.type !== 'LineString' || !Array.isArray(geometry.coordinates)
        || geometry.coordinates.length < 2 || !geometry.coordinates.every(validPoint)
        || !Number.isFinite(distance) || distance < 0 || !Number.isFinite(duration) || duration < 0) {
        throw new Error('Trajet incomplet');
    }
    return { response, data: { routes: [{ geometry, distance, duration }] } };
}
