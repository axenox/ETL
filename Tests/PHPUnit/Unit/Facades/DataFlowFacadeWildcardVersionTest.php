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
use PHPUnit\Framework\TestCase;

/**
 * Verifies wildcard service URLs retain their selector during OpenAPI operation validation.
 */
class DataFlowFacadeWildcardVersionTest extends TestCase
{
    /**
     * Publishes the requested range rather than the resolved release in the OpenAPI server URL.
     */
    public function testPublishesWildcardBaseAndValidatesNestedOperation(): void
    {
        $request = new ServerRequest('GET', 'https://example.test/api/dataflow/example/3.*/tickets/details');
        foreach (RouteConfigLoader::extractUrlComponents($request->getUri()->getPath(), 'api/dataflow') as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }
        $request = $request->withAttribute(DataFlowFacade::REQUEST_ATTRIBUTE_NAME_ROUTE, ['version' => '3.2']);
        $basePath = 'api/dataflow/example/3.*/';
        $schema = $this->createPartialMock(OpenAPI3::class, ['publish']);
        $schema->expects($this->once())->method('publish')->with($basePath)->willReturn(json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Example', 'version' => '3.2'],
            'servers' => [['url' => 'https://example.test/' . $basePath]],
            'paths' => ['/tickets/details' => ['get' => ['responses' => ['200' => ['description' => 'OK']]]]],
        ], JSON_THROW_ON_ERROR));
        $facade = $this->getMockBuilder(DataFlowFacade::class)
            ->setConstructorArgs([new FacadeSelector(new Workbench(), DataFlowFacade::class)])
            ->onlyMethods(['getApiSchemaForRequest'])
            ->getMock();
        $facade->expects($this->once())->method('getApiSchemaForRequest')->with($request)->willReturn($schema);

        $published = $facade->getOpenApiJson($request);
        $operation = (new ValidatorBuilder())->fromSchema(new OpenApi($published))
            ->getRequestValidator()->validate($request);

        $this->assertSame('/tickets/details', $operation->path());
        $this->assertSame('get', $operation->method());
        $this->assertSame('3.2', $published['info']['version']);
    }
}
