<?php

declare(strict_types=1);

namespace Rasuvaeff\Mcp\OpenApi\Tests;

use Rasuvaeff\Mcp\OpenApi\Exception\InvalidSpecException;
use Rasuvaeff\Mcp\OpenApi\Exception\UnknownOperationException;
use Rasuvaeff\Mcp\OpenApi\LocalDefinitions;
use Rasuvaeff\Mcp\OpenApi\Operation;
use Rasuvaeff\Mcp\OpenApi\OperationContractValidator;
use Rasuvaeff\Mcp\OpenApi\OutputSchemaProjector;
use Rasuvaeff\Mcp\OpenApi\SpecIndex;
use Rasuvaeff\Mcp\OpenApi\Tests\Support\OpenApiFixture;
use Rasuvaeff\Mcp\OpenApi\Tests\Support\WarningsAsErrors;
use Rasuvaeff\Mcp\OpenApi\ToolNameValidator;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(SpecIndex::class)]
#[Covers(InvalidSpecException::class)]
#[Covers(UnknownOperationException::class)]
#[Covers(LocalDefinitions::class)]
#[Covers(Operation::class)]
#[Covers(OperationContractValidator::class)]
#[Covers(OutputSchemaProjector::class)]
#[Covers(ToolNameValidator::class)]
final class SpecIndexTest
{
    public function indexesOperationById(): void
    {
        $operation = (new SpecIndex(OpenApiFixture::spec()))->get('getBlogTags');

        Assert::same($operation->operationId, 'getBlogTags');
        Assert::same($operation->method, 'GET');
        Assert::same($operation->path, '/rest/blog-tags');
        Assert::same($operation->description, 'List blog tags');
    }

    public function mergesPathLevelParameters(): void
    {
        $operation = (new SpecIndex(OpenApiFixture::spec()))->get('getBlogTagBySlug');

        Assert::same($operation->parameters[0]['name'], 'slug');
        Assert::same($operation->parameters[0]['in'], 'path');
        Assert::true($operation->parameters[0]['required']);
    }

    public function anExtensionFieldAmongTheResponsesIsNotAResponse(): void
    {
        $operation = (new SpecIndex(['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/a' => ['get' => [
            'operationId' => 'getA',
            'responses' => ['x-stable' => true, '200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]]]]],
        ]]]]))->get('getA');

        Assert::same($operation->outputSchema['properties'] ?? null, ['id' => ['type' => 'integer']]);
    }

    public function resolvesRequestBodyRef(): void
    {
        $operation = (new SpecIndex(OpenApiFixture::spec()))->get('createSubscriber');

        Assert::same($operation->requestBodySchema['required'] ?? null, ['email']);
        Assert::true($operation->requestBodyRequired);
    }

    public function resolvesRequiredFlagFromReferencedRequestBody(): void
    {
        $operation = (new SpecIndex(['openapi' => '3.1.0',
            'paths' => ['/x' => ['post' => [
                'operationId' => 'op',
                'requestBody' => ['$ref' => '#/components/requestBodies/Payload'],
            ]]],
            'components' => ['requestBodies' => ['Payload' => [
                'required' => true,
                'content' => ['application/json' => ['schema' => ['type' => 'object']]],
            ]]],
        ]))->get('op');

        Assert::true($operation->requestBodyRequired);
        Assert::same($operation->requestBodySchema, ['type' => 'object']);
    }

