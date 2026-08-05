<?php

/*
|--------------------------------------------------------------------------
| Router for `php artisan serve` (local dev only)
|--------------------------------------------------------------------------
| A copy of Illuminate\Foundation\resources\server.php with ONE change, marked
| below. `ServeCommand::serverCommand()` prefers a project-root server.php over
| the framework's, so this is the supported way to fix it.
|
| The bug it fixes: the framework version writes its request-log line straight to
| `php://stdout`. When the browser has already closed the connection — a cancelled
| image, a navigation away mid-request, a dev-tools reload, anything — that write
| fails with EPIPE and PHP emits
|
|     Notice: file_put_contents(): Write of N bytes failed with errno=32 Broken pipe
|
| which, because `display_errors` is on in the CLI SAPI, lands in the BODY of the
| response being served. So a stray notice appears above the page, and any JSON
| endpoint hit at that moment returns unparseable JSON — which is how it first
| showed up here: the Share modal's counts read 0 because the options response had
| a notice glued to the front of it.
|
| Nothing about this touches production, which serves through nginx + php-fpm and
| never loads this file. It is purely the built-in dev server.
*/

$publicPath = getcwd();

$uri = urldecode(
    parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? ''
);

// This file allows us to emulate Apache's "mod_rewrite" functionality from the
// built-in PHP web server. This provides a convenient way to test a Laravel
// application without having installed a "real" web server software here.
if ($uri !== '/' && file_exists($publicPath.$uri)) {
    return false;
}

$formattedDateTime = date('D M j H:i:s Y');

$requestMethod = $_SERVER['REQUEST_METHOD'];
$remoteAddress = $_SERVER['REMOTE_ADDR'].':'.$_SERVER['REMOTE_PORT'];

// THE CHANGE: silenced. The log line is a convenience; a request whose client has
// gone is exactly the case where losing it is correct, and it must never be able
// to write a PHP notice into someone else's response body.
@file_put_contents('php://stdout', "[$formattedDateTime] $remoteAddress [$requestMethod] URI: $uri\n");

require_once $publicPath.'/index.php';
