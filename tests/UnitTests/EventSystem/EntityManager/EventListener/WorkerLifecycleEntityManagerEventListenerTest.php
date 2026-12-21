<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\EntityManager\EventListener;

use App\EventSystem\EntityManager\Event\ElementsFlushedEvent;
use App\EventSystem\EntityManager\EventListener\WorkerLifecycleEntityManagerEventListener;
use App\Service\Schema\SchemaRuleService;
use App\Service\Worker\WorkerChangeCollector;
use App\Service\Worker\WorkerEventEmitterService;
use App\Type\NodeElement;
use App\Type\Uuid;
use App\Type\Worker\WorkerLifecycleEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(WorkerLifecycleEntityManagerEventListener::class)]
#[CoversClass(ElementsFlushedEvent::class)]
class WorkerLifecycleEntityManagerEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function element(?Uuid $id = null): NodeElement
    {
        $element = new NodeElement();
        $element->setId($id ?? Uuid::generate());
        $element->setLabel('Document');
        $element->addProperties(['name' => 'Report', '_secret' => 'x']);

        return $element;
    }

    public function testUpdatesWhichOnlyTouchInternalPropertiesEmitNothing(): void
    {
        $element = $this->element();
        $collector = new WorkerChangeCollector();
        $collector->record($element->getId(), ['_renditions' => ['a']], ['_renditions' => []]);
        $emitter = $this->prophesize(WorkerEventEmitterService::class);
        $emitter->emit(Argument::any())->shouldNotBeCalled();

        (new WorkerLifecycleEntityManagerEventListener($collector, $emitter->reveal(), $this->prophesize(SchemaRuleService::class)->reveal()))
            ->onElementsFlushedEvent(new ElementsFlushedEvent([], [$element], [], []));
        $this->addToAssertionCount(1);
    }

    public function testCreatedElementsWithoutValidatedRequestEmitNothing(): void
    {
        $emitter = $this->prophesize(WorkerEventEmitterService::class);
        $emitter->emit(Argument::any())->shouldNotBeCalled();

        (new WorkerLifecycleEntityManagerEventListener(new WorkerChangeCollector(), $emitter->reveal(), $this->prophesize(SchemaRuleService::class)->reveal()))
            ->onElementsFlushedEvent(new ElementsFlushedEvent([$this->element()], [], [], []));
        $this->addToAssertionCount(1);
    }

    public function testUpdatesEmitWithoutInternalPropertiesAndDeletesAlwaysEmit(): void
    {
        $updated = $this->element();
        $deleted = $this->element();
        $collector = new WorkerChangeCollector();
        $collector->record($updated->getId(), ['name' => 'Report', '_secret' => 'x'], ['name' => 'Old']);
        $events = [];
        $emitter = $this->prophesize(WorkerEventEmitterService::class);
        $emitter->emit(Argument::type(WorkerLifecycleEvent::class))->will(function (array $args) use (&$events): void {
            $events[] = $args[0];
        });
        $schemaRuleService = $this->prophesize(SchemaRuleService::class);
        $schemaRuleService->describeFile(null)->willReturn(null);

        (new WorkerLifecycleEntityManagerEventListener($collector, $emitter->reveal(), $schemaRuleService->reveal()))
            ->onElementsFlushedEvent(new ElementsFlushedEvent([], [$updated], [$deleted], []));

        $this->assertCount(2, $events);
        $this->assertSame('postUpdate', $events[0]->type);
        $this->assertSame(['name' => 'Report'], $events[0]->changes);
        $this->assertSame(['name' => 'Old'], $events[0]->previous);
        $this->assertSame('postDelete', $events[1]->type);
        $this->assertSame([], $events[1]->document);
    }
}
