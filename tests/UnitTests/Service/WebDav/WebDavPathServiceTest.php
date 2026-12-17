<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Exception\Client400BadContentException;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Security\AccessChecker;
use App\Service\WebDav\MultiPartExtensionRegistry;
use App\Service\WebDav\WebDavNameService;
use App\Service\WebDav\WebDavPathService;
use App\Type\AccessType;
use App\Type\Uuid;
use App\Type\WebDav\WebDavListingEntry;
use App\Type\WebDav\WebDavNodeKind;
use App\Type\WebDav\WebDavPathElement;
use App\Type\WebDav\WebDavResolvedPath;
use Beste\Psr\Log\TestLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
#[Small]
#[CoversClass(WebDavPathService::class)]
#[CoversClass(WebDavResolvedPath::class)]
#[CoversClass(WebDavPathElement::class)]
#[CoversClass(WebDavListingEntry::class)]
class WebDavPathServiceTest extends TestCase
{
    use ProphecyTrait;

    private InMemoryWebDavTreeRepository $repository;
    private Uuid $userId;

    /**
     * @var array<string, true>
     */
    private array $hidden = [];

    protected function setUp(): void
    {
        $this->repository = new InMemoryWebDavTreeRepository();
        $this->userId = Uuid::generate();
        $this->hidden = [];
    }

    private function service(): WebDavPathService
    {
        // Prophecy rebinds $this of closures, so the list is passed by reference
        $hidden = &$this->hidden;
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasAccessToElement(Argument::any(), Argument::any(), Argument::any())->will(
            static function (array $args) use (&$hidden): bool {
                return AccessType::READ === $args[2] && !isset($hidden[$args[1]->toString()]);
            }
        );
        $accessChecker->checkUserAccessToMultipleElements(Argument::any(), Argument::any())->will(
            static function (array $args) use (&$hidden): array {
                return array_values(array_filter($args[1], static fn (Uuid $id): bool => !isset($hidden[$id->toString()])));
            }
        );
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new WebDavPathService(
            $this->repository,
            new WebDavNameService(TestLogger::create(), new MultiPartExtensionRegistry()),
            $accessChecker->reveal(),
            new Client400BadContentExceptionFactory($urlGenerator->reveal()),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
            new Client404NotFoundExceptionFactory($urlGenerator->reveal())
        );
    }

    private function request(Uuid|string $root, string $path = ''): Request
    {
        return Request::create('/webdav/'.($root instanceof Uuid ? $root->toString() : $root).$path);
    }

    private function resolve(Uuid $root, string $path = '', bool $allowNew = false): WebDavResolvedPath
    {
        return $this->service()->resolve($this->request($root, $path), $this->userId, $allowNew);
    }

    /**
     * @return list<string>
     */
    private function listing(Uuid $root, string $path = ''): array
    {
        $service = $this->service();
        $resolved = $service->resolve($this->request($root, $path), $this->userId);

        return array_map(static fn (WebDavListingEntry $entry): string => $entry->path, $service->listChildren($resolved, $this->userId));
    }

    private function folder(?Uuid $parent, string $name): Uuid
    {
        return $this->repository->add($parent, $name, ['Folder']);
    }

    private function file(?Uuid $parent, mixed $name): Uuid
    {
        return $this->repository->add($parent, $name, ['File'], true);
    }

    private function tail(Uuid $id): string
    {
        return substr($id->toString(), -8);
    }

    private function assertNotFound(callable $call): void
    {
        $this->expectException(Client404NotFoundException::class);
        $call();
    }

    // URL structure

    public function testRootWithAndWithoutTrailingSlashListsChildren(): void
    {
        $root = $this->folder(null, 'root');
        $this->folder($root, 'docs');
        $this->file($root, 'a.txt');
        $expected = [$root->toString().'/docs/', $root->toString().'/a.txt'];
        $this->assertSame($expected, $this->listing($root, '/'));
        $this->assertSame($expected, $this->listing($root, ''));
    }

