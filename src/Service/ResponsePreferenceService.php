<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Schema\GeoValueConverter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The preferences of the client for the current response, sent with the header `Prefer` (RFC 7240). Only the
 * preference `geometry` changes responses (`orphans` is read by the delete endpoint itself): `geometry=wkt` returns all geometries of the response as WKT, `geometry=geojson`
 * (the default) as GeoJSON. The preference applies to the whole response and only to endpoints with
 * {@see \App\Attribute\EndpointSupportsGeometryPreference}; unknown preferences and values are ignored, as RFC 7240
 * demands.
 */
class ResponsePreferenceService implements ResetInterface
{
    public const string PREFERENCE_GEOMETRY = 'geometry';
    /** the names which can be appended to ETags, `min` is the reduced view of schema related nodes, see EtagService */
    public const array ETAG_VARIANTS = [GeoValueConverter::FORMAT_WKT, 'min'];

    private string $geometryFormat = GeoValueConverter::FORMAT_GEOJSON;
    private bool $geometryPreferenceApplied = false;

    public function applyFromRequest(Request $request): void
    {
        $preferences = self::parse(implode(',', $request->headers->all('Prefer')));
        $geometry = $preferences[self::PREFERENCE_GEOMETRY] ?? null;
        if (null !== $geometry && in_array($geometry, GeoValueConverter::FORMATS, true)) {
            $this->geometryFormat = $geometry;
            $this->geometryPreferenceApplied = true;
        }
    }

    public function reset(): void
    {
        $this->geometryFormat = GeoValueConverter::FORMAT_GEOJSON;
        $this->geometryPreferenceApplied = false;
    }

    public function getGeometryFormat(): string
    {
        return $this->geometryFormat;
    }

    /**
     * @return string|null the value of the header `Preference-Applied`, null if no preference was applied
     */
    public function getPreferenceApplied(): ?string
    {
        return $this->geometryPreferenceApplied ? sprintf('%s=%s', self::PREFERENCE_GEOMETRY, $this->geometryFormat) : null;
    }

    /**
     * The names of the formats which differ from the default, sorted. They are appended to the ETag, as the
     * representation differs, e.g. `abc-wkt`.
     *
     * @return list<string>
     */
    public function getEtagVariants(): array
    {
        $variants = [];
        if (GeoValueConverter::FORMAT_GEOJSON !== $this->geometryFormat) {
            $variants[] = $this->geometryFormat;
        }
        sort($variants);

        return $variants;
    }

    /**
     * Parses the preferences of `Prefer` headers, e.g. `respond-async, geometry=wkt; foo=bar`. Parameters of a
     * preference are ignored, and only the first instance of a preference counts.
     *
     * @return array<string, string> lowercase name => value, an empty string for preferences without value
     */
    public static function parse(string $header): array
    {
        $preferences = [];
        foreach (explode(',', $header) as $rawPreference) {
            $rawPreference = trim(explode(';', $rawPreference, 2)[0]);
            if ('' === $rawPreference) {
                continue;
            }
            $parts = explode('=', $rawPreference, 2);
            $name = strtolower(trim($parts[0]));
            if ('' === $name || array_key_exists($name, $preferences)) {
                continue;
            }
            $preferences[$name] = strtolower(trim(trim($parts[1] ?? ''), '"'));
        }

        return $preferences;
    }
}
