<?php
namespace axenox\ETL\Tests\PHPUnit\Unit\Facades;

use axenox\ETL\Common\OpenAPI\OpenAPI3;
use axenox\ETL\Facades\DataFlowFacade;
use cebe\openapi\spec\OpenApi;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Facades\AbstractHttpFacade\Middleware\RouteConfigLoader;
use GuzzleHttp\Psr7\ServerRequest;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests route-depth-independent OpenAPI publication and operation matching.
 */
class DataFlowFacadeNestedRoutesTest extends TestCase
{
    /**
     * The service base excludes every operation segment and retains the requested URL version.
     */
    #[DataProvider('provideRoutes')]
    public function testPublishesServiceBaseAndValidatesOperation(string $urlPath, string $operationPath, string $basePath): void
    {
        $workbench = new Workbench();
        $request = new ServerRequest('GET', 'https://example.test' . $urlPath . '?limit=10');
        foreach (RouteConfigLoader::extractUrlComponents($request->getUri()->getPath(), 'api/dataflow') as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }
        $request = $request->withAttribute(DataFlowFacade::REQUEST_ATTRIBUTE_NAME_ROUTE, ['version' => '1.0.3']);
        $schema = $this->createPartialMock(OpenAPI3::class, ['publish']);
        $schema->expects($this->once())->method('publish')->with($basePath)->willReturn(json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Example', 'version' => '1.0.3'],
            'servers' => [['url' => 'https://example.test/' . $basePath]],
            'paths' => [$operationPath => ['get' => ['responses' => ['200' => ['description' => 'OK']]]]]
        ], JSON_THROW_ON_ERROR));
        $facade = $this->getMockBuilder(DataFlowFacade::class)
            ->setConstructorArgs([new FacadeSelector($workbench, DataFlowFacade::class)])
            ->onlyMethods(['getApiSchemaForRequest'])
            ->getMock();
        $facade->expects($this->once())->method('getApiSchemaForRequest')->with($request)->willReturn($schema);

        $published = $facade->getOpenApiJson($request);
        $validator = (new ValidatorBuilder())->fromSchema(new OpenApi($published))->getRequestValidator();
        $operation = $validator->validate($request);

        $this->assertSame($operationPath, $operation->path());
        $this->assertSame('get', $operation->method());
        $this->assertSame($published, $facade->getOpenApiJson($request));
    }

    /**
     * Covers existing single-segment and documentation routes alongside nested operation paths.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function provideRoutes(): array
    {
        return [
            'versioned single segment' => ['/api/dataflow/example/1.0/tickets', '/tickets', 'api/dataflow/example/1.0/'],
            'versioned nested route' => ['/api/dataflow/example/1.0/tickets/list', '/tickets/list', 'api/dataflow/example/1.0/'],
            'versioned deep route' => ['/api/dataflow/example/1.0/tickets/reports/daily', '/tickets/reports/daily', 'api/dataflow/example/1.0/'],
            'unversioned single segment' => ['/api/dataflow/example/tickets', '/tickets', 'api/dataflow/example/'],
            'unversioned nested route' => ['/api/dataflow/example/tickets/list', '/tickets/list', 'api/dataflow/example/'],
            'unversioned deep route' => ['/api/dataflow/example/tickets/reports/daily', '/tickets/reports/daily', 'api/dataflow/example/'],
            'OpenAPI publication' => ['/api/dataflow/example/1.0/openapi.json', '/openapi.json', 'api/dataflow/example/1.0/'],
            'Swagger UI' => ['/api/dataflow/example/swaggerui', '/swaggerui', 'api/dataflow/example/']
        ];
    }
}
