<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AuditFindings;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Audit finding "the search ACL fields can be written by anyone with UPDATE": properties which start with `_` are
 * internal (`_usersWithSearchAccess` and `_groupsWithSearchAccess` decide who finds an element in the search,
 * `_passwordHash`, `_tokenHash`, ...). They are calculated or set by the API itself and must not be written through any
 * element endpoint, on nodes and on relations alike.
 */
class InternalPropertyWriteTest extends BaseRequestTestCase
{
    use AuditHelperTrait;

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function internalProperties(): iterable
    {
        yield '_usersWithSearchAccess' => ['_usersWithSearchAccess', ['anyone']];
        yield '_groupsWithSearchAccess' => ['_groupsWithSearchAccess', []];
        yield 'any other underscore property' => ['_whatever', 'x'];
    }

    #[DataProvider('internalProperties')]
    public function testNodeCanNotBeCreatedWithInternalProperty(string $property, mixed $value): void
    {
        $user = $this->registerUser('internal-create');

        $response = $this->runPostRequest('/', $user['token'], ['type' => 'Data', 'data' => ['name' => 'x', $property => $value]]);

        $this->assertSame(400, $response->getStatusCode());
    }

    #[DataProvider('internalProperties')]
    public function testChildNodeCanNotBeCreatedWithInternalProperty(string $property, mixed $value): void
    {
        $user = $this->registerUser('internal-create-child');
        $parent = $this->createNodeAs($user['token']);

        $response = $this->runPostRequest('/'.$parent, $user['token'], ['type' => 'Data', 'data' => ['name' => 'x', $property => $value]]);

        $this->assertSame(400, $response->getStatusCode());
    }

    #[DataProvider('internalProperties')]
    public function testNodeCanNotBePatchedWithInternalProperty(string $property, mixed $value): void
    {
        $user = $this->registerUser('internal-patch');
        $node = $this->createNodeAs($user['token']);

        $response = $this->runPatchRequest('/'.$node, $user['token'], [$property => $value]);

        $this->assertSame(400, $response->getStatusCode());
    }

    #[DataProvider('internalProperties')]
    public function testNodeCanNotBeReplacedWithInternalProperty(string $property, mixed $value): void
    {
        $user = $this->registerUser('internal-put');
        $node = $this->createNodeAs($user['token']);

        $response = $this->runPutRequest('/'.$node, $user['token'], ['name' => 'x', $property => $value]);

        $this->assertSame(400, $response->getStatusCode());
    }

    #[DataProvider('internalProperties')]
    public function testRelationCanNotBeCreatedPatchedOrReplacedWithInternalProperty(string $property, mixed $value): void
    {
        $user = $this->registerUser('internal-relation');
        $a = $this->createNodeAs($user['token']);
        $b = $this->createNodeAs($user['token']);

        $created = $this->runPostRequest('/', $user['token'], ['type' => 'LINKS_TO', 'start' => $a, 'end' => $b, 'data' => [$property => $value]]);
        $this->assertSame(400, $created->getStatusCode());

        $relation = $this->getUuidFromLocation($this->runPostRequest('/', $user['token'], ['type' => 'LINKS_TO', 'start' => $a, 'end' => $b]));
        $this->assertSame(400, $this->runPatchRequest('/'.$relation, $user['token'], [$property => $value])->getStatusCode());
        $this->assertSame(400, $this->runPutRequest('/'.$relation, $user['token'], [$property => $value])->getStatusCode());
    }

    public function testOrdinaryPropertiesStillWork(): void
    {
        $user = $this->registerUser('internal-ok');
        $node = $this->createNodeAs($user['token']);

        $this->assertSame(204, $this->runPatchRequest('/'.$node, $user['token'], ['name' => 'renamed', 'not_internal_' => 'x'])->getStatusCode());
    }
}
