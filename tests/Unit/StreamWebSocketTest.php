<?php

use CoderStudios\DoInterview\Support\WebSocket\StreamWebSocketConnector;
use CoderStudios\DoInterview\Support\WebSocket\WebSocketException;

const WS_KEY = '0123456789abcdef';

/** A frame as a server sends it: not masked. */
function serverFrame(string $payload, int $opcode = 0x1, bool $final = true): string
{
    $length = strlen($payload);
    $head = chr(($final ? 0x80 : 0) | $opcode);

    return $head.match (true) {
        $length < 126 => chr($length),
        $length < 65536 => chr(126).pack('n', $length),
        default => chr(127).pack('J', $length),
    }.$payload;
}

/**
 * Reads one frame a client sent, checks that it is masked, and unmasks it.
 *
 * @return array{opcode: int, payload: string}
 */
function clientFrame($server): array
{
    $head = fread($server, 2);
    expect(ord($head[1]) & 0x80)->toBe(0x80);

    $length = ord($head[1]) & 0x7F;
    if ($length === 126) {
        $length = unpack('n', fread($server, 2))[1];
    } elseif ($length === 127) {
        $length = unpack('J', fread($server, 8))[1];
    }
    $mask = fread($server, 4);
    $payload = '';
    while (strlen($payload) < $length) {
        $payload .= fread($server, $length - strlen($payload));
    }

    return ['opcode' => ord($head[0]) & 0x0F, 'payload' => $payload ^ str_pad('', $length, $mask)];
}

/**
 * A connector whose socket is one end of a loopback TCP connection, made inside this process. The
 * test plays the server on the other end, writing what a server would send before the client
 * reads it. Nothing leaves the machine.
 *
 * @return array{StreamWebSocketConnector, resource}
 */
