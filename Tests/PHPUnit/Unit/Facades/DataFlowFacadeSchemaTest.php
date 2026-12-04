<?php
namespace axenox\ETL\Tests\PHPUnit\Unit\Facades;

use axenox\ETL\Facades\DataFlowFacade;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Facades\AbstractHttpFacade\Middleware\RouteConfigLoader;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * Tests validation schema lookup without loading a persisted webservice.
 */
class DataFlowFacadeSchemaTest extends TestCase
{
    /**
     * Cached OpenAPI JSON is data, not an API schema object.
     */
    public function testResolvesReferencedResponseSchemaFromCachedJson(): void
    {
        $request = (new ServerRequest('GET', '/api/dataflow/example/1.0/items', ['Accept' => 'application/json']))
            ->withAttribute(RouteConfigLoader::ROUTE_PATH_ATTRIBUTE, '/items');
        $schema = ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'nullable' => true]]];
        $facade = new DataFlowFacade(new FacadeSelector(new Workbench(), DataFlowFacade::class));
        $cache = new \ReflectionProperty(DataFlowFacade::class, 'openApiCache');
        $cache->setValue($facade, [$request->getUri()->getPath() => [
            'paths' => ['/items' => ['get' => ['responses' => [
                '200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Item']]]]
            ]]]],
            'components' => ['schemas' => ['Item' => $schema]]
        ]]);

        $result = $facade->getResponseBodySchemaForCurrentRoute($request, 200);

        $this->assertSame('object', $result->type);
        $this->assertSame(['string', 'null'], $result->properties->name->type);
    }

    /**
     * The response media type selects inline schemas even when Accept allows any media type.
     */
    public function testUsesActualResponseMediaTypeForInlineSchema(): void
    {
        $request = (new ServerRequest('GET', '/api/dataflow/example/items', ['Accept' => '*/*']))
            ->withAttribute(RouteConfigLoader::ROUTE_PATH_ATTRIBUTE, '/items');
        $facade = $this->getMockBuilder(DataFlowFacade::class)
            ->setConstructorArgs([new FacadeSelector(new Workbench(), DataFlowFacade::class)])
            ->onlyMethods(['getOpenApiJson'])
            ->getMock();
        $facade->expects($this->once())->method('getOpenApiJson')->with($request)->willReturn([
            'paths' => ['/items' => ['get' => ['responses' => [
                '200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]
            ]]]]
        ]);

        $result = $facade->getResponseBodySchemaForCurrentRoute($request, 200, 'application/json; charset=utf-8');

        $this->assertSame('object', $result->type);
    }

    /**
     * Request schema lookup loads JSON through the accessor and reports missing schemas explicitly.
     */
    public function testReportsMissingRequestSchema(): void
    {
        $request = (new ServerRequest('POST', '/api/dataflow/example/items', ['Content-Type' => 'application/json']))
            ->withAttribute(RouteConfigLoader::ROUTE_PATH_ATTRIBUTE, '/items');
        $facade = $this->getMockBuilder(DataFlowFacade::class)
            ->setConstructorArgs([new FacadeSelector(new Workbench(), DataFlowFacade::class)])
            ->onlyMethods(['getOpenApiJson'])
            ->getMock();
        $facade->expects($this->once())->method('getOpenApiJson')->with($request)->willReturn(['paths' => []]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not find schema');

        $facade->getRequestBodySchemaForCurrentRoute($request);
    }
}