    public function testTrailingSlashIsAcceptedOnFiles(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'a.txt');
        $this->assertTrue($this->resolve($root, '/a.txt/')->getLastId()->equals($file));
        $this->assertTrue($this->resolve($root, '/a.txt')->getLastId()->equals($file));
    }

    public function testNestedPathAndHrefs(): void
    {
        $root = $this->folder(null, 'root');
        $docs = $this->folder($root, 'my docs');
        $file = $this->file($docs, 'ü.txt');
        $resolved = $this->resolve($root, '/my%20docs/%C3%BC.txt');
        $this->assertTrue($resolved->getLastId()->equals($file));
        $this->assertSame($root->toString().'/my%20docs/%C3%BC.txt', $resolved->getPath());
        $this->assertSame([$root->toString(), $docs->toString(), $file->toString()], array_map(static fn (Uuid $id): string => $id->toString(), $resolved->getIds()));
        $this->assertSame([$root->toString().'/my%20docs/%C3%BC.txt'], $this->listing($root, '/my%20docs'));
    }

    public function testInternalPathsStartWithTheRootUuid(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'a.txt');
        $service = $this->service();
        foreach (['', '/'] as $leadingSlash) {
            $resolved = $service->resolvePath($leadingSlash.$root->toString().'/a.txt', $this->userId);
            $this->assertTrue($resolved->getLastId()->equals($file));
            $this->assertSame($root->toString().'/a.txt', $resolved->getPath());
        }
    }

    public function testUrlPrefixIsOnlyAnInputConcern(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'a.txt');
        $service = $this->service();
        $custom = $service->resolve(Request::create('/dav/'.$root->toString().'/a.txt'), $this->userId, false, '/dav');
        $this->assertTrue($custom->getLastId()->equals($file));
        $this->assertSame($root->toString().'/a.txt', $custom->getPath());
    }

    public function testCanReadRoot(): void
    {
        $root = $this->folder(null, 'root');
        $service = $this->service();
        $request = Request::create('/webdav/'.$root->toString().'/missing/a.txt');

        $this->assertTrue($service->canReadRoot($request, $this->userId));

        $this->hidden[$root->toString()] = true;
        $this->assertFalse($this->service()->canReadRoot($request, $this->userId));
        $this->assertFalse($this->service()->canReadRoot(Request::create('/dav/'.$root->toString().'/'), $this->userId, '/dav'));
    }

    public function testCanReadRootOfAnInvalidPathIsABadRequest(): void
    {
        $this->expectException(Client400BadContentException::class);

        $this->service()->canReadRoot(Request::create('/webdav/not-a-uuid'), $this->userId);
    }

    public function testInvalidRootIsABadRequest(): void
    {
        foreach (['/webdav', '/webdav/', '/webdav/not-a-uuid', '/other/'.Uuid::generate()->toString(), '/webdav/'.Uuid::generate()->toHex(), '/webdav/'.str_repeat('a', 37)] as $path) {
            try {
                $this->service()->resolve(Request::create($path), $this->userId);
                $this->fail('Expected 400 for '.$path);
            } catch (Client400BadContentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMalformedRequestUrisAreABadRequest(): void
    {
        // parse_url() fails on some of these and reads `//x/y` as host and path
        foreach (['///', 'http:///x', '/a:80', '//webdav/'.Uuid::generate()->toString(), '/webdav//'] as $uri) {
            $request = new Request();
            $request->server->set('REQUEST_URI', $uri);
            try {
                $this->service()->resolve($request, $this->userId);
                $this->fail('Expected 400 for '.$uri);
            } catch (Client400BadContentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testQueryStringAndFragmentAreNotPartOfThePath(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'a.txt');
        $request = new Request();
        $request->server->set('REQUEST_URI', '/webdav/'.$root->toString().'/a.txt?x=/b#c');
        $this->assertTrue($this->service()->resolve($request, $this->userId)->getLastId()->equals($file));
    }

    // canonical paths

    public function testCanonicalPathIsRecognized(): void
    {
        $root = $this->folder(null, 'root');
        $docs = $this->folder($root, 'docs');
        $this->file($docs, 'a.txt');
        $this->assertTrue($this->resolve($root, '/docs/a.txt')->isCanonical());
        $this->assertTrue($this->resolve($root, '/docs/')->isCanonical());
        $this->assertTrue($this->resolve($root, '/')->isCanonical());
        // percent-encoding does not matter
        $this->assertTrue($this->resolve($root, '/%64ocs/')->isCanonical());
    }

    public function testMissingOrSuperfluousTrailingSlashIsNotCanonical(): void
    {
        $root = $this->folder(null, 'root');
        $docs = $this->folder($root, 'docs');
        $this->file($docs, 'a.txt');
        $folder = $this->resolve($root, '/docs');
        $this->assertFalse($folder->isCanonical());
        $this->assertSame($root->toString().'/docs/', $folder->getCanonicalPath());
        $this->assertFalse($this->resolve($root, '')->isCanonical());
        $file = $this->resolve($root, '/docs/a.txt/');
        $this->assertFalse($file->isCanonical());
        $this->assertSame($root->toString().'/docs/a.txt', $file->getCanonicalPath());
    }

    public function testNfdPathIsCanonical(): void
    {
        $root = $this->folder(null, 'root');
        $this->file($root, "caf\u{00E9}.txt");
        $resolved = $this->resolve($root, '/'.rawurlencode("cafe\u{0301}.txt"));
        // clients like macOS always send NFD, redirecting every one of their requests would be pointless
        $this->assertTrue($resolved->isCanonical());
        $this->assertSame($root->toString().'/caf%C3%A9.txt', $resolved->getCanonicalPath());
    }

    public function testSuffixedFormOfAnUnconflictedElementIsNotCanonical(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'Foo.pdf');
        $resolved = $this->resolve($root, sprintf('/Foo (%s).pdf', $this->tail($file)));
        $this->assertFalse($resolved->isCanonical());
        $this->assertSame($root->toString().'/Foo.pdf', $resolved->getCanonicalPath());
    }

    public function testAlternativeSuffixFormsAreNotCanonical(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'a.tar.gz');
        $this->file($root, 'a.tar.gz');
        $tail = $this->tail($a);
        $this->assertTrue($this->resolve($root, sprintf('/a (%s).tar.gz', $tail))->isCanonical());
        $alternative = $this->resolve($root, sprintf('/a.tar (%s).gz', $tail));
        $this->assertFalse($alternative->isCanonical());
        $this->assertSame(sprintf('%s/a%%20%%28%s%%29.tar.gz', $root->toString(), $tail), $alternative->getCanonicalPath());
        // without the optional space
        $this->assertFalse($this->resolve($root, sprintf('/a(%s).tar.gz', $tail))->isCanonical());
    }

    public function testOneNonCanonicalSegmentInTheMiddleMakesThePathNonCanonical(): void
    {
        $root = $this->folder(null, 'root');
        $docs = $this->folder($root, 'docs');
        $file = $this->file($docs, 'a.txt');
        $resolved = $this->resolve($root, sprintf('/docs (%s)/a.txt', $this->tail($docs)));
        $this->assertFalse($resolved->isCanonical());
        $this->assertSame($root->toString().'/docs/a.txt', $resolved->getCanonicalPath());
        $this->assertTrue($resolved->getLastId()->equals($file));
    }

    public function testNewTargetCanonicalHrefAppendsTheNewName(): void
    {
        $root = $this->folder(null, 'root');
        $docs = $this->folder($root, 'docs');
        $resolved = $this->resolve($root, '/docs/new%20file.txt', true);
        $this->assertTrue($resolved->isCanonical());
        $this->assertSame($root->toString().'/docs/new%20file.txt', $resolved->getCanonicalPath());
        $this->assertNotNull($docs);
        $outdated = $this->resolve($root, sprintf('/docs (%s)/new.txt', $this->tail($docs)), true);
        $this->assertFalse($outdated->isCanonical());
        $this->assertSame($root->toString().'/docs/new.txt', $outdated->getCanonicalPath());
    }

    public function testUnknownRootIsNotFound(): void
    {
        $this->assertNotFound(fn () => $this->resolve(Uuid::generate()));
    }

    // root handling

    public function testAnyTypeCanBeTheRoot(): void
    {
        $root = $this->repository->add(null, 'thing', ['Thing']);
        $child = $this->file($root, 'a.txt');
        $this->assertSame([$root->toString().'/a.txt'], $this->listing($root));
        $this->assertTrue($this->resolve($root, '/a.txt')->getLastId()->equals($child));
    }

    public function testImplicitFileAsRootListsItsChildren(): void
    {
        $root = $this->repository->add(null, 'implicit', ['Thing'], true);
        $this->file($root, 'a.txt');
        $this->assertSame([$root->toString().'/a.txt'], $this->listing($root));
    }

    public function testExplicitFileAsRootIsABadRequest(): void
    {
        $root = $this->file(null, 'a.txt');
        $this->expectException(Client400BadContentException::class);
        $this->resolve($root);
    }

    public function testInaccessibleRootIsNotFound(): void
    {
        $root = $this->folder(null, 'root');
        $this->hidden[$root->toString()] = true;
        $this->assertNotFound(fn () => $this->resolve($root));
    }

    public function testInaccessibleFileRootIsNotFoundInsteadOfBadRequest(): void
    {
        $root = $this->file(null, 'a.txt');
        $this->hidden[$root->toString()] = true;
        $this->assertNotFound(fn () => $this->resolve($root));
    }

    // parsing

    public function testNfdSegmentResolvesToTheNfcName(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, "caf\u{00E9}.txt");
        $nfd = rawurlencode("cafe\u{0301}.txt");
        $this->assertTrue($this->resolve($root, '/'.$nfd)->getLastId()->equals($file));
    }

    public function testStoredNfdNamesAreComparedAsNfc(): void
    {
        $root = $this->folder(null, 'root');
        $this->file($root, "cafe\u{0301}.txt");
        // legacy names which were stored without normalization are listed in NFC
        $this->assertSame([$root->toString().'/caf%C3%A9.txt'], $this->listing($root));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badSegmentProvider(): iterable
    {
        yield 'encoded slash' => ['/a%2Fb'];
        yield 'encoded backslash' => ['/a%5Cb'];
        yield 'dot' => ['/.'];
        yield 'double dot' => ['/..'];
        yield 'encoded double dot' => ['/%2e%2e'];
        yield 'mixed encoded double dot' => ['/%2e.'];
        yield 'empty segment' => ['/a//b'];
        yield 'invalid utf-8' => ['/%FF'];
        yield 'forbidden character' => ['/a%3Fb'];
    }

    #[DataProvider('badSegmentProvider')]
    public function testBadSegmentsAreRejected(string $path): void
    {
        $root = $this->folder(null, 'root');
        $this->expectException(Client400BadContentException::class);
        $this->resolve($root, $path);
    }

    public function testSegmentsAreDecodedExactlyOnce(): void
    {
        $root = $this->folder(null, 'root');
        $literal = $this->file($root, '100%25.txt');
        $plain = $this->file($root, '100%.txt');
        $this->assertTrue($this->resolve($root, '/100%2525.txt')->getLastId()->equals($literal));
        $this->assertTrue($this->resolve($root, '/100%25.txt')->getLastId()->equals($plain));
    }

    public function testPlusIsNotASpace(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'a+b.txt');
        $this->file($root, 'a b.txt');
        $this->assertTrue($this->resolve($root, '/a+b.txt')->getLastId()->equals($file));
    }

    // names

    public function testNamelessElementIsReachableByItsIdTail(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, null);
        $this->assertTrue($this->resolve($root, '/'.$this->tail($file))->getLastId()->equals($file));
        $this->assertSame([$root->toString().'/'.$this->tail($file)], $this->listing($root));
    }

    public function testInvalidNameFallsBackToTheIdTail(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'a*b.txt');
        $this->assertTrue($this->resolve($root, '/'.$this->tail($file))->getLastId()->equals($file));
    }

    public function testNamelessSiblingsWithTheSameTailUseTheFullForm(): void
    {
        $root = $this->folder(null, 'root');
        $first = $this->file($root, null);
        $second = $this->repository->add($root, null, ['File'], true, WebDavNameServiceTest::uuidWithSameTail($first));
        $tail = $this->tail($first);
        $this->assertSame(
            [
                sprintf('%s/%s%%20%%28%s%%29', $root->toString(), $tail, $first->toString()),
                sprintf('%s/%s%%20%%28%s%%29', $root->toString(), $tail, $second->toString()),
            ],
            $this->listing($root)
        );
        $this->assertTrue($this->resolve($root, sprintf('/%s (%s)', $tail, $second->toString()))->getLastId()->equals($second));
        // the short form is ambiguous
        $this->assertNotFound(fn () => $this->resolve($root, sprintf('/%s (%s)', $tail, $tail)));
    }

    // conflicts

    public function testSiblingsWithTheSameNameGetTheShortFormAndTheirPlainNameIsNotFound(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'Foo.pdf');
        $b = $this->file($root, 'Foo.pdf');
        $this->assertTrue($this->resolve($root, sprintf('/Foo (%s).pdf', $this->tail($a)))->getLastId()->equals($a));
        $this->assertTrue($this->resolve($root, sprintf('/Foo (%s).pdf', $this->tail($b)))->getLastId()->equals($b));
        $this->assertNotFound(fn () => $this->resolve($root, '/Foo.pdf'));
    }

    public function testSpaceBeforeTheSuffixIsOptional(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'Foo.pdf');
        $this->file($root, 'Foo.pdf');
        $this->assertTrue($this->resolve($root, sprintf('/Foo(%s).pdf', $this->tail($a)))->getLastId()->equals($a));
    }

    public function testListingContainsTheShortForms(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'Foo.pdf');
        $b = $this->file($root, 'Foo.pdf');
        $this->assertSame(
            [
                sprintf('%s/Foo%%20%%28%s%%29.pdf', $root->toString(), $this->tail($a)),
                sprintf('%s/Foo%%20%%28%s%%29.pdf', $root->toString(), $this->tail($b)),
            ],
            $this->listing($root)
        );
    }

    public function testClashBetweenShortFragmentsSwitchesToTheFullForm(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'Foo.pdf');
        $b = $this->repository->add($root, 'Foo.pdf', ['File'], true, WebDavNameServiceTest::uuidWithSameTail($a));
        $this->assertSame(
            [
                sprintf('%s/Foo%%20%%28%s%%29.pdf', $root->toString(), $a->toString()),
                sprintf('%s/Foo%%20%%28%s%%29.pdf', $root->toString(), $b->toString()),
            ],
            $this->listing($root)
        );
        $this->assertTrue($this->resolve($root, sprintf('/Foo (%s).pdf', $b->toString()))->getLastId()->equals($b));
        $this->assertNotFound(fn () => $this->resolve($root, sprintf('/Foo (%s).pdf', $this->tail($a))));
    }

    public function testLiteralNameEqualToAShortFormSwitchesTheGeneratedOneToTheFullForm(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'Foo.pdf');
        $b = $this->file($root, 'Foo.pdf');
        $literal = $this->file($root, sprintf('Foo (%s).pdf', $this->tail($a)));
        $this->assertTrue($this->resolve($root, sprintf('/Foo (%s).pdf', $this->tail($a)))->getLastId()->equals($literal));
        $this->assertTrue($this->resolve($root, sprintf('/Foo (%s).pdf', $a->toString()))->getLastId()->equals($a));
        $this->assertTrue($this->resolve($root, sprintf('/Foo (%s).pdf', $this->tail($b)))->getLastId()->equals($b));
    }

    public function testSuffixedPathStillResolvesAfterTheConflictIsGone(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'Foo.pdf');
        $b = $this->file($root, 'Foo.pdf');
        $suffixed = sprintf('/Foo (%s).pdf', $this->tail($a));
        $this->repository->remove($b);
        $resolved = $this->resolve($root, $suffixed);
        $this->assertTrue($resolved->getLastId()->equals($a));
        // the canonical segment is the plain name again
        $this->assertSame($root->toString().'/Foo.pdf', $resolved->getPath());
        $this->assertTrue($this->resolve($root, '/Foo.pdf')->getLastId()->equals($a));
    }

    public function testAHiddenSiblingStillCausesASuffix(): void
    {
        $root = $this->folder(null, 'root');
        $visible = $this->file($root, 'Foo.pdf');
        $hidden = $this->file($root, 'Foo.pdf');
        $this->hidden[$hidden->toString()] = true;
        $this->assertSame([sprintf('%s/Foo%%20%%28%s%%29.pdf', $root->toString(), $this->tail($visible))], $this->listing($root));
        $this->assertNotFound(fn () => $this->resolve($root, '/Foo.pdf'));
        $this->assertNotFound(fn () => $this->resolve($root, sprintf('/Foo (%s).pdf', $this->tail($hidden))));
    }

    public function testHiddenAndMissingElementsAreAnsweredIdentically(): void
    {
        $root = $this->folder(null, 'root');
        $hidden = $this->file($root, 'secret.txt');
        $this->hidden[$hidden->toString()] = true;
        foreach (['/secret.txt', '/missing.txt'] as $path) {
            try {
                $this->resolve($root, $path);
                $this->fail('Expected 404');
            } catch (Client404NotFoundException $exception) {
                $this->assertSame(404, $exception->getStatus());
            }
        }
    }

    public function testUnreadableChildrenAreRemovedFromTheListing(): void
    {
        $root = $this->folder(null, 'root');
        $this->file($root, 'a.txt');
        $hidden = $this->file($root, 'b.txt');
        $this->hidden[$hidden->toString()] = true;
        $this->assertSame([$root->toString().'/a.txt'], $this->listing($root));
    }

    public function testChildGainingABinaryChangesTheParentAndCanRenameSiblings(): void
    {
        $root = $this->folder(null, 'root');
        // `Report` is an element with a binary: an implicit file
        $report = $this->repository->add($root, 'Report', ['Thing'], true);
        // a second `Report` which only has a non-file child, so it is invisible
        $second = $this->repository->add($root, 'Report', ['Thing']);
        $note = $this->repository->add($second, 'note', ['Note']);
        $this->assertSame([$root->toString().'/Report'], $this->listing($root));
        $this->assertTrue($this->resolve($root, '/Report')->getLastId()->equals($report));

        // the note gains a binary: `second` turns into an implicit folder and now conflicts with `Report`
        $this->repository->setHasFile($note, true);
        $this->assertSame(
            [
                sprintf('%s/Report%%20%%28%s%%29', $root->toString(), $this->tail($report)),
                sprintf('%s/Report%%20%%28%s%%29/', $root->toString(), $this->tail($second)),
            ],
            $this->listing($root)
        );
        $this->assertNotFound(fn () => $this->resolve($root, '/Report'));
        $this->assertTrue($this->resolve($root, sprintf('/Report (%s)', $this->tail($second)).'/note')->getLastId()->equals($note));
    }

    // extensions

    public function testTarGzResolvesWithBothSuffixPlacements(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'a.tar.gz');
        $this->file($root, 'a.tar.gz');
        $tail = $this->tail($a);
        $this->assertSame(sprintf('%s/a%%20%%28%s%%29.tar.gz', $root->toString(), $tail), $this->resolve($root, sprintf('/a (%s).tar.gz', $tail))->getPath());
        $this->assertTrue($this->resolve($root, sprintf('/a (%s).tar.gz', $tail))->getLastId()->equals($a));
        $this->assertTrue($this->resolve($root, sprintf('/a.tar (%s).gz', $tail))->getLastId()->equals($a));
    }

    public function testDotfileSuffixResolvesWithAndWithoutTheSpace(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, '.gitignore');
        $this->file($root, '.gitignore');
        $tail = $this->tail($a);
        $this->assertSame(sprintf('%s/%%28%s%%29.gitignore', $root->toString(), $tail), $this->resolve($root, sprintf('/(%s).gitignore', $tail))->getPath());
        $this->assertTrue($this->resolve($root, sprintf('/(%s).gitignore', $tail))->getLastId()->equals($a));
        $this->assertTrue($this->resolve($root, sprintf('/ (%s).gitignore', $tail))->getLastId()->equals($a));
    }

    public function testSuffixWithoutAnExtension(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'Makefile');
        $this->file($root, 'Makefile');
        $this->assertTrue($this->resolve($root, sprintf('/Makefile (%s)', $this->tail($a)))->getLastId()->equals($a));
    }

    // whitespace in names

    public function testLeadingAndTrailingWhitespaceIsKeptInSegments(): void
    {
        $root = $this->folder(null, 'root');
        $leading = $this->file($root, ' a.txt');
        $trailing = $this->file($root, 'b.txt ');
        $this->assertSame([$root->toString().'/%20a.txt', $root->toString().'/b.txt%20'], $this->listing($root));
        $this->assertTrue($this->resolve($root, '/%20a.txt')->getLastId()->equals($leading));
        $this->assertTrue($this->resolve($root, '/b.txt%20')->getLastId()->equals($trailing));
        $this->expectException(Client404NotFoundException::class);
        $this->resolve($root, '/a.txt');
    }

    public function testConflictingNamesWithLeadingWhitespaceResolveViaTheirSuffix(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, ' a.pdf');
        $b = $this->file($root, ' a.pdf');
        $this->file($root, 'a.pdf');
        foreach ([$a, $b] as $element) {
            $this->assertTrue($this->resolve($root, sprintf('/%%20a (%s).pdf', $this->tail($element)))->getLastId()->equals($element));
            $this->assertTrue($this->resolve($root, sprintf('/%%20a(%s).pdf', $this->tail($element)))->getLastId()->equals($element));
        }
        $this->assertContains($root->toString().'/%20a%20%28'.$this->tail($a).'%29.pdf', $this->listing($root));
    }

    public function testConflictingNamesWithTrailingWhitespaceResolveViaTheirSuffix(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'a .pdf');
        $b = $this->file($root, 'a .pdf');
        $this->assertTrue($this->resolve($root, sprintf('/a  (%s).pdf', $this->tail($a)))->getLastId()->equals($a));
        $this->assertTrue($this->resolve($root, sprintf('/a  (%s).pdf', $this->tail($b)))->getLastId()->equals($b));
    }

    public function testConflictingNamesWhichEndWithWhitespaceBeforeNoExtension(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, 'notes ');
        $this->file($root, 'notes ');
        $this->assertTrue($this->resolve($root, sprintf('/notes  (%s)', $this->tail($a)))->getLastId()->equals($a));
    }

    public function testConflictingWhitespaceNamesWithEmptyBase(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, ' .gitignore');
        $this->file($root, ' .gitignore');
        $this->assertTrue($this->resolve($root, sprintf('/%%20%%20(%s).gitignore', $this->tail($a)))->getLastId()->equals($a));
    }

    public function testWhitespaceOnlyNamesFallBackToTheIdTail(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->file($root, '   ');
        $this->assertTrue($this->resolve($root, '/'.$this->tail($a))->getLastId()->equals($a));
    }

    public function testNewNameKeepsWhitespace(): void
    {
        $root = $this->folder(null, 'root');
        $resolved = $this->service()->resolve($this->request($root, '/%20new%20name%20.txt'), $this->userId, true);
        $this->assertSame(' new name .txt', $resolved->newName);
    }

    // tree

    public function testCycleIsHiddenInListingAndNotFoundOnResolve(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->folder($root, 'A');
        $b = $this->folder($a, 'B');
        $this->repository->own($b, $a);
        $this->assertSame([], $this->listing($root, '/A/B'));
        $this->assertNotFound(fn () => $this->resolve($root, '/A/B/A'));
        $this->assertTrue($this->resolve($root, '/A/B')->getLastId()->equals($b));
        // reached directly, the cycle shows up one step later
        $this->assertSame([$a->toString().'/B/'], $this->listing($a));
    }

    public function testCycleThroughTheRoot(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->folder($root, 'A');
        $this->repository->own($a, $root);
        $this->assertSame([], $this->listing($root, '/A'));
        $this->assertNotFound(fn () => $this->resolve($root, '/A/root'));
    }

    public function testNamesDoNotDependOnThePath(): void
    {
        $root = $this->folder(null, 'root');
        $a = $this->folder($root, 'A');
        $b = $this->folder($a, 'Same');
        $this->folder($a, 'Same');
        // `b` is part of the path to its sibling's listing, but the segments of the siblings stay the same
        $viaA = $this->listing($root, '/A');
        $this->assertCount(2, $viaA);
        $this->assertStringContainsString($this->tail($b), $viaA[0]);
    }

    public function testImplicitFolderVersusImplicitFilePrecedence(): void
    {
        $root = $this->folder(null, 'root');
        $both = $this->repository->add($root, 'both', ['Thing'], true);
        $this->file($both, 'inner.txt');
        $onlyBinary = $this->repository->add($root, 'binary', ['Thing'], true);
        $this->assertSame(
            [$root->toString().'/both/', $root->toString().'/binary'],
            $this->listing($root)
        );
        $this->assertSame(WebDavNodeKind::IMPLICIT_FOLDER, $this->resolve($root, '/both')->getLastElement()?->kind);
        $this->assertSame(WebDavNodeKind::IMPLICIT_FILE, $this->resolve($root, '/binary')->getLastElement()?->kind);
        $this->assertNotNull($onlyBinary);
        // the binary of an implicit folder is not reachable, only its children are
        $this->assertSame([$both->toString().'/inner.txt'], $this->listing($both));
    }

    public function testFileOwningFilesStaysAFile(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'a.txt');
        $this->file($file, 'inner.txt');
        $this->assertSame([$root->toString().'/a.txt'], $this->listing($root));
        $this->assertSame(WebDavNodeKind::FILE, $this->resolve($root, '/a.txt')->getLastElement()?->kind);
        $this->assertNotFound(fn () => $this->resolve($root, '/a.txt/inner.txt'));
    }

    public function testFolderTypeBeatsEverything(): void
    {
        $root = $this->folder(null, 'root');
        $folder = $this->repository->add($root, 'f', ['Folder'], true);
        $this->assertSame(WebDavNodeKind::FOLDER, $this->resolve($root, '/f')->getLastElement()?->kind);
        $this->assertNotNull($folder);
    }

    public function testElementOwningOnlyNonFileNodesIsInvisible(): void
    {
        $root = $this->folder(null, 'root');
        $thing = $this->repository->add($root, 'thing', ['Thing']);
        $this->repository->add($thing, 'note', ['Note']);
        $this->assertSame([], $this->listing($root));
        $this->assertNotFound(fn () => $this->resolve($root, '/thing'));
    }

    public function testInvisibleSiblingsDoNotCauseSuffixes(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'Foo.pdf');
        $this->repository->add($root, 'Foo.pdf', ['Thing']);
        $this->assertSame([$root->toString().'/Foo.pdf'], $this->listing($root));
        $this->assertTrue($this->resolve($root, '/Foo.pdf')->getLastId()->equals($file));
    }

    public function testListingOfAFileIsABadRequest(): void
    {
        $root = $this->folder(null, 'root');
        $this->file($root, 'a.txt');
        $service = $this->service();
        $resolved = $service->resolve($this->request($root, '/a.txt'), $this->userId);
        $this->expectException(Client400BadContentException::class);
        $service->listChildren($resolved, $this->userId);
    }

    public function testListingOfTooManyChildrenIsForbidden(): void
    {
        $root = $this->folder(null, 'root');
        for ($i = 0; $i < WebDavPathService::MAX_CHILDREN + 1; ++$i) {
            $this->repository->add($root, 'child-'.$i, ['Thing'], true);
        }
        $service = $this->service();
        $resolved = $service->resolve($this->request($root), $this->userId);
        $this->expectException(Client403ForbiddenException::class);
        $service->listChildren($resolved, $this->userId);
    }

    public function testListingOfExactlyTheMaximumNumberOfChildrenIsAllowed(): void
    {
        $root = $this->folder(null, 'root');
        for ($i = 0; $i < WebDavPathService::MAX_CHILDREN; ++$i) {
            $this->repository->add($root, 'child-'.$i, ['Thing'], true);
        }
        $this->assertCount(WebDavPathService::MAX_CHILDREN, $this->listing($root));
    }

    // write targets

    public function testMissingLastSegmentBecomesTheNewName(): void
    {
        $root = $this->folder(null, 'root');
        $docs = $this->folder($root, 'docs');
        $resolved = $this->resolve($root, '/docs/'.rawurlencode("ne\u{0301}w.txt"), true);
        $this->assertTrue($resolved->isNew());
        $this->assertSame("n\u{00E9}w.txt", $resolved->newName);
        $this->assertTrue($resolved->getLastId()->equals($docs));
        $this->assertSame($root->toString().'/docs/', $resolved->getPath());
    }

    public function testNameWhichLooksSuffixedIsAllowedAsNewName(): void
    {
        $root = $this->folder(null, 'root');
        $resolved = $this->resolve($root, '/Foo (x7Kq9mPa).pdf', true);
        $this->assertSame('Foo (x7Kq9mPa).pdf', $resolved->newName);
        $this->assertTrue($resolved->getLastId()->equals($root));
    }

    public function testNewTargetOnlyForTheLastSegment(): void
    {
        $root = $this->folder(null, 'root');
        $this->assertNotFound(fn () => $this->resolve($root, '/missing/new.txt', true));
    }

    public function testNewTargetNeedsTheFlag(): void
    {
        $root = $this->folder(null, 'root');
        $this->assertNotFound(fn () => $this->resolve($root, '/new.txt'));
    }

    public function testNewTargetBelowAFileIsNotFound(): void
    {
        $root = $this->folder(null, 'root');
        $this->file($root, 'a.txt');
        $this->assertNotFound(fn () => $this->resolve($root, '/a.txt/new.txt', true));
    }

    public function testExistingTargetIsNotNewEvenWithTheFlag(): void
    {
        $root = $this->folder(null, 'root');
        $file = $this->file($root, 'a.txt');
        $resolved = $this->resolve($root, '/a.txt', true);
        $this->assertFalse($resolved->isNew());
        $this->assertTrue($resolved->getLastId()->equals($file));
    }

    public function testNewTargetRespectsInvalidNames(): void
    {
        $root = $this->folder(null, 'root');
        $this->expectException(Client400BadContentException::class);
        $this->resolve($root, '/..', true);
    }
}
