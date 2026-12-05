<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Embedding;

use App\Exception\EmbeddingProviderException;
use App\Exception\QueueMessageDeferredException;
use App\Service\DerivedDataWriteService;
use App\Service\ElementManager;
use App\Service\Embedding\EmbeddingCalculationService;
use App\Service\Embedding\EmbeddingProviderClient;
use App\Service\Embedding\EmbeddingSourceService;
use App\Service\Schema\SchemaService;
use App\Type\Embedding\EmbeddingSourceText;
use App\Type\NodeElement;
use App\Type\Schema\SchemaDefinition;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmbeddingProviderConfiguration;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;

/**
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 */
#[Small]
#[CoversClass(EmbeddingCalculationService::class)]
class EmbeddingCalculationServiceTest extends TestCase
{
    private const string A = '02IiNr0GPRh8qI11qqd5gmiDJDW1RDIJ6shU3';
    private const string B = '02IiNr0GPRh8yeu4k5NbyGhla4mDL5NbcbpsV';
    private const string C = '02IiNr0GPRh971naZquHFfpuOO89XxD01he2z';

    /** @var array<string, array<string, mixed>> stored properties, by element id */
    private array $stored = [];
    /** @var list<array{0: string, 1: list<string>}> provider requests: provider name and texts */
    private array $requests = [];
    /** @var list<array<string, mixed>> properties of merged elements */
    private array $merged = [];
    /** @var list<bool> whether a merge happened as a write of derived data */
    private array $mergedAsDerivedData = [];
    /** @var array<string, string|null> the text of an element during the second evaluation, if it changed meanwhile */
    private array $changedTexts = [];
    private int $loads = 0;
    /** @var list<int|null> deadlines passed to the client */
    private array $deadlines = [];

    /**
     * @param (callable(string, list<string>): (list<list<float>>|null))|null $embed     returns null for requests which are not sent
     * @param array<string, EmbeddingProviderConfiguration>|null              $providers
     */
    private function createService(?callable $embed = null, int $batchSize = 32, bool $failingFlush = false, ?array $providers = null): EmbeddingCalculationService
    {
        $derivedDataWriteService = new DerivedDataWriteService();
        $elementManager = $this->createStub(ElementManager::class);
        $elementManager->method('getElement')->willReturnCallback(function (Uuid $id): ?NodeElement {
            $properties = $this->stored[$id->toString()] ?? null;
            if (null === $properties) {
                return null;
            }
            ++$this->loads;
            $element = new NodeElement();
            $element->setLabel('Article');
            $element->setId($id);
            $element->addProperties($properties);

            return $element;
        });
        $elementManager->method('merge')->willReturnCallback(function (NodeElement $element) use ($elementManager, $derivedDataWriteService): ElementManager {
            $this->merged[] = $element->getProperties();
            $this->mergedAsDerivedData[] = $derivedDataWriteService->isActive();

            return $elementManager;
        });
        if ($failingFlush) {
            $elementManager->method('flush')->willThrowException(new RuntimeException('database down'));
        }
        $schemaService = $this->createStub(SchemaService::class);
        $schemaService->method('getEffective')->willReturn(EmbeddingSourceServiceTest::schema());
        $sourceService = $this->createStub(EmbeddingSourceService::class);
        $sourceService->method('getEmbeddings')->willReturn(['titleEmbedding' => ['provider' => 'test', 'source' => 'document.title']]);
        $sourceService->method('evaluate')->willReturnCallback(function (SchemaDefinition $schema, array $properties): array {
            $title = $properties['title'] ?? null;
            // the second load of an element sees the text which was changed in the meantime
            $id = $properties['id'] ?? null;
            if (is_string($id) && array_key_exists($id, $this->changedTexts) && $this->loads > count($this->stored)) {
                $title = $this->changedTexts[$id];
            }

            return ['titleEmbedding' => match (true) {
                'broken' === $title => EmbeddingSourceText::error('boom'),
                is_string($title) => EmbeddingSourceText::text($title),
                default => EmbeddingSourceText::none(),
            }];
        });
        $client = $this->createStub(EmbeddingProviderClient::class);
        $embed ??= static fn (string $provider, array $texts): array => array_map(static fn (string $text): array => [(float) strlen($text), 1.0], $texts);
        $client->method('embedConcurrently')->willReturnCallback(function (array $jobs, ?int $deadline) use ($embed): array {
            $this->deadlines[] = $deadline;
            $results = [];
            foreach ($jobs as $index => $job) {
                $this->requests[] = [$job['provider']->name, $job['texts']];
                try {
                    $result = $embed($job['provider']->name, $job['texts']);
                } catch (EmbeddingProviderException $exception) {
                    $result = $exception;
                }
                // null: not sent
                if (null !== $result) {
                    $results[$index] = $result;
                }
            }

            return $results;
        });
        $configuration = new EmberNexusConfiguration();
        $configuration->setEmbeddingProviders($providers ?? ['test' => new EmbeddingProviderConfiguration('test', 'http://tei', 'm', 2, batchSize: $batchSize)]);

        return new EmbeddingCalculationService($elementManager, $schemaService, $sourceService, $client, $configuration, $derivedDataWriteService, new NullLogger());
    }

