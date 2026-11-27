<?php

require dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'autoload.php';

use axenox\ETL\Facades\DataFlowFacade;
use axenox\ETL\Facades\Middleware\OpenApiValidationMiddleware;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\CommonLogic\Configuration;
use exface\Core\Interfaces\ConfigurationInterface;
use exface\Core\Exceptions\DataTypes\JsonSchemaValidationError;
use exface\Core\Exceptions\Facades\HttpBadRequestError;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ValidationTestFacade extends DataFlowFacade
{
    public $testWorkbench;
    public ConfigurationInterface $testConfig;

    public function getWorkbench()
    {
        return $this->testWorkbench;
    }

    public function getConfig(): ConfigurationInterface
    {
        return $this->testConfig;
    }

    public function defaultResponseLimit(): int
    {
        return $this->getDefaultMaxResponseValidationBytes();
    }

    public function configureValidation(array $settings): void
    {
        $workbench = $this->testWorkbench;
        $this->testWorkbench = (new ReflectionClass(Workbench::class))->newInstanceWithoutConstructor();
        try {
            $this->importUxonObject(new UxonObject(['validation' => $settings]));
        } finally {
            $this->testWorkbench = $workbench;
        }
    }

    public function getOpenApiJson(ServerRequestInterface $request): ?array
    {
        $schema = [
            'type' => 'object',
            'required' => ['value'],
            'properties' => ['value' => ['type' => 'integer']]
        ];
        return [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0'],
            'paths' => [
                '/test' => [
                    'post' => [
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => $schema]]
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'Test response',
                                'content' => ['application/json' => ['schema' => $schema]]
                            ]
                        ]
                    ]
                ]
            ]
        ];
    }
}

$logger = new class {
    public array $warnings = [];

    public function warning($message, array $context = []): void
    {
        $this->warnings[] = $context;
    }
};
$workbench = new class($logger) {
    public function __construct(private $logger) {}
    public function getLogger() { return $this->logger; }
};
$facade = (new ReflectionClass(ValidationTestFacade::class))->newInstanceWithoutConstructor();
$facade->testWorkbench = $workbench;
$config = new Configuration((new ReflectionClass(Workbench::class))->newInstanceWithoutConstructor());
$configFile = json_decode(file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Config' . DIRECTORY_SEPARATOR . 'axenox.ETL.config.json'), true, 512, JSON_THROW_ON_ERROR);
$configKey = 'FACADE.VALIDATION.RESPONSE.SKIP_IF_LARGER_THAN_MB';
$config->setOption($configKey, $configFile[$configKey]);
$facade->testConfig = $config;
$limit = $facade->defaultResponseLimit();
if ($limit !== 20 * 1024 * 1024) {
    throw new RuntimeException('The app response validation limit should default to 20 MiB.');
}
$middleware = new OpenApiValidationMiddleware($facade, [], null, $limit);
$request = new ServerRequest('POST', '/test', ['Content-Type' => 'application/json'], '{"value":1}');

$handle = static function (ServerRequestInterface $request, ResponseInterface $response) use ($middleware): ResponseInterface {
    $handler = new class($response) implements RequestHandlerInterface {
        public function __construct(private ResponseInterface $response) {}
        public function handle(ServerRequestInterface $request): ResponseInterface { return $this->response; }
    };
    return $middleware->process($request, $handler);
};
$assertThrows = static function (string $expected, callable $call): void {
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $expected) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException("Expected $expected");
};

$response = new Response(200, ['Content-Type' => 'application/json'], '{"value":1}');
if ($handle($request, $response) !== $response) {
    throw new RuntimeException('A valid response should be returned unchanged.');
}

$response = new Response(200, ['Content-Type' => 'application/json'], '{"value":"invalid"}');
$assertThrows(JsonSchemaValidationError::class, static fn() => $handle($request, $response));

$invalidBody = '{"value":"invalid"}';
$atLimit = str_pad($invalidBody, $limit);
$response = new Response(200, ['Content-Type' => 'application/json'], $atLimit);
$assertThrows(JsonSchemaValidationError::class, static fn() => $handle($request, $response));

$overLimit = $atLimit . ' ';
$response = new Response(200, ['Content-Type' => 'application/json'], $overLimit);
if ($handle($request, $response) !== $response || count($logger->warnings) !== 1 ||
    $logger->warnings[0] !== ['size' => $limit + 1, 'limit' => $limit]) {
    throw new RuntimeException('An oversized response should be returned unchanged and logged.');
}

$stream = new PumpStream(static function () use (&$invalidBody) {
    $chunk = $invalidBody;
    $invalidBody = '';
    return $chunk === '' ? false : $chunk;
});
$response = new Response(200, ['Content-Type' => 'application/json'], $stream);
$assertThrows(JsonSchemaValidationError::class, static fn() => $handle($request, $response));

$invalidRequest = new ServerRequest('POST', '/test', ['Content-Type' => 'application/json'], '{"value":"invalid"}');
$response = new Response(200, ['Content-Type' => 'application/json'], $overLimit);
$assertThrows(HttpBadRequestError::class, static fn() => $handle($invalidRequest, $response));

$directResponse = new Response(200, ['Content-Type' => 'application/json'], '{"value":"invalid"}');
$directHandler = new class($directResponse) implements RequestHandlerInterface {
    public function __construct(private ResponseInterface $response) {}
    public function handle(ServerRequestInterface $request): ResponseInterface { return $this->response; }
};
foreach ([-1, PHP_INT_MIN] as $negativeLimit) {
    $directMiddleware = new OpenApiValidationMiddleware($facade, [], null, $negativeLimit);
    if ($directMiddleware->process($request, $directHandler) !== $directResponse ||
        end($logger->warnings) !== ['size' => strlen('{"value":"invalid"}'), 'limit' => 0]) {
        throw new RuntimeException('A negative constructor limit should behave like zero.');
    }
    $assertThrows(HttpBadRequestError::class, static fn() => $directMiddleware->process($invalidRequest, $directHandler));
}
$unlimitedMiddleware = new OpenApiValidationMiddleware($facade, [], null, null);
$assertThrows(JsonSchemaValidationError::class, static fn() => $unlimitedMiddleware->process($request, $directHandler));

