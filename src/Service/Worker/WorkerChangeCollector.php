<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Type\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Remembers what a write request sets, between the validation of the properties (where the request is known: its
 * changes and the stored state before it) and the flush of the element manager (where the element is persisted and
 * lifecycle events are emitted). Entries live for the request; elements which are written several times keep the
 * earliest `previous` and the union of the changes.
 */
class WorkerChangeCollector implements ResetInterface
{
    /** @var array<string, array{changes: array<string, mixed>, previous: array<string, mixed>|null}> */
    private array $entries = [];

    public function reset(): void
    {
        $this->entries = [];
    }

    /**
     * @param array<string, mixed>      $changes  the properties which the request sets
     * @param array<string, mixed>|null $previous the stored properties before the request, null for new elements
     */
    public function record(Uuid $elementId, array $changes, ?array $previous): void
    {
        $key = $elementId->toString();
        if (!array_key_exists($key, $this->entries)) {
            $this->entries[$key] = ['changes' => $changes, 'previous' => $previous];

            return;
        }
        $this->entries[$key]['changes'] = [...$this->entries[$key]['changes'], ...$changes];
    }

    /**
     * Returns and forgets the entry of the element.
     *
     * @return array{changes: array<string, mixed>, previous: array<string, mixed>|null}|null
     */
    public function take(Uuid $elementId): ?array
    {
        $key = $elementId->toString();
        $entry = $this->entries[$key] ?? null;
        unset($this->entries[$key]);

        return $entry;
    }
}
