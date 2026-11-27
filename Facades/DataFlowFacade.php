<?php
namespace axenox\ETL\Facades;

use axenox\ETL\Common\AbstractOpenApiPrototype;
use axenox\ETL\Common\OpenAPI\OpenAPI3;
use axenox\ETL\Common\WebFlowTask;
use axenox\ETL\Facades\Middleware\RequestLoggingMiddleware;
use axenox\ETL\Factories\APISchemaFactory;
use axenox\ETL\Interfaces\APISchema\APISchemaInterface;
use axenox\ETL\Interfaces\ApiSchemaFacadeInterface;
use axenox\ETL\Interfaces\ResponseValidationConfigInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\UnavailableError;
use Flow\JSONPath\JSONPathException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use axenox\ETL\Actions\RunETLFlow;
use exface\Core\CommonLogic\Selectors\ActionSelector;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\Facades\FacadeRoutingError;
use exface\Core\Exceptions\DataTypes\JsonSchemaValidationError;
use exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade;
use exface\Core\Facades\AbstractHttpFacade\Middleware\RouteConfigLoader;
use exface\Core\Factories\ActionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use axenox\ETL\Interfaces\OpenApiFacadeInterface;
use axenox\ETL\Facades\Middleware\OpenApiValidationMiddleware;
use axenox\ETL\Facades\Middleware\OpenApiMiddleware;
use axenox\ETL\Facades\Middleware\SwaggerUiMiddleware;
use Flow\JSONPath\JSONPath;
use axenox\ETL\Facades\Middleware\RouteAuthenticationMiddleware;
use exface\Core\Exceptions\DataSheets\DataNotFoundError;
use stdClass;


/**
 * 
 * 
 * @author Andrej Kabachnik
 * 
 */
class DataFlowFacade extends AbstractHttpFacade implements OpenApiFacadeInterface, ApiSchemaFacadeInterface, ResponseValidationConfigInterface
{
    // TODO: move all OpenApiFacadeInterface methods to OpenAPI3 schema class

	const REQUEST_ATTRIBUTE_NAME_ROUTE = 'route';
	private $openApiCache = [];
    private RequestLoggingMiddleware $loggingMiddleware;
    private $verbose = null;
    private bool $responseValidationEnabled = true;
    private ?int $maxResponseValidationBytes = null;
    private $routePath = null;

    /**
	 * {@inheritDoc}
	 * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::createResponse()
	 */
	protected function createResponse(ServerRequestInterface $request): ResponseInterface
	{
	    $headers = $this->buildHeadersCommon();
        $response = null;

        $routeModel = $request->getAttribute(self::REQUEST_ATTRIBUTE_NAME_ROUTE);;

        if ((bool)$routeModel['enabled'] === false) {
            // return Service Unavailable if related data flow is not running
            throw new UnavailableError('Webservice or data flow not enabled.');
        }

        $routePath = RouteConfigLoader::getRoutePath($request);

    	// process flow
		$webserviceUID = $routeModel['UID'];
		$flowAlias = $this->tryGetFlowAliasWithVersion($webserviceUID, $routePath);
		$flowRunUID = RunETLFlow::generateFlowRunUid();
        $this->loggingMiddleware->logRequestProcessing($request, $webserviceUID, $flowRunUID);
	    $flowResult = $this->runFlow($flowAlias, $request); // flow data update
		$flowOutput = $flowResult->getMessage();
        $requestWithBody = $this->loadRequestDataWithBody($request);
				
		if ($requestWithBody->countRows() == 1) {
			$body = $this->createRequestResponseBody($requestWithBody, $request, $headers, $routeModel, $routePath);
			$response = new Response(200, $headers, $body);
		}

		if ($response === null) {
			$response = new Response(204, $headers, '', reason: 'No Content');
		}

        $this->loggingMiddleware->logRequestDone($request, $flowOutput, $response);
		return $response;
	}

	/**
	 * {@inheritDoc}
	 * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::getUrlRouteDefault()
	 */
	public function getUrlRouteDefault(): string
	{
		return 'api/dataflow';
	}

