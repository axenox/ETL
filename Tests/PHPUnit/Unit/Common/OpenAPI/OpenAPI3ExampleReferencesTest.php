<?php
namespace axenox\ETL\Tests\PHPUnit\Unit\Common\OpenAPI;

use axenox\ETL\Common\OpenAPI\OpenAPI3;
use cebe\openapi\ReferenceContext;
use cebe\openapi\spec\OpenApi;
use JsonPath\JsonObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests example linking independently of database-backed example sampling.
 */
class OpenAPI3ExampleReferencesTest extends TestCase
{
    /**
     * Referenced array items receive generated examples alongside authored empty results.
     *
     * @return void
     */
    public function testLinksReferencedSchemasWithoutReplacingManualExamples(): void
    {
        $manual = ['summary' => 'No items found', 'value' => []];
        $media = [
            'schema' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Item']],
            'examples' => ['empty' => $manual]
        ];
        $document = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Example', 'version' => '1.0'],
            'paths' => [
                '/items' => ['get' => ['responses' => [
                    '200' => ['description' => 'Items', 'content' => ['application/json' => $media]]
                ]]],
                '/create' => ['post' => [
                    'requestBody' => ['content' => ['application/json' => $media]],
                    'responses' => ['200' => ['description' => 'OK']]
                ]]
            ],
            'components' => [
                'schemas' => ['Item' => [
                    'type' => 'object',
                    'x-object-alias' => 'example.App.ITEM',
                    'properties' => ['name' => ['type' => 'string']]
                ]],
                'examples' => ['Item_Full' => ['value' => [['name' => 'Sample']]]]
            ]
        ];
        $json = new JsonObject($document);
        $this->linkExamples($json, $document);
        $result = $json->getValue();
        $response = $result['paths']['/items']['get']['responses']['200']['content']['application/json'];

        $this->assertSame($manual, $response['examples']['empty']);
        $this->assertSame(['$ref' => '#/components/examples/Item_Full'], $response['examples']['Item_Full']);
        $this->assertSame($media['schema'], $response['schema']);
        $this->assertSame(
            $response['examples'],
            $result['paths']['/create']['post']['requestBody']['content']['application/json']['examples']
        );
    }

    /**
     * Linking handles missing examples and ignores unrelated or explicitly authored examples.
     *
     * @return void
     */
    public function testPreservesAuthorChoicesAndMatchesOnlyTheResponseObject(): void
    {
        $schema = ['type' => 'object', 'x-object-alias' => 'example.App.ITEM'];
        $media = [
            'application/json' => ['schema' => $schema],
            'application/manual+json' => ['schema' => $schema, 'examples' => ['Item_Full' => ['value' => ['name' => 'Manual']]]],
            'application/single+json' => ['schema' => $schema, 'example' => ['name' => 'Single']],
            'application/other+json' => ['schema' => [
                'type' => 'object',
                'x-object-alias' => 'example.App.OTHER',
                'properties' => ['child' => $schema]
            ]]
        ];
        $document = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Example', 'version' => '1.0'],
            'paths' => ['/items' => ['get' => ['responses' => [
                '200' => ['description' => 'Items', 'content' => $media]
            ]]]]
        ];
        $json = new JsonObject($document);
        $this->linkExamples($json, $document);
        $result = $json->getValue()['paths']['/items']['get']['responses']['200']['content'];

        $this->assertSame(['$ref' => '#/components/examples/Item_Full'], $result['application/json']['examples']['Item_Full']);
        foreach (['application/manual+json', 'application/single+json', 'application/other+json'] as $type) {
            $this->assertSame($media[$type], $result[$type]);
        }
    }

    /**
     * Resolves references with the production parser before exercising the linking seam.
     *
     * @param JsonObject $json
     * @param array<string,mixed> $document
     * @return void
     */
    private function linkExamples(JsonObject $json, array $document): void
    {
        $schema = new OpenApi($document);
        $schema->resolveReferences(new ReferenceContext($schema, '/'));
        $resolved = json_decode(json_encode($schema->getSerializableData()), true);
        $api = (new \ReflectionClass(OpenAPI3::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(OpenAPI3::class, 'addComponentExampleReferences'))
            ->invoke($api, $json, $resolved, 'example.App.ITEM', 'Item_Full');
    }
}
