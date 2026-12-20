<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Yii2;

use Panoptid\Argus\Yii2\ArgusClient;

/**
 * Stands for the migration shim an application keeps at `common\components\ArgusClient`:
 * an empty subclass, so that existing configuration and call sites stay untouched.
 */
final class LegacyArgusClient extends ArgusClient
{
}
