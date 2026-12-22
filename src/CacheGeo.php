<?php

declare(strict_types=1);

namespace TriCoreDb;

use TriCoreDb\Internal\Wire;

/**
 * Builders for the centre and shape a {@see Client::cacheGeoSearch()} takes.
 *
 * The centre is an existing member ({@see self::member()}) or an explicit point
 * ({@see self::point()}); the shape is a circle ({@see self::radius()}) or an
 * axis-aligned box ({@see self::box()}).
 */
final class CacheGeo
{
    private function __construct()
    {
    }

    /**
     * Search around an existing member of the set.
     *
     * @return array<string, mixed>
     */
    public static function member(string|Bytes $member): array
    {
        return ['Member' => Wire::argument($member, 'member')];
    }

    /**
     * Search around an explicit point.
     *
     * @return array<string, mixed>
     */
    public static function point(float $lon, float $lat): array
    {
        return ['Point' => ['lon' => $lon, 'lat' => $lat]];
    }

    /**
     * A circle of `$radiusM` metres.
     *
     * @return array<string, mixed>
     */
    public static function radius(float $radiusM): array
    {
        return ['Radius' => ['radius_m' => $radiusM]];
    }

    /**
     * An axis-aligned box `$widthM` by `$heightM` metres, centred on the search
     * point.
     *
     * @return array<string, mixed>
     */
    public static function box(float $widthM, float $heightM): array
    {
        return ['Box' => ['width_m' => $widthM, 'height_m' => $heightM]];
    }
}
