<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Shows how rules see the values of every property type, and breaks if that changes.
 *
 * Every rule checks one property: its kind with Expr's builtin `type()` (`int`, `float`, `string`, `bool`, `map`,
 * `array`) and its value, often with an operation which only works for that kind, e.g. `%` for integers. A rule
 * which is not satisfied or can not be evaluated rejects the write, with the name of the rule in the message.
 *
 * The rules run once when the element is created (`document` holds the values of the request) and once when it is
 * updated (`document` and `previous` hold the values which were loaded from the databases, e.g. the point which is
 * stored natively in Neo4j). They also document how values of "advanced" types are accessed in rules: geometries are
 * GeoJSON objects, datetimes are strings in the format of the request, vectors are lists of numbers.
 *
 * The kind of a number follows the schema (`integer` properties are integers, `number` properties floats, also whole
 * ones), and the name of the type of the element is the variable `elementType`, so that it does not hide `type()`.
 */
class RuleDataTypesTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private const array PROPERTIES = [
        'flag' => ['type' => 'boolean'],
        'count' => ['type' => 'integer'],
        'ratio' => ['type' => 'number'],
        'whole' => ['type' => 'number'],
        'title' => ['type' => 'string'],
        'status' => ['type' => 'string', 'enum' => ['draft', 'published']],
        'publishedAt' => ['type' => 'datetime'],
        'ref' => ['type' => 'elementId'],
        'location' => ['type' => 'point'],
        'graphLocation' => ['type' => 'point', 'storage' => 'graph'],
        'route' => ['type' => 'linestring'],
        'area' => ['type' => 'polygon'],
        'stops' => ['type' => 'multipoint'],
        'routes' => ['type' => 'multilinestring'],
        'areas' => ['type' => 'multipolygon'],
        'embedding' => ['type' => 'vector', 'dimensions' => 3],
        'meta' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
        'tags' => ['type' => 'list', 'items' => ['type' => 'string']],
    ];

    /**
     * @return list<array{name: string, expression: string}>
     */
    private function rules(string $ref): array
    {
        $rules = [
            'boolean' => 'type(document.flag) == "bool" && document.flag',
            'integer' => 'type(document.count) == "int" && document.count % 5 == 2',
            'number' => 'type(document.ratio) == "float" && document.ratio * 2 == 3 && type(document.whole) == "float"',
            'string' => 'type(document.title) == "string" && upper(document.title) == "KIEL"',
            'enum' => 'type(document.status) == "string" && document.status in ["draft", "published"]',
            'datetime' => 'type(document.publishedAt) == "string" && document.publishedAt == "2026-01-02T03:04:05+01:00" && date(document.publishedAt).Year() == 2026',
            'elementId' => sprintf('type(document.ref) == "string" && document.ref == "%s"', $ref),
            'point' => 'type(document.location) == "map" && document.location.type == "Point" && document.location.coordinates[0] == 10.1228 && document.location.coordinates[1] == 54.3233',
            'point-stored-in-neo4j' => 'type(document.graphLocation) == "map" && document.graphLocation.type == "Point" && document.graphLocation.coordinates[0] == 10.1228 && document.graphLocation.coordinates[1] == 54.3233',
            'linestring' => 'document.route.type == "LineString" && len(document.route.coordinates) == 2 && document.route.coordinates[1][0] == 10.5',
            'polygon' => 'document.area.type == "Polygon" && len(document.area.coordinates[0]) == 4 && document.area.coordinates[0][2][1] == 55',
            // a schema has at most 16 rules, the multi geometries share one
            'multi-geometries' => 'document.stops.type == "MultiPoint" && document.stops.coordinates[1][1] == 54.5'
                .' && document.routes.type == "MultiLineString" && document.routes.coordinates[1][1][0] == 11.5'
                .' && document.areas.type == "MultiPolygon" && document.areas.coordinates[0][0][1][0] == 11',
            'vector' => 'type(document.embedding) == "array" && len(document.embedding) == 3 && document.embedding[0] == 0.5 && document.embedding[1] == -1 && document.embedding[2] == 2.25',
            'object' => 'type(document.meta) == "map" && type(document.meta.a) == "int" && document.meta.a % 2 == 1',
            'list' => 'type(document.tags) == "array" && len(document.tags) == 2 && document.tags[1] == "b"',
            // the default properties exist once the element is stored
            'default-properties' => 'operation == "create" || (previous.createdBy == user.id && date(previous.createdAt).Year() >= 2026 && previous.updatedBy == user.id && elementType != "")',
        ];

        return array_map(static fn (string $name, string $expression): array => ['name' => $name, 'expression' => $expression], array_keys($rules), array_values($rules));
    }

    /**
     * @return array<string, mixed>
     */
    private function data(string $ref): array
    {
        return [
            'flag' => true,
            'count' => 42,
            'ratio' => 1.5,
            // a whole number of a `number` property is a float in rules, although JSON sends it as `2`
            'whole' => 2,
            'title' => 'Kiel',
            'status' => 'published',
            'publishedAt' => '2026-01-02T03:04:05+01:00',
            'ref' => $ref,
            'location' => ['type' => 'Point', 'coordinates' => [10.1228, 54.3233]],
            'graphLocation' => ['type' => 'Point', 'coordinates' => [10.1228, 54.3233]],
            'route' => ['type' => 'LineString', 'coordinates' => [[10.0, 54.0], [10.5, 54.5]]],
            'area' => ['type' => 'Polygon', 'coordinates' => [[[10.0, 54.0], [11.0, 54.0], [11.0, 55.0], [10.0, 54.0]]]],
            'stops' => ['type' => 'MultiPoint', 'coordinates' => [[10.0, 54.0], [10.5, 54.5]]],
            'routes' => ['type' => 'MultiLineString', 'coordinates' => [[[10.0, 54.0], [10.5, 54.5]], [[11.0, 55.0], [11.5, 55.5]]]],
            'areas' => ['type' => 'MultiPolygon', 'coordinates' => [[[[10.0, 54.0], [11.0, 54.0], [11.0, 55.0], [10.0, 54.0]]]]],
            'embedding' => [0.5, -1, 2.25],
            'meta' => ['a' => 1],
            'tags' => ['a', 'b'],
        ];
    }

    private function assertAccepted(ResponseInterface $response, int $status): void
    {
        // the body is only read on failure, a 204 has none
        $this->assertSame($status, $response->getStatusCode(), $status === $response->getStatusCode() ? '' : 'a rule did not see the expected value: '.$response->getBody());
    }

    public function testRulesSeeEveryPropertyTypeOnCreateAndUpdate(): void
    {
        $token = $this->getAdminWithoutCapabilityToken();
        $ref = $this->createElement($token, 'referenced');
        $type = $this->newLabel('RuleTypes');
        $response = $this->putSchema($type, ['mode' => 'strict', 'properties' => self::PROPERTIES, 'rules' => $this->rules($ref)]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => $this->data($ref)]);
        $this->assertAccepted($response, 201);

        // only `count` changes, every other value is loaded from the databases; 47 % 5 is still 2
        $this->assertAccepted($this->runPatchRequest('/'.$this->getUuidFromLocation($response), $token, ['count' => 47]), 204);
    }

    public function testARuleWhichExpectsAnotherKindOfValueRejectsTheWrite(): void
    {
        $token = $this->getAdminWithoutCapabilityToken();
        $ref = $this->createElement($token, 'referenced');
        $type = $this->newLabel('RuleTypes');
        // `upper()` only accepts strings, an integer can not be evaluated
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'strict', 'properties' => self::PROPERTIES, 'rules' => [
            ['name' => 'count-is-text', 'expression' => 'upper(document.count) == "42"'],
        ]])->getStatusCode());

        $response = $this->runPostRequest('/', $token, ['type' => $type, 'data' => $this->data($ref)]);

        $this->assertIsProblemResponse($response, 400);
        $this->assertStringContainsString("rule 'count-is-text'", (string) $this->getBody($response)['detail']);
    }
}
