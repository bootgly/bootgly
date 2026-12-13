<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests\Suites;


use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const SIGINT;
use const SIGKILL;
use const SIGTERM;
use function array_shift;
use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function closedir;
use function count;
use function defined;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function file_exists;
use function file_get_contents;
use function fread;
use function function_exists;
use function fwrite;
use function is_array;
use function is_file;
use function is_resource;
use function is_string;
use function json_decode;
use function lstat;
use function microtime;
use function min;
use function mkdir;
use function opendir;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_signal_get_handler;
use function posix_geteuid;
use function posix_getpgid;
use function posix_kill;
use function posix_setpgid;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function readdir;
use function realpath;
use function rmdir;
use function round;
use function rtrim;
use function str_contains;
use function str_replace;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_client;
use function strlen;
use function strpos;
use function substr;
use function trim;
use function unlink;
use function usleep;
use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Tests\Coverage\Snapshot;


/**
 * Persistent parallel test-suite worker pool with dynamic work-stealing.
 *
 * Spawns up to `$concurrency` isolated worker subprocesses (each with its own
 * canonical `BOOTGLY_STORAGE_DIR` and process group), feeds suites from the
 * planned queue as workers become idle, multiplexes stdout/stderr via
 * `stream_select()` without deadlocking pipes, handles abrupt crashes and
 * `--fail-fast` teardown without leaving orphan processes, and collects one
 * raw `Coverage\Snapshot` per worker when coverage is active.
 *
 * @phpstan-type WorkerInflight array{index: int, directory: string, nonce: string, file: string, started: float}
 * @phpstan-type WorkerSlot array{
 *    slot: int,
 *    token: string,
 *    directory: string,
 *    coverage: null|string,
 *    Process: resource,
 *    PID: int,
 *    group: bool,
 *    socket: null|string,
 *    pending: null|string,
 *    pipes: array<int, resource>,
 *    stdout: string,
 *    stderr: string,
 *    closing: bool,
 *    inflight: null|WorkerInflight
 * }
 */
final class Workers
{
   use Redactable;

   /**
    * Marker prefix emitted by a worker to STDOUT after atomically persisting
    * one suite's structured result JSON.
    */
   public const string MARKER = '__BOOTGLY_WORKER_DONE__';

   // * Config
   /**
    * Maximum concurrent worker subprocesses (`>= 1`).
    */
   public private(set) int $concurrency;
   /**
    * Run every suite (`true`) or abort remaining work on the first failed suite (`false`, `--fail-fast`).
    */
   public private(set) bool $sweeping;
   /**
    * Pre-reserved canonical temporary workspace directory owned by the effective user.
    */
   public private(set) string $workspace;
   /**
    * Working directory (`cwd`) passed to worker subprocesses.
    */
   public private(set) string $working;
   /**
    * Base PHP command line executed for every worker subprocess.
    *
    * @var list<string>
    */
   public private(set) array $command;
   /**
    * Base environment variables passed to every worker subprocess.
    *
    * @var array<string, string>
    */
   #[Secret]
   public private(set) array $environment;
   /**
    * Whether workers should export a raw coverage snapshot on graceful exit.
    */
   public private(set) bool $coverage;

   // * Metadata
   /**
    * Raw coverage snapshots collected from workers that finished cleanly.
    *
    * @var array<int, Snapshot>
    */
   public private(set) array $Snapshots = [];
   /**
    * Coverage collection errors encountered while gathering worker snapshots.
    *
    * @var array<int, string>
    */
   public private(set) array $errors = [];
   /**
    * Total number of worker slots spawned during execution.
    */
   public private(set) int $spawned = 0;
   /**
    * True when execution aborted early due to `--fail-fast` or a termination signal.
    */
   public private(set) bool $aborted = false;
   /**
    * POSIX signal number (`SIGINT`/`SIGTERM`) that interrupted execution, or `0` if none.
    */
   public private(set) int $interrupted = 0;


