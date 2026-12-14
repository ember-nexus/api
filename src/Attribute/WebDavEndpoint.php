<?php

declare(strict_types=1);

namespace App\Attribute;

use Attribute;

/**
 * Marks a WebDAV endpoint: the path of the request is resolved before the controller runs, see
 * WebDavPathControllerEventListener.
 */
#[Attribute(Attribute::TARGET_METHOD)]
readonly class WebDavEndpoint
{
}
