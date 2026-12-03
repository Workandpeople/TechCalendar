<?php

namespace App\Support;

use Illuminate\Support\Str;

final class LotBeneficiaryName
{
    /** @return array{string, ?int} */
    public static function splitNumber(string $surname): array
    {
        $surname = Str::squish($surname);

        return preg_match('/^(.+) ([12])$/D', $surname, $match)
            ? [$match[1], (int) $match[2]]
            : [$surname, null];
    }

    public static function normalize(string $value): string
    {
        return Str::lower(Str::squish(Str::ascii($value)));
    }
}
