<?php

declare(strict_types=1);

/*
 * Minimal OAuth token endpoint for TestMailEndpointTest. Prints its port, then serves until killed.
 * Usage: php token-server.php <access token>|error <log file>
 * error answers like Microsoft Entra ID when the client secret is wrong.
 * The log file gets the body of every request.
 */
$token  = $argv[1] ?? '';
$log    = $argv[2] ?? '';
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

while (($client = stream_socket_accept($server, 60)) !== false) {
    $length = 0;
    while (($line = fgets($client)) !== false && rtrim($line) !== '') {
        if (stripos($line, 'Content-Length:') === 0) {
            $length = (int) substr($line, 15);
        }
    }
    file_put_contents($log, ($length > 0 ? stream_get_contents($client, $length) : '') . "\n", FILE_APPEND);

    [$status, $body] = $token === 'error'
        ? ['401 Unauthorized', ['error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret provided for app '11111111-2222-3333-4444-555555555555'."]]
        : ['200 OK', ['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => $token]];
    $body = (string) json_encode($body);

    fwrite($client, "HTTP/1.1 {$status}\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}");
    fclose($client);
}