    /**
     * @param string $flowAlias
     * @param ServerRequestInterface $request
     * @param DataSheetInterface $requestLogData
     * @return ResultInterface
     * @throws \Throwable
     */
	protected function runFlow(string $flowAlias, ServerRequestInterface $request): ResultInterface
	{
        $taskData = $this->loggingMiddleware->getTaskData($request);
		$task = new WebFlowTask($this->getWorkbench(), $this, $request);
		$task->setInputData($taskData);

		$actionSelector = new ActionSelector($this->getWorkbench(), RunETLFlow::class);
		/* @var $action \axenox\ETL\Actions\RunETLFlow */
		$action = ActionFactory::createFromPrototype($actionSelector, $this->getApp());
		$action->setMetaObject($taskData->getMetaObject());
		$action->setFlowAlias($flowAlias);
		$action->setInputFlowRunUid('flow_run');

		$result = $action->handle($task);
		return $result;
	}

    /**
     *
     * /**
     * @param DataSheetInterface $requestLogData
     * @param ServerRequestInterface $request
     * @param array $headers
     * @param array $routeModel
     * @param string $routePath
     * @return string|null
     * @throws JSONPathException
     */
	private function createRequestResponseBody(
		DataSheetInterface $requestLogData,
		ServerRequestInterface $request,
		array &$headers,
		array $routeModel,
		string $routePath) : ?string
	{
        // body already created in step
        $responseHeader = $requestLogData->getRow()['response_header'];
        if ($responseHeader  !== null) {
            $headers['Content-Type'] = $responseHeader;
            return $requestLogData->getRow()['response_body'];
        }

        $flowResponse = null;
        $body = $requestLogData->getRow()['response_body'];
        if ($body !== null) {
		    $flowResponse = json_decode($body, true);
        }
        $responseModel = null;
		
		// load response model from swagger
		$methodType = strtolower($request->getMethod());
		$schemaClass = $routeModel['type__schema_class'];
        $schema = new $schemaClass($this->getWorkbench(), $routeModel['swagger_json']);
        $responseModel = $schema->getResponseDataTemplate(
            $routePath,
            $methodType,
            $routeModel['swagger_json']
        );
        // TODO move all this response creation logic to the API schemas! For now it only
        // Works with OpenAPI3 classes anyhow.
		if ($responseModel === null && empty($responseModel)) {
            return null;
		}

        $headers['Content-Type'] = 'application/json';
		// merge flow response into empty model
        if (empty($flowResponse) === false){
            $body = array_merge($responseModel, $flowResponse);
        } else {
            $body = $responseModel;
        }

		return json_encode($body);
	}

    /**
     * Loads ALL flows for a given webservice and tries to return a flow that matches the provided route path.
     * 
     * @param string $webserviceUID
     * @param string $routePath
     * @return string
     */
    protected function tryGetFlowAliasWithVersion(string $webserviceUID, string $routePath) : string
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.ETL.webservice_flow');
        $ds->getColumns()->addMultiple(['webservice', 'flow__alias_with_version', 'route']);
        $ds->getFilters()->addConditionFromString('webservice', $webserviceUID);
        $ds->dataRead();

        $matches = [];
        $rows = $ds->getRows();
        foreach ($rows as $row){
            // Compare routes without leading slashes because people will copy these slashes from
            // the swagger UI and paste them into the route field in the webservice config.
            if (strcasecmp(ltrim($row['route'], '/'), ltrim($routePath,'/')) === 0) {
                $matches[] = $row['flow__alias_with_version'];
            }
        }

        $msg = 'webservice route `' . $routePath . '` (route UID `' . $webserviceUID . '`).';
        
