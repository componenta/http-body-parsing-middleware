<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware;

use Componenta\Config\ContainerValue;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;

class BodyParsingConfigProvider extends \Componenta\Config\ConfigProvider
{
    protected function getFactories(): array
    {
        return [
            BodyParsingMiddleware::class => static function (ContainerValue $container): BodyParsingMiddleware {
                return new BodyParsingMiddleware(
                    $container->service(StreamFactoryInterface::class),
                    $container->service(UploadedFileFactoryInterface::class),
                    responseFactory: $container->service(ResponseFactoryInterface::class),
                );
            },
        ];
    }
}
