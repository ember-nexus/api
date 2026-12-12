<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use App\Type\Uuid;

/**
 * @param string $segment          the canonical, generated segment
 * @param string $requestedSegment the (decoded, NFC normalized) segment the request used; differs from `segment` if an
 *                                 alternative or outdated form was requested
 */
final readonly class WebDavPathElement
{
    public function __construct(
        public Uuid $id,
        public WebDavNodeKind $kind,
        public string $segment,
        public string $requestedSegment,
    ) {
    }
}
