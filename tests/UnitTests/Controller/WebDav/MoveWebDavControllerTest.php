<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Controller\WebDav;

use App\Controller\WebDav\MoveWebDavController;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AuthProvider;
use App\Service\DescendantDeletionService;
use App\Service\ElementRequestLockService;
use App\Service\FileCreationLockService;
use App\Service\WebDav\WebDavCreationLockService;
use App\Service\WebDav\WebDavDestinationParser;
use App\Service\WebDav\WebDavMoveLockService;
use App\Service\WebDav\WebDavMovePlanner;
use App\Service\WebDav\WebDavMoveService;
use App\Service\WebDav\WebDavRequestLockService;
use App\Type\Uuid;
use App\Type\WebDav\WebDavDestination;
use App\Type\WebDav\WebDavMoveMode;
use App\Type\WebDav\WebDavMovePlan;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavPathElement;
use App\Type\WebDav\WebDavResolvedPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(MoveWebDavController::class)]
class MoveWebDavControllerTest extends TestCase
{
    use ProphecyTrait;

    /**
     * Two concurrent moves, `a` into `b` and `b` into `a`, could otherwise create a loop, also with empty folders.
     */
    public function testMovingAnEmptyFolderTakesTheGlobalMoveLock(): void
    {
        $path = new WebDavResolvedPath(Uuid::generate(), []);
        $source = new WebDavPathElement(Uuid::generate(), WebDavNodeKind::FOLDER, 'a', 'a');
        $destination = new WebDavDestination('root/b/a', true, null);
        $plan = new WebDavMovePlan(WebDavMoveMode::MOVE, $source, Uuid::generate(), Uuid::generate(), null, null, $path);

        $parser = $this->prophesize(WebDavDestinationParser::class);
        $parser->parse(Argument::cetera())->willReturn($destination);
        $planner = $this->prophesize(WebDavMovePlanner::class);
        $planner->plan(Argument::cetera())->willReturn($plan);
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::generate());
        $requestLock = $this->prophesize(ElementRequestLockService::class);
        $requestLock->acquire($source->id)->willReturn('token');
        $requestLock->release($source->id, 'token')->shouldBeCalledOnce();
        $fileLock = $this->prophesize(FileCreationLockService::class);
        $fileLock->acquire($source->id)->willReturn('token');
        $fileLock->hasRunningReplacement($source->id)->willReturn(false);
        $fileLock->release($source->id, 'token')->shouldBeCalledOnce();
        $deletionService = $this->prophesize(DescendantDeletionService::class);
        $deletionService->getChildIds($source->id)->willReturn([]);
        $moveLock = $this->prophesize(WebDavMoveLockService::class);
        $moveLock->acquire()->willReturn(null)->shouldBeCalledOnce();
        $moveService = $this->prophesize(WebDavMoveService::class);
        $moveService->move(Argument::any())->shouldNotBeCalled();
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('https://mock.dev/error');

        $controller = new MoveWebDavController(
            $authProvider->reveal(),
            $parser->reveal(),
            $planner->reveal(),
            $moveService->reveal(),
            $moveLock->reveal(),
            new WebDavRequestLockService($requestLock->reveal(), $fileLock->reveal(), $this->prophesize(WebDavCreationLockService::class)->reveal()),
            $deletionService->reveal(),
            new Client409ConflictExceptionFactory($urlGenerator->reveal()),
        );
        $request = Request::create('/webdav/root/a', 'MOVE');
        $request->attributes->set(WebDavPathControllerEventListener::ATTRIBUTE_PATH, $path);

        $this->expectException(Client409ConflictException::class);
        $controller->moveWebDav($request);
    }
}
