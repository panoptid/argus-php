<?php

declare(strict_types=1);

use Panoptid\Argus\Client;
use Panoptid\Argus\Yii3\ArgusFactory;
use Psr\Container\ContainerInterface;

/**
 * DI definitions of panoptid/argus-php for yiisoft/config and yiisoft/di.
 *
 * The client is built on first use. Unless the param "strictConfig" is true, an invalid
 * configuration is logged at error level and gives a disabled client that fails open,
 * so it never turns the first OTP request into an HTTP 500.
 *
 * @var array<string, mixed> $params
 */

return [
    Client::class => static function (ContainerInterface $container) use ($params): Client {
        $argusParams = $params[ArgusFactory::PARAMS_KEY] ?? [];

        return ArgusFactory::fromContainer($container, is_array($argusParams) ? $argusParams : []);
    },
];
