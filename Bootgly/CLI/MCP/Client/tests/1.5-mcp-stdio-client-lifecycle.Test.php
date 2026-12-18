<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP\Client;


use const PHP_BINARY;
use const POSIX_RLIMIT_INFINITY;
use const POSIX_RLIMIT_NOFILE;
use function array_intersect;
use function assert;
use function count;
use function ctype_digit;
use function fclose;
use function fopen;
use function fstat;
use function function_exists;
use function hrtime;
use function intdiv;
use function is_array;
use function is_dir;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function ob_get_clean;
use function ob_start;
use function posix_getrlimit;
use function posix_kill;
use function posix_setrlimit;
use function print_r;
use function putenv;
use function realpath;
use function scandir;
use function str_contains;
use function stream_socket_server;
use function sys_get_temp_dir;
use function usleep;
use function var_dump;
use InvalidArgumentException;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\CLI\MCP\Client;


/**
 * The child's life: one killed mid-call fails that call and the next starts
 * a new child (and session), and one that exited while idle is started
 * again for the next message, in a new session; `unset()` of the last reference stops it; one
 * that ignores the end of stdin (and `SIGTERM`) is killed. Its environment is
 * the allowlist plus what was given — a parent variable is absent unless
 * passed or `inherit` is on; the parent's open sockets and files never reach
 * it; the working directory is the one given. The
 * construction is checked, and the given environment stays out of dumps.
 */