   /**
    * Construct a parallel worker pool.
    *
    * @param list<string> $command Base PHP command line for each worker.
    * @param array<string, string> $environment Sanitized base environment for each worker.
    */
   public function __construct (
      int $concurrency,
      bool $sweeping,
      string $workspace,
      string $working,
      array $command,
      #[SensitiveParameter] array $environment,
      bool $coverage = false
   )
   {
      if ($concurrency < 1) {
         throw new InvalidArgumentException("Worker concurrency must be >= 1, got {$concurrency}.");
      }
      if ($command === []) {
         throw new InvalidArgumentException('Worker command cannot be empty.');
      }
      if ($workspace === '' || str_contains($workspace, "\0")) {
         throw new InvalidArgumentException('Worker workspace cannot be empty or contain NUL bytes.');
      }
      $normalized = rtrim($workspace, '/\\');
      if ($normalized === '') {
         throw new InvalidArgumentException('Worker workspace cannot be the filesystem root.');
      }
      foreach (explode('/', str_replace('\\', '/', $normalized)) as $segment) {
         if ($segment === '.' || $segment === '..') {
            throw new InvalidArgumentException("Worker workspace must not contain relative '.' or '..' segments: {$workspace}");
         }
      }
      clearstatcache(true, $normalized);
      $state = @lstat($normalized);
      if (is_array($state) === false || (((int) $state['mode']) & 0o170000) !== 0o040000) {
         throw new InvalidArgumentException("Worker workspace must be an existing directory (not a symlink): {$workspace}");
      }
      $canonical = realpath($normalized);
      if ($canonical === false || dirname($canonical) === $canonical) {
         throw new InvalidArgumentException("Worker workspace cannot be the filesystem root: {$workspace}");
      }
      if (function_exists('posix_geteuid') && (int) $state['uid'] !== posix_geteuid()) {
         throw new InvalidArgumentException("Worker workspace must be owned by the current user: {$workspace}");
      }
      if (DIRECTORY_SEPARATOR !== '\\' && (((int) $state['mode']) & 0o022) !== 0) {
         throw new InvalidArgumentException("Worker workspace must not be group- or world-writable: {$workspace}");
      }

      // * Config
      $this->concurrency = $concurrency;
      $this->sweeping = $sweeping;
      $this->workspace = $normalized;
      $this->working = $working;
      $this->command = $command;
      $this->environment = $environment;
      $this->coverage = $coverage;
   }

