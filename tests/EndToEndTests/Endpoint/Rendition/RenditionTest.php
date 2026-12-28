<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Rendition;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Endpoint\Worker\WorkerTestTrait;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * The tokens are the ones of the reference dataset scenario `endpoint.rendition`: all of them belong to an admin, only
 * the capabilities differ.
 */
class RenditionTest extends BaseRequestTestCase
{
    use WorkerTestTrait;

    private const string WRITE_TOKEN = 'secret-token:e05bda7406cdd359793c69';
    private const string THUMBNAIL_ONLY_TOKEN = 'secret-token:82d04d91387feac8301df2';
    private const string NO_CAPABILITY_TOKEN = 'secret-token:76afd0a673f0efedfb6ec7';
    private const string FOREIGN_TOKEN = 'secret-token:46ed376a0f64eed3d1051b';

    private function createElementWithFile(string $content = 'source file'): string
    {
        $response = $this->runPostRequest('/', self::WRITE_TOKEN, ['type' => 'Data', 'data' => ['name' => 'rendition test']]);
        $this->assertSame(201, $response->getStatusCode());
        $id = basename($response->getHeader('Location')[0]);
        $this->assertContains($this->putBytes('/'.$id.'/file', $content, 'text/plain', self::WRITE_TOKEN)->getStatusCode(), [201, 204]);

        return $id;
    }

    private function putBytes(string $uri, string $content, string $contentType, string $token, array $headers = []): ResponseInterface
    {
        return $this->runUploadRequest('PUT', $uri, $content, $token, ['Content-Type' => $contentType, 'Content-Disposition' => 'attachment; filename="x.bin"', ...$headers]);
    }

    private function putWebp(string $id, string $name = 'thumbnail', string $content = 'RIFFxxxxWEBPVP8 data', string $token = self::WRITE_TOKEN): ResponseInterface
    {
        return $this->putBytes(sprintf('/%s/rendition/%s', $id, $name), $content, 'image/webp', $token);
    }

    public function testDefinitionsAreListedAndReadable(): void
    {
        $list = $this->runGetRequest('/rendition', self::NO_CAPABILITY_TOKEN);
        $this->assertSame(200, $list->getStatusCode());
        $names = array_column($this->getBody($list)['renditionDefinitions'], 'name');
        $this->assertContains('thumbnail', $names);
        $this->assertContains('thumbnail-small', $names);

        $this->assertSame(200, $this->runGetRequest('/rendition/thumbnail', self::NO_CAPABILITY_TOKEN)->getStatusCode());
        $this->assertSame(404, $this->runGetRequest('/rendition/unknown', self::NO_CAPABILITY_TOKEN)->getStatusCode());
    }

    public function testRenditionCanBeWrittenReadListedAndDeleted(): void
    {
        $id = $this->createElementWithFile();
        $created = $this->putWebp($id);
        $this->assertSame(201, $created->getStatusCode());
        $etag = $created->getHeaderLine('ETag');
        $this->assertStringStartsWith('"sha256:', $etag);

        $this->assertSame(204, $this->putWebp($id, content: 'RIFFyyyyWEBPVP8 other')->getStatusCode());

        $read = $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::NO_CAPABILITY_TOKEN);
        $this->assertSame(200, $read->getStatusCode());
        $this->assertSame('RIFFyyyyWEBPVP8 other', (string) $read->getBody());
        $this->assertSame('image/webp', $read->getHeaderLine('Content-Type'));
        $this->assertNotSame($etag, $read->getHeaderLine('ETag'));

