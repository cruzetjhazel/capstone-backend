<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class TravelZone
{
    // PSGC codes. Keep in sync with CreateBookingRequest and src/data/coverage.ts.
    private const SORSOGON = '0506200000';
    private const BULAN = '0506203000';
    private const NEARBY = ['0506209000', '0506210000', '0506205000', '0506202000', '0506212000'];

    public const LABELS = [
        'bulan' => 'Bulan',
        'nearby' => 'Nearby municipalities (Irosin, Juban, Casiguran, Barcelona, Matnog)',
        'rest_of_sorsogon' => 'Rest of Sorsogon',
        'other_bicol' => 'Other Bicol provinces',
        'outside_bicol' => 'Outside Bicol',
    ];

    /** Zones a photographer can set a fee for, based on the coverage area they chose. */
    public static function forCoverage(?string $coverage): array
    {
        return match ($coverage) {
            'bulan_only' => ['bulan'],
            'bulan_nearby' => ['bulan', 'nearby'],
            'anywhere_sorsogon' => ['bulan', 'nearby', 'rest_of_sorsogon'],
            'travel_outside_sorsogon' => ['bulan', 'nearby', 'rest_of_sorsogon', 'other_bicol'],
            default => array_keys(self::LABELS),
        };
    }

    /** The zone of a booking location. Null = studio (no travel fee). */
    public static function resolve(?string $locationType, $provinceId, $cityId): ?string
    {
        if (! $locationType || $locationType === 'studio') {
            return null;
        }
        if ($locationType === 'outside_bicol') {
            return 'outside_bicol';
        }
        if (! $provinceId) {
            return null;
        }

        $province = DB::table('location_provinces')->where('id', $provinceId)->value('psgc_code');
        if ($province !== self::SORSOGON) {
            return 'other_bicol';
        }

        $city = $cityId ? DB::table('location_cities_municipalities')->where('id', $cityId)->value('psgc_code') : null;
        if ($city === self::BULAN) {
            return 'bulan';
        }

        return in_array($city, self::NEARBY, true) ? 'nearby' : 'rest_of_sorsogon';
    }
}