<?php
namespace axenox\ETL\Tests\PHPUnit\Unit\Common\OpenAPI;

use axenox\ETL\Common\OpenAPI\OpenAPI3MetaModelSchemaBuilder;
use exface\Core\CommonLogic\Model\AttributeList;
use exface\Core\CommonLogic\Selectors\DataTypeSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Model\MetaRelationInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests object preset generation without a persisted metamodel.
 */
class OpenAPI3MetaModelSchemaBuilderTest extends TestCase
{
    /**
     * Only non-editable attributes become read-only in either schema layout.
     */
    public function testMarksNonEditableAttributesReadOnly(): void
    {
        $workbench = new Workbench();
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getAliasWithNamespace')->willReturn('my.App.OBJECT');
        $attributes = new AttributeList($workbench, $object);
        $object->method('getAttributes')->willReturn($attributes);
        $dataType = new StringDataType(new DataTypeSelector($workbench, StringDataType::class));

        foreach (['EDITABLE' => true, 'READ_ONLY' => false, 'PARENT' => false] as $alias => $editable) {
            $attribute = $this->createStub(MetaAttributeInterface::class);
            $attribute->method('getAlias')->willReturn($alias);
            $attribute->method('getDataType')->willReturn($dataType);
            $attribute->method('isEditable')->willReturn($editable);
            $attribute->method('isWritable')->willReturn(true);
            $attribute->method('isRequired')->willReturn(true);
            $attribute->method('isRelation')->willReturn($alias === 'PARENT');
            if ($alias === 'PARENT') {
                $relatedObject = $this->createStub(MetaObjectInterface::class);
                $relatedObject->method('getAliasWithNamespace')->willReturn('my.App.PARENT');
                $relation = $this->createStub(MetaRelationInterface::class);
                $relation->method('getRightObject')->willReturn($relatedObject);
                $attribute->method('getRelation')->willReturn($relation);
                $attribute->method('getDataAddress')->willReturn('parent_id');
            }
            $attributes->add($attribute, $alias);
        }

        foreach ([true, false] as $onlyReturnProperties) {
            $builder = new OpenAPI3MetaModelSchemaBuilder(onlyReturnProperties: $onlyReturnProperties);
            $schema = $builder->transformIntoJsonSchema($object);
            $properties = $onlyReturnProperties
                ? $schema['properties']
                : $schema['my.App.OBJECT']['properties'];

            $this->assertArrayNotHasKey('readOnly', $properties['EDITABLE']);
            $this->assertTrue($properties['READ_ONLY']['readOnly']);
            $this->assertTrue($properties['PARENT']['readOnly']);
            $this->assertSame('parent_id', $properties['PARENT']['x-foreign-key']);
            $this->assertSame('READ_ONLY', $properties['READ_ONLY']['x-attribute-alias']);
            $this->assertSame('string', $properties['READ_ONLY']['type']);
        }
    }
}
