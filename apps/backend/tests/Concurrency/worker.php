<?php

/*
 | Worker process for the concurrency tests: boots the application, waits for a shared start
 | moment (barrier) and then sends ONE HTTP request through the real kernel, against the
 | concurrency test database. Prints {"status": int, "body": mixed} as JSON.
 |
 | Usage: php tests/Concurrency/worker.php <base64(json{start, method, uri, headers, body})>
 */

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

$job = json_decode(base64_decode($argv[1] ?? '', true) ?: 'null', true);
if (! is_array($job)) {
    fwrite(STDERR, "Invalid job.\n");
    exit(2);
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';

/** @var Illuminate\Foundation\Http\Kernel $kernel */
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app['db']->connection()->getPdo(); // connect before the barrier

while (microtime(true) < (float) $job['start']) {
    usleep(100);
}

$server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'];
foreach ($job['headers'] ?? [] as $name => $value) {
    $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
}

$request = Request::create($job['uri'], $job['method'], [], [], [], $server, $job['body'] ?? '');
$response = $kernel->handle($request);

echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)]);
$kernel->terminate($request, $response);
