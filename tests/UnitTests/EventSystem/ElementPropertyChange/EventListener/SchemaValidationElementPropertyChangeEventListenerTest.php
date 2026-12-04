<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\SchemaValidationElementPropertyChangeEventListener;
use App\Service\Placement\StorageLayoutService;
use App\Service\Schema\SchemaPropertyValidationService;
use App\Service\Schema\SchemaRuleService;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\StorageLayout;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(SchemaValidationElementPropertyChangeEventListener::class)]
class SchemaValidationElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testValidatesAgainstTheEffectiveSchema(): void
    {
        $schema = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL);
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective('Book')->willReturn($schema);
        $validation = $this->prophesize(SchemaPropertyValidationService::class);
        $rules = $this->prophesize(SchemaRuleService::class);
        $validation->validate($schema, ['a' => 1], null, Argument::type(StorageLayout::class))->shouldBeCalledOnce();
        $rules->evaluate($schema, ['a' => 1], null, null)->shouldBeCalledOnce();

        (new SchemaValidationElementPropertyChangeEventListener($schemaService->reveal(), $validation->reveal(), $rules->reveal(), $this->createLayouts()))
            ->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Book', null, ['a' => 1]));
    }

    public function testPassesTheExistingPropertiesOfUpdatedElements(): void
    {
        $schema = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL);
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective('Book')->willReturn($schema);
        $element = (new NodeElement())->setLabel('Book');
        $element->addProperty('title', 'T');
        $validation = $this->prophesize(SchemaPropertyValidationService::class);
        $rules = $this->prophesize(SchemaRuleService::class);
        $validation->validate($schema, ['a' => 1], ['title' => 'T'], Argument::type(StorageLayout::class))->shouldBeCalledOnce();
        $rules->evaluate($schema, ['a' => 1], ['title' => 'T'], ['title' => 'T'])->shouldBeCalledOnce();

        (new SchemaValidationElementPropertyChangeEventListener($schemaService->reveal(), $validation->reveal(), $rules->reveal(), $this->createLayouts()))
            ->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Book', $element, ['a' => 1]));
    }

    public function testTypesWithoutSchemaAndManagedTypesAreNotValidated(): void
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(Argument::any())->willReturn(null);
        $validation = $this->prophesize(SchemaPropertyValidationService::class);
        $rules = $this->prophesize(SchemaRuleService::class);
        $validation->validate(Argument::cetera())->shouldNotBeCalled();
        $rules->evaluate(Argument::cetera())->shouldNotBeCalled();
        $listener = new SchemaValidationElementPropertyChangeEventListener($schemaService->reveal(), $validation->reveal(), $rules->reveal(), $this->createLayouts());

        $listener->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Unknown', null, []));
        $listener->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Schema', null, []));
        $schemaService->getEffective('Schema')->shouldNotHaveBeenCalled();
    }

    private function createLayouts(): StorageLayoutService
    {
        $layouts = $this->prophesize(StorageLayoutService::class);
        $layouts->getLayout(Argument::any())->willReturn(new StorageLayout());

        return $layouts->reveal();
    }
}
