<?php

declare(strict_types=1);

/**
 * Router of the loopback test server (php -S 127.0.0.1:<port> tests/fixtures/server.php).
 *
 * It imitates just enough of the Argus API for the transport and doctor tests and
 * never leaves the machine.
 */

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = (string) parse_url('http://localhost' . $uri, PHP_URL_PATH);
if ($path === '') {
    // parse_url() gives up on some raw IPv6 paths: fall back to the raw request target.
    $path = (string) strtok($uri, '?');
}
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

$headers = [];
foreach ($_SERVER as $name => $value) {
    if (strncmp((string) $name, 'HTTP_', 5) === 0) {
        $headers[strtolower(str_replace('_', '-', substr((string) $name, 5)))] = (string) $value;
    }
}
foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
    if (isset($_SERVER[$key])) {
        $headers[$name] = (string) $_SERVER[$key];
    }
}

$json = static function (int $status, array $body, array $extraHeaders = []): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    foreach ($extraHeaders as $name => $value) {
        header($name . ': ' . $value);
    }
    echo json_encode($body);
};

$authorized = ($headers['authorization'] ?? '') === 'Bearer test-api-key';

if ($path === '/echo') {
    $json(200, [
        'method' => $method,
        'uri' => $uri,
        'headers' => $headers,
        'body' => (string) file_get_contents('php://input'),
    ]);

    return true;
}

if (preg_match('#\A/status/([0-9]{3})\z#', $path, $match) === 1) {
    $json((int) $match[1], ['title' => 'Status ' . $match[1], 'status' => (int) $match[1]], ['Retry-After' => '7']);

    return true;
}

if ($path === '/slow') {
    usleep(1500000);
    $json(200, ['slow' => true]);

    return true;
}

if ($path === '/redirect') {
    http_response_code(302);
    header('Location: /echo');

    return true;
}

if ($path === '/large') {
    http_response_code(200);
    header('Content-Type: application/octet-stream');
    $chunk = str_repeat('a', 65536);
    for ($i = 0; $i < 40; $i++) {
        echo $chunk;
    }

    return true;
}

if ($path === '/large-headers') {
    http_response_code(200);
    header('Content-Type: application/json');
    $pad = str_repeat('a', 4096);
    for ($i = 0; $i < 20; $i++) {
        header('X-Big-' . $i . ': ' . $pad, false);
    }
    echo '{"ok":true}';

    return true;
}

if ($path === '/many-headers') {
    http_response_code(200);
    header('Content-Type: application/json');
    for ($i = 0; $i < 270; $i++) {
        header('X-Pad-' . $i . ': value', false);
    }
    echo '{"ok":true}';

    return true;
}

if (strncmp($path, '/v1/netintel/', 13) === 0) {
    if (!$authorized) {
        $json(401, ['title' => 'Unauthorized', 'status' => 401]);

        return true;
    }
    $json(200, ['ip' => substr($path, 13), 'degraded_signals' => []]);

    return true;
}

$json(404, ['title' => 'Not Found', 'status' => 404]);

return true;
