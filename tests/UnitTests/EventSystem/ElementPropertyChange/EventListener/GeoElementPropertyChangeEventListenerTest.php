<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\GeoElementPropertyChangeEventListener;
use App\Service\Schema\GeoValueConverter;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(GeoElementPropertyChangeEventListener::class)]
class GeoElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private const array POINT = ['type' => 'Point', 'coordinates' => [13.4, 52.5]];

    private function createListener(?SchemaDefinition $schema): GeoElementPropertyChangeEventListener
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(Argument::any())->willReturn($schema);

        return new GeoElementPropertyChangeEventListener($schemaService->reveal(), new GeoValueConverter());
    }

    private function createSchema(): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Place', properties: [
            'where' => ['type' => 'point'],
            'title' => ['type' => 'string'],
        ]);
    }

    public function testWktIsConvertedToGeoJson(): void
    {
        $event = new ElementPropertyChangeEvent('Place', null, ['where' => 'POINT (13.4 52.5)', 'title' => 'POINT (1 2)']);

        $this->createListener($this->createSchema())->onElementPropertyChangeEvent($event);

        $this->assertSame(['where' => self::POINT, 'title' => 'POINT (1 2)'], $event->getChangedProperties());
    }

    public function testPropertiesWhichAreNotGeometriesAreNotTouched(): void
    {
        $event = new ElementPropertyChangeEvent('Place', null, ['title' => 'POINT (1 2)', 'count' => 5]);

        $this->createListener($this->createSchema())->onElementPropertyChangeEvent($event);

        $this->assertSame(['title' => 'POINT (1 2)', 'count' => 5], $event->getChangedProperties());
    }

    public function testTypesWithoutSchemaAreNotTouched(): void
    {
        $event = new ElementPropertyChangeEvent('Place', null, ['where' => 'POINT (13.4 52.5)']);

        $this->createListener(null)->onElementPropertyChangeEvent($event);

        $this->assertSame(['where' => 'POINT (13.4 52.5)'], $event->getChangedProperties());
    }

    public function testManagedLabelsAreSkippedWithoutAskingForTheirSchema(): void
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(Argument::any())->shouldNotBeCalled();
        $event = new ElementPropertyChangeEvent('Schema', null, ['where' => 'POINT (13.4 52.5)']);

        (new GeoElementPropertyChangeEventListener($schemaService->reveal(), new GeoValueConverter()))->onElementPropertyChangeEvent($event);

        $this->assertSame(['where' => 'POINT (13.4 52.5)'], $event->getChangedProperties());
    }
}
