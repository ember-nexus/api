<?php

declare(strict_types=1);

namespace App\Attribute;

use Attribute;

/**
 * The endpoint returns geometries in the format which the client prefers, `Prefer: geometry=wkt` or
 * `Prefer: geometry=geojson` (RFC 7240), see {@see \App\Service\ResponsePreferenceService}. The ETag of such endpoints
 * names the format if it is not the default one, and responses vary by `Prefer`.
 */
#[Attribute(Attribute::TARGET_METHOD)]
readonly class EndpointSupportsGeometryPreference
{
}
