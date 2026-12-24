<?php

declare(strict_types=1);

/*
 * Minimal SMTP server for MailDeliveryTest. Prints its port, then serves until killed.
 * Usage: php smtp-server.php accept|reject|hang|xoauth2 [log file]
 * reject refuses every recipient, repeating the address; hang never answers;
 * xoauth2 accepts mail only after a login with the access token "good-token".
 * The log file gets every line the client sends.
 */
$reject = ($argv[1] ?? 'accept') === 'reject';
$oauth  = ($argv[1] ?? 'accept') === 'xoauth2';
$log    = $argv[2] ?? null;
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

while (($client = stream_socket_accept($server, 60)) !== false) {
    $reply = static fn(string $line) => fwrite($client, $line . "\r\n");
    $data  = false;
    $login = !$oauth;
    if (($argv[1] ?? '') === 'hang') {
        sleep(60);
        continue;
    }
    $reply('220 test ESMTP');

    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($log !== null) {
            file_put_contents($log, $line . "\n", FILE_APPEND);
        }
        if ($data) {
            if ($line === '.') {
                $data = false;
                $reply('250 Ok');
            }
            continue;
        }

        if ($oauth && str_starts_with($line, 'EHLO')) {
            $reply("250-test\r\n250 AUTH LOGIN XOAUTH2");
            continue;
        }
        if ($oauth && str_starts_with($line, 'AUTH XOAUTH2 ')) {
            $login = str_ends_with((string) base64_decode(substr($line, 13), true), "\1auth=Bearer good-token\1\1");
            $reply($login ? '235 2.7.0 Accepted' : '535 5.7.3 Authentication unsuccessful');
            continue;
        }
        if (!$login && str_starts_with($line, 'MAIL')) {
            $reply('530 5.7.57 Client not authenticated');
            continue;
        }

        match (strtoupper(substr($line, 0, 4))) {
            'RCPT'  => $reply($reject ? '550 5.1.1 ' . substr($line, 8) . ': Recipient address rejected' : '250 Ok'),
            'DATA'  => [$data = true, $reply('354 Go ahead')],
            default => $reply('250 Ok'),
        };
    }
}
