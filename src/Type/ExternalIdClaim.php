<?php

declare(strict_types=1);

namespace App\Type;

use App\Exception\ProblemJsonException;

/**
 * The reservation of an external id for an element which is about to be created.
 */
final readonly class ExternalIdClaim
{
    /**
     * @param Uuid|null                 $elementId the id which the new element gets; if the claim failed, the id of the
     *                                             element which has the external id already, if there is one
     * @param ProblemJsonException|null $refusal   why the element must not be created
     */
    public function __construct(
        public ExternalId $externalId,
        public ?Uuid $elementId,
        public ?ProblemJsonException $refusal = null,
    ) {
    }
}
