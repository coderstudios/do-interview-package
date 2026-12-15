<?php

namespace CoderStudios\DoInterview\Support\WebSocket;

/**
 * Opens client WebSocket connections. Drivers depend on this, so tests can swap in a connector
 * that reaches nothing.
 */
interface WebSocketConnector
{
    /**
     * @param  string  $url  A ws:// or wss:// address
     * @param  array<string, string>  $headers  Extra headers for the opening request, such as Authorization
     * @param  float  $timeout  Seconds allowed for connecting and for the opening handshake
     *
     * @throws WebSocketException
     */
    public function connect(string $url, array $headers = [], float $timeout = 10.0): WebSocketConnection;
}
