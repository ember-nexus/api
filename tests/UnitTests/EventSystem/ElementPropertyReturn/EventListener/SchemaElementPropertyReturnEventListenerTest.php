<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyReturn\EventListener;

use App\EventSystem\ElementPropertyReturn\Event\ElementPropertyReturnEvent;
use App\EventSystem\ElementPropertyReturn\EventListener\SchemaElementPropertyReturnEventListener;
use App\Service\CapabilityService;
use App\Type\NodeElement;
use App\Type\RelationElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[Small]
#[CoversClass(SchemaElementPropertyReturnEventListener::class)]
class SchemaElementPropertyReturnEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function createListener(?string $route, bool $hasCapability): SchemaElementPropertyReturnEventListener
    {
        $requestStack = new RequestStack();
        if (null !== $route) {
            $requestStack->push(new Request(attributes: ['_route' => $route]));
        }
        $capabilityService = $this->prophesize(CapabilityService::class);
        $capabilityService->hasEffectiveCapability('schema.manage')->willReturn($hasCapability);

        return new SchemaElementPropertyReturnEventListener($requestStack, $capabilityService->reveal());
    }

    private function createEvent(string $label): ElementPropertyReturnEvent
    {
        $node = (new NodeElement())->setLabel($label);
        $node->addProperties(['name' => 'Book', '_before' => ['x'], '_after' => ['y']]);

        return new ElementPropertyReturnEvent($node);
    }

    /**
     * @return iterable<string, array{string|null, bool, bool}>
     */
    public static function requests(): iterable
    {
        yield 'direct read with capability' => ['get-element', true, true];
        yield 'schema endpoint with capability' => ['get-schema', true, true];
        yield 'revisions endpoint with capability' => ['get-schema-revisions', true, true];
        yield 'direct read without capability' => ['get-element', false, false];
        yield 'search with capability' => ['post-search', true, false];
        yield 'children with capability' => ['get-children', true, false];
        yield 'no request' => [null, true, false];
    }

    #[DataProvider('requests')]
    public function testInternalPropertiesOfManagedNodes(?string $route, bool $hasCapability, bool $isFullView): void
    {
        $event = $this->createEvent('SchemaRevision');

        $this->createListener($route, $hasCapability)->onElementPropertyReturnEvent($event);

        $this->assertSame($isFullView ? [] : ['_before', '_after'], $event->getBlockedProperties());
        $this->assertSame($isFullView ? ['name', '_before', '_after'] : ['name'], array_keys($event->getElementPropertiesWhichAreNotOnBlacklist()));
    }

    public function testOtherNodesAreNotTouched(): void
    {
        $event = $this->createEvent('Data');

        $this->createListener('post-search', false)->onElementPropertyReturnEvent($event);

        $this->assertSame([], $event->getBlockedProperties());
    }

    public function testRelationsAreNotTouched(): void
    {
        $event = new ElementPropertyReturnEvent(new RelationElement());

        $this->createListener('post-search', false)->onElementPropertyReturnEvent($event);

        $this->assertSame([], $event->getBlockedProperties());
    }
}
