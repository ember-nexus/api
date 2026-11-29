<?php

declare(strict_types=1);

namespace App\Attribute;

use Attribute;

/**
 * Marks an endpoint as an instance feature which requires a capability, e.g. `index.manage`. Requests which do not
 * have the capability in their effective capabilities (the capabilities of the token, limited to the capabilities the
 * user currently holds) are answered with 403.
 *
 * Can be repeated; all given capabilities are required.
 */
#[Attribute(Attribute::TARGET_ALL | Attribute::IS_REPEATABLE)]
readonly class RequiresCapability
{
    public function __construct(
        private string $capability,
    ) {
    }

    public function getCapability(): string
    {
        return $this->capability;
    }
}