    public function throwsOnDuplicateOperationId(): void
    {
        $caught = null;

        try {
            new SpecIndex(['openapi' => '3.1.0',
                'paths' => [
                    '/first' => ['get' => ['operationId' => 'duplicate']],
                    '/second' => ['post' => ['operationId' => 'duplicate']],
                ],
            ]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('GET /first');
        Assert::string($caught->getMessage())->contains('POST /second');
    }

    public function throwsOnUnknownOperation(): void
    {
        Expect::exception(UnknownOperationException::class)
            ->withMessage('Operation "nonExistent" is not present in the OpenAPI document; known operations: a, b');

        (new SpecIndex(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => ['operationId' => 'a'], 'post' => ['operationId' => 'b']]]]))->get('nonExistent');
    }

    public function operationWithoutIdIsNotIndexed(): void
    {
        Expect::exception(UnknownOperationException::class);

        // "/rest/no-id" get has no operationId — it must not be reachable
        (new SpecIndex(OpenApiFixture::spec()))->get('');
    }

    public function throwsOnSpecWithoutPaths(): void
    {
        Expect::exception(InvalidSpecException::class);

        new SpecIndex(['openapi' => '3.0.0']);
    }

    public function fromJsonRejectsMalformedDocument(): void
    {
        Expect::exception(InvalidSpecException::class);

        SpecIndex::fromJson('{broken');
    }

    public function fromFileRejectsMissingFile(): void
    {
        Expect::exception(InvalidSpecException::class);

        SpecIndex::fromFile('/nonexistent/spec.json');
    }

    public function fromJsonParsesDocument(): void
    {
        $index = SpecIndex::fromJson(json_encode(OpenApiFixture::spec(), JSON_THROW_ON_ERROR));

        Assert::same($index->get('getBlogTags')->operationId, 'getBlogTags');
    }

    public function throwsOnUnresolvableRef(): void
    {
        $spec = OpenApiFixture::spec();
        $spec['paths']['/rest/subscriber']['post']['requestBody']['content']['application/json']['schema']['$ref'] = '#/components/schemas/Missing';

        $caught = null;

        try {
            (new SpecIndex($spec))->get('createSubscriber');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('Missing');
    }

    public function fromJsonReportsInvalidJsonSpecifically(): void
    {
        $caught = null;

        try {
            SpecIndex::fromJson('{broken');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('not valid JSON');
    }

    public function numericPathKeyIsSkipped(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '0' => ['get' => ['operationId' => 'zeroOp']],
                '/ok' => ['get' => ['operationId' => 'okOp']],
            ],
        ]);

        Expect::exception(UnknownOperationException::class);

        $index->get('zeroOp');
    }

    public function nonArrayPathItemIsSkipped(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/garbage' => 'not-a-path-item',
                '/ok' => ['get' => ['operationId' => 'okOp']],
            ],
        ]);

        Assert::same($index->get('okOp')->operationId, 'okOp');
    }

    public function emptyOperationIdIsNotIndexedEvenWithValidPath(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/x' => ['get' => ['operationId' => '']],
                '/ok' => ['get' => ['operationId' => 'okOp']],
            ],
        ]);

        Expect::exception(UnknownOperationException::class);

        $index->get('');
    }

    public function pathWithoutLeadingSlashIsNotIndexed(): void
    {
        // HttpOperationExecutor concatenates baseUrl . path with no
        // separator; a path lacking the leading slash would splice into the
        // host ("https://api.test" + "evil.com/x" = "https://api.testevil.com/x").
        // The OpenAPI spec itself requires every Path Item key to start with
        // "/" — this is also just rejecting a non-conformant document.
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                'evil.com/x' => ['get' => ['operationId' => 'op']],
                '/ok' => ['get' => ['operationId' => 'okOp']],
            ],
        ]);

        Expect::exception(UnknownOperationException::class);

        $index->get('op');
    }

    public function tagsAreExtractedFromTheOperation(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => ['/x' => ['get' => ['operationId' => 'op', 'tags' => ['admin', 'reporting']]]],
        ]);

        Assert::same($index->get('op')->tags, ['admin', 'reporting']);
    }

    public function operationWithoutTagsHasAnEmptyTagsList(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => ['operationId' => 'op']]]]);

        Assert::same($index->get('op')->tags, []);
    }

    public function nonStringTagEntriesAreDropped(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => ['/x' => ['get' => ['operationId' => 'op', 'tags' => ['admin', 42, '', null]]]],
        ]);

        Assert::same($index->get('op')->tags, ['admin']);
    }

    public function descriptionWinsOverSummary(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/x' => ['get' => [
                    'operationId' => 'op',
                    'summary' => 'short summary',
                    'description' => 'long description',
                ]],
            ],
        ]);

        Assert::same($index->get('op')->description, 'long description');
    }

    public function requestBodyWithoutRequiredFlagIsOptional(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/x' => ['post' => [
                    'operationId' => 'op',
                    'requestBody' => [
                        'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                    ],
                ]],
            ],
        ]);

        Assert::false($index->get('op')->requestBodyRequired);
    }

    public function parametersAreNormalizedExactly(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/items/{id}' => [
                    'parameters' => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'inherited', 'in' => 'query', 'description' => 'from path level'],
                    ],
                    'get' => [
                        'operationId' => 'richOp',
                        'parameters' => [
                            // одноимённый с path-параметром, но другой in — оба должны остаться
                            ['name' => 'id', 'in' => 'query', 'required' => true],
                            // переопределяет path-level запись с тем же in+name
                            ['name' => 'inherited', 'in' => 'query', 'description' => 'overridden'],
                            ['name' => 'flagless', 'in' => 'query'],
                        ],
                    ],
                ],
            ],
        ]);

        Assert::same($index->get('richOp')->parameters, [
            [
                'name' => 'id',
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'integer'],
                'description' => '',
                'style' => 'simple',
                'explode' => false,
                'allowReserved' => false,
            ],
            [
                'name' => 'inherited',
                'in' => 'query',
                'required' => false,
                'schema' => [],
                'description' => 'overridden',
                'style' => 'form',
                'explode' => true,
                'allowReserved' => false,
            ],
            [
                'name' => 'id',
                'in' => 'query',
                'required' => true,
                'schema' => [],
                'description' => '',
                'style' => 'form',
                'explode' => true,
                'allowReserved' => false,
            ],
            [
                'name' => 'flagless',
                'in' => 'query',
                'required' => false,
                'schema' => [],
                'description' => '',
                'style' => 'form',
                'explode' => true,
                'allowReserved' => false,
            ],
        ]);
    }

    public function throwsOnToolNameWithASpace(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => ['/x' => ['get' => ['operationId' => 'get user']]],
        ]);

        $caught = null;

        try {
            $index->get('get user');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('get user');
    }

    public function toolNameWithTrailingNewlineIsRejected(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => ['/x' => ['get' => ['operationId' => "validName\n"]]],
        ]);

        Expect::exception(InvalidSpecException::class);

        $index->get("validName\n");
    }

    public function toolNameAtMaxLengthIsAccepted(): void
    {
        $name = str_repeat('a', 64);
        $index = new SpecIndex(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => ['operationId' => $name]]]]);

        Assert::same($index->get($name)->operationId, $name);
    }

    public function toolNameBeyondMaxLengthIsRejected(): void
    {
        $name = str_repeat('a', 65);
        $index = new SpecIndex(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => ['operationId' => $name]]]]);

        Expect::exception(InvalidSpecException::class);

        $index->get($name);
    }

    public function toolNameWithAllowedCharsIsAccepted(): void
    {
        $name = 'get.user_by-id/v2';
        $index = new SpecIndex(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => ['operationId' => $name]]]]);

        Assert::same($index->get($name)->operationId, $name);
    }

    public function toolNameWithUnicodeIsRejected(): void
    {
        $name = 'gëtUser';
        $index = new SpecIndex(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => ['operationId' => $name]]]]);

        Expect::exception(InvalidSpecException::class);

        $index->get($name);
    }

    public function nullableUnionScalarTypeIsAccepted(): void
    {
        $operation = $this->operationWithParameter([
            'name' => 'q',
            'in' => 'query',
            'schema' => ['type' => ['string', 'null']],
        ]);

        Assert::same($operation->parameters[0]['schema'], ['type' => ['string', 'null']]);
    }

    public function nullFirstUnionScalarTypeIsAccepted(): void
    {
        $operation = $this->operationWithParameter([
            'name' => 'q',
            'in' => 'query',
            'schema' => ['type' => ['null', 'integer']],
        ]);

        Assert::same($operation->parameters[0]['schema']['type'], ['null', 'integer']);
    }

    public function aParameterSchemaWithoutATypeThrows(): void
    {
        $caught = null;

        try {
            $this->operationWithParameter(['name' => 'q', 'in' => 'query', 'schema' => ['minLength' => 1]]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('type null is not supported');
    }

    public function unionTypeWithTwoScalarMembersThrows(): void
    {
        Expect::exception(InvalidSpecException::class);

        $this->operationWithParameter(['name' => 'q', 'in' => 'query', 'schema' => ['type' => ['string', 'integer']]]);
    }

    public function unionTypeWithUnsupportedScalarThrows(): void
    {
        $caught = null;

        try {
            $this->operationWithParameter(['name' => 'q', 'in' => 'query', 'schema' => ['type' => ['object', 'null']]]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('["object","null"]');
    }

    public function unsupportedHeaderParameterFailsWhenOperationIsSelected(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/unsupported' => ['get' => [
                    'operationId' => 'unsupported',
                    'parameters' => [['name' => 'X-Trace', 'in' => 'header', 'required' => true]],
                ]],
                '/supported' => ['get' => ['operationId' => 'supported']],
            ],
        ]);

        Assert::same($index->get('supported')->operationId, 'supported');

        $caught = null;

        try {
            $index->get('unsupported');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('unsupported header parameter "X-Trace"');
    }

    public function unsupportedCookieParameterThrows(): void
    {
        Expect::exception(InvalidSpecException::class);

        $this->operationWithParameter(['name' => 'session', 'in' => 'cookie']);
    }

    public function arrayParameterSchemaThrows(): void
    {
        // an array schema with NO items (or non-scalar items) still fails
        // closed — only arrays of scalars are bridged
        $caught = null;

        try {
            $this->operationWithParameter(['name' => 'ids', 'in' => 'query', 'schema' => ['type' => 'array']]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('array of scalar items');
        Assert::string($caught->getMessage())->contains('"ids"');
    }

    public function unsupportedSerializationOptionsThrow(): void
    {
        foreach ([
            ['name' => 'id', 'in' => 'path', 'style' => 'matrix'],
            ['name' => 'q', 'in' => 'query', 'explode' => false],
            ['name' => 'q', 'in' => 'query', 'allowReserved' => true],
        ] as $parameter) {
            $caught = null;

            try {
                $this->operationWithParameter($parameter);
            } catch (InvalidSpecException $caught) {
            }

            Assert::notNull($caught);
        }
    }

    public function styleMismatchMessageNamesTheExpectedStylePerParameterLocation(): void
    {
        $caught = null;

        try {
            $this->operationWithParameter(['name' => 'id', 'in' => 'path', 'style' => 'matrix']);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('only "simple" is supported for path parameters');

        $caught = null;

        try {
            $this->operationWithParameter(['name' => 'q', 'in' => 'query', 'style' => 'spaceDelimited']);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('only "form" is supported for query parameters');
    }

    public function arrayQueryParametersAreAccepted(): void
    {
        // the fixture operation carries an enum-constrained, maxItems-capped
        // array and a plain string array — both must build
        $operation = (new SpecIndex(OpenApiFixture::spec()))->get('getCreators');

        Assert::same(count($operation->parameters), 3);
    }

    public function nullableArrayTypeIsAccepted(): void
    {
        // OpenAPI 3.1 union notation
        $operation = $this->operationWithParameter([
            'name' => 'tags',
            'in' => 'query',
            'schema' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
        ]);

        Assert::same($operation->parameters[0]['name'], 'tags');
    }

    public function arrayExplodeFalseIsAcceptedForQueryParameters(): void
    {
        // comma-separated is a legal OpenAPI form for arrays — the scalar
        // branch rejects explode=false, the array branch must not
        $operation = $this->operationWithParameter([
            'name' => 'tags',
            'in' => 'query',
            'explode' => false,
            'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]);

        Assert::same($operation->parameters[0]['name'], 'tags');
    }

    public function arraySchemaOutsideQueryIsRejected(): void
    {
        $caught = null;

        try {
            $this->operationWithParameter([
                'name' => 'ids',
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('array schema outside a query parameter');
    }

    public function arrayOfNonScalarItemsIsRejected(): void
    {
        foreach ([
            'object items' => ['type' => 'array', 'items' => ['type' => 'object']],
            'nested arrays' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string']]],
            'missing items' => ['type' => 'array'],
        ] as $schema) {
            $caught = null;

            try {
                $this->operationWithParameter(['name' => 'q', 'in' => 'query', 'schema' => $schema]);
            } catch (InvalidSpecException $caught) {
            }

            Assert::notNull($caught);
            Assert::string($caught->getMessage())->contains('array of scalar items');
        }
    }

    public function parametersAfterAnArrayParameterAreStillValidated(): void
    {
        $caught = null;

        try {
            (new SpecIndex(['openapi' => '3.1.0',
                'paths' => ['/x' => ['get' => [
                    'operationId' => 'op',
                    'parameters' => [
                        ['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                        ['name' => 'filter', 'in' => 'query', 'schema' => ['type' => 'object']],
                    ],
                ]]],
            ]))->get('op');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('must use a scalar schema');
    }

    public function arrayParameterStyleOutsideFormIsRejected(): void
    {
        $caught = null;

        try {
            $this->operationWithParameter([
                'name' => 'q',
                'in' => 'query',
                'style' => 'spaceDelimited',
                'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('only "form" is supported for query parameters');
    }

    public function explodeMismatchMessageNamesTheActualExplodeValue(): void
    {
        $caught = null;

        try {
            // query parameters expect explode=true; false is the mismatch
            $this->operationWithParameter(['name' => 'q', 'in' => 'query', 'explode' => false]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('unsupported explode=false');

        $caught = null;

        try {
            // path parameters expect explode=false; true is the mismatch
            $this->operationWithParameter(['name' => 'id', 'in' => 'path', 'explode' => true]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('unsupported explode=true');
    }

    public function refSiblingsSurviveResolution(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/x' => ['post' => [
                    'operationId' => 'op',
                    'requestBody' => [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => [
                            '$ref' => '#/components/schemas/Base',
                            'description' => 'local override',
                            'example' => ['a' => 1],
                        ]]],
                    ],
                ]],
            ],
            'components' => ['schemas' => ['Base' => [
                'type' => 'object',
                'properties' => ['nested' => ['$ref' => '#/components/schemas/Leaf']],
            ], 'Leaf' => ['type' => 'string']]],
        ]);

        Assert::same($index->get('op')->requestBodySchema, [
            'type' => 'object',
            'properties' => ['nested' => ['type' => 'string']],
            'description' => 'local override',
            'example' => ['a' => 1],
        ]);
    }

    public function jsonPointerEscapesAreDecoded(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/x' => ['get' => [
                    'operationId' => 'op',
                    'parameters' => [
                        ['name' => 'p', 'in' => 'query', 'schema' => ['$ref' => '#/components/schemas/a~1b~0c']],
                    ],
                ]],
            ],
            'components' => ['schemas' => ['a/b~c' => ['type' => 'string']]],
        ]);

        Assert::same($index->get('op')->parameters[0]['schema'], ['type' => 'string']);
    }

    public function refChainAtTheLimitIsAccepted(): void
    {
        Assert::same(
            $this->indexWithRefChainOfLength(32)->get('op')->parameters[0]['schema'],
            ['type' => 'string'],
        );
    }

    public function deepSchemaNestingWithoutRefsIsNotLimited(): void
    {
        Assert::same($this->indexWithSchemaOfDepth(40)->get('op')->operationId, 'op');
    }

    public function aResponseTooLargeToInlineIsNotAdvertised(): void
    {
        $schemas = ['leaf' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]]];
        $previous = 'leaf';

        foreach (['l1', 'l2', 'l3', 'l4'] as $level) {
            $schemas[$level] = ['type' => 'object', 'properties' => array_fill_keys(
                array_map(static fn(int $i): string => 'p' . $i, range(0, 19)),
                ['$ref' => '#/components/schemas/' . $previous],
            )];
            $previous = $level;
        }

        $operation = (new SpecIndex([
            'openapi' => '3.1.0',
            'paths' => ['/x' => ['post' => [
                'operationId' => 'op',
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/leaf']]]],
                'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/l4']]]]],
            ]]],
            'components' => ['schemas' => $schemas],
        ]))->get('op');

        Assert::null($operation->outputSchema);
        Assert::same($operation->requestBodySchema, $schemas['leaf']);
    }

    public function refFanOutBeyondTheNodeBudgetIsRejected(): void
    {
        // a compact document whose shared schemas EXPAND combinatorially:
        // four levels of 20-way fan-out inline to ~20^4 nodes — a hostile or
        // degenerate remote spec must hit the resolution budget, not OOM
        $components = ['leaf' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]]];
        $previous = 'leaf';

        foreach (['l1', 'l2', 'l3', 'l4'] as $level) {
            $properties = [];

            for ($i = 0; $i < 20; ++$i) {
                $properties['p' . $i] = ['$ref' => '#/components/schemas/' . $previous];
            }

            $components[$level] = ['type' => 'object', 'properties' => $properties];
            $previous = $level;
        }

        $caught = null;

        try {
            (new SpecIndex(['openapi' => '3.1.0',
                'paths' => [
                    '/fan' => ['post' => [
                        'operationId' => 'fanOut',
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/l4']]]],
                    ]],
                ],
                'components' => ['schemas' => $components],
            ]))->get('fanOut');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('Operation "fanOut": ')->contains('schema-inlining budget');
    }

    public function oversizedDocumentIsRejectedBeforeDecoding(): void
    {
        $caught = null;

        try {
            SpecIndex::fromJson('{"pad":"' . str_repeat('a', SpecIndex::MAX_DOCUMENT_BYTES) . '"}');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('byte limit');
    }

    public function documentExactlyAtTheLimitParses(): void
    {
        $spec = OpenApiFixture::spec();
        $spec['x-pad'] = '';
        $missing = SpecIndex::MAX_DOCUMENT_BYTES - strlen(json_encode($spec, JSON_THROW_ON_ERROR));
        $spec['x-pad'] = str_repeat('a', $missing);
        $json = json_encode($spec, JSON_THROW_ON_ERROR);
        Assert::same(strlen($json), SpecIndex::MAX_DOCUMENT_BYTES);

        Assert::same(SpecIndex::fromJson($json)->get('getBlogTags')->operationId, 'getBlogTags');
    }

    public function fromFileLoadsAValidDocument(): void
    {
        $path = sys_get_temp_dir() . '/yii3-mcp-spec-' . bin2hex(random_bytes(8)) . '.json';
        file_put_contents($path, json_encode(OpenApiFixture::spec(), JSON_THROW_ON_ERROR));

        try {
            Assert::same(SpecIndex::fromFile($path)->get('getBlogTags')->operationId, 'getBlogTags');
        } finally {
            @unlink($path);
        }
    }

    public function fromFileReportsAMissingFileAsUnreadable(): void
    {
        $caught = null;

        try {
            SpecIndex::fromFile(sys_get_temp_dir() . '/yii3-mcp-spec-void-' . bin2hex(random_bytes(8)) . '.json');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::string($caught->getMessage())->contains('is not readable');
    }

    public function fromFileAtExactlyTheSizeLimitParses(): void
    {
        // a file of exactly MAX_DOCUMENT_BYTES must NOT be rejected by the
        // early filesize() check (`>`, not `>=`) — only content beyond the
        // limit is
        $path = sys_get_temp_dir() . '/yii3-mcp-spec-exact-' . bin2hex(random_bytes(8)) . '.json';
        $spec = OpenApiFixture::spec();
        $spec['x-pad'] = '';
        $missing = SpecIndex::MAX_DOCUMENT_BYTES - strlen(json_encode($spec, JSON_THROW_ON_ERROR));
        $spec['x-pad'] = str_repeat('a', $missing);
        $json = json_encode($spec, JSON_THROW_ON_ERROR);
        Assert::same(strlen($json), SpecIndex::MAX_DOCUMENT_BYTES);
        file_put_contents($path, $json);

        try {
            Assert::same(SpecIndex::fromFile($path)->get('getBlogTags')->operationId, 'getBlogTags');
        } finally {
            @unlink($path);
        }
    }

    public function fromFileRejectsAnOversizedDocumentByItsPath(): void
    {
        $path = sys_get_temp_dir() . '/yii3-mcp-spec-big-' . bin2hex(random_bytes(8)) . '.json';
        file_put_contents($path, str_repeat('a', SpecIndex::MAX_DOCUMENT_BYTES + 1));

        $caught = null;

        try {
            SpecIndex::fromFile($path);
        } catch (InvalidSpecException $caught) {
        } finally {
            @unlink($path);
        }

        Assert::notNull($caught);
        // rejected on filesize, BEFORE buffering: the message names the path
        // and the size — the generic fromJson message has neither
        Assert::string($caught->getMessage())
            ->contains($path)
            ->contains(sprintf('of %d bytes', SpecIndex::MAX_DOCUMENT_BYTES + 1));
    }

    public function operationWithoutTagsHasNoTags(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => ['/x' => ['get' => ['operationId' => 'op']]],
        ]);

        Assert::same($index->get('op')->tags, []);
    }

    public function arrayParameterWithAllowReservedIsRejected(): void
    {
        $caught = null;

        try {
            $this->operationWithParameter([
                'name' => 'q',
                'in' => 'query',
                'allowReserved' => true,
                'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::same($caught->getMessage(), 'Operation "op" parameter "q" uses unsupported allowReserved=true');
    }

    #[DataProvider('scalarDocumentProvider')]
    public function fromJsonRejectsADocumentThatIsNotAnObject(string $json): void
    {
        $caught = null;

        try {
            SpecIndex::fromJson($json);
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
        Assert::same($caught->getMessage(), 'OpenAPI document must decode to an object');
    }

    public static function scalarDocumentProvider(): iterable
    {
        yield 'number' => ['5'];
        yield 'string' => ['"openapi"'];
        yield 'null' => ['null'];
    }

    #[DataProvider('malformedParameterProvider')]
    public function aMalformedParameterFailsTheOperation(mixed $parameter): void
    {
        $index = new SpecIndex([
            'openapi' => '3.1.0',
            'paths' => ['/x' => [
                'get' => ['operationId' => 'op', 'parameters' => [$parameter]],
                'post' => ['operationId' => 'sound'],
            ]],
        ]);

        // the other operation of the same path is not affected
        Assert::same($index->get('sound')->operationId, 'sound');

        Expect::exception(InvalidSpecException::class);

        $index->get('op');
    }

    public static function malformedParameterProvider(): iterable
    {
        yield 'not an object' => ['not a parameter'];
        yield 'empty name' => [['name' => '', 'in' => 'query', 'schema' => ['type' => 'string']]];
        yield 'numeric name' => [['name' => 42, 'in' => 'query']];
        yield 'non-boolean required' => [['name' => 'q', 'in' => 'query', 'required' => 0]];
        yield 'path parameter not in the template' => [['name' => 'id', 'in' => 'path', 'required' => true]];
    }

    public function malformedTagsAndAParameterWithoutARequiredKeyIndexWithoutWarnings(): void
    {
        $index = WarningsAsErrors::around(static fn(): SpecIndex => new SpecIndex(['openapi' => '3.1.0',
            'paths' => ['/x' => ['get' => [
                'operationId' => 'op',
                'tags' => 'not-a-list',
                'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]],
            ]]],
        ]));

        $operation = WarningsAsErrors::around(static fn() => $index->get('op'));

        Assert::same($operation->tags, []);
        Assert::false($operation->parameters[0]['required']);
    }

    public function aReferenceCycleWithoutASchemaFailsTheOperation(): void
    {
        $caught = null;

        try {
            (new SpecIndex(['openapi' => '3.1.0',
                'paths' => [
                    '/x' => ['get' => [
                        'operationId' => 'op',
                        'parameters' => [['name' => 'p', 'in' => 'query', 'schema' => ['$ref' => '#/components/schemas/A']]],
                    ]],
                ],
                'components' => ['schemas' => [
                    'A' => ['$ref' => '#/components/schemas/B'],
                    'B' => ['$ref' => '#/components/schemas/A'],
                ]],
            ]))->get('op');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
    }

    public function aRecursiveSchemaStaysAReferenceWithItsDefinition(): void
    {
        $schema = (new SpecIndex([
            'openapi' => '3.1.0',
            'paths' => [
                '/x' => ['post' => [
                    'operationId' => 'op',
                    'requestBody' => [
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Node']]],
                    ],
                    'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Node']]]]],
                ]],
            ],
            'components' => ['schemas' => ['Node' => [
                'type' => 'object',
                'properties' => ['child' => ['$ref' => '#/components/schemas/Node']],
            ]]],
        ]))->get('op');

        foreach ([$schema->requestBodySchema, $schema->outputSchema] as $tool) {
            $name = array_key_first($tool['$defs'] ?? []);
            $ref = $tool['$defs'][$name]['properties']['child']['$ref'] ?? null;

            Assert::same($ref, '#/$defs/' . $name);
        }
    }

    public function whatTheDocumentSaysAboutServersSecurityAndWebhooksIsIgnored(): void
    {
        $servers = [['url' => '{undeclared}://x?y#z']];
        $index = new SpecIndex([
            'openapi' => '3.1.0',
            'servers' => $servers,
            'security' => [['nowhere' => []]],
            'webhooks' => ['w' => 'broken'],
            'paths' => ['/x' => [
                'servers' => $servers,
                'get' => ['operationId' => 'op', 'servers' => $servers, 'security' => [['nowhere' => []]]],
            ]],
            'components' => ['securitySchemes' => ['bad' => ['type' => 'weird']]],
        ]);

        Assert::same($index->get('op')->path, '/x');
    }

    public function anUnsupportedOperationDoesNotAffectTheOthers(): void
    {
        $index = new SpecIndex([
            'openapi' => '3.1.0',
            'paths' => [
                '/broken' => ['get' => ['operationId' => 'broken', 'requestBody' => ['$ref' => 'https://example.test/x.json']]],
                '/x' => ['get' => ['operationId' => 'op'], 'post' => 'not-an-operation'],
            ],
        ]);

        Assert::same($index->get('op')->operationId, 'op');

        Expect::exception(InvalidSpecException::class);

        $index->get('broken');
    }

    public function selectCompilesExactlyTheRequestedOperationsInOrder(): void
    {
        $index = new SpecIndex(OpenApiFixture::spec());

        Assert::same(array_keys($index->select(['getCreators', 'getBlogTags', 'getCreators'])), ['getCreators', 'getBlogTags']);
        Assert::same($index->select([]), []);
    }

    #[DataProvider('unsupportedVersionProvider')]
    public function otherVersionsAreNotBridged(array $version): void
    {
        $index = new SpecIndex($version + ['paths' => ['/x' => ['get' => ['operationId' => 'op']]]]);

        Expect::exception(InvalidSpecException::class);

        $index->get('op');
    }

    public static function unsupportedVersionProvider(): iterable
    {
        yield 'missing' => [[]];
        yield 'swagger 2' => [['swagger' => '2.0']];
        yield '3.3' => [['openapi' => '3.3.0']];
        yield '3.2 without a patch' => [['openapi' => '3.2']];
    }

    public function openApi32MethodsAreBridged(): void
    {
        $servers = ['not' => 'a list'];
        $operation = static fn(string $id): array => ['operationId' => $id, 'servers' => $servers, 'security' => [['nowhere' => []]]];
        $index = new SpecIndex(['openapi' => '3.2.0', 'paths' => ['/x' => [
            'get' => $operation('list'),
            'query' => $operation('search') + ['requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
            'additionalOperations' => ['BROKEN' => 'not-an-operation', 'COPY' => $operation('copy'), 'purge' => $operation('purge')],
        ]]]);
        $selected = $index->select(['list', 'search', 'copy', 'purge']);

        Assert::same(array_map(static fn(Operation $operation): string => $operation->method, $selected), ['list' => 'GET', 'search' => 'QUERY', 'copy' => 'COPY', 'purge' => 'purge']);
        Assert::same($selected['search']->requestBodySchema, ['type' => 'object']);
        Assert::true($selected['search']->requestBodyRequired);
    }

    /** Before 3.2 both are unknown fields, whatever they hold. */
    #[DataProvider('olderVersionProvider')]
    public function openApi32FieldsAreNotOperationsBeforeIt(string $version): void
    {
        $index = new SpecIndex(['openapi' => $version, 'paths' => ['/x' => [
            'get' => ['operationId' => 'list'],
            'query' => ['operationId' => 'search'],
            'additionalOperations' => ['COPY' => ['operationId' => 'copy']],
        ]]]);

        Assert::same($index->get('list')->method, 'GET');

        Expect::exception(UnknownOperationException::class)->withMessageContaining('known operations: list');

        $index->select(['search', 'copy']);
    }

    public static function olderVersionProvider(): iterable
    {
        yield '3.0' => ['3.0.3'];
        yield '3.1' => ['3.1.0'];
    }

    public function aDuplicateIdAcrossOpenApi32MethodsIsRefused(): void
    {
        Expect::exception(InvalidSpecException::class)
            ->withMessageContaining('Duplicate operationId "op" for QUERY /x and COPY /x');

        new SpecIndex(['openapi' => '3.2.0', 'paths' => ['/x' => [
            'query' => ['operationId' => 'op'],
            'additionalOperations' => ['COPY' => ['operationId' => 'op']],
        ]]]);
    }

    /** `get` under `additionalOperations` would be a second, differently spelled GET. */
    public function anAdditionalOperationCannotRespellAMethodWithAField(): void
    {
        $index = new SpecIndex(['openapi' => '3.2.0', 'paths' => ['/x' => ['additionalOperations' => ['get' => ['operationId' => 'op']]]]]);

        Expect::exception(InvalidSpecException::class)->withMessageContaining('must not declare "get"');

        $index->get('op');
    }

    public function anOperationWithoutAnIdDoesNotHideTheNextOnes(): void
    {
        $index = new SpecIndex(['openapi' => '3.2.0', 'paths' => ['/x' => [
            'get' => ['summary' => 'no id'],
            'post' => ['operationId' => ''],
            'query' => ['operationId' => 'search'],
        ]]]);

        Assert::same($index->get('search')->method, 'QUERY');
    }

    public function aQuerystringParameterIsRefusedForItsOperationOnly(): void
    {
        $index = new SpecIndex(['openapi' => '3.2.0', 'paths' => ['/x' => [
            'get' => ['operationId' => 'whole', 'parameters' => [
                ['name' => 'filter', 'in' => 'querystring', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            ]],
            'post' => ['operationId' => 'plain'],
        ]]]);

        Assert::same($index->get('plain')->operationId, 'plain');

        Expect::exception(InvalidSpecException::class)
            ->withMessageContaining('Operation "whole" uses unsupported querystring parameter "filter"');

        $index->get('whole');
    }

    /** @param array<string, mixed> $content */
    #[DataProvider('unsendableBodyProvider')]
    public function aRequiredBodyWithoutJsonIsRefusedForItsOperationOnly(string $version, array $content, string $types): void
    {
        $index = new SpecIndex(['openapi' => $version, 'paths' => ['/x' => [
            'post' => ['operationId' => 'send', 'requestBody' => ['required' => true, 'content' => $content]],
            'put' => ['operationId' => 'optional', 'requestBody' => ['content' => $content]],
        ]]]);

        Assert::null($index->get('optional')->requestBodySchema);

        Expect::exception(InvalidSpecException::class)
            ->withMessage(sprintf('Operation "send" requires a request body of "%s", and only "application/json" is bridged; expose a custom tool', $types));

        $index->get('send');
    }

    public static function unsendableBodyProvider(): iterable
    {
        $object = ['schema' => ['type' => 'object']];
        yield 'a stream' => ['3.2.0', ['application/jsonl' => ['itemSchema' => ['type' => 'integer']]], 'application/jsonl'];
        yield 'positional parts' => ['3.2.0', ['multipart/mixed' => ['itemSchema' => ['type' => 'integer']]], 'multipart/mixed'];
        yield 'a form in 3.1' => ['3.1.0', ['multipart/form-data' => $object, 'application/x-www-form-urlencoded' => $object], 'multipart/form-data", "application/x-www-form-urlencoded'];
        yield 'a form in 3.0' => ['3.0.3', ['application/x-www-form-urlencoded' => $object], 'application/x-www-form-urlencoded'];
    }

    /** @param array<string, mixed> $json */
    #[DataProvider('jsonBodyProvider')]
    public function aRequiredJsonBodyIsBridgedBesideAStream(array $json, ?array $schema): void
    {
        $operation = (new SpecIndex(['openapi' => '3.2.0', 'components' => ['mediaTypes' => ['Note' => ['schema' => ['type' => 'object']]]], 'paths' => ['/x' => ['post' => [
            'operationId' => 'send',
            'requestBody' => ['required' => true, 'content' => ['application/jsonl' => ['itemSchema' => ['type' => 'integer']], 'application/json' => $json]],
        ]]]]))->get('send');

        Assert::same($operation->requestBodySchema, $schema);
        Assert::true($operation->requestBodyRequired);
    }

    public static function jsonBodyProvider(): iterable
    {
        yield 'a schema' => [['schema' => ['type' => 'object']], ['type' => 'object']];
        yield 'a shared media type' => [['$ref' => '#/components/mediaTypes/Note'], ['type' => 'object']];
        yield 'any JSON' => [['schema' => []], null];
        yield 'no schema' => [[], null];
    }

    public function summaryIsTheDescriptionWhenThereIsNone(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => ['operationId' => 'op', 'summary' => 'short']]]]);

        Assert::same($index->get('op')->description, 'short');
    }

    public function refToScalarLeafThrows(): void
    {
        $caught = null;

        try {
            (new SpecIndex(['openapi' => '3.1.0',
                'paths' => [
                    '/x' => ['get' => [
                        'operationId' => 'op',
                        'parameters' => [['name' => 'p', 'in' => 'query', 'schema' => ['$ref' => '#/components/schemas/Scalar']]],
                    ]],
                ],
                'components' => ['schemas' => ['Scalar' => 'just-a-string']],
            ]))->get('op');
        } catch (InvalidSpecException $caught) {
        }

        Assert::notNull($caught);
    }

    public function externalParameterRefThrowsBecauseScalarTypeCannotBeVerified(): void
    {
        $index = new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/x' => ['get' => [
                    'operationId' => 'op',
                    'parameters' => [['name' => 'p', 'in' => 'query', 'schema' => ['$ref' => 'https://example.com/schemas.json#/Thing']]],
                ]],
            ],
        ]);

        Expect::exception(InvalidSpecException::class);

        $index->get('op');
    }

    public function outputSchemaComesFromTheObjectTypedSuccessResponse(): void
    {
        $operation = (new SpecIndex(OpenApiFixture::spec()))->get('getBlogTagBySlug');

        Assert::same($operation->outputSchema, [
            'type' => 'object',
            'properties' => [
                'slug' => ['type' => 'string'],
                'title' => ['type' => 'string'],
            ],
            'required' => ['slug'],
        ]);
    }

    public function arrayResponseIsNotAdvertisedAsOutputSchema(): void
    {
        $operation = (new SpecIndex(OpenApiFixture::spec()))->get('getBlogTags');

        Assert::null($operation->outputSchema);
    }

    public function lowestConcreteTwoxxResponseWinsAndWildcardIsIgnored(): void
    {
        $operation = (new SpecIndex(OpenApiFixture::spec()))->get('createSubscriber');

        Assert::same($operation->outputSchema, [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'integer']],
            'required' => ['id'],
        ]);
    }

    public function nullableUnionObjectResponseIsAdvertisedAsOutputSchema(): void
    {
        $schema = $this->operationWithResponses([
            '200' => ['content' => ['application/json' => ['schema' => [
                'type' => ['object', 'null'],
                'properties' => ['slug' => ['type' => 'string']],
            ]]]],
        ])->outputSchema;

        Assert::same($schema, ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']]]);
    }

    public function nullFirstUnionObjectResponseIsAdvertisedAsOutputSchema(): void
    {
        $schema = $this->operationWithResponses([
            '200' => ['content' => ['application/json' => ['schema' => ['type' => ['null', 'object']]]]],
        ])->outputSchema;

        Assert::same($schema, ['type' => 'object']);
    }

    public function operationWithoutResponsesHasNoOutputSchema(): void
    {
        Assert::null($this->operationWithResponses(null)->outputSchema);
    }

    public function nonTwoxxOnlyResponsesYieldNoOutputSchema(): void
    {
        Assert::null($this->operationWithResponses([
            '404' => ['description' => 'Not found', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
        ])->outputSchema);
    }

    public function successResponseWithoutJsonContentYieldsNoOutputSchema(): void
    {
        Assert::null($this->operationWithResponses([
            '200' => ['description' => 'CSV export', 'content' => ['text/csv' => ['schema' => ['type' => 'string']]]],
        ])->outputSchema);
    }

    public function schemalessJsonSuccessResponseYieldsNoOutputSchema(): void
    {
        Assert::null($this->operationWithResponses([
            '200' => ['description' => 'Anything', 'content' => ['application/json' => []]],
        ])->outputSchema);
    }

    public function boundaryStatusCodesOutsideTwoxxAreIgnored(): void
    {
        $objectContent = ['content' => ['application/json' => ['schema' => ['type' => 'object']]]];

        Assert::null($this->operationWithResponses([
            '199' => ['description' => 'Informational'] + $objectContent,
            '300' => ['description' => 'Redirect'] + $objectContent,
        ])->outputSchema);
        Assert::same($this->operationWithResponses([
            '299' => ['description' => 'Edge of the range'] + $objectContent,
        ])->outputSchema, ['type' => 'object']);
    }

    public function outputSchemaIsCanonicalizedToTheMcpShape(): void
    {
        $schema = $this->operationWithResponses([
            '200' => ['content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'description' => 'A tag',
                'properties' => ['slug' => ['type' => 'string'], 0 => ['type' => 'integer']],
                'required' => ['slug'],
                'additionalProperties' => false,
                'xml' => ['name' => 'tag'],
                'example' => ['slug' => 'php'],
            ]]]],
        ])->outputSchema;

        Assert::same($schema, [
            'type' => 'object',
            'properties' => ['slug' => ['type' => 'string']],
            'required' => ['slug'],
            'additionalProperties' => false,
            'description' => 'A tag',
        ]);
    }

    public function objectTypedAdditionalPropertiesSchemaIsKept(): void
    {
        $schema = $this->operationWithResponses([
            '200' => ['content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'additionalProperties' => ['type' => 'string'],
            ]]]],
        ])->outputSchema;

        Assert::same($schema, [
            'type' => 'object',
            'additionalProperties' => ['type' => 'string'],
        ]);
    }

    public function emptyObjectTypedAdditionalPropertiesAreOmittedFromOutputSchema(): void
    {
        // kept as an empty array it would serialize to "additionalProperties":
        // [] and be rejected by clients (JSON Schema requires a boolean or a
        // schema object there); an empty schema object matches anything,
        // which is exactly what omitting the (optional) key also means
        $schema = $this->operationWithResponses([
            '200' => ['content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'additionalProperties' => [],
            ]]]],
        ])->outputSchema;

        Assert::same($schema, ['type' => 'object']);
    }

    public function emptyPropertiesAreOmittedFromOutputSchema(): void
    {
        // kept as an empty array it would serialize to "properties": [] and be
        // rejected as "not a record"; the key is optional, so it is dropped
        $schema = $this->operationWithResponses([
            '200' => ['content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'properties' => [],
                'required' => [],
            ]]]],
        ])->outputSchema;

        Assert::same($schema, ['type' => 'object', 'required' => []]);
    }

    public function emptyDescriptionIsOmittedFromOutputSchema(): void
    {
        $schema = $this->operationWithResponses([
            '200' => ['content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'description' => '',
            ]]]],
        ])->outputSchema;

        Assert::same($schema, ['type' => 'object']);
    }

    /**
     * @param array<string, mixed>|null $responses
     */
    private function operationWithResponses(?array $responses): \Rasuvaeff\Mcp\OpenApi\Operation
    {
        $raw = ['operationId' => 'op'];

        if ($responses !== null) {
            $raw['responses'] = $responses;
        }

        return (new SpecIndex(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => $raw]]]))->get('op');
    }

    private function indexWithRefChainOfLength(int $length): SpecIndex
    {
        $schemas = ['S' . $length => ['type' => 'string']];
        for ($i = $length - 1; $i >= 1; --$i) {
            $schemas['S' . $i] = ['$ref' => '#/components/schemas/S' . ($i + 1)];
        }

        return new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/x' => ['get' => [
                    'operationId' => 'op',
                    'parameters' => [['name' => 'p', 'in' => 'query', 'schema' => ['$ref' => '#/components/schemas/S1']]],
                ]],
            ],
            'components' => ['schemas' => $schemas],
        ]);
    }

    /**
     * @param array<string, mixed> $parameter
     */
    private function operationWithParameter(array $parameter): \Rasuvaeff\Mcp\OpenApi\Operation
    {
        $path = '/x';

        if ($parameter['in'] === 'path') {
            $path .= '/{' . $parameter['name'] . '}';
            $parameter['required'] = true;
        }

        return (new SpecIndex(['openapi' => '3.1.0',
            'paths' => [$path => ['get' => [
                'operationId' => 'op',
                'parameters' => [$parameter],
            ]]],
        ]))->get('op');
    }

    private function indexWithSchemaOfDepth(int $depth): SpecIndex
    {
        $schema = ['type' => 'string'];
        for ($i = 0; $i < $depth; ++$i) {
            $schema = ['type' => 'string', 'allOf' => [$schema]];
        }

        return new SpecIndex(['openapi' => '3.1.0',
            'paths' => [
                '/x' => ['get' => [
                    'operationId' => 'op',
                    'parameters' => [['name' => 'p', 'in' => 'query', 'schema' => $schema]],
                ]],
            ],
        ]);
    }
}
