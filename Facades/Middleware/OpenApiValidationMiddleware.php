<?php
namespace axenox\ETL\Facades\Middleware;

use cebe\openapi\exceptions\TypeErrorException;
use cebe\openapi\exceptions\UnresolvableReferenceException;
use exface\Core\DataTypes\JsonDataType;
use League\OpenAPIValidation\PSR7\Exception\Validation\AddressValidationFailed;
use League\OpenAPIValidation\PSR7\Exception\Validation\InvalidParameter;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use axenox\ETL\Interfaces\OpenApiFacadeInterface;
use axenox\ETL\Interfaces\ResponseValidationConfigInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Exceptions\DataTypes\JsonSchemaValidationError;
use cebe\openapi\spec\OpenApi;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use cebe\openapi\ReferenceContext;
use exface\Core\Exceptions\Facades\HttpBadRequestError;
use League\OpenAPIValidation\Schema\Exception\SchemaMismatch;
use GuzzleHttp\Exception\BadResponseException;
use Throwable;

/**
 * This middleware adds request and response validation to facades implementing OpenApiFacadeInterface
 * 
 * @author andrej.kabachnik
 *
 */
final class OpenApiValidationMiddleware implements MiddlewareInterface
{

    private OpenApiFacadeInterface $facade;
    
    private array $excludePatterns = [];

    private $verboseUrlParam = null;

    private ?int $maxResponseValidationBytes;

    /**
     * A null response limit leaves the size unlimited; negative limits are treated as zero.
     * The limit affects response validation only, not request validation or response delivery.
     */
    public function __construct(OpenApiFacadeInterface $facade, array $excludePatterns = [], string $verboseUrlParam = null, ?int $maxResponseValidationBytes = null)
    {
        $this->facade = $facade;
        $this->excludePatterns = $excludePatterns;
        $this->verboseUrlParam = $verboseUrlParam;
        $this->maxResponseValidationBytes = $maxResponseValidationBytes === null ? null : max(0, $maxResponseValidationBytes);
    }

