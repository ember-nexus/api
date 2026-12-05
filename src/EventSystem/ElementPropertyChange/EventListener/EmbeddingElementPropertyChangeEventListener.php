<?php

declare(strict_types=1);

namespace App\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Embedding\EmbeddingQueueService;
use App\Service\Embedding\EmbeddingSourceService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaService;
use App\Type\Embedding\EmbeddingSourceText;
use App\Type\Schema\SchemaDefinition;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Vector properties with an `embedding` are calculated by the API from a text, which their source expression returns:
 *
 * - Requests can not write them.
 * - After the write was validated, the texts of the element before and after the write are compared. A changed (or new)
 *   text marks the element, it is announced in the queue `EMBEDDING` once it is written, and the background job
 *   `cron:calculate-embeddings` replaces the vector later on. Until then the previous vector stays, new elements have
 *   none.
 * - No text (`null` or an empty string) removes the vector right away.
 * - A failing source is logged and changes nothing.
 */
class EmbeddingElementPropertyChangeEventListener
{
    public function __construct(
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
        private EmbeddingSourceService $embeddingSourceService,
        private EmbeddingQueueService $embeddingQueueService,
        private LoggerInterface $logger,
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    private function getSchema(ElementPropertyChangeEvent $event): ?SchemaDefinition
    {
        if (in_array($event->getLabelOrType(), BuiltInSchemaProvider::MANAGED_LABELS, true)) {
            return null;
        }

        return $this->schemaService->getEffective($event->getLabelOrType());
    }

    /**
     * Runs before the properties are validated against the schema, so that the reason is named.
     */
    #[AsEventListener(priority: -5)]
    public function rejectWritesOfEmbeddings(ElementPropertyChangeEvent $event): void
    {
        $schema = $this->getSchema($event);
        if (null === $schema) {
            return;
        }
        foreach ($this->embeddingSourceService->getEmbeddings($schema) as $name => $embedding) {
            if (array_key_exists($name, $event->getChangedProperties())) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The property '%s' is managed by the embedding provider '%s' and can not be written, it is calculated from the element.", $name, $embedding['provider']));
            }
        }
    }

    /**
     * Runs after the rules, i.e. only for writes which are valid.
     */
    #[AsEventListener(priority: -20)]
    public function detectChangedTexts(ElementPropertyChangeEvent $event): void
    {
        $schema = $this->getSchema($event);
        $elementId = $event->getElementId();
        if (null === $schema || null === $elementId || [] === $this->embeddingSourceService->getEmbeddings($schema)) {
            return;
        }
        $changes = $event->getChangedProperties();
        // PUT resets the properties to null before
        /** @var array<string, mixed> $properties */
        $properties = array_filter($event->getElement()?->getProperties() ?? [], static fn (mixed $value): bool => null !== $value);
        /** @psalm-suppress MixedAssignment */
        foreach ($changes as $name => $value) {
            if (null === $value) {
                unset($properties[$name]);
                continue;
            }
            $properties[$name] = $value;
        }
        $previousProperties = $event->getPreviousProperties();
        $texts = $this->embeddingSourceService->evaluate($schema, $properties);
        $previousTexts = null === $previousProperties ? [] : $this->embeddingSourceService->evaluate($schema, $previousProperties);

        $changed = false;
        foreach ($texts as $name => $text) {
            if ($text->isError()) {
                $this->logger->warning('The source of an embedding failed, the vector is not changed.', ['type' => $schema->getName(), 'property' => $name, 'element' => $elementId->toString(), 'error' => $text->error]);
                continue;
            }
            if (!$text->hasText()) {
                if (array_key_exists($name, $properties)) {
                    $changes[$name] = null;
                    $changed = true;
                }
                continue;
            }
            $previousText = $previousTexts[$name] ?? EmbeddingSourceText::none();
            // a missing vector is calculated again on every write, e.g. after the provider failed before
            if (null === $previousProperties || !$text->equals($previousText) || !array_key_exists($name, $properties)) {
                $this->embeddingQueueService->markForCalculation($elementId);
            }
        }
        if ($changed) {
            $event->setChangedProperties($changes);
        }
    }
}
