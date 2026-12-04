<?php

declare(strict_types=1);

namespace App\EventSystem\RawValueToNormalizedValue\EventListener;

use App\EventSystem\RawValueToNormalizedValue\Event\RawValueToNormalizedValueEvent;
use App\Helper\Rfc3339Helper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class DateTimeRawValueToNormalizedValueEventListener
{
    #[AsEventListener(priority: 16)]
    public function onRawValueToNormalizedValueEvent(RawValueToNormalizedValueEvent $event): void
    {
        $rawValue = $event->getRawValue();
        if (!is_string($rawValue)) {
            return;
        }
        if (
            strlen($rawValue) < 18
            || strlen($rawValue) > 25
        ) {
            return;
        }
        $possibleDate = Rfc3339Helper::parse($rawValue);
        if (null === $possibleDate) {
            return;
        }
        $event->setNormalizedValue($possibleDate);
        $event->stopPropagation();
    }
}
