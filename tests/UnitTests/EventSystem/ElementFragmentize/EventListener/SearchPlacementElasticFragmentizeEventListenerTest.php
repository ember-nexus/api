<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementFragmentize\EventListener;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\EventSystem\ElementFragmentize\Event\NodeElementFragmentizeEvent;
use App\EventSystem\ElementFragmentize\Event\RelationElementFragmentizeEvent;
use App\EventSystem\ElementFragmentize\EventListener\SearchPlacementElasticFragmentizeEventListener;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Placement\DefaultPropertyPlacementResolver;
use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Schema\SchemaService;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Syndesi\CypherDataStructures\Contract\NodeInterface;
use Syndesi\CypherDataStructures\Contract\RelationInterface;
use Syndesi\ElasticDataStructures\Contract\DocumentInterface as ElasticDocumentInterface;
use Syndesi\MongoDataStructures\Contract\DocumentInterface as MongoDocumentInterface;

#[Small]
#[CoversClass(SearchPlacementElasticFragmentizeEventListener::class)]
class SearchPlacementElasticFragmentizeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testExcludedPropertiesOfNodesAreRemovedFromTheElasticFragmentOnly(): void
    {
        $nodeElement = $this->prophesize(NodeElementInterface::class);
        $nodeElement->getLabel()->willReturn('Token');
        $cypherFragment = $this->prophesize(NodeInterface::class);
        $cypherFragment->removeProperty(Argument::cetera())->shouldNotBeCalled();
        $mongoFragment = $this->prophesize(MongoDocumentInterface::class);
        $mongoFragment->removeProperty(Argument::cetera())->shouldNotBeCalled();
        $elasticFragment = $this->prophesize(ElasticDocumentInterface::class);
        $elasticFragment->getProperties()->willReturn(['name' => 'a', 'hash' => 'x', '_tokenHash' => 'y', '_usersWithSearchAccess' => ['z']]);
        $elasticFragment->removeProperty('hash')->shouldBeCalledOnce()->willReturn($elasticFragment->reveal());
        $elasticFragment->removeProperty('_tokenHash')->shouldBeCalledOnce()->willReturn($elasticFragment->reveal());
        $elasticFragment->removeProperty('name')->shouldNotBeCalled();
        $elasticFragment->removeProperty('_usersWithSearchAccess')->shouldNotBeCalled();

        (new SearchPlacementElasticFragmentizeEventListener(new DefaultPropertyPlacementResolver($this->createLayoutService(), $this->createBuiltInSchemaProvider())))->onNodeElementFragmentizeEvent(new NodeElementFragmentizeEvent(
            $nodeElement->reveal(),
            $cypherFragment->reveal(),
            $mongoFragment->reveal(),
            $elasticFragment->reveal(),
        ));
        $this->addToAssertionCount(1);
    }

    public function testRelationsAreHandledByTheirType(): void
    {
        $relationElement = $this->prophesize(RelationElementInterface::class);
        $relationElement->getType()->willReturn('HAS_TAG');
        $elasticFragment = $this->prophesize(ElasticDocumentInterface::class);
        $elasticFragment->getProperties()->willReturn(['weight' => 1, '_internal' => true, '_id' => 'abc']);
        $elasticFragment->removeProperty('_internal')->shouldBeCalledOnce()->willReturn($elasticFragment->reveal());
        $elasticFragment->removeProperty('weight')->shouldNotBeCalled();
        $elasticFragment->removeProperty('_id')->shouldNotBeCalled();

        (new SearchPlacementElasticFragmentizeEventListener(new DefaultPropertyPlacementResolver($this->createLayoutService(), $this->createBuiltInSchemaProvider())))->onRelationElementFragmentizeEvent(new RelationElementFragmentizeEvent(
            $relationElement->reveal(),
            $this->prophesize(RelationInterface::class)->reveal(),
            $this->prophesize(MongoDocumentInterface::class)->reveal(),
            $elasticFragment->reveal(),
        ));
        $this->addToAssertionCount(1);
    }

    private function createBuiltInSchemaProvider(): BuiltInSchemaProvider
    {
        $configuration = $this->prophesize(EmberNexusConfiguration::class);
        $configuration->getRegisterUniqueIdentifier()->willReturn('email');
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new BuiltInSchemaProvider($configuration->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    private function createLayoutService(): StorageLayoutService
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(Argument::any())->willReturn(null);
        $schemaService->getStored(Argument::any())->willReturn(null);

        return new StorageLayoutService($schemaService->reveal());
    }
}
