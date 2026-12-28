<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Command;

use App\Command\RenditionCheckCommand;
use App\Command\RenditionDeleteCommand;
use App\Command\RenditionRegenerateCommand;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Service\ElementManager;
use App\Service\Rendition\RenditionJobService;
use App\Service\Rendition\RenditionMaintenanceService;
use App\Service\Rendition\RenditionService;
use App\Type\NodeElement;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Small]
#[CoversClass(RenditionCheckCommand::class)]
#[CoversClass(RenditionDeleteCommand::class)]
#[CoversClass(RenditionRegenerateCommand::class)]
class RenditionCommandsTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @var ObjectProphecy<RenditionMaintenanceService>
     */
    private ObjectProphecy $maintenance;

    protected function setUp(): void
    {
        $this->maintenance = $this->prophesize(RenditionMaintenanceService::class);
        $this->maintenance->findStale(Argument::any())->will(fn () => yield from []);
        $this->maintenance->findMetadataWithoutObject(Argument::any())->will(fn () => yield from []);
        $this->maintenance->findOrphanedObjects(Argument::any())->will(fn () => yield from []);
    }

    private function factory(): Server500LogicErrorExceptionFactory
    {
        return $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal();
    }

    public function testCheckSucceedsWithoutProblems(): void
    {
        $tester = new CommandTester(new RenditionCheckCommand($this->maintenance->reveal(), $this->factory()));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('No problems found.', $tester->getDisplay());
    }

    public function testCheckReportsAndFailsWithProblems(): void
    {
        $id = Uuid::generate();
        $this->maintenance->findStale('thumbnail')->will(fn () => yield ['elementId' => $id, 'name' => 'thumbnail']);
        $this->maintenance->findOrphanedObjects(Argument::any())->shouldNotBeCalled();
        $tester = new CommandTester(new RenditionCheckCommand($this->maintenance->reveal(), $this->factory()));

        $this->assertSame(Command::FAILURE, $tester->execute(['--stale' => true, '--name' => 'thumbnail']));
        $this->assertStringContainsString('Stale: rendition thumbnail of element '.$id->toString(), $tester->getDisplay());
    }

    public function testCheckReportsOrphanedObjects(): void
    {
        $this->maintenance->findOrphanedObjects(null)->will(fn () => yield ['key' => 'a/b/c.webp', 'elementId' => null]);
        $this->maintenance->findStale(Argument::any())->shouldNotBeCalled();
        $tester = new CommandTester(new RenditionCheckCommand($this->maintenance->reveal(), $this->factory()));

        $this->assertSame(Command::FAILURE, $tester->execute(['--orphaned' => true]));
        $this->assertStringContainsString('Orphaned object: a/b/c.webp has no metadata', $tester->getDisplay());
    }

    public function testDeleteNeedsExactlyOneMode(): void
    {
        $command = new RenditionDeleteCommand($this->maintenance->reveal(), $this->prophesize(RenditionService::class)->reveal(), $this->factory());

        $this->assertSame(Command::INVALID, (new CommandTester($command))->execute([]));
        $this->assertSame(Command::INVALID, (new CommandTester($command))->execute(['--stale' => true, '--orphaned' => true]));
    }

    public function testDeleteStaleDeletesTheRenditionsWhichWereFound(): void
    {
        $id = Uuid::generate();
        $this->maintenance->findStale(null)->will(fn () => yield ['elementId' => $id, 'name' => 'thumbnail']);
        $renditionService = $this->prophesize(RenditionService::class);
        $renditionService->deleteRenditions($id, Argument::any())->shouldBeCalledOnce()->willReturn(['thumbnail']);
        $tester = new CommandTester(new RenditionDeleteCommand($this->maintenance->reveal(), $renditionService->reveal(), $this->factory()));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--stale' => true]));
        $this->assertStringContainsString('Deleted 1 item(s).', $tester->getDisplay());
    }

    public function testDeleteOrphanedDeletesMetadataAndObjects(): void
    {
        $id = Uuid::generate();
        $this->maintenance->findMetadataWithoutObject(null)->will(fn () => yield ['elementId' => $id, 'name' => 'thumbnail']);
        $this->maintenance->findOrphanedObjects(null)->will(fn () => yield ['key' => 'x/y.webp', 'elementId' => null]);
        $this->maintenance->deleteObject('x/y.webp')->shouldBeCalledOnce();
        $renditionService = $this->prophesize(RenditionService::class);
        $renditionService->removeMetadata($id, Argument::any())->shouldBeCalledOnce()->willReturn(['thumbnail' => []]);
        $tester = new CommandTester(new RenditionDeleteCommand($this->maintenance->reveal(), $renditionService->reveal(), $this->factory()));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--orphaned' => true]));
        $this->assertStringContainsString('Deleted 2 item(s).', $tester->getDisplay());
    }

    public function testRegenerateNeedsTheStaleOption(): void
    {
        $command = new RenditionRegenerateCommand($this->maintenance->reveal(), $this->prophesize(RenditionJobService::class)->reveal(), $this->prophesize(ElementManager::class)->reveal(), $this->factory());

        $this->assertSame(Command::INVALID, (new CommandTester($command))->execute([]));
    }

    public function testRegenerateCreatesOneLowPriorityJobPerElement(): void
    {
        $id = Uuid::generate();
        $this->maintenance->findStale(null)->will(fn () => yield from [['elementId' => $id, 'name' => 'thumbnail'], ['elementId' => $id, 'name' => 'thumbnail-small']]);
        $element = new NodeElement();
        $element->setId($id);
        $elementManager = $this->prophesize(ElementManager::class);
        $elementManager->getElement($id)->willReturn($element);
        $jobs = $this->prophesize(RenditionJobService::class);
        $jobs->enqueueForElement($element, ['thumbnail', 'thumbnail-small'], 'low')->shouldBeCalledOnce()->willReturn(['matched' => 1, 'created' => 1]);
        $tester = new CommandTester(new RenditionRegenerateCommand($this->maintenance->reveal(), $jobs->reveal(), $elementManager->reveal(), $this->factory()));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--stale' => true]));
        $this->assertStringContainsString('1 element(s) with stale renditions, 1 job(s) created', $tester->getDisplay());
    }
}
