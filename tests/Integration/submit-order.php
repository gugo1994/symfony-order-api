<?php

declare(strict_types=1);

use App\Kernel;
use App\Tests\Integration\CommitProbe;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel('test', false);
$server = ['CONTENT_TYPE' => 'application/json'];
if (isset($argv[1])) {
    $server['HTTP_IDEMPOTENCY_KEY'] = $argv[1];
}
$request = Request::create('/api/orders', 'POST', server: $server, content: stream_get_contents(STDIN));
$response = $kernel->handle($request);
$kernel->terminate($request, $response);

if (!in_array($response->getStatusCode(), [201, 409], true)) {
    fwrite(STDERR, (string) $response->getContent());
    exit(1);
}

echo json_encode([
    'status' => $response->getStatusCode(),
    'location' => $response->headers->get('Location'),
    'body' => $response->getContent(),
    'notifications' => $kernel->getContainer()->get(CommitProbe::class)->calls,
], JSON_THROW_ON_ERROR);
