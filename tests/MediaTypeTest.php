<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Tests;

use Componenta\Http\Middleware\BodyParsingException;
use Componenta\Http\Middleware\BodyParsingMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class MediaTypeTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function contentTypes(): iterable
    {
        yield 'vendor subtype' => ['Application/Vnd.Example+JsonDecode; charset=UTF-8', true];
        yield 'legal punctuation' => ["X-Test/!#$%&'*+-.^_\x60|~", true];
        yield 'missing separator' => ['text', false];
        yield 'empty type' => ['/plain', false];
        yield 'empty subtype' => ['text/', false];
        yield 'extra separator' => ['text/plain/extra', false];
        yield 'space before separator' => ['text /plain', false];
        yield 'space after separator' => ['text/ plain', false];
        yield 'invalid subtype' => ['text/pla(in)', false];
    }

    #[DataProvider('contentTypes')]
    public function testOnlyValidUnparsedMediaTypesReachTheHandler(string $header, bool $valid): void
    {
        $parser = new BodyParsingMiddleware(
            $this->createStub(StreamFactoryInterface::class),
            $this->createStub(UploadedFileFactoryInterface::class),
        );
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(null);
        $request->method('getMethod')->willReturn('POST');
        $request->method('hasHeader')->willReturn(true);
        $request->method('getHeader')->willReturn([$header]);
        $handler = $this->createMock(RequestHandlerInterface::class);
        if (!$valid) {
            $handler->expects(self::never())->method('handle');
            $this->expectException(BodyParsingException::class);
            $this->expectExceptionCode(400);
            $parser->process($request, $handler);
            return;
        }

        $response = $this->createStub(ResponseInterface::class);
        $handler->expects(self::once())->method('handle')->with(self::identicalTo($request))->willReturn($response);
        self::assertSame($response, $parser->process($request, $handler));
    }
}
