<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Tests;

use Componenta\Http\Middleware\Body\MultipartParser;
use Componenta\Http\Middleware\BodyParsingException;
use Componenta\Http\Middleware\BodyParsingLimits;
use Componenta\Http\Middleware\BodyParsingMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class BodyParsingContractTest extends TestCase
{
    public static function jsonKinds(): iterable
    {
        yield ['{}', [], 'object'];
        yield ['[]', [], 'array'];
        yield ['{"__scalar":42}', ['__scalar' => 42], 'object'];
        yield ['42', ['__scalar' => 42], 'scalar'];
        yield ['null', ['__scalar' => null], 'scalar'];
        yield ['"hello"', ['__scalar' => 'hello'], 'scalar'];
        yield ['true', ['__scalar' => true], 'scalar'];
        yield ['9223372036854775808', ['__scalar' => '9223372036854775808'], 'scalar'];
    }

    #[DataProvider('jsonKinds')]
    public function testJsonRootSemanticsAndIntegerPrecision(string $body, array $expected, string $kind): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $middleware = new BodyParsingMiddleware($factory, $factory, responseFactory: $factory);
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'APPLICATION/JSON ; Charset = UTF-8')
            ->withBody($factory->createStream($body));
        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame($expected, $handler->request?->getParsedBody());
        self::assertSame($kind, $handler->request?->getAttribute(BodyParsingMiddleware::ATTR_JSON_KIND));
    }

    public function testAlreadyParsedAndUnsupportedBodiesAreUntouched(): void
    {
        $factory = new Psr17Factory();
        $middleware = new BodyParsingMiddleware($factory, $factory, responseFactory: $factory);
        $base = $factory->createServerRequest('POST', '/')->withBody($factory->createStream('{'));
        foreach ([
            $base,
            $base->withHeader('Content-Type', 'text/plain'),
            $base->withHeader('Content-Type', 'application/json')->withParsedBody(['already' => true]),
            $base->withHeader('Content-Type', 'application/json')->withMethod('GET'),
            $base->withHeader('Content-Type', 'application/json')->withMethod('HEAD'),
            $base->withHeader('Content-Type', 'application/json')->withMethod('OPTIONS'),
            $base->withHeader('Content-Type', 'application/json')->withMethod('TRACE'),
        ] as $request) {
            $handler = $this->handler();
            self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
            self::assertSame($request, $handler->request);
        }
    }

    public function testEmptySeekableStructuredBodyPreservesTheRequestAndItsStream(): void
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', " \tAPPLICATION/JSON\t ")
            ->withBody($factory->createStream());
        $handler = $this->handler();
        $middleware = new BodyParsingMiddleware($factory, $factory, responseFactory: $factory);

        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame($request, $handler->request);
        self::assertNull($handler->request->getParsedBody());
        self::assertSame(0, $request->getBody()->tell());
    }

    public function testKnownOversizedBodyIsRejectedBeforeReadingOrMovingIt(): void
    {
        $factory = new Psr17Factory();
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(65);
        $stream->expects(self::never())->method('read');
        $stream->expects(self::never())->method('rewind');
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json')->withBody($stream);
        $handler = $this->handler();
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: new BodyParsingLimits(maxBodyBytes: 64), responseFactory: $factory);

        self::assertSame(413, $middleware->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
    }

    public function testJsonRemainsCompleteWhenAnUnknownSizeStreamReturnsShortChunks(): void
    {
        $factory = new Psr17Factory();
        $json = '{"label":"' . str_repeat('a', 8192) . '"}';
        $cursor = 0;
        $emptyReads = 0;
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('getSize')->willReturn(null);
        $stream->method('isSeekable')->willReturn(false);
        $stream->method('read')->willReturnCallback(static function (int $length) use (&$cursor, &$emptyReads, $json): string {
            self::assertGreaterThan(0, $length);
            self::assertLessThanOrEqual(8192, $length);
            self::assertLessThanOrEqual(strlen($json) - $cursor + 1, $length);
            $chunk = substr($json, $cursor, min($length, 1024));
            $cursor += strlen($chunk);
            if ($chunk === '') {
                self::assertSame(1, ++$emptyReads, 'The completed body must not be read again.');
            }
            return $chunk;
        });
        $stream->method('eof')->willReturnCallback(static function () use (&$cursor, $json): bool {
            return $cursor === strlen($json);
        });
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'APPLICATION/JSON')->withBody($stream);
        $handler = $this->handler();
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: new BodyParsingLimits(maxBodyBytes: strlen($json)), responseFactory: $factory);

        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertNotNull($handler->request);
        self::assertSame(['label' => str_repeat('a', 8192)], $handler->request->getParsedBody());
        self::assertSame($json, $handler->request->getBody()->getContents());
    }

    public function testLaterNestedMultipartFieldsReplaceAnEarlierScalarField(): void
    {
        $factory = new Psr17Factory();
        $body = "--b\r\nContent-Disposition: form-data; name=profile\r\n\r\nold\r\n"
            . "--b\r\nContent-Disposition: form-data; name=\"profile[name]\"\r\n\r\nnew\r\n--b--\r\n";
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'multipart/form-data; boundary=b')
            ->withBody($factory->createStream($body));
        $handler = $this->handler();
        $middleware = new BodyParsingMiddleware($factory, $factory, responseFactory: $factory);

        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame(['profile' => ['name' => 'new']], $handler->request?->getParsedBody());
    }

    public function testJsonNestingLimitUsesSameStatusAsOtherBodyLimits(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: new BodyParsingLimits(maxNestingDepth: 2), responseFactory: $factory);
        $base = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json');
        $tooDeep = $base->withBody($factory->createStream('{"a":{"b":1}}'));
        $response = $middleware->process($tooDeep, $handler);
        self::assertSame(413, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertNull($handler->request);

        $malformed = $base->withBody($factory->createStream('{'));
        self::assertSame(400, $middleware->process($malformed, $handler)->getStatusCode());
        self::assertNull($handler->request);

        $valid = $base->withBody($factory->createStream('{"a":1}'));
        self::assertSame(204, $middleware->process($valid, $handler)->getStatusCode());
        self::assertSame(['a' => 1], $handler->request?->getParsedBody());
    }

    public function testJsonDepthExceptionPreservesOriginalCauseWithoutResponseFactory(): void
    {
        $factory = new Psr17Factory();
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: new BodyParsingLimits(maxNestingDepth: 2));
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream('{"a":{"b":1}}'));
        try {
            $middleware->process($request, $this->handler());
            self::fail('Exceeded JSON nesting limit was accepted.');
        } catch (BodyParsingException $exception) {
            self::assertSame(413, $exception->status);
            self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
            self::assertSame(JSON_ERROR_DEPTH, $exception->getPrevious()->getCode());
        }
    }

    public function testMalformedJsonIsTypedExceptionWithoutResponseFactory(): void
    {
        $factory = new Psr17Factory();
        $middleware = new BodyParsingMiddleware($factory, $factory);
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream('{'));
        try {
            $middleware->process($request, $this->handler());
            self::fail('Malformed JSON was accepted.');
        } catch (BodyParsingException $exception) {
            self::assertSame(400, $exception->status);
            self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
        }
    }

    public function testSeekablePositionIsRestoredAndExactBodyLimitIsAccepted(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: new BodyParsingLimits(maxBodyBytes: 7), responseFactory: $factory);
        $stream = $factory->createStream('{"a":1}');
        $stream->seek(3);
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json')->withBody($stream);
        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame(['a' => 1], $handler->request?->getParsedBody());
        self::assertSame(3, $stream->tell());
    }

    public static function seekableBodyTypes(): iterable
    {
        yield ['application/json'];
        yield ['multipart/form-data; boundary=b'];
    }

    #[DataProvider('seekableBodyTypes')]
    public function testBorrowedBodyRestorePreservesTheReadFailure(string $contentType): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $source = $this->createMock(StreamInterface::class);
        $failure = new \RuntimeException('Read failed.');
        $source->method('isSeekable')->willReturn(true);
        $source->method('tell')->willReturn(3);
        $source->expects(self::once())->method('rewind');
        $source->expects(self::once())->method('read')->willThrowException($failure);
        $source->expects(self::once())->method('seek')->with(3)
            ->willThrowException(new \RuntimeException('Restore failed.'));
        $source->expects(self::never())->method('close');
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', $contentType)->withBody($source);

        try {
            (new BodyParsingMiddleware($factory, $factory, responseFactory: $factory))->process($request, $handler);
            self::fail('A failed read reached the handler.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
            self::assertNull($handler->request);
        }
    }

    #[DataProvider('seekableBodyTypes')]
    public function testBorrowedBodyRestoreIsAttemptedAfterFailedRewind(string $contentType): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $source = $this->createMock(StreamInterface::class);
        $failure = new \RuntimeException('Rewind failed.');
        $source->method('isSeekable')->willReturn(true);
        $source->method('tell')->willReturn(3);
        $source->expects(self::once())->method('rewind')->willThrowException($failure);
        $source->expects(self::once())->method('seek')->with(3);
        $source->expects(self::never())->method('read');
        $source->expects(self::never())->method('close');
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', $contentType)->withBody($source);

        try {
            (new BodyParsingMiddleware($factory, $factory, responseFactory: $factory))->process($request, $handler);
            self::fail('A failed rewind reached the handler.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
            self::assertNull($handler->request);
        }
    }

    public function testRejectedNonSeekableJsonDoesNotAllocateAReplayStream(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $source = $this->createMock(StreamInterface::class);
        $source->method('isSeekable')->willReturn(false);
        $source->method('eof')->willReturn(true);
        $source->method('read')->willReturnOnConsecutiveCalls('{', '');
        $source->expects(self::never())->method('close');
        $streams = $this->createMock(StreamFactoryInterface::class);
        $streams->expects(self::never())->method('createStream');
        $middleware = new BodyParsingMiddleware($streams, $factory, responseFactory: $factory);
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json')->withBody($source);

        self::assertSame(400, $middleware->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
    }

    public function testIncompleteNonSeekableMultipartClosesTheReplayButNotTheRequestStream(): void
    {
        $factory = new Psr17Factory();
        $source = $this->createMock(StreamInterface::class);
        $source->method('isSeekable')->willReturn(false);
        $source->method('eof')->willReturn(true);
        $source->method('read')->willReturnOnConsecutiveCalls("--b\r\nContent-Disposition: form-data; name=x\r\n\r\npartial", '');
        $source->expects(self::never())->method('close');
        $replay = null;
        $streams = $this->createStub(StreamFactoryInterface::class);
        $streams->method('createStreamFromResource')->willReturnCallback(
            static function ($resource) use ($factory, &$replay): StreamInterface {
                return $replay = $factory->createStreamFromResource($resource);
            },
        );
        $middleware = new BodyParsingMiddleware($streams, $factory, responseFactory: $factory);
        $request = $factory->createServerRequest('POST', '/form')
            ->withHeader('Content-Type', 'multipart/form-data; boundary=b')
            ->withBody($source);
        $handler = $this->handler();

        self::assertSame(400, $middleware->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
        self::assertInstanceOf(StreamInterface::class, $replay);
        self::assertFalse($replay->isReadable());
    }

    public function testFailedReplayAttachmentClosesTheOwnedStream(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $failure = new \RuntimeException('Attaching the replay stream failed.');
        $source = $this->createStub(StreamInterface::class);
        $source->method('isSeekable')->willReturn(false);
        $source->method('eof')->willReturn(true);
        $source->method('read')->willReturnOnConsecutiveCalls('name=Alice', '');
        $replay = $this->createMock(StreamInterface::class);
        $replay->expects(self::once())->method('close')->willThrowException(new \RuntimeException('Closing the replay failed.'));
        $streams = $this->createMock(StreamFactoryInterface::class);
        $streams->expects(self::once())->method('createStream')->with('name=Alice')->willReturn($replay);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getMethod')->willReturn('POST');
        $request->method('hasHeader')->willReturn(true);
        $request->method('getHeader')->willReturn(['application/x-www-form-urlencoded']);
        $request->method('getBody')->willReturn($source);
        $request->expects(self::once())->method('withParsedBody')->with(['name' => 'Alice'])->willReturnSelf();
        $request->expects(self::once())->method('withBody')->with($replay)->willThrowException($failure);

        try {
            (new BodyParsingMiddleware($streams, $factory, responseFactory: $factory))->process($request, $handler);
            self::fail('A failed attachment reached the handler.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
            self::assertNull($handler->request);
        }
    }

    public function testRestoreFailureAfterReadingPreventsDownstreamUse(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $failure = new \RuntimeException('Restore failed.');
        $source = $this->createMock(StreamInterface::class);
        $source->method('isSeekable')->willReturn(true);
        $source->method('tell')->willReturn(3);
        $source->method('eof')->willReturn(true);
        $source->method('read')->willReturnOnConsecutiveCalls('{"name":"Alice"}', '');
        $source->expects(self::once())->method('seek')->with(3)->willThrowException($failure);
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json')->withBody($source);

        try {
            (new BodyParsingMiddleware($factory, $factory, responseFactory: $factory))->process($request, $handler);
            self::fail('A failed restore reached the handler.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
            self::assertNull($handler->request);
        }
    }

    public function testFormLimitCountsNonEmptyFields(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $request = $factory->createServerRequest('POST', '/')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($factory->createStream('&&name=Alice&&'));
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: new BodyParsingLimits(maxParts: 1), responseFactory: $factory);

        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame(['name' => 'Alice'], $handler->request?->getParsedBody());
    }

    public function testContentTypeLimitIncludesTheExactHeaderAndRejectsAnAdditionalParameter(): void
    {
        $factory = new Psr17Factory();
        $mediaType = 'application/json';
        $limits = new BodyParsingLimits(maxHeaderBytes: 16);
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: $limits, responseFactory: $factory);
        $request = $factory->createServerRequest('POST', '/')->withBody($factory->createStream('{"item":1}'));

        $accepted = $this->handler();
        self::assertSame(204, $middleware->process($request->withHeader('Content-Type', $mediaType), $accepted)->getStatusCode());
        self::assertSame(['item' => 1], $accepted->request?->getParsedBody());

        $rejected = $this->handler();
        $response = $middleware->process($request->withHeader('Content-Type', $mediaType . '; charset=utf-8'), $rejected);
        self::assertSame(413, $response->getStatusCode());
        self::assertNull($rejected->request);
    }

    public function testFormAcceptsExactFieldCountAndDepthWithDecodedNames(): void
    {
        $factory = new Psr17Factory();
        $limits = new BodyParsingLimits(maxParts: 2, maxNestingDepth: 2);
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: $limits, responseFactory: $factory);
        $request = $factory->createServerRequest('POST', '/')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($factory->createStream('account%5Baddress%5D%5Bcity%5D=Paris&role=reader'));
        $handler = $this->handler();

        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame(['account' => ['address' => ['city' => 'Paris']], 'role' => 'reader'], $handler->request?->getParsedBody());
    }

    /** @return iterable<string, array{string, string}> */
    public static function incompleteMultipartParameters(): iterable
    {
        yield 'boundary missing' => ['multipart/form-data', 'form-data; name=title'];
        yield 'no field name' => ['multipart/form-data; boundary=b', 'form-data; filename=a.txt'];
        yield 'empty unquoted name' => ['multipart/form-data; boundary=b', 'form-data; name=; filename=a.txt'];
    }

    #[DataProvider('incompleteMultipartParameters')]
    public function testIncompleteMultipartParametersDoNotProduceAPartialRequest(string $type, string $disposition): void
    {
        $factory = new Psr17Factory();
        $middleware = new BodyParsingMiddleware($factory, $factory, responseFactory: $factory);
        $body = "--b\r\nContent-Disposition: form-data; name=first\r\n\r\none\r\n"
            . "--b\r\nContent-Disposition: $disposition\r\n\r\ntwo\r\n--b--\r\n";
        $request = $factory->createServerRequest('POST', '/form')
            ->withHeader('Content-Type', $type)
            ->withBody($factory->createStream($body));
        $handler = $this->handler();

        self::assertSame(400, $middleware->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
    }

    public function testMultipartCreatesDistinctRowsForEachAppendedFieldGroup(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $limits = new BodyParsingLimits(maxParts: 3, maxNestingDepth: 2);
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: $limits, responseFactory: $factory);
        $body = "--edge\r\nContent-Disposition: form-data; name=\" items[][code]\"\r\n\r\nbook\r\n"
            . "--edge\r\nContent-Disposition: form-data; name=\"items[][code]\"\r\n\r\npen\r\n"
            . "--edge\r\nContent-Disposition: form-data; name=\"customer.name\"\r\n\r\nAda\r\n--edge--\r\n";
        $request = $factory->createServerRequest('POST', '/')
            ->withHeader('Content-Type', 'multipart/form-data; boundary=edge')
            ->withBody($factory->createStream($body));

        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame([
            'items' => [['code' => 'book'], ['code' => 'pen']],
            'customer_name' => 'Ada',
        ], $handler->request?->getParsedBody());
    }

    /** @return iterable<string, array{string, string}> */
    public static function incompatibleUploadNames(): iterable
    {
        yield 'file then child' => ['photo', 'photo[detail]'];
        yield 'child then file' => ['photo[detail]', 'photo'];
        yield 'nested list then file' => ['photo[0][detail]', 'photo'];
        yield 'unclosed field index' => ['photo', 'other[detail'];
    }

    #[DataProvider('incompatibleUploadNames')]
    public function testIncompatibleUploadFieldsRejectTheWholeRequest(string $first, string $second): void
    {
        $factory = new Psr17Factory();
        $middleware = new BodyParsingMiddleware($factory, $factory, responseFactory: $factory);
        $body = "--b\r\nContent-Disposition: form-data; name=\"$first\"; filename=a.txt\r\n\r\na\r\n"
            . "--b\r\nContent-Disposition: form-data; name=\"$second\"; filename=b.txt\r\n\r\nb\r\n--b--\r\n";
        $request = $factory->createServerRequest('POST', '/upload')
            ->withHeader('Content-Type', 'multipart/form-data; boundary=b')
            ->withBody($factory->createStream($body));
        $handler = $this->handler();

        self::assertSame(400, $middleware->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
    }

    public function testMultipartFieldNestingUsesTheStricterParserLimit(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $parser = new MultipartParser(new BodyParsingLimits(maxNestingDepth: 1));
        $middleware = new BodyParsingMiddleware($factory, $factory, $parser, responseFactory: $factory);
        $body = "--b\r\nContent-Disposition: form-data; name=\"profile[address][city]\"\r\n\r\nParis\r\n--b--\r\n";
        $request = $factory->createServerRequest('POST', '/')
            ->withHeader('Content-Type', 'multipart/form-data; boundary=b')
            ->withBody($factory->createStream($body));

        self::assertSame(413, $middleware->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function stalledBodies(): iterable
    {
        yield 'non-seekable JSON' => ['application/json', false];
        yield 'multipart replay' => ['multipart/form-data; boundary=b', false];
        yield 'seekable multipart' => ['multipart/form-data; boundary=b', true];
    }

    #[DataProvider('stalledBodies')]
    public function testReadWithoutProgressBeforeEofIsRejected(string $type, bool $seekable): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $source = $this->createStub(StreamInterface::class);
        $source->method('isSeekable')->willReturn($seekable);
        $source->method('getSize')->willReturn(null);
        $source->method('eof')->willReturn(false);
        $source->method('read')->willReturn('');
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', $type)->withBody($source);
        self::assertSame(400, (new BodyParsingMiddleware($factory, $factory, responseFactory: $factory))->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
    }

    public function testUnknownSizeBodyLimitIsEnforcedDuringReads(): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $source = $this->createStub(StreamInterface::class);
        $source->method('isSeekable')->willReturn(false);
        $source->method('getSize')->willReturn(null);
        $source->method('eof')->willReturn(false);
        $source->method('read')->willReturn('1234');
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json')->withBody($source);
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: new BodyParsingLimits(maxBodyBytes: 3), responseFactory: $factory);
        self::assertSame(413, $middleware->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
    }

    public static function badForms(): iterable
    {
        yield ['a%00b=x', 400];
        yield ['a[b][c]=x', 413];
        yield ['a=1&b=2&c=3', 413];
    }

    #[DataProvider('badForms')]
    public function testFormPolicyIsEnforcedBeforePhpParsing(string $body, int $status): void
    {
        $factory = new Psr17Factory();
        $handler = $this->handler();
        $middleware = new BodyParsingMiddleware($factory, $factory, limits: new BodyParsingLimits(maxParts: 2, maxNestingDepth: 1), responseFactory: $factory);
        $request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/x-www-form-urlencoded')->withBody($factory->createStream($body));
        self::assertSame($status, $middleware->process($request, $handler)->getStatusCode());
        self::assertNull($handler->request);
    }

    public static function invalidLimits(): iterable
    {
        foreach ([
            ['maxBodyBytes' => 0], ['maxBodyBytes' => PHP_INT_MAX], ['maxPartBytes' => 0], ['maxParts' => 0],
            ['maxHeaderBytes' => 0], ['maxNestingDepth' => 0], ['maxNestingDepth' => 513],
            ['maxPartBytes' => PHP_INT_MAX - 3], ['maxHeaderBytes' => PHP_INT_MAX - 3], ['maxParts' => PHP_INT_MAX],
        ] as $args) {
            yield [$args];
        }
    }

    #[DataProvider('invalidLimits')]
    public function testInvalidLimitsAreConfigurationErrors(array $args): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BodyParsingLimits(...$args);
    }

    public function testDefaultLimitsAreTheDocumentedBudgets(): void
    {
        $limits = new BodyParsingLimits();

        self::assertSame(8 * 1024 * 1024, $limits->maxBodyBytes);
        self::assertSame(8 * 1024 * 1024, $limits->maxPartBytes);
        self::assertSame(1000, $limits->maxParts);
        self::assertSame(16 * 1024, $limits->maxHeaderBytes);
        self::assertSame(64, $limits->maxNestingDepth);
    }

    public function testInclusiveLimitBoundariesAreAccepted(): void
    {
        $smallest = new BodyParsingLimits(1, 1, 1, 1, 1);
        self::assertSame(1, $smallest->maxNestingDepth);

        $largest = new BodyParsingLimits(PHP_INT_MAX - 1, PHP_INT_MAX - 4, PHP_INT_MAX - 1, PHP_INT_MAX - 4, 512);
        self::assertSame(PHP_INT_MAX - 1, $largest->maxBodyBytes);
        self::assertSame(PHP_INT_MAX - 4, $largest->maxPartBytes);
        self::assertSame(PHP_INT_MAX - 1, $largest->maxParts);
        self::assertSame(PHP_INT_MAX - 4, $largest->maxHeaderBytes);
        self::assertSame(512, $largest->maxNestingDepth);
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public ?ServerRequestInterface $request = null;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;
                return (new Psr17Factory())->createResponse(204);
            }
        };
    }
}
