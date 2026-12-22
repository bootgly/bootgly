<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


/**
 * Child-process fixture of the MCP stdio client specs: a scripted MCP server
 * on stdin/stdout, written by hand so it can misbehave on purpose.
 *
 * `php child.php <modes> [directory]` — a comma-separated list, then where the files named below are
 * left:
 * - `stateless`: answers `server/discover` (else: `-32601`, the legacy era);
 * - `silent-probe`: never answers `server/discover`;
 * - `exit-probe`: exits when `server/discover` arrives;
 * - `flood`: writes 1 MiB to stderr before reading stdin;
 * - `stubborn`: ignores the end of stdin and `SIGTERM`;
 * - `farewell`: writes `farewell` to stderr past the end of stdin, then dies at once (`SIGKILL`);
 * - `ledger`: past the end of stdin, leaves the tool names called in the file `<pid>.calls`.
 *
 * Notifications with a side effect: `notifications/stall` writes to stderr and creates the file
 * `stalled`; once the next message begins to arrive, writes `bytes` bytes of a line that never ends
 * and creates the file `written`; only then reads that message. `notifications/blurt` writes a whole
 * line of `bytes` bytes at once and creates the file `written`. `notifications/chatter` writes lines
 * of `bytes` bytes that are not JSON, without a pause, until the next message arrives (20 seconds at
 * most).
 *
 * Tools (`tools/call`): `ping-first` (asks the client `ping` and
 * `sampling/createMessage`, then returns both answers), `slow` (`ms`
 * milliseconds, then answers), `die` (exits mid-call), `bye` (answers, then exits), `cancels` (the
 * `requestId`s cancelled so far), `env` (the variable `name`, or `(unset)`),
 * `size` (the length of `data`), `pid`, `cwd`, `endless` (200 KB of one line
 * that never ends, then 30 seconds of silence), `exact` (an answer line of exactly
 * `bytes` bytes, ended by `\r\n` when `crlf`, its `\n` 100 ms late when `split`), `twice` (two lines of `bytes` bytes, then
 * the answer, in one write; a server `ping` first when `ping`), `calls` (the tool names called
 * so far), `answered` (the ids of the client's answers read so far);
 * any other name returns its
 * arguments. Every answer is preceded by a progress notification.
 */

