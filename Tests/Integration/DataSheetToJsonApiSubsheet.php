<?php
/**
 * Run from ETL: php Tests\Integration\DataSheetToJsonApiSubsheet.php
 * Requires an installed Core model. Reads only; does not run a flow or write any records.
 */
require dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'autoload.php';

use axenox\ETL\Common\OpenAPI\OpenAPI3;
use axenox\ETL\ETLPrototypes\DataSheetToJsonApi;
use axenox\ETL\ETLPrototypes\JsonApiToDataSheet;
use axenox\ETL\Interfaces\APISchema\APIObjectSchemaInterface;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;

$checks = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

$workbench = new Workbench();
$workbench->start();
$object = $workbench->model()->getObject('exface.Core.OBJECT');
$schemaJson = [
    'openapi' => '3.0.3',
    'info' => ['title' => 'Nested export test', 'version' => '1.0'],
    'paths' => [],
    'components' => [
        'schemas' => [
            'object' => [
                'type' => 'object',
                'x-object-alias' => 'exface.Core.OBJECT',
                'properties' => [
                    'id' => ['type' => 'string', 'x-attribute-alias' => 'UID'],
                    'name' => ['type' => 'string', 'x-attribute-alias' => 'ALIAS'],
                    'attributes' => [
                        'type' => 'array',
                        'readOnly' => true,
                        'x-relation-alias' => 'ATTRIBUTE',
                        'items' => ['$ref' => '#/components/schemas/attribute']
                    ]
                ]
            ],
            'attribute' => [
                'type' => 'object',
                'x-object-alias' => 'exface.Core.ATTRIBUTE',
                'properties' => [
                    'name' => ['type' => 'string', 'x-attribute-alias' => 'ALIAS'],
                    'parent' => ['type' => 'string', 'x-attribute-alias' => 'OBJECT'],
                    'required' => ['type' => 'boolean', 'x-attribute-alias' => 'REQUIREDFLAG'],
                    'types' => [
                        'type' => 'array',
                        'x-relation-alias' => 'DATATYPE',
                        'items' => [
                            'type' => 'object',
                            'x-object-alias' => 'exface.Core.DATATYPE',
                            'properties' => [
                                'name' => ['type' => 'string', 'x-attribute-alias' => 'ALIAS']
                            ]
                        ]
                    ]
                ]
            ]
        ]
    ]
];
$api = new OpenAPI3($workbench, json_encode($schemaJson));
$schema = $api->getObjectSchema($object);
$exporter = new class('Test export', $object, $object) extends DataSheetToJsonApi {
    public function prepare(APIObjectSchemaInterface $schema, DataSheetInterface $sheet) : void
    {
        $this->addColumnsFromSchema($schema, $sheet);
    }

    public function normalize(APIObjectSchemaInterface $schema, DataSheetInterface $sheet) : array
    {
        return $this->normalizeDataSheet($schema, $sheet);
    }

    public function render(APIObjectSchemaInterface $schema, array $rows) : array
    {
        return $this->createBodyFromSchema($schema->getJsonSchema(), $rows, $schema->getMetaObject()->getAliasWithNamespace(), []);
    }
};
$sheet = DataSheetFactory::createFromObject($object);
$sheet->getColumns()->addFromExpression('ATTRIBUTE', 'attributes');
$sheet->getFilters()->addConditionFromValueArray('ALIAS', ['OBJECT', 'ATTRIBUTE']);
$sheet->getFilters()->addConditionFromString('APP__ALIAS', 'exface.Core');
$exporter->prepare($schema, $sheet);
$sheet->setAutoCount(false);
$sheet->dataRead();
$rows = array_values($exporter->normalize($schema, $sheet));
$check(count($rows) === 2, 'Expected two Core objects');
foreach ($rows as $row) {
    $check(array_keys($row) === ['id', 'name', 'attributes'], 'Unexpected parent fields');
    $check(count($row['attributes']) > 0, 'Expected child attributes');
    foreach ($row['attributes'] as $attribute) {
        $check(array_keys($attribute) === ['name', 'parent', 'required', 'types'], 'Nested metadata or system columns leaked');
        $check($attribute['parent'] === $row['id'], 'Child associated with wrong parent');
        $check(is_bool($attribute['required']), 'Child boolean was not normalized');
        foreach ($attribute['types'] as $type) {
            $check(array_keys($type) === ['name'], 'Recursive nested projection failed');
        }
    }
}
$body = json_decode(json_encode($exporter->render($schema, $rows)), true);
$check($body === $rows, 'JSON response changed nested output shape');

$emptySheet = $sheet->copy();
$emptySheet->removeRows();
$check($exporter->normalize($schema, $emptySheet) === [], 'Empty parent response changed');
$emptySheet->addRows([['id' => $rows[0]['id'], 'name' => 'empty', 'attributes' => ['oId' => 'unused', 'rows' => []]]]);
$empty = $exporter->normalize($schema, $emptySheet);
$check($empty[0]['attributes'] === [], 'Empty child collection must be []');
$check(strpos(json_encode($empty), '"attributes":[]') !== false, 'Empty collection must encode as a JSON array');

$emptySheet->setCellValue('attributes', 0, ['rows' => 'invalid']);
try {
    $exporter->normalize($schema, $emptySheet);
    throw new RuntimeException('Malformed nested data was silently accepted');
} catch (\exface\Core\Exceptions\InvalidArgumentException $error) {
    $check(strpos($error->getMessage(), 'Invalid nested data') !== false, 'Unexpected malformed-data error');
}

