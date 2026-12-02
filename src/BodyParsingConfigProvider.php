<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;

class BodyParsingConfigProvider extends \Componenta\Config\ConfigProvider
{
    protected function getFactories(): array
    {
        return [
            BodyParsingMiddleware::class => static function (ContainerInterface $container): BodyParsingMiddleware {
                return new BodyParsingMiddleware(
                    self::getFactory($container, StreamFactoryInterface::class),
                    self::getFactory($container, UploadedFileFactoryInterface::class),
                    responseFactory: self::getFactory($container, ResponseFactoryInterface::class),
                );
            },
        ];
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private static function getFactory(ContainerInterface $container, string $type): object
    {
        $factory = $container->get($type);
        if (!$factory instanceof $type) {
            throw new \TypeError(sprintf('Factory %s has incompatible type %s.', $type, get_debug_type($factory)));
        }
        return $factory;
    }
}
