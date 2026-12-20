<?php

declare(strict_types=1);

error_reporting(E_ALL);

require dirname(__DIR__) . '/vendor/autoload.php';

// Yii2 is a development dependency, used to test the Yii2 adapter against the real framework.
defined('YII_DEBUG') || define('YII_DEBUG', true);
defined('YII_ENV') || define('YII_ENV', 'test');
// Keep PHPUnit in charge of error handling: Yii must not install its own handler.
defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);

$yii = dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';
if (is_file($yii)) {
    require_once $yii;
}
