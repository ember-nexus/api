<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Exception\NfcKeyCollisionException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Helper\NfcHelper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Every string which is written to an element is stored in Unicode normalization form C (NFC), so that visually equal
 * input of different systems (e.g. the decomposed form of macOS) is stored, compared and indexed identically. This
 * runs before all other listeners, so they only ever see NFC. Strings which are not valid UTF-8 are left as they are. Keys which collide after the
 * normalization are rejected with a 400, so no value is dropped silently.
 */
class NfcElementPropertyChangeEventListener
{
    public function __construct(
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    #[AsEventListener(priority: 90)]
    public function onElementPropertyChangeEvent(ElementPropertyChangeEvent $event): void
    {
        try {
            /** @var array<string, mixed> $normalized */
            $normalized = NfcHelper::normalizeArray($event->getChangedProperties());
        } catch (NfcKeyCollisionException $exception) {
            throw $this->client400BadContentExceptionFactory->createFromDetail($exception->getMessage(), $exception);
        }
        $event->setChangedProperties($normalized);
    }
}
