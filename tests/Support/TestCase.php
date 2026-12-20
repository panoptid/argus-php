<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Support;

use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Base test case.
 *
 * Deprecations raised by the SDK itself fail the test (they are converted to
 * exceptions), which keeps the code clean on the newest PHP versions. Deprecations
 * raised inside third-party packages are ignored: they are not ours to fix and must
 * not make the suite fail on a new PHP release.
 */
abstract class TestCase extends BaseTestCase
{
    private bool $errorHandlerInstalled = false;

    protected function setUp(): void
    {
        parent::setUp();

        $vendor = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR;
        $previous = null;
        $previous = set_error_handler(
            static function (int $number, string $message, string $file = '', int $line = 0) use (&$previous, $vendor) {
                $deprecation = $number === E_DEPRECATED || $number === E_USER_DEPRECATED;
                if ($deprecation && strncmp($file, $vendor, strlen($vendor)) === 0) {
                    return true;
                }

                return is_callable($previous) ? $previous($number, $message, $file, $line) : false;
            }
        );
        $this->errorHandlerInstalled = true;
    }

    protected function tearDown(): void
    {
        if ($this->errorHandlerInstalled) {
            restore_error_handler();
            $this->errorHandlerInstalled = false;
        }

        parent::tearDown();
    }

    protected static function fixture(string $name): string
    {
        return dirname(__DIR__) . '/fixtures/' . $name;
    }

    /**
     * @return array<mixed>
     */
    protected static function jsonFixture(string $name): array
    {
        $decoded = json_decode((string) file_get_contents(self::fixture($name)), true);
        self::assertIsArray($decoded, 'Fixture ' . $name . ' must contain JSON.');

        return $decoded;
    }
}
