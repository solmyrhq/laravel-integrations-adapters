<?php

declare(strict_types=1);

$bytes = (int) ($_GET['bytes'] ?? 0);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/sized') {
    header('Content-Length: '.$bytes);
    echo str_repeat('x', $bytes);

    return;
}

if ($path === '/streamed') {
    for ($sent = 0; $sent < $bytes; $sent += 8192) {
        echo str_repeat('x', min(8192, $bytes - $sent));
        flush();
    }

    return;
}

if ($path === '/endless') {
    for ($sent = 0; $sent < 67_108_864; $sent += 8192) {
        echo str_repeat('x', 8192);
        flush();
    }

    return;
}

if ($path === '/gzipped') {
    $body = gzencode(str_repeat('x', $bytes));
    header('Content-Encoding: gzip');
    header('Content-Length: '.strlen($body));
    echo $body;

    return;
}

http_response_code(404);
