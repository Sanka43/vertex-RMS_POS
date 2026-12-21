<?php

/**
 * One POST to the API in its own PHP process, for the parallel tests. Reads {"uri", "body"} from stdin and prints the
 * status. It inherits the test environment, and refuses to run against anything but a test database.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';

$job = json_decode(stream_get_contents(STDIN), true);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! str_ends_with(config('database.connections.control.database'), '_test')) {
    fwrite(STDERR, 'Not a test database.');
    exit(1);
}
$request = Request::create($job['uri'], 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode($job['body']));
echo $kernel->handle($request)->getStatusCode();
