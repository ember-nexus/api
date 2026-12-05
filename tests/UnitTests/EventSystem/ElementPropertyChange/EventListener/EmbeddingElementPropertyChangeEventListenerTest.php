<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\EmbeddingElementPropertyChangeEventListener;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Embedding\EmbeddingQueueService;
use App\Service\Embedding\EmbeddingSourceService;
use App\Service\QueueService;
use App\Service\Schema\SchemaService;
use App\Tests\UnitTests\Service\Embedding\EmbeddingSourceServiceTest;
use App\Type\ElementKind;
use App\Type\Embedding\EmbeddingSourceText;
use App\Type\NodeElement;
use App\Type\Schema\SchemaDefinition;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 */
#[Small]
#[CoversClass(EmbeddingElementPropertyChangeEventListener::class)]
class EmbeddingElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private const string ID = '02IiNr0GPRh9FOgqcIYpqkrpwVgmyBJi0Utt7';

    private EmbeddingQueueService $queue;

    /**
     * @param callable(array<string, mixed>): array<string, EmbeddingSourceText> $texts the texts of properties
     */
    private function createListener(callable $texts, ?LoggerInterface $logger = null, ?SchemaDefinition $schema = null): EmbeddingElementPropertyChangeEventListener
    {
        $schemaService = $this->createStub(SchemaService::class);
        $schemaService->method('getEffective')->willReturn($schema ?? EmbeddingSourceServiceTest::schema());
        $sourceService = $this->createStub(EmbeddingSourceService::class);
        $sourceService->method('getEmbeddings')->willReturnCallback(static fn (SchemaDefinition $schema): array => 'Plain' === $schema->getName() ? [] : ['titleEmbedding' => ['provider' => 'test', 'source' => 'document.title']]);
        $sourceService->method('evaluate')->willReturnCallback(static fn (SchemaDefinition $schema, array $properties): array => $texts($properties));
        $this->queue = new EmbeddingQueueService($this->prophesize(QueueService::class)->reveal());
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new EmbeddingElementPropertyChangeEventListener($schemaService, $sourceService, $this->queue, $logger ?? $this->prophesize(LoggerInterface::class)->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    /**
     * @return callable(array<string, mixed>): array<string, EmbeddingSourceText>
     */
    private static function titleAsText(): callable
    {
        return static fn (array $properties): array => ['titleEmbedding' => is_string($properties['title'] ?? null) ? EmbeddingSourceText::text($properties['title']) : EmbeddingSourceText::none()];
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function existing(array $properties): NodeElement
    {
        $element = new NodeElement();
        $element->setLabel('Article');
        $element->setId(Uuid::fromString(self::ID));
        $element->addProperties($properties);

        return $element;
    }

    public function testWritesOfEmbeddingsAreRejected(): void
    {
        $listener = $this->createListener(self::titleAsText());

        $this->expectException(Client400BadContentException::class);
        $listener->rejectWritesOfEmbeddings(new ElementPropertyChangeEvent('Article', null, ['titleEmbedding' => [0.1, 0.2]]));
    }

    public function testRemovingAnEmbeddingIsRejectedAsWell(): void
    {
        $listener = $this->createListener(self::titleAsText());

        $this->expectException(Client400BadContentException::class);
        $listener->rejectWritesOfEmbeddings(new ElementPropertyChangeEvent('Article', $this->existing([]), ['titleEmbedding' => null]));
    }

    public function testOtherPropertiesCanBeWritten(): void
    {
        $listener = $this->createListener(self::titleAsText());
        $listener->rejectWritesOfEmbeddings(new ElementPropertyChangeEvent('Article', null, ['title' => 'a', 'rawVector' => [1, 2]]));
        $this->addToAssertionCount(1);
    }

    public function testNewElementsWithATextAreMarked(): void
    {
        $listener = $this->createListener(self::titleAsText());
        $listener->detectChangedTexts(new ElementPropertyChangeEvent('Article', null, ['title' => 'a'], elementId: Uuid::fromString(self::ID)));
        $this->assertTrue($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testNewElementsWithoutTextAreNotMarked(): void
    {
        $listener = $this->createListener(self::titleAsText());
        $event = new ElementPropertyChangeEvent('Article', null, ['other' => 'a'], elementId: Uuid::fromString(self::ID));
        $listener->detectChangedTexts($event);
        $this->assertFalse($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
        $this->assertSame(['other' => 'a'], $event->getChangedProperties());
    }

    public function testUnchangedTextsAreNotMarked(): void
    {
        $listener = $this->createListener(self::titleAsText());
        $listener->detectChangedTexts(new ElementPropertyChangeEvent('Article', $this->existing(['title' => 'a', 'titleEmbedding' => [1, 2]]), ['other' => 'b']));
        $this->assertFalse($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testChangedTextsAreMarked(): void
    {
        $listener = $this->createListener(self::titleAsText());
        $listener->detectChangedTexts(new ElementPropertyChangeEvent('Article', $this->existing(['title' => 'a', 'titleEmbedding' => [1, 2]]), ['title' => 'b']));
        $this->assertTrue($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testMissingVectorsOfUnchangedTextsAreMarkedAgain(): void
    {
        $listener = $this->createListener(self::titleAsText());
        $listener->detectChangedTexts(new ElementPropertyChangeEvent('Article', $this->existing(['title' => 'a']), ['other' => 'b']));
        $this->assertTrue($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testRemovedTextsRemoveTheVectorRightAway(): void
    {
        $listener = $this->createListener(self::titleAsText());
        $event = new ElementPropertyChangeEvent('Article', $this->existing(['title' => 'a', 'titleEmbedding' => [1, 2]]), ['title' => null]);
        $listener->detectChangedTexts($event);
        $this->assertSame(['title' => null, 'titleEmbedding' => null], $event->getChangedProperties());
        $this->assertFalse($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testPutComparesWithThePropertiesBeforeTheReset(): void
    {
        $listener = $this->createListener(self::titleAsText());
        // PUT reset the properties to null, except the vector
        $element = $this->existing(['title' => null, 'titleEmbedding' => [1, 2]]);
        $listener->detectChangedTexts(new ElementPropertyChangeEvent('Article', $element, ['title' => 'a'], ['title' => 'a', 'titleEmbedding' => [1, 2]]));
        $this->assertFalse($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));

        $listener->detectChangedTexts(new ElementPropertyChangeEvent('Article', $element, ['title' => 'b'], ['title' => 'a', 'titleEmbedding' => [1, 2]]));
        $this->assertTrue($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testFailingSourcesAreLoggedAndChangeNothing(): void
    {
        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::containingString('failed'), Argument::type('array'))->shouldBeCalledOnce();
        $listener = $this->createListener(static fn (array $properties): array => ['titleEmbedding' => EmbeddingSourceText::error('boom')], $logger->reveal());
        $event = new ElementPropertyChangeEvent('Article', $this->existing(['title' => 'a', 'titleEmbedding' => [1, 2]]), ['title' => 'b']);

        $listener->detectChangedTexts($event);

        $this->assertSame(['title' => 'b'], $event->getChangedProperties());
        $this->assertFalse($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testTypesWithoutEmbeddingsAreIgnored(): void
    {
        $listener = $this->createListener(function (): array {
            $this->fail('Nothing to evaluate.');
        }, schema: new SchemaDefinition(ElementKind::NODE, 'Plain'));
        $listener->detectChangedTexts(new ElementPropertyChangeEvent('Plain', null, ['title' => 'a'], elementId: Uuid::fromString(self::ID)));
        $listener->rejectWritesOfEmbeddings(new ElementPropertyChangeEvent('Plain', null, ['titleEmbedding' => [1]]));
        $this->assertFalse($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testManagedTypesOfTheApiAreIgnored(): void
    {
        $listener = $this->createListener(function (): array {
            $this->fail('Nothing to evaluate.');
        });
        $listener->detectChangedTexts(new ElementPropertyChangeEvent('Schema', null, ['title' => 'a'], elementId: Uuid::fromString(self::ID)));
        $this->assertFalse($this->queue->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }
}