    /**
     * Process an incoming server request.
     *
     * Processes an incoming server request in order to produce a response.
     * If unable to produce the response itself, it may delegate to the provided
     * request handler to do so.
     *
     * @throws TypeErrorException if request does not contain a valid openapi
     * @throws UnresolvableReferenceException if references within the openapi could not be resolved
     * @throws JsonSchemaValidationError if request  or response did not match json schema
     * @throws HttpBadRequestError if request contained an unknown validation error
     * @throws BadResponseException if response contained an unknown validation error
     * @throws \Flow\JSONPath\JSONPathException if json path for schema produces an error
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        foreach ($this->excludePatterns as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return $handler->handle($request);
            }
        }
        
        $swaggerArray = $this->facade->getOpenApiJson($request);
        if ($swaggerArray === null) {
            return $handler->handle($request);
        }
        
        $schema = new OpenApi($swaggerArray);
        $schema->resolveReferences(new ReferenceContext($schema, "/"));
        
        $builder = (new ValidatorBuilder())->fromSchema($schema);
        $requestValidator = $builder->getRequestValidator();
        
        // 1. Validate request
        try {
            $matchedOASOperation = $requestValidator->validate($request);
        } catch (ValidationFailed $exception) {
            $prev = $exception->getPrevious();
            if ($prev) {
                $msg = $prev->getMessage();
                switch (true) {
                    case $prev instanceof SchemaMismatch && str_contains($exception->getMessage(), 'Body'):
                        if ($this->isVerbose($request) && $this->hasJsonBody($request)) {
                            try {
                                $schema = $this->facade->getRequestBodySchemaForCurrentRoute($request);
                                $json = $request->getBody()->__toString();
                                JsonDataType::validateJsonSchema($json, $schema);
                            } catch (JsonSchemaValidationError $e) {
                                $errors = [
                                    'error' => $exception->getMessage(),
                                    'details' => $e->getErrors()
                                ];
                                $eDetails = new JsonSchemaValidationError($errors, 'Invalid request body', null, null, $json);
                                throw new HttpBadRequestError($request, $e->getMessage(), null, $eDetails);
                            } catch (Throwable $e) {
                                throw $prev;
                            }
                        }

                        $path = $this->buildJsonPathToMismatch($prev);
                        if ($path !== false) {
                            $path = " (JSON-Path to affected property: '" . $path . "')";
                        } else {
                            $path = '';
                        }
                        
                        throw new HttpBadRequestError($request, $exception->getMessage() . $path, null, $exception);
                    case $prev instanceof InvalidParameter:
                        $schemaError = $prev->getPrevious();
                        $context = 'Invalid request parameter';
                        // Reflect the offending parameter value, but HTML-encode it so any attacker-controlled
                        // content (e.g. XSS probes) is rendered inert in every context - even if the response
                        // were ever interpreted as HTML. json_encode + application/json + nosniff already
                        // protect the JSON response; this is defense-in-depth.
                        $safeValue = htmlspecialchars($prev->value(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $msg = "Parameter '" . $prev->name() . "' has invalid value '" . $safeValue . "'";
                        if ($schemaError !== null) {
                            $msg .= '. ' . $schemaError->getMessage();
                        }
                        throw new HttpBadRequestError($request, $context . ': ' . $msg, null, $exception);
                }
            }

            throw new HttpBadRequestError($request, $exception->getMessage(), null, $exception);
        }
        
        // 2. Process request
        $response = $handler->handle($request);
        
        // 3. Validate response
        $statusCode = $response->getStatusCode();
        // just validate successful response if there is any - 204 has none as RFC9110 defines
        if ($statusCode >= 200 && $statusCode < 300 && $statusCode != 204) {
            $limit = $this->maxResponseValidationBytes;
            // Route configuration is loaded after middleware construction, so read its overrides here.
            if ($this->facade instanceof ResponseValidationConfigInterface) {
                if (! $this->facade->isResponseValidationEnabled()) {
                    $this->facade->getWorkbench()->getLogger()->warning(
                        'Skipping OpenAPI response validation: disabled for webservice {path}.',
                        ['path' => $request->getUri()->getPath()]
                    );
                    return $response;
                }
                $limit = $this->facade->getMaxResponseValidationBytes() ?? $limit;
            }
            // Unknown sizes remain validated; the size check must not consume the response stream.
            $size = $response->getBody()->getSize();
            if ($limit !== null && $size !== null && $size > $limit) {
                $this->facade->getWorkbench()->getLogger()->warning(
                    'Skipping OpenAPI response validation: response size is {size} bytes, exceeding the limit of {limit} bytes.',
                    ['size' => $size, 'limit' => $limit]
                );
                return $response;
            }

            $responseValidator = $builder->getResponseValidator();
            try {
                $responseValidator->validate($matchedOASOperation, $response);
            } catch (ValidationFailed $exception) {
                $message = $exception instanceof AddressValidationFailed ? $exception->getVerboseMessage() : $exception->getMessage();
                if ($this->isVerbose($request) && $this->hasJsonBody($response)) {
                    try {
                        $schema = $this->facade->getResponseBodySchemaForCurrentRoute(
                            $request,
                            $statusCode,
                            $response->getHeaderLine('Content-Type')
                        );
                        $json = $response->getBody()->__toString();
                        JsonDataType::validateJsonSchema($json, $schema);
                    } catch (JsonSchemaValidationError $e) {
                        $errors = [
                            'error' => $message,
                            'details' => $e->getErrors()
                        ];
                        throw (new JsonSchemaValidationError($errors, 'Invalid response body', null, null, $json))->setStatusCode(500);
                    }
                }
                throw (new JsonSchemaValidationError(['error' => $message, 'details' => $message], 'Invalid response body', null, null, $response->getBody()->__toString()))->setStatusCode(500);
            }
        }
        
        return $response;
    }
    
    protected function hasJsonBody(ServerRequestInterface|ResponseInterface $response) : bool
    {
        $contentType = implode(';', $response->getHeader('Content-Type'));
        return stripos($contentType, 'json') !== false;
    }
    
    protected function getWorkbench() : WorkbenchInterface
    {
        return $this->facade->getWorkbench();
    }
    
    protected function isVerbose(ServerRequestInterface $request) : bool
    {
        // TODO replace this ugly method check by an interface or something more elegant
        if (method_exists($this->facade, 'isVerbose')) {
            $verbose = $this->facade->isVerbose();
        }
        if (is_bool($verbose) === true) {
            return $verbose;
        } elseif ($this->verboseUrlParam !== null) {
            return $request->getQueryParams()[$this->verboseUrlParam] === 'true';
        }
        return false;
    }

    /**
     * Builds a JSON path to a SchemaMismatch error, by parsing its data breadcrumbs.
     * 
     * Returns FALSE if there were no breadcrumbs to follow.
     * 
     * @param SchemaMismatch $schemaMismatch
     * @return bool|string
     */
    protected function buildJsonPathToMismatch(SchemaMismatch $schemaMismatch) : bool|string
    {
        $breadCrumb = $schemaMismatch->dataBreadCrumb()->buildChain();
        
        if(empty($breadCrumb)) {
            return false;
        } 
        
        foreach ($breadCrumb as $idx => $breadCrumbItem) {
            if (is_numeric($breadCrumbItem)) {
                $breadCrumb[$idx] = '[' . $breadCrumbItem . ']';
            }
        }

        return '$.' . implode('.', $breadCrumb);
    }
}
