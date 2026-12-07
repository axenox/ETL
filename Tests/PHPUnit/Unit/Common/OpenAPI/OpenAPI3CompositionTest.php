<?php
namespace axenox\ETL\Tests\PHPUnit\Unit\Common\OpenAPI;

use axenox\ETL\Common\OpenAPI\OpenAPI3;
use axenox\ETL\Common\OpenAPI\OpenAPI3ObjectSchema;
use axenox\ETL\Common\OpenAPI\OpenAPI3Route;
use cebe\openapi\ReferenceContext;
use cebe\openapi\spec\OpenApi;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests additive OpenAPI object composition without a database or mocked Workbench.
 */
class OpenAPI3CompositionTest extends TestCase
{
    /**
     * Referenced base fields, required fields and read-only collections survive composition.
     *
     * @return void
     */
    public function testCollectsReferencedAndNestedProperties(): void
    {
        $document = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Example', 'version' => '1.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Item' => [
                    'type' => 'object',
                    'x-object-alias' => 'example.App.ITEM',
                    'x-object-uid' => 'id',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'string', 'x-attribute-alias' => 'UID']]
                ],
                'Child' => [
                    'type' => 'object',
                    'x-object-alias' => 'example.App.CHILD',
                    'properties' => ['text' => ['type' => 'string', 'x-attribute-alias' => 'TEXT']]
                ],
                'Details' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/Item'],
                        [
                            'required' => ['children', 'id'],
                            'properties' => ['children' => [
                                'type' => 'array',
                                'readOnly' => true,
                                'x-relation-alias' => 'children',
                                'items' => ['allOf' => [
                                    ['$ref' => '#/components/schemas/Child'],
                                    ['properties' => ['code' => ['type' => 'string', 'x-attribute-alias' => 'CODE']]]
                                ]]
                            ]]
                        ]
                    ],
                    'properties' => ['title' => ['type' => 'string', 'x-attribute-alias' => 'TITLE']]
                ]
            ]]
        ];
        $openApi = new OpenApi($document);
        $openApi->resolveReferences(new ReferenceContext($openApi, '/'));
        $resolved = json_decode(json_encode($openApi->getSerializableData()), true);
        $api = $this->createApi($resolved);
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getAliasWithNamespace')->willReturn('example.App.ITEM');

        $details = $api->getObjectSchema($object, 'Details');

        $this->assertSame(['id', 'children', 'title'], $details->getPropertyNames());
        $this->assertSame('UID', $details->getProperty('id')->getAttributeAlias());
        $this->assertTrue($details->getProperty('id')->isRequired());
        $this->assertTrue($details->getProperty('children')->isRequired());
        $this->assertTrue($details->getProperty('children')->isReadOnly());
        $this->assertSame(['id'], $details->getUidProperties());
        $this->assertSame(['text', 'code'], $details->getProperty('children')->getItemsObjectSchema()->getPropertyNames());
        $this->assertSame(['id', 'children'], $details->getJsonSchema()['required']);
        $this->assertSame($resolved['components']['schemas']['Details']['allOf'], $details->getJsonSchema()['allOf']);
        $this->assertSame($details->getJsonSchema(), OpenAPI3ObjectSchema::getEffectiveSchema($details->getJsonSchema()));
        $this->assertSame(['id'], $api->getObjectSchema($object, 'Item')->getPropertyNames());
    }

    /**
     * An allOf request envelope still selects its named input collection.
     *
     * @return void
     */
    public function testParsesComposedRequestEnvelope(): void
    {
        $route = new OpenAPI3Route($this->createApi([]), ['allOf' => [[
            'type' => 'object',
            'properties' => ['items' => [
                'type' => 'array',
                'items' => ['type' => 'object', 'x-object-alias' => 'example.App.ITEM']
            ]]
        ]]]);
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getAliasWithNamespace')->willReturn('example.App.ITEM');

        $this->assertSame([['id' => 'A1']], $route->parseData('{"items":[{"id":"A1"}]}', $object));
    }

    /**
     * Composition cannot silently replace a read-only inherited field.
     *
     * @return void
     */
    public function testRejectsConflictingPropertyDefinitions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting allOf definitions for OpenAPI property "id"');

        OpenAPI3ObjectSchema::getEffectiveSchema([
            'allOf' => [['properties' => ['id' => ['type' => 'string', 'readOnly' => true]]]],
            'properties' => ['id' => ['type' => 'string', 'readOnly' => false]]
        ]);
    }

    /**
     * A composed schema cannot bind the same row to two different business objects.
     *
     * @return void
     */
    public function testRejectsConflictingObjectBindings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting allOf "x-object-alias"');

        OpenAPI3ObjectSchema::getEffectiveSchema([
            'allOf' => [
                ['x-object-alias' => 'example.App.ITEM'],
                ['x-object-alias' => 'example.App.OTHER']
            ]
        ]);
    }

    /**
     * A composition with no fields has an empty property collection.
     *
     * @return void
     */
    public function testHandlesEmptyObjectComposition(): void
    {
        $schema = new OpenAPI3ObjectSchema($this->createApi([]), ['allOf' => [['type' => 'object']]]);

        $this->assertSame([], $schema->getProperties());
    }

    /**
     * Uses resolved schema data without invoking publication or loading the metamodel.
     *
     * @param array<string,mixed> $document
     * @return OpenAPI3
     */
    private function createApi(array $document): OpenAPI3
    {
        $api = (new \ReflectionClass(OpenAPI3::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(OpenAPI3::class, 'workbench'))->setValue($api, new Workbench());
        (new \ReflectionProperty(OpenAPI3::class, 'openAPIJsonArray'))->setValue($api, $document);
        return $api;
    }
}
