<?php

declare(strict_types=1);

/*
 * A TCP server that answers every connection the same broken way: `close` hangs up with no answer,
 * and the rest are the mock ingest's fault modes (spec/fixtures/responses.json, `fault`).
 * Prints its port on the first line. `ms` is the second argument, where a mode takes one.
 *
 * `keep-alive` is ingest in good health: every request is accepted and its connection is kept. It
 * prints a line for each connection opened, which is how the benchmark counts them.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1), "\n";

$mode = $argv[1] ?? '';
$accepted = "HTTP/1.1 202 Accepted\r\nContent-Type: application/json\r\n";
$body = '{"received":1,"rejected":0,"errors":[]}';
$held = [];

$buffers = [];
while ($mode === 'keep-alive') {
    $read = [$server, ...$held];
    $write = $except = null;
    if (stream_select($read, $write, $except, 60) < 1) {
        exit(0);
    }
    foreach ($read as $stream) {
        if ($stream === $server) {
            if ($connection = stream_socket_accept($server, 0)) {
                $held[(int) $connection] = $connection;
                $buffers[(int) $connection] = '';
                echo "opened\n";
            }
            continue;
        }
        $chunk = fread($stream, 65536);
        if ($chunk === '' || $chunk === false) {
            unset($held[(int) $stream], $buffers[(int) $stream]);
            fclose($stream);
            continue;
        }
        $buffer = $buffers[(int) $stream].$chunk;
        while (preg_match('/^.*?\r\n\r\n/s', $buffer, $head) === 1 && strlen($buffer) >= $length = strlen($head[0]) + (preg_match('/^content-length:\s*(\d+)/mi', $head[0], $m) === 1 ? (int) $m[1] : 0)) {
            $buffer = substr($buffer, $length);
            fwrite($stream, $accepted.'Content-Length: '.strlen($body)."\r\n\r\n".$body);
        }
        $buffers[(int) $stream] = $buffer;
    }
}

if ($mode === 'slow-accept') {
    usleep((int) ($argv[2] ?? 0) * 1000);
}
while ($connection = @stream_socket_accept($server, 60)) {
    if ($mode === 'reset') {
        // Closed with the request unread, which the kernel turns into a reset.
        usleep(50_000);
        fclose($connection);
        continue;
    }
    fread($connection, 65536);
    switch ($mode) {
        case 'hang':
        case 'slow-accept':
            $held[] = $connection;
            continue 2;
        case 'drip':
            foreach (str_split($accepted.'Content-Length: '.strlen($body)."\r\n\r\n".$body) as $byte) {
                if (@fwrite($connection, $byte) === false) {
                    break;
                }
                sleep(1);
            }
            break;
        case 'headers-then-stall':
            fwrite($connection, $accepted."Content-Length: 4096\r\n\r\n{");
            $held[] = $connection;
            continue 2;
        case 'close-idle-sockets':
            fwrite($connection, $accepted.'Content-Length: '.strlen($body)."\r\nConnection: keep-alive\r\n\r\n".$body);
            break;
        case 'garbage':
            fwrite($connection, "\x16\x03\x01garbage\r\n\r\n\xff\xfe");
            break;
    }
    fclose($connection);
}
