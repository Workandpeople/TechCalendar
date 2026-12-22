async function request(path, params, signal) {
    const url = new URL(path, 'https://api.mapbox.com');
    url.search = new URLSearchParams(params);
    const response = await fetch(url, { signal, headers: { Accept: 'application/json' } });
    return { response, data: await response.json() };
}

window.crmMaps = {
    gl: window.mapboxgl,
    provider: 'mapbox',
    style: (theme) => 'mapbox://styles/mapbox/' + (theme === 'light' ? 'light-v11' : 'streets-v12'),
    search(query, token, { limit = 5, signal, types } = {}) {
        return request('/geocoding/v5/mapbox.places/' + encodeURIComponent(query) + '.json', {
            access_token: token, autocomplete: 'true', language: 'fr', country: 'fr', limit,
            ...(types ? { types } : {}),
        }, signal);
    },
    directions(from, to, token, signal) {
        return request('/directions/v5/mapbox/driving/' + [from.lng, from.lat].join(',') + ';' + [to.lng, to.lat].join(','), {
            access_token: token, geometries: 'geojson', overview: 'full',
        }, signal);
    },
};
