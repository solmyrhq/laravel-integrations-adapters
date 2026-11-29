<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Support;

use RuntimeException;

/**
 * PHP's built-in web server on a free loopback port, serving the routes in
 * local-http-server-router.php.
 */
final class LocalHttpServer
{
    /** @var resource */
    private $process;

    private function __construct(public readonly int $port)
    {
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/local-http-server-router.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );

        if ($process === false) {
            throw new RuntimeException('Cannot start the built-in web server.');
        }

        $this->process = $process;
        $this->waitUntilListening();
    }

    public static function start(): self
    {
        return new self(self::freePort());
    }

    /**
     * Returns a loopback port that nothing listens on when the call returns.
     */
    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Cannot find a free port.');
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }

    private function waitUntilListening(): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(50_000);
        }

        $this->stop();

        throw new RuntimeException("The built-in web server did not start on port {$this->port}.");
    }
}
