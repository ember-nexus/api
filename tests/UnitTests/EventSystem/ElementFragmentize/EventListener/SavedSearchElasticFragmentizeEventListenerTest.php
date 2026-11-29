<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementFragmentize\EventListener;

use App\Contract\NodeElementInterface;
use App\EventSystem\ElementFragmentize\Event\NodeElementFragmentizeEvent;
use App\EventSystem\ElementFragmentize\EventListener\SavedSearchElasticFragmentizeEventListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Syndesi\CypherDataStructures\Contract\NodeInterface;
use Syndesi\ElasticDataStructures\Contract\DocumentInterface as ElasticDocumentInterface;
use Syndesi\MongoDataStructures\Contract\DocumentInterface as MongoDocumentInterface;

#[Small]
#[CoversClass(SavedSearchElasticFragmentizeEventListener::class)]
class SavedSearchElasticFragmentizeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function dispatch(string $label, bool $expectRemoval): void
    {
        $nodeElement = $this->prophesize(NodeElementInterface::class);
        $nodeElement->getLabel()->willReturn($label);
        $cypherFragment = $this->prophesize(NodeInterface::class);
        $mongoFragment = $this->prophesize(MongoDocumentInterface::class);
        $mongoFragment->removeProperty(Argument::cetera())->shouldNotBeCalled();
        $elasticFragment = $this->prophesize(ElasticDocumentInterface::class);
        if ($expectRemoval) {
            $elasticFragment->removeProperty('query')->shouldBeCalledOnce()->willReturn($elasticFragment->reveal());
        } else {
            $elasticFragment->removeProperty(Argument::cetera())->shouldNotBeCalled();
        }

        (new SavedSearchElasticFragmentizeEventListener())->onNodeElementFragmentizeEvent(new NodeElementFragmentizeEvent(
            $nodeElement->reveal(),
            $cypherFragment->reveal(),
            $mongoFragment->reveal(),
            $elasticFragment->reveal(),
        ));
        $this->addToAssertionCount(1);
    }

    public function testQueryIsRemovedFromElasticFragmentOfSavedSearch(): void
    {
        $this->dispatch('SavedSearch', true);
    }

    public function testOtherLabelsAreNotTouched(): void
    {
        $this->dispatch('Data', false);
    }
}
