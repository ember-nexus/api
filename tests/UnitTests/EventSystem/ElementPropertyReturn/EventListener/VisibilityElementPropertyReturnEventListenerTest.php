<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyReturn\EventListener;

use App\EventSystem\ElementPropertyReturn\Event\ElementPropertyReturnEvent;
use App\EventSystem\ElementPropertyReturn\EventListener\VisibilityElementPropertyReturnEventListener;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Schema\SchemaDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(VisibilityElementPropertyReturnEventListener::class)]
class VisibilityElementPropertyReturnEventListenerTest extends TestCase
{
    public function testHiddenAndInternalPropertiesAreBlocked(): void
    {
        $schemaService = $this->createStub(SchemaService::class);
        $schemaService->method('getEffective')->willReturn(new SchemaDefinition(ElementKind::NODE, 'Book', properties: [
            'title' => ['type' => 'string', 'required' => false],
            'secret' => ['type' => 'string', 'required' => false, 'visibility' => 'hidden'],
            'token' => ['type' => 'string', 'required' => false, 'visibility' => 'internal'],
            'embedding' => ['type' => 'vector', 'dimensions' => 3],
            'shown' => ['type' => 'vector', 'dimensions' => 3, 'visibility' => 'public'],
        ]));
        $node = new NodeElement();
        $node->setLabel('Book');
        $node->addProperties(['title' => 'a', 'secret' => 'b', 'token' => 'c', 'embedding' => [1, 2, 3], 'shown' => [1, 2, 3], 'other' => 1]);
        $event = new ElementPropertyReturnEvent($node);

        (new VisibilityElementPropertyReturnEventListener($schemaService))->onElementPropertyReturnEvent($event);

        $this->assertSame(['title', 'shown', 'other'], array_keys($event->getElementPropertiesWhichAreNotOnBlacklist()));
    }

    public function testTypesWithoutSchemaAreUntouched(): void
    {
        $schemaService = $this->createStub(SchemaService::class);
        $schemaService->method('getEffective')->willReturn(null);
        $relation = new RelationElement();
        $relation->setType('KNOWS');
        $event = new ElementPropertyReturnEvent($relation);

        (new VisibilityElementPropertyReturnEventListener($schemaService))->onElementPropertyReturnEvent($event);

        $this->assertEmpty($event->getBlockedProperties());
    }
}
