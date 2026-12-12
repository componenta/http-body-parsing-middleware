<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Tests;

use Componenta\Config\Config;
use Componenta\Config\ConfigKey;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\Http\Middleware\BodyParsingConfigProvider;
use Componenta\Http\Middleware\BodyParsingMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class BodyParsingConfigProviderTest extends TestCase
{
    public function testProviderRegistersFunctionalMiddlewareWithPsrFactories(): void
    {
        $config = (new BodyParsingConfigProvider())();
        $factory = new Psr17Factory();
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn($factory);
        $factoryValue = new ContainerValue($container, new Config([], new Environment([])));
        $middleware = $config[ConfigKey::DEPENDENCIES][ConfigKey::FACTORIES][BodyParsingMiddleware::class]($factoryValue);
        self::assertInstanceOf(BodyParsingMiddleware::class, $middleware);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \LogicException('Malformed input must not reach the handler.');
            }
        };
        $request = $factory->createServerRequest('POST', '/')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream('{'));
        self::assertSame(400, $middleware->process($request, $handler)->getStatusCode());
    }

    public function testProviderReportsAnIncompatibleFactory(): void
    {
        $config = (new BodyParsingConfigProvider())();
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn(new \stdClass());

        $this->expectException(InvalidContainerValueException::class);
        $this->expectExceptionMessage('Psr\\Http\\Message\\StreamFactoryInterface');
        $factoryValue = new ContainerValue($container, new Config([], new Environment([])));
        $config[ConfigKey::DEPENDENCIES][ConfigKey::FACTORIES][BodyParsingMiddleware::class]($factoryValue);
    }
}
