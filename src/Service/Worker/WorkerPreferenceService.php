<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Service\ResponsePreferenceService;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The preference `workers=deferred` of the header `Prefer`: the client asks to match workers later, from the queue,
 * instead of during the request. The response names it in `Preference-Applied` if it was honoured.
 */
class WorkerPreferenceService implements ResetInterface
{
    public const string PREFERENCE = 'workers';
    public const string VALUE_DEFERRED = 'deferred';

    private bool $applied = false;

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function reset(): void
    {
        $this->applied = false;
    }

    public function isDeferredRequested(): bool
    {
        $request = $this->requestStack->getMainRequest();
        if (null === $request) {
            return false;
        }
        $preferences = ResponsePreferenceService::parse(implode(',', $request->headers->all('Prefer')));

        return self::VALUE_DEFERRED === ($preferences[self::PREFERENCE] ?? null);
    }

    public function markApplied(): void
    {
        $this->applied = true;
    }

    /**
     * @return string|null the preference for `Preference-Applied`, null if matching was not deferred
     */
    public function getPreferenceApplied(): ?string
    {
        return $this->applied ? self::PREFERENCE.'='.self::VALUE_DEFERRED : null;
    }
}
