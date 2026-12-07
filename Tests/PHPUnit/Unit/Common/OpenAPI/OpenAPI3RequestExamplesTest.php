<?php
namespace axenox\ETL\Tests\PHPUnit\Unit\Common\OpenAPI;

use axenox\ETL\Common\OpenAPI\OpenAPI3;
use cebe\openapi\ReferenceContext;
use cebe\openapi\spec\OpenApi;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use JsonPath\JsonObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests request-example publication independently of database-backed value sampling.
 */
class OpenAPI3RequestExamplesTest extends TestCase
{
    /**
     * Create and update use their own composed requirements, not the shared component's empty list.
     *
     * @return void
     */
    public function testUsesEachRoutesEffectiveRequirements(): void
    {
        $document = $this->createDocument();
        $json = new JsonObject($document);
        $api = $this->createPartialMock(OpenAPI3::class, ['generateExampleFromSchema']);
        $seenSchemas = [];
        $api->expects($this->exactly(2))->method('generateExampleFromSchema')
            ->willReturnCallback(function ($object, $key, $schema) use (&$seenSchemas) {
                $seenSchemas[] = $schema;
                $values = [];
                foreach ($schema['required'] as $name) {
                    $values[$name] = $schema['properties'][$name]['example'];
                }
                return ['value' => [$values]];
            });

        $this->addRequestExamples($api, $json, $document);

        $result = $json->getValue();
        $create = $result['paths']['/create']['put']['requestBody']['content']['application/json'];
        $update = $result['paths']['/update']['post']['requestBody']['content']['application/json'];
        $createRef = $create['examples']['Item_Required']['$ref'];
        $updateRef = $update['examples']['Item_Required']['$ref'];
        $this->assertNotSame($createRef, $updateRef);
        $this->assertSame(
            [['title' => 'Sample', 'description' => 'Example', 'state' => 10]],
            $result['components']['examples'][basename($createRef)]['value']
        );
        $this->assertSame(
            [['id' => 42]],
            $result['components']['examples'][basename($updateRef)]['value']
        );
        $this->assertSame(['title', 'description', 'state'], $seenSchemas[0]['required']);
        $this->assertSame(['id'], $seenSchemas[1]['required']);
        $this->assertArrayHasKey('id', $seenSchemas[0]['properties']);
        $this->assertArrayNotHasKey('required', $result['components']['schemas']['Item']);
        $this->assertSame(
            $document['components']['examples']['Item_Required'],
            $result['components']['examples']['Item_Required']
        );
    }

    /**
     * Single-object requests are not wrapped in an array; authored examples remain unchanged.
     *
     * @return void
     */
    public function testPreservesRequestShapeAndManualExamples(): void
    {
        $document = $this->createDocument();
        $media = &$document['paths']['/create']['put']['requestBody']['content']['application/json'];
        $media['schema'] = $media['schema']['items'];
        $manual = ['value' => [['id' => 99]]];
        $document['paths']['/update']['post']['requestBody']['content']['application/json']['examples'] = [
            'Item_Required' => $manual
        ];
        $json = new JsonObject($document);
        $json->set(
            "$.paths['/update'].post.requestBody.content['application/json'].examples.Item_Required",
            ['$ref' => '#/components/examples/Item_Required']
        );
        $api = $this->createPartialMock(OpenAPI3::class, ['generateExampleFromSchema']);
        $api->expects($this->once())->method('generateExampleFromSchema')
            ->willReturn(['value' => [['title' => 'Sample', 'description' => 'Example', 'state' => 10]]]);

        $this->addRequestExamples($api, $json, $document);

        $result = $json->getValue();
        $ref = $result['paths']['/create']['put']['requestBody']['content']['application/json']['examples']['Item_Required']['$ref'];
        $this->assertSame(
            ['title' => 'Sample', 'description' => 'Example', 'state' => 10],
            $result['components']['examples'][basename($ref)]['value']
        );
        $this->assertSame(
            $manual,
            $result['paths']['/update']['post']['requestBody']['content']['application/json']['examples']['Item_Required']
        );
    }

    /**
     * Scrambling reaches both array and single-object example values.
     *
     * @return void
     */
    public function testScramblesBothRequestShapes(): void
    {
        $json = new JsonObject(['components' => ['examples' => [
            'List' => ['value' => [['title' => 'Sample']]],
            'Object' => ['value' => ['title' => 'Sample']]
        ]]]);
        $api = $this->createPartialMock(OpenAPI3::class, ['scrambleValue']);
        $api->expects($this->exactly(2))->method('scrambleValue')
            ->willReturnCallback(function ($value) {
                return ['scrambled' => $value];
            });

        $method = new \ReflectionMethod(OpenAPI3::class, 'scrambleExampleValues');
        $method->invokeArgs($api, [&$json]);

        $this->assertSame(
            ['scrambled' => [['title' => 'Sample']]],
            $json->getValue()['components']['examples']['List']['value']
        );
        $this->assertSame(
            ['scrambled' => ['title' => 'Sample']],
            $json->getValue()['components']['examples']['Object']['value']
        );
    }

    /**
     * Builds a resolved contract with different requirements on two uses of the same component.
     *
     * @return array<string,mixed>
     */
    private function createDocument(): array
    {
        $document = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Example', 'version' => '1.0'],
            'paths' => [],
            'components' => [
                'schemas' => ['Item' => [
                    'type' => 'object',
                    'x-object-alias' => 'example.App.ITEM',
                    'properties' => [
                        'id' => ['type' => 'integer', 'example' => 42],
                        'title' => ['type' => 'string', 'example' => 'Sample'],
                        'description' => ['type' => 'string', 'example' => 'Example'],
                        'state' => ['type' => 'integer', 'example' => 10]
                    ]
                ]],
                'examples' => ['Item_Required' => ['value' => [new \stdClass()]]]
            ]
        ];
        foreach (['/create' => 'put', '/update' => 'post'] as $path => $method) {
            $document['paths'][$path][$method] = [
                'requestBody' => ['content' => ['application/json' => [
                    'schema' => [
                        'type' => 'array',
                        'items' => [
                            'allOf' => [['$ref' => '#/components/schemas/Item']],
                            'required' => $path === '/create' ? ['title', 'description', 'state'] : ['id']
                        ]
                    ]
                ]]],
                'responses' => ['200' => ['description' => 'OK']]
            ];
        }
        $openApi = new OpenApi($document);
        $openApi->resolveReferences(new ReferenceContext($openApi, '/'));
        return json_decode(json_encode($openApi->getSerializableData()), true);
    }

    /**
     * Exercises the publication seam with a narrow object stub, without a mocked Workbench or database.
     *
     * @param OpenAPI3 $api
     * @param JsonObject $json
     * @param array<string,mixed> $document
     * @return void
     */
    private function addRequestExamples(OpenAPI3 $api, JsonObject $json, array $document): void
    {
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getAliasWithNamespace')->willReturn('example.App.ITEM');
        $method = new \ReflectionMethod(OpenAPI3::class, 'addRequestExamples');
        $method->invoke($api, $json, $document, $object, 'Item_Required', [
            OpenAPI3::X_REQUIRED_FOR_API => true
        ], 'Example', 40);
    }
}
