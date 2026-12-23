<?php

// Minimal SMTP server for the integration tests: accepts mail on 127.0.0.1 and saves each
// message as a .eml file. Never use outside tests.
//   php tests/fake-smtp.php <port> <folder>

declare(strict_types=1);

$port = (int) ($argv[1] ?? 2525);
$dir = (string) ($argv[2] ?? sys_get_temp_dir() . '/vdos-mail');
@mkdir($dir, 0777, true);
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "cannot listen: $errstr\n");
    exit(1);
}
while (true) {
    $c = @stream_socket_accept($server, -1);
    if ($c === false) {
        continue;
    }
    stream_set_timeout($c, 10);
    $say = static fn (string $line) => fwrite($c, $line . "\r\n");
    $say('220 fake-smtp ready');
    $rcpt = [];
    $from = '';
    while (($line = fgets($c)) !== false) {
        $cmd = strtoupper(substr(trim($line), 0, 4));
        if ($cmd === 'EHLO' || $cmd === 'HELO') {
            $say('250-fake-smtp');
            $say('250 8BITMIME');
        } elseif ($cmd === 'MAIL') {
            $from = trim(substr($line, 10));
            $say('250 OK');
        } elseif ($cmd === 'RCPT') {
            $rcpt[] = trim(substr($line, 8));
            $say('250 OK');
        } elseif ($cmd === 'DATA') {
            $say('354 End with .');
            $data = '';
            while (($l = fgets($c)) !== false && rtrim($l, "\r\n") !== '.') {
                $data .= $l;
            }
            file_put_contents($dir . '/' . microtime(true) . '-' . bin2hex(random_bytes(3)) . '.eml', "X-Rcpt: " . implode(',', $rcpt) . "\r\nX-From: $from\r\n" . $data);
            $rcpt = [];
            $say('250 Queued');
        } elseif ($cmd === 'QUIT') {
            $say('221 Bye');
            break;
        } else {
            $say('250 OK');
        }
    }
    fclose($c);
}
