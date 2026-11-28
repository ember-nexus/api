<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\UnconditionalAccessOnlyElementPropertyChangeEventListener;
use App\Exception\Client400ForbiddenPropertyException;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(UnconditionalAccessOnlyElementPropertyChangeEventListener::class)]
class UnconditionalAccessOnlyElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function createListener(): UnconditionalAccessOnlyElementPropertyChangeEventListener
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/url-to-error');

        return new UnconditionalAccessOnlyElementPropertyChangeEventListener(
            new Client400ForbiddenPropertyExceptionFactory($urlGenerator->reveal())
        );
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function conditions(): iterable
    {
        yield 'onLabel' => ['onLabel', 'Data'];
        yield 'onParentLabel' => ['onParentLabel', 'Forum'];
        yield 'onState' => ['onState', '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr'];
        yield 'onCreatedByUser' => ['onCreatedByUser', true];
        yield 'onCreatedByUser false' => ['onCreatedByUser', false];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function conditionNames(): iterable
    {
        yield 'onLabel' => ['onLabel'];
        yield 'onParentLabel' => ['onParentLabel'];
        yield 'onState' => ['onState'];
        yield 'onCreatedByUser' => ['onCreatedByUser'];
    }

    #[DataProvider('conditions')]
    public function testConditionsAreForbiddenOnSearchAndGovernAccess(string $condition, mixed $value): void
    {
        foreach (['HAS_SEARCH_ACCESS', 'HAS_GOVERN_ACCESS'] as $type) {
            try {
                $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent($type, null, ['name' => 'x', $condition => $value]));
                $this->fail(sprintf('the condition was accepted on %s', $type));
            } catch (Client400ForbiddenPropertyException $e) {
                $this->assertStringContainsString($condition, $e->getDetail());
            }
        }
    }

    #[DataProvider('conditions')]
    public function testConditionsAreAllowedOnEveryOtherType(string $condition, mixed $value): void
    {
        foreach (['HAS_READ_ACCESS', 'HAS_CREATE_ACCESS', 'HAS_UPDATE_ACCESS', 'HAS_DELETE_ACCESS', 'Data', 'RELATES_TO'] as $type) {
            $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent($type, null, [$condition => $value]));
        }
        $this->addToAssertionCount(1);
    }

    #[DataProvider('conditionNames')]
    public function testNullRemovesAConditionAndIsAccepted(string $condition): void
    {
        foreach (['HAS_SEARCH_ACCESS', 'HAS_GOVERN_ACCESS'] as $type) {
            $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent($type, null, [$condition => null]));
        }
        $this->addToAssertionCount(1);
    }

    public function testOrdinaryPropertiesAreIgnored(): void
    {
        $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('HAS_SEARCH_ACCESS', null, ['name' => 'x', 'onlabel' => 'case matters']));
        $this->addToAssertionCount(1);
    }
}
