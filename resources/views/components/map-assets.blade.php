@once
    <script>window.crmMapsEnabled = @json(\App\Services\IgnGeography::enabled() || filled(config('services.mapbox.token')));</script>
    @if (\App\Services\IgnGeography::enabled())
        @vite('resources/js/ign-maps.js')
    @elseif (filled(config('services.mapbox.token')))
        <link href="https://api.mapbox.com/mapbox-gl-js/v3.6.0/mapbox-gl.css" rel="stylesheet">
        <script src="https://api.mapbox.com/mapbox-gl-js/v3.6.0/mapbox-gl.js"></script>
        @vite('resources/js/mapbox-maps.js')
    @endif
@endonce
