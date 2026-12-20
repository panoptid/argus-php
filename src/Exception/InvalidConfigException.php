<?php

declare(strict_types=1);

namespace Panoptid\Argus\Exception;

/**
 * Thrown when the SDK configuration is invalid.
 *
 * Messages never contain the API key or the HMAC secret.
 */
class InvalidConfigException extends ArgusException
{
}
