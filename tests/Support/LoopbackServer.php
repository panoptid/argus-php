<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Support;

/**
 * Starts PHP's built-in web server on a free loopback port with tests/fixtures/server.php.
 */
final class LoopbackServer
{
    /**
     * @var resource|null
     */
    private $process = null;

    private int $port = 0;

    /**
     * @return self|null Null when the server could not be started on this machine.
     */
    public static function start(): ?self
    {
        if (!function_exists('proc_open') || !function_exists('stream_socket_server')) {
            return null;
        }

        $server = new self();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($server->boot()) {
                return $server;
            }
            $server->stop();
        }

        return null;
    }

    public function getBaseUrl(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            @proc_terminate($this->process);
            @proc_close($this->process);
        }
        $this->process = null;
    }

    /**
     * A loopback port nothing listens on.
     */
    public static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            return 0;
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $colon = strrpos($name, ':');

        return $colon === false ? 0 : (int) substr($name, $colon + 1);
    }

    private function boot(): bool
    {
        $this->port = self::freePort();
        if ($this->port === 0) {
            return false;
        }

        $command = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if (is_string($ini) && $ini !== '') {
            $command[] = '-c';
            $command[] = $ini;
        }
        $command[] = '-d';
        $command[] = 'display_errors=stderr';
        $command[] = '-S';
        $command[] = '127.0.0.1:' . $this->port;
        $command[] = dirname(__DIR__) . '/fixtures/server.php';

        $environment = getenv();
        // Several workers, so that one slow response does not block the next test.
        $environment['PHP_CLI_SERVER_WORKERS'] = '4';

        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = @proc_open(
            $command,
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            dirname(__DIR__) . '/fixtures',
            $environment
        );
        if (!is_resource($process)) {
            return false;
        }
        $this->process = $process;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
            if (is_resource($connection)) {
                fclose($connection);

                return true;
            }
            $status = proc_get_status($process);
            if ($status['running'] !== true) {
                return false;
            }
            usleep(50000);
        }

        return false;
    }
}
