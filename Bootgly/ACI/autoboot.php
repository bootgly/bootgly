<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Metrics\Counter;
use Bootgly\ACI\Process\Descendants;
use Bootgly\ACI\Process\Interpreter;
use Bootgly\ACI\Tests\Temporaries;

// ! The agent-output wrapper launches the real test runner as a child. Give
// that child its own POSIX session before any process-control suite boots, so
// a test-owned daemon's group signal cannot terminate the outer JSON collector.
if (
   getenv('BOOTGLY_AGENT_STDOUT_REDIRECTED') === '1'
   && function_exists('posix_setsid')
) {
   @posix_setsid();
}

// @ Agent-mode stdout redirection for `bootgly test`
// When an AI agent drives `bootgly test`, the consumer expects a single JSON
// document on stdout — nothing else. We can't reliably silence every
// fwrite(STDOUT) performed by CLI destructors or by child processes spawned
// by E2E tests, so we reopen fd 1 onto a pipe at the process level before
// the PHP app boots. The parent process drains the pipe and emits only the
// last valid JSON document (the one produced by Results::encode()).
// This file is included from inside Bootgly::autoboot(), where $argv is not
// in scope — CLI arguments come from the $_SERVER superglobal instead.
// Help requests (--help/-h) print raw text for the caller, so they bypass
// the redirection — like the `benchmark` subcommand already does.
// Only a Bootgly launcher owns `test`: a Composer consumer's own script that
// takes `test` as its first argument is left alone (never re-run twice).
$arguments = (array) ($_SERVER['argv'] ?? []);
$launcher = get_included_files()[0] ?? '';
if (
   PHP_SAPI === 'cli'
   && defined('BOOTGLY_ROOT_DIR')
   && ($launcher === BOOTGLY_ROOT_DIR . 'bootgly' || $launcher === BOOTGLY_WORKING_DIR . 'bootgly')
   && ($arguments[1] ?? null) === 'test'
   && ($arguments[2] ?? null) !== 'benchmark'
   && in_array('--help', $arguments, true) === false
   && in_array('-h', $arguments, true) === false
   && getenv('BOOTGLY_AGENT_STDOUT_REDIRECTED') !== '1'
   && (string) getenv('BOOTGLY_TEST_WORKER') === ''
   && (string) getenv('BOOTGLY_TEST_WORKER_SOCKET') === ''
   && (string) getenv('BOOTGLY_TEST_ISOLATE_DIR') === ''
   && (string) getenv('BOOTGLY_TEST_ISOLATE_TOKEN') === ''
) {
   // ! This list mirrors Bootgly\API\Environment\Agent::detect(), which the
   // child uses to decide whether to emit the JSON document. It is duplicated
   // rather than shared because ACI must not depend on API — but the two
   // PREDICATES have to agree, or the wrapper hijacks stdout for a child that
   // never produces a document. `AI_AGENT` therefore needs a non-empty trimmed
   // value (`AI_AGENT=` blanks a variable for one command and means "no"),
   // while the vendor markers count as present whatever they hold.
   $agentDetected = false;
   $aiAgent = getenv('AI_AGENT');
   if (is_string($aiAgent) && trim($aiAgent) !== '') {
      $agentDetected = true;
   }
   if (!$agentDetected) {
      $agentEnvVars = [
         'AMP_CURRENT_THREAD_ID',
         'ANTIGRAVITY_AGENT',
         'AUGMENT_AGENT',
         'CLAUDECODE',
         'CLAUDE_CODE',
         'CODEX_SANDBOX',
         'CODEX_THREAD_ID',
         'COPILOT_CLI',
         'CURSOR_AGENT',
         'GEMINI_CLI',
         'OPENCODE_CLIENT',
         'OPENCODE',
         'REPL_ID',
      ];
      foreach ($agentEnvVars as $var) {
         if (getenv($var) !== false) {
            $agentDetected = true;
            break;
         }
      }
   }
   if (!$agentDetected && file_exists('/opt/.devin')) {
      $agentDetected = true;
   }

   // ? Re-invoke the active CLI entry script — run standalone, this bootstrap
   //   fragment is a no-op, so the child must boot the real `bootgly` entry.
   $entry = $_SERVER['SCRIPT_FILENAME'] ?? ($arguments[0] ?? '');
   $entry = is_string($entry) && $entry !== '' ? realpath($entry) : false;

   if ($agentDetected && $entry !== false && is_file($entry) && function_exists('proc_open')) {
      $descriptors = [
         0 => STDIN,
         1 => ['pipe', 'w'],
         2 => STDERR,
      ];
      $env = getenv();
      $env['BOOTGLY_AGENT_STDOUT_REDIRECTED'] = '1';

      // ! Interpreter options — the CLI SAPI consumes `-d`, `-n` and `-c`
      // before $_SERVER['argv'] exists, so re-invoking from argv alone DROPPED
      // them and handed the child a different runtime than the caller asked
      // for. `php -d opcache.enable_cli=0 bootgly test <n> --coverage-driver=native`
      // is the canonical victim: the child lost the flag and died on the
      // driver's own precondition. Recover them from the real command line
      // where the platform exposes it; elsewhere this is a no-op.
      $options = Interpreter::inspect();

      $self = [PHP_BINARY, ...$options, $entry];
      foreach (array_slice($arguments, 1) as $arg) {
         // ! argv holds strings only
         if (is_string($arg)) {
            $self[] = $arg;
         }
      }

      // ! The runner is in a session of its own, so no signal of a group reaches
      //   it: one that ends this process alone would leave the run behind, with
      //   every suite, server and port. Trapped before the runner exists, passed
      //   on to it below. One that the caller ignores ends no run: `nohup`, or a
      //   job in the background of a script, which a Ctrl+C is not for.
      $received = 0;
      $trapped = [];
      $Descendants = null;
      if (function_exists('pcntl_signal') && function_exists('posix_kill')) {
         // ! PHP put a handler of its own over what it inherited, and tells it to
         //   nobody: a fork that sends the signal to itself survives an ignored one
         $probes = [];
         foreach ([SIGHUP, SIGINT, SIGTERM] as $signal) {
            $probes[$signal] = @pcntl_fork();
            if ($probes[$signal] === 0) {
               posix_kill((int) getmypid(), $signal);
               posix_kill((int) getmypid(), SIGKILL);
            }
         }
         $ignored = [];
         foreach ($probes as $signal => $probe) {
            $ignored[$signal] = $probe > 0
               && pcntl_waitpid($probe, $status) === $probe
               && pcntl_wtermsig($status) === SIGKILL;
         }
         // ! A shell ignores it with the other one. No probe: it would dump a core
         $ignored[SIGQUIT] = $ignored[SIGINT];

         foreach ($ignored as $signal => $inherited) {
            if ($inherited) {
               continue;
            }
            $trapped[] = $signal;
            pcntl_signal($signal, static function (int $signal) use (&$received): void {
               $received = $signal;
            });
         }
         try {
            // ! What the run leaves is found by this mark, even out of its session
            $marked = Temporaries::reserve('launcher');
            $Descendants = new Descendants("{$marked}/mark");
            $Descendants->open();
            if ($Descendants->Stream !== null) {
               $descriptors[7] = $Descendants->Stream;
            }
         }
         catch (RuntimeException) {
            // ... Without a mark, only the group of the runner is known
         }
      }

      $proc = proc_open($self, $descriptors, $pipes, null, $env);
      // ! From here on, only the run has the mark
      $Descendants?->close();
      if (is_resource($proc)) {
         // ! Only the end of the runner ends this loop, or a signal it does not
         // answer. On a non-blocking stream `fread()` returns '' long before
         // EOF, and letting '' end the loop would drop everything the child had
         // not written yet — the JSON document included, since it is written
         // last. A blocking `fread()` would start again after a signal and never
         // let its handler run: the wait is in the select.
         stream_set_blocking($pipes[1], false);

         $state = proc_get_status($proc);
         $PID = $state['pid'];
         $running = $state['running'];
         $sent = 0;
         $deadline = 0.0;

         // ! The output of a run has no limit, and this process has one: only the
         //   results document stays, and the two ends of the output for a run that
         //   gives none. `Results::encode()` emits a single-line object ending with
         //   PHP_EOL, and it is looked for by LINE, the newest one: anything written
         //   AFTER it (an exception trace from a suite that threw) does not hide it.
         $JSON = '';
         $limit = 4096;
         $size = 0;
         $head = '';
         $tail = '';
         $line = '';
         $skipping = false;
         $collect = static function (null|string $chunk) use (&$JSON, $limit, &$size, &$head, &$tail, &$line, &$skipping): void {
            // ? `null` for the end: the last line may have no line feed
            if ($chunk === null) {
               $chunk = PHP_EOL;
            }
            else {
               $size += strlen($chunk);
               $room = $limit - strlen($head);
               $head .= substr($chunk, 0, $room);
               $tail = substr($tail . substr($chunk, $room), -$limit);
            }

            // @@
            $pieces = explode(PHP_EOL, $chunk);
            foreach ($pieces as $index => $piece) {
               if ($skipping === false) {
                  $line .= $piece;
               }
               $ended = $index < count($pieces) - 1;
               // ? Its beginning may still be on the way
               if ($skipping === false && ($ended || strlen($line) > $limit)) {
                  $clean = ltrim(preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]/', '', $ended ? $line : substr($line, 0, $limit)) ?? $line);
                  if ($clean === '' || $clean[0] !== '{') {
                     $skipping = true;
                     $line = '';
                  }
                  else if ($ended) {
                     $clean = rtrim($clean);
                     $decoded = json_decode($clean, true);
                     if (is_array($decoded) && isset($decoded['result'])) {
                        $JSON = $clean;
                     }
                  }
               }
               if ($ended) {
                  $line = '';
                  $skipping = false;
               }
            }
         };

         while ($running) {
            // ! Without reaping it: until then its number, and the one of its
            //   group, belong to nobody else, and a signal reaches no stranger
            $running = function_exists('pcntl_waitid')
               ? pcntl_waitid(P_PID, $PID, $information, WEXITED | WNOHANG | WNOWAIT) && ($information['pid'] ?? 0) === 0
               : proc_get_status($proc)['running'];
            // ? Whoever else holds its output is not waited for
            if ($running === false) {
               break;
            }

            if (function_exists('pcntl_signal_dispatch')) {
               pcntl_signal_dispatch();
            }
            // @ Pass the signal on, to the group of the runner once it leads one:
            //   a server that a suite started in it would not hear of it otherwise
            if ($received !== $sent) {
               $sent = $received;
               $deadline = microtime(true) + 5.0;
               @posix_kill(-$PID, $sent) || @posix_kill($PID, $sent);
            }
            // ? Interrupted, and it does not end in time
            if ($sent !== 0 && microtime(true) > $deadline) {
               @posix_kill(-$PID, SIGKILL) || @posix_kill($PID, SIGKILL);
               break;
            }

            if (feof($pipes[1])) {
               usleep(2_000);
               continue;
            }
            $read = [$pipes[1]];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, 200_000) > 0) {
               $collect((string) fread($pipes[1], 65_536));
            }
         }

         // @ End what is left of the run: a runner that ended abruptly ended
         //   nothing. After a signal, what is left has no more than the rest of its
         //   time: whoever sent it may kill this process soon, and then nobody ends it
         $patience = $sent !== 0 ? min(2.0, max(0.5, $deadline - microtime(true))) : 2.0;
         $Descendants?->end($patience, $sent !== 0 ? $PID : 0);
         // ! What the runner wrote before it ended is still in the pipe
         while (($chunk = (string) fread($pipes[1], 65_536)) !== '') {
            $collect($chunk);
         }
         fclose($pipes[1]);
         $collect(null);

         $state = proc_get_status($proc);
         $exit = proc_close($proc);
         // ! Killed: as a shell says it, and only the status above tells the signal
         if ($state['signaled']) {
            $exit = 128 + $state['termsig'];
         }
         // ? No `/proc` told what was left: whoever is in the group keeps its
         //   number, and has the rest of the time too
         if ($sent !== 0 && is_dir('/proc/self/fd') === false) {
            while (($left = @posix_kill(-$PID, 0)) && microtime(true) < $deadline) {
               usleep(20_000);
            }
            if ($left) {
               @posix_kill(-$PID, SIGKILL);
            }
         }
         if ($Descendants !== null) {
            @unlink($Descendants->mark);
            @rmdir(dirname($Descendants->mark));
         }
         if ($sent !== 0) {
            $exit = 128 + $sent;
         }
         // ! Nothing is left to pass a signal on to, and whoever reads the
         //   document may never do it: from here on they end this process again
         foreach ($trapped as $signal) {
            pcntl_signal($signal, SIG_DFL);
         }

         // ? No JSON document — the child died before Results::encode(), or it
         //   never ran a suite at all. stdout belongs to the document and must
         //   stay parseable (empty is a valid "no document"), but emitting a
         //   lone PHP_EOL also DISCARDED every byte of diagnostic the child had
         //   written. Hand that output to STDERR, where a human and a CI log
         //   look, and say why the document is missing.
         if ($JSON === '') {
            // ?: It was interrupted: nothing to explain
            if ($sent !== 0) {
               fwrite(STDERR, "[test] INTERRUPTED — signal {$sent}, no results document." . PHP_EOL);
               exit($exit);
            }

            fwrite(STDERR, 'Bootgly test: no JSON results document in the child output.' . PHP_EOL);

            // ? Bounded on purpose. A caller may hand this process a stderr pipe
            //   it does not drain (Bootgly's own subprocess test helper does),
            //   and an unbounded dump then blocks past the 64 KiB pipe buffer —
            //   wedging the run it was only supposed to explain. Head and tail
            //   carry the banner and the failure; the middle is never the part
            //   you need.
            $elided = $size - strlen($head) - strlen($tail);
            $output = $elided > 0
               ? $head . PHP_EOL . "… {$elided} bytes elided …" . PHP_EOL . $tail
               : "{$head}{$tail}";
            if ($output !== '') {
               fwrite(STDERR, $output);
            }

            // : A run that owed a document and produced none has failed, even
            //   when the process it was hijacked by reported success.
            exit($exit === 0 ? 1 : $exit);
         }

         // ! A suite may have left it non-blocking, when the caller gave this process
         //   one pipe for both outputs: only a part of the document would fit in it
         @stream_set_blocking(STDOUT, true);
         $document = $JSON . PHP_EOL;
         while ($document !== '') {
            $written = @fwrite(STDOUT, $document);
            // ? Nobody reads it any more
            if ($written === false) {
               break;
            }
            if ($written === 0) {
               usleep(1_000);
            }
            $document = substr($document, $written);
         }
         exit($exit);
      }

      // ? No runner to pass a signal on to: this process runs the tests itself
      foreach ($trapped as $signal) {
         pcntl_signal($signal, SIG_DFL);
      }
   }
}
unset($arguments, $entry, $launcher);

// @ Debugging reporters — ACI Observability hook
// Skipped when this file is executed standalone (no autoloader registered).
if (defined('BOOTGLY_VERSION') === true) {
   Throwables::$reporters[] = static function (Throwable $Throwable, array $context): void {
      // ? No registry configured — zero cost
      $Observability = Observability::$Instance;
      if ($Observability === null) {
         return;
      }

      static $Counter = null;
      if ($Counter === null) {
         $Counter = new Counter(
            name: 'exceptions_total',
            help: 'Throwables reported by the Bootgly exception handler'
         );
         $Observability->Metrics->push($Counter);
      }

      $Counter->increment();
   };
}
