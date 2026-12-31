<?php
/**
 * A tiny SMTP server on this machine, so tests send through the real mail
 * library without sending real mail. It offers no TLS, takes one connection
 * at a time and writes each message to a file.
 *
 *   php smtp-server.php <folder> <user> <password> [port]
 *
 * Prints its port, then serves until it is stopped.
 */
if (php_sapi_name() !== 'cli') {
    exit;
}
list(, $folder, $user, $password) = $argv;
$server = stream_socket_server('tcp://127.0.0.1:' . ($argv[4] ?? 0));
$name = stream_socket_get_name($server, false);
print substr($name, strrpos($name, ':') + 1) . "\n";
$count = 0;
while ($socket = @stream_socket_accept($server, 60)) {
    fwrite($socket, "220 test ESMTP\r\n");
    $data = null;
    while (($line = fgets($socket)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($data !== null) {
            if ($line === '.') {
                file_put_contents($folder . '/message-' . (++$count) . '.txt', implode("\n", $data));
                $data = null;
                fwrite($socket, "250 taken\r\n");
            } else {
                $data[] = $line;
            }
            continue;
        }
        $verb = strtoupper(substr($line, 0, 4));
        if ($verb === 'EHLO') {
            fwrite($socket, "250-test\r\n250 AUTH PLAIN\r\n");
        } elseif ($verb === 'AUTH') {
            $parts = explode("\0", (string) base64_decode(substr($line, strrpos($line, ' ') + 1)));
            $ok = isset($parts[2]) && $parts[1] === $user && $parts[2] === $password;
            fwrite($socket, $ok ? "235 in\r\n" : "535 no\r\n");
        } elseif ($verb === 'DATA') {
            $data = array();
            fwrite($socket, "354 go on\r\n");
        } elseif ($verb === 'QUIT') {
            fwrite($socket, "221 bye\r\n");
            break;
        } else {
            fwrite($socket, "250 ok\r\n");
        }
    }
    fclose($socket);
}
