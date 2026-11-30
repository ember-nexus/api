<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\Neo4jClientHelper;
use App\Service\AccessResultCacheService;
use App\Service\ElementDefragmentizeService;
use App\Service\ElementFragmentizeService;
use App\Service\ElementManager;
use App\Service\ElementTypeService;
use App\Service\GraphStructureService;
use App\Service\Mphf\ElementTypeOverlayService;
use App\Service\PendingSearchDocumentService;
use App\Type\NodeElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;
use Syndesi\ElasticEntityManager\Type\EntityManager as ElasticEntityManager;
use Syndesi\MongoEntityManager\Type\EntityManager as MongoEntityManager;

#[Small]
#[CoversClass(ElementManager::class)]
class ElementManagerClearTest extends TestCase
{
    use ProphecyTrait;

    public function testClearDropsQueuedWritesOfAllStores(): void
    {
        $cypherEntityManager = $this->prophesize(CypherEntityManager::class);
        $mongoEntityManager = $this->prophesize(MongoEntityManager::class);
        $elasticEntityManager = $this->prophesize(ElasticEntityManager::class);
        $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);

        $cypherEntityManager->clear()->shouldBeCalledOnce()->willReturn($cypherEntityManager->reveal());
        $mongoEntityManager->clear()->shouldBeCalledOnce()->willReturn($mongoEntityManager->reveal());
        $elasticEntityManager->clear()->shouldBeCalledOnce()->willReturn($elasticEntityManager->reveal());
        // nothing queued before the clear may be written by the next flush
        $eventDispatcher->dispatch(\Prophecy\Argument::any())->shouldNotBeCalled();
        $cypherEntityManager->flush()->shouldBeCalledTimes(2)->willReturn($cypherEntityManager->reveal());
        $mongoEntityManager->flush()->shouldBeCalledTimes(2)->willReturn($mongoEntityManager->reveal());
        $elasticEntityManager->flush()->shouldBeCalledTimes(2)->willReturn($elasticEntityManager->reveal());

        $graphStructureService = $this->prophesize(GraphStructureService::class);
        $elementManager = new ElementManager(
            $cypherEntityManager->reveal(),
            $mongoEntityManager->reveal(),
            $elasticEntityManager->reveal(),
            $this->prophesize(ElementFragmentizeService::class)->reveal(),
            $this->prophesize(ElementDefragmentizeService::class)->reveal(),
            $this->prophesize(Neo4jClientHelper::class)->reveal(),
            $eventDispatcher->reveal(),
            new NullLogger(),
            $this->prophesize(ElementTypeService::class)->reveal(),
            $this->prophesize(ElementTypeOverlayService::class)->reveal(),
            $graphStructureService->reveal(),
            new PendingSearchDocumentService(),
            new AccessResultCacheService(),
            $this->prophesize(Client404NotFoundExceptionFactory::class)->reveal(),
            $this->prophesize(Server500LogicErrorExceptionFactory::class)->reveal(),
        );

        $elementManager->create(new NodeElement())->merge(new NodeElement())->delete(new NodeElement());
        $this->assertSame($elementManager, $elementManager->clear());
        $this->assertSame($elementManager, $elementManager->flush());
    }
}