$config->setOption($configKey, 1);
if ($facade->defaultResponseLimit() !== 1024 * 1024) {
    throw new RuntimeException('The app response validation limit should convert MiB to bytes.');
}
foreach (['20', null, PHP_INT_MAX] as $invalidLimit) {
    $config->setOption($configKey, $invalidLimit);
    $assertThrows(\exface\Core\Exceptions\InvalidArgumentException::class, static fn() => $facade->defaultResponseLimit());
}

$config->setOption($configKey, -1);
$negativeGlobalLimit = $facade->defaultResponseLimit();
if ($negativeGlobalLimit !== 0) {
    throw new RuntimeException('A negative app limit should be treated as zero.');
}
$globalMiddleware = new OpenApiValidationMiddleware($facade, [], null, $negativeGlobalLimit);
$globalResponse = new Response(200, ['Content-Type' => 'application/json'], '{"value":"invalid"}');
$globalHandler = new class($globalResponse) implements RequestHandlerInterface {
    public function __construct(private ResponseInterface $response) {}
    public function handle(ServerRequestInterface $request): ResponseInterface { return $this->response; }
};
if ($globalMiddleware->process($request, $globalHandler) !== $globalResponse) {
    throw new RuntimeException('A negative app limit should skip validation of non-empty responses.');
}
$assertThrows(HttpBadRequestError::class, static fn() => $globalMiddleware->process($invalidRequest, $globalHandler));

$facade->configureValidation(['response' => ['enabled' => true, 'skip_if_larger_than_mb' => 1]]);
$response = new Response(200, ['Content-Type' => 'application/json'], '{"value":"invalid"}');
$lowGlobalLimitMiddleware = new OpenApiValidationMiddleware($facade, [], null, 10);
$handler = new class($response) implements RequestHandlerInterface {
    public function __construct(private ResponseInterface $response) {}
    public function handle(ServerRequestInterface $request): ResponseInterface { return $this->response; }
};
$assertThrows(JsonSchemaValidationError::class, static fn() => $lowGlobalLimitMiddleware->process($request, $handler));

$otherFacade = (new ReflectionClass(ValidationTestFacade::class))->newInstanceWithoutConstructor();
$otherFacade->testWorkbench = $workbench;
$otherMiddleware = new OpenApiValidationMiddleware($otherFacade, [], null, $limit);
$handler = new class($response) implements RequestHandlerInterface {
    public function __construct(private ResponseInterface $response) {}
    public function handle(ServerRequestInterface $request): ResponseInterface { return $this->response; }
};
$assertThrows(JsonSchemaValidationError::class, static fn() => $otherMiddleware->process($request, $handler));

$facade->configureValidation(['response' => ['enabled' => false]]);
$response = new Response(200, ['Content-Type' => 'application/json'], '{"value":"invalid"}');
if ($handle($request, $response) !== $response || end($logger->warnings) !== ['path' => '/test']) {
    throw new RuntimeException('The nested enabled option should disable response validation and log a warning.');
}
$assertThrows(HttpBadRequestError::class, static fn() => $handle($invalidRequest, $response));

$facade->configureValidation(['response' => ['enabled' => true, 'skip_if_larger_than_mb' => 1]]);
$oneMiB = 1024 * 1024;
if (! $facade->isResponseValidationEnabled() || $facade->getMaxResponseValidationBytes() !== $oneMiB) {
    throw new RuntimeException('Nested options should enable validation and convert MiB to bytes.');
}
$atServiceLimit = str_pad('{"value":"invalid"}', $oneMiB);
$response = new Response(200, ['Content-Type' => 'application/json'], $atServiceLimit);
$assertThrows(JsonSchemaValidationError::class, static fn() => $handle($request, $response));
$response = new Response(200, ['Content-Type' => 'application/json'], $atServiceLimit . ' ');
if ($handle($request, $response) !== $response ||
    end($logger->warnings) !== ['size' => $oneMiB + 1, 'limit' => $oneMiB]) {
    throw new RuntimeException('Responses over the nested MiB limit should skip validation.');
}

$facade->configureValidation(['response' => ['skip_if_larger_than_mb' => 0]]);
if ($handle($request, $response) !== $response) {
    throw new RuntimeException('A zero nested limit should skip validation of non-empty responses.');
}

$facade->configureValidation(['response' => ['skip_if_larger_than_mb' => PHP_INT_MIN]]);
if ($facade->getMaxResponseValidationBytes() !== 0 || $handle($request, $response) !== $response) {
    throw new RuntimeException('A negative webservice limit should behave like zero.');
}
$assertThrows(HttpBadRequestError::class, static fn() => $handle($invalidRequest, $response));

foreach ([['response' => false], ['response' => ['enabled' => 'false']],
    ['response' => ['skip_if_larger_than_mb' => '20']],
    ['response' => ['skip_if_larger_than_mb' => null]],
    ['response' => ['skip_if_larger_than_mb' => PHP_INT_MAX]]] as $settings) {
    $assertThrows(\exface\Core\Exceptions\InvalidArgumentException::class, static fn() => $facade->configureValidation($settings));
}

echo "OpenAPI validation threshold tests passed.\n";
