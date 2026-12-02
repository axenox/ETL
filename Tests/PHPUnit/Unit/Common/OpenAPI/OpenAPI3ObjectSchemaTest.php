<?php
namespace axenox\ETL\Tests\PHPUnit\Unit\Common\OpenAPI;

use axenox\ETL\Common\OpenAPI\OpenAPI3ObjectSchema;
use axenox\ETL\DataTypes\WebRequestStatusDataType;
use exface\Core\CommonLogic\Selectors\DataTypeSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\StringDataType;
use exface\Core\DataTypes\StringEnumDataType;
use exface\Core\DataTypes\NumberEnumDataType;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests schema enrichment for attribute-bound properties without a persisted metamodel.
 */
class OpenAPI3ObjectSchemaTest extends TestCase
{
    /**
     * Enum values are published under the API property name, including relation-path bindings.
     */
    public function testInfersEnumValuesFromBoundAttributes(): void
    {
        $object = $this->createObjectWithDataType($this->createEnumDataType());
        $schema = ['properties' => [
            'status' => ['type' => 'string', 'x-attribute-alias' => 'STATUS'],
            'relatedStatus' => ['type' => 'string', 'x-attribute-alias' => 'PARENT__STATUS']
        ]];

        $expected = $schema;
        $expected['properties']['status']['enum'] = ['NEW', 'DONE'];
        $expected['properties']['relatedStatus']['enum'] = ['NEW', 'DONE'];
        $description = "Allowed values:\n\n- `NEW` - New entry\n- `DONE` - Completed entry";
        $expected['properties']['status']['description'] = $description;
        $expected['properties']['relatedStatus']['description'] = $description;

        $this->assertSame($expected, OpenAPI3ObjectSchema::enhanceSchema($schema, $object));
    }

    /**
     * The original description survives and repeated enhancement does not append another list.
     */
    public function testAppendsLabelsToExistingDescriptionOnlyOnce(): void
    {
        $dataType = $this->createEnumDataType();
        $object = $this->createObjectWithDataType($dataType);
        $schema = ['properties' => [
            'status' => [
                'type' => 'string',
                'x-attribute-alias' => 'STATUS',
                'description' => 'Current workflow status.'
            ]
        ]];

        $enhanced = OpenAPI3ObjectSchema::enhanceSchema($schema, $object);

        $this->assertSame(
            "Current workflow status.\n\nAllowed values:\n\n- `NEW` - New entry\n- `DONE` - Completed entry",
            $enhanced['properties']['status']['description']
        );
        $this->assertSame($enhanced, OpenAPI3ObjectSchema::enhanceSchema($enhanced, $object));
        $this->assertSame(['NEW New entry', 'DONE Completed entry'], array_values($dataType->getLabels()));
    }

    /**
     * Numeric values retain their types and label text cannot introduce unintended Markdown.
     */
    public function testDescribesNumericEnumWithEscapedLabels(): void
    {
        $dataType = new NumberEnumDataType(new DataTypeSelector(new Workbench(), NumberEnumDataType::class));
        $dataType->setValues([10 => 'New *entry*', 99 => 'Done [closed]']);
        $object = $this->createObjectWithDataType($dataType);
        $schema = ['properties' => [
            'state' => ['type' => 'integer', 'x-attribute-alias' => 'STATE']
        ]];

        $enhanced = OpenAPI3ObjectSchema::enhanceSchema($schema, $object);

        $this->assertSame([10, 99], $enhanced['properties']['state']['enum']);
        $this->assertSame(
            "Allowed values:\n\n- `10` - New \\*entry\\*\n- `99` - Done \\[closed\\]",
            $enhanced['properties']['state']['description']
        );
    }

    /**
     * Other enum prototypes supply their display labels through the common enum interface.
     */
    public function testDescribesOtherEnumPrototypes(): void
    {
        $dataType = $this->createStub(WebRequestStatusDataType::class);
        $dataType->method('getValues')->willReturn([10, 99]);
        $dataType->method('getLabels')->willReturn([10 => 'Received', 99 => 'Done']);
        $object = $this->createObjectWithDataType($dataType);
        $schema = ['properties' => [
            'state' => ['type' => 'integer', 'x-attribute-alias' => 'STATE']
        ]];

        $enhanced = OpenAPI3ObjectSchema::enhanceSchema($schema, $object);

        $this->assertSame("Allowed values:\n\n- `10` - Received\n- `99` - Done", $enhanced['properties']['state']['description']);
    }

