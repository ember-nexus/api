<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

class RulesTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    /**
     * @param list<array<string, string>> $rules
     */
    private function typeWithRules(array $rules): string
    {
        $type = $this->newLabel('Rule');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'auto', 'rules' => $rules])->getStatusCode());

        return $type;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $type, array $data): ResponseInterface
    {
        return $this->runPostRequest('/', $this->getAdminWithoutCapabilityToken(), ['type' => $type, 'data' => $data]);
    }

    private function detail(ResponseInterface $response): string
    {
        return (string) $this->getBody($response)['detail'];
    }

    public function testElementsWhichSatisfyAllRulesAreWritten(): void
    {
        $type = $this->typeWithRules([
            ['name' => 'positive-year', 'expression' => 'document.year > 0'],
            ['name' => 'has-title', 'expression' => 'document.title != nil'],
        ]);

        $this->assertIsCreatedResponse($this->create($type, ['year' => 1999, 'title' => 'T']));
    }

    public function testRulesWhichReturnFalseRejectTheWrite(): void
    {
        $type = $this->typeWithRules([['name' => 'positive-year', 'expression' => 'document.year > 0', 'description' => 'The year is positive.']]);

        $response = $this->create($type, ['year' => -5]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("rule 'positive-year'", $this->detail($response));
        $this->assertStringContainsString('The year is positive.', $this->detail($response));
    }

    public function testRulesWhichReturnAStringUseItAsMessage(): void
    {
        $type = $this->typeWithRules([['name' => 'year', 'expression' => 'document.year > 0 ? true : "Years must be positive."']]);

        $this->assertIsCreatedResponse($this->create($type, ['year' => 1]));
        $response = $this->create($type, ['year' => 0]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString('Years must be positive.', $this->detail($response));
    }

    public function testEverythingExceptTrueRejectsTheWrite(): void
    {
        foreach (['1', '"true"', 'nil', '[true]', 'document.a.b.c.d'] as $expression) {
            $type = $this->typeWithRules([['name' => 'r', 'expression' => $expression]]);

            $this->assertIsProblemResponse($this->create($type, ['a' => 1]), 400);
        }
    }

    public function testAllRulesHaveToBeSatisfied(): void
    {
        $type = $this->typeWithRules([['name' => 'a', 'expression' => 'true'], ['name' => 'b', 'expression' => 'false']]);

        $response = $this->create($type, []);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("rule 'b'", $this->detail($response));
    }

    public function testRulesSeeTheStateBeforeAndAfterUpdates(): void
    {
        $type = $this->typeWithRules([['name' => 'never-decrease', 'expression' => 'operation == "create" || document.counter >= previous.counter']]);
        $id = $this->getUuidFromLocation($this->create($type, ['counter' => 5]));
        $token = $this->getAdminWithoutCapabilityToken();

        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['counter' => 6])->getStatusCode());
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['counter' => 2]), 400);
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['counter' => null]), 400);
        $this->assertSame(204, $this->runPatchRequest('/'.$id, $token, ['other' => 'x'])->getStatusCode());
        $this->assertSame(6, $this->getBody($this->runGetRequest('/'.$id, $token))['data']['counter']);
    }

    public function testReplacingWritesCanNotBypassRulesOnThePreviousState(): void
    {
        $type = $this->typeWithRules([['name' => 'stays-locked', 'expression' => 'previous.locked != true']]);
        $id = $this->getUuidFromLocation($this->create($type, ['locked' => true]));
        $token = $this->getAdminWithoutCapabilityToken();

        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['locked' => false]), 400);
        $this->assertIsProblemResponse($this->runPutRequest('/'.$id, $token, ['locked' => false]), 400);
        $this->assertTrue($this->getBody($this->runGetRequest('/'.$id, $token))['data']['locked']);
    }

    public function testRulesKnowTheUser(): void
    {
        $type = $this->typeWithRules([['name' => 'user', 'expression' => 'user.id != nil && changes.a == 1']]);
        $this->assertIsCreatedResponse($this->create($type, ['a' => 1]));
        $this->assertIsProblemResponse($this->create($type, ['a' => 2]), 400);
    }

    public function testRulesCanBeChangedAndRemoved(): void
    {
        $type = $this->typeWithRules([['name' => 'never', 'expression' => 'false']]);
        $this->assertIsProblemResponse($this->create($type, []), 400);

        $this->assertSame(204, $this->putSchema($type, ['mode' => 'auto', 'rules' => [['name' => 'always', 'expression' => 'true']]])->getStatusCode());
        $this->assertIsCreatedResponse($this->create($type, []));
        $this->assertSame('always', $this->getSchemaData($type)['rules'][0]['name']);
        $this->assertSame(['rules'], $this->getRevisions($type)[0]['data']['changes']);

        $this->assertSame(204, $this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['rules' => null])->getStatusCode());
        $this->assertSame([], $this->getSchemaData($type)['rules']);
        $this->assertIsCreatedResponse($this->create($type, []));
    }

    public function testInvalidRulesAreRejected(): void
    {
        $type = $this->newLabel('Rule');

        foreach ([
            [['name' => '1', 'expression' => 'true']],
            [['name' => 'a']],
            [['name' => 'a', 'expression' => 'true'], ['name' => 'a', 'expression' => 'true']],
            'true',
        ] as $rules) {
            $this->assertIsProblemResponse($this->putSchema($type, ['mode' => 'auto', 'rules' => $rules]), 400);
        }
    }

    public function testRulesWhichDoNotCompileAreRejectedWhenTheSchemaIsSaved(): void
    {
        foreach (['document.year >', '"ok" + 1', 'unknownFunction(1)', '(1 + 2'] as $expression) {
            $type = $this->newLabel('Rule');

            $response = $this->putSchema($type, ['mode' => 'auto', 'rules' => [['name' => 'fine', 'expression' => 'true'], ['name' => 'broken', 'expression' => $expression]]]);

            $this->assertIsProblemResponse($response, 400);
            $this->assertStringStartsWith("rules[1].expression: the expression of the rule 'broken'", $this->detail($response));
            $this->assertStringContainsString('does not compile', $this->detail($response));
        }
    }

    public function testBuiltInTypesCanNotHaveRules(): void
    {
        $this->assertIsProblemResponse($this->putSchema('User', ['mode' => 'partial', 'rules' => [['name' => 'a', 'expression' => 'true']]]), 400);
    }

    public function testRulesNeedTheCapabilityToBeChanged(): void
    {
        $type = $this->newLabel('Rule');

        $this->assertIsProblemResponse($this->putSchema($type, ['mode' => 'auto', 'rules' => [['name' => 'a', 'expression' => 'true']]], $this->getAdminWithoutCapabilityToken()), 403);
    }

    public function testRulesApplyToRelations(): void
    {
        $relationType = $this->newRelationType('RULED');
        $this->assertSame(201, $this->putSchema($relationType, ['mode' => 'auto', 'rules' => [['name' => 'weight', 'expression' => 'document.weight > 0']]])->getStatusCode());
        $token = $this->getAdminWithoutCapabilityToken();
        $start = $this->getUuidFromLocation($this->create($this->newLabel('Node'), []));
        $end = $this->getUuidFromLocation($this->create($this->newLabel('Node'), []));

        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => $relationType, 'start' => $start, 'end' => $end, 'data' => ['weight' => 0]]), 400);
        $this->assertIsCreatedResponse($this->runPostRequest('/', $token, ['type' => $relationType, 'start' => $start, 'end' => $end, 'data' => ['weight' => 3]]));
    }
}
