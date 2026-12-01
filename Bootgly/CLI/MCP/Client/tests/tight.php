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
 * set and reported back; '' for none), and a mode: `confined` runs under an `open_basedir` the
 * framework's boot does not fit in; `blind` too, under one that hides `/proc` and `/dev`, where
 * the descriptors cannot be listed — the limit is left alone there.
 *
 * Nothing here is a test; the assertions live in `1.6-mcp-stdio-client-tight.Test.php`.
 */

// ! Its own process, so it boots the framework itself — or, confined, loads the classes alone
//   and turns warnings into exceptions as Bootgly's error collector does
$mode = (string) ($_SERVER['argv'][4] ?? '');
if ($mode === 'confined' || $mode === 'blind') {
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

use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\CLI\MCP\Client;


$emit = function (array $payload): never {
   echo json_encode($payload), "\n";
   exit(0);
};

if ($mode !== 'blind' && (function_exists('posix_setrlimit') === false || is_dir('/proc/self/fd') === false)) {
   $emit(['skip' => 'ext-posix or /proc/self/fd is unavailable']);
}

// ! The parent's descriptors: a listening socket and 64 files, by device and inode
$free = (int) ($_SERVER['argv'][2] ?? 20);
$locale = '';
foreach (array_filter(explode(',', (string) ($_SERVER['argv'][3] ?? ''))) as $candidate) {
   // ? Taken and translating the system's errors (read from a failed open: `posix_strerror()`
   //   may be disabled, as it is for the client in the locale case)
   if (setlocale(LC_ALL, $candidate) !== false) {
      error_clear_last();
      @fopen('/nonexistent/bootgly-mcp-tight', 'r');
      if (str_ends_with((string) (error_get_last()['message'] ?? ''), 'No such file or directory') === false) {
         $locale = $candidate;
         break;
      }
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

// ! Soft = hard: `scandir` lists `.`, `..` and its own descriptor (blind: the limit stays)
$limit = 0;
if ($mode !== 'blind') {
   $limit = count((array) scandir('/proc/self/fd')) - 3 + $free;
   if (posix_setrlimit(POSIX_RLIMIT_NOFILE, $limit, $limit) === false) {
      $emit(['skip' => 'the open-files limit could not be lowered']);
   }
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
// @ Shell functions given for the server (`test` would stop the launcher's PATH walk)
try {
   $Functioned = new MCP_Client(new Client([basename(PHP_BINARY), $child, 'legacy'], environment: ['PATH' => '/nonexistent', 'BASH_FUNC_test%%' => '() { return 1; }'], timeout: 10), 'App', '1');
   $payload['functioned'] = $text($Functioned->call('pid'));
   $Functioned->close();
}
catch (Throwable $Throwable) {
   $payload['functioned'] = [$Throwable::class, $Throwable->getMessage()];
}
// @ A variable named like one of the launcher's own (`p`): the server gets it as given
try {
   $Named = new MCP_Client(new Client([basename(PHP_BINARY), $child, 'legacy'], environment: ['PATH' => '/nonexistent', 'p' => 'given'], timeout: 10), 'App', '1');
   $payload['kept'] = $text($Named->call('env', ['name' => 'p']));
   $Named->close();
}
catch (Throwable $Throwable) {
   $payload['kept'] = [$Throwable::class, $Throwable->getMessage()];
}
// @ A relative PATH entry: read from the child's directory, as `posix_spawnp()` reads it after the
//   change of directory — `bin/mcpprog` exists only beside the parent, so the next entry runs
if ($mode === '') {
   $root = Temporaries::reserve('mcp-tight');
   $cwd = (string) getcwd();
   $path = (string) getenv('PATH');
   try {
      foreach (["{$root}/parent/bin", "{$root}/system", "{$root}/child"] as $directory) {
         if (mkdir($directory, 0o700, true) === false) {
            throw new RuntimeException("cannot make {$directory}");
         }
      }
      foreach (['parent/bin' => 'parent', 'system' => 'system'] as $place => $mark) {
         $script = "{$root}/{$place}/mcpprog";
         $body = "#!/bin/sh\nMARK={$mark}; export MARK\nexec '" . PHP_BINARY . "' '{$child}' legacy\n";
         if (file_put_contents($script, $body) !== strlen($body) || chmod($script, 0o700) === false) {
            throw new RuntimeException("cannot write {$script}");
         }
      }
      chdir("{$root}/parent");
      putenv("PATH=bin:{$root}/system:{$path}");
      $Relative = new MCP_Client(new Client(['mcpprog'], directory: "{$root}/child", environment: ['PATH' => '/nonexistent'], timeout: 10), 'App', '1');
      $payload['relative'] = $text($Relative->call('env', ['name' => 'MARK']));
      $Relative->close();
   }
   catch (Throwable $Throwable) {
      $payload['relative'] = [$Throwable::class, $Throwable->getMessage()];
   }
   finally {
      chdir($cwd);
      putenv("PATH={$path}");
      @unlink("{$root}/parent/bin/mcpprog");
      @unlink("{$root}/system/mcpprog");
      foreach (["{$root}/parent/bin", "{$root}/parent", "{$root}/system", "{$root}/child", $root] as $directory) {
         @rmdir($directory);
      }
   }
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
$payload['soft'] = $mode === 'blind' ? null : (posix_getrlimit()['soft openfiles'] ?? null);

// :
$emit($payload);