    /**
     * APIs that translate numeric attributes to strings must not inherit numeric constraints.
     */
    public function testSkipsNumericEnumsForIncompatibleApiTypes(): void
    {
        $dataType = new NumberEnumDataType(new DataTypeSelector(new Workbench(), NumberEnumDataType::class));
        $dataType->setValues([10 => 'New', 15 => 'In discussion']);
        $object = $this->createObjectWithDataType($dataType);
        $schema = ['properties' => [
            'state' => [
                'type' => 'string',
                'x-attribute-alias' => 'STATE',
                'description' => 'Translated workflow state.'
            ],
            'active' => ['type' => 'boolean', 'x-attribute-alias' => 'STATE'],
            'untyped' => ['x-attribute-alias' => 'STATE']
        ]];

        $this->assertSame($schema, OpenAPI3ObjectSchema::enhanceSchema($schema, $object));
    }

    /**
     * String enum metadata must not constrain numeric or boolean API values.
     */
    public function testSkipsStringEnumsForIncompatibleApiTypes(): void
    {
        $object = $this->createObjectWithDataType($this->createEnumDataType());
        $schema = ['properties' => [
            'integerState' => ['type' => 'integer', 'x-attribute-alias' => 'STATUS'],
            'numericState' => ['type' => 'number', 'x-attribute-alias' => 'STATUS'],
            'active' => ['type' => 'boolean', 'x-attribute-alias' => 'STATUS']
        ]];

        $this->assertSame($schema, OpenAPI3ObjectSchema::enhanceSchema($schema, $object));
    }

    /**
     * Both numeric OpenAPI types support attributes based on NumberDataType.
     */
    public function testInfersNumericEnumForNumberApiType(): void
    {
        $dataType = new NumberEnumDataType(new DataTypeSelector(new Workbench(), NumberEnumDataType::class));
        $dataType->setValues([10 => 'New', 15 => 'In discussion']);
        $object = $this->createObjectWithDataType($dataType);
        $schema = ['properties' => [
            'state' => ['type' => 'number', 'x-attribute-alias' => 'STATE']
        ]];

        $enhanced = OpenAPI3ObjectSchema::enhanceSchema($schema, $object);

        $this->assertSame([10, 15], $enhanced['properties']['state']['enum']);
        $this->assertSame("Allowed values:\n\n- `10` - New\n- `15` - In discussion", $enhanced['properties']['state']['description']);
    }

    /**
     * Explicit constraints and non-scalar or unbound properties remain unchanged.
     */
    public function testPreservesExplicitEnumsAndNonScalarProperties(): void
    {
        $object = $this->createObjectWithDataType($this->createEnumDataType());
        $schema = ['properties' => [
            'status' => ['type' => 'string', 'x-attribute-alias' => 'STATUS', 'enum' => ['NEW']],
            'statuses' => [
                'type' => 'array',
                'x-attribute-alias' => 'STATUS',
                'items' => ['type' => 'string']
            ],
            'details' => ['type' => 'object', 'x-attribute-alias' => 'DETAILS'],
            'unbound' => ['type' => 'string']
        ]];

        $this->assertSame($schema, OpenAPI3ObjectSchema::enhanceSchema($schema, $object));
    }

    /**
     * Ordinary string attributes do not acquire enum constraints.
     */
    public function testLeavesNonEnumAttributesUnchanged(): void
    {
        $dataType = new StringDataType(new DataTypeSelector(new Workbench(), StringDataType::class));
        $object = $this->createObjectWithDataType($dataType);
        $schema = ['properties' => [
            'name' => ['type' => 'string', 'x-attribute-alias' => 'NAME']
        ]];

        $this->assertSame($schema, OpenAPI3ObjectSchema::enhanceSchema($schema, $object));
    }

    /**
     * Creates the prototype used by GenericStringEnum with distinct values and labels.
     */
    private function createEnumDataType(): StringEnumDataType
    {
        $dataType = new StringEnumDataType(new DataTypeSelector(new Workbench(), StringEnumDataType::class));
        $dataType->setValues(['NEW' => 'New entry', 'DONE' => 'Completed entry']);
        return $dataType;
    }

    /**
     * Supplies attribute metadata without loading a model or mocking Workbench.
     */
    private function createObjectWithDataType(DataTypeInterface $dataType): MetaObjectInterface
    {
        $attribute = $this->createStub(MetaAttributeInterface::class);
        $attribute->method('getDataType')->willReturn($dataType);
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getAttribute')->willReturn($attribute);
        return $object;
    }
}