return new Test(
   description: 'CLI\MCP\Client: child lifecycle, environment, construction and redaction',
   test: function () {
      // !
      $child = __DIR__ . '/child.php';
      $alive = static fn (int $pid): bool => $pid > 0 && (function_exists('posix_kill') ? posix_kill($pid, 0) : is_dir("/proc/{$pid}"));
      $text = static fn (array $result): null|string => $result['content'][0]['text'] ?? null;

      // @ Killed mid-call
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10);
      $Client = new MCP_Client($Transport, 'App', '1');
      $first = (int) $text($Client->call('pid'));
      $Failure = null;
      try {
         $Client->call('die');
      }
      catch (Throwable $Throwable) {
         $Failure = $Throwable;
      }
      $second = (int) $text($Client->call('pid'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Transport && $second > 0 && $second !== $first
            && $alive($first) === false,
         description: "a child killed mid-call fails that call; the next starts a new child ({$first} → {$second})"
      );

      // @ Exited while idle: the next message starts a new child, after a new `initialize`
      $Client->call('bye');
      usleep(200_000);
      $Failure = null;
      $third = 0;
      $opened = '';
      try {
         $third = (int) $text($Client->call('pid'));
         $opened = $text($Client->call('opened'));
      }
      catch (Throwable $Throwable) {
         $Failure = $Throwable;
      }
      yield assert(
         assertion: $Failure === null && $third > 0 && $third !== $second && $opened === 'yes',
         description: "a child that exited while idle is started again for the next message, in a new session ({$second} → {$third}, initialize: {$opened})"
      );

      // @ unset() stops the child
      $pid = $Transport->pid;
      unset($Client, $Transport);
      yield assert(
         assertion: $pid > 0 && $alive($pid) === false,
         description: "unset() of the last reference stops the child ({$pid})"
      );

      // @ A child that ignores the end of stdin and SIGTERM
      $Transport = new Client([PHP_BINARY, $child, 'stubborn'], timeout: 10);
      $Client = new MCP_Client($Transport, 'App', '1');
      $Client->call('echo');
      $pid = $Transport->pid;
      $started = hrtime(true);
      $Client->close();
      $elapsed = (hrtime(true) - $started) / 1e9;
      yield assert(
         assertion: $alive($pid) === false && $elapsed < 4 * Client::GRACE + 1,
         description: "a child that ignores the end of stdin is killed ({$elapsed}s)"
      );

      // @ Stdin EPIPE vs process exit (pipe-buffer-size independent):
      //   (1) Immediate exit before write completes;
      //   (2) Handshake confirms PHP booted & closed STDIN, then 2nd send hits
      //       EPIPE deterministically on every POSIX kernel regardless of pipe size
      //       (dying child, dying child emitting stdout noise before exit, and
      //       still-alive child closing only stdin with tight Exchange deadline).
      $Probe = new Client(['/bin/sh', '-c', 'exit 127'], timeout: 5);
      $Error = null;
      try {
         $Probe->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $Error = $Throwable;
      }
      finally {
         $Probe->close();
      }
      yield assert(
         assertion: $Error instanceof Failure
            && $Error->kind === Kinds::Transport
            && str_contains($Error->getMessage(), 'the server process exited'),
         description: "a child that exited immediately fails with 'the server process exited' (got " . json_encode($Error?->getMessage()) . ')'
      );

      $handshake = 'fgets(STDIN); fclose(STDIN); fwrite(STDOUT, "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{}}\n"); fflush(STDOUT); ';
      // ! Exact 65_536-byte reply fills Client::send()'s single fread(65_536) so
      //   trailing stdout bytes stay unread in the kernel pipe until the 2nd send()
      $fullHandshake = 'fgets(STDIN); fclose(STDIN); $p = "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"p\":\""; $s = "\"}}\n"; fwrite(STDOUT, $p . str_repeat("a", 65536 - strlen($p) - strlen($s)) . $s); ';
      foreach ([
         'closed stdin right before exiting' => [
            [PHP_BINARY, '-r', $handshake . 'usleep(5000); exit(127);'],
            'the server process exited',
            null,
         ],
         'closed stdin, wrote stdout noise, then exited' => [
            [PHP_BINARY, '-r', $fullHandshake . 'fwrite(STDOUT, "noise\n"); fflush(STDOUT); usleep(5000); exit(127);'],
            'the server process exited',
            null,
         ],
         'closed only stdin while staying alive' => [
            [PHP_BINARY, '-r', $handshake . 'sleep(10);'],
            'closed its input',
            null,
         ],
         'closed only stdin with a tight 15 ms deadline' => [
            [PHP_BINARY, '-r', $handshake . 'sleep(10);'],
            'closed its input',
            15_000_000,
         ],
      ] as $label => [$command, $expected, $budgetNs]) {
         $Probe = new Client($command, timeout: 5);
         $Error = null;
         $elapsedMs = 0;
         try {
            $Probe->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
            $started = (int) hrtime(true);
            $deadline = $budgetNs !== null ? $started + $budgetNs : null;
            $Probe->send(new Exchange(message: '{"jsonrpc":"2.0","id":2,"method":"ping"}', id: 2, revision: '2025-11-25', deadline: $deadline));
         }
         catch (Throwable $Throwable) {
            $Error = $Throwable;
            $elapsedMs = isset($started) ? intdiv((int) hrtime(true) - $started, 1_000_000) : 0;
         }
         finally {
            $Probe->close();
         }
         $bounded = $budgetNs === null || $elapsedMs < 45;
         yield assert(
            assertion: $Error instanceof Failure
               && $Error->kind === Kinds::Transport
               && str_contains($Error->getMessage(), $expected)
               && $bounded,
            description: "a child that {$label} fails with '{$expected}' (got " . json_encode([$Error?->getMessage(), $elapsedMs]) . ')'
         );
      }

      // @ Reply / id:null refusal left unread in stdout before stdin EPIPE is preserved
      //   (65_536-byte id:1 reply keeps the refusal in the kernel pipe; child stays alive
      //   so send(id:2) always hits EPIPE -> confirm(collect: true) -> returns $Refusal)
      $Probe = new Client([
         PHP_BINARY,
         '-r',
         $fullHandshake . 'fwrite(STDOUT, "{\"jsonrpc\":\"2.0\",\"id\":null,\"error\":{\"code\":-32600,\"message\":\"Too big\"}}\n"); fflush(STDOUT); sleep(10);',
      ], timeout: 5);
      $Refusal = null;
      $Error = null;
      try {
         $Probe->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
         $Refusal = $Probe->send(new Exchange(message: '{"jsonrpc":"2.0","id":2,"method":"ping"}', id: 2, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $Error = $Throwable;
      }
      finally {
         $Probe->close();
      }
      yield assert(
         assertion: $Error === null && $Refusal !== null && str_contains((string) $Refusal->message, '-32600'),
         description: 'an id:null refusal written before stdin EPIPE/exit is returned instead of discarded (' . json_encode([$Refusal?->message, $Error?->getMessage()]) . ')'
      );

      // @ Re-entrant Sink / Reporter closing (or restarting) the transport during send():
      //   clean Transport Failure on requests, no uncaught ValueError or hang,
      //   and notifications written before Sink close still return Reply
      $ClosingReq = null;
      $ClosingReq = new Client(
         [PHP_BINARY, '-r', 'fgets(STDIN); fwrite(STDERR, "closing\n"); fflush(STDERR); while (fgets(STDIN) !== false) {}'],
         timeout: 5,
         Sink: static function () use (&$ClosingReq): void {
            $ClosingReq?->close();
         }
      );
      $CloseError = null;
      try {
         $ClosingReq->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $CloseError = $Throwable;
      }
      finally {
         $ClosingReq->close();
      }
      yield assert(
         assertion: $CloseError instanceof Failure
            && $CloseError->kind === Kinds::Transport
            && str_contains($CloseError->getMessage(), 'was closed'),
         description: 'a Sink calling close() during a request fails cleanly with Transport Failure (got ' . json_encode([$CloseError !== null ? $CloseError::class : null, $CloseError?->getMessage()]) . ')'
      );

      $ClosingRep = null;
      $ClosingRep = new Client(
         [PHP_BINARY, '-r', $fullHandshake . 'fwrite(STDOUT, "not-json\n"); fflush(STDOUT); sleep(10);'],
         timeout: 5,
         Reporter: static function () use (&$ClosingRep): void {
            $ClosingRep?->close();
         }
      );
      $RepError = null;
      try {
         $ClosingRep->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
         $ClosingRep->send(new Exchange(message: '{"jsonrpc":"2.0","id":2,"method":"ping"}', id: 2, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $RepError = $Throwable;
      }
      finally {
         $ClosingRep->close();
      }
      yield assert(
         assertion: $RepError instanceof Failure
            && $RepError->kind === Kinds::Transport
            && str_contains($RepError->getMessage(), 'was closed'),
         description: 'a Reporter calling close() during EPIPE stdout recovery fails cleanly with Transport Failure (got ' . json_encode([$RepError !== null ? $RepError::class : null, $RepError?->getMessage()]) . ')'
      );

      $Restarting = null;
      $restarted = false;
      $innerReply = null;
      $Restarting = new Client(
         [PHP_BINARY, '-r', '$l = fgets(STDIN); if (str_contains((string) $l, "outer")) { fwrite(STDERR, "swap\n"); fflush(STDERR); while (fgets(STDIN) !== false) {} } else { fwrite(STDOUT, "{\"jsonrpc\":\"2.0\",\"id\":9,\"result\":{}}\n"); fflush(STDOUT); }'],
         timeout: 5,
         Sink: static function () use (&$Restarting, &$restarted, &$innerReply): void {
            if ($restarted) {
               return;
            }
            $restarted = true;
            $Restarting?->close();
            $innerReply = $Restarting?->send(new Exchange(message: '{"jsonrpc":"2.0","id":9,"method":"inner"}', id: 9, revision: '2025-11-25'));
         }
      );
      $SwapError = null;
      $swapStarted = (int) hrtime(true);
      try {
         $Restarting->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"outer"}', id: 1, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $SwapError = $Throwable;
      }
      finally {
         $Restarting->close();
      }
      $swapMs = intdiv((int) hrtime(true) - $swapStarted, 1_000_000);
      yield assert(
         assertion: $innerReply !== null
            && str_contains((string) $innerReply->message, '"id":9')
            && $SwapError instanceof Failure
            && $SwapError->kind === Kinds::Transport
            && str_contains($SwapError->getMessage(), 'was closed')
            && $swapMs < 2000,
         description: 'a Sink closing and restarting the transport fails the outer request immediately without hanging (' . json_encode([$innerReply?->message, $SwapError?->getMessage(), $swapMs]) . ')'
      );

      $ClosingNotif = null;
      $armNotifClose = false;
      $sinkClosed = false;
      $ClosingNotif = new Client(
         [PHP_BINARY, '-r', 'fgets(STDIN); fwrite(STDOUT, "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{}}\n"); fflush(STDOUT); usleep(10_000); fwrite(STDERR, "boot\n"); fflush(STDERR); while (fgets(STDIN) !== false) {}'],
         timeout: 5,
         Sink: static function () use (&$ClosingNotif, &$armNotifClose, &$sinkClosed): void {
            if ($armNotifClose) {
               $sinkClosed = true;
               $ClosingNotif?->close();
            }
         }
      );
      $NotifError = null;
      try {
         $ClosingNotif->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
         $armNotifClose = true;
         usleep(120_000);
         $ClosingNotif->send(new Exchange(message: '{"jsonrpc":"2.0","method":"notifications/initialized"}', id: null, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $NotifError = $Throwable;
      }
      finally {
         $ClosingNotif->close();
      }
      yield assert(
         assertion: $NotifError === null && $sinkClosed === true && $ClosingNotif->pid === 0,
         description: 'a notification written before a Sink closes the transport still completes cleanly (got ' . json_encode([$NotifError !== null ? $NotifError::class : null, $NotifError?->getMessage(), $sinkClosed, $ClosingNotif->pid]) . ')'
      );

      // @ The environment
      putenv('BOOTGLY_MCP_CLIENT_PARENT=from-parent');
      try {
         $Isolated = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], timeout: 10), 'App', '1');
         $Given = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], environment: ['BOOTGLY_MCP_CLIENT_PARENT' => 'given'], timeout: 10), 'App', '1');
         $Inherited = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], inherit: true, timeout: 10), 'App', '1');
         $isolated = $text($Isolated->call('env', ['name' => 'BOOTGLY_MCP_CLIENT_PARENT']));
         $path = $text($Isolated->call('env', ['name' => 'PATH']));
         $given = $text($Given->call('env', ['name' => 'BOOTGLY_MCP_CLIENT_PARENT']));
         $inherited = $text($Inherited->call('env', ['name' => 'BOOTGLY_MCP_CLIENT_PARENT']));
      }
      finally {
         putenv('BOOTGLY_MCP_CLIENT_PARENT');
      }
      yield assert(
         assertion: $isolated === '(unset)' && $path !== '(unset)' && $given === 'given' && $inherited === 'from-parent',
         description: "a parent variable is absent unless given or inherited; PATH passes (got {$isolated}, {$given}, {$inherited})"
      );
      $Isolated->close();
      $Given->close();
      $Inherited->close();

      // @ The parent's descriptors never reach the child (by device and inode)
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      $Opened = fopen(__FILE__, 'r');
      $mine = [];
      foreach ([$Listener, $Opened] as $Stream) {
         $stat = $Stream === false ? false : fstat($Stream);
         if ($stat !== false) {
            $mine[] = "{$stat['dev']}:{$stat['ino']}";
         }
      }
      $Held = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], timeout: 10), 'App', '1');
      $held = json_decode((string) $text($Held->call('descriptors')), associative: true);
      unset($Held);
      if ($Listener !== false) {
         fclose($Listener);
      }
      if ($Opened !== false) {
         fclose($Opened);
      }
      yield assert(
         assertion: count($mine) === 2 && is_array($held) && array_intersect($mine, $held) === [],
         description: "the parent's listening socket and open file never reach the child (" . json_encode([$mine, $held]) . ')'
      );

      // @ A low soft open-files limit: the start finds room for the mapping
      //   (raised by exactly that, within the hard limit, for the moment), the
      //   limit restored; with no room left for its 3 pipes (6 descriptors) it
      //   fails at once, as a start with nothing mapped would
      if (function_exists('posix_setrlimit') && is_dir('/proc/self/fd')) {
         $limits = posix_getrlimit();
         $hard = is_int($limits['hard openfiles'] ?? null) ? $limits['hard openfiles'] : POSIX_RLIMIT_INFINITY;
         $Files = [];
         for ($index = 0; $index < 64; $index++) {
            $Files[] = fopen(__FILE__, 'r');
         }
         // ! `scandir` lists `.`, `..` and its own descriptor
         $open = count((array) scandir('/proc/self/fd')) - 3;
         $Results = [];
         foreach ([11, 3] as $free) {
            $started = null;
            $after = null;
            $lowered = $open + $free;
            if (is_int($limits['soft openfiles'] ?? null) && posix_setrlimit(POSIX_RLIMIT_NOFILE, $lowered, $hard)) {
               try {
                  $Tight = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], timeout: 10), 'App', '1');
                  $started = $text($Tight->call('pid'));
                  $Tight->close();
               }
               catch (Throwable $Throwable) {
                  $started = $Throwable->getMessage();
               }
               finally {
                  $after = posix_getrlimit()['soft openfiles'] ?? null;
                  posix_setrlimit(POSIX_RLIMIT_NOFILE, $limits['soft openfiles'], $hard);
               }
            }
            $Results[$free] = [$started, $after, $lowered];
         }
         foreach ($Files as $File) {
            if ($File !== false) {
               fclose($File);
            }
         }
         [$started, $after, $lowered] = $Results[11];
         yield assert(
            assertion: is_string($started) && ctype_digit($started) && $after === $lowered,
            description: 'under a soft open-files limit with no room for the mapping, the server starts and the limit is restored ('
               . json_encode($Results[11]) . ')'
         );
         [$started, $after, $lowered] = $Results[3];
         yield assert(
            assertion: is_string($started)
               && str_contains($started, 'could not start')
               && str_contains($started, 'raise the open-files limit')
               && $after === $lowered,
            description: 'with no room left for its pipes, the start fails at once, naming the soft limit, and the limit is restored ('
               . json_encode($Results[3]) . ')'
         );
      }

      // @ A parent holding descriptors past `FD_SETSIZE`: the server's pipes
      //   cannot be waited on — the call fails at once, naming it, instead of
      //   spinning to the deadline
      $limits = function_exists('posix_setrlimit') ? posix_getrlimit() : false;
      $hard = is_array($limits) ? ($limits['hard openfiles'] ?? null) : null;
      // ! Room for 1060 more descriptors whatever the runner holds
      $crowd = max(1200, count((array) scandir('/proc/self/fd')) + 1100);
      if (is_array($limits) && is_int($limits['soft openfiles'] ?? null) && ($hard === 'unlimited' || (is_int($hard) && $hard >= $crowd))) {
         $hard = is_int($hard) ? $hard : POSIX_RLIMIT_INFINITY;
         $failure = null;
         $elapsed = 0;
         $Files = [];
         if (posix_setrlimit(POSIX_RLIMIT_NOFILE, $crowd, $hard)) {
            try {
               for ($index = 0; $index < 1060; $index++) {
                  $Files[] = fopen(__FILE__, 'r');
               }
               $Crowded = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], timeout: 10), 'App', '1');
               $started = hrtime(true);
               try {
                  $Crowded->call('pid');
               }
               catch (Throwable $Throwable) {
                  $failure = $Throwable;
               }
               $elapsed = intdiv(hrtime(true) - $started, 1_000_000);
               $Crowded->close();
            }
            finally {
               foreach ($Files as $File) {
                  if ($File !== false) {
                     fclose($File);
                  }
               }
               posix_setrlimit(POSIX_RLIMIT_NOFILE, $limits['soft openfiles'], $hard);
            }
         }
         yield assert(
            assertion: $failure instanceof Failure
               && $failure->kind === Kinds::Transport
               && str_contains($failure->getMessage(), 'FD_SETSIZE')
               && $elapsed < 5000,
            description: 'pipes numbered past FD_SETSIZE fail the call at once, naming it ('
               . json_encode([$failure?->getMessage(), $elapsed]) . ')'
         );
      }

      // @ The working directory
      $directory = (string) realpath(sys_get_temp_dir());
      $Client = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], directory: $directory, timeout: 10), 'App', '1');
      $cwd = $text($Client->call('cwd'));
      $Client->close();
      yield assert(
         assertion: $cwd === $directory,
         description: "the child runs in the directory given (got {$cwd})"
      );

      // @@ The construction
      foreach ([
         'an empty command' => static fn () => new Client([]),
         'a command that is not a list' => static fn () => new Client(['a' => PHP_BINARY]),
         'an argument that is not a string' => static fn () => new Client([PHP_BINARY, 1]),
         'a zero timeout' => static fn () => new Client([PHP_BINARY], timeout: 0),
         'a zero line bound' => static fn () => new Client([PHP_BINARY], line: 0)
      ] as $case => $Build) {
         $Thrown = null;
         try {
            $Build();
         }
         catch (Throwable $Throwable) {
            $Thrown = $Throwable;
         }
         yield assert(
            assertion: $Thrown instanceof InvalidArgumentException,
            description: "{$case} is refused"
         );
      }

      // @ The given environment stays out of dumps
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], environment: ['API_TOKEN' => 'sk-bootgly-secret-1']);
      ob_start();
      var_dump($Transport);
      print_r($Transport);
      $dump = (string) ob_get_clean();
      yield assert(
         assertion: str_contains($dump, 'sk-bootgly-secret-1') === false && str_contains($dump, 'environment'),
         description: 'the given environment is masked in var_dump and print_r'
      );
   }
);
