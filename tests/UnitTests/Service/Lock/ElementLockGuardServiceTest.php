<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Lock;

use App\Exception\Client423LockedException;
use App\Factory\Exception\Client423LockedExceptionFactory;
use App\Service\Lock\ElementLockGuardService;
use App\Service\Lock\ElementLockService;
use App\Service\Lock\LockTokenService;
use App\Type\Lock\ElementLock;
use App\Type\Lock\LockScope;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(ElementLockGuardService::class)]
#[CoversClass(ElementLock::class)]
class ElementLockGuardServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string TOKEN = 'opaquelocktoken:0b6a1a1e-8c0b-4f6c-9d1f-1c2a3b4c5d6e';

    private function guard(Uuid $elementId, array $locks): ElementLockGuardService
    {
        $service = $this->prophesize(ElementLockService::class);
        $service->getEffectiveLocks($elementId)->willReturn($locks);
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new ElementLockGuardService($service->reveal(), new LockTokenService(), new Client423LockedExceptionFactory($urlGenerator->reveal()));
    }

    private function request(?string $ifHeader): Request
    {
        $request = Request::create('/webdav/a', 'PUT');
        if (null !== $ifHeader) {
            $request->headers->set('If', $ifHeader);
        }

        return $request;
    }

    public function testUnlockedElementsCanBeChanged(): void
    {
        $elementId = Uuid::generate();

        $this->guard($elementId, [])->assertCanModify(Uuid::generate(), $elementId, $this->request(null));

        $this->expectNotToPerformAssertions();
    }

    public function testAssertNotLockedIgnoresTokens(): void
    {
        $elementId = Uuid::generate();
        $this->guard($elementId, [])->assertNotLocked($elementId);
        $guard = $this->guard($elementId, [new ElementLock(self::TOKEN, Uuid::generate(), LockScope::EXCLUSIVE, null, 60, time() + 60)]);

        $this->expectException(Client423LockedException::class);
        $guard->assertNotLocked($elementId);
    }

    public function testMembersOfLockedFoldersCanNotBeRemoved(): void
    {
        $folderId = Uuid::generate();
        $guard = $this->guard($folderId, [new ElementLock(self::TOKEN, Uuid::generate(), LockScope::EXCLUSIVE, null, 60, time() + 60)]);
        $guard->assertCanBeRemoved(Uuid::generate(), []);

        $this->expectException(Client423LockedException::class);
        $guard->assertCanBeRemoved(Uuid::generate(), [$folderId]);
    }

    public function testLockedElementNeedsTheTokenOfTheUser(): void
    {
        $elementId = Uuid::generate();
        $userId = Uuid::generate();
        $guard = $this->guard($elementId, [new ElementLock(self::TOKEN, $userId, LockScope::EXCLUSIVE, null, 60, time() + 60)]);

        $guard->assertCanModify($userId, $elementId, $this->request('(<'.self::TOKEN.'>)'));

        $this->expectException(Client423LockedException::class);
        $guard->assertCanModify($userId, $elementId, $this->request(null));
    }

    public function testTokenOfAnotherUserIsNoCredential(): void
    {
        $elementId = Uuid::generate();
        $guard = $this->guard($elementId, [new ElementLock(self::TOKEN, Uuid::generate(), LockScope::EXCLUSIVE, null, 60, time() + 60)]);

        $this->expectException(Client423LockedException::class);
        $guard->assertCanModify(Uuid::generate(), $elementId, $this->request('(<'.self::TOKEN.'>)'));
    }

    public function testAnyLockOfTheUserIsEnoughForSharedLocks(): void
    {
        $elementId = Uuid::generate();
        $userId = Uuid::generate();
        $guard = $this->guard($elementId, [
            new ElementLock('opaquelocktoken:ffffffff-1111-4222-8333-444444444444', Uuid::generate(), LockScope::SHARED, null, 60, time() + 60),
            new ElementLock(self::TOKEN, $userId, LockScope::SHARED, null, 60, time() + 60),
        ]);

        $guard->assertCanModify($userId, $elementId, $this->request('(<'.self::TOKEN.'>)'));

        $this->expectNotToPerformAssertions();
    }

    public function testLockRoundTrip(): void
    {
        $lock = new ElementLock(self::TOKEN, Uuid::generate(), LockScope::SHARED, 'owner', 60, 1000);

        $this->assertEquals($lock, ElementLock::tryFromArray($lock->toArray()));
        $this->assertNull(ElementLock::tryFromArray(['token' => 'x']));
        $this->assertNull(ElementLock::tryFromArray([...$lock->toArray(), 'scope' => 'both']));
        $this->assertTrue($lock->isExpired(1000));
        $this->assertFalse($lock->isExpired(999));
        $this->assertSame(0, $lock->getRemainingSeconds(2000));
        $this->assertSame(5, $lock->withExpiration(5, 1005)->getRemainingSeconds(1000));
    }
}
