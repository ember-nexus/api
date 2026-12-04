<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDifferentConfiguration1\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * This configuration allows at most 4 rules per schema (`schema.maxRules`).
 */
class MaxRulesTest extends BaseRequestTestCase
{
    /** has the role admin (`*`) */
    private const string ADMIN_EMAIL = 'admin@roles.user.endpoint.localhost.dev';

    private function getSchemaManagerToken(): string
    {
        $response = $this->runPostRequest('/token', null, [
            'type' => 'Token',
            'uniqueUserIdentifier' => self::ADMIN_EMAIL,
            'password' => '1234',
            'capabilities' => ['schema.manage'],
        ]);
        $this->assertSame(201, $response->getStatusCode());

        return $this->getBody($response)['token'];
    }

    /**
     * @return array<string, mixed>
     */
    private function definitionWithRules(int $count): array
    {
        $rules = [];
        for ($i = 1; $i <= $count; ++$i) {
            $rules[] = ['name' => 'rule'.$i, 'expression' => sprintf('document.value == nil || document.value != %d', $i)];
        }

        return ['mode' => 'partial', 'properties' => ['value' => ['type' => 'integer']], 'rules' => $rules];
    }

    public function testSchemasCanHaveAtMostTheConfiguredNumberOfRules(): void
    {
        $token = $this->getSchemaManagerToken();
        $suffix = bin2hex(random_bytes(5));

        $this->assertSame(201, $this->runPutRequest('/schema/FourRules'.$suffix, $token, $this->definitionWithRules(4))->getStatusCode());

        $response = $this->runPutRequest('/schema/FiveRules'.$suffix, $token, $this->definitionWithRules(5));
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('4', $this->getBody($response)['detail']);
        $this->assertSame(404, $this->runGetRequest('/schema/FiveRules'.$suffix, $token)->getStatusCode());
    }
}
