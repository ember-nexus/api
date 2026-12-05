<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Embedding;

use App\EventSystem\EntityManager\Event\ElementPostCreateEvent;
use App\EventSystem\EntityManager\Event\ElementPostMergeEvent;
use App\EventSystem\EntityManager\EventListener\EmbeddingQueueEventListener;
use App\Service\Embedding\EmbeddingQueueService;
use App\Service\QueueService;
use App\Type\NodeElement;
use App\Type\RabbitMQQueueType;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(EmbeddingQueueService::class)]
#[CoversClass(EmbeddingQueueEventListener::class)]
class EmbeddingQueueServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string ID = '02IiNr0GPRh9FOgqcIYpqkrpwVgmyBJi0Utt7';
    private const string OTHER_ID = '02IiNr0GPRh8yeu4k5NbyGhla4mDL5NbcbpsV';

    private function element(string $id): NodeElement
    {
        $element = new NodeElement();
        $element->setId(Uuid::fromString($id));

        return $element;
    }

    public function testMarkedElementsAreAnnouncedOnceAfterTheyWereWritten(): void
    {
        $queueService = $this->prophesize(QueueService::class);
        $queueService->publishEvent(RabbitMQQueueType::EMBEDDING_QUEUE, ['elementId' => self::ID])->shouldBeCalledOnce();
        $queueService->publishEvent(RabbitMQQueueType::EMBEDDING_QUEUE, ['elementId' => self::OTHER_ID])->shouldBeCalledOnce();
        $service = new EmbeddingQueueService($queueService->reveal());
        $listener = new EmbeddingQueueEventListener($service);

        $service->markForCalculation(Uuid::fromString(self::ID));
        $service->markForCalculation(Uuid::fromString(self::OTHER_ID));
        $listener->onElementPostCreate(new ElementPostCreateEvent($this->element(self::ID)));
        $listener->onElementPostMerge(new ElementPostMergeEvent($this->element(self::ID)));
        $listener->onElementPostMerge(new ElementPostMergeEvent($this->element(self::OTHER_ID)));

        $this->assertFalse($service->isMarkedForCalculation(Uuid::fromString(self::ID)));
    }

    public function testUnmarkedAndResetElementsAreNotAnnounced(): void
    {
        $queueService = $this->prophesize(QueueService::class);
        $queueService->publishEvent(Argument::cetera())->shouldNotBeCalled();
        $service = new EmbeddingQueueService($queueService->reveal());
        $listener = new EmbeddingQueueEventListener($service);

        $listener->onElementPostCreate(new ElementPostCreateEvent($this->element(self::ID)));
        $service->markForCalculation(Uuid::fromString(self::OTHER_ID));
        $service->reset();
        $listener->onElementPostMerge(new ElementPostMergeEvent($this->element(self::OTHER_ID)));
        $service->publishIfMarked(null);
        $this->addToAssertionCount(1);
    }
}
