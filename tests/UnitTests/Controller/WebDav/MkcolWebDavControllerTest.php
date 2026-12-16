<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Controller\WebDav;

use App\Controller\WebDav\MkcolWebDavController;
use App\EventSystem\Controller\EventListener\WebDavPathControllerEventListener;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client405MethodNotAllowedException;
use App\Exception\Client409ConflictException;
use App\Exception\Client415UnsupportedMediaTypeException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client405MethodNotAllowedExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Exception\Client415UnsupportedMediaTypeExceptionFactory;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\WebDav\WebDavCreationLockService;
use App\Service\WebDav\WebDavFolderCreationService;
use App\Service\WebDav\WebDavPathService;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavPathElement;
use App\Type\WebDav\WebDavResolvedPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\HttpFoundation\Request;

#[Small]
#[CoversClass(MkcolWebDavController::class)]
class MkcolWebDavControllerTest extends TestCase
{
    use ProphecyTrait;

    private const string ROOT = '02IiNr0GQ0M8XG6VeTCTCEJhYK1pCYGWMAcQw';

    private ObjectProphecy $accessChecker;
    private ObjectProphecy $webDavPathService;
    private ObjectProphecy $webDavCreationLockService;
    private ObjectProphecy $webDavFolderCreationService;

    private function buildController(): MkcolWebDavController
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::generate());
        $this->accessChecker = $this->prophesize(AccessChecker::class);
        $this->accessChecker->hasAccessToElement(Argument::cetera())->willReturn(true);
        $this->webDavPathService = $this->prophesize(WebDavPathService::class);
        $this->webDavCreationLockService = $this->prophesize(WebDavCreationLockService::class);
        $this->webDavCreationLockService->acquire(Argument::cetera())->willReturn('token');
        $this->webDavCreationLockService->release(Argument::cetera())->will(static function (): void {});
        $this->webDavFolderCreationService = $this->prophesize(WebDavFolderCreationService::class);
        $this->webDavFolderCreationService->createFolder(Argument::cetera())->willReturn(Uuid::generate());

        $client403 = $this->prophesize(Client403ForbiddenExceptionFactory::class);
        $client403->createFromTemplate()->willReturn(new Client403ForbiddenException('type'));
        $client404 = $this->prophesize(Client404NotFoundExceptionFactory::class);
        $client404->createFromTemplate()->willReturn(new Client404NotFoundException('type'));
        $client405 = $this->prophesize(Client405MethodNotAllowedExceptionFactory::class);
        $client405->createFromTemplate()->willReturn(new Client405MethodNotAllowedException('type'));
        $client409 = $this->prophesize(Client409ConflictExceptionFactory::class);
        $client409->createFromDetail(Argument::cetera())->willReturn(new Client409ConflictException('type'));
        $client415 = $this->prophesize(Client415UnsupportedMediaTypeExceptionFactory::class);
        $client415->createFromDetail(Argument::cetera())->willReturn(new Client415UnsupportedMediaTypeException('type'));

        return new MkcolWebDavController(
            $authProvider->reveal(),
            new ElementAccessGuardService($this->accessChecker->reveal(), $client403->reveal(), $client404->reveal()),
            $this->webDavPathService->reveal(),
            $this->webDavCreationLockService->reveal(),
            $this->prophesize(ElementLockGuardService::class)->reveal(),
            $this->webDavFolderCreationService->reveal(),
            $client405->reveal(),
            $client409->reveal(),
            $client415->reveal(),
        );
    }

    private function newPath(): WebDavResolvedPath
    {
        return new WebDavResolvedPath(Uuid::fromString(self::ROOT), [], 'new folder');
    }

    private function buildRequest(WebDavResolvedPath $path, string $content = '', bool $withContentLength = true): Request
    {
        $request = Request::create('/webdav/'.self::ROOT.'/new%20folder', 'MKCOL', content: $content);
        if (!$withContentLength) {
            // chunked requests have no length
            $request->headers->remove('Content-Length');
        }
        $request->attributes->set(WebDavPathControllerEventListener::ATTRIBUTE_PATH, $path);

        return $request;
    }

    public function testCreatesFolder(): void
    {
        $controller = $this->buildController();
        $path = $this->newPath();
        $this->webDavPathService->resolve(Argument::cetera())->willReturn($path);

        $response = $controller->mkcolWebDav($this->buildRequest($path));

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('/webdav/'.self::ROOT.'/new%20folder/', $response->headers->get('Location'));
        $this->webDavFolderCreationService->createFolder(Uuid::fromString(self::ROOT), 'new folder')->shouldHaveBeenCalledOnce();
        $this->webDavCreationLockService->release(Uuid::fromString(self::ROOT), 'new folder', 'token')->shouldHaveBeenCalledOnce();
    }

    public function testChunkedRequestWithoutBodyIsAccepted(): void
    {
        $controller = $this->buildController();
        $path = $this->newPath();
        $this->webDavPathService->resolve(Argument::cetera())->willReturn($path);

        $response = $controller->mkcolWebDav($this->buildRequest($path, '', false));

        $this->assertSame(201, $response->getStatusCode());
    }

    public function testBodyWithContentLengthIsRejected(): void
    {
        $controller = $this->buildController();

        $this->expectException(Client415UnsupportedMediaTypeException::class);
        try {
            $controller->mkcolWebDav($this->buildRequest($this->newPath(), '<D:mkcol xmlns:D="DAV:"/>'));
        } finally {
            $this->webDavFolderCreationService->createFolder(Argument::cetera())->shouldNotHaveBeenCalled();
        }
    }

    public function testChunkedBodyIsRejected(): void
    {
        $controller = $this->buildController();

        $this->expectException(Client415UnsupportedMediaTypeException::class);
        try {
            $controller->mkcolWebDav($this->buildRequest($this->newPath(), '<D:mkcol xmlns:D="DAV:"/>', false));
        } finally {
            $this->webDavCreationLockService->acquire(Argument::cetera())->shouldNotHaveBeenCalled();
            $this->webDavFolderCreationService->createFolder(Argument::cetera())->shouldNotHaveBeenCalled();
        }
    }

    public function testLockedNameIsRejected(): void
    {
        $controller = $this->buildController();
        $this->webDavCreationLockService->acquire(Argument::cetera())->willReturn(null);

        $this->expectException(Client409ConflictException::class);
        try {
            $controller->mkcolWebDav($this->buildRequest($this->newPath()));
        } finally {
            $this->webDavFolderCreationService->createFolder(Argument::cetera())->shouldNotHaveBeenCalled();
            // the lock belongs to another request, it must not be released
            $this->webDavCreationLockService->release(Argument::cetera())->shouldNotHaveBeenCalled();
        }
    }

    public function testFolderCreatedByAnotherRequestIsRejected(): void
    {
        $controller = $this->buildController();
        $existing = new WebDavResolvedPath(Uuid::fromString(self::ROOT), [
            new WebDavPathElement(Uuid::generate(), WebDavNodeKind::FOLDER, 'new folder', 'new folder'),
        ]);
        $this->webDavPathService->resolve(Argument::cetera())->willReturn($existing);

        $this->expectException(Client409ConflictException::class);
        try {
            $controller->mkcolWebDav($this->buildRequest($this->newPath()));
        } finally {
            $this->webDavFolderCreationService->createFolder(Argument::cetera())->shouldNotHaveBeenCalled();
            $this->webDavCreationLockService->release(Uuid::fromString(self::ROOT), 'new folder', 'token')->shouldHaveBeenCalledOnce();
        }
    }

    public function testExistingFolderAndFileAreNotAllowed(): void
    {
        $controller = $this->buildController();
        $expected = [
            [WebDavNodeKind::FOLDER, 'COPY, DELETE, LOCK, MOVE, OPTIONS, PROPFIND, PROPPATCH, UNLOCK'],
            [WebDavNodeKind::FILE, 'COPY, DELETE, GET, HEAD, LOCK, MOVE, OPTIONS, PROPFIND, PROPPATCH, PUT, UNLOCK'],
        ];
        foreach ($expected as [$kind, $allow]) {
            $path = new WebDavResolvedPath(Uuid::fromString(self::ROOT), [new WebDavPathElement(Uuid::generate(), $kind, 'new folder', 'new folder')]);
            try {
                $controller->mkcolWebDav($this->buildRequest($path));
                $this->fail('Expected a 405 response.');
            } catch (Client405MethodNotAllowedException $exception) {
                $this->assertSame(['Allow' => $allow], $exception->getHeaders());
            }
        }
        $this->webDavFolderCreationService->createFolder(Argument::cetera())->shouldNotHaveBeenCalled();
    }
}
