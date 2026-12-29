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
use function array_column;
use function array_shift;
use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function closedir;
use function count;
use function ctype_digit;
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
use function is_int;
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
use Bootgly\ACI\Process\Descendants;
use Bootgly\ACI\Tests\Coverage\Snapshot;


/**
 * Persistent parallel test-suite worker pool with dynamic work-stealing.
 *
 * Spawns up to `$concurrency` isolated worker subprocesses (each with its own
 * canonical `BOOTGLY_STORAGE_DIR` and process group), feeds suites from the
 * planned queue as workers become idle, multiplexes stdout/stderr via
 * `stream_select()` without deadlocking pipes, handles abrupt crashes and
 * `--fail-fast` teardown without leaving orphan processes, and collects one
 * raw `Coverage\Snapshot` per worker when coverage is active. A failed suite, or
 * one failed case of it, can run again, alone and in a fresh worker, once every
 * other suite has ended (`Retries`). A worker that dies fails the suite it was
 * running, even when that one had reported; one that dies when its suites are
 * over fails the run (`$deaths`).
 *
 * @phpstan-type WorkerInflight array{index: int, directory: string, nonce: string, file: string, started: float}
 * @phpstan-type WorkerSlot array{
 *    slot: int,
 *    token: string,
 *    target: string,
 *    suite: string,
 *    directory: string,
 *    coverage: null|string,
 *    Process: resource,
 *    PID: int,
 *    group: bool,
 *    Descendants: Descendants,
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
   /**
    * File of a worker's slot directory with the PID that leads the process
    * group of the isolated `JIT: false` child it is running. The worker ends
    * that group itself and removes the file; a worker that died left both.
    */
   public const string ISOLATED = 'isolated.pid';
   /**
    * Suffix of the file, beside a suite's result file, where a worker started
    * with `--retry` keeps what a SIGKILL would lose: the case under way and the
    * ones that failed before it.
    */
   public const string TRACE = '.trace';
   /**
    * The largest process ID a system call takes (`pid_t` is a signed 32-bit integer).
    */
   private const int LARGEST_PID = 0x7FFFFFFF;
   /**
    * Descriptor that marks a worker and every process it starts. One that
    * nothing else is likely to ask for by number, nor the runner's own launcher.
    */
   private const int MARK = 8;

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
    * @var array<int|string, string>
    */
   public private(set) array $errors = [];
   /**
    * How each worker died that ended badly after the last of its suites had
    * reported: a failure of the run, of no suite it could name. An interrupted
    * run records none from then on: the signal may have ended the worker too.
    *
    * @var list<string>
    */
   public private(set) array $deaths = [];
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
    * Whether each worker runs one suite only, so that its coverage snapshot
    * holds the hits of that suite alone and can be dropped with its attempt.
    */
   private bool $solo = false;
   /**
    * Coverage snapshot files of a solo pool, by what each worker ran (see
    * `target()`) — read once every retry is over.
    *
    * @var array<int|string, string>
    */
   private array $exports = [];
   /**
    * Process groups this pool ended and nobody has seen gone yet — recorded
    * only when failed suites run again.
    *
    * @var null|list<int>
    */
   private null|array $groups = null;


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
    * With `$Retries`, what it holds runs again once the plan is over: alone, in
    * a worker of its own, up to the `limit` of each one or until it passes.
    * Every worker of the plan was reaped by then, its process group with it, so
    * nothing of the first attempt is left to disturb the next one. `$Handler`
    * receives each attempt, numbered by `attempt` (`0` is the plan's own, `held`
    * when it waits for its retries); `$Retries->reports` has the one that counts
    * for each suite held. An interrupted plan retries nothing. An empty plan
    * runs only what `$Retries` already holds.
    *
    * @param array<int, array{index: int, directory: string, weight: float, case?: int}> $plan A `case` (1-based) runs that case only.
    * @param Closure(array<string, mixed>): void $Handler
    *
    * @return int Number of suites left unstarted or aborted after `--fail-fast` or a signal.
    */
   public function execute (array $plan, Closure $Handler, null|Retries $Retries = null): int
   {
      $this->Snapshots = [];
      $this->errors = [];
      $this->deaths = [];
      $this->spawned = 0;
      $this->aborted = false;
      $this->interrupted = 0;
      // ! Only a suite that may run again whole has its hits dropped
      $this->solo = $this->coverage && $Retries?->limit !== null;
      $this->exports = [];
      $this->groups = $Retries === null ? null : [];

      if ($plan === [] && ($Retries->pending ?? []) === []) {
         return 0;
      }

      $interrupted = 0;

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

      try {
         if ($Retries === null) {
            return $this->drive($plan, $Handler, $interrupted);
         }

         $cases = array_column($plan, 'case', 'index');
         $unstarted = $this->drive($plan, static function (array $report) use ($Handler, $Retries, $cases): void {
            $index = is_int($report['index'] ?? null) ? $report['index'] : 0;
            $report['attempt'] = 0;
            $report['held'] = $Retries->hold($report, $cases[$index] ?? 0);
            $Handler($report);
         }, $interrupted);
         $this->repeat($Handler, $interrupted, $Retries);
         $this->gather($interrupted);
         // ? A signal after the last check of the pool still ends the run
         if ($this->interrupted === 0 && self::intercept($interrupted) !== 0) {
            $this->interrupted = $interrupted;
            $this->aborted = true;
         }

         return $unstarted;
      }
      finally {
         self::purge($this->workspace);

         if ($previousAsync !== null) {
            foreach ($previousHandlers as $sig => $Saved) {
               pcntl_signal($sig, $Saved);
            }
            pcntl_async_signals($previousAsync);
         }
      }
   }

   /**
    * Run what `$Retries` holds again, one at a time, each until it passes or
    * its attempts are over.
    *
    * @param Closure(array<string, mixed>): void $Handler
    */
   private function repeat (Closure $Handler, int &$interrupted, Retries $Retries): void
   {
      // @@
      foreach ($Retries->pending as $item) {
         for ($attempt = 1; $attempt <= $item['limit']; $attempt++) {
            // ? An interrupted run starts no retry
            if ($this->aborted || self::intercept($interrupted) !== 0) {
               $this->interrupted = $interrupted;
               $this->aborted = true;

               return;
            }

            // ! Nothing of the attempts before this one is left to hold a port or a file
            $this->settle();

            // ! The attempt measures its coverage anew: in a solo pool, over what
            //   the same target measured before
            $measured = [$this->Snapshots, $this->exports, $this->errors];
            if ($this->solo) {
               unset($this->errors[self::target($item)]);
            }

            $passed = false;
            $this->drive([$item], static function (array $report) use ($Handler, $Retries, $item, $attempt, &$passed): void {
               $report['attempt'] = $attempt;
               $report['limit'] = $item['limit'];
               $report['case'] = $item['case'];
               $passed = $Retries->judge($report, $item['case']);
               $Handler($report);
            }, $interrupted);
            if ($passed) {
               break;
            }

            // @ A retry that failed measures nothing
            [$this->Snapshots, $this->exports, $this->errors] = $measured;
         }
      }
   }

   /**
    * Wait until every process group this pool killed is gone: a SIGKILL returns
    * before its targets have released what they held.
    */
   private function settle (): void
   {
      if (function_exists('posix_kill') === false) {
         return;
      }

      // ! Bounded: where no init reaps them, dead orphans stay in their group, holding nothing
      $deadline = microtime(true) + 2.0;
      foreach ($this->groups ?? [] as $PID) {
         while (@posix_kill(-$PID, 0) && microtime(true) < $deadline) {
            usleep(5_000);
         }
      }
      $this->groups = [];
   }

   /**
    * Merge the coverage snapshots of a solo pool into one, reading a file at a
    * time: there is one per suite. A signal ends it.
    */
   private function gather (int &$interrupted): void
   {
      if ($this->solo === false) {
         return;
      }

      $Merged = null;
      foreach ($this->exports as $target => $file) {
         if (self::intercept($interrupted) !== 0) {
            return;
         }

         try {
            $Snapshot = Snapshot::read($file);
            $Merged = $Merged === null ? $Snapshot : Snapshot::merge([$Merged, $Snapshot]);
         }
         catch (Throwable $Throwable) {
            $this->errors[$target] = "Suite {$target}: {$Throwable->getMessage()}";
         }
      }

      if ($Merged !== null) {
         $this->Snapshots = [$Merged];
      }
   }

   /**
    * Drive the worker pool over a queue of suites until each one has reported.
    *
    * @param array<int, array{index: int, directory: string, weight: float, case?: int}> $queue
    * @param Closure(array<string, mixed>): void $Handler
    *
    * @return int Number of suites left unstarted or aborted after `--fail-fast` or a signal.
    */
   private function drive (array $queue, Closure $Handler, int &$interrupted): int
   {
      $limit = min($this->concurrency, count($queue));
      $aborted = false;
      $unstarted = 0;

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

                     // ? A solo worker leaves the next suite to its replacement
                     $next = $this->solo ? null : array_shift($queue);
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
                  $crashed = $this->reap($worker, $status, $interrupted);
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

                  // @ Replace a crashed or solo worker if more work remains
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

      // ! A process that leaves the group of its worker keeps this open
      $Descendants = new Descendants("{$directory}/mark");
      $descriptors[self::MARK] = $Descendants->descriptor;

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
         'target' => '',
         'suite' => '',
         'directory' => $directory,
         'coverage' => $coverage,
         'Process' => $Process,
         'PID' => $PID,
         'group' => $group,
         'Descendants' => $Descendants,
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
    * @param array{index: int, directory: string, weight: float, case?: int} $item
    */
   private function dispatch (array &$worker, array $item): void
   {
      $nonce = bin2hex(random_bytes(8));
      $index = $item['index'];
      $file = "{$worker['directory']}/suite-{$index}-{$nonce}.json";

      $worker['target'] = self::target($item);
      $worker['suite'] = $item['directory'];
      $worker['inflight'] = [
         'index' => $index,
         'directory' => $item['directory'],
         'nonce' => $nonce,
         'file' => $file,
         'started' => microtime(true),
      ];

      $worker['pending'] = "RUN {$worker['token']} {$worker['target']} {$nonce} {$file}\n";
      $this->deliver($worker);
   }

   /**
    * Compose what a worker is told to run: a suite, or `<suite>/<case>`.
    *
    * @param array{index: int, case?: int, ...} $item
    */
   private static function target (array $item): string
   {
      $case = $item['case'] ?? 0;

      return $case > 0 ? "{$item['index']}/{$case}" : (string) $item['index'];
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
            'death' => ['case' => 0, 'file' => '', 'message' => 'Parallel worker completed without writing its suite result payload.'],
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
    * @param int $interrupted The signal that interrupted the run, or `0`.
    *
    * @return null|array<string, mixed>
    */
   private function reap (array &$worker, array $status, int &$interrupted): null|array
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
      // ! A dying process closes its pipes before it can be waited for, and only
      //   its status tells the signal
      $deadline = microtime(true) + 2.0;
      while ($status['running'] && microtime(true) < $deadline) {
         usleep(1_000);
         $status = proc_get_status($worker['Process']);
      }
      $exitCode = $status['exitcode'];
      $signal = $status['termsig'];
      $closed = proc_close($worker['Process']);
      if ($exitCode === -1 && $closed >= 0) {
         $exitCode = $closed;
      }
      $this->kill($worker, $ownedGroup, alive: false);
      // ! Nobody reads it any more, and a run that retries has a slot per attempt
      self::purge("{$worker['directory']}/storage");

      // @ Graceful exit: collect worker coverage snapshot if requested
      if ($inflight === null) {
         // ? A signal that reached this process may have reached its workers too
         if (($signal > 0 || $exitCode > 0) && self::intercept($interrupted) === 0) {
            $ending = $signal > 0 ? "was killed by signal {$signal}" : "exited with code {$exitCode}";
            $stderr = trim($worker['stderr']);
            $this->deaths[] = "A worker process {$ending} after its last suite, {$worker['suite']}."
               . ($stderr !== '' ? ' ' . substr($stderr, -400) : '');
         }

         if ($this->solo && is_string($worker['coverage'])) {
            $this->exports[$worker['target']] = $worker['coverage'];
         }
         else if ($this->coverage && is_string($worker['coverage'])) {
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
         $error = "Worker slot {$worker['slot']} exited while running {$inflight['directory']} before exporting its coverage snapshot.";
         if ($this->solo) {
            $this->errors[$worker['target']] = $error;
         }
         else {
            $this->errors[] = $error;
         }
      }

      $elapsedMs = round((microtime(true) - $inflight['started']) * 1000.0, 2);
      $report = $this->read($inflight['file']);
      // ? Its shutdown handler wrote it, and named what ended the suite
      if ($report !== null && ($report['aborted'] ?? false) === true) {
         $report['failed'] = true;
         $report['stdout'] = $worker['stdout'];
         $report['stderr'] = $worker['stderr'];

         return $report;
      }

      $moment = $report !== null ? 'after it ran' : 'while running';
      $reason = $signal > 0
         ? "Worker process killed by signal {$signal} {$moment} {$inflight['directory']}."
         : "Worker process exited abruptly (code {$exitCode}) {$moment} {$inflight['directory']}.";
      $stderr = trim($worker['stderr']);
      if ($stderr !== '') {
         $reason .= ' ' . substr($stderr, -400);
      }
      $crash = [
         'suite' => $inflight['directory'],
         'case' => 0,
         'file' => '',
         'status' => 'failed',
         'message' => $reason,
         'elapsed_ms' => $elapsedMs,
         'skips' => [],
      ];

      // ! The suite had reported: the death is one more failure of it, of no
      //   case it could name — what it left behind ended the process
      if ($report !== null) {
         return [
            'failed' => true,
            'failed_cases' => (is_int($report['failed_cases'] ?? null) ? $report['failed_cases'] : 0) + 1,
            'cases' => [...(is_array($report['cases'] ?? null) ? $report['cases'] : []), $crash],
            'failures' => [...(is_array($report['failures'] ?? null) ? $report['failures'] : []), "(suite): {$reason}"],
            'stdout' => $worker['stdout'],
            'stderr' => $worker['stderr'],
            'crashed' => true,
            'thrown' => false,
            'death' => ['case' => 0, 'file' => '', 'message' => $reason],
         ] + $report;
      }

      // ! It left no report: what it traced names the case, and the ones that
      //   had failed. Without a trace nobody knows which case it was
      $trace = $this->read($inflight['file'] . self::TRACE);
      $death = is_array($trace['death'] ?? null) ? $trace['death'] : ['case' => 0, 'file' => ''];

      return [
         'index' => $inflight['index'],
         'directory' => $inflight['directory'],
         'failed' => true,
         'passed' => 0,
         'skipped' => 0,
         'failed_cases' => 1,
         'assertions' => 0,
         'elapsed_ms' => $elapsedMs,
         'cases' => [$crash],
         'records' => is_array($trace['records'] ?? null) ? $trace['records'] : [],
         'unrecorded' => is_int($trace['unrecorded'] ?? null) ? $trace['unrecorded'] : 0,
         'failures' => ["(suite): {$reason}"],
         'title' => $inflight['directory'],
         'stdout' => $worker['stdout'],
         'stderr' => $worker['stderr'],
         'crashed' => true,
         'death' => ['message' => $reason] + $death,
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
         $this->kill($worker, $worker['group'], alive: $alive);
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
    * Kill what is left of a worker: its process group, the group of a `JIT: false`
    * suite's own process when it died while it ran one, and what left both.
    *
    * @param WorkerSlot $worker
    */
   private function kill (array $worker, bool $group, bool $alive): void
   {
      $sigkill = defined('SIGKILL') ? (int) SIGKILL : 9;

      self::signal($worker['PID'], $sigkill, $group, alive: $alive);
      if ($this->groups !== null && $group) {
         $this->groups[] = $worker['PID'];
      }

      // ? A leader is a PID above 1: `kill(-1)` reaches every process of the
      //   user. A number no PID can be was not written by the runner
      $isolated = trim((string) @file_get_contents("{$worker['directory']}/" . self::ISOLATED));
      if (ctype_digit($isolated) && (int) $isolated > 1 && (int) $isolated <= self::LARGEST_PID) {
         self::signal((int) $isolated, $sigkill, group: true, alive: false);
         if ($this->groups !== null) {
            $this->groups[] = (int) $isolated;
         }
      }

      // @ What is in no group of the two: a process that started a session of its own
      $worker['Descendants']->kill();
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