        $this->assertSame(304, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::NO_CAPABILITY_TOKEN, ['If-None-Match' => $read->getHeaderLine('ETag')])->getStatusCode());
        $range = $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::NO_CAPABILITY_TOKEN, ['Range' => 'bytes=0-3']);
        $this->assertSame(206, $range->getStatusCode());
        $this->assertSame('RIFF', (string) $range->getBody());

        $list = $this->getBody($this->runGetRequest(sprintf('/%s/rendition', $id), self::NO_CAPABILITY_TOKEN));
        $this->assertContains('thumbnail', array_column($list['renditions'], 'name'));

        $this->assertSame(204, $this->runDeleteRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
        $this->assertSame(404, $this->runDeleteRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
    }

    public function testWritingNeedsTheCapability(): void
    {
        $id = $this->createElementWithFile();

        $this->assertSame(403, $this->putWebp($id, token: self::NO_CAPABILITY_TOKEN)->getStatusCode());
        $this->assertSame(403, $this->runDeleteRequest(sprintf('/%s/rendition/thumbnail', $id), self::NO_CAPABILITY_TOKEN)->getStatusCode());
        $this->assertSame(201, $this->putWebp($id, 'thumbnail', token: self::THUMBNAIL_ONLY_TOKEN)->getStatusCode());
        $this->assertSame(403, $this->putWebp($id, 'thumbnail-small', token: self::THUMBNAIL_ONLY_TOKEN)->getStatusCode());
    }

    public function testElementOfAnotherUserIsNotAccessible(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);

        $this->assertSame(404, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::FOREIGN_TOKEN)->getStatusCode());
        $this->assertSame(404, $this->putWebp($id, token: self::FOREIGN_TOKEN)->getStatusCode());
    }

    public function testUnknownRenditionNameAndElementWithoutFile(): void
    {
        $id = $this->createElementWithFile();
        $this->assertSame(404, $this->putWebp($id, 'unknown')->getStatusCode());

        $response = $this->runPostRequest('/', self::WRITE_TOKEN, ['type' => 'Data', 'data' => ['name' => 'no file']]);
        $withoutFile = basename($response->getHeader('Location')[0]);
        $this->assertSame(404, $this->putWebp($withoutFile)->getStatusCode());
        $this->assertSame(404, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $withoutFile), self::WRITE_TOKEN)->getStatusCode());
    }

    public function testMissingRenditionWithoutRenditionWorkerIs404(): void
    {
        $id = $this->createElementWithFile();

        $this->assertSame(404, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
    }

    public function testOversizedAndDigestMismatchingBodiesAreRejected(): void
    {
        $id = $this->createElementWithFile();

        $tooBig = $this->putWebp($id, 'thumbnail-small', str_repeat('a', 262145));
        $this->assertSame(400, $tooBig->getStatusCode());
        $wrongDigest = $this->putBytes(sprintf('/%s/rendition/thumbnail', $id), 'abc', 'image/webp', self::WRITE_TOKEN, ['Repr-Digest' => 'sha-256=:'.base64_encode(hash('sha256', 'other', true)).':']);
        $this->assertSame(400, $wrongDigest->getStatusCode());
        $incomplete = $this->putBytes(sprintf('/%s/rendition/thumbnail', $id), 'abc', 'image/webp', self::WRITE_TOKEN, ['Upload-Complete' => '?0']);
        $this->assertSame(400, $incomplete->getStatusCode());
    }

    public function testRenditionsAreHiddenAndRejectedInBodies(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);

        $element = $this->getBody($this->runGetRequest('/'.$id, self::WRITE_TOKEN));
        $this->assertArrayNotHasKey('_renditions', $element['data'] ?? $element);
        $this->assertSame(400, $this->runPatchRequest('/'.$id, self::WRITE_TOKEN, ['_renditions' => ['thumbnail' => []]])->getStatusCode());
        $this->assertSame(400, $this->runPostRequest('/', self::WRITE_TOKEN, ['type' => 'Data', 'data' => ['_renditions' => []]])->getStatusCode());
    }

    public function testRenditionsSurviveElementChangesButNotAChangedFile(): void
    {
        $id = $this->createElementWithFile('first');
        $this->putWebp($id);
        $this->assertSame(200, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());

        $this->assertSame(204, $this->runPatchRequest('/'.$id, self::WRITE_TOKEN, ['name' => 'changed'])->getStatusCode());
        $this->assertSame(204, $this->runPutRequest('/'.$id, self::WRITE_TOKEN, ['name' => 'replaced'])->getStatusCode());
        $this->assertSame(200, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());

        $this->putBytes('/'.$id.'/file', 'first', 'text/plain', self::WRITE_TOKEN);
        $this->assertSame(200, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode(), 'The same bytes keep the renditions.');

        $this->putBytes('/'.$id.'/file', 'second', 'text/plain', self::WRITE_TOKEN);
        $this->assertSame(404, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
    }

    public function testDeletingTheFileDeletesTheRenditions(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);

        $this->assertSame(204, $this->runDeleteRequest('/'.$id.'/file', self::WRITE_TOKEN)->getStatusCode());
        $this->assertSame(404, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
    }

    public function testWritingARenditionDoesNotChangeTheElementEtag(): void
    {
        $id = $this->createElementWithFile();
        $before = $this->runGetRequest('/'.$id, self::WRITE_TOKEN)->getHeaderLine('ETag');

        $this->putWebp($id);

        $this->assertSame($before, $this->runGetRequest('/'.$id, self::WRITE_TOKEN)->getHeaderLine('ETag'));
    }

    public function testAMissingRenditionIsRequestedFromRenditionWorkersOnly(): void
    {
        $type = $this->uniqueType('Lazy');
        $producer = $this->uniqueName('renderer');
        $other = $this->uniqueName('other');
        // only `delete` events, so every job of these workers comes from a request for a rendition
        $this->defineWorker($producer, $type, ['events' => ['delete'], 'renditions' => ['thumbnail']]);
        $this->defineWorker($other, $type, ['events' => ['delete']]);
        $this->assertSame(['thumbnail'], $this->getBody($this->runGetRequest('/worker/'.$producer, self::ADMIN_TOKEN))['data']['renditions']);
        $this->assertSame([], $this->getBody($this->runGetRequest('/worker/'.$other, self::ADMIN_TOKEN))['data']['renditions']);
        $id = $this->createTyped($type);
        $this->sendFile(self::WRITER_TOKEN, 'PUT', $id, 'source');
        $uri = sprintf('/%s/rendition/thumbnail', $id);

        $first = $this->runGetRequest($uri, self::WRITER_TOKEN);
        $this->assertSame(202, $first->getStatusCode(), (string) $first->getBody());
        $this->assertGreaterThan(0, (int) $first->getHeaderLine('Retry-After'));
        $this->assertSame(202, $this->runGetRequest($uri, self::WRITER_TOKEN)->getStatusCode());

        $job = $this->waitForJob($producer);
        $this->assertSame($id, $job['element']['id']);
        $this->assertSame('manual', $job['event']['type']);
        $this->assertNull($this->next($producer), 'Repeated requests are merged into one job.');
        $this->assertSame(202, $this->runGetRequest($uri, self::WRITER_TOKEN)->getStatusCode());
        $this->assertNull($this->next($producer), 'No further job while one is worked on.');
        $this->assertSame(404, $this->runGetRequest(sprintf('/%s/rendition/thumbnail-small', $id), self::WRITER_TOKEN)->getStatusCode(), 'No worker produces this name.');
        $undefined = ['events' => ['delete'], 'types' => [$type], 'renditions' => ['unknown'], 'user' => self::RUNNER_ID];
        $this->assertSame(400, $this->runPutRequest('/worker/'.$this->uniqueName('typo'), self::ADMIN_TOKEN, $undefined)->getStatusCode());
        $this->assertNull($this->next($other));

        // the worker user has no access to the element and no capability, the job token is enough for this element
        $written = $this->putBytes($uri, 'RIFFxxxxWEBPVP8 data', 'image/webp', $job['token']);
        $this->assertSame(201, $written->getStatusCode(), (string) $written->getBody());
        $foreign = $this->createElementWithFile();
        $this->assertSame(404, $this->putWebp($foreign, token: $job['token'])->getStatusCode());
        $this->assertSame(200, $this->runGetRequest($uri, self::WRITER_TOKEN)->getStatusCode());
        $this->assertNoContentResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $job['token']));
    }

    public function testCollectionsArePaged(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);
        $this->putWebp($id, 'thumbnail-small');

        $page = $this->getBody($this->runGetRequest(sprintf('/%s/rendition?pageSize=5&page=1', $id), self::WRITE_TOKEN));
        $this->assertSame(2, $page['totalRenditions']);
        $this->assertSame(['thumbnail', 'thumbnail-small'], array_column($page['renditions'], 'name'));
        $this->assertSame([], $this->getBody($this->runGetRequest(sprintf('/%s/rendition?pageSize=5&page=2', $id), self::WRITE_TOKEN))['renditions']);
    }

    #[Group('serial')]
    public function testDeletingAParentDeletesTheRenditionsOfDescendants(): void
    {
        $parent = $this->createElementWithFile();
        $response = $this->runPostRequest('/'.$parent, self::WRITE_TOKEN, ['type' => 'Data', 'data' => ['name' => 'child']]);
        $child = basename($response->getHeader('Location')[0]);
        $this->sendFile(self::WRITE_TOKEN, 'PUT', $child, 'child file');
        $this->assertSame(201, $this->putWebp($child)->getStatusCode());

        $this->assertCount(1, $this->renditionObjectsOf($child));

        $this->assertNoContentResponse($this->runDeleteRequest('/'.$parent, self::WRITE_TOKEN));
        // the content of a deleted element is deleted in the background
        $output = [];
        $exitCode = 0;
        \Safe\exec('DISABLE_CRON=0 php bin/console cron:delete-descendants --drain 2>&1', $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));

        $this->assertSame([], $this->renditionObjectsOf($child));
    }

    public function testRenditionsOfALockedElementCanNotBeChanged(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);
        $lock = '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>';
        $locked = $this->runUploadRequest('LOCK', '/webdav/'.$id, $lock, self::WRITE_TOKEN, ['Content-Type' => 'application/xml; charset=utf-8']);
        $this->assertSame(200, $locked->getStatusCode(), (string) $locked->getBody());

        $this->assertSame(423, $this->putWebp($id)->getStatusCode());
        $this->assertSame(423, $this->runDeleteRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
        $this->assertSame(200, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
    }

    public function testWebDavOverwriteDeletesTheRenditionsAndACopyHasNone(): void
    {
        $response = $this->runPostRequest('/', self::WRITE_TOKEN, ['type' => 'Folder', 'data' => ['name' => 'rendition webdav']]);
        $folder = basename($response->getHeader('Location')[0]);
        $headers = ['Content-Type' => 'application/octet-stream'];
        $this->assertSame(201, $this->runUploadRequest('PUT', '/webdav/'.$folder.'/a.txt', 'first', self::WRITE_TOKEN, $headers)->getStatusCode());
        $children = $this->getBody($this->runGetRequest('/'.$folder.'/children', self::WRITE_TOKEN));
        $id = $children['nodes'][0]['id'] ?? $children['elements'][0]['id'];
        $this->assertSame(201, $this->putWebp($id)->getStatusCode());

        $copy = $this->runRequest('COPY', '/webdav/'.$folder.'/a.txt', self::WRITE_TOKEN, headers: ['Destination' => $_ENV['API_DOMAIN'].'/webdav/'.$folder.'/b.txt']);
        $this->assertSame(201, $copy->getStatusCode(), (string) $copy->getBody());
        $children = $this->getBody($this->runGetRequest('/'.$folder.'/children', self::WRITE_TOKEN));
        foreach (array_column($children['nodes'] ?? $children['elements'], 'id') as $child) {
            $list = $this->getBody($this->runGetRequest('/'.$child.'/rendition', self::WRITE_TOKEN));
            $this->assertSame($child === $id ? 1 : 0, $list['totalRenditions']);
        }

        $this->assertSame(204, $this->runUploadRequest('PUT', '/webdav/'.$folder.'/a.txt', 'second', self::WRITE_TOKEN, $headers)->getStatusCode());
        $this->assertSame(404, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
    }

    public function testJobsOfALockedElementWaitUntilItIsUnlocked(): void
    {
        $type = $this->uniqueType('Locked');
        $name = $this->uniqueName('locked');
        $this->defineWorker($name, $type);
        $id = $this->createTyped($type);
        $lock = '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockinfo>';
        $locked = $this->runUploadRequest('LOCK', '/webdav/'.$id, $lock, self::WRITER_TOKEN, ['Content-Type' => 'application/xml; charset=utf-8']);
        $this->assertSame(200, $locked->getStatusCode(), (string) $locked->getBody());
        $lockToken = $locked->getHeaderLine('Lock-Token');
        // only the file of this type is protected, the change is merged into the waiting job
        $this->assertNoContentResponse($this->runPatchRequest('/'.$id, self::WRITER_TOKEN, ['title' => 'edited']));

        for ($i = 0; $i < 5; ++$i) {
            $this->runWorkerCron();
            $this->assertNull($this->next($name));
        }

        $queue = $this->getBody($this->runGetRequest('/worker/'.$name.'/queue', self::ADMIN_TOKEN));
        $this->assertSame(1, $queue['locked']);
        $this->assertSame(1, $queue['jobs']['merged']);
        $this->assertNotNull($queue['countedSince']);

        $unlock = $this->runRequest('UNLOCK', '/webdav/'.$id, self::WRITER_TOKEN, headers: ['Lock-Token' => $lockToken]);
        $this->assertSame(204, $unlock->getStatusCode(), (string) $unlock->getBody());
        $job = $this->waitForJob($name, runCron: true);
        $this->assertSame($id, $job['element']['id']);
        $this->assertSame(1, $job['attempt']);
        $this->assertSame('edited', $job['element']['data']['title']);
        $this->assertNull($this->next($name));
        $this->assertSame(0, $this->getBody($this->runGetRequest('/worker/'.$name.'/queue', self::ADMIN_TOKEN))['locked']);
    }

    public function testAJobCanNotWriteARenditionOfAReplacedFile(): void
    {
        $type = $this->uniqueType('Stale');
        $producer = $this->uniqueName('stale');
        $this->defineWorker($producer, $type, ['events' => ['delete'], 'renditions' => ['thumbnail']]);
        $id = $this->createTyped($type);
        $this->sendFile(self::WRITER_TOKEN, 'PUT', $id, 'first');
        $uri = sprintf('/%s/rendition/thumbnail', $id);
        $this->assertSame(202, $this->runGetRequest($uri, self::WRITER_TOKEN)->getStatusCode());
        $job = $this->waitForJob($producer);

        // replaced while the worker renders the first version, the job of the second one is faster
        $this->sendFile(self::WRITER_TOKEN, 'PUT', $id, 'second');
        $this->assertSame(202, $this->runGetRequest($uri, self::WRITER_TOKEN)->getStatusCode());
        $second = $this->waitForJob($producer);
        $this->assertSame(201, $this->putBytes($uri, 'RIFFxxxxWEBPVP8 new', 'image/webp', $second['token'])->getStatusCode());
        $outdated = $this->putBytes($uri, 'RIFFxxxxWEBPVP8 old', 'image/webp', $job['token']);
        $this->assertSame(409, $outdated->getStatusCode(), (string) $outdated->getBody());

        $this->assertSame('RIFFxxxxWEBPVP8 new', (string) $this->runGetRequest($uri, self::WRITER_TOKEN)->getBody());
    }

    public function testWritingAndDeletingRespectIfMatch(): void
    {
        $id = $this->createElementWithFile();
        $uri = sprintf('/%s/rendition/thumbnail', $id);
        $this->assertSame(412, $this->putBytes($uri, 'RIFFxxxxWEBPVP8 data', 'image/webp', self::WRITE_TOKEN, ['If-Match' => '*'])->getStatusCode());
        $etag = $this->putWebp($id)->getHeaderLine('ETag');

        $this->assertSame(412, $this->putBytes($uri, 'RIFFyyyyWEBPVP8 data', 'image/webp', self::WRITE_TOKEN, ['If-Match' => '"sha256:other"'])->getStatusCode());
        $this->assertSame(412, $this->runDeleteRequest($uri, self::WRITE_TOKEN, ['If-Match' => '"sha256:other"'])->getStatusCode());
        $replaced = $this->putBytes($uri, 'RIFFyyyyWEBPVP8 data', 'image/webp', self::WRITE_TOKEN, ['If-Match' => $etag]);
        $this->assertSame(204, $replaced->getStatusCode(), (string) $replaced->getBody());
        $newEtag = $replaced->getHeaderLine('ETag');
        $this->assertSame($this->runGetRequest($uri, self::WRITE_TOKEN)->getHeaderLine('ETag'), $newEtag);

        $this->assertSame(204, $this->runDeleteRequest($uri, self::WRITE_TOKEN, ['If-Match' => $newEtag])->getStatusCode());
    }

    public function testARenditionWithoutItsObjectCountsAsMissing(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);
        foreach ($this->renditionObjectsOf($id) as $key) {
            $this->createS3ClientForAssertions()->deleteObject(['Bucket' => 'api-renditions', 'Key' => $key])->resolve();
        }

        $this->assertSame(404, $this->runGetRequest(sprintf('/%s/rendition/thumbnail', $id), self::WRITE_TOKEN)->getStatusCode());
        $this->assertSame(0, $this->getBody($this->runGetRequest('/'.$id.'/rendition', self::WRITE_TOKEN))['totalRenditions']);
    }

    public function testAnotherExtensionReplacesTheObject(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);
        $uri = sprintf('/%s/rendition/thumbnail', $id);

        $this->assertSame(204, $this->putBytes($uri, 'png bytes', 'image/png', self::WRITE_TOKEN, ['Content-Disposition' => 'attachment; filename="x.png"'])->getStatusCode());

        $objects = $this->renditionObjectsOf($id);
        $this->assertCount(1, $objects);
        $this->assertStringEndsWith('thumbnail.png', $objects[0]);
    }

    public function testRelationsWithFilesHaveRenditions(): void
    {
        $start = $this->createElementWithFile();
        $end = $this->createElementWithFile();
        $response = $this->runPostRequest('/', self::WRITE_TOKEN, ['type' => 'RELATES', 'start' => $start, 'end' => $end, 'data' => new stdClass()]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $relation = basename($response->getHeader('Location')[0]);
        $this->sendFile(self::WRITE_TOKEN, 'PUT', $relation, 'file of a relation');
        $uri = sprintf('/%s/rendition/thumbnail', $relation);

        $this->assertSame(201, $this->putWebp($relation)->getStatusCode());
        $this->assertSame(200, $this->runGetRequest($uri, self::WRITE_TOKEN)->getStatusCode());
        $this->assertSame(204, $this->runDeleteRequest($uri, self::WRITE_TOKEN)->getStatusCode());
        $this->assertSame(404, $this->runGetRequest($uri, self::WRITE_TOKEN)->getStatusCode());
    }

    public function testDeletedRenditionsLeaveTheSearchIndex(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);
        $this->putWebp($id, 'thumbnail-small');
        $this->assertSearchFinds($id, 'thumbnail-small', true);

        $this->assertSame(204, $this->runDeleteRequest(sprintf('/%s/rendition/thumbnail-small', $id), self::WRITE_TOKEN)->getStatusCode());

        $this->assertSearchFinds($id, 'thumbnail-small', false);
        $this->assertSearchFinds($id, 'thumbnail', true);
    }

    // the cron command finalizes every waiting upload, also those of other tests
    #[Group('serial')]
    public function testAResumableUploadWhichReplacesTheFileDeletesTheRenditions(): void
    {
        $id = $this->createElementWithFile();
        $this->putWebp($id);
        $chunk = str_repeat('a', 5 * 1024 * 1024);
        $created = $this->putBytes('/'.$id.'/file', $chunk, 'application/octet-stream', self::WRITE_TOKEN, ['Upload-Complete' => '?0', 'Upload-Length' => strlen($chunk) + 3]);
        $this->assertSame(204, $created->getStatusCode(), (string) $created->getBody());
        $upload = basename($created->getHeader('Location')[0]);

        $last = $this->runUploadRequest('PATCH', '/upload/'.$upload, 'end', self::WRITE_TOKEN, ['Content-Type' => 'application/partial-upload', 'Upload-Complete' => '?1', 'Upload-Offset' => strlen($chunk)]);
        $this->assertLessThan(300, $last->getStatusCode(), (string) $last->getBody());
        \Safe\exec('DISABLE_CRON=0 php bin/console cron:finalize-uploads 2>&1');

        $this->assertSame(0, $this->getBody($this->runGetRequest('/'.$id.'/rendition', self::WRITE_TOKEN))['totalRenditions']);
    }

    private function assertSearchFinds(string $id, string $rendition, bool $expected): void
    {
        $query = ['bool' => ['filter' => [['exists' => ['field' => '_renditions.'.$rendition]], ['ids' => ['values' => [$id]]]]]];
        $deadline = time() + 10;
        do {
            $response = $this->runPostRequest('/search', self::WRITE_TOKEN, ['steps' => [['type' => 'elasticsearch-query-dsl-mixin', 'query' => $query]]]);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $found = str_contains((string) $response->getBody(), $id);
            if ($found === $expected) {
                break;
            }
            usleep(200_000);
        } while (time() < $deadline);
        $this->assertSame($expected, $found, sprintf('Search for the rendition %s.', $rendition));
    }

    /**
     * @return list<string> the keys of the objects in the rendition bucket which belong to the element
     */
    private function renditionObjectsOf(string $id): array
    {
        $client = $this->createS3ClientForAssertions();
        $keys = [];
        foreach ($client->listObjectsV2(['Bucket' => 'api-renditions'])->getContents() as $object) {
            if (str_contains((string) $object->getKey(), $id)) {
                $keys[] = (string) $object->getKey();
            }
        }

        return $keys;
    }
}
