<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AccessGoverning;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `HAS_SEARCH_ACCESS` and `HAS_GOVERN_ACCESS` can not carry conditions.
 *
 * Search access is calculated in advance and stored in the search index, which is only updated when ownership, group
 * membership or search access relations change, so conditions would silently go stale. Access which is handed out has
 * to hold for the whole element, so a conditional `HAS_GOVERN_ACCESS` would never be usable. Other access types may
 * carry conditions.
 */
class ConditionalSearchAndGovernAccessTest extends BaseRequestTestCase
{
    use GoverningScenarioTrait;

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function unconditionalOnlyTypesWithConditions(): iterable
    {
        foreach (['HAS_SEARCH_ACCESS', 'HAS_GOVERN_ACCESS'] as $type) {
            foreach (self::conditionValues() as $condition => $value) {
                yield sprintf('%s with %s', $type, $condition) => [$type, $condition, $value];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unconditionalOnlyTypes(): iterable
    {
        yield 'HAS_SEARCH_ACCESS' => ['HAS_SEARCH_ACCESS'];
        yield 'HAS_GOVERN_ACCESS' => ['HAS_GOVERN_ACCESS'];
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function conditionsOfOtherTypes(): iterable
    {
        foreach (self::conditionValues() as $condition => $value) {
            yield $condition => [$condition, $value];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function conditionValues(): array
    {
        return [
            'onLabel' => 'Data',
            'onParentLabel' => 'Forum',
            'onState' => '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr',
            'onCreatedByUser' => true,
        ];
    }

    #[DataProvider('unconditionalOnlyTypesWithConditions')]
    public function testCreatingTheRelationWithAConditionIsRefused(string $type, string $condition, mixed $value): void
    {
        $scenario = $this->scenario([]);

        $response = $this->runPostRequest('/', $scenario['owner']['token'], ['type' => $type, 'start' => $scenario['owner']['id'], 'end' => $scenario['document'], 'data' => [$condition => $value]]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(0, $this->countRelationsInGraph($type, $scenario['owner']['id'], $scenario['document']));
    }

    #[DataProvider('unconditionalOnlyTypesWithConditions')]
    public function testPatchingAConditionOntoTheRelationIsRefused(string $type, string $condition, mixed $value): void
    {
        $scenario = $this->scenario([]);
        $relation = $this->grantInGraph($type, $scenario['owner']['id'], $scenario['document']);

        $response = $this->runPatchRequest('/'.$relation, $scenario['owner']['token'], [$condition => $value]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertArrayNotHasKey($condition, $this->storedRelationProperties($relation));
    }

    #[DataProvider('unconditionalOnlyTypesWithConditions')]
    public function testReplacingTheRelationWithAConditionIsRefused(string $type, string $condition, mixed $value): void
    {
        $scenario = $this->scenario([]);
        $relation = $this->grantInGraph($type, $scenario['owner']['id'], $scenario['document']);

        $response = $this->runPutRequest('/'.$relation, $scenario['owner']['token'], [$condition => $value]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertArrayNotHasKey($condition, $this->storedRelationProperties($relation));
    }

    #[DataProvider('unconditionalOnlyTypes')]
    public function testTheRelationWithoutConditionsIsStillAccepted(string $type): void
    {
        $scenario = $this->scenario([]);

        $response = $this->runPostRequest('/', $scenario['owner']['token'], ['type' => $type, 'start' => $scenario['owner']['id'], 'end' => $scenario['document'], 'data' => ['name' => 'unconditional']]);

        $this->assertSame(201, $response->getStatusCode());
    }

    #[DataProvider('unconditionalOnlyTypes')]
    public function testNullRemovesAConditionOfAnOldRelation(string $type): void
    {
        $scenario = $this->scenario([]);
        $relation = $this->grantInGraph($type, $scenario['owner']['id'], $scenario['document'], ['onLabel' => 'Data']);

        $response = $this->runPatchRequest('/'.$relation, $scenario['owner']['token'], ['onLabel' => null]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertArrayNotHasKey('onLabel', $this->storedRelationProperties($relation));
    }

    #[DataProvider('conditionsOfOtherTypes')]
    public function testOtherAccessRelationsMayStillCarryConditions(string $condition, mixed $value): void
    {
        $scenario = $this->scenario([]);

        $response = $this->runPostRequest('/', $scenario['owner']['token'], ['type' => 'HAS_READ_ACCESS', 'start' => $scenario['owner']['id'], 'end' => $scenario['document'], 'data' => [$condition => $value]]);

        $this->assertSame(201, $response->getStatusCode());
    }
}