   /**
    * Execute all planned suites across the worker pool and invoke `$Handler`
    * with each suite's completed result payload.
    *
    * @param array<int, array{index: int, directory: string, weight: float}> $plan
    * @param Closure(array<string, mixed>): void $Handler
    *
    * @return int Number of suites left unstarted or aborted after `--fail-fast` or a signal.
    */
   public function execute (array $plan, Closure $Handler): int
   {
      $this->Snapshots = [];
      $this->errors = [];
      $this->spawned = 0;
      $this->aborted = false;
      $this->interrupted = 0;

      if ($plan === []) {
         return 0;
      }

      $queue = $plan;
      $limit = min($this->concurrency, count($queue));
      $aborted = false;
      $interrupted = 0;
      $unstarted = 0;

      // ! Trap SIGINT/SIGTERM while the pool is active so Ctrl+C or a CI
      //   budget timeout aborts every worker process group cleanly instead
      //   of leaving orphan workers behind
      $previousAsync = null;
      /** @var array<int, int|callable> $previousHandlers */
      $previousHandlers = [];
      if (
         function_exists('pcntl_signal')
         && function_exists('pcntl_signal_get_handler')
         && function_exists('pcntl_async_signals')
      ) {
         $previousAsync = pcntl_async_signals();
         pcntl_async_signals(true);
         foreach ([SIGINT, SIGTERM] as $sig) {
            $previousHandlers[$sig] = pcntl_signal_get_handler($sig);
            pcntl_signal($sig, static function (int $received) use (&$interrupted): void {
               $interrupted = $received;
            });
         }
      }

      /** @var array<int, WorkerSlot> $pool */
      $pool = [];

      try {
         // @ Spawn initial workers and dispatch the first batch of suites
         for ($i = 0; $i < $limit; $i++) {
            $signal = self::intercept($interrupted);
            if ($signal !== 0) {
               $this->interrupted = $signal;
               $this->aborted = true;
               $unstarted = count($queue) + self::count($pool);
               $queue = [];
               $this->abort($pool);
               $pool = [];
               break;
            }
            $slot = ++$this->spawned;
            $worker = $this->spawn($slot);
            $item = array_shift($queue);
            if ($item !== null) {
               $this->dispatch($worker, $item);
            }
            $pool[$slot] = $worker;
         }

         // @@ Event loop: drain pipes, collect finished suites, replace crashed workers
         while ($pool !== []) {
            $signal = self::intercept($interrupted);
            if ($signal !== 0) {
               $this->interrupted = $signal;
               $this->aborted = true;
               $unstarted = count($queue) + self::count($pool);
               $queue = [];
               $this->abort($pool);
               $pool = [];
               break;
            }
            $read = [];
            $hasPending = false;
            foreach ($pool as $slot => $worker) {
               if ($worker['pending'] !== null) {
                  $hasPending = true;
               }
               if (is_resource($worker['pipes'][1])) {
                  $read["out:{$slot}"] = $worker['pipes'][1];
               }
               if (is_resource($worker['pipes'][2])) {
                  $read["err:{$slot}"] = $worker['pipes'][2];
               }
            }

            if ($read !== []) {
               $write = null;
               $except = null;
               @stream_select($read, $write, $except, 0, $hasPending ? 5_000 : 50_000);

               $signal = self::intercept($interrupted);
               if ($signal !== 0) {
                  $this->interrupted = $signal;
                  $this->aborted = true;
                  $unstarted = count($queue) + self::count($pool);
                  $queue = [];
                  $this->abort($pool);
                  $pool = [];
                  break;
               }

               foreach ($read as $stream) {
                  foreach ($pool as $slot => &$worker) {
                     if ($worker['pipes'][1] === $stream || $worker['pipes'][2] === $stream) {
                        $this->drain($worker);
                        break;
                     }
                  }
                  unset($worker);
               }
            }
            else {
               usleep($hasPending ? 5_000 : 10_000);
               $signal = self::intercept($interrupted);
               if ($signal !== 0) {
                  $this->interrupted = $signal;
                  $this->aborted = true;
                  $unstarted = count($queue) + self::count($pool);
                  $queue = [];
                  $this->abort($pool);
                  $pool = [];
                  break;
               }
            }

            foreach ($pool as $slot => &$worker) {
               if (self::intercept($interrupted) !== 0) {
                  break;
               }

               if ($worker['pending'] !== null) {
                  $this->deliver($worker);
               }
               $this->drain($worker);

               // @ Check if the in-flight suite completed cleanly
               if ($worker['inflight'] !== null) {
                  $report = $this->collect($worker);
                  if ($report !== null) {
                     $Handler($report);

                     if (self::intercept($interrupted) !== 0) {
                        break;
                     }

                     if (($report['failed'] ?? false) === true && $this->sweeping === false) {
                        $aborted = true;
                        break;
                     }

                     $next = array_shift($queue);
                     if ($next !== null) {
                        $this->dispatch($worker, $next);
                     }
                     else {
                        $this->retire($worker);
                     }

                     continue;
                  }
               }

               // ! Probe process-group ownership BEFORE proc_get_status() can
               //   reap an exited worker leader PID via waitpid(WNOHANG)
               if (
                  $worker['group'] === false
                  && $worker['PID'] > 0
                  && function_exists('posix_getpgid')
                  && @posix_getpgid($worker['PID']) === $worker['PID']
               ) {
                  $worker['group'] = true;
               }

               // ? Check whether the worker process exited (gracefully or crashed)
               $status = proc_get_status($worker['Process']);
               $running = $status['running'];
               $eof = is_resource($worker['pipes'][1]) === false || feof($worker['pipes'][1]);

               if ($running === false || ($worker['closing'] && $worker['pending'] === null && $eof)) {
                  $this->drain($worker);
                  $report = $worker['inflight'] !== null
                     ? $this->collect($worker)
                     : null;
                  if ($report !== null) {
                     $Handler($report);
                     if (($report['failed'] ?? false) === true && $this->sweeping === false) {
                        $aborted = true;
                     }
                  }
                  if (self::intercept($interrupted) !== 0) {
                     break;
                  }
                  $crashed = $this->reap($worker, $status);
                  unset($pool[$slot]);

                  if ($crashed !== null) {
                     $Handler($crashed);

                     if (($crashed['failed'] ?? false) === true && $this->sweeping === false) {
                        $aborted = true;
                        break;
                     }
                  }
                  if ($aborted || self::intercept($interrupted) !== 0) {
                     break;
                  }

                  // @ Replace a crashed worker if more work remains
                  if ($queue !== []) {
                     $replacement = ++$this->spawned;
                     $fresh = $this->spawn($replacement);
                     $item = array_shift($queue);
                     $this->dispatch($fresh, $item);
                     $pool[$replacement] = $fresh;
                  }
               }
            }
            unset($worker);

            $signal = self::intercept($interrupted);
            if ($aborted || $signal !== 0) {
               if ($signal !== 0) {
                  $this->interrupted = $signal;
               }
               $this->aborted = true;
               $unstarted = count($queue) + self::count($pool);
               $queue = [];
               $this->abort($pool);
               $pool = [];
               break;
            }
         }

         $signal = self::intercept($interrupted);
         if ($signal !== 0 && $this->interrupted === 0) {
            $this->interrupted = $signal;
            $this->aborted = true;
         }
      }
      finally {
         if ($pool !== []) {
            $this->abort($pool);
         }
         self::purge($this->workspace);

         if ($previousAsync !== null) {
            foreach ($previousHandlers as $sig => $Saved) {
               pcntl_signal($sig, $Saved);
            }
            pcntl_async_signals($previousAsync);
         }
      }

      return $unstarted;
   }

