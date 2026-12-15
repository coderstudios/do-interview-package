<?php

namespace CoderStudios\DoInterview\Support\WebSocket;

interface WebSocketConnection
{
    /**
     * Sends one text message.
     *
     * @throws WebSocketException
     */
    public function send(string $text): void;

    /**
     * Waits for the next text message. Returns null when the other side has closed the connection.
     *
     * @param  float  $timeout  Seconds to wait
     *
     * @throws WebSocketException when nothing arrives in time, or the connection breaks
     */
    public function receive(float $timeout): ?string;

    public function close(): void;
}
