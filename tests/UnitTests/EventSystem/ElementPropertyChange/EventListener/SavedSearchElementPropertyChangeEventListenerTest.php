<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\SavedSearchElementPropertyChangeEventListener;
use App\Exception\Client400BadContentException;
use App\Service\Search\SavedSearchQueryValidationService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(SavedSearchElementPropertyChangeEventListener::class)]
class SavedSearchElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    public function testQueryOfSavedSearchIsValidated(): void
    {
        $query = ['steps' => []];
        $validation = $this->prophesize(SavedSearchQueryValidationService::class);
        $validation->validate($query)->shouldBeCalledOnce()->willReturn(['steps' => [], 'parameters' => []]);

        (new SavedSearchElementPropertyChangeEventListener($validation->reveal()))
            ->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('SavedSearch', null, ['name' => 'a', 'query' => $query]));
    }

    public function testInvalidQueryIsNotCaught(): void
    {
        $validation = $this->prophesize(SavedSearchQueryValidationService::class);
        $validation->validate(Argument::any())->willThrow($this->createStub(Client400BadContentException::class));

        $this->expectException(Client400BadContentException::class);

        (new SavedSearchElementPropertyChangeEventListener($validation->reveal()))
            ->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('SavedSearch', null, ['query' => 'x']));
    }

    public function testNothingIsValidatedWithoutQueryOrForOtherTypes(): void
    {
        $validation = $this->prophesize(SavedSearchQueryValidationService::class);
        $validation->validate(Argument::any())->shouldNotBeCalled();
        $listener = new SavedSearchElementPropertyChangeEventListener($validation->reveal());

        $listener->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('SavedSearch', null, ['name' => 'a']));
        // null removes the query
        $listener->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('SavedSearch', null, ['query' => null]));
        $listener->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Data', null, ['query' => 'free text']));
        $this->addToAssertionCount(1);
    }
}