        switch (count($matches)) {
            case 0:
                throw new DataNotFoundError($ds, 'No data flow found for ' . $msg);
            case 1:
                return $matches[0];
            default:
                throw new DataNotFoundError($ds, 'Multiple data flows found for ' . $msg);
        }
    }

	/**
	 * {@inheritDoc}
	 * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::getMiddleware()
	 */
	protected function getMiddleware(): array
	{
	    // Use local version of JSONPathLexer with edit to
	    // Make sure to require BEFORE the JSONPath classes are loaded, so that the custom lexer replaces
	    // the one shipped with the library.
	    require_once '..' . DIRECTORY_SEPARATOR
	    . '..' . DIRECTORY_SEPARATOR
	    . 'axenox' . DIRECTORY_SEPARATOR
	    . 'etl' . DIRECTORY_SEPARATOR
	    . 'Common' . DIRECTORY_SEPARATOR
	    . 'JSONPath' . DIRECTORY_SEPARATOR
	    . 'JSONPathLexer.php';
	    
		$ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.ETL.webservice');
		$ds->getColumns()->addMultiple(
			['UID', 'local_url', 'full_url', 'version', 'type__schema_class', 'swagger_json', 'config_uxon', 'enabled']);
		$ds->dataRead();

        $excludePattern = ['/.*swaggerui$/', '/.*openapi\\.json$/'];
        $loggingMiddleware = new RequestLoggingMiddleware($this, $excludePattern);
        $this->loggingMiddleware = $loggingMiddleware;

		$middleware = parent::getMiddleware();
		$middleware[] = new RouteConfigLoader($this, $ds, 'local_url', 'config_uxon','version', $this->getUrlRouteDefault(), self::REQUEST_ATTRIBUTE_NAME_ROUTE );
		$middleware[] = new RouteAuthenticationMiddleware($this, [], true);
		$middleware[] = $loggingMiddleware;
        $middleware[] = new OpenApiValidationMiddleware(
            $this,
            $excludePattern,
            null,
            $this->getDefaultMaxResponseValidationBytes()
        );
		$middleware[] = new OpenApiMiddleware($this, $this->buildHeadersCommon(), '/.*openapi\\.json$/');
		$middleware[] = new SwaggerUiMiddleware($this, $this->buildHeadersCommon(), '/.*swaggerui$/', 'openapi.json');
		
		return $middleware;
	}

	/**
	 * {@inheritDoc}
	 * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::createResponseFromError()
	 */
	protected function createResponseFromError(\Throwable $exception, ServerRequestInterface $request = null): ResponseInterface
	{
		$code = $exception->getStatusCode();
		$headers = $this->buildHeadersCommon();

        /*
		if ($this->getWorkbench()
			->getSecurity()
			->getAuthenticatedToken()
			->isAnonymous()) {
            $response = new Response($code, $headers);
            // Don't log anonymous requests to avoid flooding the request log
            return $response;
		}
        */

        $headers['Content-Type'] = 'application/json';
        if ($exception instanceof JsonSchemaValidationError) {
            $errorData = json_encode($exception->getFormattedErrors());
		} else {
            $errorData = json_encode(['Error' => [
                'Message' => $exception->getMessage(),
                'Log-Id' => $exception->getId()]
            ]);
        }

		$response = new Response($code, $headers, $errorData);

        $this->loggingMiddleware->logRequestFailed($request, $exception, $response);
        return $response;
	}

	/**
	 * @param DataSheetInterface $requestLogData
	 */
	private function loadRequestDataWithBody(ServerRequestInterface $request) : DataSheetInterface
	{
        $requestLogData = $this->loggingMiddleware->getLogData($request);
		$requestLogData->getFilters()->addConditionFromColumnValues($requestLogData->getUidColumn());
		$requestLogData->getColumns()->addFromExpression('response_body');
        $requestLogData->getColumns()->addFromExpression('response_header');
		$requestLogData->dataRead();
        return $requestLogData;
	}

	/**
	 * 
	 * {@inheritDoc}
	 * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::buildHeadersCommon()
	 */
	protected function buildHeadersCommon(): array
	{
		$facadeHeaders = array_filter($this->getConfig()
			->getOption('FACADE.HEADERS.COMMON')
			->toArray());
		$commonHeaders = parent::buildHeadersCommon();
		return array_merge($commonHeaders, $facadeHeaders);
	}
	
	/**
	 * @deprecated move to OpenAPI3 schema class
	 * @see \axenox\ETL\Interfaces\OpenApiFacadeInterface::getOpenApiJson()
	 */
	public function getOpenApiJson(ServerRequestInterface $request): ?array
	{
		$path = $request->getUri()->getPath();
		if (array_key_exists($path, $this->openApiCache)) {
			return $this->openApiCache[$path];
		}
		
        $schema = $this->getApiSchemaForRequest($request);
        if (! $schema instanceof OpenAPI3) {
            throw new FacadeRoutingError('Cannot get OpenAPI.json from non-OpenAPI route!');
        }
        $version = $request->getAttribute(self::REQUEST_ATTRIBUTE_NAME_ROUTE)['version'];
        if ($version === null) {

        }

        $basePath = $this->getUrlRouteDefault();
        $routePath = StringDataType::substringAfter($path, $basePath, $path);
        $webserviceBase = StringDataType::substringBefore($routePath, '/', '', true, true) . '/';
        $basePath .= '/' . ltrim($webserviceBase, "/");

        $json = $schema->publish($basePath);
		$openApiJson = json_decode($json, true);
		$this->openApiCache[$path] = $openApiJson;
		return $openApiJson;
	}

    /**
	 * @deprecated move to OpenAPI3 schema class
	 * @see \axenox\ETL\Interfaces\OpenApiFacadeInterface::getOpenApiDef()
	 */
	public function getOpenApiDef(ServerRequestInterface $request): ?string
	{
	    return $this->getApiSchemaForRequest($request)->__toString();
	}

    /**
     * {@inheritDoc}
     * @see ApiSchemaFacadeInterface::getApiSchemaForRequest()
     */
    public function getApiSchemaForRequest(ServerRequestInterface $request) : ?APISchemaInterface
    {
        $routeData = $request->getAttribute(self::REQUEST_ATTRIBUTE_NAME_ROUTE);
        if (empty($routeData)) {
            throw new FacadeRoutingError('No route data found in request!');
        }

        // If the route data specifies an 'enabled' state, we use that to determine whether disabled webservices are allowed.
        // This is necessary to enable editing disabled webservices.
        $allowDisabledSchemas = !$routeData['enabled'] ?? false;
        
        return APISchemaFactory::loadAPISchema(
            $this->getWorkbench(),
            $routeData['UID'],
            $routeData['version'],
            null,
            $this,
            null,
            $allowDisabledSchemas
        );
    }

    /**
     *
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\OpenApiFacadeInterface::getRequestBodySchemaForCurrentRoute()
     */
    public function getRequestBodySchemaForCurrentRoute(ServerRequestInterface $request): object
    {
        $jsonPath = '$.paths.[#routePath#].[#methodType#].requestBody';
        $contentType = $request->getHeader('Content-Type')[0];
        return $this->getJsonSchemaFromOpenApiByRef($request, $jsonPath, $contentType);
    }

    /**
     *
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\OpenApiFacadeInterface::getResponseBodySchemaForCurrentRoute()
     */
    public function getResponseBodySchemaForCurrentRoute(ServerRequestInterface $request, int $responseCode): object
    {
        $jsonPath = '$.paths.[#routePath#].[#methodType#].responses.' . $responseCode;
        $contentType = $request->getHeader('accept')[0];
        return $this->getJsonSchemaFromOpenApiByRef($request, $jsonPath, $contentType);
    }

    /**
     * @deprecated move to OpenAPI3 schema class
	 * @see \axenox\ETL\Interfaces\OpenApiFacadeInterface::getJsonSchemaFromOpenApiByRef()
     */
    public function getJsonSchemaFromOpenApiByRef(ServerRequestInterface $request, string $jsonPath, string $contentType): object
    {
        /** @var \axenox\ETL\Interfaces\APISchema\APISchemaInterface $openApiSchema */
        $openApiSchema = $this->openApiCache[$request->getUri()->getPath()];
        // FIXME this always throws an error. It gets called by the OpenApiValidationMiddleware
        // when that finds an error and wants details.
        $openApiSchema->getRouteRouteForRequest($request);
        $jsonPath = $this->findSchemaPathInOpenApiJson($request, $jsonPath, $contentType);
        $schema = $this->findJsonDataByRef($openApiSchema, $jsonPath);
        if ($schema === null) {
            throw new InvalidArgumentException('Could not find schema with given json path in OpenApi.'
            . ' Json path: ' . $jsonPath);
        }

        $schema = is_array($schema) ? json_decode(json_encode($schema)) : $schema;
        return $this->convertNullableToNullType($schema);
    }

    /**
     *
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\OpenApiFacadeInterface::convertNullableToNullType()
     */
    public function convertNullableToNullType(object $schema) : object
    {
        if ($schema instanceof StdClass === false) {
            throw new InvalidArgumentException('');
        }

        foreach ($schema as $objectPart) {
            if (is_object($objectPart) === false) {
                continue;
            }

            if (property_exists($objectPart, 'nullable') && $objectPart->nullable === true) {
                $type = $objectPart->type;
                $objectPart->type = [ $type,  'null'];
            } else {
                $this->convertNullableToNullType($objectPart);
            }
        }

        return $schema;
    }


    /**
     * @deprecated move to OpenAPI3 schema class
     * @see \axenox\ETL\Interfaces\OpenApiFacadeInterface::findSchemaPathInOpenApiJson()
     */
    public function findSchemaPathInOpenApiJson(ServerRequestInterface $request, string $jsonPath, string $contentType): string
    {
        $path = $this->getRoutePath($request);
        $routePath = rtrim(strstr($path, '/'), '/');
        $methodType = strtolower($request->getMethod());

        $jsonPath .= '.content.[#ContentType#].schema';
        return str_replace(
            ['[#routePath#]', '[#methodType#]', '[#ContentType#]'],
            [$routePath, $methodType, $contentType],
            $jsonPath);
    }

    /**
     * @param array|null $openApiSchema
     * @param string $jsonPath
     * @return mixed|null
     * @throws \Flow\JSONPath\JSONPathException
     */
    public function findJsonDataByRef(?array $openApiSchema, string $jsonPath): mixed
    {
        $jsonPathFinder = new JSONPath($openApiSchema);
        $refSchema = $jsonPathFinder->find($jsonPath)->getData()[0] ?? null;
        if ($refSchema != null) {
            $refSchema = str_replace('#', '$', $refSchema['$ref']);
            $refSchema = str_replace('/', '.', $refSchema);
            return $jsonPathFinder->find($refSchema)->getData()[0] ?? null;
        }

        return null;
    }

    /**
     * @param ServerRequestInterface $request
     * @return string
     */
    public function getRoutePath(ServerRequestInterface $request, array $routeModel = null): string
    {
        if ($this->routePath !== null) {
            return $this->routePath;
        }

        $path = $request->getUri()->getPath();
        $routeComponents = AbstractOpenApiPrototype::extractUrlComponents($path);
        $this->routePath = $routeComponents['route'];
        return $this->routePath;
    }

    /**
     * Configure the validation options for this facade.
     * Set verbose true if the validation should produce a detailed multiple result error message on error.
     * Set to false if you want the request to be fast, resulting in a short and single error message on error.
     * Set response.enabled to false to skip response validation. Set
     * response.skip_if_larger_than_mb to an integer to override the global response
     * validation limit (1 MB = 1048576 bytes); negative values are treated as zero.
     *
     * @uxon-property validation
     * @uxon-type object
     * @uxon-template {"verbose": false, "response": {"enabled": true, "skip_if_larger_than_mb": 20}}
     *
     * @param UxonObject $uxon
     * @return AbstractHttpFacade
     */
    protected function setValidation(UxonObject $uxon) : AbstractHttpFacade
    {
        if (($verbose = $uxon->getProperty('verbose')) !== null) {
            $this->verbose = $verbose;
        }

        if ($uxon->hasProperty('response')) {
            $response = $uxon->getProperty('response');
            if (! $response instanceof UxonObject) {
                throw new InvalidArgumentException('validation.response must be an object.');
            }
            if ($response->hasProperty('enabled')) {
                $enabled = $response->getProperty('enabled');
                if (! is_bool($enabled)) {
                    throw new InvalidArgumentException('validation.response.enabled must be a boolean.');
                }
                $this->responseValidationEnabled = $enabled;
            }
            if ($response->hasProperty('skip_if_larger_than_mb')) {
                $this->maxResponseValidationBytes = $this->responseValidationLimitToBytes(
                    $response->getProperty('skip_if_larger_than_mb'),
                    'validation.response.skip_if_larger_than_mb'
                );
            }
        }

        return $this;
    }

    protected function getDefaultMaxResponseValidationBytes(): int
    {
        $key = 'FACADE.VALIDATION.RESPONSE.SKIP_IF_LARGER_THAN_MB';
        return $this->responseValidationLimitToBytes($this->getConfig()->getOption($key), $key);
    }

    private function responseValidationLimitToBytes($maxMb, string $name): int
    {
        // Check for overflow before converting MiB to bytes.
        if (! is_int($maxMb) || $maxMb > intdiv(PHP_INT_MAX, 1048576)) {
            throw new InvalidArgumentException($name . ' must be an integer within the supported size range.');
        }
        return max(0, $maxMb) * 1048576;
    }

    public function isResponseValidationEnabled(): bool
    {
        return $this->responseValidationEnabled;
    }

    public function getMaxResponseValidationBytes(): ?int
    {
        return $this->maxResponseValidationBytes;
    }

    public function isVerbose(): ?bool
    {
        return $this->verbose;
    }
}