// !
$modes = explode(',', $argv[1] ?? '');
$directory = $argv[2] ?? '';
$has = static fn (string $mode): bool => in_array($mode, $modes, true);
$out = static function (array $message): void {
   fwrite(STDOUT, json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
   fflush(STDOUT);
};
$cancels = [];
$calls = [];
$answered = [];

// ? Misbehaviours before anything is read
if ($has('flood')) {
   fwrite(STDERR, str_repeat('e', 1_048_576));
}
if ($has('stubborn') && function_exists('pcntl_signal')) {
   pcntl_signal(SIGTERM, SIG_IGN);
}

// @@ One message per line
while (($line = fgets(STDIN)) !== false) {
   $message = json_decode($line, associative: true);
   if (is_array($message) === false) {
      continue;
   }
   // ? An answer of the client's (to a server request)
   if (isset($message['method']) === false) {
      $answered[] = $message['id'] ?? null;

      continue;
   }
   $method = $message['method'];
   $id = $message['id'] ?? null;
   $params = $message['params'] ?? [];

   if ($method === 'notifications/cancelled') {
      $cancels[] = $params['requestId'] ?? null;

      continue;
   }
   if ($method === 'notifications/stall') {
      fwrite(STDERR, "stalled\n");
      touch("{$directory}/stalled");
      // ! Not one byte of the next message is read before the line is out
      $Read = [STDIN];
      $Write = null;
      $Except = null;
      stream_select($Read, $Write, $Except, 10);
      fwrite(STDOUT, str_repeat('s', (int) ($params['bytes'] ?? 0)));
      fflush(STDOUT);
      touch("{$directory}/written");

      continue;
   }
   if ($method === 'notifications/blurt') {
      fwrite(STDOUT, str_repeat('b', (int) ($params['bytes'] ?? 0)) . "\n");
      fflush(STDOUT);
      touch("{$directory}/written");

      continue;
   }
   if ($method === 'notifications/chatter') {
      $deadline = hrtime(true) + 20_000_000_000;
      // @@ The pipe stays full: what the client reads is replaced at once
      do {
         fwrite(STDOUT, str_repeat('c', (int) ($params['bytes'] ?? 0)) . "\n");
         $Read = [STDIN];
         $Write = null;
         $Except = null;
      } while (stream_select($Read, $Write, $Except, 0) === 0 && hrtime(true) < $deadline);

      continue;
   }
   if ($id === null) {
      continue;
   }

   switch ($method) {
      case 'server/discover':
         if ($has('exit-probe')) {
            exit(3);
         }
         if ($has('silent-probe')) {
            break;
         }
         $out($has('stateless')
            ? ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['resultType' => 'complete', 'supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]]]
            : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']]);
         break;
      case 'initialize':
         $opened = true;
         $out(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'protocolVersion' => $params['protocolVersion'] ?? '2025-11-25',
            'capabilities' => ['tools' => new stdClass],
            'serverInfo' => ['name' => 'Child', 'version' => '1']
         ]]);
         break;
      case 'tools/list':
         $out(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]]]]);
         break;
      case 'tools/call':
         $name = $params['name'] ?? '';
         $arguments = $params['arguments'] ?? [];
         $calls[] = $name;
         $out(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progressToken' => 1, 'progress' => 0]]);

         switch ($name) {
            case 'ping-first':
               $out(['jsonrpc' => '2.0', 'id' => 'srv-1', 'method' => 'ping']);
               $out(['jsonrpc' => '2.0', 'id' => 'srv-2', 'method' => 'sampling/createMessage', 'params' => new stdClass]);
               $answers = [];
               while (count($answers) < 2 && ($reply = fgets(STDIN)) !== false) {
                  $answer = json_decode($reply, associative: true);
                  if (is_array($answer) && isset($answer['method']) === false) {
                     $answers[] = $answer;
                  }
               }
               $text = json_encode($answers, JSON_UNESCAPED_SLASHES);
               break;
            case 'descriptors':
               // (the device and inode of every descriptor above 2 this process holds)
               $held = [];
               foreach (scandir('/dev/fd') ?: [] as $entry) {
                  if (ctype_digit($entry) && (int) $entry > 2) {
                     $Stream = @fopen("php://fd/{$entry}", 'r');
                     $stat = $Stream === false ? false : @fstat($Stream);
                     if ($stat !== false) {
                        $held[] = "{$stat['dev']}:{$stat['ino']}";
                     }
                  }
               }
               $text = json_encode($held);
               break;
            case 'opened':
               // (whether this process was sent `initialize`)
               $text = isset($opened) ? 'yes' : 'no';
               break;
            case 'slow':
               usleep((int) ($arguments['ms'] ?? 0) * 1000);
               $text = 'slow';
               break;
            case 'die':
               exit(4);
            case 'bye':
               $out(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => 'bye']]]]);
               exit(0);
            case 'cancels':
               $text = json_encode($cancels);
               break;
            case 'env':
               $value = getenv((string) ($arguments['name'] ?? ''));
               $text = $value === false ? '(unset)' : $value;
               break;
            case 'size':
               $text = (string) strlen((string) ($arguments['data'] ?? ''));
               break;
            case 'pid':
               $text = (string) getmypid();
               break;
            case 'cwd':
               $text = (string) getcwd();
               break;
            case 'exact':
               // (the whole answer line padded to `bytes`, its line break excluded)
               $answer = ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => '']]]];
               $pad = (int) ($arguments['bytes'] ?? 0) - strlen(json_encode($answer, JSON_UNESCAPED_SLASHES));
               $answer['result']['content'][0]['text'] = str_repeat('y', max(0, $pad));
               $line = json_encode($answer, JSON_UNESCAPED_SLASHES);
               // ? `split`: the `\r` with the line, its `\n` 100 ms later
               if (empty($arguments['crlf']) === false && empty($arguments['split']) === false) {
                  fwrite(STDOUT, "{$line}\r");
                  fflush(STDOUT);
                  usleep(100_000);
                  fwrite(STDOUT, "\n");
               }
               else {
                  fwrite(STDOUT, $line . (empty($arguments['crlf']) ? "\n" : "\r\n"));
               }
               fflush(STDOUT);
               continue 3;
            case 'twice':
               // (one write under PIPE_BUF, so the client reads the three lines at once)
               $long = str_repeat('z', (int) ($arguments['bytes'] ?? 0));
               $answer = ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => 'twice']]]];
               $ping = empty($arguments['ping']) ? '' : '{"jsonrpc":"2.0","id":"srv-9","method":"ping"}' . "\n";
               fwrite(STDOUT, "{$ping}{$long}\n{$long}\n" . json_encode($answer, JSON_UNESCAPED_SLASHES) . "\n");
               fflush(STDOUT);
               continue 3;
            case 'calls':
               $text = json_encode($calls);
               break;
            case 'answered':
               $text = json_encode($answered);
               break;
            case 'endless':
               fwrite(STDOUT, str_repeat('x', 204_800));
               fflush(STDOUT);
               sleep(30);
               exit(0);
            default:
               $text = json_encode($arguments, JSON_UNESCAPED_SLASHES);
         }

         $result = ['content' => [['type' => 'text', 'text' => $text]]];
         if ($has('stateless')) {
            $result = ['resultType' => 'complete'] + $result;
         }
         $out(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
         break;
      default:
         $out(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']]);
   }
}

// ? Past the end of stdin: the tools called, for whoever waits for the file (whole once it has its name)
if ($has('ledger')) {
   $pid = getmypid();
   file_put_contents("{$directory}/{$pid}.new", json_encode($calls));
   rename("{$directory}/{$pid}.new", "{$directory}/{$pid}.calls");
}
// ? Past the end of stdin: last words on stderr, then the exit
if ($has('farewell')) {
   fwrite(STDERR, "farewell\n");
   // ! Gone at once: no shutdown for the client to read through
   if (function_exists('posix_kill')) {
      posix_kill(getmypid(), 9);
   }
}
// ? Past the end of stdin: a stubborn child stays
if ($has('stubborn')) {
   // @@
   while (true) {
      sleep(1);
   }
}