   /**
    * Spawn one isolated persistent worker subprocess.
    *
    * @return WorkerSlot
    */
   private function spawn (int $slot): array
   {
      $directory = "{$this->workspace}/slot-{$slot}";
      $storage = "{$directory}/storage";
      if (@mkdir($directory, 0o700) === false || @mkdir($storage, 0o700) === false) {
         throw new RuntimeException("Could not create fresh worker storage directory: {$storage}");
      }
      @chmod($directory, 0o700);
      @chmod($storage, 0o700);

      $token = bin2hex(random_bytes(8));
      $coverage = $this->coverage ? "{$directory}/coverage.json" : null;

      $environment = $this->environment;
      $environment['BOOTGLY_TTY'] = '0';

      // ? autoboot.php validates BOOTGLY_STORAGE_DIR via posix_geteuid() and realpath()
      $canonical = realpath($storage);
      if ($canonical !== false && function_exists('posix_geteuid')) {
         $environment['BOOTGLY_STORAGE_DIR'] = $canonical;
      }
      else {
         unset($environment['BOOTGLY_STORAGE_DIR']);
      }

      if ($coverage !== null) {
         $environment['BOOTGLY_TEST_WORKER_COVERAGE'] = $coverage;
      }
      else {
         unset($environment['BOOTGLY_TEST_WORKER_COVERAGE']);
      }

      // ! On POSIX, the worker binds and unlinks a per-dispatch Unix domain
      //   socket inside its 0700 slot directory: the coordinator holds ZERO
      //   control sockets across proc_open() (preventing non-CLOEXEC socket
      //   inheritance into sibling workers), the worker closes and unlinks the
      //   socket BEFORE executing each suite (zero control FDs in grandchildren),
      //   and the worker token never enters `/proc/<pid>/environ`. Fall back to
      //   stdin pipe on Windows or when the socket path exceeds `sun_path`.
      $socketPath = "{$directory}/c.sock";
      if (
         DIRECTORY_SEPARATOR !== '\\'
         && function_exists('stream_socket_server')
         && function_exists('stream_socket_client')
         && strlen($socketPath) <= 100
      ) {
         unset($environment['BOOTGLY_TEST_WORKER']);
         $environment['BOOTGLY_TEST_WORKER_SOCKET'] = $socketPath;
         $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ];
      }
      else {
         $socketPath = null;
         unset($environment['BOOTGLY_TEST_WORKER_SOCKET']);
         $environment['BOOTGLY_TEST_WORKER'] = '1';
         $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ];
      }

      $Process = proc_open($this->command, $descriptors, $pipes, $this->working, $environment);
      if (is_resource($Process) === false) {
         throw new RuntimeException("Could not spawn parallel test worker slot {$slot}.");
      }

      /** @var array<int, resource> $pipes */
      stream_set_blocking($pipes[1], false);
      stream_set_blocking($pipes[2], false);

      $status = proc_get_status($Process);
      $PID = (int) $status['pid'];
      $group = false;
      if ($PID > 0) {
         if (function_exists('posix_setpgid')) {
            @posix_setpgid($PID, $PID);
         }
         if (function_exists('posix_getpgid')) {
            $group = @posix_getpgid($PID) === $PID;
         }
      }

      return [
         'slot' => $slot,
         'token' => $token,
         'directory' => $directory,
         'coverage' => $coverage,
         'Process' => $Process,
         'PID' => $PID,
         'group' => $group,
         'socket' => $socketPath,
         'pending' => null,
         'pipes' => $pipes,
         'stdout' => '',
         'stderr' => '',
         'closing' => false,
         'inflight' => null,
      ];
   }

   /**
    * Queue and immediately attempt to deliver the next suite assignment to an
    * idle worker over its control channel.
    *
    * @param WorkerSlot $worker
    * @param array{index: int, directory: string, weight: float} $item
    */
   private function dispatch (array &$worker, array $item): void
   {
      $nonce = bin2hex(random_bytes(8));
      $index = $item['index'];
      $file = "{$worker['directory']}/suite-{$index}-{$nonce}.json";

      $worker['inflight'] = [
         'index' => $index,
         'directory' => $item['directory'],
         'nonce' => $nonce,
         'file' => $file,
         'started' => microtime(true),
      ];

      $worker['pending'] = "RUN {$worker['token']} {$index} {$nonce} {$file}\n";
      $this->deliver($worker);
   }

   /**
    * Tell an idle worker to export coverage (if enabled) and exit cleanly.
    *
    * @param WorkerSlot $worker
    */
   private function retire (array &$worker): void
   {
      if ($worker['closing']) {
         return;
      }

      $worker['closing'] = true;
      $worker['pending'] = "QUIT\n";
      $this->deliver($worker);
   }

   /**
    * Deliver a pending control line to the worker when its control channel is ready.
    *
    * @param WorkerSlot $worker
    */
   private function deliver (array &$worker): void
   {
      $line = $worker['pending'];
      if ($line === null) {
         return;
      }

      if (is_string($worker['socket'])) {
         if (file_exists($worker['socket']) === false) {
            return;
         }
         $errno = 0;
         $errstr = '';
         $Client = @stream_socket_client("unix://{$worker['socket']}", $errno, $errstr, 1.0);
         if (is_resource($Client) === false) {
            return;
         }
         $length = strlen($line);
         $offset = 0;
         while ($offset < $length) {
            $written = @fwrite($Client, substr($line, $offset));
            if ($written === false || $written === 0) {
               break;
            }
            $offset += $written;
         }
         @fclose($Client);
         if ($offset === $length) {
            $worker['pending'] = null;
         }

         return;
      }

      if (isset($worker['pipes'][0]) && is_resource($worker['pipes'][0])) {
         @fwrite($worker['pipes'][0], $line);
         $worker['pending'] = null;
         if ($worker['closing']) {
            @fclose($worker['pipes'][0]);
         }
      }
   }

   /**
    * Drain available non-blocking bytes from a worker's stdout and stderr pipes.
    *
    * @param WorkerSlot $worker
    */
   private function drain (array &$worker): void
   {
      if (is_resource($worker['pipes'][1])) {
         while (true) {
            $chunk = @fread($worker['pipes'][1], 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $worker['stdout'] .= $chunk;
         }
      }

      if (is_resource($worker['pipes'][2])) {
         while (true) {
            $chunk = @fread($worker['pipes'][2], 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $worker['stderr'] .= $chunk;
         }
      }
   }

   /**
    * Check whether the worker's in-flight suite emitted its completion marker
    * and load the corresponding atomic result JSON file.
    *
    * @param WorkerSlot $worker
    *
    * @return null|array<string, mixed>
    */
   private function collect (array &$worker): null|array
   {
      $inflight = $worker['inflight'];
      if ($inflight === null) {
         return null;
      }

      $needle = self::MARKER . ":{$worker['token']}:{$inflight['nonce']}\n";
      $position = strpos($worker['stdout'], $needle);
      if ($position === false) {
         return null;
      }

      // @ Split captured suite output cleanly at the sentinel boundary
      $capturedStdout = substr($worker['stdout'], 0, $position);
      if ($capturedStdout !== '' && substr($capturedStdout, -1) === "\n" && $position > 0) {
         // Strip the leading newline written exclusively to isolate the sentinel line
         $capturedStdout = substr($capturedStdout, 0, -1);
      }
      $worker['stdout'] = substr($worker['stdout'], $position + strlen($needle));
      $capturedStderr = $worker['stderr'];
      $worker['stderr'] = '';
      $worker['inflight'] = null;

      $report = $this->read($inflight['file']);
      if ($report === null) {
         $elapsedMs = round((microtime(true) - $inflight['started']) * 1000.0, 2);

         return [
            'index' => $inflight['index'],
            'directory' => $inflight['directory'],
            'failed' => true,
            'passed' => 0,
            'skipped' => 0,
            'failed_cases' => 1,
            'assertions' => 0,
            'elapsed_ms' => $elapsedMs,
            'cases' => [[
               'suite' => $inflight['directory'],
               'case' => 0,
               'file' => '',
               'status' => 'failed',
               'message' => 'Parallel worker completed without writing its suite result payload.',
               'elapsed_ms' => $elapsedMs,
               'skips' => [],
            ]],
            'records' => [],
            'failures' => ['(suite): Parallel worker completed without writing its suite result payload.'],
            'title' => $inflight['directory'],
            'stdout' => $capturedStdout,
            'stderr' => $capturedStderr,
            'crashed' => true,
         ];
      }

      $report['stdout'] = $capturedStdout;
      $report['stderr'] = $capturedStderr;

      return $report;
   }

   /**
    * Reap a finished or crashed worker subprocess, salvage any in-flight
    * failure payload, clean up lingering process-group children, and collect
    * its coverage snapshot when active.
    *
    * @param WorkerSlot $worker
    * @param array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int} $status
    *
    * @return null|array<string, mixed>
    */
   private function reap (array &$worker, array $status): null|array
   {
      $inflight = $worker['inflight'];
      $worker['inflight'] = null;

      foreach ($worker['pipes'] as $pipe) {
         if (is_resource($pipe)) {
            @fclose($pipe);
         }
      }
      if (is_string($worker['socket'])) {
         @unlink($worker['socket']);
         $worker['socket'] = null;
      }

      // ! Use cached group ownership established while the worker was alive;
      //   never probe posix_getpgid() after proc_get_status() reaped the leader PID
      $PID = $worker['PID'];
      $ownedGroup = $worker['group'] || (
         $status['running']
         && $PID > 0
         && function_exists('posix_getpgid')
         && @posix_getpgid($PID) === $PID
      );

      // @ Reap the worker and kill any orphaned descendants in its process group
      $exitCode = $status['exitcode'];
      $signal = $status['termsig'];
      $closed = proc_close($worker['Process']);
      if ($exitCode === -1 && $closed >= 0) {
         $exitCode = $closed;
      }
      self::signal($PID, defined('SIGKILL') ? (int) SIGKILL : 9, $ownedGroup, alive: false);

      // @ Graceful exit: collect worker coverage snapshot if requested
      if ($inflight === null) {
         if ($this->coverage && is_string($worker['coverage'])) {
            try {
               $this->Snapshots[] = Snapshot::read($worker['coverage']);
            }
            catch (Throwable $Throwable) {
               $this->errors[] = "Worker slot {$worker['slot']}: {$Throwable->getMessage()}";
            }
         }

         return null;
      }

      // ! Worker exited or crashed while a suite was in-flight: record lost
      //   coverage (its earlier suites' hits never reached disk) and salvage any
      //   partial result written by the worker's shutdown handler.
      if ($this->coverage) {
         $this->errors[] = "Worker slot {$worker['slot']} exited while running {$inflight['directory']} before exporting its coverage snapshot.";
      }

      $elapsedMs = round((microtime(true) - $inflight['started']) * 1000.0, 2);
      $report = $this->read($inflight['file']);
      if ($report !== null) {
         $report['failed'] = true;
         $report['stdout'] = $worker['stdout'];
         $report['stderr'] = $worker['stderr'];

         return $report;
      }

      $reason = $signal > 0
         ? "Worker process killed by signal {$signal} while running {$inflight['directory']}."
         : "Worker process exited abruptly (code {$exitCode}) while running {$inflight['directory']}.";
      $stderr = trim($worker['stderr']);
      if ($stderr !== '') {
         $reason .= ' ' . substr($stderr, -400);
      }

      return [
         'index' => $inflight['index'],
         'directory' => $inflight['directory'],
         'failed' => true,
         'passed' => 0,
         'skipped' => 0,
         'failed_cases' => 1,
         'assertions' => 0,
         'elapsed_ms' => $elapsedMs,
         'cases' => [[
            'suite' => $inflight['directory'],
            'case' => 0,
            'file' => '',
            'status' => 'failed',
            'message' => $reason,
            'elapsed_ms' => $elapsedMs,
            'skips' => [],
         ]],
         'records' => [],
         'failures' => ["(suite): {$reason}"],
         'title' => $inflight['directory'],
         'stdout' => $worker['stdout'],
         'stderr' => $worker['stderr'],
         'crashed' => true,
      ];
   }

   /**
    * Read and remove a worker's per-suite atomic JSON result file.
    *
    * @return null|array<string, mixed>
    */
   private function read (string $file): null|array
   {
      if (is_file($file) === false) {
         return null;
      }

      $contents = @file_get_contents($file);
      @unlink($file);
      if ($contents === false || $contents === '') {
         return null;
      }

      try {
         $decoded = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
      }
      catch (JsonException) {
         return null;
      }

      if (is_array($decoded) === false) {
         return null;
      }

      /** @var array<string, mixed> $decoded */
      return $decoded;
   }

   /**
    * Dispatch pending POSIX signals and return any caught termination signal.
    */
   private static function intercept (int &$interrupted): int
   {
      if (function_exists('pcntl_signal_dispatch')) {
         pcntl_signal_dispatch();
      }

      return $interrupted;
   }

   /**
    * Count how many workers in `$pool` currently have an in-flight suite.
    *
    * @param array<int, WorkerSlot> $pool
    */
   private static function count (array $pool): int
   {
      $inflight = 0;
      foreach ($pool as $worker) {
         if ($worker['inflight'] !== null) {
            $inflight++;
         }
      }

      return $inflight;
   }

   /**
    * Terminate and reap every remaining worker subprocess and its process group.
    *
    * @param array<int, WorkerSlot> $pool
    */
   private function abort (array &$pool): void
   {
      $sigterm = defined('SIGTERM') ? (int) SIGTERM : 15;
      $sigkill = defined('SIGKILL') ? (int) SIGKILL : 9;

      // @ Phase 1: close control channels, verify process-group ownership while
      //   workers are still alive, and send SIGTERM to each worker process group
      foreach ($pool as &$worker) {
         if (is_string($worker['socket'])) {
            @unlink($worker['socket']);
            $worker['socket'] = null;
         }
         if (isset($worker['pipes'][0]) && is_resource($worker['pipes'][0])) {
            @fclose($worker['pipes'][0]);
         }
         if (
            $worker['group'] === false
            && $worker['PID'] > 0
            && function_exists('posix_getpgid')
            && @posix_getpgid($worker['PID']) === $worker['PID']
         ) {
            $worker['group'] = true;
         }
         self::signal($worker['PID'], $sigterm, $worker['group'], alive: true);
         @proc_terminate($worker['Process'], $sigterm);
      }
      unset($worker);

      // @ Phase 2: brief grace window for clean teardown before SIGKILL; record
      //   reaped slots so Phase 3 never signals an already-reaped PID
      /** @var array<int, true> $dead */
      $dead = [];
      $deadline = microtime(true) + 0.5;
      while (microtime(true) < $deadline) {
         $alive = false;
         foreach ($pool as $slot => $worker) {
            if (isset($dead[$slot])) {
               continue;
            }
            $status = proc_get_status($worker['Process']);
            if ($status['running']) {
               $alive = true;
            }
            else {
               $dead[$slot] = true;
            }
         }
         if ($alive === false) {
            break;
         }
         usleep(20_000);
      }

      // @ Phase 3: force-kill any surviving descendants in owned process groups
      //   (and any still-running worker PID) without signaling reaped PIDs
      foreach ($pool as $slot => &$worker) {
         $alive = isset($dead[$slot]) === false;
         self::signal($worker['PID'], $sigkill, $worker['group'], alive: $alive);
         if ($alive) {
            @proc_terminate($worker['Process'], $sigkill);
         }
         foreach ($worker['pipes'] as $pipe) {
            if (is_resource($pipe)) {
               @fclose($pipe);
            }
         }
         @proc_close($worker['Process']);
      }
      unset($worker);
   }

   /**
    * Signal a worker's process group (when ownership was established while the
    * leader was alive) and/or the leader PID itself (only when still alive).
    */
   private static function signal (int $PID, int $signal, bool $group, bool $alive = true): void
   {
      if ($PID <= 0 || function_exists('posix_kill') === false) {
         return;
      }

      if ($group) {
         @posix_kill(-$PID, $signal);
      }
      if ($alive) {
         @posix_kill($PID, $signal);
      }
   }

   /**
    * Best-effort recursive removal of the temporary worker workspace without
    * following symlinks or descending into directories owned by another user.
    */
   private static function purge (string $path): void
   {
      $name = basename($path);
      if ($name === '' || $name === '.' || $name === '..') {
         return;
      }

      clearstatcache(true, $path);
      $state = @lstat($path);
      if (is_array($state) === false) {
         return;
      }
      $owner = function_exists('posix_geteuid') ? posix_geteuid() : null;
      if ($owner !== null && (int) $state['uid'] !== $owner) {
         return;
      }
      if (((int) $state['mode'] & 0o170000) !== 0o040000) {
         @unlink($path);

         return;
      }

      if (@chmod($path, 0o700) === false) {
         return;
      }
      $Directory = @opendir($path);
      if ($Directory !== false) {
         try {
            while (($entry = readdir($Directory)) !== false) {
               if ($entry === '.' || $entry === '..') {
                  continue;
               }
               self::purge("{$path}/{$entry}");
            }
         }
         finally {
            closedir($Directory);
         }
      }

      @rmdir($path);
   }
}
