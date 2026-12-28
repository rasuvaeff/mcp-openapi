<?php

declare(strict_types=1);

namespace Rasuvaeff\Mcp\OpenApi\Tests;

use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Rasuvaeff\Mcp\OpenApi\Exception\OperationFailedException;
use Rasuvaeff\Mcp\OpenApi\OperationResponseDecoder;
use Rasuvaeff\Mcp\OpenApi\Tests\Support\EndlessStream;
use Rasuvaeff\Mcp\OpenApi\Tests\Support\StalledStream;
use Rasuvaeff\Mcp\OpenApi\Tests\Support\StubStream;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(OperationResponseDecoder::class)]
final class OperationResponseDecoderTest
{
    #[DataProvider('invalidLimitProvider')]
    public function aLimitBelowOneByteIsRejected(int $limit): void
    {
        $caught = null;

        try {
            new OperationResponseDecoder(maxResponseBytes: $limit);
        } catch (InvalidArgumentException $caught) {
        }

        Assert::notNull($caught);
        Assert::same($caught->getMessage(), sprintf('Max response bytes must be at least 1, %d given', $limit));
    }

    public static function invalidLimitProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-5];
    }

    public function aLimitOfExactlyOneByteIsAccepted(): void
    {
        $decoder = new OperationResponseDecoder(maxResponseBytes: 1);

        Assert::same($decoder->decode($this->response('7'), 'tool'), 7);
    }

    public function aSizelessBodyLargerThanOneReadChunkIsAccumulatedInOrder(): void
    {
        $payload = ['items' => range(1, 6_000)];
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        Assert::true(strlen($json) > 16_384);

        $decoded = (new OperationResponseDecoder())->decode($this->response($json), 'tool');

        Assert::same($decoded, $payload);
    }

    public function aSizelessBodyOverTheCapIsRefusedWithoutBeingReadToTheEnd(): void
    {
        $stream = new StubStream(content: str_repeat('a', 20_000));
        $decoder = new OperationResponseDecoder(maxResponseBytes: 100);

        $caught = null;

        try {
            $decoder->decode(new Response(200, [], $stream), 'lookup');
        } catch (OperationFailedException $caught) {
        }

        Assert::notNull($caught);
        Assert::same($caught->getMessage(), 'Tool "lookup" response exceeds the 100-byte limit; refusing to buffer it');
        // the read was abandoned at the cap, not carried on to the end
        Assert::true($stream->tell() < 20_000);
    }

    public function theReadStopsWithinOneEightKilobyteChunkOfTheCap(): void
    {
        $stream = new EndlessStream();
        $decoder = new OperationResponseDecoder(maxResponseBytes: 16_384);

        $caught = null;

        try {
            $decoder->decode(new Response(200, [], $stream), 'lookup');
        } catch (OperationFailedException $caught) {
        }

        Assert::notNull($caught);
        // 8192-byte reads: two of them reach the cap exactly (not over it),
        // the third crosses it
        Assert::same($stream->servedBytes, 24_576);
    }

    public function aStalledBodyEndsTheReadInsteadOfPollingForever(): void
    {
        $stream = new StalledStream(chunks: ['{"partial":']);

        $decoded = (new OperationResponseDecoder())->decode(new Response(200, [], $stream), 'tool');

        // whatever arrived before the stall is what the tool result is
        Assert::same($decoded, '{"partial":');
        Assert::same($stream->polls, 2);
    }

    #[DataProvider('nonUtf8ErrorProvider')]
    public function aNonUtf8ErrorBodyIsReplacedByAPlaceholder(string $body, string $expected): void
    {
        $decoder = new OperationResponseDecoder();

        $caught = null;

        try {
            $decoder->decode(new Response(500, [], new StubStream(content: $body)), 'lookup');
        } catch (OperationFailedException $caught) {
        }

        Assert::notNull($caught);
        Assert::same($caught->getMessage(), $expected);
    }

    public static function nonUtf8ErrorProvider(): iterable
    {
        yield 'short body' => ["\xff\xfeabc", 'Tool "lookup" failed with HTTP 500: <non-UTF-8 response body, 5 bytes>'];
        yield 'body cut at the excerpt window' => [
            str_repeat("\xff", 5_000),
            'Tool "lookup" failed with HTTP 500: <non-UTF-8 response body, over 2001 bytes>',
        ];
    }

    #[DataProvider('sequenceTypeProvider')]
    public function aStreamIsTextHoweverManyItemsItHas(string $contentType): void
    {
        $decoder = new OperationResponseDecoder();

        foreach (["{\"a\":1}\n", "{\"a\":1}\n{\"a\":2}\n", ''] as $body) {
            Assert::same($decoder->decode($this->response($body, $contentType), 'tool'), $body);
        }
    }

    public static function sequenceTypeProvider(): iterable
    {
        yield 'JSON lines' => ['application/jsonl'];
        yield 'x-ndjson' => ['application/x-ndjson'];
        yield 'ndjson' => ['application/ndjson'];
        yield 'json-seq' => ['application/json-seq'];
        yield 'a structured suffix' => ['application/geo+json-seq'];
        yield 'events' => ['text/event-stream'];
        yield 'parameters and case' => ['Application/JSONL ; charset=utf-8'];
    }

    #[DataProvider('otherTypeProvider')]
    public function anyOtherTypeIsStillDecoded(string $contentType): void
    {
        Assert::same((new OperationResponseDecoder())->decode($this->response('{"a":1}', $contentType), 'tool'), ['a' => 1]);
    }

    public static function otherTypeProvider(): iterable
    {
        yield 'none' => [''];
        yield 'JSON' => ['application/json'];
        yield 'a JSON suffix' => ['application/hal+json'];
        yield 'text' => ['text/plain'];
        yield 'a stream named in a parameter' => ['application/json; profile="application/jsonl"'];
        yield 'a longer name' => ['application/jsonlines'];
    }

    private function response(string $body, string $contentType = ''): Response
    {
        return new Response(200, $contentType === '' ? [] : ['Content-Type' => $contentType], new StubStream(content: $body));
    }
}
