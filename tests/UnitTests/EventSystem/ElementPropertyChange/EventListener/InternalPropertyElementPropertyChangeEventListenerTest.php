<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\EventSystem\ElementPropertyChange\EventListener;

use App\Exception\Client400ForbiddenPropertyException;
use App\EventSystem\ElementPropertyChange\Event\ElementPropertyChangeEvent;
use App\EventSystem\ElementPropertyChange\EventListener\InternalPropertyElementPropertyChangeEventListener;
use App\Factory\Exception\Client400ForbiddenPropertyExceptionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(InternalPropertyElementPropertyChangeEventListener::class)]
class InternalPropertyElementPropertyChangeEventListenerTest extends TestCase
{
    use ProphecyTrait;

    private function createListener(): InternalPropertyElementPropertyChangeEventListener
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/url-to-error');

        return new InternalPropertyElementPropertyChangeEventListener(
            new Client400ForbiddenPropertyExceptionFactory($urlGenerator->reveal())
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function internalPropertyNames(): iterable
    {
        yield 'users with search access' => ['_usersWithSearchAccess'];
        yield 'groups with search access' => ['_groupsWithSearchAccess'];
        yield 'password hash' => ['_passwordHash'];
        yield 'single underscore' => ['_'];
    }

    #[DataProvider('internalPropertyNames')]
    public function testInternalPropertyIsForbiddenOnEveryType(string $propertyName): void
    {
        foreach (['Data', 'User', 'Token', 'RELATES_TO'] as $type) {
            try {
                $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent($type, null, ['name' => 'x', $propertyName => 'y']));
                $this->fail(sprintf('%s was accepted on %s', $propertyName, $type));
            } catch (Client400ForbiddenPropertyException $e) {
                $this->assertStringContainsString($propertyName, $e->getDetail());
            }
        }
    }

    public function testOrdinaryPropertiesAreIgnored(): void
    {
        $this->createListener()->onElementPropertyChangeEvent(new ElementPropertyChangeEvent('Data', null, ['name' => 'x', 'under_score' => 1, 'trailing_' => 2]));
        $this->addToAssertionCount(1);
    }
}
