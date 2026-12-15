<?php

namespace CoderStudios\DoInterview\Support\WebSocket;

/**
 * One open client WebSocket over a PHP stream. See StreamWebSocketConnector.
 */
final class StreamWebSocketConnection implements WebSocketConnection
{
    private const TEXT = 0x1;

    private const BINARY = 0x2;

    private const CLOSE = 0x8;

    private const PING = 0x9;

    /** The most a single message may hold. Anything larger is not a control message we expect. */
    private const MAX_MESSAGE_BYTES = 16 * 1024 * 1024;

    private bool $closed = false;

    /**
     * @param  resource  $stream
     */
    public function __construct(private $stream) {}

    public function send(string $text): void
    {
        $this->write(self::TEXT, $text);
    }

    public function receive(float $timeout): ?string
    {
        $deadline = microtime(true) + $timeout;
        $message = null;

        while (! $this->closed) {
            [$final, $opcode, $payload] = $this->readFrame($deadline);

            if ($opcode === self::CLOSE) {
                // Answer the close, as the protocol asks, and stop.
                try {
                    $this->write(self::CLOSE, substr($payload, 0, 2));
                } catch (WebSocketException) {
                    // The other side has already gone.
                }
                $this->shut();

                return null;
            }
            if ($opcode === self::PING) {
                $this->write(0xA, $payload);

                continue;
            }
            if ($opcode === 0xA) {
                continue;
            }

            if ($opcode === self::TEXT || $opcode === self::BINARY) {
                $message = ['text' => $opcode === self::TEXT, 'data' => $payload];
            } elseif ($opcode === 0x0 && $message !== null) {
                $message['data'] .= $payload;
            } else {
                throw new WebSocketException('The WebSocket server sent a frame out of order.');
            }

            if (strlen($message['data']) > self::MAX_MESSAGE_BYTES) {
                throw new WebSocketException('The WebSocket server sent a message that is too large.');
            }

            if ($final) {
                // Binary messages are not part of a JSON event stream, so they are skipped.
                if ($message['text']) {
                    return $message['data'];
                }
                $message = null;
            }
        }

        return null;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        try {
            // 1000: a normal close.
            $this->write(self::CLOSE, pack('n', 1000));
        } catch (WebSocketException) {
            // Nothing to tell a connection that has already gone.
        }

        $this->shut();
    }

    /**
     * @param  resource  $stream
     */
    public static function setTimeout($stream, float $seconds): void
    {
        $seconds = max(0.001, $seconds);
        $whole = (int) floor($seconds);

        stream_set_timeout($stream, $whole, (int) (($seconds - $whole) * 1_000_000));
    }

    private function shut(): void
    {
        $this->closed = true;
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /**
     * A client must mask everything it sends (RFC 6455, section 5.3).
     */
    private function write(int $opcode, string $payload): void
    {
        if ($this->closed) {
            throw new WebSocketException('The WebSocket connection is closed.');
        }

        $length = strlen($payload);
        $header = chr(0x80 | $opcode);
        if ($length < 126) {
            $header .= chr(0x80 | $length);
        } elseif ($length < 65536) {
            $header .= chr(0x80 | 126).pack('n', $length);
        } else {
            $header .= chr(0x80 | 127).pack('J', $length);
        }

        $mask = random_bytes(4);
        $frame = $header.$mask.($payload ^ str_pad('', $length, $mask));

        self::setTimeout($this->stream, 10);
        for ($sent = 0, $total = strlen($frame); $sent < $total;) {
            $written = @fwrite($this->stream, substr($frame, $sent));
            if ($written === false || $written === 0) {
                throw new WebSocketException('Could not send on the WebSocket connection.');
            }
            $sent += $written;
        }
    }

    /**
     * @return array{bool, int, string} Whether this is the last frame of its message, the opcode, and the payload
     */
    private function readFrame(float $deadline): array
    {
        $head = $this->read(2, $deadline);
        $first = ord($head[0]);
        $second = ord($head[1]);

        $length = $second & 0x7F;
        if ($length === 126) {
            $length = unpack('n', $this->read(2, $deadline))[1];
        } elseif ($length === 127) {
            $length = unpack('J', $this->read(8, $deadline))[1];
        }
        if ($length < 0 || $length > self::MAX_MESSAGE_BYTES) {
            throw new WebSocketException('The WebSocket server sent a message that is too large.');
        }

        // A server doesn't mask what it sends, but read a mask correctly if one is there.
        $mask = ($second & 0x80) !== 0 ? $this->read(4, $deadline) : null;
        $payload = $length > 0 ? $this->read($length, $deadline) : '';
        if ($mask !== null) {
            $payload ^= str_pad('', $length, $mask);
        }

        return [($first & 0x80) !== 0, $first & 0x0F, $payload];
    }

    private function read(int $bytes, float $deadline): string
    {
        $data = '';
        while (strlen($data) < $bytes) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new WebSocketException('The WebSocket server sent nothing in time.');
            }
            self::setTimeout($this->stream, $remaining);

            $chunk = fread($this->stream, $bytes - strlen($data));
            if ($chunk === false || $chunk === '') {
                if (stream_get_meta_data($this->stream)['timed_out']) {
                    throw new WebSocketException('The WebSocket server sent nothing in time.');
                }
                if ($chunk === false || feof($this->stream)) {
                    $this->shut();

                    throw new WebSocketException('The WebSocket connection was lost.');
                }
            } else {
                $data .= $chunk;
            }
        }

        return $data;
    }
}
