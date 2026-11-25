<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Security\AccessGoverning;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Security\AuditFindings\AuditHelperTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may hand out which access, as a table: the rows live in `tests/Recordings/security/grant-matrix.json`, which is
 * also the source of the table in the documentation. Every row has its own giver and target element in the static
 * reference dataset scenario `security.grantMatrix`, so rows do not influence each other. Only the recipient is shared,
 * and it is only ever the start of a newly created relation.
 *
 * As a created relation stays in the database, a row can only be asserted once per loaded dataset.
 */
class GrantMatrixTest extends BaseRequestTestCase
{
    use AuditHelperTrait;

    private const string MATRIX_FILE = __DIR__.'/../../../Recordings/security/grant-matrix.json';

    /**
     * @return array<string, array<string, mixed>> rows by name
     */
    private static function loadRows(): array
    {
        /** @var array{cells: list<array<string, mixed>>} $matrix */
        $matrix = json_decode(\Safe\file_get_contents(self::MATRIX_FILE), true, 512, JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ($matrix['cells'] as $cell) {
            $rows[(string) $cell['name']] = $cell;
        }

        return $rows;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rows(): iterable
    {
        foreach (array_keys(self::loadRows()) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('rows')]
    public function testRow(string $name): void
    {
        $row = self::loadRows()[$name];
        /** @var array{type: string, start: string, end: string, data?: array<string, mixed>} $request */
        $request = $row['request'];
        $before = $this->countRelationsInGraph($request['type'], $request['start'], $request['end']);

        $response = $this->runPostRequest('/', (string) $row['token'], $request);

        $this->assertSame($row['expectedStatus'], $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            201 === $row['expectedStatus'] ? $before + 1 : $before,
            $this->countRelationsInGraph($request['type'], $request['start'], $request['end'])
        );
    }
}
