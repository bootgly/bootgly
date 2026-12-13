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
use function bin2hex;
use function chmod;
use function closedir;
use function count;
use function defined;
use function fclose;
use function feof;
use function file_get_contents;
use function fread;
use function function_exists;
use function fwrite;
use function is_array;
use function is_dir;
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
use function stream_select;
use function stream_set_blocking;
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
use Throwable;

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
 *    control: int,
 *    pipes: array<int, resource>,
 *    stdout: string,
 *    stderr: string,
 *    closing: bool,
 *    inflight: null|WorkerInflight
 * }
 */
final class Workers
{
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
      array $environment,
      bool $coverage = false
   )
   {
      if ($concurrency < 1) {
         throw new InvalidArgumentException("Worker concurrency must be >= 1, got {$concurrency}.");
      }
      if ($command === []) {
         throw new InvalidArgumentException('Worker command cannot be empty.');
      }

      // * Config
      $this->concurrency = $concurrency;
      $this->sweeping = $sweeping;
      $this->workspace = rtrim($workspace, '/');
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
    * @return int Number of suites left unstarted after a `--fail-fast` abort.
    */
   public function execute (array $plan, Closure $Handler): int
   {
      $this->Snapshots = [];
      $this->errors = [];
      $this->spawned = 0;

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
            if (function_exists('pcntl_signal_dispatch')) {
               pcntl_signal_dispatch();
            }
            if ($interrupted !== 0) {
               $unstarted = count($queue);
               $queue = [];
               $this->abort($pool);
               $pool = [];
               break;
            }
            $read = [];
            foreach ($pool as $slot => $worker) {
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
               @stream_select($read, $write, $except, 0, 50_000);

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
               usleep(10_000);
            }

            foreach ($pool as $slot => &$worker) {
               $this->drain($worker);

               // @ Check if the in-flight suite completed cleanly
               if ($worker['inflight'] !== null) {
                  $report = $this->collect($worker);
                  if ($report !== null) {
                     $Handler($report);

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

               // ? Check whether the worker process exited (gracefully or crashed)
               $status = proc_get_status($worker['Process']);
               $running = $status['running'];
               $eof = is_resource($worker['pipes'][1]) === false || feof($worker['pipes'][1]);

               if ($running === false || ($worker['closing'] && $eof)) {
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
                  $crashed = $this->reap($worker, $status);
                  unset($pool[$slot]);

                  if ($crashed !== null) {
                     $Handler($crashed);

                     if (($crashed['failed'] ?? false) === true && $this->sweeping === false) {
                        $aborted = true;
                        break;
                     }
                  }
                  if ($aborted) {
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

            if ($aborted) {
               $unstarted = count($queue);
               $queue = [];
               $this->abort($pool);
               $pool = [];
               break;
            }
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

      if ($interrupted !== 0) {
         exit(128 + $interrupted);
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
      if (@mkdir($storage, 0o700, true) === false && is_dir($storage) === false) {
         throw new RuntimeException("Could not create worker storage directory: {$storage}");
      }
      @chmod($directory, 0o700);
      @chmod($storage, 0o700);

      $token = bin2hex(random_bytes(8));
      $coverage = $this->coverage ? "{$directory}/coverage.json" : null;

      $environment = $this->environment;
      $environment['BOOTGLY_TEST_WORKER'] = $token;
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

      // ! Keep worker STDIN on /dev/null and send coordinator commands over fd 3
      //   on POSIX so suites spawning children with `0 => STDIN` never inherit
      //   buffered pipe data or contend for the worker control stream.
      if (DIRECTORY_SEPARATOR !== '\\') {
         $control = 3;
         $environment['BOOTGLY_TEST_WORKER_FD'] = '3';
         $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
            3 => ['pipe', 'r'],
         ];
      }
      else {
         $control = 0;
         unset($environment['BOOTGLY_TEST_WORKER_FD']);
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

      return [
         'slot' => $slot,
         'token' => $token,
         'directory' => $directory,
         'coverage' => $coverage,
         'Process' => $Process,
         'PID' => (int) $status['pid'],
         'control' => $control,
         'pipes' => $pipes,
         'stdout' => '',
         'stderr' => '',
         'closing' => false,
         'inflight' => null,
      ];
   }

   /**
    * Send the next suite assignment to an idle worker over its control pipe.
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

      $control = $worker['control'];
      if (is_resource($worker['pipes'][$control])) {
         @fwrite($worker['pipes'][$control], "RUN {$index} {$nonce} {$file}\n");
      }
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
      $control = $worker['control'];
      if (is_resource($worker['pipes'][$control])) {
         @fwrite($worker['pipes'][$control], "QUIT\n");
         @fclose($worker['pipes'][$control]);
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

      // ! Probe group ownership BEFORE proc_close() reaps the leader PID
      $PID = $worker['PID'];
      $ownedGroup = $PID > 0
         && function_exists('posix_getpgid')
         && @posix_getpgid($PID) === $PID;

      // @ Reap the worker and kill any orphaned descendants in its process group
      $exitCode = $status['exitcode'];
      $signal = $status['termsig'];
      $closed = proc_close($worker['Process']);
      if ($exitCode === -1 && $closed >= 0) {
         $exitCode = $closed;
      }
      if ($ownedGroup && function_exists('posix_kill')) {
         @posix_kill(-$PID, defined('SIGKILL') ? (int) SIGKILL : 9);
      }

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
    * Terminate and reap every remaining worker subprocess and its process group.
    *
    * @param array<int, WorkerSlot> $pool
    */
   private function abort (array &$pool): void
   {
      $sigterm = defined('SIGTERM') ? (int) SIGTERM : 15;
      $sigkill = defined('SIGKILL') ? (int) SIGKILL : 9;

      // @ Phase 1: close control pipe and send SIGTERM to each worker process group
      foreach ($pool as &$worker) {
         $control = $worker['control'];
         if (is_resource($worker['pipes'][$control])) {
            @fclose($worker['pipes'][$control]);
         }
         if ($worker['PID'] > 0) {
            self::signal($worker['PID'], $sigterm);
         }
         @proc_terminate($worker['Process'], $sigterm);
      }
      unset($worker);

      // @ Phase 2: brief grace window for clean teardown before SIGKILL
      $deadline = microtime(true) + 0.5;
      while (microtime(true) < $deadline) {
         $alive = false;
         foreach ($pool as $worker) {
            $status = proc_get_status($worker['Process']);
            if ($status['running']) {
               $alive = true;
               break;
            }
         }
         if ($alive === false) {
            break;
         }
         usleep(20_000);
      }

      // @ Phase 3: force-kill any survivor and close every pipe + process handle
      foreach ($pool as &$worker) {
         if ($worker['PID'] > 0) {
            self::signal($worker['PID'], $sigkill);
         }
         @proc_terminate($worker['Process'], $sigkill);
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
    * Signal a worker's entire process group only when it owns its own group
    * (`pgid === pid`), otherwise signal only the worker PID itself.
    */
   private static function signal (int $PID, int $signal): void
   {
      if ($PID <= 0 || function_exists('posix_kill') === false) {
         return;
      }

      if (function_exists('posix_getpgid') && @posix_getpgid($PID) === $PID) {
         @posix_kill(-$PID, $signal);
      }

      @posix_kill($PID, $signal);
   }

   /**
    * Best-effort recursive removal of the temporary worker workspace without
    * following symlinks.
    */
   private static function purge (string $path): void
   {
      $state = @lstat($path);
      if (is_array($state) === false) {
         return;
      }
      if (((int) $state['mode'] & 0o170000) !== 0o040000) {
         @unlink($path);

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
