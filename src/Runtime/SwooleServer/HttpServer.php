<?php

namespace Cesurapp\SwooleBundle\Runtime\SwooleServer;

use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

class HttpServer
{
    public Server $server;

    public function __construct(private readonly HttpKernelInterface $application, private readonly array $options)
    {
        $this->server = new Server(
            $this->options['http']['host'],
            (int) $this->options['http']['port'],
            (int) $this->options['http']['mode'],
            (int) $this->options['http']['sock_type']
        );
        $this->server->set($this->options['http']['settings']);

        // Manager Start
        $this->server->on('request', [$this, 'onRequest']);
        $this->server->on('managerstart', [$this, 'onStart']);
    }

    /**
     * Handle Request.
     */
    public function onRequest(Request $request, Response $response): void
    {
        $sfRequest = $this->toSymfonyRequest($request);
        $sfResponse = $this->application->handle($sfRequest);
        $this->toSwooleResponse($sfResponse, $response);

        // Application Terminate
        if ($this->application instanceof TerminableInterface) {
            $this->application->terminate($sfRequest, $sfResponse);
        }
    }

    private function toSymfonyRequest(Request $request): SymfonyRequest
    {
        $server = array_change_key_case($request->server ?? [], CASE_UPPER);
        foreach ($request->header ?? [] as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            if (\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $server[$key] = $value;
            } else {
                $server['HTTP_'.$key] = $value;
            }
        }
        // The listener's own TLS: secure, as PHP-FPM's HTTPS=on tells Symfony.
        if ((int) $this->options['http']['sock_type'] & SWOOLE_SSL) {
            $server['HTTPS'] = 'on';
        }

        return new SymfonyRequest(
            $request->get ?? [],
            $request->post ?? [],
            [],
            $request->cookie ?? [],
            $request->files ?? [],
            $server,
            $request->rawContent()
        );
    }

    private function toSwooleResponse(SymfonyResponse $sfResponse, Response $response): void
    {
        // Set Header
        $response->status($sfResponse->getStatusCode());
        foreach ($sfResponse->headers->all() as $name => $values) {
            // A line per value: joined into one, several cookies would reach the browser as one.
            $response->header($name, $values);
        }

        switch (true) {
            case $sfResponse instanceof BinaryFileResponse && $sfResponse->headers->has('Content-Range'):
            case $sfResponse instanceof StreamedResponse:
                $this->stream($sfResponse, $response);
                $response->end();
                break;
            case $sfResponse instanceof BinaryFileResponse:
                $response->sendfile($sfResponse->getFile()->getPathname());
                break;
            default:
                $response->end($sfResponse->getContent());
        }
    }

    /**
     * 8 KB pieces as they are written: a long stream (an export) never sits whole in the worker. A piece the client no
     * longer takes ends the stream at that write, so the rest is never produced. PHP hands the refused piece to the
     * buffer above: the outer one keeps it out of the worker's own output, its log.
     */
    private function stream(SymfonyResponse $sfResponse, Response $response): void
    {
        $level = ob_get_level();
        ob_start();
        ob_start(static function (string $buffer) use ($response) {
            if ('' !== $buffer && !$response->write($buffer)) {
                throw new ClientGoneException();
            }

            return '';
        }, 8192);

        try {
            $sfResponse->sendContent();
            ob_end_clean();
        } catch (ClientGoneException) {
            // The client left: nothing more to send
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Handle Server Start Event.
     */
    public function onStart(Server $server): void
    {
        // Server Information
        $watch = $this->options['worker']['watch'] ?? 1;
        if ($watch < 2) {
            echo 'Swoole Server Information'.PHP_EOL;
            echo '------------------------------'.PHP_EOL;
            echo 'Host         => '.$this->options['http']['host'].':'.$this->options['http']['port'].PHP_EOL;
            echo 'Http Worker  => True'.sprintf(' (%s Worker)', $this->options['http']['settings']['worker_num']).PHP_EOL;
            $task = $this->options['task']['settings'] ?? [];
            echo 'Task Worker  => '.($this->options['worker']['task'] ? 'True' : 'False').sprintf(' (%s Executor x %s Concurrent)', $task['worker_num'] ?? 0, $task['concurrency'] ?? 0).PHP_EOL;
            echo 'Cron Worker  => '.($this->options['worker']['cron'] ? 'True' : 'False').PHP_EOL;
            echo 'Process Worker => '.($this->options['worker']['process'] ? 'True' : 'False').PHP_EOL;
            echo 'Log Level    => '.match ((int) $this->options['http']['settings']['log_level']) {
                0 => 'LOG_DEBUG',
                1 => 'LOG_TRACE',
                2 => 'LOG_INFO',
                3 => 'LOG_NOTICE',
                4 => 'LOG_WARNING',
                5 => 'LOG_ERROR',
                6 => 'LOG_NONE',
                default => '-',
            }.PHP_EOL;
            echo 'Log File     => '.($this->options['http']['settings']['log_file'] ?? 'STDOUT').PHP_EOL;
            echo 'Max Request  => '.($this->options['http']['settings']['max_request'] ?? 0).' Req'.PHP_EOL;
            echo 'Task Max Time => '.($task['max_execution_time'] ?? 0).' sec'.PHP_EOL;
            echo 'Task Memory  => '.($task['max_memory'] ?? 0).' MB'.PHP_EOL;
            echo 'Max WaitTime => '.($this->options['http']['settings']['max_wait_time'] ?? 30).' sec'.PHP_EOL;
            echo PHP_EOL;

            echo 'App Information'.PHP_EOL;
            echo '------------------------------'.PHP_EOL;
            echo 'Debug        => '.($this->options['debug'] ? 'True' : 'False').PHP_EOL;
            echo 'Environment  => '.strtoupper($this->options['env']).PHP_EOL;
            echo isset($_ENV['APP_LOG_LEVEL']) ? 'Log Level    => '.ucfirst($_ENV['APP_LOG_LEVEL']).PHP_EOL : '';
            echo isset($_ENV['APP_LOG_FILE']) ? 'Log File     => '.$_ENV['APP_LOG_FILE'].PHP_EOL : '';
            echo PHP_EOL;
        }
    }
}
