<?php
/**
 * Run from ETL: php Tests\Integration\JsonApiToDataSheetSubsheet.php
 * Requires an installed MySQL/MariaDB Core model. Writes only connection-local temporary tables.
 */
require dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'autoload.php';

use axenox\ETL\Common\OpenAPI\OpenAPI3;
use axenox\ETL\ETLPrototypes\JsonApiToDataSheet;
use axenox\ETL\Interfaces\APISchema\APIObjectSchemaInterface;
use exface\Core\CommonLogic\Model\Relation;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\RelationCardinalityDataType;
use exface\Core\DataTypes\UUIDDataType;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataSources\SqlDataConnectorInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\QueryBuilders\MySqlBuilder;

$workbench = new Workbench();
$workbench->start();
$connection = $workbench->model()->getObject('exface.Core.OBJECT')->getDataConnection();
if (! $connection instanceof SqlDataConnectorInterface || $connection->getSqlDialect() !== 'MySQL') {
    throw new RuntimeException('This integration check requires a MySQL/MariaDB connection.');
}
$checks = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$prefix = 'etl_nested_' . bin2hex(random_bytes(6));
$tables = [];
$objects = [];

try {
    // Temporary tables are private to this connection and never alter application records.
    foreach ([
        'parent' => 'UID INT PRIMARY KEY AUTO_INCREMENT, NAME VARCHAR(255)',
        'child' => "UID INT PRIMARY KEY AUTO_INCREMENT, PARENT INT NOT NULL, TEXT VARCHAR(255), CATEGORY INT, CHECK (TEXT <> 'FAIL')",
        'grandchild' => 'UID INT PRIMARY KEY AUTO_INCREMENT, CHILD INT NOT NULL, TEXT VARCHAR(255)',
        'category' => 'UID INT PRIMARY KEY AUTO_INCREMENT, NAME VARCHAR(255)'
    ] as $name => $columns) {
        $table = $prefix . '_' . $name;
        $connection->runSql('CREATE TEMPORARY TABLE ' . $table . ' (' . $columns . ') ENGINE=InnoDB');
        $tables[$name] = $table;
        $object = MetaObjectFactory::createTemporary($workbench, $name, $table, MySqlBuilder::class, $connection, true, true);
        foreach ($name === 'parent' || $name === 'category' ? ['UID', 'NAME'] : ($name === 'child' ? ['UID', 'PARENT', 'TEXT', 'CATEGORY'] : ['UID', 'CHILD', 'TEXT']) as $alias) {
            $attribute = MetaObjectFactory::addAttributeTemporary($object, $alias, $alias, $alias, in_array($alias, ['UID', 'PARENT', 'CHILD', 'CATEGORY'], true) ? 'exface.Core.Integer' : 'exface.Core.String');
            $attribute->setId(UUIDDataType::generateSqlOptimizedUuid());
            $attribute->setWritable(true);
            if ($alias === 'UID') {
                $attribute->setSystem(true);
                $attribute->setDataAddressProperty('SQL_INSERT_AUTO_INCREMENT', true);
            }
        }
        $object->setUidAttributeAlias('UID');
        $objects[$name] = $object;
    }

    /**
     * Connect two temporary objects through a direct owned collection.
     * 
     * @param MetaObjectInterface $parent
     * @param MetaObjectInterface $child
     * @param string $alias
     * @return void
     */
    $link = function (MetaObjectInterface $parent, MetaObjectInterface $child, string $alias) use ($workbench) : void {
        $foreignKey = $child->getAttribute($child->hasAttribute('PARENT') ? 'PARENT' : 'CHILD');
        $foreignKey->setRelationFlag(true);
        $child->addRelation(new Relation(
            $workbench, RelationCardinalityDataType::N_TO_ONE($workbench),
            $foreignKey->getId(), $foreignKey->getAlias(), '', $child, $foreignKey, $parent->getId()
        ));
        $reverse = new Relation(
            $workbench, RelationCardinalityDataType::ONE_TO_N($workbench),
            UUIDDataType::generateSqlOptimizedUuid(), $alias, '', $parent,
            $parent->getAttribute('UID'), $child->getId(), $foreignKey->getId()
        );
        $reverse->setRightObjectToBeDeletedWithLeftObject(true);
        $parent->addRelation($reverse);
    };
    $link($objects['parent'], $objects['child'], 'CHILDREN');
    $link($objects['child'], $objects['grandchild'], 'CHILDREN');
    $connection->runSql('INSERT INTO ' . $tables['category'] . " (UID, NAME) VALUES (1, 'general')");

    $definition = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Nested writes', 'version' => '1.0'],
        'paths' => [],
        'components' => ['schemas' => [
            'parent' => [
                'type' => 'object', 'x-object-alias' => $objects['parent']->getAliasWithNamespace(),
                'properties' => [
                    'id' => ['type' => 'integer', 'x-attribute-alias' => 'UID'],
                    'name' => ['type' => 'string', 'x-attribute-alias' => 'NAME'],
                    'comments' => ['type' => 'array', 'x-relation-alias' => 'CHILDREN', 'items' => ['$ref' => '#/components/schemas/child']]
                ]
            ],
            'child' => [
                'type' => 'object', 'x-object-alias' => $objects['child']->getAliasWithNamespace(),
                'properties' => [
                    'id' => ['type' => 'integer', 'x-attribute-alias' => 'UID'],
                    'text' => ['type' => 'string', 'x-attribute-alias' => 'TEXT'],
                    'category' => [
                        'type' => 'string', 'x-attribute-alias' => 'CATEGORY',
                        'x-lookup' => [
                            'lookup_object_alias' => $objects['category']->getAliasWithNamespace(),
                            'lookup_column' => 'UID',
                            'matches' => [['from' => 'category', 'lookup' => 'NAME']]
                        ]
                    ],
                    'serverNote' => ['type' => 'string', 'readOnly' => true],
                    'replies' => ['type' => 'array', 'x-relation-alias' => 'CHILDREN', 'items' => ['$ref' => '#/components/schemas/grandchild']]
                ],
                'required' => ['text', 'serverNote'],
                'additionalProperties' => false
            ],
            'grandchild' => [
                'type' => 'object', 'x-object-alias' => $objects['grandchild']->getAliasWithNamespace(),
                'properties' => [
                    'id' => ['type' => 'integer', 'x-attribute-alias' => 'UID'],
                    'text' => ['type' => 'string', 'x-attribute-alias' => 'TEXT']
                ],
                'required' => ['text']
            ]
        ]]
    ];
    $schema = (new OpenAPI3($workbench, json_encode($definition)))->getObjectSchema($objects['parent']);
    /**
     * Exercise the importer with temporary objects, without running a persisted ETL flow.
     */
    $importer = new class('Nested write test', $objects['parent'], $objects['parent']) extends JsonApiToDataSheet {
        /**
         * Parse and map the same input pipeline used by the API importer.
         * 
         * @param APIObjectSchemaInterface $schema
         * @param array $input
         * @return DataSheetInterface
         */
        public function mapInput(APIObjectSchemaInterface $schema, array $input) : DataSheetInterface
        {
            $fromSheet = $this->readJson($input, $schema);
            return $this->getPropertiesToDataSheetMapper($fromSheet->getMetaObject(), $schema)->map($fromSheet, false);
        }

        /**
         * Exercise the importer's actual persistence transaction.
         * 
         * @param string $operation
         * @param DataSheetInterface $sheet
         * @return void
         */
        public function persist(string $operation, DataSheetInterface $sheet) : void
        {
            $this->writeTransaction($operation, $sheet);
        }
    };
    $read = function (string $name) use ($connection, $tables) : array {
        return $connection->runSql('SELECT * FROM ' . $tables[$name] . ' ORDER BY UID')->getResultArray();
    };

    $mapped = $importer->mapInput($schema, [
        ['id' => 100, 'name' => 'first', 'comments' => [
            ['text' => 'keep', 'category' => 'general', 'serverNote' => 123, 'replies' => [['text' => 'reply']]],
            ['text' => 'remove']
        ]],
        ['id' => 200, 'name' => 'second', 'comments' => [['text' => 'other']]]
    ]);
    $childValue = $mapped->getCellValue('CHILDREN', 0);
    $check(! isset($childValue['rows'][0]['serverNote']), 'Read-only child field was imported');
    $check($childValue['rows'][0]['CATEGORY'] == 1, 'Child lookup was not applied');
    $importer->persist('create', $mapped);
    $children = $read('child');
    $check(count($children) === 3, 'Children were not created');
    $check($children[0]['PARENT'] == 100 && $children[2]['PARENT'] == 200, 'Children have incorrect parent keys');
    $grandchildren = $read('grandchild');
    $check(count($grandchildren) === 1 && $grandchildren[0]['CHILD'] == $children[0]['UID'], 'Recursive child creation failed');
    $keepId = (int) $children[0]['UID'];
    $replyId = (int) $grandchildren[0]['UID'];

    // A partial batch replaces the first collection and omits the second collection entirely.
    $importer->persist('update', $importer->mapInput($schema, [
        ['id' => 100, 'name' => 'updated', 'comments' => [
            ['id' => $keepId, 'text' => 'changed', 'replies' => [['id' => $replyId, 'text' => 'changed reply']]],
            ['text' => 'new']
        ]],
        ['id' => 200, 'name' => 'second updated']
    ]));
    $children = $read('child');
    $check(count($children) === 3, 'Replacement did not remove omitted children and create new children');
    $check($children[0]['UID'] == $keepId && $children[0]['TEXT'] === 'changed', 'Existing child identity was lost');
    $check($children[1]['PARENT'] == 200 && $children[1]['TEXT'] === 'other', 'Omitted collection changed in a mixed batch');
    $check($read('grandchild')[0]['TEXT'] === 'changed reply', 'Recursive child update failed');

    // A nested persistence failure must roll back the parent change and collection deletions.
    $beforeParents = $read('parent');
    $beforeChildren = $read('child');
    try {
        $importer->persist('update', $importer->mapInput($schema, [
            ['id' => 100, 'name' => 'must roll back', 'comments' => [['text' => 'FAIL']]]
        ]));
        throw new RuntimeException('Expected a child constraint violation');
    } catch (\exface\Core\Exceptions\DataSheets\DataSheetWriteError $error) {
        $check($read('parent') === $beforeParents, 'Parent changes survived a child failure');
        $check($read('child') === $beforeChildren, 'Collection changes survived a child failure');
    }

    $importer->persist('update', $importer->mapInput($schema, [['id' => 100, 'comments' => []]]));
    $children = $read('child');
    $check(count($children) === 1 && $children[0]['PARENT'] == 200, 'Explicit [] did not clear only its parent collection');
    $check($read('grandchild') === [], 'Owned grandchildren were not removed with cleared children');

    foreach ([null, 'invalid', ['text' => 'not a collection'], [123], [['text' => 123]], [[]]] as $invalid) {
        try {
            $importer->mapInput($schema, [['id' => 100, 'comments' => $invalid]]);
            throw new RuntimeException('Invalid child input was silently accepted');
        } catch (\exface\Core\Exceptions\InvalidArgumentException | \exface\Core\Exceptions\DataTypes\JsonSchemaValidationError $error) {
            $checks++;
        }
    }
    echo 'Passed ' . $checks . ' nested-write checks.' . PHP_EOL;
} finally {
    // Every resolved name belongs to this connection-local fixture, not to a persistent model table.
    foreach (array_reverse($tables) as $table) {
        $connection->runSql('DROP TEMPORARY TABLE ' . $table);
    }
}
