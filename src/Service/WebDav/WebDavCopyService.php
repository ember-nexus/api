<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Contract\NodeElementInterface;
use App\Contract\WebDav\WebDavTreeRepositoryInterface;
use App\EventSystem\ElementFileReplace\Event\ElementFileReplaceEvent;
use App\Exception\Client423LockedException;
use App\Exception\ProblemJsonException;
use App\Exception\QueueConsumerStopException;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\CreateElementFromRawDataService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\FileNameService;
use App\Service\Lock\ElementLockGuardService;
use App\Service\S3Service;
use App\Service\Schema\SchemaFileRuleService;
use App\Service\Schema\TypeWriteLockService;
use App\Service\UploadService;
use App\Type\AccessType;
use App\Type\RelationElement;
use App\Type\S3\FileOperation;
use App\Type\Uuid;
use App\Type\WebDav\WebDavCopyItem;
use App\Type\WebDav\WebDavCopyJob;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Executes a planned `COPY`, within the request or in `cron:copy-descendants`. Access, locks and cycles have to be
 * checked before, see {@see WebDavCopyPlanner}.
 *
 * Files are copied before the elements which refer to them are written, so that a failure leaves unused files behind but
 * never an element without its file.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class WebDavCopyService
{
    private const int BATCH_SIZE = 25;
    private const string UPLOAD_ERROR = 'The element was replaced, the upload was stopped.';

    public function __construct(
        private ElementManager $elementManager,
        private ElementService $elementService,
        private WebDavMoveRepository $repository,
        private WebDavTreeRepositoryInterface $treeRepository,
        private WebDavTakeoverService $takeoverService,
        private WebDavFileService $fileService,
        private WebDavNameService $nameService,
        private CreateElementFromRawDataService $createElementFromRawDataService,
        private FileNameService $fileNameService,
        private SchemaFileRuleService $schemaFileRuleService,
        private TypeWriteLockService $typeWriteLockService,
        private UploadService $uploadService,
        private ElementLockGuardService $elementLockGuardService,
        private WebDavRequestLockService $requestLockService,
        private S3Service $s3Service,
        private AccessChecker $accessChecker,
        private AuthProvider $authProvider,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
    }

    /**
     * The whole job at once: either everything is written, or an exception is thrown before the first element is.
     */
    public function copy(WebDavCopyJob $job): void
    {
        if (null !== $job->replacedId) {
            $this->replace($job, $job->replacedId);

            return;
        }
        $this->write($job, range(0, count($job->items) - 1), false);
    }

    /**
     * Only the copied element itself, without its content, and without its file if that is too large.
     */
    public function createRoot(WebDavCopyJob $job): void
    {
        $this->write($job, [0], false);
    }

    /**
     * Handles one queued job. Elements which exist already are skipped, so a job which failed half way can simply be
     * handled again. Sources which are gone or not readable anymore are skipped, as is what the user may not change
     * anymore, and the job stops if the copy itself has been deleted in the meantime.
     *
     * @param array<string, mixed> $message
     *
     * @return int number of created or changed elements
     *
     * @throws QueueConsumerStopException if the job has to wait, e.g. while a schema change locks a type
     */
    public function copyQueued(array $message): int
    {
        $job = WebDavCopyJob::fromMessage($message);
        // changes are attributed to the user whose request copies the content
        $this->authProvider->setUserAndToken($job->userId);
        try {
            return null === $job->replacedId ? $this->copyContent($job) : $this->copyFileInto($job, $job->replacedId);
        } catch (Client423LockedException $exception) {
            throw new QueueConsumerStopException($exception->getDetail(), previous: $exception);
        }
    }

    private function copyContent(WebDavCopyJob $job): int
    {
        $rootId = $job->items[0]->copyId;
        $count = 0;
        /** @var list<int> $ownerless */
        $ownerless = [];
        $pending = array_keys($job->items);
        // an item whose first owner was left out may get another one which is created after it, so these are tried again
        do {
            $written = 0;
            $ownerless = [];
            foreach (array_chunk($pending, self::BATCH_SIZE) as $indices) {
                if (null === $this->elementManager->getNode($rootId)) {
                    $this->logger->info(sprintf("WebDAV: stopping a copy, its destination '%s' is gone.", $rootId->toString()));

                    return $count;
                }
                if (null === $this->elementManager->getNode($job->parentId)
                    || !$this->accessChecker->hasAccessToElement($job->userId, $job->parentId, AccessType::CREATE)) {
                    return $count;
                }
                $written += $this->write($job, $indices, true, $ownerless);
            }
            $count += $written;
            $pending = $ownerless;
        } while ($written > 0 && [] !== $pending);

        $root = $this->elementManager->getNode($rootId);
        // a file which the user has written in the meantime stays
        // it can be deleted while its content is written
        // @phpstan-ignore notIdentical.alwaysTrue
        if ($job->rootFilePending && null !== $root && !$this->elementService->hasFile($root)) {
            $count += $this->copyFileInto($job, $rootId);
        }

        return $count;
    }

    /**
     * Copies the file of the source of the job into an existing element, under the same locks as a request would hold.
     *
     * @return int number of changed elements
     */
    private function copyFileInto(WebDavCopyJob $job, Uuid $targetId): int
    {
        $sourceId = $job->items[0]->sourceId;
        $release = $this->requestLockService->lockElement($targetId)
            ?? throw new QueueConsumerStopException(sprintf("Element '%s' is busy.", $targetId->toString()));
        try {
            $target = $this->elementManager->getNode($targetId);
            $source = $this->elementManager->getNode($sourceId);
            if (null === $target || null === $source || !$this->elementService->hasFile($source)
                || !$this->accessChecker->hasAccessToElement($job->userId, $sourceId, AccessType::READ)
                || !$this->accessChecker->hasAccessToElement($job->userId, $targetId, AccessType::UPDATE)) {
                return 0;
            }
            if (!$this->elementLockGuardService->canStillModify($job->userId, $targetId, $job->lockTokenHashes)) {
                $this->logger->warning(sprintf("WebDAV: element '%s' has been locked, its content is not replaced.", $targetId->toString()));

                return 0;
            }
            $this->typeWriteLockService->assertNotLocked((string) $target->getLabel());
            $this->replace($job, $targetId);

            return 1;
        } catch (Client423LockedException $exception) {
            throw $exception;
        } catch (ProblemJsonException $exception) {
            $this->logger->warning(sprintf("WebDAV: element '%s' could not be copied: %s", $sourceId->toString(), $exception->getDetail()));

            return 0;
        } finally {
            $release();
        }
    }

    private function replace(WebDavCopyJob $job, Uuid $targetId): void
    {
        $this->fileService->replaceBinary($job->items[0]->sourceId, $targetId, $job->segment, function () use ($targetId): void {
            $this->uploadService->failUnfinishedUploadsTargeting($targetId, self::UPLOAD_ERROR);
        });
    }

    /**
     * @param list<int> $indices   items of the job which are written together
     * @param bool      $queued    whether this happens after the request: items which can't be copied are left out instead
     *                             of failing
     * @param list<int> $ownerless receives the items which are left out because none of their owners exists
     *
     * @return int number of created elements
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
     */
    private function write(WebDavCopyJob $job, array $indices, bool $queued, array &$ownerless = []): int
    {
        $this->typeWriteLockService->assertNotLocked('OWNS');
        /** @var array<int, NodeElementInterface> $elements */
        $elements = [];
        /** @var list<RelationElement> $relations */
        $relations = [];
        /** @var list<array{FileOperation, FileOperation}> $files */
        $files = [];
        // whether the copy of an item exists, or is about to be written
        $exists = [];
        $isWritten = function (int $index) use ($job, &$exists): bool {
            return $exists[$index] ??= null !== $this->elementManager->getNode($job->items[$index]->copyId);
        };

        $linksByIndex = [];
        foreach ($job->items as $item) {
            foreach ($item->links as $link) {
                $linksByIndex[$link[0]][] = $link;
                if ($link[0] !== $link[1]) {
                    $linksByIndex[$link[1]][] = $link;
                }
            }
        }

        foreach ($indices as $index) {
            $item = $job->items[$index];
            if ($isWritten($index)) {
                continue;
            }
            $links = array_values(array_filter(
                $linksByIndex[$index] ?? [],
                static fn (array $link): bool => ($link[0] === $index || $isWritten($link[0])) && ($link[1] === $index || $isWritten($link[1]))
            ));
            if ($queued) {
                // a folder which has been locked in the meantime gets no new members
                $links = array_values(array_filter(
                    $links,
                    fn (array $link): bool => $link[0] === $index || $this->elementLockGuardService->canStillModify($job->userId, $job->items[$link[0]]->copyId, $job->lockTokenHashes)
                ));
            }
            // an element must not be created without an owner
            if (0 !== $index && [] === array_filter($links, static fn (array $link): bool => $link[1] === $index && $link[0] !== $index)) {
                $ownerless[] = $index;
                continue;
            }
            try {
                [$element, $file] = $this->buildElement($job, $index, $queued);
            } catch (Client423LockedException $exception) {
                throw $exception;
            } catch (ProblemJsonException $exception) {
                if (!$queued) {
                    throw $exception;
                }
                $this->logger->warning(sprintf("WebDAV: element '%s' could not be copied: %s", $item->sourceId->toString(), $exception->getDetail()));
                continue;
            }
            if (null === $element) {
                continue;
            }
            $elements[$index] = $element;
            $exists[$index] = true;
            if (null !== $file) {
                $files[] = $file;
            }
            if (0 === $index) {
                $relations[] = $this->createOwnsRelation($job->parentId, $item->copyId);
            }
            foreach ($links as [$parent, $child]) {
                $relations[] = $this->copyOwnsRelation($job->items[$parent], $job->items[$child]);
            }
        }

        foreach ([...$files, ...$this->takeoverService->takeFileCopies()] as [$source, $target]) {
            $this->s3Service->copyFile($source, $target);
        }
        foreach ([...array_values($elements), ...$relations] as $element) {
            $this->elementManager->create($element);
        }
        $this->elementManager->flush();
        foreach ($elements as $element) {
            if ($this->elementService->hasFile($element)) {
                $this->eventDispatcher->dispatch(new ElementFileReplaceEvent($this->elementService->getElementId($element)));
            }
        }

        return count($elements);
    }

    /**
     * @return array{NodeElementInterface|null, array{FileOperation, FileOperation}|null} the new element, which is not
     *                                                                                    written yet, and its file
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function buildElement(WebDavCopyJob $job, int $index, bool $checkSource): array
    {
        $item = $job->items[$index];
        $source = $this->elementManager->getNode($item->sourceId);
        if (null === $source || ($checkSource && !$this->accessChecker->hasAccessToElement($job->userId, $item->sourceId, AccessType::READ))) {
            return [null, null];
        }

        // the copy of an implicit file or folder is nothing but its name and file, its data stays where it is
        $type = $item->implicit ? ($item->collection ? 'Folder' : 'File') : (string) $source->getLabel();
        $properties = $item->implicit ? [] : $this->takeoverService->getCustomProperties($source);
        /** @var string|null $name */
        $name = $source->hasProperty('name') ? $source->getProperty('name') : null;
        if (0 === $index) {
            $name = $this->nameService->removeGeneratedSuffix($job->segment, $item->sourceId);
        } elseif ($item->implicit) {
            $node = $this->treeRepository->getNode($item->sourceId);
            $name = null === $node ? $name : $this->nameService->getDisplayName($node);
        }
        if (null !== $name) {
            $properties['name'] = $name;
        }
        $this->typeWriteLockService->assertNotLocked($type);
        $element = $this->createElementFromRawDataService->createElementFromRawData($item->copyId, $type, rawData: $properties);
        if (!$element instanceof NodeElementInterface) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected the copy to be a node.');
        }
        if (!$this->elementService->hasFile($source)) {
            return [$element, null];
        }

        $file = $source->getProperty('file');
        if (!is_array($file)) {
            throw $this->server500LogicErrorExceptionFactory->createFromTemplate('Expected the element to have a file.');
        }
        $extension = 0 === $index ? $this->fileNameService->getExtensionFromFileName($job->segment) : '';
        if ('' === $extension) {
            $extension = $this->elementService->getFileNameExtension($source);
        }
        $file['extension'] = $extension;
        $this->schemaFileRuleService->assertFilesEnabled($element);
        $this->fileService->assertFileAllowed($element, $file);
        if (0 === $index && $job->rootFilePending) {
            return [$element, null];
        }
        $element->addProperty('file', $file);
        $element->addProperty('hasFile', true);

        return [$element, [$this->fileService->getFileOperation($source), $this->fileService->createFileOperation($item->copyId, $extension)]];
    }

    private function createOwnsRelation(Uuid $parentId, Uuid $childId): RelationElement
    {
        $relation = new RelationElement();
        $relation->setId(Uuid::generate());
        $relation->setType('OWNS');
        $relation->setStart($parentId);
        $relation->setEnd($childId);

        return $relation;
    }

    /**
     * Between two copies the `OWNS` relation keeps the custom properties of the one between their sources.
     */
    private function copyOwnsRelation(WebDavCopyItem $parent, WebDavCopyItem $child): RelationElement
    {
        $ids = $this->repository->getOwnsRelationIds($parent->sourceId, $child->sourceId);
        $previous = [] === $ids ? null : $this->elementManager->getRelation($ids[0]);

        return null === $previous
            ? $this->createOwnsRelation($parent->copyId, $child->copyId)
            : $this->takeoverService->copyRelation($previous, 'OWNS', $parent->copyId, $child->copyId, false);
    }
}
