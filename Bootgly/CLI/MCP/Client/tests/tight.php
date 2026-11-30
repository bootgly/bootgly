<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

/*
 * Starts the stdio MCP client under an open-files limit whose soft value equals the hard one,
 * so no raise can make room for the descriptor mapping, and prints one JSON line with what came
 * back. It runs in its own PHP process because lowering the hard limit cannot be undone.
 *
 * argv: [free, locale, mode] — the descriptors left free under the limit once the parent's are
 * held, locales to try first, comma-separated (the first that takes and translates `EMFILE` is
 * set and reported back; '' for none), and
 * `confined` to run under an `open_basedir` the framework's boot does not fit in.
 *
 * Nothing here is a test; the assertions live in `1.6-mcp-stdio-client-tight.Test.php`.
 */

// ! Its own process, so it boots the framework itself — or, confined, loads the classes alone
//   and turns warnings into exceptions as Bootgly's error collector does
if (($_SERVER['argv'][4] ?? '') === 'confined') {
   spl_autoload_register(static function (string $class): void {
      $file = dirname(__DIR__, 5) . '/' . str_replace('\\', '/', $class) . '.php';
      if (is_file($file)) {
         require $file;
      }
   });
   set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
      if ((error_reporting() & $level) === 0) {
         return false;
      }

      throw new ErrorException($message, 0, $level, $file, $line);
   });
}
else {
   require __DIR__ . '/../../../../../autoboot.php';
}

use Bootgly\API\RPC\MCP_Client;
use Bootgly\CLI\MCP\Client;


$emit = function (array $payload): never {
   echo json_encode($payload), "\n";
   exit(0);
};

if (function_exists('posix_setrlimit') === false || is_dir('/proc/self/fd') === false) {
   $emit(['skip' => 'ext-posix or /proc/self/fd is unavailable']);
}

// ! The parent's descriptors: a listening socket and 64 files, by device and inode
$free = (int) ($_SERVER['argv'][2] ?? 20);
$locale = '';
foreach (array_filter(explode(',', (string) ($_SERVER['argv'][3] ?? ''))) as $candidate) {
   if (setlocale(LC_ALL, $candidate) !== false && posix_strerror(24) !== 'Too many open files') {
      $locale = $candidate;
      break;
   }
   setlocale(LC_ALL, 'C');
}
// ! The parent finds PHP by name on its PATH
putenv('PATH=' . dirname(PHP_BINARY) . ':' . (string) getenv('PATH'));
$Listener = stream_socket_server('tcp://127.0.0.1:0');
$Held = [];
for ($index = 0; $index < 64; $index++) {
   $Held[] = fopen(__FILE__, 'r');
}
$mine = [];
foreach ([$Listener, $Held[0]] as $Stream) {
   $stat = $Stream === false ? false : fstat($Stream);
   if ($stat !== false) {
      $mine[] = "{$stat['dev']}:{$stat['ino']}";
   }
}

// ! Soft = hard: `scandir` lists `.`, `..` and its own descriptor
$limit = count((array) scandir('/proc/self/fd')) - 3 + $free;
if (posix_setrlimit(POSIX_RLIMIT_NOFILE, $limit, $limit) === false) {
   $emit(['skip' => 'the open-files limit could not be lowered']);
}

// @
$text = static fn (array $result): null|string => $result['content'][0]['text'] ?? null;
$child = __DIR__ . '/child.php';
$payload = ['limit' => $limit, 'mine' => $mine, 'locale' => $locale];
try {
   $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10);
   $Client = new MCP_Client($Transport, 'App', '1');
   $payload['pid'] = $text($Client->call('pid'));
   $payload['spawned'] = $Transport->pid;
   $payload['held'] = json_decode((string) $text($Client->call('descriptors')), associative: true);
   $Client->close();
}
catch (Throwable $Throwable) {
   $payload['failure'] = [$Throwable::class, $Throwable->getMessage()];
}
// @ A program named, not pathed: found on the parent's PATH, not the child's
try {
   $Named = new MCP_Client(new Client([basename(PHP_BINARY), $child, 'legacy'], environment: ['PATH' => '/nonexistent'], timeout: 10), 'App', '1');
   $payload['named'] = $text($Named->call('pid'));
   $Named->close();
}
catch (Throwable $Throwable) {
   $payload['named'] = [$Throwable::class, $Throwable->getMessage()];
}
// @ Shell options given for the server (`noexec` would stop the launcher)
try {
   $Optioned = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], environment: ['SHELLOPTS' => 'noexec'], timeout: 10), 'App', '1');
   $payload['optioned'] = $text($Optioned->call('pid'));
   $Optioned->close();
}
catch (Throwable $Throwable) {
   $payload['optioned'] = [$Throwable::class, $Throwable->getMessage()];
}
// @ A program that does not exist, started the same way
try {
   $Missing = new MCP_Client(new Client(['/nonexistent/bootgly-mcp-server'], timeout: 5), 'App', '1');
   $Missing->call('pid');
   $payload['missing'] = null;
}
catch (Throwable $Throwable) {
   $payload['missing'] = [$Throwable::class, $Throwable->getMessage()];
}
$payload['soft'] = posix_getrlimit()['soft openfiles'] ?? null;

// :
$emit($payload);
