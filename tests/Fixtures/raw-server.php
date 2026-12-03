<?php

declare(strict_types=1);

/*
 * A TCP server that answers every connection the same broken way, for FaultsTest:
 * `close` reads the request and hangs up with no answer, `garbage` answers bytes that are not HTTP.
 * Prints its port on the first line.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1), "\n";

while ($connection = @stream_socket_accept($server, 60)) {
    fread($connection, 65536);
    if (($argv[1] ?? '') === 'garbage') {
        fwrite($connection, "\x16\x03\x01garbage\r\n\r\n\xff\xfe");
    }
    fclose($connection);
}
