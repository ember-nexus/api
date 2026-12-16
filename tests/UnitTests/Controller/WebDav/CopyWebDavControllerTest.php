<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Controller\WebDav;

use App\Controller\WebDav\CopyWebDavController;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AuthProvider;
use App\Service\QueueService;
use App\Service\WebDav\WebDavCopyPlanner;
use App\Service\WebDav\WebDavCopyService;
use App\Service\WebDav\WebDavDestinationParser;
use App\Service\WebDav\WebDavDestinationResolver;
use App\Service\WebDav\WebDavOverwriteService;
use App\Service\WebDav\WebDavRequestLockService;
use App\Type\RabbitMQQueueType;
use App\Type\Uuid;
use App\Type\WebDav\WebDavCopyItem;
use App\Type\WebDav\WebDavCopyJob;
use App\Type\WebDav\WebDavCopyPlan;
use App\Type\WebDav\WebDavDestination;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavPathElement;
use App\Type\WebDav\WebDavResolvedPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(CopyWebDavController::class)]
class CopyWebDavControllerTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @return iterable<string, array{bool, int}>
     */
    public static function copyProvider(): iterable
    {
        yield 'small copy' => [true, 201];
        yield 'large folder' => [false, 202];
    }

    #[DataProvider('copyProvider')]
    public function testOnlyLargeCopiesAreQueued(bool $synchronous, int $status): void
    {
        $path = new WebDavResolvedPath(Uuid::generate(), [], 'copy');
        $job = new WebDavCopyJob(Uuid::generate(), Uuid::generate(), 'copy', null, [new WebDavCopyItem(Uuid::generate(), Uuid::generate(), false, false)]);
        $destination = new WebDavDestination('root/copy', true, null);

        $parser = $this->prophesize(WebDavDestinationParser::class);
        $parser->parse(Argument::cetera())->willReturn($destination);
        $planner = $this->prophesize(WebDavCopyPlanner::class);
        $planner->plan(Argument::cetera())->willReturn(new WebDavCopyPlan($job, $path, $synchronous));
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::generate());
        $copyService = $this->prophesize(WebDavCopyService::class);
        $copyService->copy($job)->shouldBeCalledTimes($synchronous ? 1 : 0);
        $copyService->createRoot($job)->shouldBeCalledTimes($synchronous ? 0 : 1);
        $queueService = $this->prophesize(QueueService::class);
        $queueService->publishEvent(RabbitMQQueueType::WEBDAV_COPY_QUEUE, $job->toMessage())
            ->shouldBeCalledTimes($synchronous ? 0 : 1);
        $released = false;
        $lockService = $this->prophesize(WebDavRequestLockService::class);
        $lockService->lockName($job->parentId, 'copy')->willReturn(function () use (&$released): void {
            $released = true;
        });

        $resolver = $this->prophesize(WebDavDestinationResolver::class);
        $resolver->resolve(Argument::cetera())->willReturn($path);

        $controller = new CopyWebDavController(
            $authProvider->reveal(),
            $parser->reveal(),
            $planner->reveal(),
            $copyService->reveal(),
            $resolver->reveal(),
            $lockService->reveal(),
            $queueService->reveal(),
            $this->prophesize(WebDavOverwriteService::class)->reveal(),
            new Client409ConflictExceptionFactory($this->prophesize(UrlGeneratorInterface::class)->reveal()),
        );
        $request = Request::create('/webdav/root/a', 'COPY');
        $request->attributes->set(WebDavPathControllerEventListener::ATTRIBUTE_PATH, new WebDavResolvedPath(Uuid::generate(), []));

        $response = $controller->copyWebDav($request);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertStringStartsWith('/webdav/', (string) $response->headers->get('Location'));
        $this->assertTrue($released);
    }

    /**
     * Another request may create the destination between planning and locking.
     */
    public function testDestinationWhichAppearedMeanwhileIsNotDuplicated(): void
    {
        $planned = new WebDavResolvedPath(Uuid::generate(), [], 'copy');
        $job = new WebDavCopyJob(Uuid::generate(), Uuid::generate(), 'copy', null, [new WebDavCopyItem(Uuid::generate(), Uuid::generate(), false, false)]);
        $existing = new WebDavResolvedPath(Uuid::generate(), [new WebDavPathElement(Uuid::generate(), WebDavNodeKind::FILE, 'copy', 'copy')]);

        $parser = $this->prophesize(WebDavDestinationParser::class);
        $parser->parse(Argument::cetera())->willReturn(new WebDavDestination('root/copy', false, null));
        $planner = $this->prophesize(WebDavCopyPlanner::class);
        $planner->plan(Argument::cetera())->willReturn(new WebDavCopyPlan($job, $planned, true));
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::generate());
        $resolver = $this->prophesize(WebDavDestinationResolver::class);
        $resolver->resolve(Argument::cetera())->willReturn($existing);
        $copyService = $this->prophesize(WebDavCopyService::class);
        $copyService->copy(Argument::any())->shouldNotBeCalled();
        $lockService = $this->prophesize(WebDavRequestLockService::class);
        $lockService->lockName($job->parentId, 'copy')->willReturn(static function (): void {});
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('https://mock.dev/error');

        $controller = new CopyWebDavController(
            $authProvider->reveal(),
            $parser->reveal(),
            $planner->reveal(),
            $copyService->reveal(),
            $resolver->reveal(),
            $lockService->reveal(),
            $this->prophesize(QueueService::class)->reveal(),
            $this->prophesize(WebDavOverwriteService::class)->reveal(),
            new Client409ConflictExceptionFactory($urlGenerator->reveal()),
        );
        $request = Request::create('/webdav/root/a', 'COPY');
        $request->attributes->set(WebDavPathControllerEventListener::ATTRIBUTE_PATH, new WebDavResolvedPath(Uuid::generate(), []));

        $this->expectException(Client409ConflictException::class);
        $controller->copyWebDav($request);
    }
}
