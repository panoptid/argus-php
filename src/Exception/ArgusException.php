<?php

declare(strict_types=1);

namespace Panoptid\Argus\Exception;

/**
 * Base class of every exception thrown by the SDK.
 *
 * The request methods of the client (evaluate*, record*, netIntel, lookup) never throw:
 * they fail open. Exceptions are raised only for invalid configuration, when the
 * configuration object is built.
 */
class ArgusException extends \RuntimeException
{
}
