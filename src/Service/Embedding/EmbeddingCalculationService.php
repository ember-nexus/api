<?php

declare(strict_types=1);

namespace App\Service\Embedding;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Exception\EmbeddingProviderException;
use App\Exception\QueueMessageDeferredException;
use App\Service\DerivedDataWriteService;
use App\Service\ElementManager;
use App\Service\Schema\SchemaService;
use App\Type\Embedding\EmbeddingSourceText;
use App\Type\Schema\SchemaDefinition;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmbeddingProviderConfiguration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Calculates the vectors of embeddings for the messages of the queue `EMBEDDING`, each `{"elementId": "<id>"}`:
 *
 * 1. The texts of the elements are evaluated, with the current data of the elements.
 * 2. The texts are sent to the embedding providers, several in one request if the provider supports batches.
 * 3. Each element is loaded again and its texts are evaluated again. Vectors whose text is unchanged are written, the
 *    others are skipped: the element changed in the meantime and was announced again. Writing a freshly loaded element
 *    keeps changes which were made while the providers were working.
 *
 * The requests to different providers run at the same time, see {@see EmbeddingProviderClient::embedConcurrently()}.
 * Failing sources are logged and change nothing. Failing providers fail the messages of their elements, which are
 * retried by the queue. Elements whose texts could not be sent are deferred to the next run, without counting a try:
 * a provider which rate limits is not asked again for the rest of the run, and requests are not started after the
 * deadline of the run. The other vectors of these elements are written nevertheless.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class EmbeddingCalculationService implements ResetInterface
{
    public const int MIN_QUEUE_BATCH_SIZE = 64;
    public const int MAX_QUEUE_BATCH_SIZE = 1024;

    /**
     * Providers which rate limited a request in this run.
     *
     * @var array<string, true>
     */
    private array $rateLimitedProviders = [];

    public function __construct(
        private ElementManager $elementManager,
        #[Autowire(lazy: true)]
        private SchemaService $schemaService,
        private EmbeddingSourceService $embeddingSourceService,
        private EmbeddingProviderClient $embeddingProviderClient,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private DerivedDataWriteService $derivedDataWriteService,
        private LoggerInterface $logger,
    ) {
    }

    public function reset(): void
    {
        $this->rateLimitedProviders = [];
    }

    /**
     * Number of queue messages which are worked on together: enough to fill the parallel requests of every provider
     * (`batchSize` x `concurrency`), within {@see self::MIN_QUEUE_BATCH_SIZE} and {@see self::MAX_QUEUE_BATCH_SIZE}.
     */
    public function getQueueBatchSize(): int
    {
        $size = self::MIN_QUEUE_BATCH_SIZE;
        foreach ($this->emberNexusConfiguration->getEmbeddingProviders() as $provider) {
            $size = max($size, $provider->getEffectiveBatchSize() * $provider->getEffectiveConcurrency());
        }

        return min($size, self::MAX_QUEUE_BATCH_SIZE);
    }

    /**
     * @param list<array<string, mixed>> $batch
     * @param int|null                   $deadline Unix timestamp after which no requests are started
     *
     * @return array<int, Throwable> the failures, by the index of the message in the batch; deferred messages have a
     *                               {@see QueueMessageDeferredException}
     *
     * @SuppressWarnings("PHPMD.NPathComplexity")
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function calculate(array $batch, ?int $deadline = null): array
    {
        $failures = [];
        /** @var array<string, list<int>> $messageIndices */
        $messageIndices = [];
        foreach ($batch as $index => $eventData) {
            $rawElementId = $eventData['elementId'] ?? null;
            if (!is_string($rawElementId) || !Uuid::isValid($rawElementId)) {
                $failures[$index] = new InvalidArgumentException(sprintf("Expected queue message to contain a valid 'elementId', got %s.", get_debug_type($rawElementId)));
                continue;
            }
            $messageIndices[Uuid::fromString($rawElementId)->toString()][] = $index;
        }

        /** @var list<array{elementId: string, property: string, provider: string, text: string}> $requests */
        $requests = [];
        /** @var array<string, true> $elementsToWrite */
        $elementsToWrite = [];
        foreach (array_keys($messageIndices) as $elementId) {
            try {
                foreach ($this->planElement($elementId) as $request) {
                    $requests[] = $request;
                }
                $elementsToWrite[$elementId] = true;
            } catch (Throwable $throwable) {
                $this->failMessages($failures, $messageIndices[$elementId], $throwable);
            }
        }

        [$vectors, $deferredElements] = $this->requestVectors($requests, $messageIndices, $failures, $deadline);

        foreach (array_keys($elementsToWrite) as $elementId) {
            try {
                $this->writeElement($elementId, $vectors[$elementId] ?? []);
            } catch (Throwable $throwable) {
                $this->failMessages($failures, $messageIndices[$elementId], $throwable);
            }
        }

        foreach (array_keys($deferredElements) as $elementId) {
            foreach ($messageIndices[$elementId] as $index) {
                $failures[$index] ??= new QueueMessageDeferredException(sprintf("The texts of element '%s' could not be sent to their embedding provider in this run.", $elementId));
            }
        }

        return $failures;
    }

    /**
     * @param array<int, Throwable> $failures
     * @param list<int>             $indices
     */
    private function failMessages(array &$failures, array $indices, Throwable $throwable): void
    {
        foreach ($indices as $index) {
            $failures[$index] = $throwable;
        }
    }

    /**
     * @return array{0: NodeElementInterface|RelationElementInterface, 1: SchemaDefinition, 2: array<string, EmbeddingSourceText>}|null null if
     *                                                                                                                                  the element
     *                                                                                                                                  or its
     *                                                                                                                                  embeddings
     *                                                                                                                                  are gone
     */
    private function loadElement(string $elementId): ?array
    {
        $element = $this->elementManager->getElement(Uuid::fromString($elementId));
        if (null === $element) {
            return null;
        }
        $type = $element instanceof NodeElementInterface ? $element->getLabel() : $element->getType();
        $schema = null === $type ? null : $this->schemaService->getEffective($type);
        if (null === $schema) {
            return null;
        }
        /** @var array<string, mixed> $properties */
        $properties = $element->getProperties();
        $texts = $this->embeddingSourceService->evaluate($schema, $properties);

        return [] === $texts ? null : [$element, $schema, $texts];
    }

    /**
     * @return list<array{elementId: string, property: string, provider: string, text: string}>
     */
    private function planElement(string $elementId): array
    {
        $loaded = $this->loadElement($elementId);
        if (null === $loaded) {
            return [];
        }
        [, $schema, $texts] = $loaded;
        $embeddings = $this->embeddingSourceService->getEmbeddings($schema);
        $requests = [];
        foreach ($texts as $property => $text) {
            if ($text->isError()) {
                $this->logger->error('The source of an embedding failed, the vector is not changed.', ['type' => $schema->getName(), 'property' => $property, 'element' => $elementId, 'error' => $text->error]);
                continue;
            }
            if (null === $text->text) {
                continue;
            }
            $requests[] = ['elementId' => $elementId, 'property' => $property, 'provider' => $embeddings[$property]['provider'], 'text' => $text->text];
        }

        return $requests;
    }

    /**
     * Returns the vectors by element and property, and the elements which are deferred.
     *
     * @param list<array{elementId: string, property: string, provider: string, text: string}> $requests
     * @param array<string, list<int>>                                                         $messageIndices
     * @param array<int, Throwable>                                                            $failures
     *
     * @return array{0: array<string, array<string, array{text: string, vector: list<float>}>>, 1: array<string, true>}
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    private function requestVectors(array $requests, array $messageIndices, array &$failures, ?int $deadline): array
    {
        /** @var array<string, list<array{elementId: string, property: string, provider: string, text: string}>> $requestsByProvider */
        $requestsByProvider = [];
        foreach ($requests as $request) {
            $requestsByProvider[$request['provider']][] = $request;
        }
        $deferredElements = [];
        /** @var list<array{provider: EmbeddingProviderConfiguration, texts: list<string>}> $jobs */
        $jobs = [];
        /** @var list<list<array{elementId: string, property: string, provider: string, text: string}>> $jobRequests */
        $jobRequests = [];
        foreach ($requestsByProvider as $providerName => $providerRequests) {
            $provider = $this->emberNexusConfiguration->getEmbeddingProvider($providerName);
            if (null === $provider) {
                $this->logger->error('An embedding references an embedding provider which is not configured, the vectors are not calculated.', ['provider' => $providerName, 'elements' => array_values(array_unique(array_column($providerRequests, 'elementId')))]);
                continue;
            }
            if (array_key_exists($providerName, $this->rateLimitedProviders)) {
                foreach ($providerRequests as $request) {
                    $deferredElements[$request['elementId']] = true;
                }
                continue;
            }
            foreach (array_chunk($providerRequests, $provider->getEffectiveBatchSize()) as $chunk) {
                $jobs[] = ['provider' => $provider, 'texts' => array_column($chunk, 'text')];
                $jobRequests[] = $chunk;
            }
        }

        $results = $this->embeddingProviderClient->embedConcurrently($jobs, $deadline);

        $vectors = [];
        foreach ($jobRequests as $jobIndex => $chunk) {
            $result = $results[$jobIndex] ?? null;
            if ($result instanceof EmbeddingProviderException && $result->isRateLimited()) {
                $providerName = $jobs[$jobIndex]['provider']->name;
                if (!array_key_exists($providerName, $this->rateLimitedProviders)) {
                    $this->logger->warning('An embedding provider rate limited a request, it is not asked again in this run.', ['provider' => $providerName, 'error' => $result->getMessage()]);
                }
                $this->rateLimitedProviders[$providerName] = true;
                $result = null;
            }
            if (null === $result) {
                foreach ($chunk as $request) {
                    $deferredElements[$request['elementId']] = true;
                }
                continue;
            }
            if ($result instanceof EmbeddingProviderException) {
                foreach ($chunk as $request) {
                    $this->failMessages($failures, $messageIndices[$request['elementId']], $result);
                }
                continue;
            }
            foreach ($chunk as $position => $request) {
                $vectors[$request['elementId']][$request['property']] = ['text' => $request['text'], 'vector' => $result[$position]];
            }
        }

        return [$vectors, $deferredElements];
    }

    /**
     * @param array<string, array{text: string, vector: list<float>}> $vectors
     */
    private function writeElement(string $elementId, array $vectors): void
    {
        $loaded = $this->loadElement($elementId);
        if (null === $loaded) {
            return;
        }
        [$element, $schema, $texts] = $loaded;
        $changed = false;
        foreach ($texts as $property => $text) {
            if ($text->isError()) {
                continue;
            }
            if (null === $text->text) {
                // no text, no vector; normally removed by the write which removed the text already
                if ($element->hasProperty($property) && null !== $element->getProperty($property)) {
                    $element->addProperty($property, null);
                    $changed = true;
                }
                continue;
            }
            $calculated = $vectors[$property] ?? null;
            if (null === $calculated || $calculated['text'] !== $text->text) {
                continue;
            }
            $element->addProperty($property, $calculated['vector']);
            $changed = true;
        }
        if (!$changed) {
            return;
        }
        $this->derivedDataWriteService->run(function () use ($element): void {
            try {
                $this->elementManager->merge($element);
                $this->elementManager->flush();
            } catch (Throwable $throwable) {
                $this->elementManager->clear();
                throw $throwable;
            }
        });
        $this->logger->info('Updated the embeddings of an element.', ['type' => $schema->getName(), 'element' => $elementId, 'properties' => array_keys($vectors)]);
    }
}
