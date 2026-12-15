<?php

namespace CoderStudios\DoInterview\Support\WebSocket;

use Closure;

/**
 * A small WebSocket client over PHP's own streams (RFC 6455), so the package needs no WebSocket
 * library. It does what a server-to-server control connection needs: the opening handshake, text
 * messages in both directions, and ping, pong and close. It has no extensions and no compression.
 */
final class StreamWebSocketConnector implements WebSocketConnector
{
    /**
     * @param  (Closure(string $address, float $timeout): (resource|false))|null  $opener  Opens the socket. Tests pass their own.
     * @param  (Closure(): string)|null  $keys  Makes the 16 random bytes of Sec-WebSocket-Key. Tests pass their own.
     */
    public function __construct(
        private readonly ?Closure $opener = null,
        private readonly ?Closure $keys = null,
    ) {}

    public function connect(string $url, array $headers = [], float $timeout = 10.0): WebSocketConnection
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (! in_array($scheme, ['ws', 'wss'], true) || $host === '') {
            throw new WebSocketException('A WebSocket address must start with ws:// or wss:// and name a host.');
        }

        $secure = $scheme === 'wss';
        $port = (int) ($parts['port'] ?? ($secure ? 443 : 80));
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        $stream = $this->open(($secure ? 'tls' : 'tcp')."://{$host}:{$port}", $timeout);

        try {
            $this->handshake($stream, $host.($port === ($secure ? 443 : 80) ? '' : ":{$port}"), $path, $headers, $timeout);
        } catch (WebSocketException $e) {
            fclose($stream);

            throw $e;
        }

        return new StreamWebSocketConnection($stream);
    }

    /**
     * @return resource
     */
    private function open(string $address, float $timeout)
    {
        $stream = $this->opener !== null
            ? ($this->opener)($address, $timeout)
            : @stream_socket_client($address, $code, $error, $timeout);

        if (! is_resource($stream)) {
            throw new WebSocketException('Could not connect to the WebSocket server.');
        }

        return $stream;
    }

    /**
     * @param  resource  $stream
     * @param  array<string, string>  $headers
     */
    private function handshake($stream, string $hostHeader, string $path, array $headers, float $timeout): void
    {
        $key = base64_encode($this->keys !== null ? ($this->keys)() : random_bytes(16));

        $request = "GET {$path} HTTP/1.1\r\nHost: {$hostHeader}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            ."Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n";
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n:]/', $name) === 1 || preg_match('/[\r\n]/', $value) === 1) {
                throw new WebSocketException('A WebSocket request header contained a line break.');
            }
            $request .= "{$name}: {$value}\r\n";
        }

        StreamWebSocketConnection::setTimeout($stream, $timeout);
        if (@fwrite($stream, $request."\r\n") === false) {
            throw new WebSocketException('Could not send the WebSocket opening request.');
        }

        $status = null;
        $accept = null;
        // Read the answer a line at a time, so nothing after the blank line is taken from the stream.
        for ($lines = 0; $lines < 100; $lines++) {
            $line = fgets($stream, 8192);
            if ($line === false) {
                throw new WebSocketException('The WebSocket server did not answer the opening request.');
            }
            $line = rtrim($line, "\r\n");
            if ($status === null) {
                if (preg_match('#^HTTP/\d(?:\.\d)? (\d{3})#', $line, $m) !== 1) {
                    throw new WebSocketException('The WebSocket server sent something other than an HTTP answer.');
                }
                $status = (int) $m[1];

                continue;
            }
            if ($line === '') {
                break;
            }
            if (stripos($line, 'Sec-WebSocket-Accept:') === 0) {
                $accept = trim(substr($line, 21));
            }
        }

        if ($status !== 101) {
            throw new WebSocketException("The WebSocket server refused the connection (HTTP {$status}).", $status);
        }
        if ($accept !== base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true))) {
            throw new WebSocketException('The WebSocket server answered the opening request with the wrong key.');
        }
    }
}