function pairedConnector(?string $answer = null): array
{
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $client = stream_socket_client('tcp://'.stream_socket_get_name($listener, false), timeout: 2);
    $server = stream_socket_accept($listener, 2);
    fclose($listener);
    stream_set_timeout($server, 2);
    $accept = base64_encode(sha1(base64_encode(WS_KEY).'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));

    fwrite($server, $answer ?? "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");

    return [new StreamWebSocketConnector(fn () => $client, fn () => WS_KEY), $server];
}

it('opens a connection with the WebSocket handshake and the given headers', function () {
    [$connector, $server] = pairedConnector();
    $opened = [];
    $connector = new StreamWebSocketConnector(function (string $address) use (&$opened, $connector) {
        $opened[] = $address;

        return (fn () => ($this->opener)('', 1.0))->call($connector);
    }, fn () => WS_KEY);

    $connector->connect('wss://api.example.test/v1/live/sessions/live_1/attach?x=1', ['Authorization' => 'Bearer abc'], 1.0);

    $request = fread($server, 8192);

    expect($opened)->toBe(['tls://api.example.test:443'])
        ->and($request)->toStartWith("GET /v1/live/sessions/live_1/attach?x=1 HTTP/1.1\r\n")
        ->toContain("\r\nHost: api.example.test\r\n")
        ->toContain("\r\nUpgrade: websocket\r\n")
        ->toContain("\r\nConnection: Upgrade\r\n")
        ->toContain("\r\nSec-WebSocket-Version: 13\r\n")
        ->toContain("\r\nSec-WebSocket-Key: ".base64_encode(WS_KEY)."\r\n")
        ->toContain("\r\nAuthorization: Bearer abc\r\n")
        ->toEndWith("\r\n\r\n");
});

it('connects without TLS to a ws address, on its port', function () {
    [$paired] = pairedConnector();
    $opened = [];
    $connector = new StreamWebSocketConnector(function (string $address) use (&$opened, $paired) {
        $opened[] = $address;

        return (fn () => ($this->opener)('', 1.0))->call($paired);
    }, fn () => WS_KEY);

    $connector->connect('ws://localhost:8080/attach');

    expect($opened)->toBe(['tcp://localhost:8080']);
});

it('reports the status when the server refuses to upgrade', function () {
    [$connector] = pairedConnector("HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n");

    try {
        $connector->connect('wss://api.example.test/attach', ['Authorization' => 'Bearer secret-key'], 1.0);
        $this->fail('Expected an exception');
    } catch (WebSocketException $e) {
        expect($e->httpStatus)->toBe(404)
            ->and($e->getMessage())->toContain('HTTP 404')->not->toContain('secret-key');
    }
});

it('rejects an answer with the wrong accept key', function () {
    [$connector] = pairedConnector("HTTP/1.1 101 Switching Protocols\r\nSec-WebSocket-Accept: bm90IHRoZSByaWdodCBrZXk=\r\n\r\n");

    expect(fn () => $connector->connect('wss://api.example.test/attach', [], 1.0))->toThrow(WebSocketException::class, 'wrong key');
});

it('rejects an address that is not a WebSocket address, and a header with a line break', function () {
    [$connector] = pairedConnector();

    expect(fn () => $connector->connect('https://api.example.test/attach'))->toThrow(WebSocketException::class, 'ws://')
        ->and(fn () => $connector->connect('wss://api.example.test/attach', ['X-Test' => "a\r\nInjected: b"]))->toThrow(WebSocketException::class, 'line break');
});

it('fails when it cannot connect', function () {
    $connector = new StreamWebSocketConnector(fn () => false);

    expect(fn () => $connector->connect('wss://api.example.test/attach'))->toThrow(WebSocketException::class, 'Could not connect');
});

it('sends masked text frames of every length', function (int $length) {
    [$connector, $server] = pairedConnector();
    $connection = $connector->connect('wss://api.example.test/attach', [], 1.0);
    fread($server, 8192);

    $text = str_repeat('é', intdiv($length, 2));
    $connection->send($text);

    expect(clientFrame($server))->toBe(['opcode' => 0x1, 'payload' => $text]);
})->with([10, 300, 66000]);

it('receives text messages of every length, and in fragments', function () {
    [$connector, $server] = pairedConnector();
    $connection = $connector->connect('wss://api.example.test/attach', [], 1.0);

    $long = str_repeat('a', 66000);
    fwrite($server, serverFrame('{"type":"one"}').serverFrame(str_repeat('b', 300)).serverFrame($long));
    fwrite($server, serverFrame('{"type":', 0x1, false).serverFrame('"two"', 0x0, false).serverFrame('}', 0x0));

    expect($connection->receive(1.0))->toBe('{"type":"one"}')
        ->and($connection->receive(1.0))->toBe(str_repeat('b', 300))
        ->and($connection->receive(1.0))->toBe($long)
        ->and($connection->receive(1.0))->toBe('{"type":"two"}');
});

it('answers a ping, skips binary messages and stops at a close', function () {
    [$connector, $server] = pairedConnector();
    $connection = $connector->connect('wss://api.example.test/attach', [], 1.0);
    fread($server, 8192);

    fwrite($server, serverFrame('are you there', 0x9).serverFrame("\x00\x01", 0x2).serverFrame('{"type":"after"}').serverFrame(pack('n', 1000), 0x8));

    expect($connection->receive(1.0))->toBe('{"type":"after"}')
        ->and(clientFrame($server))->toBe(['opcode' => 0xA, 'payload' => 'are you there'])
        ->and($connection->receive(1.0))->toBeNull()
        ->and(clientFrame($server))->toBe(['opcode' => 0x8, 'payload' => pack('n', 1000)])
        ->and($connection->receive(1.0))->toBeNull();
});

it('gives up when nothing arrives in time', function () {
    // The server end is kept open, and silent.
    [$connector, $server] = pairedConnector();
    $connection = $connector->connect('wss://api.example.test/attach', [], 1.0);

    $started = microtime(true);
    expect(fn () => $connection->receive(0.1))->toThrow(WebSocketException::class, 'nothing in time');
    expect(microtime(true) - $started)->toBeLessThan(1.0)
        ->and(is_resource($server))->toBeTrue();
});

it('fails when the connection is lost', function () {
    [$connector, $server] = pairedConnector();
    $connection = $connector->connect('wss://api.example.test/attach', [], 1.0);
    fclose($server);

    expect(fn () => $connection->receive(1.0))->toThrow(WebSocketException::class, 'lost');
});

it('sends a close frame when closed', function () {
    [$connector, $server] = pairedConnector();
    $connection = $connector->connect('wss://api.example.test/attach', [], 1.0);
    fread($server, 8192);

    $connection->close();
    $connection->close();

    expect(clientFrame($server))->toBe(['opcode' => 0x8, 'payload' => pack('n', 1000)])
        ->and(fn () => $connection->send('late'))->toThrow(WebSocketException::class, 'closed');
});