$scalarJson = $schemaJson;
unset($scalarJson['components']['schemas']['object']['properties']['attributes']);
$scalarApi = new OpenAPI3($workbench, json_encode($scalarJson));
$scalarSchema = $scalarApi->getObjectSchema($object);
$scalarSheet = DataSheetFactory::createFromObject($object);
$exporter->prepare($scalarSchema, $scalarSheet);
$scalarSheet->addRows([['id' => $rows[0]['id'], 'name' => 'scalar', 'extra' => 'not requested']]);
$check($exporter->normalize($scalarSchema, $scalarSheet) === [['id' => $rows[0]['id'], 'name' => 'scalar']], 'Scalar-only export changed');

$invalidJson = $schemaJson;
$invalidJson['components']['schemas']['object']['properties']['attributes']['items'] = [
    'type' => 'object',
    'x-object-alias' => 'exface.Core.DATATYPE',
    'properties' => []
];
$invalidApi = new OpenAPI3($workbench, json_encode($invalidJson));
try {
    $exporter->prepare($invalidApi->getObjectSchema($object), DataSheetFactory::createFromObject($object));
    throw new RuntimeException('Mismatched item object was silently accepted');
} catch (\exface\Core\Exceptions\InvalidArgumentException $error) {
    $check(strpos($error->getMessage(), 'matching the bound relation') !== false, 'Unexpected relation mismatch error');
}

$importer = new class('Test import', $object, $object) extends JsonApiToDataSheet {
    public function parse(APIObjectSchemaInterface $schema, array $row) : array
    {
        return $this->readJsonRow($row, $schema);
    }

    public function mapper(APIObjectSchemaInterface $schema)
    {
        return $this->getPropertiesToDataSheetMapper($schema->getMetaObject(), $schema);
    }
};
$check($importer->parse($schema, $rows[0]) === ['id' => $rows[0]['id'], 'name' => $rows[0]['name']], 'Read-only children were parsed for import');
$mappings = $importer->mapper($schema)->getMappings();
$check(count($mappings) === 2, 'Read-only children produced an import mapping');
foreach ($mappings as $mapping) {
    $check(in_array((string) $mapping->getFromExpression(), ['id', 'name'], true), 'Unexpected import mapping source');
}

$attributeArrayJson = $scalarJson;
$attributeArrayJson['components']['schemas']['object']['properties']['name'] = [
    'type' => 'array',
    'x-attribute-alias' => 'ALIAS',
    'items' => ['type' => 'string']
];
$attributeArrayApi = new OpenAPI3($workbench, json_encode($attributeArrayJson));
$attributeArraySchema = $attributeArrayApi->getObjectSchema($object);
$attributeArraySheet = DataSheetFactory::createFromObject($object);
$exporter->prepare($attributeArraySchema, $attributeArraySheet);
$attributeArraySheet->addRows([['id' => $rows[0]['id'], 'name' => 'scalar']]);
$check($exporter->normalize($attributeArraySchema, $attributeArraySheet) === [['id' => $rows[0]['id'], 'name' => 'scalar']], 'Attribute-bound array export changed');
$delimiter = $object->getAttribute('ALIAS')->getValueListDelimiter();
$check($importer->parse($attributeArraySchema, ['name' => ['one', 'two']]) === ['name' => 'one' . $delimiter . 'two'], 'Attribute-bound array-to-list import changed');

foreach ([
    ['type' => 'array', 'x-relation-alias' => 'ATTRIBUTE', 'x-attribute-alias' => 'ALIAS', 'items' => ['type' => 'object']],
    ['type' => 'array', 'x-relation-alias' => '', 'items' => ['type' => 'object']],
    ['type' => 'array', 'x-relation-alias' => 'ATTRIBUTE', 'items' => ['type' => 'string']],
    ['type' => 'string', 'x-relation-alias' => 'ATTRIBUTE']
] as $invalidBinding) {
    $invalidBindingJson = $scalarJson;
    $invalidBindingJson['components']['schemas']['object']['properties']['children'] = $invalidBinding;
    $invalidBindingApi = new OpenAPI3($workbench, json_encode($invalidBindingJson));
    try {
        $exporter->prepare($invalidBindingApi->getObjectSchema($object), DataSheetFactory::createFromObject($object));
        throw new RuntimeException('Invalid relation binding was silently accepted');
    } catch (\exface\Core\Exceptions\InvalidArgumentException $error) {
        $check(strpos($error->getMessage(), 'x-relation-alias') !== false, 'Unexpected relation-binding error');
    }
}

$writableJson = $schemaJson;
unset($writableJson['components']['schemas']['object']['properties']['attributes']['readOnly']);
$writableJson['components']['schemas']['attribute']['properties']['types']['readOnly'] = true;
$writableApi = new OpenAPI3($workbench, json_encode($writableJson));
$parsed = $importer->parse($writableApi->getObjectSchema($object), ['attributes' => [['name' => 'example']]]);
$check($parsed['attributes']['rows'][0]['ALIAS'] === 'example', 'Writable children were not mapped to attributes');
$cleared = $importer->parse($writableApi->getObjectSchema($object), ['attributes' => []]);
$check($cleared['attributes']['rows'] === [], 'Explicit empty replacement was lost');

echo 'Passed ' . $checks . ' checks.' . PHP_EOL;
