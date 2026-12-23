<?php

namespace App\Services;

final class MapboxAccess
{
    public static function serverToken(): string
    {
        // Existing installations may still use one public key for both clients.
        return (string) (config('services.mapbox.server_token') ?: config('services.mapbox.token'));
    }
}
