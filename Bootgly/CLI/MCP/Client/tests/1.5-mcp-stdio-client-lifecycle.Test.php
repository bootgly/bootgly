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


use const INF;
use const PHP_BINARY;
use const POSIX_RLIMIT_INFINITY;
use const POSIX_RLIMIT_NOFILE;
use function array_intersect;
use function assert;
use function count;
use function ctype_digit;
use function fclose;
use function file_exists;
use function fopen;
use function fstat;
use function function_exists;
use function glob;
use function hrtime;
use function intdiv;
use function is_array;
use function is_dir;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function ob_get_clean;
use function ob_start;
use function posix_getrlimit;
use function posix_kill;
use function posix_setrlimit;
use function print_r;
use function proc_get_status;
use function putenv;
use function realpath;
use function rmdir;
use function scandir;
use function str_contains;
use function str_repeat;
use function stream_socket_server;
use function sys_get_temp_dir;
use function touch;
use function unlink;
use function usleep;
use function var_dump;
use Closure;
use InvalidArgumentException;
use ReflectionProperty;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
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
      // ! A file a server leaves, waited for (10 seconds at most)
      $await = static function (string $file): void {
         for ($waits = 0; file_exists($file) === false && $waits < 10_000; $waits++) {
            usleep(1_000);
         }
      };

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
      // ! It answers before it exits: idle and gone only once it can be reaped
      $process = (new ReflectionProperty(Client::class, 'process'))->getValue($Transport);
      for ($waits = 0; proc_get_status($process)['running'] && $waits < 10_000; $waits++) {
         usleep(1_000);
      }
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
      //   (2) Dying child: stdin closed, then stdout, not reapable yet — on a request half
      //       read, so the next write hits EPIPE with the end of stdout (and noise before
      //       it) still unread;
      //   (3) Handshake confirms PHP booted & closed STDIN, then 2nd send hits EPIPE
      //       deterministically on every POSIX kernel regardless of pipe size: still-alive
      //       child closing only stdin, also with tight Exchange deadline.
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
      // ! A server that reads the beginning of a second request, writes `$output`, closes its input — and its
      //   output, when `$dying` — and stays. The Sink holds the client meanwhile, so the client's next write
      //   meets the closed pipe with all of that unread (before a request begins, stdout is read first)
      $server = <<<'PHP'
         [, $directory, $output, $dying] = $argv;
         fgets(STDIN);
         fwrite(STDOUT, "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{}}\n");
         fread(STDIN, 1);
         fwrite(STDERR, "held\n");
         for ($waits = 0; file_exists("{$directory}/held") === false && $waits < 10_000; $waits++) {
            usleep(1_000);
         }
         fwrite(STDOUT, $output);
         fclose(STDIN);
         if ($dying === '1') {
            fclose(STDOUT);
         }
         touch("{$directory}/closed");
         sleep(10);
         PHP;
      $halve = static function (string $output, bool $dying = false, null|Closure $Reporter = null) use ($server, $await): Client {
         $directory = Temporaries::reserve('mcp-client-half');

         return new Client(
            [PHP_BINARY, '-r', $server, '--', $directory, $output, $dying ? '1' : '0'],
            timeout: 5,
            Sink: static function () use ($directory, $await): void {
               touch("{$directory}/held");
               $await("{$directory}/closed");
               foreach (glob("{$directory}/*") ?: [] as $file) {
                  unlink($file);
               }
               rmdir($directory);
            },
            Reporter: $Reporter
         );
      };
      $short = '{"jsonrpc":"2.0","id":2,"method":"ping"}';
      // ! More than the pipe and the server's one read take
      $long = '{"jsonrpc":"2.0","id":2,"method":"ping","params":{"pad":"' . str_repeat('p', 2_097_152) . '"}}';
      foreach ([
         'is dying' => [$halve('', dying: true), $long, 'the server process exited'],
         'is dying, noise left on its stdout,' => [$halve("noise\n", dying: true), $long, 'the server process exited'],
         'closed only stdin while staying alive' => [
            new Client([PHP_BINARY, '-r', $handshake . 'sleep(10);'], timeout: 5),
            $short,
            'closed its input',
         ],
      ] as $label => [$Probe, $message, $expected]) {
         $Error = null;
         try {
            $Probe->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
            $Probe->send(new Exchange(message: $message, id: 2, revision: '2025-11-25'));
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
               && str_contains($Error->getMessage(), $expected),
            description: "a child that {$label} fails with '{$expected}' (got " . json_encode($Error?->getMessage()) . ')'
         );
      }

      // @ The watch over a child that closed only stdin ends at the call's deadline (15 ms), not at its own
      //   50 ms: the fastest of five, since a late scheduler can only lengthen a wait
      $Probe = new Client([PHP_BINARY, '-r', $handshake . 'sleep(10);'], timeout: 5);
      $fastest = INF;
      $Errors = [];
      for ($round = 0; $round < 5; $round++) {
         $started = 0;
         try {
            $Probe->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
            $started = (int) hrtime(true);
            $Probe->send(new Exchange(message: $short, id: 2, revision: '2025-11-25', deadline: $started + 15_000_000));
         }
         catch (Throwable $Throwable) {
            $Errors[] = $Throwable->getMessage();
            if (str_contains($Throwable->getMessage(), 'closed its input')) {
               $fastest = min($fastest, (hrtime(true) - $started) / 1e6);
            }
         }
      }
      $Probe->close();
      yield assert(
         assertion: $fastest < 45,
         description: "a child that closed only stdin fails a call within its tight 15 ms deadline (fastest {$fastest} ms, got " . json_encode($Errors) . ')'
      );

      // @ Reply / id:null refusal left unread in stdout before stdin EPIPE is preserved
      //   (written on a request half read; child stays alive so the rest of send(id:2) always
      //   hits EPIPE -> confirm(collect: true) -> returns $Refusal and lets the child go)
      $Probe = $halve('{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Too big"}}' . "\n");
      $Refusal = null;
      $Error = null;
      $pid = null;
      try {
         $Probe->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
         $Refusal = $Probe->send(new Exchange(message: $long, id: 2, revision: '2025-11-25'));
         $pid = $Probe->pid;
      }
      catch (Throwable $Throwable) {
         $Error = $Throwable;
      }
      finally {
         $Probe->close();
      }
      yield assert(
         assertion: $Error === null && $Refusal !== null && str_contains((string) $Refusal->message, '-32600') && $pid === 0,
         description: 'an id:null refusal written before stdin EPIPE/exit is returned instead of discarded, the child let go (' . json_encode([$Refusal?->message, $Error?->getMessage(), $pid]) . ')'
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
      $ClosingRep = $halve("not-json\n", Reporter: static function () use (&$ClosingRep): void {
         $ClosingRep?->close();
      });
      $RepError = null;
      try {
         $ClosingRep->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
         $ClosingRep->send(new Exchange(message: $long, id: 2, revision: '2025-11-25'));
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
      // ! Its stderr is written once the reply was read, and is in the pipe before the notification is sent
      $directory = Temporaries::reserve('mcp-client-notified');
      $ClosingNotif = new Client(
         [
            PHP_BINARY,
            '-r',
            'fgets(STDIN); fwrite(STDOUT, "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{}}\n"); '
               . 'for ($waits = 0; file_exists("{$argv[1]}/armed") === false && $waits < 10_000; $waits++) { usleep(1_000); } '
               . 'fwrite(STDERR, "boot\n"); touch("{$argv[1]}/booted"); while (fgets(STDIN) !== false) {}',
            '--',
            $directory
         ],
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
         touch("{$directory}/armed");
         $await("{$directory}/booted");
         $ClosingNotif->send(new Exchange(message: '{"jsonrpc":"2.0","method":"notifications/initialized"}', id: null, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $NotifError = $Throwable;
      }
      finally {
         $ClosingNotif->close();
         foreach (glob("{$directory}/*") ?: [] as $file) {
            unlink($file);
         }
         rmdir($directory);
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