    public function testTextsAreSentInBatchesAndTheVectorsAreWritten(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'title' => 'ab'], self::B => ['id' => self::B, 'title' => 'abc'], self::C => ['id' => self::C, 'title' => 'abcd']];

        $failures = $this->createService(batchSize: 2)->calculate([['elementId' => self::A], ['elementId' => self::B], ['elementId' => self::C], ['elementId' => self::A]]);

        $this->assertSame([], $failures);
        $this->assertSame([['test', ['ab', 'abc']], ['test', ['abcd']]], $this->requests);
        $this->assertSame([[2.0, 1.0], [3.0, 1.0], [4.0, 1.0]], array_column($this->merged, 'titleEmbedding'));
        $this->assertSame([true, true, true], $this->mergedAsDerivedData);
    }

    public function testInvalidMessagesFailAndDeletedElementsAreSkipped(): void
    {
        $failures = $this->createService()->calculate([['elementId' => 'nope'], [], ['elementId' => self::A]]);

        $this->assertSame([0, 1], array_keys($failures));
        $this->assertInstanceOf(InvalidArgumentException::class, $failures[0]);
        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->merged);
    }

    public function testElementsWithoutTextLoseTheirVectorAndFailingSourcesChangeNothing(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'titleEmbedding' => [1.0, 1.0]], self::B => ['id' => self::B, 'title' => 'broken', 'titleEmbedding' => [1.0, 1.0]], self::C => ['id' => self::C]];

        $failures = $this->createService()->calculate([['elementId' => self::A], ['elementId' => self::B], ['elementId' => self::C]]);

        $this->assertSame([], $failures);
        $this->assertSame([], $this->requests);
        $this->assertCount(1, $this->merged);
        $this->assertNull($this->merged[0]['titleEmbedding']);
    }

    public function testVectorsOfTextsWhichChangedMeanwhileAreNotWritten(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'title' => 'old']];
        $this->changedTexts = [self::A => 'new'];

        $failures = $this->createService()->calculate([['elementId' => self::A]]);

        $this->assertSame([], $failures);
        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->merged);
    }

    public function testFailingProvidersFailTheMessagesOfTheirElements(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'title' => 'a'], self::B => ['id' => self::B, 'title' => 'b']];
        $service = $this->createService(static function (string $provider, array $texts): array {
            if (['a'] === $texts) {
                throw new EmbeddingProviderException('unavailable');
            }

            return [[1.0, 2.0]];
        }, batchSize: 1);

        $failures = $service->calculate([['elementId' => self::A], ['elementId' => self::B], ['elementId' => self::A]]);

        $this->assertSame([0, 2], array_keys($failures));
        $this->assertInstanceOf(EmbeddingProviderException::class, $failures[0]);
        $this->assertSame([[1.0, 2.0]], array_column($this->merged, 'titleEmbedding'));
    }

    public function testRateLimitsDeferTheElementsAndTheProviderIsNotAskedAgainInThisRun(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'title' => 'a'], self::B => ['id' => self::B, 'title' => 'b'], self::C => ['id' => self::C, 'title' => 'c']];
        $service = $this->createService(static function (string $provider, array $texts): array {
            if (['b'] === $texts) {
                throw new EmbeddingProviderException('slow down', true);
            }

            return [[1.0, 2.0]];
        }, batchSize: 1);

        $failures = $service->calculate([['elementId' => self::A], ['elementId' => self::B]]);

        $this->assertSame([1], array_keys($failures));
        $this->assertInstanceOf(QueueMessageDeferredException::class, $failures[1]);
        $this->assertSame([[1.0, 2.0]], array_column($this->merged, 'titleEmbedding'));

        // the next batch of the same run does not ask the provider again
        $this->requests = [];
        $failures = $service->calculate([['elementId' => self::C]]);
        $this->assertSame([], $this->requests);
        $this->assertInstanceOf(QueueMessageDeferredException::class, $failures[0]);

        // the next run does
        $service->reset();
        $this->assertSame([], $service->calculate([['elementId' => self::C]]));
        $this->assertSame([['test', ['c']]], $this->requests);
    }

    public function testRateLimitsOfOneProviderDoNotAffectOtherProviders(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'title' => 'a']];
        $service = $this->createService(static function (string $provider, array $texts): array {
            if ('slow' === $provider) {
                throw new EmbeddingProviderException('slow down', true);
            }

            return [[1.0, 2.0]];
        }, providers: [
            'test' => new EmbeddingProviderConfiguration('test', 'http://tei', 'm', 2),
            'slow' => new EmbeddingProviderConfiguration('slow', 'http://slow', 'm', 2),
        ]);
        $service->calculate([['elementId' => self::A]]);
        $this->requests = [];

        $this->assertSame([], $service->calculate([['elementId' => self::A]]));
        $this->assertSame([['test', ['a']]], $this->requests);
    }

    public function testRequestsWhichWereNotSentDeferTheElementsAndTheDeadlineIsPassedOn(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'title' => 'a'], self::B => ['id' => self::B, 'title' => 'b']];
        $service = $this->createService(static fn (string $provider, array $texts): ?array => ['a'] === $texts ? [[1.0, 2.0]] : null, batchSize: 1);

        $failures = $service->calculate([['elementId' => self::A], ['elementId' => self::B], ['elementId' => self::B]], 1234);

        $this->assertSame([1, 2], array_keys($failures));
        $this->assertContainsOnlyInstancesOf(QueueMessageDeferredException::class, $failures);
        $this->assertSame([[1.0, 2.0]], array_column($this->merged, 'titleEmbedding'));
        $this->assertSame([1234], $this->deadlines);
    }

    public function testTheQueueBatchSizeFillsTheParallelRequestsOfEveryProvider(): void
    {
        $this->assertSame(EmbeddingCalculationService::MIN_QUEUE_BATCH_SIZE, $this->createService(batchSize: 8)->getQueueBatchSize());
        $this->assertSame(400, $this->createService(providers: ['a' => new EmbeddingProviderConfiguration('a', 'http://a', 'm', 2, batchSize: 100), 'b' => new EmbeddingProviderConfiguration('b', 'http://b', 'm', 2, batch: false, concurrency: 16)])->getQueueBatchSize());
        $this->assertSame(EmbeddingCalculationService::MAX_QUEUE_BATCH_SIZE, $this->createService(batchSize: 2048)->getQueueBatchSize());
    }

    public function testUnknownProvidersAreSkipped(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'title' => 'a']];
        $service = $this->createService();
        $configuration = new ReflectionProperty(EmbeddingCalculationService::class, 'emberNexusConfiguration');
        $configuration->setValue($service, new EmberNexusConfiguration());

        $this->assertSame([], $service->calculate([['elementId' => self::A]]));
        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->merged);
    }

    public function testFailingWritesFailTheMessages(): void
    {
        $this->stored = [self::A => ['id' => self::A, 'title' => 'a']];

        $failures = $this->createService(failingFlush: true)->calculate([['elementId' => self::A]]);

        $this->assertSame([0], array_keys($failures));
        $this->assertSame('database down', $failures[0]->getMessage());
    }
}
