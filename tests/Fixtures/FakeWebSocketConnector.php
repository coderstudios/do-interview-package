<?php

namespace CoderStudios\DoInterview\Tests\Fixtures;

use Closure;
use CoderStudios\DoInterview\Support\WebSocket\WebSocketConnection;
use CoderStudios\DoInterview\Support\WebSocket\WebSocketConnector;
use CoderStudios\DoInterview\Support\WebSocket\WebSocketException;

/**
 * A WebSocket that reaches nothing. It records what was asked of it and plays back the messages
 * a test gives it.
 */
final class FakeWebSocketConnector implements WebSocketConnection, WebSocketConnector
{
    /** @var list<array{url: string, headers: array<string, string>, timeout: float}> */
    public array $connections = [];

    /** @var list<string> */
    public array $sent = [];

    public bool $closed = false;

    /**
     * @param  list<string|array<string, mixed>|WebSocketException|Closure|null>  $incoming  Messages to hand back, in order. An array is sent as JSON, null means the server closed, an exception is thrown, and a closure is given what was sent so far and returns the message.
     * @param  WebSocketException|null  $refusal  Thrown instead of connecting
     */
    public function __construct(private array $incoming = [], private readonly ?WebSocketException $refusal = null) {}

    public function connect(string $url, array $headers = [], float $timeout = 10.0): WebSocketConnection
    {
        $this->connections[] = ['url' => $url, 'headers' => $headers, 'timeout' => $timeout];

        if ($this->refusal !== null) {
            throw $this->refusal;
        }

        return $this;
    }

    public function send(string $text): void
    {
        $this->sent[] = $text;
    }

    public function receive(float $timeout): ?string
    {
        if ($this->incoming === []) {
            throw new WebSocketException('The WebSocket server sent nothing in time.');
        }

        $next = array_shift($this->incoming);
        if ($next instanceof WebSocketException) {
            throw $next;
        }
        if ($next instanceof Closure) {
            $next = $next($this->sent);
        }

        return is_array($next) ? (string) json_encode($next) : $next;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
