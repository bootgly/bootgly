<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\commands;


use const BOOTGLY_ROOT_DIR;
use const BOOTGLY_TTY;
use const BOOTGLY_VERSION;
use const BOOTGLY_WORKING_DIR;
use const DIRECTORY_SEPARATOR;
use const E_COMPILE_ERROR;
use const E_CORE_ERROR;
use const E_ERROR;
use const E_PARSE;
use const E_RECOVERABLE_ERROR;
use const E_USER_ERROR;
use const FILE_APPEND;
use const FILTER_VALIDATE_BOOL;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const LOCK_EX;
use const PHP_BINARY;
use const PHP_EOL;
use const SIG_IGN;
use const SIG_UNBLOCK;
use const SIGINT;
use const SIGKILL;
use const SIGPIPE;
use const SIGTERM;
use const STDERR;
use const STDIN;
use const STDOUT;
use const STR_PAD_LEFT;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function array_filter;
use function array_intersect_key;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_splice;
use function array_unique;
use function array_values;
use function basename;
use function bin2hex;
use function chmod;
use function chr;
use function clearstatcache;
use function cli_get_process_title;
use function cli_set_process_title;
use function closedir;
use function constant;
use function count;
use function defined;
use function dirname;
use function error_get_last;
use function escapeshellarg;
use function explode;
use function extension_loaded;
use function fclose;
use function feof;
use function fflush;
use function fgets;
use function file_get_contents;
use function file_put_contents;
use function filter_var;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function gc_collect_cycles;
use function get_cfg_var;
use function get_included_files;
use function get_resources;
use function getcwd;
use function getenv;
use function getmypid;
use function glob;
use function hash;
use function hash_equals;
use function implode;
use function in_array;
use function ini_get;
use function ini_parse_quantity;
use function ini_set;
use function is_array;
use function is_bool;
use function is_dir;
use function is_file;
use function is_int;
use function is_link;
use function is_resource;
use function is_scalar;
use function is_string;
use function is_writable;
use function json_decode;
use function json_encode;
use function lstat;
use function ltrim;
use function max;
use function mb_strlen;
use function mb_substr;
use function microtime;
use function min;
use function ob_end_clean;
use function ob_start;
use function opcache_get_status;
use function opendir;
use function passthru;
use function pcntl_alarm;
use function pcntl_async_signals;
use function pcntl_exec;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_signal_get_handler;
use function pcntl_sigprocmask;
use function posix_geteuid;
use function posix_getpgid;
use function posix_getppid;
use function posix_kill;
use function posix_setpgid;
use function preg_match;
use function preg_replace;
use function printf;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function putenv;
use function random_bytes;
use function readdir;
use function realpath;
use function register_shutdown_function;
use function rename;
use function restore_error_handler;
use function rmdir;
use function round;
use function rtrim;
use function scandir;
use function set_error_handler;
use function set_time_limit;
use function sort;
use function sprintf;
use function stat;
use function str_contains;
use function str_ends_with;
use function str_pad;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function stream_get_meta_data;
use function stream_isatty;
use function stream_resolve_include_path;
use function stream_select;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function umask;
use function unlink;
use function usleep;
use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

use const Bootgly\ABI\BOOTSTRAP_FILENAME;
use const Bootgly\CLI;
use Bootgly\ABI\Code\__String;
use Bootgly\ABI\Code\__String\Escapeable\Text\Formattable;
use Bootgly\ABI\Context;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Process\Descendants;
use Bootgly\ACI\Process\Ending;
use Bootgly\ACI\Tests;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Benchmark;
use Bootgly\ACI\Tests\Benchmark\Artifacts;
use Bootgly\ACI\Tests\Benchmark\Configs;
use Bootgly\ACI\Tests\Benchmark\Configs\Options;
use Bootgly\ACI\Tests\Benchmark\Info;
use Bootgly\ACI\Tests\Benchmark\Manifest;
use Bootgly\ACI\Tests\Benchmark\Microbenchmark;
use Bootgly\ACI\Tests\Benchmark\Outcome;
use Bootgly\ACI\Tests\Benchmark\Provenance;
use Bootgly\ACI\Tests\Benchmark\Report;
use Bootgly\ACI\Tests\Benchmark\Result;
use Bootgly\ACI\Tests\Benchmark\Runner;
use Bootgly\ACI\Tests\Benchmark\Runtime;
use Bootgly\ACI\Tests\Benchmark\Summary;
use Bootgly\ACI\Tests\Coverage;
use Bootgly\ACI\Tests\Coverage\Changes;
use Bootgly\ACI\Tests\Coverage\Drivers\Native;
use Bootgly\ACI\Tests\Coverage\Drivers\Nothing;
use Bootgly\ACI\Tests\Coverage\Drivers\PCOV;
use Bootgly\ACI\Tests\Coverage\Drivers\XDebug;
use Bootgly\ACI\Tests\Coverage\Gate;
use Bootgly\ACI\Tests\Coverage\Snapshot;
use Bootgly\ACI\Tests\Results;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Outputs;
use Bootgly\ACI\Tests\Suites;
use Bootgly\ACI\Tests\Suites\Durations;
use Bootgly\ACI\Tests\Suites\Retries;
use Bootgly\ACI\Tests\Suites\Scheduler;
use Bootgly\ACI\Tests\Suites\Workers;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Environment;
use Bootgly\API\Environment\Agent;
use Bootgly\API\Environment\Workspaces;
use Bootgly\API\Projects;
use Bootgly\CLI\Command;
use Bootgly\CLI\Terminal;
use Bootgly\CLI\UI\Base\Fieldset;
use Bootgly\CLI\UI\Components\Alert;
use Bootgly\CLI\UI\Components\Chart\Gradient;
use Bootgly\CLI\UI\Components\Charts\Bars;
use Bootgly\CLI\UI\Components\Charts\Meter;
use Bootgly\CLI\UI\Components\Heatmap;
use Bootgly\CLI\UI\Components\Select;


class TestCommand extends Command
{
   use Formattable;

   /**
    * How many generations of nested `bootgly test` runs may exist at once.
    * A suite that re-execs the runner for a clean process is legitimate and
    * nests one level; a suite that re-enters ITSELF would nest forever.
    */
   private const int GENERATIONS = 4;
   /**
    * INI settings every interpreter the runner starts gets as `-d`: the
    * assertions re-exec, the `--parallel` workers and the isolated `JIT: false`
    * children. PHP hands a child none of its parent's `-d`, so any setting
    * that is not named here falls back to php.ini in all of them:
    *
    * - `auto_prepend_file` runs before the framework boots, where a run
    *   redirects its storage: without it, a suite writes to the real storage
    *   directory. Such a file sets the variable `BOOTGLY_STORAGE_DIR` when it is
    *   unset; the constant would beat the variable each parallel worker is given,
    *   and put all of them in one directory;
    * - the engine and the coverage backends read `memory_limit`, `opcache.*`,
    *   `pcov.*` and `xdebug.mode` at startup (`opcache.enable_cli=0` for the
    *   Native driver, `pcov.enabled=1` for PCOV, `xdebug.mode=coverage`);
    * - `zend.exception_ignore_args` decides whether a trace holds arguments —
    *   what a spec that looks for a secret in one reads.
    *
    * @var array<int,string>
    */
   private const array SETTINGS = [
      'auto_prepend_file',
      'memory_limit',
      'opcache.enable',
      'opcache.enable_cli',
      'opcache.jit',
      'opcache.jit_buffer_size',
      'opcache.jit_hot_func',
      'opcache.jit_hot_return',
      'opcache.jit_max_exit_counters',
      'pcov.directory',
      'pcov.enabled',
      'pcov.exclude',
      'xdebug.mode',
      'zend.exception_ignore_args',
   ];

   /**
    * Where a process died when no case was under way: a boot, a teardown.
    */
   private const array OUTSIDE = ['case' => 0, 'file' => null];
   /**
    * How much of each text of a failed case a trace keeps: it is written again
    * for every case, with all that failed before.
    */
   private const int EXCERPT = 1_000;
   /**
    * Descriptor that marks an isolated child and every process it starts, apart
    * from the one of the worker it may run in (`Workers`).
    */
   private const int MARK = 9;

   // * Config
   public int $group = 1;

   // * Data
   // @ Command
   public string $name = 'test';
   public string $description = 'Perform Bootgly tests';

   /** @var array<string,array<string>> */
   public array $options = [
      'Increase the verbosity of the command' => ['-v', '-vv', '-vvv'],
      'Run the Bootgly framework suites (from a kit)' => ['--bootgly'],
      'Run the Console platform suites' => ['--console'],
      'Run the Web platform suites' => ['--web'],
      'Enable code coverage (auto-detected driver)' => ['--coverage'],
      'Coverage driver: @#Cyan:xdebug | pcov | native | nothing@;' => ['--coverage-driver=DRIVER'],
      'Native driver mode: @#Cyan:strict | parity@; @#Black:(default: strict)@;' => ['--coverage-native-mode=MODE'],
      'Coverage report: @#Cyan:text | html | clover@; @#Black:(default: text)@;' => ['--coverage-report=FORMAT[:PATH]'],
      'Show uncovered/covered lines per file; with a git RANGE, measure only the lines it changed' => ['--coverage-diff[=RANGE]'],
      'Measure every PHP source under DIR — files no test loaded count at zero' => ['--coverage-path=DIR'],
      'Fail when covered statements are below PERCENT @#Black:(0-100)@;' => ['--coverage-floor=PERCENT'],
      'Fail when a class, trait or enum has no covered statement' => ['--coverage-classes'],
      'Export raw coverage snapshot JSON to PATH (for parallel or sharded merges)' => ['--coverage-export=PATH'],
      'Merge raw coverage snapshots (paths/glob) and render/gate without running suites' => ['--coverage-merge=GLOB'],
      'Run suites in parallel across N isolated workers @#Black:(default: 1; bare/auto = CPU count)@;' => ['--parallel[=N|auto]'],
      'Run only shard K of N using LPT deterministic partitioning' => ['--shard=K/N'],
      'Run each failed suite again, alone, up to N times; one that then passes is reported as flaky @#Black:(default: never; at most 3 failed suites)@;' => ['--retry=N'],
      'Print the N slowest test suites @#Black:(default: 10)@;' => ['--durations[=N]'],
      'Load historical suite durations JSON for LPT scheduling and sharding' => ['--durations-in=PATH'],
      'Write measured suite durations JSON to PATH' => ['--durations-out=PATH'],
      'Output view, rendering only: @#Cyan:list | heatmap@; @#Black:(default: heatmap on a terminal)@;' => ['--view=MODE'],
      'List output depth: @#Cyan:suite | case | assertion@; @#Black:(default: suite for a full run into a pipe or file, assertion otherwise)@;' => ['--output=LEVEL'],
      'Stop at the first failing case @#Black:(default: report every failure)@;' => ['--fail-fast'],
      'Show help information' => ['--help', '-h'],
   ];

   // * Metadata
   /** Output view resolved from --view — RENDERING only (list | heatmap) */
   private string $view = 'list';
   /** List output depth resolved from --output — RENDERING only */
   private Outputs $Level = Outputs::Assertion;
   /**
    * Run everything the run was asked to run instead of stopping at the first
    * failing case.
    *
    * The run's contract, decided by `--fail-fast` alone: never by the view,
    * never by the run's shape, never by the agent mode. Kept apart from
    * `$view` so that how the output is rendered — a log, a dashboard, the JSON
    * document — can never change what the run measures. A suite autoboot's own
    * `exitOnFailure: true` only matters for Suites driven outside the runner
    * (the self-test probes): here it is overridden by the contract.
    */
   private bool $sweeping = false;
   /** Failed test cases accumulated across heatmap-mode suites */
   private int $failures = 0;
   /** Whether the coverage step passed — a failed gate or measurement fails the run */
   private bool $gated = true;
   /** Whether durations persistence succeeded — tracked apart from coverage gate */
   private bool $persisted = true;
   /** How many workers died with every suite of theirs reported: the run failed, no suite did */
   private int $deaths = 0;
   /** POSIX signal number (`SIGINT`/`SIGTERM`) that interrupted a parallel pool */
   private int $interrupted = 0;
   /** Set once the sweep reached its own end — an abrupt end leaves it false */
   private bool $completed = false;
   /** Whether the results document says `passed` and was not written yet: the process has still to end */
   private bool $document = false;
   /** True when this process runs as an internal parallel worker subprocess */
   public private(set) bool $worker = false;
   /** True when this process runs as an isolated `JIT: false` child subprocess */
   public private(set) bool $isolated = false;
   /**
    * Interpreter options every runner this one starts gets — composed once, by `forward()`.
    *
    * @var list<string>
    */
   private array $settings = [];
   /** Script every worker of this run starts — resolved once, by `run()` */
   private string $entry = '';
   /** Active scope flag (`bootgly`, `console`, `web`) forwarded to isolated children */
   private null|string $scopeFlag = null;
   /** Active working directory forwarded to isolated children */
   private null|string $workerCwd = null;
   /** Active coverage driver name forwarded to isolated children */
   private null|string $coverageDriver = null;
   /** Active native coverage mode forwarded to isolated children */
   private string $coverageNativeMode = Native::MODE_STRICT;
   /** Active coverage instance (serial run or parallel worker) for merging isolated snapshots */
   private null|Coverage $Coverage = null;
   /**
    * Raw coverage snapshots collected from isolated `JIT: false` child runs.
    *
    * @var array<int, Snapshot>
    */
   private array $IsolatedSnapshots = [];
   /**
    * Coverage collection errors encountered in isolated `JIT: false` child runs.
    *
    * @var array<int, string>
    */
   private array $isolatedCoverageErrors = [];
   /** True when a serial run was halted early by a `--fail-fast` isolated child */
   private bool $isolatedFailFastAborted = false;
   /** Coordinator parent PID recorded at parallel worker startup */
   private int $parentPid = 0;
   /** Slot directory of this parallel worker, `''` outside one */
   private string $slot = '';
   /** True when this run executes standalone `--coverage-merge` without suites */
   private bool $merged = false;
   /** The running sweep — the verdict handler reads its tally after an abrupt end */
   private null|Suites $Suites = null;
   /**
    * The Suite currently under the runner.
    *
    * Its own tally is the only failure record that survives the exit() that
    * exit-on-failure performs mid-sweep — `Suites::iterate()` never gets to
    * count it. Self-test probes build throwaway Suites of their own and fail
    * them deliberately; those are different objects and never land here.
    */
   private null|Suite $Suite = null;
   /** Active suite index (1-based) for exception and fail-fast tallying */
   private int $suite = 0;
   /** Active suite tests path for exception and fail-fast tallying */
   private string $title = '';
   /** Whether tally() already printed the active suite's line */
   private bool $tallied = false;
   /**
    * How many times each failed case of the active suite runs again — read from
    * it when it returns, or from the isolated child that ran it.
    *
    * @var null|array<int,int>
    */
   private null|array $retries = null;
   /**
    * How the process of the active suite died, when it is an isolated child: the
    * case that was under way there (`file` empty when nobody knows, `null` when
    * it died outside every case), and what ended it. `null` when none did.
    *
    * @var null|array{case:int,file:null|string,message:string}
    */
   private null|array $death = null;
   /** File where the active suite keeps what a SIGKILL would lose, `''` when no retry would read it */
   private string $trace = '';
   /** Caller Display mask saved at the start of the active suite */
   private int $segments = Display::MESSAGE;
   // # Live card
   /** Rows painted by the previous live card frame */
   private int $rows = 0;
   /** Last live repaint timestamp — `0.0` while no live frame was painted */
   private float $painted = 0.0;
   /** PID that owns the runner and the live card — forked children must stay silent */
   private int $owner = 0;
   /** The first run of this process: one that a suite of it makes here ends nothing of it */
   private static null|self $Runner = null;
   /** What finds every process the suites of this run started, when they run in this very process */
   private null|Descendants $Descendants = null;


   public function run (array $arguments = [], array $options = []): bool
   {
      // ? Subcommand: benchmark
      if (($arguments[0] ?? null) === 'benchmark') {
         return $this->benchmark(
            array_slice($arguments, 1),
            $options
         );
      }

      // ! Read before any suite can change a setting or the working directory:
      //   every runner started from here on must begin the way this one did
      $settings = $this->forward();
      /** @var array<int,string> $argv */
      $argv = (array) ($_SERVER['argv'] ?? []);
      $entry = $argv[0] ?? '';
      $entry = is_file($entry) ? $entry : BOOTGLY_ROOT_DIR . 'bootgly';
      $this->entry = realpath($entry) ?: $entry;

      // ? Under `zend.assertions=-1` (production INI — the PHP 8.5 CLI package
      //   default) every native assert() is compiled out at parse time and can
      //   NEVER be re-enabled at runtime: thousands of `yield assert(...)`
      //   cases would pass vacuously and the sweep would lie green. Re-exec
      //   this exact command once with assertions forced on; the cfg var marker
      //   stops a loop if the flag cannot take effect. The marker rides the
      //   re-exec'd command line only — an environment marker would be
      //   inherited by every process the suites spawn, silencing this guard in
      //   children that never re-executed and letting them run hollow.
      if (ini_get('zend.assertions') !== '1' && get_cfg_var('bootgly.assertions') === false) {
         $command = $argv === [] ? [BOOTGLY_ROOT_DIR . 'bootgly', 'test'] : $argv;

         // @ Replace this process when the platform allows it...
         if (function_exists('pcntl_exec')) {
            pcntl_exec(
               PHP_BINARY,
               [...$settings, ...$command],
               getenv()
            );
         }

         // @ ...or degrade to a child run with the same exit code.
         $line = escapeshellarg(PHP_BINARY);
         foreach ([...$settings, ...$command] as $part) {
            $part = escapeshellarg($part);
            $line .= " {$part}";
         }
         $code = 1;
         passthru($line, $code);
         exit($code);
      }

      // ! Keep explicit project-local roots passed to Context::bind() inside
      //   in-process tests even when BOOTGLY_STORAGE_DIR is set for the test
      //   runner (user redirect or parallel worker slot), while keeping
      //   BOOTGLY_STORAGE_DIR intact in the environment for spawned subprocesses.
      Context::$override = false;

      // ! Worker detection — parallel worker subprocesses spawned by `Workers`
      //   skip agent auto-detection, generation increment, temporary sweeps,
      //   and human banners. Immediately clear the worker markers from the
      //   process environment so suites that spawn nested `bootgly test`
      //   children (coverage probes, harness/verdict tests) NEVER inherit
      //   worker mode and block on control IO.
      $workerSocket = getenv('BOOTGLY_TEST_WORKER_SOCKET');
      $workerToken = getenv('BOOTGLY_TEST_WORKER');
      $workerMode = getenv('BOOTGLY_TEST_WORKER_MODE');
      $workerCoverage = getenv('BOOTGLY_TEST_WORKER_COVERAGE');
      $this->worker = (is_string($workerSocket) && $workerSocket !== '')
         || (is_string($workerToken) && $workerToken !== '');
      if ($this->worker) {
         putenv('BOOTGLY_TEST_WORKER_SOCKET');
         putenv('BOOTGLY_TEST_WORKER');
         putenv('BOOTGLY_TEST_WORKER_MODE');
         putenv('BOOTGLY_TEST_WORKER_COVERAGE');
         unset(
            $_ENV['BOOTGLY_TEST_WORKER_SOCKET'],
            $_ENV['BOOTGLY_TEST_WORKER'],
            $_ENV['BOOTGLY_TEST_WORKER_MODE'],
            $_ENV['BOOTGLY_TEST_WORKER_COVERAGE'],
            $_SERVER['BOOTGLY_TEST_WORKER_SOCKET'],
            $_SERVER['BOOTGLY_TEST_WORKER'],
            $_SERVER['BOOTGLY_TEST_WORKER_MODE'],
            $_SERVER['BOOTGLY_TEST_WORKER_COVERAGE']
         );
      }

      // ! Isolated child detection — a `JIT: false` Suite runs in a fresh child
      //   PHP process started with `-d opcache.jit=0`, authenticated via a
      //   parent-owned one-use `0600` claim inside its `0700` workspace and
      //   counted in `BOOTGLY_TEST_DEPTH`. Clear markers immediately so nested
      //   test invocations inside the suite never inherit isolation mode.
      $isolatedDir = getenv('BOOTGLY_TEST_ISOLATE_DIR');
      $isolatedToken = getenv('BOOTGLY_TEST_ISOLATE_TOKEN');
      $hasIsolatedMarkers = (is_string($isolatedDir) && $isolatedDir !== '')
         || (is_string($isolatedToken) && $isolatedToken !== '');
      if ($hasIsolatedMarkers) {
         foreach (['BOOTGLY_TEST_ISOLATE_DIR', 'BOOTGLY_TEST_ISOLATE_TOKEN'] as $variable) {
            putenv($variable);
            unset($_ENV[$variable], $_SERVER[$variable]);
         }
      }

      // ? Mutual exclusion — never allow worker mode and isolated mode together
      if ($this->worker && $hasIsolatedMarkers) {
         fwrite(STDERR, '[test] Cannot combine parallel worker mode and isolated suite mode.' . PHP_EOL);

         return false;
      }

      $isolatedClaim = null;
      if ($hasIsolatedMarkers) {
         $isolatedClaim = $this->claim(
            is_string($isolatedDir) ? $isolatedDir : '',
            is_string($isolatedToken) ? $isolatedToken : ''
         );
         if ($isolatedClaim === null) {
            fwrite(STDERR, '[test] Invalid or missing isolated suite claim.' . PHP_EOL);

            return false;
         }
         $this->isolated = true;
      }

      // ? A suite may re-exec `bootgly test` to get a process of its own (the
      //   E2E pattern). Nothing in that child stops it from re-entering the
      //   same suite — same working directory, same scope, same index — so
      //   the generation travels in the environment and the chain is refused
      //   here. A runaway re-exec is a fork bomb, not a test failure.
      //   Internal parallel workers keep the coordinator's generation depth so
      //   pool dispatch does not consume a nesting slot.
      if ($this->worker === false) {
         $generation = (int) getenv('BOOTGLY_TEST_DEPTH');
         if ($generation >= self::GENERATIONS) {
            fwrite(
               STDERR,
               '[test] refusing to nest deeper: ' . self::GENERATIONS
               . ' generations of `bootgly test` are already running — a suite is re-executing'
               . ' the runner in a loop.' . PHP_EOL
            );

            return false;
         }
         putenv('BOOTGLY_TEST_DEPTH=' . ($generation + 1));
      }

      // ! Socket teardown
      // Suites that drive a live server keep TLS sessions open by design (the
      // client pool, an E2E harness leg). PHP flushes a TLS `close_notify` on
      // each one while destroying resources — after the pcntl handlers are
      // already gone, so a peer that went away first turns that write into a
      // fatal SIGPIPE and a fully green run still exits 141. Close them here,
      // where the signal can still be ignored. Forked children inherit this
      // callback, so only the process that registered it may run it.
      if (function_exists('pcntl_signal')) {
         // ! Ignore SIGPIPE process-wide before any suite runs so forked helper
         //   children that inherit open TLS streams from an earlier suite never
         //   die with signal 13 during PHP shutdown resource teardown.
         pcntl_signal(SIGPIPE, SIG_IGN, false);

         $owner = getmypid();
         register_shutdown_function(static function () use ($owner): void {
            if (getmypid() !== $owner) {
               return;
            }

            pcntl_signal(SIGPIPE, SIG_IGN, false);

            foreach (get_resources('stream') as $Stream) {
               $metadata = @stream_get_meta_data($Stream);
               if (str_contains($metadata['stream_type'], 'socket')) {
                  @fclose($Stream);
               }
            }
         });
      }

      // ! Agent detection
      // When an AI agent drives `bootgly test`, the `bootgly` executable
      // re-invokes itself via proc_open with a pipe on fd 1, drains the
      // pipe, strips ANSI, and extracts the last valid JSON document.
      // So we only need to:
      //   - enable Results collection
      //   - suppress the framework's own human output (guards on Results::$enabled)
      //   - emit Results::encode() at the end
      if ($this->worker) {
         if ($workerMode === 'agent') {
            Display::show(Display::NONE);
            Results::$enabled = true;
            Results::$agent = 'worker';
         }
      }
      else if ($this->isolated && $isolatedClaim !== null) {
         if ($isolatedClaim['mode'] === 'agent') {
            Display::show(Display::NONE);
            Results::$enabled = true;
            Results::$agent = 'isolated';
         }
      }
      else {
         $Agent = Agent::detect();
         if ($Agent->detected) {
            Display::show(Display::NONE);
            Results::$enabled = true;
            Results::$agent = $Agent->name;
         }
      }

      // ! Verdict
      // The status must never depend on the renderer, and a sweep that dies
      // mid-run must never read as green: an end that did not pass through
      // run()'s own return IS a failure. Registered after the `benchmark`
      // subcommand branch, so a measurement run is never touched.
      $owner = getmypid();
      self::$Runner ??= $this;
      register_shutdown_function(function () use ($owner): void {
         // ? Forked children (E2E server workers), parallel workers, and
         //   isolated `JIT: false` children never emit the top-level verdict —
         //   the coordinating runner owns it
         if (getmypid() !== $owner || $this->worker || $this->isolated) {
            return;
         }

         $Suites = $this->Suites;

         // ! The suite the runner was inside when the run ended. Its own tally
         //   is the only record of a failure that stopped the sweep: exit-on-
         //   failure exits from within, so Suites::iterate() never counts it.
         //   Self-test probes build throwaway Suites and fail them on purpose;
         //   those are different objects and never land here.
         $Suite = $this->Suite;
         $stopped = ($Suite->failed ?? 0) > 0 && $this->completed === false;
         $failed = ($Suites->failed ?? 0) + ($stopped ? 1 : 0) + $this->failures;

         // ? A fail-fast exit inside Tester::fail() or an abrupt mid-suite exit
         //   skipped test()'s finally: surface any muted failures, settle
         //   unreached cases if summarize() never ran, and emit the suite line
         if ($stopped && $this->tallied === false && $Suite !== null) {
            $quiet = $this->view === 'heatmap';
            $this->replay($Suite, $this->segments, $quiet, $this->Level);
            Display::$segments = $this->segments;
            Suite::$quiet = $quiet;
            Suite::$output = $this->Level;
            if (isSet($Suite->finished) === false && $this->Level === Outputs::Suite && $quiet === false) {
               $Suite->summarize();
            }
            $this->tally($Suite, $this->suite, $this->title);
         }

         // ? Interrupted by SIGINT/SIGTERM during parallel pool execution:
         //   report signal termination honestly and preserve exit(128 + signal)
         if ($this->interrupted !== 0) {
            $tally = $Suites === null
               ? 'no suite ran'
               : "{$Suites->total} suites: {$failed} failed,"
                  . " {$Suites->skipped} skipped, {$Suites->passed} passed";
            $this->watch('INTERRUPTED', "{$tally} (signal {$this->interrupted})");

            return;
         }

         // ! A verdict on STDERR — immune to stdout draining, to Display
         //   muting and to a stdout buffer the process never got to flush. It
         //   waits for the end of the process, so one that did not pass is told
         //   here too (`watch()`): whatever ends the process, a run that failed
         //   is never silent. Agents read the JSON document instead, so their
         //   pure-stdout contract stays intact.
         if (Results::$enabled === false) {
            if ($this->merged) {
               $verdict = $this->gated && $this->completed ? 'PASSED' : 'FAILED';
               $tally = $this->gated ? 'coverage merged' : 'coverage failed';
            }
            else {
               $tally = $Suites === null
                  ? 'no suite ran'
                  : "{$Suites->total} suites: {$failed} failed,"
                     . " {$Suites->skipped} skipped, {$Suites->passed} passed"
                     . ($Suites->flaky > 0 ? ", {$Suites->flaky} flaky" : '');
               if ($this->gated === false) {
                  $tally .= ', coverage failed';
               }
               if ($this->persisted === false) {
                  $tally .= ', durations failed';
               }
               if ($this->deaths > 0) {
                  $tally .= $this->deaths === 1 ? ', 1 worker died' : ", {$this->deaths} workers died";
               }
               // ? A sweep that ended early because a case failed is FAILED, not
               //   incomplete — exit-on-failure is a deliberate end, not a hijack.
               $verdict = match (true) {
                  $failed > 0, $this->gated === false, $this->persisted === false, $this->deaths > 0 => 'FAILED',
                  $this->completed === false => 'INCOMPLETE',
                  default => 'PASSED',
               };
            }
         }
         else {
            $verdict = $this->document && Results::compile()['result'] === 'passed' ? 'PASSED' : '';
            $tally = '';
         }

         $this->watch($verdict, $tally);

         // ?: run() returned — Commands::route() already maps its verdict
         if ($this->completed === true) {
            return;
         }

         // : The sweep never reached its own end, so the status has to be
         //   corrected — but calling exit() here would cancel every shutdown
         //   callback registered after this one, and the suites register the
         //   ones that reap forked server workers and restore the terminal.
         //   Registering the correction as its OWN callback appends it to the
         //   end of the queue, so everything else still runs first.
         register_shutdown_function(static fn () => exit(1));
      });

      // ! Contract
      // The run executes everything it was asked to run — every suite of a
      // full run, every case of a targeted one — and reports every failure.
      // `--fail-fast` is the explicit opt-in to stop at the first failing case:
      // a human debugging one failure, an agent that wants the first one fast.
      // Never derived from the view, never from the run's shape, never from the
      // agent mode: how the output is rendered must not change what the run
      // measures.
      $failFast = $options['fail-fast'] ?? false;
      if ($failFast !== false && $failFast !== true) {
         $Output = CLI->Terminal->Output;
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid --fail-fast value '{$failFast}': it is a switch, pass it bare.@.;";
         $Alert->render();

         return false;
      }
      $this->sweeping = $failFast === false;

      // ! View — RENDERING only
      // ? A targeted run (suite/case index) defaults to the list: the index
      //   means "debug this one", and assertion-level output is the point.
      $targeted = ((int) ($arguments[0] ?? 0)) > 0;
      $view = strtolower((string) ($options['view'] ?? ($targeted ? 'list' : 'heatmap')));
      if (in_array($view, ['list', 'heatmap'], true) === false) {
         $Output = CLI->Terminal->Output;
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid --view '{$view}'. Use: list | heatmap.@.;";
         $Alert->render();

         return false;
      }
      // ? The heatmap is a whole-run dashboard: it cannot paint a run that
      //   stops at its first red case (Tester::fail() never exits a quiet
      //   run). An EXPLICIT heatmap with --fail-fast is a contradiction that
      //   fails loud instead of being silently discarded; the implicit default
      //   just renders the list.
      if ($this->sweeping === false && $view === 'heatmap' && isSet($options['view'])) {
         $Output = CLI->Terminal->Output;
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         // ? Short on purpose, tokens first: the Alert crops to the terminal width
         $Alert->message = 'Drop --view or --fail-fast: the heatmap needs the whole run.@.;';
         $Alert->render();

         return false;
      }

      // ! Output — RENDERING only: how deep the list view goes
      $output = $options['output'] ?? null;
      $Level = is_string($output) ? Outputs::tryFrom(strtolower($output)) : null;
      if ($output !== null && $Level === null) {
         $value = $this->clean(is_string($output) ? $output : '');
         if (Results::$enabled) {
            fwrite(STDERR, "[test] Invalid --output '{$value}'. Use: suite | case | assertion." . PHP_EOL);

            return false;
         }

         $Output = CLI->Terminal->Output;
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid --output '{$value}'. Use: suite | case | assertion.@.;";
         $Alert->render();

         return false;
      }
      // ? The heatmap renders its own cards: an explicit pair is a contradiction
      if ($output !== null && $view === 'heatmap' && isSet($options['view'])) {
         if (Results::$enabled) {
            fwrite(STDERR, '[test] Drop --output or --view: the heatmap renders its own cards.' . PHP_EOL);

            return false;
         }

         $Output = CLI->Terminal->Output;
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         // ? Short on purpose, tokens first: the Alert crops to the terminal width
         $Alert->message = 'Drop --output or --view: the heatmap renders its own cards.@.;';
         $Alert->render();

         return false;
      }

      // ? Rendering — the heatmap is a LIVE dashboard, so it only earns the
      //   IMPLICIT default when stdout is a terminal that can paint it. A
      //   redirected or piped run is a log (CI, `> out.log`) and renders the
      //   list, which reports every case as it happens — without giving up the
      //   sweep, because the contract above already settled that. An explicit
      //   `--view=heatmap` still renders the cards anywhere.
      // ? BOOTGLY_TTY answers for STDIN, so it cannot decide this alone; the
      //   env override still wins for emulated terminals (e.g. WASM/xterm.js).
      $interactive = match (getenv('BOOTGLY_TTY')) {
         '1' => true,
         '0' => false,
         default => defined('STDOUT') && function_exists('stream_isatty') && stream_isatty(STDOUT),
      };
      // ? A full run that is a log (CI, a pipe, a file) prints one line per
      //   suite; a targeted run ("debug this one") or a terminal keeps every
      //   assertion. A failed case prints in full at every level.
      $Level ??= $targeted === false && $interactive === false
         ? Outputs::Suite
         : Outputs::Assertion;
      $this->view = match (true) {
         // ? Agents consume the JSON results document — no view paints over it
         Results::$enabled => 'list',
         // ? An implicit heatmap cannot survive a run that stops at its first red
         $this->sweeping === false => 'list',
         // ? An explicit output depth is the list's (an explicit heatmap was refused)
         $output !== null => 'list',
         $view === 'heatmap' && $interactive === false && isSet($options['view']) === false => 'list',
         default => $view,
      };

      // ! Reap temporaries orphaned by interrupted past runs (age- and
      //   ownership-guarded; production surfaces are never matched). Silent:
      //   a shared-/tmp permission race must never break a test run.
      if ($this->worker === false && $this->isolated === false) {
         try {
            Temporaries::sweep();
         }
         catch (Throwable) {
            // ...
         }
      }

      // ! Tester
      // * Config
      $this->Level = $Level;
      // ? Global -v/-vv/-vvv raises the detail of assertion failure Fallbacks
      Assertion::$verbosity = $this->verbosity;

      // !
      // arguments
      // @@ Indices are 1-based — an explicit `0` (or any non-index) used to
      //    fall through to the full sweep, so a typo silently cost every suite
      foreach (['suite', 'case'] as $position => $label) {
         // ? Omitted — the full run is the intended default
         if ( isSet($arguments[$position]) === false ) {
            continue;
         }
         // ? A real index
         if ( (int) $arguments[$position] > 0 ) {
            continue;
         }

         $Output = CLI->Terminal->Output;
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Test {$label} index is 1-based: {$arguments[$position]} given (omit it to run all).";
         $Alert->render();

         return false;
      }
      // # suite index
      $suite_index = (int) ($arguments[0] ?? 0);
      // # case index
      $case_index = (int) ($arguments[1] ?? 0);

      // ! Suite source — a platform flag (`--bootgly`, `--console`, `--web`)
      //   overrides everything; with none, the author context runs its own
      //   registry and a kit resolves the scope from the WORKING DIRECTORY.
      //   Whatever resolves, the run's FIRST line states it: the executed set
      //   may depend on where the user stands only if the run says so.
      $registry = null;
      $prefix = '';
      $scope = '';
      $selector = BOOTGLY_ROOT_DIR === BOOTGLY_WORKING_DIR ? 'Bootgly (author)' : 'workspace';
      $Suites = null;
      $this->scopeFlag = null;
      $workerCwd = null;
      $isolatedCustomSuite = $this->isolated
         && $isolatedClaim !== null
         && $isolatedClaim['registered'] === false;
      if ($isolatedCustomSuite === false) {
         foreach (['bootgly' => 'Bootgly/', 'console' => 'Console/', 'web' => 'Web/'] as $flag => $folder) {
            if (isSet($options[$flag]) === false) {
               continue;
            }

            $this->scopeFlag = $flag;

            // ? The author context already runs its own registry natively
            if ($flag === 'bootgly' && BOOTGLY_ROOT_DIR === BOOTGLY_WORKING_DIR) {
               break;
            }

            $file = BOOTGLY_WORKING_DIR . "{$folder}tests/" . BOOTSTRAP_FILENAME;
            if (is_file($file) === false) {
               // ? STDERR — immune to the test wrapper's stdout draining
               $platform = rtrim($folder, '/');
               fwrite(
                  STDERR,
                  "No {$folder} test registry found — initialize the platform first "
                  . "(project wizard or `git submodule update --init {$platform}`)." . PHP_EOL
               );

               return false;
            }

            $registry = $file;
            $prefix = $folder;
            $scope = "--{$flag}";
            $selector = $scope;

            break;
         }

         // ? Platform checkouts (bootgly-web / bootgly-console developing
         //   themselves) are consumer contexts whose working registry IS the
         //   platform registry — the kit contract below must not swallow them
         $checkout = Workspaces::detect() === Workspaces::Platform;
         if ($registry === null && BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR && $checkout === true) {
            $registry = BOOTGLY_WORKING_DIR . 'tests/' . BOOTSTRAP_FILENAME;
         }
         elseif ($registry === null && BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR) {
            // # Kit — the working directory decides the scope
            $paths = $this->survey();
            // ? A registry that exists but cannot be read was already reported:
            //   situating against an empty list would blame the registration
            if ($paths === null) {
               return false;
            }
            $situation = $this->situate($paths);

            // ? Standing outside projects/ — ask on a terminal, instruct headless
            if ($situation === null) {
               if (BOOTGLY_TTY === true && Results::$enabled === false) {
                  $situation = $this->pick($paths);
               }

               if ($situation === null) {
                  $this->instruct($paths);

                  return false;
               }
            }
            // ? Under projects/ but owned by no registered project — running
            //   EVERYTHING from inside something that looks like a project would
            //   hide a registration problem
            if ($situation === false) {
               fwrite(
                  STDERR,
                  '[test] ' . (string) getcwd() . ' is under projects/ but no registered project owns it'
                  . ' — register it in projects/Bootgly.projects.php (bootgly projects create/import).' . PHP_EOL
               );

               return false;
            }

            if ($situation === '') {
               // # Every registered project, one merged run
               $workerCwd = BOOTGLY_WORKING_DIR . 'projects';
               [$Suites, $executed, $missing, $broken] = $this->merge($paths);
               Tests::$registry = '';
               $scope = 'projects/';
               $selector = 'projects/ (all projects)';

               // ?
               if ($Suites === null) {
                  fwrite(
                     STDERR,
                     '[test] no registered project carries a tests/' . BOOTSTRAP_FILENAME
                     . ' — scaffold one with `bootgly projects create <Name> --yes`.' . PHP_EOL
                  );

                  return false;
               }

               // ! The set, before anything runs — totals say registered vs
               //   executed, so a partial merge can never read as the whole.
               //   Agents consume the JSON document on stdout, so their copy of
               //   the same fact goes to stderr: `suites.total` counts what RAN,
               //   and a run that silently drops a registered project reads as
               //   a complete one otherwise.
               if ($this->worker === false && $this->isolated === false) {
                  $stream = Results::$enabled === true ? STDERR : STDOUT;

                  fwrite($stream, "[test] scope: {$selector}" . PHP_EOL);
                  fwrite($stream, '[test] projects: ' . count($paths) . ' registered, ' . count($executed) . ' executed' . PHP_EOL);

                  if (Results::$enabled === false) {
                     $index = 1;
                     foreach ($executed as $path => $suites) {
                        $last = $index + $suites - 1;
                        $range = $suites === 1 ? "suite {$index}" : "suites {$index}-{$last}";
                        fwrite(STDOUT, "   projects/{$path} — {$range}" . PHP_EOL);
                        $index = $last + 1;
                     }
                  }
                  foreach ($missing as $path) {
                     fwrite($stream, "   projects/{$path} — no tests/" . BOOTSTRAP_FILENAME . ' (not executed)' . PHP_EOL);
                  }
                  foreach ($broken as $path) {
                     fwrite($stream, "   projects/{$path} — registry unreadable (not executed)" . PHP_EOL);
                  }
               }
            }
            else {
               // # One project
               $workerCwd = BOOTGLY_WORKING_DIR . "projects/{$situation}";
               $file = BOOTGLY_WORKING_DIR . "projects/{$situation}/tests/" . BOOTSTRAP_FILENAME;
               if (is_file($file) === false) {
                  fwrite(
                     STDERR,
                     "[test] projects/{$situation} carries no tests/" . BOOTSTRAP_FILENAME
                     . ' — scaffold one (see any `bootgly projects create` project) and register its suites.' . PHP_EOL
                  );

                  return false;
               }

               $registry = $file;
               $prefix = "projects/{$situation}/";
               $scope = $prefix;
               $selector = $prefix;
            }
         }
      }
      $this->workerCwd = $workerCwd;

      // ! The scope line — the first line of every human run (agents read the
      //   pure-JSON results document instead; the merged branch printed its
      //   own fuller set above). Written to the stream directly, as Output
      //   does: `echo` goes through PHP's output layer and marks the headers
      //   as sent, which breaks every `ini_set('session.*')` in the suites
      //   that follow.
      if ($this->worker === false && $this->isolated === false && Results::$enabled === false && $Suites === null) {
         $where = $registry ?? BOOTGLY_ROOT_DIR . 'tests/' . BOOTSTRAP_FILENAME;
         $where = str_replace([BOOTGLY_WORKING_DIR, BOOTGLY_ROOT_DIR], '', $where);
         fwrite(STDOUT, "[test] scope: {$selector} — {$where}" . PHP_EOL);
      }
      // options
      // # parallel, shard & durations
      $parallel = 1;
      $parallelOption = $options['parallel'] ?? null;
      if ($this->worker === false && $parallelOption !== null) {
         if ($parallelOption === true || (is_string($parallelOption) && strtolower(trim($parallelOption)) === 'auto')) {
            $parallel = Scheduler::detect();
         }
         else if (is_string($parallelOption) && preg_match('/\A[1-9][0-9]*\z/', trim($parallelOption)) === 1) {
            $parallel = (int) trim($parallelOption);
         }
         else {
            $given = $this->clean(is_string($parallelOption) ? $parallelOption : '');
            fwrite(STDERR, "[test] Invalid --parallel value '{$given}': use a positive integer or 'auto'." . PHP_EOL);

            return false;
         }
      }
      if ($targeted && $parallel > 1) {
         $parallel = 1;
      }
      if ($parallel > 1 && function_exists('proc_open') === false) {
         fwrite(STDERR, '[test] --parallel requires proc_open(), which is unavailable in this PHP build.' . PHP_EOL);

         return false;
      }

      // ! With a retry, every suite runs in the pool — in a pool of one when the
      //   run is serial: only a suite with a process of its own can be ended
      //   whole, and run again, before the run is over
      $retry = null;
      $retryOption = $options['retry'] ?? null;
      if ($this->worker === false && $this->isolated === false && $retryOption !== null) {
         if (is_string($retryOption) === false) {
            fwrite(STDERR, '[test] --retry requires how many times a failed suite runs again (e.g. --retry=1).' . PHP_EOL);

            return false;
         }
         try {
            $retry = Retries::parse($retryOption);
         }
         catch (InvalidArgumentException $Exception) {
            fwrite(STDERR, '[test] ' . $this->clean($Exception->getMessage()) . PHP_EOL);

            return false;
         }
         if ($this->sweeping === false) {
            fwrite(STDERR, '[test] Drop --retry or --fail-fast: a retry waits for the whole run.' . PHP_EOL);

            return false;
         }
         if (function_exists('proc_open') === false) {
            fwrite(STDERR, '[test] --retry requires proc_open(), which is unavailable in this PHP build.' . PHP_EOL);

            return false;
         }
      }
      // ! A case may ask for its own retries, and no run knows before it ends
      //   whether it had one. `--fail-fast` runs nothing twice
      $Retries = $this->worker === false && $this->isolated === false && $this->sweeping && function_exists('proc_open')
         ? new Retries($retry)
         : null;

      $shardPart = null;
      $shardTotal = null;
      $shardOption = $options['shard'] ?? null;
      if ($this->worker === false && $shardOption !== null) {
         if ($targeted) {
            fwrite(STDERR, '[test] --shard cannot be combined with a targeted suite index.' . PHP_EOL);

            return false;
         }
         if (is_string($shardOption) === false) {
            fwrite(STDERR, '[test] --shard requires a K/N value (e.g. --shard=1/4).' . PHP_EOL);

            return false;
         }
         try {
            [$shardPart, $shardTotal] = Scheduler::parse($shardOption);
         }
         catch (InvalidArgumentException $Exception) {
            fwrite(STDERR, '[test] ' . $this->clean($Exception->getMessage()) . PHP_EOL);

            return false;
         }
      }

      $durationsLimit = null;
      $durationsOption = $options['durations'] ?? null;
      if ($this->worker === false && $durationsOption !== null) {
         if ($durationsOption === true) {
            $durationsLimit = 10;
         }
         else if (is_string($durationsOption) && preg_match('/\A[1-9][0-9]*\z/', trim($durationsOption)) === 1) {
            $durationsLimit = (int) trim($durationsOption);
         }
         else {
            $given = $this->clean(is_string($durationsOption) ? $durationsOption : '');
            fwrite(STDERR, "[test] Invalid --durations value '{$given}': use a positive integer (e.g. --durations=15)." . PHP_EOL);

            return false;
         }
      }

      $HistoricalDurations = null;
      $durationsInOption = $options['durations-in'] ?? null;
      if ($this->worker === false && $durationsInOption !== null) {
         if (is_string($durationsInOption) === false || trim($durationsInOption) === '') {
            fwrite(STDERR, '[test] --durations-in requires a file path.' . PHP_EOL);

            return false;
         }
         $durationsInPath = trim($durationsInOption);
         if (str_contains($durationsInPath, "\0")) {
            fwrite(STDERR, '[test] --durations-in path is invalid.' . PHP_EOL);

            return false;
         }
         if (is_file($durationsInPath)) {
            try {
               $HistoricalDurations = Durations::read($durationsInPath);
            }
            catch (RuntimeException $Exception) {
               fwrite(STDERR, '[test] ' . $this->clean($Exception->getMessage()) . PHP_EOL);

               return false;
            }
         }
         else {
            $cleanPath = $this->clean($durationsInPath);
            fwrite(STDERR, "[test] --durations-in file not found, continuing without timing hints: '{$cleanPath}'" . PHP_EOL);
         }
      }

      $durationsOut = null;
      $durationsOutOption = $options['durations-out'] ?? null;
      if ($this->worker === false && $durationsOutOption !== null) {
         if (is_string($durationsOutOption) === false || trim($durationsOutOption) === '') {
            fwrite(STDERR, '[test] --durations-out requires a file path.' . PHP_EOL);

            return false;
         }
         $durationsOut = trim($durationsOutOption);
         if (
            str_contains($durationsOut, "\0")
            || is_link($durationsOut)
            || is_dir($durationsOut)
            || is_dir(dirname($durationsOut)) === false
            || is_writable(dirname($durationsOut)) === false
         ) {
            $cleanPath = $this->clean($durationsOut);
            fwrite(STDERR, "[test] --durations-out path is not writable: '{$cleanPath}'" . PHP_EOL);

            return false;
         }
      }

      // # coverage
      $coverageExport = null;
      $coverageExportOption = $options['coverage-export'] ?? null;
      if ($this->worker === false && $coverageExportOption !== null) {
         if (is_string($coverageExportOption) === false || trim($coverageExportOption) === '') {
            fwrite(STDERR, '[test] --coverage-export requires a file path.' . PHP_EOL);

            return false;
         }
         $coverageExport = trim($coverageExportOption);
         if (
            str_contains($coverageExport, "\0")
            || is_link($coverageExport)
            || is_dir($coverageExport)
            || is_dir(dirname($coverageExport)) === false
            || is_writable(dirname($coverageExport)) === false
         ) {
            $cleanPath = $this->clean($coverageExport);
            fwrite(STDERR, "[test] --coverage-export path is not writable: '{$cleanPath}'" . PHP_EOL);

            return false;
         }
      }

      $coverageMergeFiles = null;
      $coverageMergeOption = $options['coverage-merge'] ?? null;
      if ($this->worker === false && $coverageMergeOption !== null) {
         if (is_string($coverageMergeOption) === false || trim($coverageMergeOption) === '') {
            fwrite(STDERR, '[test] --coverage-merge requires a snapshot path or glob pattern.' . PHP_EOL);

            return false;
         }
         if ($targeted || $shardOption !== null || $parallelOption !== null || $retryOption !== null || $failFast !== false) {
            fwrite(STDERR, '[test] --coverage-merge aggregates existing snapshots without running suites; drop execution flags.' . PHP_EOL);

            return false;
         }
         try {
            $coverageMergeFiles = Snapshot::resolve($coverageMergeOption);
         }
         catch (RuntimeException $Exception) {
            fwrite(STDERR, '[test] ' . $this->clean($Exception->getMessage()) . PHP_EOL);

            return false;
         }
      }

      $coverageEnabled = isset($options['coverage']) || $coverageExport !== null;
      $coverageDriver  = isset($options['coverage-driver'])
         ? strtolower((string) $options['coverage-driver'])
         : null;
      // ? A bare --coverage-report takes the default format
      $coverageReport  = isset($options['coverage-report'])
         ? (is_string($options['coverage-report']) ? $options['coverage-report'] : 'text')
         : null;
      $coverageNativeMode = isset($options['coverage-native-mode'])
         ? strtolower((string) $options['coverage-native-mode'])
         : Native::MODE_STRICT;
      $coverageDiff = isset($options['coverage-diff']);
      $coverageRange = is_string($options['coverage-diff'] ?? null)
         ? $options['coverage-diff']
         : null;
      $coveragePath = $options['coverage-path'] ?? null;
      $coverageFloor = $options['coverage-floor'] ?? null;
      $coverageClasses = isset($options['coverage-classes']);

      // ? Coverage inputs are checked before any suite runs: a gate that
      //   cannot be evaluated must fail the run up front, not after it
      $Gate = null;
      if ($coverageFloor !== null || $coverageClasses) {
         if (
            $coverageFloor !== null
            && (is_string($coverageFloor) === false || preg_match('/^\d+(?:\.\d{1,4})?$/', $coverageFloor) !== 1)
         ) {
            fwrite(STDERR, '[test] --coverage-floor takes a percentage between 0 and 100 with up to four decimals, e.g. --coverage-floor=80' . PHP_EOL);

            return false;
         }

         try {
            $Gate = new Gate(
               floor: $coverageFloor === null ? null : (float) $coverageFloor,
               classes: $coverageClasses
            );
         }
         catch (InvalidArgumentException $Exception) {
            fwrite(STDERR, "[test] {$Exception->getMessage()}" . PHP_EOL);

            return false;
         }
      }

      // ? The report format and its destination are known before any suite runs
      if ($coverageReport !== null) {
         $parts = explode(':', $coverageReport, 2);
         $format = $parts[0];
         $destination = $parts[1] ?? null;
         if (isset(Coverage::REPORTS[strtolower($format)]) === false) {
            $formats = implode(', ', array_keys(Coverage::REPORTS));
            fwrite(STDERR, "[test] --coverage-report takes FORMAT[:PATH] with FORMAT one of {$formats}; got '{$format}'" . PHP_EOL);

            return false;
         }
         // ? Only explicit stdio PHP streams bypass filesystem destination checks;
         //   any other URI scheme (`file://`, `php://filter/...`) is rejected
         //   upfront so all file writes go through symlink refusal and persist()
         if ($destination !== null) {
            $cleanDestination = $this->clean($destination);
            $isStdio = in_array(strtolower($destination), ['php://stdout', 'php://stderr', 'php://output'], true);
            if ($isStdio === false) {
               if ($destination === '' || str_contains($destination, "\0")) {
                  fwrite(STDERR, "[test] --coverage-report path has no directory to write to: '{$cleanDestination}'" . PHP_EOL);

                  return false;
               }
               if (str_contains($destination, '://')) {
                  fwrite(STDERR, "[test] --coverage-report only allows php://stdout, php://stderr, php://output or a local file path: '{$cleanDestination}'" . PHP_EOL);

                  return false;
               }
               if (is_dir(dirname($destination)) === false) {
                  fwrite(STDERR, "[test] --coverage-report path has no directory to write to: '{$cleanDestination}'" . PHP_EOL);

                  return false;
               }
               if (is_link($destination)) {
                  fwrite(STDERR, "[test] --coverage-report refuses to overwrite a symlink: '{$cleanDestination}'" . PHP_EOL);

                  return false;
               }
            }
         }
      }

      $coveragePaths = [];
      if ($coveragePath !== null) {
         $directory = is_string($coveragePath) ? realpath($coveragePath) : false;
         if ($directory === false || is_dir($directory) === false) {
            $given = $this->clean(is_string($coveragePath) ? $coveragePath : '');
            fwrite(STDERR, "[test] --coverage-path is not a directory: '{$given}'" . PHP_EOL);

            return false;
         }

         $coveragePaths[] = rtrim(str_replace('\\', '/', $directory), '/');
      }

      $coverageChanges = null;
      if ($coverageRange !== null) {
         try {
            $Changes = new Changes($coverageRange, BOOTGLY_WORKING_DIR);
            $coverageChanges = $Changes->fetch();
         }
         catch (InvalidArgumentException | RuntimeException $Exception) {
            fwrite(STDERR, '[test] ' . $this->clean($Exception->getMessage()) . PHP_EOL);

            return false;
         }
      }

      // @ Standalone --coverage-merge mode: merge snapshots and evaluate/report
      //   without executing any suites
      if ($coverageMergeFiles !== null) {
         try {
            $Snapshots = [];
            foreach ($coverageMergeFiles as $file) {
               $Snapshots[] = Snapshot::read($file);
            }
            $Merged = Snapshot::merge($Snapshots, BOOTGLY_WORKING_DIR);
         }
         catch (InvalidArgumentException | RuntimeException $Exception) {
            fwrite(STDERR, '[test] Coverage merge: ' . $this->clean($Exception->getMessage()) . PHP_EOL);

            return false;
         }

         if ($Merged->driver === 'nothing') {
            if ($Gate !== null) {
               fwrite(STDERR, '[test] Coverage gate: merged snapshots contain nothing driver data, so no threshold can pass.' . PHP_EOL);

               return false;
            }
            fwrite(STDERR, '[test] Coverage: merged snapshots contain nothing driver data — the report is empty.' . PHP_EOL);
         }

         if ($Suites === null) {
            $Tests = new Tests($registry, $prefix);
            $Suites = $Tests->Suites;
         }
         $this->Suites = $Suites;
         $this->merged = true;

         $Coverage = new Coverage(new Nothing());
         $Coverage->diff = $coverageDiff;
         $Coverage->paths = $coveragePaths;
         $Coverage->changes = $coverageChanges;

         $gated = $this->cover(
            Coverage: $Coverage,
            Suites: $Suites,
            suiteIndex: 0,
            plan: null,
            coveragePaths: $coveragePaths,
            coverageReport: $coverageReport,
            coverageExport: $coverageExport,
            coverageRange: $coverageRange,
            coverageChanges: $coverageChanges,
            Gate: $Gate,
            Snapshot: $Merged
         );
         $this->gated = $gated;

         if (Results::$enabled) {
            echo Results::encode();
         }

         $this->completed = true;

         return $gated;
      }

      // @ Build Coverage instance when requested
      $gated = true;
      $Coverage = null;
      $parallelMode = $this->worker === false && $this->isolated === false && ($parallel > 1 || $retry !== null);
      if (
         $coverageEnabled || $coverageDriver !== null || $coverageReport !== null || $coverageDiff
         || $coveragePaths !== [] || $Gate !== null
      ) {
         $Coverage = ($GLOBALS['BOOTGLY_COVERAGE'] ?? null) instanceof Coverage
            ? $GLOBALS['BOOTGLY_COVERAGE']
            : null;

         if ($Coverage === null) {
            // ? A driver that cannot measure (unknown name, extension loaded
            //   in a mode that collects nothing) stops the run with its reason
            try {
               $Driver = match (true) {
                  $coverageDriver === null || $coverageDriver === '' => Coverage::detect(),
                  $coverageDriver === 'xdebug'  => new XDebug(),
                  $coverageDriver === 'pcov'    => new PCOV(),
                  $coverageDriver === 'native'  => new Native(explicit: true, mode: $coverageNativeMode),
                  $coverageDriver === 'nothing' => new Nothing(),
                  default => throw new LogicException("Unknown coverage driver: {$coverageDriver}"),
               };
            }
            catch (LogicException $Exception) {
               fwrite(STDERR, "[test] Coverage: {$Exception->getMessage()}" . PHP_EOL);

               return false;
            }

            // ? Driver honesty: auto-detection found no backend, so the run
            //   would measure nothing and still write a report
            if ($Driver instanceof Nothing && $coverageDriver !== 'nothing') {
               fwrite(
                  STDERR,
                  '[test] Coverage: no coverage driver is loaded — nothing would be measured, so no report is written.' . PHP_EOL
                  . '[test] Load Xdebug (XDEBUG_MODE=coverage) or PCOV, or use the pure-PHP driver:' . PHP_EOL
                  . '[test]    php -d opcache.enable_cli=0 bootgly test --coverage-driver=native' . PHP_EOL
               );

               return false;
            }

            $Coverage = new Coverage($Driver);
            // ? In parallel coordinator mode, only the worker subprocesses record
            //   hits — the coordinator merges their raw snapshots after execution
            if ($parallelMode === false) {
               $Coverage->start();
            }
         }
         else if ($parallelMode && $Coverage->Driver->running) {
            // ? Native coverage booted in autoboot.php: stop parent instrumentation
            //   while coordinating workers (each worker instruments its own suites)
            $Coverage->Driver->stop();
         }

         if ($Coverage->Driver instanceof Nothing) {
            // ? A gate never passes on a driver that measures nothing
            if ($Gate !== null) {
               fwrite(STDERR, '[test] Coverage gate: the nothing driver measures nothing, so no threshold can pass.' . PHP_EOL);

               return false;
            }

            if ($this->worker === false && $this->isolated === false) {
               fwrite(STDERR, '[test] Coverage: the nothing driver measures nothing — the report is empty.' . PHP_EOL);
            }
         }

         if ($this->worker === false && $this->isolated === false && $Coverage->Driver instanceof Native && ! Results::$enabled) {
            echo "Coverage (native): only files loaded after start() are instrumented." . PHP_EOL;
            echo "Coverage (native): ensure opcache.enable_cli=0 for accurate results." . PHP_EOL;
         }
         // ? OPcache optimizes away lines PCOV and Xdebug record (a threaded
         //   `break;`, a folded `if`): a changed one would read as unmeasurable
         if (
            $coverageChanges !== null
            && ($Coverage->Driver instanceof PCOV || $Coverage->Driver instanceof XDebug)
            // ? Read from the ini: the status API may be restricted
            //   (`opcache.restrict_api`)
            && extension_loaded('Zend OPcache')
            && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)
            && filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL)
         ) {
            fwrite(
               STDERR,
               '[test] Coverage: a coverage diff requires opcache.enable_cli=0; retry with: php -d opcache.enable_cli=0 bootgly test ...' . PHP_EOL
            );

            return false;
         }
         $Coverage->diff = $coverageDiff;
         $Coverage->paths = $coveragePaths;
         $Coverage->changes = $coverageChanges;
      }


      $this->Coverage = $Coverage;
      $this->coverageDriver = $coverageDriver;
      $this->coverageNativeMode = $coverageNativeMode;
      $this->IsolatedSnapshots = [];
      $this->isolatedCoverageErrors = [];
      $this->isolatedFailFastAborted = false;

      // @
      if ($isolatedCustomSuite === false) {
         if ($Suites === null) {
            $Tests = new Tests($registry, $prefix);
            $Suites = $Tests->Suites;
         }
         $this->Suites = $Suites;
         // ? A fail-fast run also stops at the END of a failed suite: the
         //   case-level stop never fires in a suite that manages its own cases
         $Suites->sweeping = $this->sweeping;
         Tests::$scope = $scope;
      }

      // @ Internal parallel worker loop — executes suites assigned over control channel
      if ($this->worker) {
         $previousExit = Suite::$exitOnFailure;
         $previousQuiet = Suite::$quiet;
         $previousOutput = Suite::$output;
         $previousOwner = $this->owner;
         $this->owner = $owner ?: 0;
         Suite::$exitOnFailure = $this->sweeping === false;
         Suite::$quiet = $this->view === 'heatmap';
         Suite::$output = $Level;

         try {
            $this->work(
               $Suites,
               $Coverage,
               is_string($workerCoverage) ? $workerCoverage : '',
               is_string($workerSocket) ? $workerSocket : '',
               isset($options['retry'])
            );
         }
         finally {
            Suite::$exitOnFailure = $previousExit;
            Suite::$quiet = $previousQuiet;
            Suite::$output = $previousOutput;
            $this->owner = $previousOwner;
         }

         $this->completed = true;

         return true;
      }

      // @ Isolated `JIT: false` child run — executes one Suite with `-d opcache.jit=0`
      //   and persists its structured report (and optional coverage snapshot)
      if ($isolatedClaim !== null) {
         $targetSuiteDir = $isolatedCustomSuite
            ? $isolatedClaim['suiteDir']
            : ($suite_index > 0 ? ($Suites->directories[$suite_index - 1] ?? '') : '');
         $targetCase = $isolatedCustomSuite ? $isolatedClaim['caseIndex'] : $case_index;
         $targetIndex = $isolatedCustomSuite ? $isolatedClaim['suiteIndex'] : $suite_index;

         if ($targetSuiteDir === '' || str_contains($targetSuiteDir, "\0")) {
            fwrite(STDERR, "[test] Isolated suite index {$targetIndex} does not exist." . PHP_EOL);
            $this->completed = true;

            return false;
         }

         $previousExit = Suite::$exitOnFailure;
         $previousQuiet = Suite::$quiet;
         $previousOutput = Suite::$output;
         $previousSegments = Display::$segments;
         $previousOwner = $this->owner;
         $this->owner = $owner ?: 0;
         Suite::$exitOnFailure = $this->sweeping === false;
         Suite::$quiet = $isolatedClaim['quiet'];
         $resolvedOutput = Outputs::tryFrom($isolatedClaim['output']) ?? $Level;
         Suite::$output = $resolvedOutput;
         $this->Level = $resolvedOutput;
         Display::$segments = $isolatedClaim['segments'];

         $this->trace = $isolatedClaim['trace'];
         try {
            $this->execute(
               suiteDir: $targetSuiteDir,
               caseIndex: $targetCase,
               suiteIndex: $targetIndex,
               Coverage: $Coverage,
               reportFile: $isolatedClaim['report'],
               coverageFile: $isolatedClaim['coverage']
            );
         }
         finally {
            Display::$segments = $previousSegments;
            Suite::$exitOnFailure = $previousExit;
            Suite::$quiet = $previousQuiet;
            Suite::$output = $previousOutput;
            $this->owner = $previousOwner;
         }

         $this->completed = true;

         // : The verdict is in the report: any other status means the process
         //   died after it (`isolate()`)
         return true;
      }

      // ! How many suites this run is ACCOUNTABLE for — a fact of the run, not
      //   of how far it got. A fail-fast end (an explicit `--fail-fast`)
      //   exits from inside the failing suite, so the tally
      //   Suite::summarize() feeds incrementally would report only the suites
      //   that ran: the ones the run never reached would vanish from the
      //   document instead of showing up as skipped.
      Results::$suitesTotal = $Suites->total;

      if ($suite_index > 0 && isSet($Suites->directories[$suite_index - 1]) === false) {
         $Output = CLI->Terminal->Output;
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Test suite index {$suite_index} was not loaded or does not exist.@.;";
         $Alert->render();

         return false;
      }

      // @ Build LPT schedule / shard plan when parallel, sharded, or guided by durations
      $plan = null;
      if ($targeted === false && ($shardPart !== null || $parallelMode || $HistoricalDurations !== null)) {
         $Scheduler = new Scheduler($Suites->directories, $HistoricalDurations);
         $plan = $Scheduler->plan($shardPart, $shardTotal);
      }
      // ? A targeted run repeats what it was asked to run
      else if ($retry !== null) {
         $plan = [[
            'index' => $suite_index,
            'directory' => $Suites->directories[$suite_index - 1],
            'weight' => 1.0,
            'case' => $case_index,
         ]];
      }

      $MeasuredDurations = ($durationsLimit !== null || $durationsOut !== null)
         ? new Durations()
         : null;

      $MergedSnapshot = null;
      $parallelCoverageErrors = [];
      $parallelAborted = false;
      $Suites->Retries = $Retries;

      if ($parallelMode) {
         $outside = count($Suites->directories) - count($plan ?? []);
         if ($outside > 0) {
            $Suites->skipped += $outside;
         }
         /** @var array<int, array{index: int, directory: string, weight: float, case?: int}> $plan */
         [$MergedSnapshot, $parallelCoverageErrors, $parallelAborted] = $this->dispatch(
            Suites: $Suites,
            plan: $plan,
            parallel: $parallel,
            Coverage: $Coverage,
            coverageDriver: $coverageDriver,
            coverageNativeMode: $coverageNativeMode,
            options: $options,
            MeasuredDurations: $MeasuredDurations,
            workerCwd: $workerCwd,
            Retries: $Retries
         );
         if ($this->interrupted !== 0) {
            $this->completed = true;
            exit(128 + $this->interrupted);
         }
         $Suites->summarize();
         if ($Retries !== null) {
            $this->conclude($Retries);
         }
      }
      else {
         // ? A sweeping run visits every suite; quiet mutes the ACI per-case
         //   output because the heatmap card renders it instead. Mutated only once
         //   all pre-flight refusals above have passed, and restored in finally.
         $previousExit = Suite::$exitOnFailure;
         $previousQuiet = Suite::$quiet;
         $previousOutput = Suite::$output;
         $previousOwner = $this->owner;
         $this->owner = $owner ?: 0;
         Suite::$exitOnFailure = $this->sweeping === false;
         Suite::$quiet = $this->view === 'heatmap';
         Suite::$output = $Level;
         // ! A suite may change it, and a retry begins the way this run did
         /** @var array<string, string> $environment */
         $environment = getenv();
         $this->mark();

         try {
            $Suites->iterate(
               suite: $suite_index,
               case: $case_index,
               iterator: function (string $suite_dir, int $index, int $suite) use ($Retries): Suite {
                  $cases = count(Results::$cases);
                  $assertions = Assertions::$count;
                  $failures = $this->failures;
                  $started = microtime(true);
                  try {
                     $Suite = $this->test($suite_dir, $index, $suite);
                  }
                  catch (Throwable $Throwable) {
                     $this->record($Throwable, $suite_dir);

                     throw $Throwable;
                  }

                  // ? What runs again is counted once, when its retries are over
                  if (
                     $Retries !== null
                     && ($this->retries ?? []) !== []
                     && $Retries->hold($this->report($Suite, $suite, $suite_dir, $cases, $assertions, $started))
                  ) {
                     array_splice(Results::$cases, $cases);
                     Assertions::$count = $assertions;
                     $this->failures = $failures;
                  }

                  return $Suite;
               },
               plan: $plan,
               Durations: $MeasuredDurations
            );
            if ($Retries !== null && $Retries->pending !== []) {
               // ! Counted as failed until here: their retries count them anew
               $Suites->failed -= count($Retries->held);
               // ! The suites ran in this process: a socket one of them left
               //   open is still open here, and would be in the retry too — and
               //   so would a process one of them left be, with its ports. And a
               //   handler of errors would get the ones that are suppressed here
               set_error_handler(null);
               $this->release();
               $this->evict();
               [$RetriedSnapshot, $retriedCoverageErrors] = $this->dispatch(
                  Suites: $Suites,
                  plan: [],
                  parallel: 1,
                  Coverage: $Coverage,
                  coverageDriver: $coverageDriver,
                  coverageNativeMode: $coverageNativeMode,
                  options: $options,
                  MeasuredDurations: null,
                  workerCwd: $workerCwd,
                  Retries: $Retries,
                  environment: $environment
               );
               if ($this->interrupted !== 0) {
                  $this->completed = true;
                  exit(128 + $this->interrupted);
               }
               restore_error_handler();
               if ($RetriedSnapshot !== null) {
                  $this->IsolatedSnapshots[] = $RetriedSnapshot;
               }
               $this->isolatedCoverageErrors = [...$this->isolatedCoverageErrors, ...$retriedCoverageErrors];
            }
            $Suites->summarize();
            if ($Retries !== null) {
               $this->conclude($Retries);
            }
         }
         finally {
            Suite::$exitOnFailure = $previousExit;
            Suite::$quiet = $previousQuiet;
            Suite::$output = $previousOutput;
            $this->owner = $previousOwner;
         }
      }

      // @ Durations profiler output and persistence
      if ($MeasuredDurations !== null) {
         if ($durationsLimit !== null && Results::$enabled === false) {
            $summary = $MeasuredDurations->format($durationsLimit);
            if ($summary !== '') {
               fwrite(STDOUT, $summary);
            }
         }
         if ($durationsOut !== null) {
            try {
               $MeasuredDurations->write($durationsOut);
            }
            catch (RuntimeException $Exception) {
               $this->persisted = false;
               $message = $this->clean($Exception->getMessage());
               fwrite(STDERR, "[test] {$message}" . PHP_EOL);
               Results::record(
                  suite: '(durations)',
                  case: 0,
                  file: $durationsOut,
                  status: 'failed',
                  message: $Exception->getMessage()
               );
            }
         }
      }

      // @ Coverage report
      if ($Coverage !== null) {
         if ($parallelMode) {
            if ($parallelAborted) {
               fwrite(STDERR, '[test] Coverage: skipped because parallel workers were aborted by --fail-fast.' . PHP_EOL);
            }
            else if ($parallelCoverageErrors !== []) {
               $gated = false;
               foreach ($parallelCoverageErrors as $error) {
                  fwrite(STDERR, '[test] Coverage: ' . $this->clean($error) . PHP_EOL);
               }
               Results::$coverage = ['gate' => 'failed', 'failures' => $parallelCoverageErrors];
            }
            else if ($MergedSnapshot !== null) {
               $gated = $this->cover(
                  Coverage: $Coverage,
                  Suites: $Suites,
                  suiteIndex: $suite_index,
                  plan: $plan,
                  coveragePaths: $coveragePaths,
                  coverageReport: $coverageReport,
                  coverageExport: $coverageExport,
                  coverageRange: $coverageRange,
                  coverageChanges: $coverageChanges,
                  Gate: $Gate,
                  Snapshot: $MergedSnapshot
               );
            }
            else if ($plan === []) {
               // ? An empty shard (e.g. --shard=5/5 with 3 suites) produces an empty snapshot
               $Empty = new Snapshot(driver: Snapshot::identify($Coverage->Driver), base: BOOTGLY_WORKING_DIR);
               $gated = $this->cover(
                  Coverage: $Coverage,
                  Suites: $Suites,
                  suiteIndex: $suite_index,
                  plan: $plan,
                  coveragePaths: $coveragePaths,
                  coverageReport: $coverageReport,
                  coverageExport: $coverageExport,
                  coverageRange: $coverageRange,
                  coverageChanges: $coverageChanges,
                  Gate: $Gate,
                  Snapshot: $Empty
               );
            }
            else {
               $gated = false;
               $reason = 'Parallel workers produced no coverage snapshots.';
               fwrite(STDERR, "[test] Coverage: {$reason}" . PHP_EOL);
               Results::$coverage = ['gate' => 'failed', 'failures' => [$reason]];
            }
         }
         else {
            if ($this->isolatedFailFastAborted) {
               fwrite(STDERR, '[test] Coverage: skipped because an isolated suite was aborted by --fail-fast.' . PHP_EOL);
            }
            else if ($this->isolatedCoverageErrors !== []) {
               $gated = false;
               foreach ($this->isolatedCoverageErrors as $error) {
                  fwrite(STDERR, '[test] Coverage: ' . $this->clean($error) . PHP_EOL);
               }
               Results::$coverage = ['gate' => 'failed', 'failures' => $this->isolatedCoverageErrors];
            }
            else {
               // ? Serial empty shard (e.g. --shard=200/200): stop the driver without
               //   compiling runner/vendor bootstrap hits so serial and parallel match
               $SerialSnapshot = null;
               if ($plan === []) {
                  if ($Coverage->Driver->running) {
                     $Coverage->Driver->stop();
                  }
                  $SerialSnapshot = new Snapshot(driver: Snapshot::identify($Coverage->Driver), base: BOOTGLY_WORKING_DIR);
               }
               else if ($this->IsolatedSnapshots !== []) {
                  if ($Coverage->Driver->running) {
                     $Coverage->Driver->stop();
                  }
                  $raw = $Coverage->Driver->collect();
                  $included = $Coverage->Driver instanceof Native ? get_included_files() : [];
                  $ParentSnapshot = Snapshot::capture($Coverage->Driver, $raw, $included, BOOTGLY_WORKING_DIR);
                  try {
                     $SerialSnapshot = Snapshot::merge(
                        [$ParentSnapshot, ...$this->IsolatedSnapshots],
                        BOOTGLY_WORKING_DIR
                     );
                  }
                  catch (InvalidArgumentException | RuntimeException $Exception) {
                     $gated = false;
                     $message = $this->clean($Exception->getMessage());
                     fwrite(STDERR, "[test] Coverage: {$message}" . PHP_EOL);
                     Results::$coverage = ['gate' => 'failed', 'failures' => [$Exception->getMessage()]];
                  }
               }

               if ($gated) {
                  $gated = $this->cover(
                     Coverage: $Coverage,
                     Suites: $Suites,
                     suiteIndex: $suite_index,
                     plan: $plan,
                     coveragePaths: $coveragePaths,
                     coverageReport: $coverageReport,
                     coverageExport: $coverageExport,
                     coverageRange: $coverageRange,
                     coverageChanges: $coverageChanges,
                     Gate: $Gate,
                     Snapshot: $SerialSnapshot
                  );
               }
            }
         }

         // * Metadata
         $this->gated = $gated;
      }

      // @ JSON output for AI agents — the wrapper in `bootgly` extracts the
      // last valid JSON document from the captured stdout, so a plain echo
      // is sufficient.
      if (Results::$enabled) {
         // ? One that says `passed` waits for the end of the process (`settle()`)
         $this->document = Results::compile()['result'] === 'passed';
         if ($this->document === false) {
            // ! On a line of its own, as the one of `settle()`
            echo PHP_EOL . Results::encode();
         }
      }

      $this->completed = true;

      // :
      return $Suites->failed === 0 && $this->failures === 0 && $this->deaths === 0 && $gated && $this->persisted;
   }

   /**
    * Watch the end of this process, for the verdict to come after it: what the
    * suites left alive is destroyed later than any shutdown function, and may
    * still end the process badly.
    *
    * @param string $verdict The verdict until here, `''` for an agent whose run
    *        did not pass: its results document, when it has one, is written already.
    * @param string $tally The counters of the last line, `''` for an agent.
    */
   private function watch (string $verdict, string $tally): void
   {
      // ! A copy of the output: a suite may close the original meanwhile
      $Stream = fopen(Results::$enabled ? 'php://stdout' : 'php://stderr', 'w');

      // ?: The process does not end with this run: its verdict waits for nothing
      if (self::$Runner !== $this) {
         $this->settle(true, $verdict, $tally, '', $Stream);

         return;
      }

      // ? The last line may never come: a signal, or the memory limit, skips all that waits
      if ($verdict !== 'PASSED' && Results::$enabled === false) {
         $this->write($Stream, "[test] Ending ({$verdict}) — {$tally}" . PHP_EOL);
      }

      // ! The handler of an uncaught Throwable exits: only here it has a name. One
      //   of another origin was handled, and ended nothing
      $Uncaught = null;
      Throwables::$reporters[] = static function (Throwable $Throwable, array $context) use (&$Uncaught): void {
         if (($context['origin'] ?? null) === 'exception') {
            $Uncaught = $Throwable;
         }
      };
      // ! What ended the run itself is not what ends the process now
      $earlier = error_get_last();
      Ending::observe(function (bool $clean) use ($verdict, $tally, $earlier, &$Uncaught, $Stream): void {
         // ! Read first: what follows leaves its own warnings, suppressed ones too
         $fatal = error_get_last();
         $cause = match (true) {
            $clean => '',
            $Uncaught !== null => $Uncaught::class . ": {$Uncaught->getMessage()} in {$Uncaught->getFile()}:{$Uncaught->getLine()}",
            // ? Any other error is a warning that ended nothing. One line of it
            $fatal !== null && $fatal !== $earlier && ($fatal['type'] & (E_ERROR | E_COMPILE_ERROR)) !== 0 => explode("\n", $fatal['message'], 2)[0],
            default => ''
         };

         $this->settle($clean, $verdict, $tally, $cause, $Stream);
      });
   }

   /**
    * Settle a run, once nothing of it is left to run in this process: end the
    * processes that its suites left, then give the verdict — the results document
    * of an agent, or the last line of the others — and the status that goes with it.
    *
    * @param bool $clean Whether the process got to its end: nothing the suites
    *        left behind threw or exited on the way.
    * @param string $verdict The verdict until here (`watch()`).
    * @param string $tally The counters of the last line, `''` for an agent.
    * @param string $cause What was thrown or was fatal on the way, `''` when nothing
    *        was: something exited, or the process got to its end.
    * @param false|resource $Stream Where the verdict goes.
    */
   private function settle (bool $clean, string $verdict, string $tally, string $cause, mixed $Stream): void
   {
      if (self::$Runner === $this) {
         // ! The limits that the suites left were for what they ran, and so was a handler of
         //   errors: it gets the ones that are suppressed too, which a search is made of
         set_time_limit(0);
         ini_set('memory_limit', '-1');
         set_error_handler(null);
      }

      // @ End what the suites left. No handler of theirs may run meanwhile: a
      //   server whose master is this process would start each worker again
      $Descendants = $this->Descendants;
      if ($Descendants !== null) {
         if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(false);
         }
         // ! From here on, only what they left has the mark
         $Descendants->close();
         $this->evict();
         self::reclaim(dirname($Descendants->mark));
      }

      // ? What did not pass stays as it is, however the process ended
      if ($verdict !== 'PASSED') {
         if (Results::$enabled === false) {
            $this->write($Stream, "[test] {$verdict} — {$tally}" . PHP_EOL);
         }
      }
      else {
         $message = '';
         if ($clean === false) {
            $message = 'The run ended badly after its last suite, in what the suites left behind: '
               . ($cause !== '' ? $cause : 'it exited.');
            Results::record(suite: '(runner)', case: 0, file: '', status: 'failed', message: $message);
         }

         // ! What the suites printed last may have no line feed, and the document is
         //   looked for by line
         $this->write($Stream, match (true) {
            Results::$enabled => PHP_EOL . Results::encode(),
            $clean => "[test] PASSED — {$tally}" . PHP_EOL,
            default => "[test] {$this->clean($message)}" . PHP_EOL . "[test] FAILED — {$tally}, the runner died" . PHP_EOL
         });
      }

      // ! The code that PHP is about to use cannot be read, and it may be 0: an
      //   exit() gives its own, over the one of a run that failed and after what
      //   nobody caught
      if ($clean === false) {
         exit(match (true) {
            $this->interrupted !== 0 => 128 + $this->interrupted,
            $cause !== '' => 255,
            default => 1
         });
      }
   }

   /**
    * End every process that the suites of this run left, whatever its session is.
    */
   private function evict (): void
   {
      try {
         $this->Descendants?->end();
      }
      catch (Throwable) {
         // ... What was left is no result: it changes no verdict
      }
   }

   /**
    * Write the whole of a text, however slow its reader is.
    *
    * @param false|resource $Stream
    */
   private function write (mixed $Stream, string $text): void
   {
      // ?
      if (is_resource($Stream) === false) {
         return;
      }

      // ! Whoever shares the output may have left it non-blocking: only a part of
      //   the text would fit in a pipe
      @stream_set_blocking($Stream, true);
      // @@
      while ($text !== '') {
         $written = @fwrite($Stream, $text);
         // ? Nobody reads it any more
         if ($written === false) {
            return;
         }
         if ($written === 0) {
            usleep(1_000);
         }
         $text = substr($text, $written);
      }
   }

   /**
    * Compose the interpreter options of every runner this one starts:
    * assertions on, then each of `SETTINGS` as this process has it.
    *
    * @return list<string>
    */
   private function forward (): array
   {
      // ?: Composed already
      if ($this->settings !== []) {
         return $this->settings;
      }

      // ! `bootgly.assertions` marks a runner that must not re-execute itself
      $settings = ['-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1'];

      // @@
      foreach (self::SETTINGS as $setting) {
         $value = ini_get($setting);
         // ? No extension that defines it is loaded
         if ($value === false) {
            continue;
         }

         // ! `Off`, `false` and `no` read back as '': opcache.* gets the 0 they mean
         if ($value === '' && str_starts_with($setting, 'opcache.')) {
            $value = '0';
         }
         // ! PHP found a relative file from the caller's directory and
         //   include_path, and a runner may start with neither: hand it the
         //   resolved path. An empty value goes as it is: it turns off the
         //   file php.ini names.
         else if ($value !== '' && $setting === 'auto_prepend_file') {
            $value = stream_resolve_include_path($value) ?: $value;
         }

         $settings[] = '-d';
         $settings[] = "{$setting}={$value}";
      }

      // :
      return $this->settings = $settings;
   }

   /**
    * Execute the persistent parallel worker command loop over its control channel.
    */
   private function work (
      Suites $Suites,
      null|Coverage $Coverage,
      string $coverageFile = '',
      string $controlSocket = '',
      bool $tracing = false
   ): void
   {
      // ! Own process group so the coordinator can cleanly reap any forked E2E
      //   descendants if this worker crashes or is aborted by --fail-fast
      if (function_exists('posix_setpgid')) {
         @posix_setpgid(0, 0);
      }

      // ! Establish a non-empty baseline process title on Linux so TestCommand::test()
      //   can restore it after the first server suite overrides the title
      if (function_exists('cli_set_process_title')) {
         @cli_set_process_title('bootgly test (worker)');
      }

      $workerOwner = getmypid();
      /** @var null|array{index: int, directory: string, file: string, started: float, casesBefore: int, assertionsBefore: int} $inflight */
      $inflight = null;

      // ! Salvage partial failure details when a suite exits abruptly (e.g. --fail-fast)
      register_shutdown_function(function () use ($workerOwner, &$inflight): void {
         if (getmypid() !== $workerOwner || $inflight === null) {
            return;
         }

         $Suite = $this->Suite;
         $suiteFailed = $Suite instanceof Suite && $Suite->failed > 0;
         if ($suiteFailed && $this->tallied === false) {
            $quiet = $this->view === 'heatmap';
            $this->replay($Suite, $this->segments, $quiet, $this->Level);
            Display::$segments = $this->segments;
            Suite::$quiet = $quiet;
            Suite::$output = $this->Level;
            if (isSet($Suite->finished) === false && $this->Level === Outputs::Suite && $quiet === false) {
               $Suite->summarize();
            }
            $this->tally($Suite, $this->suite, $this->title);
         }

         $elapsedMs = round((microtime(true) - $inflight['started']) * 1000.0, 2);
         $cases = array_slice(Results::$cases, $inflight['casesBefore']);
         $hasFailure = $suiteFailed;
         if ($hasFailure === false) {
            foreach ($cases as $entry) {
               if ($entry['status'] === 'failed') {
                  $hasFailure = true;
                  break;
               }
            }
         }
         $failures = [];
         $crashed = false;
         $death = null;
         $message = '';
         // ! Only suppress crash synthesis on a legitimate --fail-fast exit after
         //   an assertion failure; in sweeping mode (or when no prior failure was
         //   recorded) an abrupt mid-suite exit or fatal error is always a crash.
         if ($hasFailure === false || $this->sweeping === true) {
            $crashed = true;
            if ($this->view === 'heatmap' && $Suite instanceof Suite && $Suite->failures !== []) {
               foreach ($Suite->failures as $prior) {
                  $failures[] = $prior;
               }
            }
            $fatal = error_get_last();
            $isFatal = is_array($fatal) && in_array(
               $fatal['type'],
               [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR],
               true
            );
            $message = $isFatal
               ? "Worker terminated with fatal error in {$fatal['file']}:{$fatal['line']}: {$fatal['message']}"
               : "Worker process exited abruptly while running {$inflight['directory']}.";
            $death = $this->death ?? $Suite->running ?? self::OUTSIDE;
            $failures[] = "(suite): {$message}";
            $cases[] = [
               'suite' => $inflight['directory'],
               'case' => 0,
               'file' => $inflight['directory'],
               'status' => 'failed',
               'message' => $message,
               'elapsed_ms' => $elapsedMs,
               'skips' => [],
            ];
         }
         $payload = [
            'index' => $inflight['index'],
            'directory' => $inflight['directory'],
            'failed' => true,
            'passed' => $Suite instanceof Suite ? $Suite->passed : 0,
            'skipped' => $Suite instanceof Suite ? $Suite->skipped : 0,
            'failed_cases' => $Suite instanceof Suite ? max(1, $Suite->failed) : 1,
            'assertions' => Assertions::$count - $inflight['assertionsBefore'],
            'elapsed_ms' => $elapsedMs,
            'cases' => $cases,
            'records' => $Suite instanceof Suite ? $this->trim($Suite->records) : [],
            'reached' => $Suite->reached ?? [],
            'unrecorded' => $Suite->unrecorded ?? 0,
            'death' => $death !== null ? ['message' => $message] + $death : null,
            'aborted' => true,
            'crashed' => $crashed,
            'tallied' => $this->tallied,
            'failures' => $failures,
         ];
         $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
         if (is_string($encoded)) {
            $this->persist($inflight['file'], $encoded);
         }
         @fflush(STDOUT);
      });

      // @@ Read commands (`RUN <token> <index>[/<case>] <nonce> <resultFile>` or `QUIT`)
      //   On POSIX, bind and unlink a per-dispatch Unix domain socket inside
      //   the 0700 slot directory and close BOTH server and client handles
      //   BEFORE executing the suite so zero control FDs leak to child processes.
      $parentPid = function_exists('posix_getppid') ? posix_getppid() : 0;
      $this->parentPid = $parentPid;
      while (true) {
         if ($controlSocket !== '') {
            @unlink($controlSocket);
            $previousMask = umask(0o077);
            try {
               $errno = 0;
               $errstr = '';
               $Server = @stream_socket_server(
                  "unix://{$controlSocket}",
                  $errno,
                  $errstr,
                  STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
               );
            }
            finally {
               umask($previousMask);
            }
            if (is_resource($Server) === false) {
               break;
            }
            @chmod($controlSocket, 0o600);

            $line = false;
            $timedOut = false;
            try {
               $Client = false;
               while ($Client === false) {
                  $Client = @stream_socket_accept($Server, 1.0);
                  if (
                     $Client === false
                     && $parentPid > 1
                     && posix_getppid() !== $parentPid
                  ) {
                     break;
                  }
               }
               if (is_resource($Client)) {
                  @stream_set_timeout($Client, 5);
                  $line = fgets($Client);
                  if ($line === false) {
                     $meta = @stream_get_meta_data($Client);
                     $timedOut = $meta['timed_out'];
                  }
                  @fclose($Client);
               }
            }
            finally {
               @fclose($Server);
               @unlink($controlSocket);
            }
            if ($line === false) {
               if ($timedOut && ($parentPid <= 1 || posix_getppid() === $parentPid)) {
                  continue;
               }
               break;
            }
         }
         else {
            $line = fgets(STDIN);
            if ($line === false) {
               break;
            }
         }

         $line = trim($line);
         if ($line === '') {
            continue;
         }
         if ($line === 'QUIT') {
            break;
         }

         $parts = explode(' ', $line, 5);
         if ($parts[0] !== 'RUN' || count($parts) !== 5) {
            continue;
         }

         $runToken = $parts[1];
         // ? `<index>/<case>` runs one case of the suite
         $target = explode('/', $parts[2], 2);
         $suiteIndex = (int) $target[0];
         $caseIndex = (int) ($target[1] ?? 0);
         $nonce = $parts[3];
         $resultFile = $parts[4];
         if ($suiteIndex < 1 || isset($Suites->directories[$suiteIndex - 1]) === false) {
            continue;
         }
         if (
            $controlSocket !== ''
            && (
               dirname($resultFile) !== dirname($controlSocket)
               || preg_match('/\Asuite-[0-9]+-[0-9a-f]+\.json\z/', basename($resultFile)) !== 1
            )
         ) {
            continue;
         }
         $suiteDir = $Suites->directories[$suiteIndex - 1];
         $this->slot = dirname($resultFile);
         $this->trace = $tracing ? $resultFile . Workers::TRACE : '';

         $casesBefore = count(Results::$cases);
         $assertionsBefore = Assertions::$count;
         $started = microtime(true);
         $this->failures = 0;

         $inflight = [
            'index' => $suiteIndex,
            'directory' => $suiteDir,
            'file' => $resultFile,
            'started' => $started,
            'casesBefore' => $casesBefore,
            'assertionsBefore' => $assertionsBefore,
         ];

         $Suite = null;
         $thrown = null;
         try {
            $Suite = $this->test($suiteDir, $caseIndex, $suiteIndex);
         }
         catch (Throwable $Throwable) {
            $this->record($Throwable, $suiteDir);
            $origin = $Throwable::class;
            $thrown = "{$origin}: {$Throwable->getMessage()} in {$Throwable->getFile()}:{$Throwable->getLine()}";
         }

         $Resolved = $Suite ?? $this->Suite;
         $payload = $this->report($Resolved, $suiteIndex, $suiteDir, $casesBefore, $assertionsBefore, $started);
         if ($thrown !== null) {
            $payload['failed'] = true;
            if ($Resolved === null || $this->view === 'heatmap') {
               $payload['crashed'] = true;
               $payload['thrown'] = true;
               $payload['failures'] = ["(suite): {$thrown}"];
            }
         }

         $encoded = json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
         );
         $this->persist($resultFile, $encoded);

         $inflight = null;

         // @ Release cyclic graphs and leaked socket streams between suites so
         //   a later suite's forked child never inherits dead TLS sockets
         //   (which trigger SIGPIPE in PHP's shutdown stream destructor after
         //   ext-pcntl restores default signal dispositions) and worker heap
         //   stays bounded across long PCOV runs.
         $this->release();

         @fflush(STDOUT);
         $this->announce($runToken, $nonce);
      }

      // @ Export raw driver coverage snapshot once on clean worker shutdown
      if ($Coverage !== null && $coverageFile !== '' && $this->isolatedCoverageErrors === []) {
         $Coverage->Driver->stop();
         $raw = $Coverage->Driver->collect();
         $included = $Coverage->Driver instanceof Native ? get_included_files() : [];
         $Snapshot = Snapshot::capture($Coverage->Driver, $raw, $included, BOOTGLY_WORKING_DIR);
         if ($this->IsolatedSnapshots !== []) {
            $Snapshot = Snapshot::merge(
               [$Snapshot, ...$this->IsolatedSnapshots],
               BOOTGLY_WORKING_DIR
            );
         }
         $Snapshot->write($coverageFile);
      }
   }

   /**
    * Report the outcome of one suite, as a worker hands it to its pool.
    *
    * @param null|Suite $Suite `null` when it never loaded.
    * @param int $cases How many entries `Results::$cases` had before it ran.
    * @param int $assertions The value of `Assertions::$count` before it ran.
    * @param float $started When it started, from `microtime(true)`.
    *
    * @return array<string, mixed>
    */
   private function report (null|Suite $Suite, int $index, string $directory, int $cases, int $assertions, float $started): array
   {
      $failed = $Suite === null || $Suite->failed > 0;

      return [
         'index' => $index,
         'directory' => $directory,
         'failed' => $failed,
         'passed' => $Suite->passed ?? 0,
         'skipped' => $Suite->skipped ?? 0,
         'failed_cases' => $Suite->failed ?? 1,
         'assertions' => Assertions::$count - $assertions,
         'elapsed_ms' => round((microtime(true) - $started) * 1000.0, 2),
         'cases' => array_slice(Results::$cases, $cases),
         'records' => $Suite !== null ? $this->trim($Suite->records) : [],
         'reached' => $Suite->reached ?? [],
         'unrecorded' => $Suite->unrecorded ?? 0,
         'retries' => $this->retries ?? [],
         'death' => $this->death,
         'tallied' => $this->tallied,
      ];
   }

   /**
    * Trace what a SIGKILL would lose: the case under way and the ones that
    * failed before it — for the pool, or the runner of an isolated child, to
    * tell a retry what it has to prove.
    */
   private function trace (): void
   {
      // ? Nothing runs again, or a process that a suite forked
      if ($this->trace === '' || getmypid() !== $this->owner) {
         return;
      }

      $failed = [];
      foreach ($this->Suite->records ?? [] as $record) {
         if ($record['status'] !== 'failed') {
            continue;
         }

         foreach (['description', 'message'] as $text) {
            $excerpt = mb_substr($record[$text] ?? '', 0, self::EXCERPT);
            if ($excerpt !== ($record[$text] ?? '')) {
               $record[$text] = "{$excerpt}…";
            }
         }
         $failed[] = $record;
      }
      $encoded = json_encode(
         [
            'death' => $this->death ?? $this->Suite->running ?? self::OUTSIDE,
            'records' => $this->trim($failed),
            'unrecorded' => $this->Suite->unrecorded ?? 0,
         ],
         JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
      );
      // ? A trace that is not there says that nobody knows; an old one would lie
      if (is_string($encoded) === false || $this->persist($this->trace, $encoded) === false) {
         @unlink($this->trace);
      }
   }

   /**
    * Mark every process that the suites of this run start from now on, when they
    * run in this very process: nothing that one leaves may be in the way of a
    * retry, nor outlive the run (`settle()`).
    */
   private function mark (): void
   {
      // ? What a run inside a suite starts belongs to the run of that suite
      if (self::$Runner !== $this) {
         return;
      }

      try {
         $Descendants = new Descendants(Temporaries::reserve('serial') . '/mark');
         if ($Descendants->open()) {
            $this->Descendants = $Descendants;
         }
      }
      catch (Throwable) {
         // ? A run that needs no temporary directory must not fail for want of one
      }
   }

   /**
    * Release the cyclic graphs and the socket streams the suites left behind.
    */
   private function release (): void
   {
      gc_collect_cycles();
      foreach (get_resources('stream') as $Stream) {
         $metadata = @stream_get_meta_data($Stream);
         if (str_contains($metadata['stream_type'], 'socket')) {
            @fclose($Stream);
         }
      }
   }

   /**
    * Emit the worker completion sentinel line without exposing `$token` in traces.
    */
   private function announce (#[SensitiveParameter] string $token, string $nonce): void
   {
      fwrite(STDOUT, "\n" . Workers::MARKER . ":{$token}:{$nonce}\n");
      @fflush(STDOUT);
   }

   /**
    * Atomically write a payload to a local filesystem path via an exclusive
    * `0600` sibling temp file, refusing NUL bytes, symlinks, and directories.
    */
   private function persist (string $path, string $payload): bool
   {
      if ($path === '' || str_contains($path, "\0") || is_link($path) || is_dir($path)) {
         return false;
      }

      $directory = dirname($path);
      if (is_dir($directory) === false || is_writable($directory) === false) {
         return false;
      }

      $pid = (int) getmypid();
      $suffix = bin2hex(random_bytes(8));
      $temporary = "{$directory}/.bootgly-tmp-{$pid}-{$suffix}.tmp";

      $previousMask = umask(0o077);
      try {
         $Handle = @fopen($temporary, 'xb');
      }
      finally {
         umask($previousMask);
      }
      if ($Handle === false) {
         return false;
      }

      $written = false;
      try {
         $length = strlen($payload);
         $offset = 0;
         while ($offset < $length) {
            $bytes = @fwrite($Handle, substr($payload, $offset));
            if ($bytes === false || $bytes === 0) {
               break;
            }
            $offset += $bytes;
         }
         $written = $offset === $length;
      }
      finally {
         fclose($Handle);
         if ($written === false) {
            @unlink($temporary);
         }
      }

      if ($written === false) {
         return false;
      }

      @chmod($temporary, 0o600);
      clearstatcache(true, $path);
      $existing = @lstat($path);
      if (is_array($existing)) {
         $type = ((int) $existing['mode']) & 0o170000;
         if ($type === 0o120000 || $type === 0o040000) {
            @unlink($temporary);

            return false;
         }
      }
      if (@rename($temporary, $path) === false) {
         @unlink($temporary);

         return false;
      }

      return true;
   }

   /**
    * Check whether OPcache JIT is currently active in this PHP process.
    */
   private function probe (): bool
   {
      if (extension_loaded('Zend OPcache') === false) {
         return false;
      }
      if (
         filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL) === false
         || filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL) === false
      ) {
         return false;
      }
      if (function_exists('opcache_get_status')) {
         $status = @opcache_get_status(false);
         if (is_array($status) && is_array($status['jit'] ?? null)) {
            return ($status['jit']['on'] ?? false) === true;
         }
      }

      $mode = strtolower(trim((string) ini_get('opcache.jit')));
      if (
         $mode === ''
         || trim($mode, '0') === ''
         || in_array($mode, ['off', 'disable', 'disabled', 'false', 'no'], true)
      ) {
         return false;
      }
      $buffer = trim((string) ini_get('opcache.jit_buffer_size'));

      return $buffer !== '' && @ini_parse_quantity($buffer) > 0;
   }

   /**
    * Verify and atomically consume the parent-owned one-use claim file for an
    * isolated `JIT: false` child subprocess.
    *
    * @return null|array{
    *    report: string,
    *    trace: string,
    *    coverage: string,
    *    registered: bool,
    *    suiteDir: string,
    *    caseIndex: int,
    *    suiteIndex: int,
    *    mode: string,
    *    quiet: bool,
    *    output: string,
    *    segments: int
    * }
    */
   private function claim (string $directory, #[SensitiveParameter] string $token): null|array
   {
      if (
         $directory === ''
         || $token === ''
         || str_contains($directory, "\0")
         || str_contains($token, "\0")
         || str_ends_with($directory, '/')
         || str_ends_with($directory, '\\')
      ) {
         return null;
      }

      if (DIRECTORY_SEPARATOR !== '\\') {
         if (str_starts_with($directory, '/') === false) {
            return null;
         }
         foreach (explode('/', $directory) as $segment) {
            if ($segment === '.' || $segment === '..') {
               return null;
            }
         }
      }

      $owner = self::identify();
      if (DIRECTORY_SEPARATOR !== '\\' && $owner === null) {
         return null;
      }

      clearstatcache(true, $directory);
      $dirState = @lstat($directory);
      if (is_array($dirState) === false) {
         return null;
      }
      $dirMode = (int) $dirState['mode'];
      if (($dirMode & 0o170000) !== 0o040000 || ($dirMode & 0o077) !== 0) {
         return null;
      }
      if ($owner !== null && (int) $dirState['uid'] !== $owner) {
         return null;
      }

      $canonicalDir = realpath($directory);
      if ($canonicalDir === false || $canonicalDir !== $directory) {
         return null;
      }

      clearstatcache(true, $canonicalDir);
      $recheck = @lstat($canonicalDir);
      if (
         is_array($recheck) === false
         || (((int) $recheck['mode']) & 0o170000) !== 0o040000
         || (((int) $recheck['mode']) & 0o077) !== 0
         || ($owner !== null && (int) $recheck['uid'] !== $owner)
         || $recheck['dev'] !== $dirState['dev']
         || $recheck['ino'] !== $dirState['ino']
      ) {
         return null;
      }

      // ? Ancestor hardening — every ancestor must be owned by root or this
      //   user, and any group/world-writable ancestor must carry the sticky bit
      $cursor = dirname($canonicalDir);
      while (true) {
         clearstatcache(true, $cursor);
         $ancestor = @lstat($cursor);
         if (is_array($ancestor) === false) {
            return null;
         }
         $ancestorMode = (int) $ancestor['mode'];
         if (($ancestorMode & 0o170000) !== 0o040000) {
            return null;
         }
         if ($owner !== null) {
            $ancestorUid = (int) $ancestor['uid'];
            if ($ancestorUid !== 0 && $ancestorUid !== $owner) {
               return null;
            }
         }
         if (($ancestorMode & 0o022) !== 0 && ($ancestorMode & 0o1000) === 0) {
            return null;
         }
         $parent = dirname($cursor);
         if ($parent === $cursor) {
            break;
         }
         $cursor = $parent;
      }

      $claimFile = "{$canonicalDir}/.isolate.claim";
      clearstatcache(true, $claimFile);
      $claimState = @lstat($claimFile);
      if (is_array($claimState) === false) {
         return null;
      }
      $claimMode = (int) $claimState['mode'];
      if (($claimMode & 0o170000) !== 0o100000 || ($claimMode & 0o077) !== 0) {
         return null;
      }
      if ($owner !== null && (int) $claimState['uid'] !== $owner) {
         return null;
      }

      $raw = @file_get_contents($claimFile);
      if (is_string($raw) === false || $raw === '') {
         return null;
      }
      $decoded = json_decode($raw, true);
      if (is_array($decoded) === false) {
         return null;
      }
      $expectedHash = $decoded['hash'] ?? null;
      if (
         is_string($expectedHash) === false
         || hash_equals($expectedHash, hash('sha256', $token)) === false
      ) {
         return null;
      }

      $consumed = "{$canonicalDir}/.isolate.claimed-" . bin2hex(random_bytes(16));
      if (@rename($claimFile, $consumed) === false) {
         return null;
      }
      @unlink($consumed);

      $registered = ($decoded['registered'] ?? false) === true;
      $suiteDir = is_string($decoded['suiteDir'] ?? null) ? $decoded['suiteDir'] : '';
      if (str_contains($suiteDir, "\0") || ($registered === false && $suiteDir === '')) {
         return null;
      }
      $mode = ($decoded['mode'] ?? null) === 'agent' ? 'agent' : 'human';
      $output = is_string($decoded['output'] ?? null) ? $decoded['output'] : Outputs::Case->value;
      $segments = is_int($decoded['segments'] ?? null) && $decoded['segments'] >= 0
         ? $decoded['segments']
         : Display::$segments;

      return [
         'report' => "{$canonicalDir}/report.json",
         'trace' => ($decoded['trace'] ?? false) === true ? "{$canonicalDir}/report.json" . Workers::TRACE : '',
         'coverage' => ($decoded['coverage'] ?? false) === true ? "{$canonicalDir}/coverage.json" : '',
         'registered' => $registered,
         'suiteDir' => $suiteDir,
         'caseIndex' => is_int($decoded['caseIndex'] ?? null) ? $decoded['caseIndex'] : 0,
         'suiteIndex' => is_int($decoded['suiteIndex'] ?? null) ? $decoded['suiteIndex'] : 0,
         'mode' => $mode,
         'quiet' => ($decoded['quiet'] ?? false) === true,
         'output' => $output,
         'segments' => $segments,
      ];
   }

   /**
    * Resolve the current POSIX effective UID (preferring `posix_geteuid()`,
    * then Linux `/proc/self/status` without disk I/O or `TMPDIR` trust, and
    * falling back to `tempnam()` + `lstat()` on non-Linux POSIX).
    */
   private static function identify (): null|int
   {
      if (function_exists('posix_geteuid')) {
         return posix_geteuid();
      }
      if (DIRECTORY_SEPARATOR === '\\') {
         return null;
      }

      $status = @file_get_contents('/proc/self/status');
      if (is_string($status) && preg_match('/^Uid:\s+\d+\s+(\d+)/m', $status, $matches) === 1) {
         return (int) $matches[1];
      }

      $probe = @tempnam(sys_get_temp_dir(), 'bootgly-owner-');
      if ($probe === false) {
         return null;
      }
      clearstatcache(true, $probe);
      $state = @lstat($probe);
      @unlink($probe);

      return is_array($state) ? (int) $state['uid'] : null;
   }

   /**
    * Execute one isolated `JIT: false` suite inside a `-d opcache.jit=0` child
    * process and persist its structured report (and optional coverage snapshot).
    */
   private function execute (
      string $suiteDir,
      int $caseIndex,
      int $suiteIndex,
      null|Coverage $Coverage,
      string $reportFile,
      string $coverageFile = ''
   ): void
   {
      // ! Own process group so the parent can cleanly reap any forked server
      //   descendants if this isolated child crashes or is interrupted
      if (function_exists('posix_setpgid')) {
         @posix_setpgid(0, 0);
      }

      $childOwner = getmypid();
      $casesBefore = count(Results::$cases);
      $assertionsBefore = Assertions::$count;
      $started = microtime(true);
      /** @var null|true $inflight */
      $inflight = true;

      // ! Salvage partial report on abrupt exit (e.g. --fail-fast or fatal error)
      register_shutdown_function(function () use (
         $childOwner,
         &$inflight,
         $suiteDir,
         $casesBefore,
         $assertionsBefore,
         $started,
         $reportFile
      ): void {
         if (getmypid() !== $childOwner || $inflight === null) {
            return;
         }

         $Suite = $this->Suite;
         $suiteFailed = $Suite instanceof Suite && $Suite->failed > 0;
         $cases = array_slice(Results::$cases, $casesBefore);
         $hasFailure = $suiteFailed;
         if ($hasFailure === false) {
            foreach ($cases as $entry) {
               if ($entry['status'] === 'failed') {
                  $hasFailure = true;
                  break;
               }
            }
         }

         $fatal = error_get_last();
         $isFatal = is_array($fatal) && in_array(
            $fatal['type'],
            [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR],
            true
         );

         $crashed = $isFatal || $hasFailure === false || $this->sweeping === true;
         $failures = [];
         $death = null;
         if ($crashed) {
            $death = $Suite->running ?? self::OUTSIDE;
            $message = $isFatal
               ? "Isolated JIT: false child terminated with fatal error in {$fatal['file']}:{$fatal['line']}: {$fatal['message']}"
               : "Isolated JIT: false child exited abruptly while running {$suiteDir}.";
            $failures[] = "(suite): {$message}";
         }
         else if ($suiteFailed && $this->tallied === false) {
            // ? Deliberate --fail-fast exit inside Tester::fail(): surface any
            //   muted failures and emit the suite line once before returning
            $quiet = Suite::$quiet;
            $this->replay($Suite, $this->segments, $quiet, $this->Level);
            Display::$segments = $this->segments;
            Suite::$quiet = $quiet;
            Suite::$output = $this->Level;
            if (isSet($Suite->finished) === false && $this->Level === Outputs::Suite && $quiet === false) {
               $Suite->summarize();
            }
            $this->tally($Suite, $this->suite, $this->title);
         }

         $payload = [
            'passed' => $Suite instanceof Suite ? $Suite->passed : 0,
            'failed' => $Suite instanceof Suite
               ? ($crashed ? $Suite->failed : max(1, $Suite->failed))
               : ($crashed ? 0 : 1),
            'skipped' => $Suite instanceof Suite ? $Suite->skipped : 0,
            'case' => $Suite instanceof Suite ? $Suite->case : 0,
            'started' => $Suite instanceof Suite ? $Suite->started : $started,
            'finished' => ($Suite instanceof Suite && isSet($Suite->finished)) ? $Suite->finished : microtime(true),
            'assertions' => Assertions::$count - $assertionsBefore,
            'records' => $Suite instanceof Suite ? $Suite->records : [],
            'reached' => $Suite->reached ?? [],
            'death' => $death,
            'cases' => $cases,
            'tallied' => $crashed ? false : $this->tallied,
            'thrown' => null,
            'aborted' => true,
            'fail_fast_exit' => $crashed === false,
            'crashed' => $crashed,
            'failures' => $failures,
         ];
         $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
         if (is_string($encoded)) {
            $this->persist($reportFile, $encoded);
         }
         @fflush(STDOUT);
      });

      $Suite = null;
      $thrown = null;
      try {
         $Suite = $this->test(
            $suiteDir,
            $caseIndex > 0 ? $caseIndex : null,
            $suiteIndex > 0 ? $suiteIndex : null
         );
      }
      catch (Throwable $Throwable) {
         $thrown = [
            'class' => $Throwable::class,
            'message' => $Throwable->getMessage(),
            'file' => $Throwable->getFile(),
            'line' => $Throwable->getLine(),
         ];
      }

      $Resolved = $Suite ?? $this->Suite;
      $payload = [
         'passed' => $Resolved instanceof Suite ? $Resolved->passed : 0,
         'failed' => $Resolved instanceof Suite ? $Resolved->failed : 0,
         'skipped' => $Resolved instanceof Suite ? $Resolved->skipped : 0,
         'case' => $Resolved instanceof Suite ? $Resolved->case : 0,
         'started' => $Resolved instanceof Suite ? $Resolved->started : $started,
         'finished' => ($Resolved instanceof Suite && isSet($Resolved->finished)) ? $Resolved->finished : microtime(true),
         'assertions' => Assertions::$count - $assertionsBefore,
         'records' => $Resolved instanceof Suite ? $Resolved->records : [],
         'reached' => $Resolved->reached ?? [],
         'cases' => array_slice(Results::$cases, $casesBefore),
         'retries' => $this->retries ?? [],
         'tallied' => $this->tallied,
         'thrown' => $thrown,
         'aborted' => false,
         'fail_fast_exit' => false,
         'crashed' => false,
         'failures' => [],
      ];
      $encoded = json_encode(
         $payload,
         JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
      );
      $this->persist($reportFile, $encoded);
      $inflight = null;

      if ($Coverage !== null && $coverageFile !== '' && $this->isolatedCoverageErrors === []) {
         if ($Coverage->Driver->running) {
            $Coverage->Driver->stop();
         }
         $raw = $Coverage->Driver->collect();
         $included = $Coverage->Driver instanceof Native ? get_included_files() : [];
         $Snapshot = Snapshot::capture($Coverage->Driver, $raw, $included, BOOTGLY_WORKING_DIR);
         if ($this->IsolatedSnapshots !== []) {
            $Snapshot = Snapshot::merge(
               [$Snapshot, ...$this->IsolatedSnapshots],
               BOOTGLY_WORKING_DIR
            );
         }
         $Snapshot->write($coverageFile);
      }

      @fflush(STDOUT);
   }

   /**
    * Run a `JIT: false` Suite in a fresh child PHP process started with
    * `-d opcache.jit=0` and fold its report, records, agent cases, assertions,
    * heatmap, and optional coverage snapshot back into this run.
    */
   private function isolate (
      Suite $Suite,
      string $suiteDir,
      null|int $index,
      null|int $suite,
      string $title,
      int $assertionsBefore,
      null|Meter $Meter,
      null|Heatmap $Heatmap,
      int $segments,
      bool $quiet,
      Outputs $Output
   ): Suite
   {
      $parentPid = $this->worker ? $this->parentPid : 0;
      if ($parentPid > 1 && function_exists('posix_getppid') && posix_getppid() !== $parentPid) {
         exit(1);
      }

      $workspace = Temporaries::reserve('jit-isolate');
      $canonicalWorkspace = realpath($workspace);
      if ($canonicalWorkspace !== false) {
         $workspace = $canonicalWorkspace;
      }
      $reportFile = "{$workspace}/report.json";
      $coverageFile = $this->Coverage !== null ? "{$workspace}/coverage.json" : '';

      $sigterm = defined('SIGTERM') ? (int) SIGTERM : 15;
      $sigkill = defined('SIGKILL') ? (int) SIGKILL : 9;

      $interrupted = 0;
      $previousAsync = null;
      /** @var array<int, int|callable> $previousHandlers */
      $previousHandlers = [];
      $Process = null;
      $Descendants = null;
      /** @var array<int, resource> $pipes */
      $pipes = [];
      $PID = 0;
      $group = false;
      $reapedGroup = false;
      $stderr = '';
      $exitCode = -1;
      $termsig = 0;
      $report = null;
      $trace = null;
      $Snapshot = null;
      $coverageReadFailed = false;
      $parentGone = false;

      try {
         $entry = BOOTGLY_WORKING_DIR . 'bootgly';
         if (is_file($entry) === false) {
            $entry = BOOTGLY_ROOT_DIR . 'bootgly';
         }
         $canonicalEntry = realpath($entry);
         if ($canonicalEntry !== false) {
            $entry = $canonicalEntry;
         }

         // ! Build child PHP command: every forwarded setting, then opcache.jit=0
         //   — PHP keeps the last `-d` given for a setting
         $command = [PHP_BINARY, ...$this->forward(), '-d', 'opcache.jit=0', $entry, 'test'];

         $registered = $suite !== null && $suite > 0 && $this->Suites !== null;
         if ($registered && $this->scopeFlag !== null) {
            $command[] = "--{$this->scopeFlag}";
         }
         if ($this->verbosity > 0) {
            $command[] = '-' . str_repeat('v', $this->verbosity);
         }
         if ($this->sweeping === false) {
            $command[] = '--fail-fast';
         }
         if (Results::$enabled === false) {
            $command[] = '--view=list';
            $command[] = "--output={$Output->value}";
         }
         if ($this->Coverage !== null) {
            $command[] = '--coverage';
            $driver = ($this->coverageDriver !== null && $this->coverageDriver !== '')
               ? $this->coverageDriver
               : Snapshot::identify($this->Coverage->Driver);
            $command[] = "--coverage-driver={$driver}";
            if ($driver === 'native') {
               $command[] = "--coverage-native-mode={$this->coverageNativeMode}";
            }
         }
         if ($registered) {
            $command[] = (string) $suite;
            if ($index !== null && $index > 0) {
               $command[] = (string) $index;
            }
         }

         // ! Write authenticated one-use 0600 claim inside the 0700 workspace
         $token = bin2hex(random_bytes(32));
         $claimPayload = json_encode([
            'hash' => hash('sha256', $token),
            'registered' => $registered,
            'suiteDir' => $registered ? '' : $suiteDir,
            'caseIndex' => $registered ? 0 : ($index ?? 0),
            'suiteIndex' => $registered ? 0 : ($suite ?? 0),
            'mode' => Results::$enabled ? 'agent' : 'human',
            'quiet' => $quiet || $this->view === 'heatmap',
            'output' => $Output->value,
            'segments' => $segments,
            'coverage' => $coverageFile !== '',
            'trace' => $this->trace !== '',
         ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
         if ($this->persist("{$workspace}/.isolate.claim", $claimPayload) === false) {
            throw new RuntimeException("Could not persist isolated JIT: false claim for {$suiteDir}.");
         }

         // ! Sanitize environment: keep BOOTGLY_TEST_DEPTH and BOOTGLY_STORAGE_DIR,
         //   strip agent auto-wrappers and parallel worker markers
         /** @var array<string, string> $environment */
         $environment = getenv();
         foreach ([
            ...array_merge(...array_values(Agent::MARKERS)),
            'AI_AGENT',
            'BOOTGLY_AGENT_STDOUT_REDIRECTED',
            'BOOTGLY_TTY',
            'BOOTGLY_TEST_WORKER',
            'BOOTGLY_TEST_WORKER_SOCKET',
            'BOOTGLY_TEST_WORKER_MODE',
            'BOOTGLY_TEST_WORKER_COVERAGE',
            'BOOTGLY_TEST_ISOLATE_DIR',
            'BOOTGLY_TEST_ISOLATE_TOKEN',
         ] as $variable) {
            unset($environment[$variable]);
         }
         $environment['BOOTGLY_TTY'] = '0';
         $environment['BOOTGLY_TEST_ISOLATE_DIR'] = $workspace;
         $environment['BOOTGLY_TEST_ISOLATE_TOKEN'] = $token;

         if ($this->workerCwd !== null && is_dir($this->workerCwd)) {
            $working = $this->workerCwd;
         }
         else {
            $cwd = getcwd();
            $working = is_string($cwd) ? $cwd : BOOTGLY_WORKING_DIR;
         }

         $passthrough = $this->view === 'list' && Results::$enabled === false && $quiet === false;
         // ! A process that leaves the group of the child keeps the mark open
         $Descendants = new Descendants("{$workspace}/mark");
         $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
            self::MARK => $Descendants->descriptor,
         ];

         // ! Trap SIGINT/SIGTERM while the isolated child runs so Ctrl+C, CI
         //   budget timeouts, or parallel Workers::abort() reap the child's
         //   separate process group cleanly instead of stranding orphan servers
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

         // ! From here on the cases are the child's: if this process dies, nobody
         //   knows which one was under way
         $this->death = ['case' => 0, 'file' => '', 'message' => ''];
         $this->trace();

         $opened = @proc_open($command, $descriptors, $pipes, $working, $environment);
         if (is_resource($opened) === false) {
            throw new RuntimeException("Could not spawn isolated JIT: false child for {$suiteDir}.");
         }
         $Process = $opened;

         stream_set_blocking($pipes[1], false);
         stream_set_blocking($pipes[2], false);

         $status = proc_get_status($Process);
         $PID = (int) $status['pid'];
         $running = $status['running'];
         $final = $status;
         if ($running) {
            if (function_exists('posix_setpgid')) {
               @posix_setpgid($PID, $PID);
            }
            if (function_exists('posix_getpgid')) {
               $group = @posix_getpgid($PID) === $PID;
            }
            // ! The child leads a group of its own: name it, for the pool to
            //   end it if this worker dies first
            if ($this->slot !== '') {
               $this->persist("{$this->slot}/" . Workers::ISOLATED, (string) $PID);
            }
         }

         $drain = static function (array &$open) use ($passthrough, &$stderr): void {
            foreach ($open as $fd => $Pipe) {
               while (true) {
                  $chunk = @fread($Pipe, 65_536);
                  if ($chunk === false || $chunk === '') {
                     break;
                  }
                  if ($fd === 1) {
                     if ($passthrough) {
                        fwrite(STDOUT, $chunk);
                     }
                  }
                  else {
                     if ($passthrough) {
                        fwrite(STDERR, $chunk);
                     }
                     if (strlen($stderr) < 8_192) {
                        $stderr .= substr($chunk, 0, 8_192 - strlen($stderr));
                     }
                  }
               }
               if (feof($Pipe)) {
                  @fclose($Pipe);
                  unset($open[$fd]);
               }
            }
         };

         // @@ Drive loop by child liveness (`$running`): handles stdio-closing
         //    children without blocking in `proc_close()`, avoids pipe-EOF
         //    deadlocks on surviving grandchildren, and checks signals/ppid
         $open = [1 => $pipes[1], 2 => $pipes[2]];
         $preSignaled = false;
         $intercept = static function () use (&$interrupted): int {
            if (function_exists('pcntl_signal_dispatch')) {
               pcntl_signal_dispatch();
            }

            return $interrupted;
         };
         if ($running === false) {
            $drain($open);
         }
         while ($running) {
            if ($intercept() !== 0) {
               break;
            }
            if ($parentPid > 1 && function_exists('posix_getppid') && posix_getppid() !== $parentPid) {
               $parentGone = true;
               break;
            }

            if ($open !== []) {
               $read = array_values($open);
               $write = null;
               $except = null;
               $ready = @stream_select($read, $write, $except, 0, 50_000);
               if ($ready !== false && $ready > 0) {
                  $drain($open);
               }
            }
            else {
               usleep(10_000);
            }

            if ($intercept() !== 0) {
               break;
            }

            if ($group === false && function_exists('posix_getpgid') && @posix_getpgid($PID) === $PID) {
               $group = true;
            }

            // ! On Linux, if the child leader is already a zombie (`Z`), its
            //   PID is kernel-pinned against reuse — signal any lingering PGID
            //   descendants before `proc_get_status()` reaps the zombie
            if ($group && $preSignaled === false && function_exists('posix_kill')) {
               $procStat = @file_get_contents("/proc/{$PID}/stat");
               if (is_string($procStat)) {
                  $rparen = strrpos($procStat, ')');
                  if ($rparen !== false && ($procStat[$rparen + 2] ?? '') === 'Z') {
                     @posix_kill(-$PID, $sigterm);
                     $preSignaled = true;
                  }
               }
            }

            $state = proc_get_status($Process);
            if ($state['running'] === false) {
               $running = false;
               $final = $state;
               $drain($open);
               break;
            }
         }

         if ($interrupted !== 0 || $parentGone) {
            // @ Abort isolated child subtree cleanly within Workers::abort()'s
            //   grace window (SIGTERM -> brief grace -> SIGKILL before proc_close)
            if ($running) {
               if ($group === false && function_exists('posix_getpgid') && @posix_getpgid($PID) === $PID) {
                  $group = true;
               }
               if ($group && function_exists('posix_kill')) {
                  @posix_kill(-$PID, $sigterm);
               }
               @proc_terminate($Process, $sigterm);

               $deadline = microtime(true) + 0.35;
               while (microtime(true) < $deadline) {
                  if ($group === false && function_exists('posix_getpgid') && @posix_getpgid($PID) === $PID) {
                     $group = true;
                  }
                  $state = proc_get_status($Process);
                  if ($state['running'] === false) {
                     $running = false;
                     break;
                  }
                  usleep(20_000);
               }
               if ($running) {
                  if ($group && function_exists('posix_kill')) {
                     @posix_kill(-$PID, $sigkill);
                  }
                  @proc_terminate($Process, $sigkill);
               }
               else if ($group && function_exists('posix_kill') && @posix_kill(-$PID, 0)) {
                  @posix_kill(-$PID, $sigkill);
               }
            }
            else if ($group && function_exists('posix_kill') && @posix_kill(-$PID, 0)) {
               @posix_kill(-$PID, $sigkill);
            }

            foreach ($pipes as $Pipe) {
               if (is_resource($Pipe)) {
                  @fclose($Pipe);
               }
            }
            @proc_close($Process);
            $Process = null;
            $reapedGroup = true;
         }
         else {
            foreach ($pipes as $Pipe) {
               if (is_resource($Pipe)) {
                  @fclose($Pipe);
               }
            }

            // @ Reap any lingering descendants in the owned process group
            //   (0ms overhead when empty; never SIGKILL after empty-group break)
            if ($group && function_exists('posix_kill') && @posix_kill(-$PID, 0)) {
               if ($preSignaled === false) {
                  @posix_kill(-$PID, $sigterm);
               }
               $alive = true;
               $deadline = microtime(true) + 0.15;
               $probe = 'posix_kill';
               while (microtime(true) < $deadline) {
                  usleep(10_000);
                  if (@$probe(-$PID, 0) === false) {
                     $alive = false;
                     break;
                  }
               }
               if ($alive) {
                  @posix_kill(-$PID, $sigkill);
               }
            }
            $reapedGroup = true;

            $termsig = $final['signaled'] ? (int) $final['termsig'] : 0;
            $exitCode = (int) $final['exitcode'];
            $closed = proc_close($Process);
            $Process = null;
            if ($exitCode === -1 && $closed >= 0) {
               $exitCode = $closed;
            }

            if (is_file($reportFile)) {
               $raw = @file_get_contents($reportFile);
               if (is_string($raw) && $raw !== '') {
                  $decoded = json_decode($raw, true);
                  if (is_array($decoded)) {
                     $report = $decoded;
                  }
               }
            }
            if ($report === null && $this->trace !== '') {
               $trace = json_decode((string) @file_get_contents($reportFile . Workers::TRACE), true);
            }
            if ($coverageFile !== '' && is_file($coverageFile)) {
               try {
                  $Snapshot = Snapshot::read($coverageFile);
               }
               catch (Throwable $Throwable) {
                  $coverageReadFailed = true;
                  $this->isolatedCoverageErrors[] = "Isolated JIT: false child coverage snapshot invalid for {$suiteDir}: {$Throwable->getMessage()}";
               }
            }
         }
      }
      finally {
         foreach ($pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         if (is_resource($Process)) {
            $state = proc_get_status($Process);
            if ($state['running']) {
               if ($group && $PID > 0 && function_exists('posix_kill')) {
                  @posix_kill(-$PID, $sigkill);
               }
               @proc_terminate($Process, $sigkill);
            }
            else if ($reapedGroup === false && $group && $PID > 0 && function_exists('posix_kill') && @posix_kill(-$PID, 0)) {
               @posix_kill(-$PID, $sigkill);
            }
            @proc_close($Process);
            $Process = null;
            $reapedGroup = true;
         }
         if ($previousAsync !== null) {
            foreach ($previousHandlers as $sig => $handler) {
               pcntl_signal($sig, $handler);
            }
            pcntl_async_signals($previousAsync);
         }
         // @ What is not in the group of the child: it started a session of its own
         $Descendants?->kill();
         if ($this->slot !== '') {
            @unlink("{$this->slot}/" . Workers::ISOLATED);
         }
         self::reclaim($workspace);
         $this->death = null;
      }

      if ($interrupted !== 0) {
         if ($this->worker) {
            exit(128 + $interrupted);
         }
         $this->interrupted = $interrupted;
         $this->completed = true;
         exit(128 + $interrupted);
      }
      if ($parentGone) {
         exit(1);
      }

      if ($report === null) {
         if ($coverageFile !== '') {
            $this->isolatedCoverageErrors[] = "Isolated JIT: false child produced no coverage snapshot for {$suiteDir}.";
         }
         $detail = trim($stderr);
         if ($termsig > 0) {
            $message = "Isolated JIT: false child killed by signal {$termsig} while running {$suiteDir}.";
         }
         else if ($detail !== '') {
            $message = "Isolated JIT: false child exited {$exitCode} while running {$suiteDir}: {$detail}";
         }
         else {
            $message = "Isolated JIT: false child exited {$exitCode} without writing a report for {$suiteDir}.";
         }

         // ! What the child traced: the case it died in, and the ones that had failed
         $this->bury(is_array($trace) ? ($trace['death'] ?? null) : null, $message);
         if (is_array($trace)) {
            $Suite->records = $this->restore($trace['records'] ?? null);
            $Suite->failed = count($Suite->records) + (is_int($trace['unrecorded'] ?? null) ? $trace['unrecorded'] : 0);
            $Suite->case = $this->death['case'] ?? 0;
            foreach ($Suite->records as $record) {
               Results::record(
                  suite: $Suite->name,
                  case: $record['case'],
                  file: $record['file'],
                  status: 'failed',
                  message: $record['message']
               );
            }
         }

         throw new RuntimeException($message);
      }

      // @ Fold suite stats, records, assertions, agent cases, and coverage
      $Suite->passed = is_scalar($report['passed'] ?? null) ? (int) $report['passed'] : 0;
      $Suite->failed = is_scalar($report['failed'] ?? null) ? (int) $report['failed'] : 0;
      $Suite->skipped = is_scalar($report['skipped'] ?? null) ? (int) $report['skipped'] : 0;
      $Suite->case = is_scalar($report['case'] ?? null) ? (int) $report['case'] : 0;
      if (is_scalar($report['started'] ?? null)) {
         $Suite->started = (float) $report['started'];
      }
      if (is_scalar($report['finished'] ?? null)) {
         $Suite->finished = (float) $report['finished'];
         $Suite->elapsed = $Suite->finished - $Suite->started;
      }

      $Suite->records = $this->restore($report['records'] ?? null);
      foreach (is_array($report['reached'] ?? null) ? $report['reached'] : [] as $file => $results) {
         $Suite->reached[$file] = is_array($results)
            ? array_map(static fn (mixed $result): null|bool => is_bool($result) ? $result : null, array_values($results))
            : false;
      }

      $childAssertions = is_scalar($report['assertions'] ?? null)
         ? (int) $report['assertions']
         : $Suite->assertions;
      Assertions::$count = $assertionsBefore + $childAssertions;

      if (is_array($report['cases'] ?? null)) {
         foreach ($report['cases'] as $entry) {
            if (is_array($entry)) {
               /** @var array{suite:string,case:int,file:string,status:string,message:?string,elapsed_ms:float,skips:array<int,string>} $entry */
               Results::$cases[] = $entry;
            }
         }
      }

      $failFastExit = ($report['fail_fast_exit'] ?? false) === true;
      if ($failFastExit) {
         $this->isolatedFailFastAborted = true;
      }

      if ($Snapshot !== null) {
         $this->IsolatedSnapshots[] = $Snapshot;
      }
      else if ($coverageFile !== '' && $failFastExit === false && $coverageReadFailed === false) {
         $this->isolatedCoverageErrors[] = "Isolated JIT: false child produced no coverage snapshot for {$suiteDir}.";
      }

      $this->tallied = ($report['tallied'] ?? false) === true;
      $this->retries = [];
      foreach (is_array($report['retries'] ?? null) ? $report['retries'] : [] as $case => $limit) {
         if (is_int($case) && is_int($limit)) {
            $this->retries[$case] = $limit;
         }
      }

      // ? A child that reported ends with status 0, whatever it reported: one
      //   that did not died later, and that is a failure of no case
      $lost = ($report['aborted'] ?? false) !== true && ($termsig > 0 || $exitCode > 0);
      if ($lost) {
         $detail = trim($stderr);
         $ending = $termsig > 0 ? "killed by signal {$termsig}" : "exited {$exitCode}";
         $message = "Isolated JIT: false child {$ending} after it ran {$suiteDir}" . ($detail !== '' ? ": {$detail}" : '.');
         $this->bury(null, $message);
      }

      if (is_array($report['thrown'] ?? null)) {
         $thrownClass = is_string($report['thrown']['class'] ?? null) ? $report['thrown']['class'] : RuntimeException::class;
         $thrownMessage = is_string($report['thrown']['message'] ?? null) ? $report['thrown']['message'] : '';
         $thrownFile = is_string($report['thrown']['file'] ?? null) ? $report['thrown']['file'] : '';
         $thrownLine = is_int($report['thrown']['line'] ?? null) ? $report['thrown']['line'] : 0;
         $location = $thrownFile !== '' ? " (at {$thrownFile}:{$thrownLine})" : '';
         $detail = "{$thrownMessage}{$location}" . ($lost ? " — then: {$message}" : '');
         throw match ($thrownClass) {
            LogicException::class => new LogicException($detail),
            InvalidArgumentException::class => new InvalidArgumentException($detail),
            RuntimeException::class => new RuntimeException($detail),
            default => new RuntimeException("{$thrownClass}: {$detail}"),
         };
      }

      if (($report['crashed'] ?? false) === true) {
         $crashDetail = '';
         if (is_array($report['failures'] ?? null) && is_string($report['failures'][0] ?? null)) {
            $crashDetail = $report['failures'][0];
            if (str_starts_with($crashDetail, '(suite): ')) {
               $crashDetail = substr($crashDetail, 9);
            }
         }
         if ($crashDetail === '') {
            $crashDetail = "Isolated JIT: false child exited abruptly while running {$suiteDir}.";
         }
         $this->tallied = false;
         $this->bury($report['death'] ?? null, $crashDetail);

         throw new RuntimeException($crashDetail);
      }
      if ($lost) {
         $this->tallied = false;
         // ! Every case had ended: the failure is the suite's
         $Suite->case = 0;

         throw new RuntimeException($message);
      }

      // @ Mirror Suite::summarize()'s incremental Results accounting so an
      //   in-process --fail-fast exit in a later suite never miscounts this
      //   isolated suite as skipped (Suites::summarize() overwrites on normal end)
      if (Results::$enabled) {
         if ($Suite->failed > 0) {
            Results::$suitesFailed++;
         }
         else if ($Suite->passed === 0 && $Suite->skipped > 0) {
            Results::$suitesSkipped++;
         }
         else {
            Results::$suitesPassed++;
         }
         Results::$assertions += $childAssertions;
         $finished = isSet($Suite->finished) ? $Suite->finished : microtime(true);
         Results::$durationMs += max(0.0, ($finished - $Suite->started) * 1000.0);
      }

      if ($Meter !== null && $Heatmap !== null) {
         if ($Suite->records !== []) {
            $this->plot($Suite, $Meter, $Heatmap, $title);
         }
         else {
            $this->failures += $Suite->failed;
         }
      }

      return $Suite;
   }

   /**
    * Bury the process of the active suite: keep the case that was under way when
    * it died, and what ended it.
    *
    * @param mixed $death The case and its file, as it was reported; `null` when nobody knows.
    */
   private function bury (mixed $death, string $message): void
   {
      $death = is_array($death) ? $death : ['case' => 0, 'file' => ''];

      $this->death = [
         'case' => is_int($death['case'] ?? null) ? $death['case'] : 0,
         'file' => is_string($death['file'] ?? null) ? $death['file'] : null,
         'message' => $message,
      ];
   }

   /**
    * Restore the case records an isolated child wrote.
    *
    * @return array<int, array{case:int,file:string,status:string,results:array<int,bool|null>,description:null|string,message:null|string,debug:null|string,elapsed:null|string,thrown?:true}>
    */
   private function restore (mixed $entries): array
   {
      $records = [];
      foreach (is_array($entries) ? $entries : [] as $entry) {
         if (is_array($entry) === false) {
            continue;
         }
         $results = [];
         if (is_array($entry['results'] ?? null)) {
            foreach ($entry['results'] as $item) {
               $results[] = is_bool($item) ? $item : null;
            }
         }
         $record = [
            'case' => is_int($entry['case'] ?? null) ? $entry['case'] : 0,
            'file' => is_string($entry['file'] ?? null) ? $entry['file'] : '',
            'status' => is_string($entry['status'] ?? null) ? $entry['status'] : 'skipped',
            'results' => $results,
            'description' => is_string($entry['description'] ?? null) ? $entry['description'] : null,
            'message' => is_string($entry['message'] ?? null) ? $entry['message'] : null,
            'debug' => is_string($entry['debug'] ?? null) ? $entry['debug'] : null,
            'elapsed' => is_string($entry['elapsed'] ?? null) ? $entry['elapsed'] : null,
         ];
         if (($entry['thrown'] ?? null) === true) {
            $record['thrown'] = true;
         }
         $records[] = $record;
      }

      return $records;
   }

   /**
    * Best-effort recursive removal of a temporary isolated suite workspace
    * without following symlinks or descending into foreign-owned directories.
    */
   private static function reclaim (string $path, null|int $owner = null): void
   {
      $path = rtrim($path, '/\\');
      $name = basename($path);
      if ($name === '' || $name === '.' || $name === '..') {
         return;
      }

      if ($owner === null) {
         $owner = self::identify();
         if (DIRECTORY_SEPARATOR !== '\\' && $owner === null) {
            return;
         }
      }

      clearstatcache(true, $path);
      $state = @lstat($path);
      if (is_array($state) === false) {
         return;
      }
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
               self::reclaim("{$path}/{$entry}", $owner);
            }
         }
         finally {
            closedir($Directory);
         }
      }

      @rmdir($path);
   }

   /**
    * Coordinate suite execution across isolated worker subprocesses: every
    * `--parallel` run, a serial one with `--retry` in a pool of one, and the
    * failed cases a serial run runs again (`$plan` is empty then).
    *
    * @param array<int, array{index: int, directory: string, weight: float, case?: int}> $plan
    * @param array<string, bool|int|string> $options
    * @param null|array<string, string> $environment The environment of the workers, `null` for this process's own.
    *
    * @return array{0: null|Snapshot, 1: array<int, string>, 2: bool} `[MergedSnapshot, coverageErrors, abortedByFailFast]`
    */
   private function dispatch (
      Suites $Suites,
      array $plan,
      int $parallel,
      null|Coverage $Coverage,
      null|string $coverageDriver,
      string $coverageNativeMode,
      array $options,
      null|Durations $MeasuredDurations,
      null|string $workerCwd = null,
      null|Retries $Retries = null,
      #[SensitiveParameter] null|array $environment = null
   ): array
   {
      if ($plan === [] && ($Retries->pending ?? []) === []) {
         return [null, [], false];
      }

      // ! Build worker PHP command forwarding INI settings, scope, view, and driver
      $command = [PHP_BINARY, ...$this->forward(), $this->entry, 'test'];

      foreach (['bootgly', 'console', 'web'] as $flag) {
         if (isset($options[$flag])) {
            $command[] = "--{$flag}";
            break;
         }
      }
      if ($this->verbosity > 0) {
         $command[] = '-' . str_repeat('v', $this->verbosity);
      }
      if ($this->sweeping === false) {
         $command[] = '--fail-fast';
      }
      // ! A worker retries nothing: it traces its cases, for a retry to be judged by
      if ($Retries?->limit !== null) {
         $command[] = "--retry={$Retries->limit}";
      }
      if (Results::$enabled === false) {
         $command[] = "--view={$this->view}";
         if ($this->view === 'list') {
            $command[] = "--output={$this->Level->value}";
         }
      }
      if ($Coverage !== null) {
         $command[] = '--coverage';
         if ($coverageDriver !== null && $coverageDriver !== '') {
            $command[] = "--coverage-driver={$coverageDriver}";
         }
         if ($coverageDriver === 'native') {
            $command[] = "--coverage-native-mode={$coverageNativeMode}";
         }
      }

      // ! Sanitized worker environment — strip agent markers so the `bootgly`
      //   launcher never wraps workers in a second stdout-capturing process
      $environment ??= getenv();
      foreach ([
         ...array_merge(...array_values(Agent::MARKERS)),
         'AI_AGENT',
         'BOOTGLY_AGENT_STDOUT_REDIRECTED',
         'BOOTGLY_TTY',
         'BOOTGLY_TEST_ISOLATE_DIR',
         'BOOTGLY_TEST_ISOLATE_TOKEN',
      ] as $variable) {
         unset($environment[$variable]);
      }
      $environment['BOOTGLY_TEST_WORKER_MODE'] = Results::$enabled ? 'agent' : 'human';

      $workspace = Temporaries::reserve('parallel');
      if ($workerCwd !== null && is_dir($workerCwd)) {
         $working = $workerCwd;
      }
      else {
         $cwd = getcwd();
         $working = is_string($cwd) ? $cwd : BOOTGLY_WORKING_DIR;
      }

      $Workers = new Workers(
         concurrency: $parallel,
         sweeping: $this->sweeping,
         workspace: $workspace,
         working: $working,
         command: $command,
         environment: $environment,
         coverage: $Coverage !== null
      );

      // ! Aggregate one completed suite report atomically
      $fold = static function (array $report) use ($Suites, $MeasuredDurations): void {
         $directory = is_string($report['directory'] ?? null) ? $report['directory'] : '';
         $elapsedMs = is_scalar($report['elapsed_ms'] ?? null) ? (float) $report['elapsed_ms'] : 0.0;
         if ($MeasuredDurations !== null && $directory !== '') {
            $MeasuredDurations->record($directory, $elapsedMs);
         }

         $failed = (bool) ($report['failed'] ?? true);
         if ($failed) {
            $Suites->failed++;
         }
         // ? A flaky suite is counted by `$Suites->flaky`, never as a pass
         else if (($report['flaky'] ?? false) === false) {
            $Suites->passed++;
         }

         Assertions::$count += is_scalar($report['assertions'] ?? null) ? (int) $report['assertions'] : 0;

         if (Results::$enabled) {
            $cases = $report['cases'] ?? [];
            if (is_array($cases)) {
               foreach ($cases as $entry) {
                  if (is_array($entry)) {
                     /** @var array{suite:string,case:int,file:string,status:string,message:?string,elapsed_ms:float,skips:array<int,string>} $entry */
                     Results::$cases[] = $entry;
                  }
               }
            }
         }
      };

      // @ Execute pool: aggregate and print each suite as it completes
      $unstarted = $Workers->execute($plan, function (array $report) use ($fold): void {
         // ? What runs again is counted once, when its retries are over
         $attempt = is_int($report['attempt'] ?? null) ? $report['attempt'] : 0;
         if ($attempt === 0 && ($report['held'] ?? false) === false) {
            $fold($report);
         }

         if (Results::$enabled) {
            return;
         }

         $directory = is_string($report['directory'] ?? null) ? $report['directory'] : '';
         if ($attempt > 0) {
            $index = is_int($report['index'] ?? null) ? $report['index'] : 0;
            $limit = is_int($report['limit'] ?? null) ? $report['limit'] : 0;
            $clean = $this->clean($directory);
            $case = is_int($report['case'] ?? null) && $report['case'] > 0 ? " case {$report['case']}" : '';
            fwrite(STDOUT, "[test] retry {$attempt} of {$limit}: ({$index}) {$clean}{$case} ran again, alone" . PHP_EOL);
         }

         $stdout = is_string($report['stdout'] ?? null) ? $report['stdout'] : '';
         $stderr = is_string($report['stderr'] ?? null) ? $report['stderr'] : '';
         if ($stdout !== '') {
            fwrite(STDOUT, $stdout);
         }
         if (($report['crashed'] ?? false) === true) {
            $index = is_scalar($report['index'] ?? null) ? (int) $report['index'] : 0;
            $clean = $this->clean($directory);
            $thrown = ($report['thrown'] ?? false) === true;
            if ($stdout !== '' && str_ends_with($stdout, "\n") === false) {
               fwrite(STDOUT, PHP_EOL);
            }
            if ($thrown === false || ($report['tallied'] ?? false) === false) {
               $label = $thrown ? '1 failed' : '1 failed (worker crashed)';
               fwrite(STDOUT, "\033[91m✘\033[0m \033[36m({$index})\033[0m {$clean}  \033[91m{$label}\033[0m" . PHP_EOL);
            }
            $failures = $report['failures'] ?? [];
            if (is_array($failures)) {
               foreach ($failures as $failure) {
                  if (is_string($failure)) {
                     fwrite(STDOUT, '   ' . $this->clean($failure) . PHP_EOL);
                  }
               }
            }
         }
         if ($stderr !== '') {
            fwrite(STDERR, $stderr);
         }
      }, $Retries);

      // @@ The one report that counts for each suite that had a retry
      foreach ($Retries->reports ?? [] as $report) {
         $fold($report);
      }

      // @@ A worker that died with no suite left to blame fails the run itself
      foreach ($Workers->deaths as $death) {
         $this->deaths++;
         Results::record(suite: '(worker)', case: 0, file: '', status: 'failed', message: $death);
         if (Results::$enabled === false) {
            fwrite(STDOUT, "\033[91m✘\033[0m " . $this->clean($death) . PHP_EOL);
         }
      }

      $Suites->skipped += $unstarted;
      $this->interrupted = $Workers->interrupted;
      $abortedByFailFast = $Workers->aborted;

      if ($Coverage === null) {
         return [null, [], $abortedByFailFast];
      }
      if ($abortedByFailFast) {
         return [null, [], true];
      }
      if ($Workers->errors !== []) {
         return [null, array_values($Workers->errors), false];
      }
      if ($Workers->Snapshots === []) {
         return [null, [], false];
      }

      try {
         $Merged = Snapshot::merge($Workers->Snapshots, BOOTGLY_WORKING_DIR);
      }
      catch (InvalidArgumentException | RuntimeException $Exception) {
         return [null, [$Exception->getMessage()], false];
      }

      return [$Merged, [], false];
   }

   /**
    * Report what the retries found: in the results document, in the human
    * summary, and as a warning and a job summary line on GitHub Actions.
    */
   private function conclude (Retries $Retries): void
   {
      // ? Nothing asked for a retry
      if ($Retries->limit === null && $Retries->held === []) {
         return;
      }

      if (Results::$enabled) {
         Results::$retry = [
            'limit' => $Retries->limit,
            'refusal' => $Retries->refusal,
            'recovered' => $Retries->recovered,
            'flaky' => $Retries->flaky,
            'failed' => $Retries->failed,
         ];
      }
      else {
         fwrite(STDOUT, $Retries->format());
      }

      // ? Outside GitHub, or nothing flaky. A container cell is given the
      //   summary file alone: the suites take a user's paths there
      $summary = getenv('GITHUB_STEP_SUMMARY');
      $summary = is_string($summary) ? $summary : '';
      if ($Retries->flaky === [] || ($summary === '' && getenv('GITHUB_ACTIONS') !== 'true')) {
         return;
      }

      // @ STDERR: GitHub reads commands there too, and stdout may be a document
      foreach ($Retries->annotate() as $command) {
         fwrite(STDERR, $command . PHP_EOL);
      }
      if ($summary !== '') {
         $items = implode(PHP_EOL, $Retries->digest()) . PHP_EOL;
         if (@file_put_contents($summary, $items, FILE_APPEND | LOCK_EX) === false) {
            $path = $this->clean($summary);
            fwrite(STDERR, "[test] retry: the job summary could not be written to '{$path}'." . PHP_EOL);
         }
      }
   }

   /**
    * Trim the case records of a suite to what a retry is judged by.
    *
    * @param array<int,array{case:int,file:string,status:string,results:array<int,bool|null>,description:null|string,message:null|string,debug:null|string,elapsed:null|string,thrown?:true}> $records
    *
    * @return list<array{case:int,file:string,status:string,results:array<int,bool|null>,description:null|string,message:null|string,thrown?:true}>
    */
   private function trim (array $records): array
   {
      $trimmed = [];
      foreach ($records as $record) {
         unset($record['debug'], $record['elapsed']);
         $trimmed[] = $record;
      }

      return $trimmed;
   }

   /**
    * Finalize coverage: compile raw hits (from driver stop or merged snapshot),
    * optionally export the raw snapshot, render reports, and evaluate gates.
    *
    * @param null|array<int, array{index: int, directory: string, weight: float}> $plan
    * @param array<int, string> $coveragePaths
    * @param null|array<string, array<int, true>> $coverageChanges
    */
   private function cover (
      Coverage $Coverage,
      Suites $Suites,
      int $suiteIndex,
      null|array $plan,
      array $coveragePaths,
      null|string $coverageReport,
      null|string $coverageExport,
      null|string $coverageRange,
      null|array $coverageChanges,
      null|Gate $Gate,
      null|Snapshot $Snapshot = null
   ): bool
   {
      $gated = true;
      $includes = [];
      $targets = [];

      $selected = null;
      if ($plan !== null) {
         $selected = [];
         foreach ($plan as $item) {
            $selected[$item['index']] = true;
         }
      }

      // @ Restrict coverage to selected suite scopes and, when possible,
      //   to each suite's canonical SUT file (pure SUT report).
      foreach ($Suites->directories as $index => $dir) {
         $oneBased = $index + 1;
         if ($suiteIndex > 0 && $suiteIndex !== $oneBased) {
            continue;
         }
         if ($selected !== null && isset($selected[$oneBased]) === false) {
            continue;
         }

         $scope = rtrim(str_replace('\\', '/', $dir), '/');
         if ($scope === '') {
            continue;
         }

         $source = $scope;
         $targetable = true;

         if (str_contains($scope, '/tests/')) {
            [$source] = explode('/tests/', $scope, 2);
            $targetable = false;
         }
         else if (str_ends_with($scope, '/tests')) {
            $source = substr($scope, 0, -6);
            $targetable = false;
         }

         if ($source === '') {
            continue;
         }

         $includes[] = $source;

         $target = $targetable ? $this->locate($source) : null;
         if ($target !== null && ! str_ends_with($source, '/Tests')) {
            $targets[] = $target;
         }
      }

      $Coverage->includes = array_values(array_unique($includes));
      if ($suiteIndex > 0) {
         $Coverage->targets = array_values(array_unique($targets));
      }

      // ? A measured path replaces the suite scopes: the report covers
      //   every source under it, loaded or not
      if ($coveragePaths !== []) {
         $Coverage->includes = array_map(
            static fn (string $path): string => "{$path}/",
            $coveragePaths
         );
         $Coverage->targets = [];
      }

      // ? A measurement that cannot complete fails the run with its reason, never a trace
      try {
         if ($Snapshot !== null) {
            $Coverage->load($Snapshot);
         }
         else {
            $Coverage->stop();
         }

         if ($coverageExport !== null) {
            $Coverage->export($coverageExport);
         }
      }
      catch (LogicException | RuntimeException $Exception) {
         $gated = false;
         $message = $this->clean($Exception->getMessage());
         fwrite(STDERR, "[test] Coverage: {$message}" . PHP_EOL);
         Results::$coverage = ['gate' => 'failed', 'failures' => [$Exception->getMessage()]];
      }

      // @ Render report unless the caller asked exclusively for raw snapshot export
      if ($gated && ($coverageReport !== null || $coverageExport === null || $Coverage->diff)) {
         $reportOption = $coverageReport ?? 'text';
         $parts  = explode(':', $reportOption, 2);
         $format = $parts[0];
         $path   = $parts[1] ?? null;

         $rendered = $Coverage->report($format);

         if ($path !== null) {
            $isStdio = in_array(strtolower($path), ['php://stdout', 'php://stderr', 'php://output'], true);
            $written = $isStdio
               ? (@file_put_contents($path, $rendered) !== false)
               : $this->persist($path, $rendered);
            if ($written === false) {
               $gated = false;
               $cleanPath = $this->clean($path);
               $reason = "Coverage: the report could not be written to '{$cleanPath}'";
               fwrite(STDERR, "[test] {$reason}" . PHP_EOL);
               Results::$coverage = ['gate' => 'failed', 'failures' => [$reason]];
            }
         }
         else {
            echo $rendered;
         }
      }

      // ? Sources in scope the driver cannot reach are neither covered nor
      //   unchanged: a gate cannot pass over them
      if ($gated && $Coverage->unmeasured !== []) {
         $count = count($Coverage->unmeasured);
         $reasons = ["Coverage: {$count} source(s) in scope that the coverage driver cannot measure:"];
         foreach ($Coverage->unmeasured as $file) {
            $reasons[] = "  {$file}";
         }
         foreach ($reasons as $reason) {
            fwrite(STDERR, "[test] {$reason}" . PHP_EOL);
         }

         if ($Gate !== null) {
            $gated = false;
            Results::$coverage = ['gate' => 'failed', 'failures' => $reasons];
         }
      }

      // @ Gate
      if ($Gate !== null && $gated && $coverageChanges !== null && $Coverage->data === []) {
         fwrite(STDERR, "[test] Coverage gate: '{$coverageRange}' changed no statement in the measured scope — nothing to check." . PHP_EOL);
         Results::$coverage = ['gate' => 'skipped', 'failures' => []];
      }
      else if ($Gate !== null && $gated) {
         $gated = $Gate->check($Coverage->data);
         Results::$coverage = [
            'gate' => $gated ? 'passed' : 'failed',
            'failures' => $Gate->failures,
         ];

         if ($gated === false) {
            foreach ($Gate->failures as $failure) {
               fwrite(STDERR, "[test] {$failure}" . PHP_EOL);
            }
         }
         else if (Results::$enabled === false) {
            fwrite(STDOUT, sprintf(
               'Coverage gate: passed — %.2f%% of %d statements covered.' . PHP_EOL,
               $Gate->percent,
               $Gate->statements
            ));
         }
      }

      return $gated;
   }

   // # Help
   /**
    * Show the test command usage information.
    *
    * @return bool
    */
   /**
    * Survey the kit's registered project paths, registry order.
    *
    * Reads the consumer registry file DIRECTLY: `Projects::read()` falls back
    * to the author registry, which would hand a registry-less kit the
    * framework's own Demo entries — poisoning both the matcher and the picker.
    *
    * @return null|array<string> `null` when a registry exists but cannot be
    *    read (already reported on STDERR); an empty list when there is none.
    */
   private function survey (): null|array
   {
      // !
      $file = BOOTGLY_WORKING_DIR . 'projects/Bootgly.projects.php';
      $name = basename($file);

      // ? Not a readable regular file: absent (an empty kit) or unreadable.
      //   `is_file()` is also false when `stat()` is denied — an SELinux
      //   label without a relabel, a parent without search permission — so
      //   a name the directory still lists (or a directory that cannot be
      //   listed) is a registry the process may not read, never "no registry"
      $reason = null;
      $listed = true;
      if (is_file($file) === false) {
         $directory = dirname($file);
         $entries = is_dir($directory) === true ? @scandir($directory) : [];
         if ($entries !== false && in_array($name, $entries, true) === false) {
            return [];
         }
         $listed = $entries !== false;
         // ? Present but not a regular file (a directory, a FIFO, a device):
         //   never opened — a FIFO would block the run, a device be included
         $status = @stat($file);
         if (is_array($status) && ((int) $status['mode'] & 0170000) !== 0100000) {
            $reason = 'not a regular file';
         }
      }
      if ($reason === null) {
         $Handle = @fopen($file, 'rb');
         if ($Handle === false) {
            $error = error_get_last()['message'] ?? '';
            $marker = 'Failed to open stream: ';
            $offset = strpos($error, $marker);
            $reason = $offset === false
               ? 'cannot be opened'
               : substr($error, $offset + strlen($marker));
            // ? A directory that cannot be listed hid an absent registry
            if ($listed === false && str_contains($reason, 'No such file or directory')) {
               return [];
            }
         }
         else {
            fclose($Handle);
         }
      }
      if ($reason !== null) {
         $hint = 'check its permissions (and its SELinux label on a bind mount)';
         fwrite(STDERR, "[test] project registry unreadable: {$file} ({$reason}) — {$hint}." . PHP_EOL);

         return null;
      }

      $loaded = include $file;
      // ? A registry that returns something else is NOT an empty kit: saying
      //   "no registered projects" would send the user to register what is
      //   already there, in the file the runner just discarded
      if (is_array($loaded) === false) {
         fwrite(
            STDERR,
            '[test] projects/Bootgly.projects.php did not return an array — the project registry'
            . ' cannot be read.' . PHP_EOL
         );

         return null;
      }

      // @@ Defense against a hand-edited registry: only path-safe keys count
      $paths = [];
      foreach (array_keys($loaded) as $path) {
         if (is_string($path) === true && Projects::check($path) === true) {
            $paths[] = $path;
         }
      }

      // :
      return $paths;
   }

   /**
    * Situate the working directory against the kit's registered projects.
    *
    * @param array<string> $paths Registered project paths, registry order.
    *
    * @return null|false|string `null` = outside `projects/` (the kit root or
    * anywhere else); an empty string = `projects/` itself (every project); a
    * registered path (e.g. `App/API`) = the LONGEST registered owner of the
    * working directory; `false` = under `projects/` but owned by none.
    */
   private function situate (array $paths): null|false|string
   {
      // ! Both sides canonical — a symlinked kit or cwd must compare equal
      $projects = realpath(BOOTGLY_WORKING_DIR . 'projects');
      $cwd = getcwd();
      $cwd = $cwd === false ? false : realpath($cwd);
      // ?
      if ($projects === false || $cwd === false) {
         return null;
      }
      $projects = str_replace(chr(92), '/', $projects);
      $cwd = str_replace(chr(92), '/', $cwd);

      // ?: `projects/` itself
      if ($cwd === $projects) {
         return '';
      }
      // ?: outside `projects/`
      if (str_starts_with("{$cwd}/", "{$projects}/") === false) {
         return null;
      }

      // @@ Longest registered owner wins: `projects/App/API/x` with both
      //   `App` and `App/API` registered belongs to `App/API`
      $relative = substr($cwd, strlen($projects) + 1);
      $owner = false;
      foreach ($paths as $path) {
         if ($relative !== $path && str_starts_with($relative, "{$path}/") === false) {
            continue;
         }
         if ($owner === false || strlen($path) > strlen($owner)) {
            $owner = $path;
         }
      }

      // :
      return $owner;
   }

   /**
    * Merge every registered project registry into one Suites run.
    *
    * @param array<string> $paths Registered project paths, registry order.
    *
    * @return array{null|Suites, array<string, int>, array<string>, array<string>}
    * The merged Suites (`null` when nothing is executable), the executed paths
    * mapped to their suite counts, the registered-but-registry-less paths, and
    * the paths whose registry could not be read.
    */
   private function merge (array $paths): array
   {
      // !
      $directories = [];
      $executed = [];
      $missing = [];
      $broken = [];

      // @@ Reusing Tests per project buys the registry contract and the
      //   prefixing uniformly; the throwaway instances only build directories
      foreach ($paths as $path) {
         $file = BOOTGLY_WORKING_DIR . "projects/{$path}/tests/" . BOOTSTRAP_FILENAME;
         // ? Informational, not a failure — the caller prints the set
         if (is_file($file) === false) {
            $missing[] = $path;

            continue;
         }

         // ? A registry that throws or returns the wrong shape is ONE
         //   project's problem: without this, the first broken registry ends
         //   the merged run before any other project's suites are scheduled,
         //   and the message never names the file
         try {
            $Project = new Tests($file, "projects/{$path}/");
         }
         catch (Throwable $Throwable) {
            fwrite(
               STDERR,
               "[test] projects/{$path}/tests/" . BOOTSTRAP_FILENAME . ' could not be read: '
               . $Throwable->getMessage() . ' (skipped)' . PHP_EOL
            );

            $broken[] = $path;

            continue;
         }

         foreach ($Project->Suites->directories as $directory) {
            $directories[] = $directory;
         }
         $executed[$path] = count($Project->Suites->directories);
      }

      // ?:
      if ($directories === []) {
         return [null, $executed, $missing, $broken];
      }

      // :
      return [new Suites($directories), $executed, $missing, $broken];
   }

   /**
    * Pick a test scope interactively — one registered project, or all.
    *
    * @param array<string> $paths Registered project paths, registry order.
    *
    * @return null|string The chosen path, an empty string for every project,
    * `null` when aborted or with nothing to pick from.
    */
   private function pick (array $paths): null|string
   {
      // ?
      if ($paths === []) {
         return null;
      }

      $Terminal = CLI->Terminal;

      $Select = new Select($Terminal->Input, $Terminal->Output);
      $Select->title = "@#Cyan:Which test scope?@;\n@#Black:(↑/↓ to move, Enter to confirm)@;";
      foreach ($paths as $path) {
         $Select->options[] = "projects/{$path}";
         $Select->details[] = is_file(BOOTGLY_WORKING_DIR . "projects/{$path}/tests/" . BOOTSTRAP_FILENAME) === true
            ? ''
            : 'no tests/' . BOOTSTRAP_FILENAME;
      }
      $Select->options[] = 'All projects';
      $Select->details[] = '';

      // @@ Render until Enter (EOF-safe: an empty selection aborts)
      foreach ($Select->selecting() as $ignored);

      // ?
      $selected = $Select->selected[0] ?? null;
      if ($selected === null) {
         return null;
      }

      // :
      return (int) $selected === count($paths) ? '' : $paths[(int) $selected];
   }

   /**
    * Instruct a run that resolved no scope — state what would have been asked.
    *
    * On STDERR: immune to the agent wrapper's stdout draining, and the caller
    * returns false, so a misconfigured CI job can never read as green.
    *
    * @param array<string> $paths Registered project paths, registry order.
    *
    * @return void
    */
   private function instruct (array $paths): void
   {
      // ?
      if ($paths === []) {
         fwrite(
            STDERR,
            '[test] no scope: this kit has no registered projects yet — create one with'
            . ' `bootgly projects create <Name> --yes`, then run `bootgly test` from its directory.' . PHP_EOL
         );

         return;
      }

      // :
      fwrite(STDERR, '[test] no scope: `bootgly test` runs the suites of where you stand.' . PHP_EOL);
      fwrite(STDERR, 'Registered projects:' . PHP_EOL);
      foreach ($paths as $path) {
         fwrite(STDERR, "   cd projects/{$path} && bootgly test" . PHP_EOL);
      }
      fwrite(STDERR, '   cd projects && bootgly test   (all projects)' . PHP_EOL);
      fwrite(STDERR, 'Platform scopes: bootgly test --bootgly|--console|--web' . PHP_EOL);
   }

   public function help (array $arguments = []): bool
   {
      // ? Benchmark subcommand help — delegate so `test benchmark [case] --help`
      //   renders the runner-specific usage, not the test-runner help
      if (($arguments[0] ?? null) === 'benchmark') {
         return $this->benchmark(array_slice($arguments, 1), ['help' => true]);
      }

      $Output = CLI->Terminal->Output;

      $Output->write(PHP_EOL);

      // # Header
      $Fieldset = new Fieldset($Output);
      $Fieldset->title = "@#Cyan: {$this->name} @;";
      $Fieldset->content = $this->description;
      $Fieldset->render();

      // # Arguments
      $arguments = [
         '[suite]' => 'Suite index (1-based, in the resolved scope); omit it to run all its suites',
         '[case]' => 'Test case index inside the selected suite (1-based)',
         'benchmark' => 'Benchmark subcommand; see: bootgly test benchmark --help',
      ];
      $width = 0;
      foreach ($arguments as $argument => $description) {
         $width = max($width, strlen($argument));
      }
      $content = '';
      foreach ($arguments as $argument => $description) {
         $padding = str_pad('', $width - strlen($argument));
         $content .= "@#Yellow:{$argument}@;{$padding}  {$description}" . PHP_EOL;
      }
      $content = rtrim($content);
      $Fieldset = new Fieldset($Output);
      $Fieldset->title = '@#Cyan: Test arguments @;';
      $Fieldset->content = $content;
      $Fieldset->render();

      // # Options
      $width = 0;
      foreach ($this->options as $flags) {
         $width = max($width, strlen(implode(', ', $flags)));
      }
      $content = '';
      foreach ($this->options as $description => $flags) {
         $joined = implode(', ', $flags);
         $padding = str_pad('', $width - strlen($joined));
         $content .= "@#Yellow:{$joined}@;{$padding}  {$description}" . PHP_EOL;
      }
      $content = rtrim($content);
      $Fieldset = new Fieldset($Output);
      $Fieldset->title = '@#Cyan: Test options @;';
      $Fieldset->content = $content;
      $Fieldset->render();

      // # Usage
      $Fieldset = new Fieldset($Output);
      $Fieldset->title = '@#green: Test usage @;';
      $Fieldset->content = 'bootgly test @#Black: [suite] [case] @;@.;';
      $Fieldset->content .= 'bootgly test @#Black: --parallel[=N|auto] [--shard=K/N] [--durations[=N]] @;@.;';
      $Fieldset->content .= 'bootgly test @#Black: [suite] [case] --retry=N @;@.;';
      $Fieldset->content .= 'bootgly test @#Black: [suite] --coverage [--coverage-export=PATH] @;@.;';
      $Fieldset->content .= 'bootgly test @#Black: --coverage-merge=GLOB [--coverage-report=FORMAT[:PATH]] @;@.;';
      $Fieldset->content .= 'bootgly test @#Black: [suite] --view=heatmap @;@.;';
      $Fieldset->content .= 'bootgly test @#Black: [suite] --output=LEVEL @;@.;';
      $Fieldset->content .= 'bootgly test @#Black: [suite] --fail-fast @;@.;';
      $Fieldset->content .= 'bootgly test @#Black: benchmark CASE --opponents=LIST --loads=SET:SELECTOR @;';
      $Fieldset->render();

      // # Examples
      $examples = '@#Black:bootgly test@;' . PHP_EOL;
      $examples .= '@#Black:bootgly test 23@;' . PHP_EOL;
      $examples .= '@#Black:bootgly test 23 1@;' . PHP_EOL;
      $examples .= '@#Black:bootgly test --parallel=auto --durations=15@;  (parallel across CPU cores + top 15 slowest suites)' . PHP_EOL;
      $examples .= '@#Black:bootgly test --parallel=4 --shard=1/4 --durations-in=durations.json@;  (LPT-balanced CI shard)' . PHP_EOL;
      $examples .= '@#Black:bootgly test --parallel=4 --retry=1@;  (run each failed suite again, alone; a pass is reported as flaky)' . PHP_EOL;
      $examples .= '@#Black:bootgly test --parallel=4 --coverage --coverage-export=shard-1.cov.json@;  (export raw coverage snapshot)' . PHP_EOL;
      $examples .= '@#Black:bootgly test --coverage-merge=\'shards/*.cov.json\' --coverage-path=Bootgly/ --coverage-floor=80@;  (merge snapshots + gate)' . PHP_EOL;
      $examples .= '@#Black:bootgly test --view=heatmap@;' . PHP_EOL;
      $examples .= '@#Black:bootgly test --output=case > tests.log@;  (one line per case, no passing assertion)' . PHP_EOL;
      $examples .= '@#Black:bootgly test 23 --fail-fast@;  (stop at the first failing case)' . PHP_EOL;
      $examples .= '@#Black:php -d opcache.enable_cli=0 bootgly test 8 --coverage-driver=native@;' . PHP_EOL;
      $examples .= '@#Black:bootgly test --coverage --coverage-path=Bootgly/ --coverage-floor=80 --coverage-classes@;  (coverage gate)' . PHP_EOL;
      $examples .= '@#Black:bootgly test --coverage --coverage-diff=origin/main...HEAD --coverage-path=Bootgly/ --coverage-floor=90@;  (gate on changed lines)' . PHP_EOL;
      $examples .= '@#Black:AI_AGENT=1 bootgly test@;  (JSON results for AI agents — every failure; add --fail-fast to stop at the first)';
      $Fieldset = new Fieldset($Output);
      $Fieldset->title = '@#green: Test examples @;';
      $Fieldset->content = $examples;
      $Fieldset->render();

      $Output->render('@.;');

      return true;
   }

   // # Test Suite
   public function test (string $suite_dir, null|int $index, null|int $suite = null): Suite
   {
      /** @var array<int,int|callable> $signalHandlers */
      $signalHandlers = [];
      $asyncSignals = null;
      if (
         function_exists('pcntl_async_signals')
         && function_exists('pcntl_signal')
         && function_exists('pcntl_signal_get_handler')
      ) {
         $asyncSignals = pcntl_async_signals();
         foreach ([
            'SIGALRM',
            'SIGCHLD',
            'SIGCONT',
            'SIGHUP',
            'SIGINT',
            'SIGIO',
            'SIGIOT',
            'SIGPIPE',
            'SIGQUIT',
            'SIGTERM',
            'SIGTSTP',
            'SIGURG',
            'SIGUSR1',
            'SIGUSR2',
            'SIGWINCH',
         ] as $signalName) {
            if (defined($signalName) === false) {
               continue;
            }

            $signal = (int) constant($signalName);
            $signalHandlers[$signal] = pcntl_signal_get_handler($signal);
         }
      }
      $processTitle = function_exists('cli_get_process_title')
         ? cli_get_process_title()
         : false;
      if ($processTitle === '' && is_file('/proc/self/cmdline')) {
         $cmdline = @file_get_contents('/proc/self/cmdline');
         if (is_string($cmdline) && $cmdline !== '') {
            $processTitle = trim(str_replace("\0", ' ', $cmdline));
         }
      }

      // ! No suite is under the runner until this one loads — a crash before
      //   the include must never be blamed on the previous suite
      $this->Suite = null;
      $this->tallied = false;
      $this->retries = null;
      $this->death = null;
      // ! A probe Suite that a case builds is not the one this run traces, and
      //   a case may run a suite by a runner of its own, in this process
      $Tracer = Suite::$Tracer;
      $Observer = Suite::$Observer;
      if ($this->trace !== '') {
         Suite::$Tracer = function (Suite $Moved): void {
            if ($Moved === $this->Suite) {
               $this->trace();
            }
         };
         $this->trace();
      }
      $previousCount = Suites::$count;
      if ($suite !== null) {
         Suites::$count = $suite;
      }
      $this->suite = $suite ?? Suites::$count;
      // ! Display & output statics
      // Suites (e.g. live-server E2E boots, probe suites) may mute the global
      // Display or mutate Suite::$quiet / Suite::$output; restore the caller's
      // state so later suites stay visible at the runner's chosen level.
      $segments = Display::$segments;
      $this->segments = $segments;
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $output = Suite::$output;
      $runner = $this->owner > 0 ? $this->owner : (getmypid() ?: 0);

      // ! Entries already inside a tests folder load their own autoboot —
      //   including workspace-root suites (`tests/...`, e.g. the kit example)
      $normalized = rtrim(str_replace('\\', '/', $suite_dir), '/');
      $hasTests = $normalized === 'tests'
         || str_contains($normalized, '/tests/')
         || str_ends_with($normalized, '/tests')
         || str_starts_with($normalized, 'tests/');
      // ! Title — the suite's tests directory path
      $title = $normalized;
      if ($hasTests === false) {
         $title .= '/tests';
      }
      $this->title = $title;
      $bootstrap_file = str_replace('\\', '/', $suite_dir . ($hasTests ? '' : '/tests') . '/' . BOOTSTRAP_FILENAME);
      $bootstrap_file = preg_replace('#/{2,}#', '/', $bootstrap_file) ?? $bootstrap_file;
      $bootstrap = BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR
         ? BOOTGLY_WORKING_DIR . $bootstrap_file
         : BOOTGLY_ROOT_DIR . $bootstrap_file;

      $JIT = false;
      $assertionsBefore = Assertions::$count;
      // ? Whether the suite returned — one that threw gets tallied by record()
      //   after Suite::abort() settles its unreached cases
      $returned = false;

      // @
      try {
         if (is_file($bootstrap) === false) {
            $suite ??= 0;
            throw new LogicException("Test suite index {$suite} was not loaded or does not exist: {$suite_dir}");
         }

         // ? Trace each suite boundary to STDERR (immune to Display muting) — set
         //   BOOTGLY_TEST_TRACE=1 to locate a stall in otherwise-silent suites.
         if ($this->isolated === false && Environment::get('BOOTGLY_TEST_TRACE')) {
            fwrite(STDERR, "[test-trace] suite {$suite}: {$suite_dir}" . PHP_EOL);
         }

         // ? The contract owns exit-on-failure for every suite: a suite autoboot
         //   may flip the static for ITSELF (the E2E harnesses manage their own
         //   cases), never for the suites after it
         Suite::$exitOnFailure = $this->sweeping === false;

         $Suite = include $bootstrap;
         // ?
         if ($Suite instanceof Suite === false) {
            $suite ??= 0;
            throw new LogicException("Test suite index {$suite} did not load a valid Suite: {$suite_dir}");
         }

         // ? A case the suite does not register would run nothing and still
         //   report green — refuse it before the suite is under the runner (a
         //   suite-level failure, never a list of cases "not reached")
         if ($index && $index > count($Suite->tests)) {
            throw new LogicException("Test case index {$index} does not exist in the suite: {$suite_dir}");
         }

         $this->Suite = $Suite;

         // ? A suite autoboot may re-enable exit-on-failure — a sweeping run
         //   overrides it back, whichever view is being rendered
         if ($this->sweeping) {
            Suite::$exitOnFailure = false;
         }

         $Meter = null;
         $Heatmap = null;
         if ($this->view === 'heatmap') {

            // ! Card pieces — the Meter gauges CASES (their count is known
            //   upfront, so progress is deterministic); the Heatmap cells are the
            //   ASSERTIONS discovered as each case runs. The card paints lazily on
            //   the first record, so closure/E2E suites that fork (and never run
            //   a case in this process) never paint an empty card.
            $totalCases = count($Suite->tests);
            $Meter = new Meter(CLI->Terminal->Output);
            $Meter->Gradient = new Gradient(['#98c379']);
            $Heatmap = new Heatmap(CLI->Terminal->Output);

            $this->rows = 0;
            $this->painted = 0.0;
            $this->owner = $runner;

            // ! Per-case observer — self-test cases build probe Suites of their
            //   own; only records owned by this Suite feed this card
            $passed = 0;
            Suite::$Observer = function (Suite $Notified) use ($Suite, $Meter, $Heatmap, $title, $totalCases, &$passed): void {
               if ($Notified !== $Suite) {
                  return;
               }
               $records = $Notified->records;
               // ! No record yet looks up '' — the key PHP read for null before 8.5
               $record = $records[array_key_last($records) ?? ''] ?? null;
               if ($record === null) {
                  return;
               }

               $cells = $this->map([$record]);
               foreach ($cells as $cell) {
                  if ($cell === 'passed') {
                     $passed++;
                  }
               }

               $Heatmap->feed(...$cells); // not started — appends silently
               $this->fill($Meter, $Heatmap, $Suite, $totalCases, $passed);

               // ? Live repaint — interactive terminals, owner process only
               if (BOOTGLY_TTY === false || getmypid() !== $this->owner) {
                  return;
               }
               // ? Throttle
               if (microtime(true) - $this->painted < 0.1) {
                  return;
               }

               $this->repaint($this->compose($Meter, $Heatmap, $title));
            };
         }

         // ?!
         // * Config
         if ($index) {
            $Suite->target = $index;
         }

         // ! JIT isolation (TSUITE-16) — when a `JIT: false` Suite meets an active
         //   JIT, run it in a fresh child PHP process started with `-d opcache.jit=0`
         //   so neither its `autoBoot` closure, its cases, nor classes compiled
         //   by earlier suites execute JIT code.
         if (
            $Suite->JIT === false
            && $this->isolated === false
            && $this->probe()
            && function_exists('proc_open')
         ) {
            $Suite = $this->isolate(
               Suite: $Suite,
               suiteDir: $suite_dir,
               index: $index,
               suite: $suite,
               title: $title,
               assertionsBefore: $assertionsBefore,
               Meter: $Meter,
               Heatmap: $Heatmap,
               segments: $segments,
               quiet: $quiet,
               Output: $output
            );
            $returned = true;

            return $Suite;
         }

         // ! JIT fallback — when `proc_open` is unavailable or the JIT is already
         //   off/disabled at startup (`@`: a JIT disabled at startup cannot change
         //   at runtime — the call warns and returns false)
         $JIT = $Suite->JIT ? false : @ini_set('opcache.jit', '0');

         $autoBoot = $Suite->autoBoot ?? false;
         if ($autoBoot instanceof Closure) {
            try {
               $autoBoot($Suite);

               // ? A Suite that expects cases but whose autoBoot ran none of them
               //   — a harness that never connected, a command chain that broke
               //   off — is a failure, never a green suite with nothing in it
               if ($Suite->vacant && getmypid() === $runner) {
                  $Suite->case = 0;
                  $Suite->abort(new RuntimeException(
                     "The autoBoot of \"{$Suite->name}\" returned without running or recording any of its cases."
                  ));
               }
            }
            finally {
               // ? An autoBoot that muted the Display (a live E2E boot) ran its
               //   cases unseen: name each failure where the list shows it —
               //   a failed case or a vacant run, whether it returned or threw,
               //   never from a forked worker
               if (getmypid() === $runner) {
                  $this->replay($Suite, $segments, $quiet, $output);
               }
            }
            // ? An escaped forked worker terminates in the outer finally before
            //   any card plot or return to Suites::iterate()
            if ($runner > 0 && getmypid() !== $runner) {
               return $Suite;
            }
            // ? Closure suites run their own lifecycle (E2E boots often fork
            //   server workers, but run their client cases in this process).
            //   Chart the suite when it produced records here; returning the
            //   Suite lets the aggregate iterator count its case failures in
            //   every view — no exit-on-failure fires under a sweeping run.
            if ($Meter !== null && $Heatmap !== null) { // @phpstan-ignore notIdentical.alwaysTrue (assigned together)
               if ($Suite->records !== []) {
                  $this->plot($Suite, $Meter, $Heatmap, $title);
               }
               else {
                  $this->failures += $Suite->failed;
               }
            }

            $returned = true;

            return $Suite;
         }
         else if ($autoBoot) {
            $Suite->autoboot($autoBoot);

            if ($Suite->autoInstance) {
               $Suite->autoinstance($Suite->autoInstance);
            }
            // ? An escaped forked worker terminates in the outer finally before
            //   summarize(), plot(), or returning to Suites::iterate()
            if ($runner > 0 && getmypid() !== $runner) {
               return $Suite;
            }
            if ($Suite->autoSummarize) {
               $Suite->summarize();
            }

            if ($Meter !== null && $Heatmap !== null) { // @phpstan-ignore notIdentical.alwaysTrue (assigned together)
               $this->plot($Suite, $Meter, $Heatmap, $title);
            }

            $returned = true;

            return $Suite;
         }
      }
      finally {
         // ? A forked worker that escaped its closure autoBoot must never unwind
         //   into record() or Suites::iterate() nor run parent destructors
         $current = getmypid();
         if ($runner > 0 && $current !== false && $current !== $runner) {
            if (function_exists('posix_kill')) {
               @posix_kill($current, defined('SIGKILL') ? (int) constant('SIGKILL') : 9);
            }

            exit(1);
         }

         Display::$segments = $segments;
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Suite::$output = $output;
         Suite::$Observer = $Observer;
         Suite::$Tracer = $Tracer;
         if ($suite !== null) {
            Suites::$count = $previousCount;
         }
         // @ Suite output — the suite's one line, under the Display and output
         //   level restored above, never from a forked worker
         if ($returned && $this->Suite instanceof Suite) {
            $this->retries ??= $this->Suite->retries;
            $this->tally($this->Suite, $this->suite, $title);
         }
         if ($JIT !== false) {
            @ini_set('opcache.jit', $JIT);
         }

         // ? A live card interrupted mid-paint (exception) must restore the cursor
         if ($this->painted > 0.0 && getmypid() === $this->owner) {
            CLI->Terminal->Output->Cursor->show();
            $this->rows = 0;
            $this->painted = 0.0;
         }

         if ($asyncSignals !== null) {
            // ! A suite (e.g. a live-server E2E boot) may install handlers for
            //   SIGTERM, SIGCHLD, SIGALRM, etc., enable async dispatch, arm an
            //   alarm, or block signals. Restore the caller's dispositions,
            //   signal mask, and async mode so later suites — and any helper
            //   processes they fork — cannot inherit stale server handlers
            //   (which would otherwise ignore SIGTERM and hang waitpid()).
            //   SIGPIPE retains the runner's process-wide policy.
            pcntl_async_signals(false);
            if (function_exists('pcntl_alarm')) {
               pcntl_alarm(0);
            }
            foreach ($signalHandlers as $signal => $Handler) {
               pcntl_signal($signal, $Handler);
            }
            if ($signalHandlers !== [] && function_exists('pcntl_sigprocmask')) {
               pcntl_sigprocmask(SIG_UNBLOCK, array_keys($signalHandlers));
            }
            pcntl_async_signals($asyncSignals);
         }
         if (
            is_string($processTitle)
            && $processTitle !== ''
            && function_exists('cli_get_process_title')
            && function_exists('cli_set_process_title')
            && cli_get_process_title() !== ''
            && cli_get_process_title() !== $processTitle
         ) {
            @cli_set_process_title($processTitle);
         }
      }

      $Output = CLI->Terminal->Output;
      $Alert = new Alert($Output);
      $Alert->Type::Failure->set();
      $Alert->message = 'AutoBoot test not configured!';
      $Alert->render();

      $suite ??= 0;
      throw new LogicException("Test suite index {$suite} was not loaded or does not exist: {$suite_dir}");
   }

   /**
    * Record a Throwable that escaped a suite as a failed case.
    *
    * A loaded suite blames the case that was running and settles the rest; a
    * suite that never loaded is reported as a suite-level failure. Either way
    * the report names the cause instead of a bare failed suite.
    *
    * @param Throwable $Throwable
    * @param string $suite_dir
    *
    * @return void
    */
   private function record (Throwable $Throwable, string $suite_dir): void
   {
      // ? Forked workers never record suite-level outcomes
      if ($this->owner > 0 && getmypid() !== $this->owner) {
         return;
      }

      $title = $this->title !== '' ? $this->title : $suite_dir;

      // ? The suite loaded — it accounts for its own cases
      if ($this->Suite instanceof Suite) {
         $previousCount = Suites::$count;
         if ($this->suite > 0) {
            Suites::$count = $this->suite;
         }
         try {
            $this->Suite->abort($Throwable);
            $this->tally($this->Suite, $this->suite, $title);
         }
         finally {
            Suites::$count = $previousCount;
         }

         return;
      }

      // @ The suite never loaded
      $origin = $Throwable::class;
      Results::record(
         suite: $suite_dir,
         case: 0,
         file: '',
         status: 'failed',
         message: "{$origin}: {$Throwable->getMessage()} in {$Throwable->getFile()}:{$Throwable->getLine()}"
      );
      $this->tally(null, $this->suite, $title);
   }
   /**
    * Replay the failures and captured debug output of a muted-Display closure
    * `autoBoot` suite once the caller's Display is restored.
    *
    * @param Suite $Suite
    * @param int $segments Caller Display mask saved before the suite ran.
    * @param bool $quiet Saved `Suite::$quiet` before the suite ran.
    * @param Outputs $Output Saved `Suite::$output` before the suite ran.
    *
    * @return void
    */
   private function replay (Suite $Suite, int $segments, bool $quiet, Outputs $Output): void
   {
      if (
         $Suite->failed <= 0
         || Display::$segments !== Display::NONE || $segments === Display::NONE
         || Results::$enabled || $quiet
      ) {
         return;
      }

      Display::$segments = $segments;
      Suite::$quiet = false;
      Suite::$output = $Output;
      // @ Frame muted failures once across all list output levels
      $Suite->separate(header: $Suite->name);

      $debugs = [];
      foreach ($Suite->records as $record) {
         if ($record['status'] === 'failed') {
            $debugs[] = $record['debug'] ?? '';
         }
      }
      // @@
      foreach ($Suite->failures as $failureIndex => $failure) {
         // ! Case text is not this program's: plain, never markup
         $failure = $this->clean($failure);
         $Suite->Logger->log(debug: "\033[0;30;41m FAIL \033[0m {$failure}" . PHP_EOL);
         $debug = $debugs[$failureIndex] ?? '';
         if ($debug !== '') {
            $Suite->Logger->log(debug: rtrim($this->clean($debug, breaks: true), "\n") . PHP_EOL);
         }
      }
   }
   /**
    * Tally a Suite in one line — the list view at `Outputs::Suite`.
    *
    * Status, index, title, case counts and duration (or `1 failed` when the
    * suite never loaded); the failed cases were already printed, framed by the
    * suite header.
    *
    * @param null|Suite $Suite `null` when the suite bootstrap failed before returning a `Suite`.
    * @param int $suite The suite index in the run.
    * @param string $title The suite's tests directory path.
    *
    * @return void
    */
   private function tally (null|Suite $Suite, int $suite, string $title): void
   {
      // ? Once per suite, only in the list view at Suite output, never for agents
      if ($this->tallied || Results::$enabled || Suite::$quiet || Suite::$output !== Outputs::Suite) {
         return;
      }
      $this->tallied = true;

      // ? Aligned on the longest registered suite path (`/tests` appended only when absent)
      $width = 0;
      foreach ($this->Suites->directories ?? [] as $directory) {
         $trimmed = rtrim(str_replace('\\', '/', $directory), '/');
         $hasTests = $trimmed === 'tests'
            || str_contains($trimmed, '/tests/')
            || str_ends_with($trimmed, '/tests')
            || str_starts_with($trimmed, 'tests/');
         $width = max($width, strlen($trimmed) + ($hasTests ? 0 : 6));
      }
      // ! A path is printed as text — controls escaped, bidi stripped, markup defused
      $clean = $this->clean($title);
      $title = str_pad($clean, max($width, strlen($clean)));

      if ($Suite === null) {
         $Logger = $this->Suites->Logger ?? new Logger(channel: Suite::class);
         $Logger->log(debug:
            "\033[91m✘\033[0m \033[36m({$suite})\033[0m {$title}  \033[91m1 failed\033[0m" . PHP_EOL
         );

         return;
      }

      // !
      $unreached = 0;
      foreach ($Suite->records as $record) {
         if ($record['status'] === 'skipped' && $record['message'] === Suite::UNREACHED) {
            $unreached++;
         }
      }
      // ? A Suite that never summarized has no finish time of its own
      $finished = isSet($Suite->finished) ? $Suite->finished : microtime(true);
      $duration = Benchmark::format($Suite->started, $finished);

      // @
      $icon = match (true) {
         $Suite->failed > 0 => "\033[91m✘\033[0m",
         $Suite->passed === 0 && $Suite->skipped > 0 => "\033[33m─\033[0m",
         default => "\033[92m✓\033[0m",
      };
      $counts = [];
      if ($Suite->failed > 0) {
         $counts[] = "\033[91m{$Suite->failed} failed\033[0m";
      }
      if ($Suite->skipped > 0) {
         $note = $unreached > 0 ? " ({$unreached} not reached)" : '';
         $counts[] = "\033[33m{$Suite->skipped} skipped{$note}\033[0m";
      }
      $counts[] = "\033[92m{$Suite->passed} passed\033[0m";
      $counts = implode(', ', $counts);

      $Suite->Logger->log(debug:
         "{$icon} \033[36m({$suite})\033[0m {$title}  {$counts} \033[95m+{$duration}s\033[0m" . PHP_EOL
      );
   }
   /**
    * Map Suite records into heatmap cells — one per assertion, in execution order.
    *
    * @param array<int,array{case:int,file:string,status:string,results:array<int,bool|null>,description:null|string,message:null|string,debug:null|string,elapsed:null|string,thrown?:true}> $records
    *
    * @return array<int,string>
    */
   private function map (array $records): array
   {
      $cells = [];
      foreach ($records as $record) {
         // ? A skipped case contributes a single skipped cell
         if ($record['status'] === 'skipped') {
            $cells[] = 'skipped';

            continue;
         }

         foreach ($record['results'] as $result) {
            $cells[] = match ($result) {
               true => 'passed',
               false => 'failed',
               default => 'skipped',
            };
         }
      }

      // :
      return $cells;
   }

   /**
    * Plot a Suite as a heatmap dashboard card, listing its failures below.
    */
   private function plot (Suite $Suite, Meter $Meter, Heatmap $Heatmap, string $title): void
   {
      $this->failures += $Suite->failed;

      $Output = CLI->Terminal->Output;

      // ! Cells — one per assertion, in execution order (the authoritative
      //   final state: throttled live feeds may lag)
      $cells = $this->map($Suite->records);
      $passed = 0;
      foreach ($cells as $cell) {
         if ($cell === 'passed') {
            $passed++;
         }
      }
      $Heatmap->cells = $cells;
      $this->fill($Meter, $Heatmap, $Suite, count($Suite->tests), $passed);

      // ! Captions — match the list view colors
      $duration = Benchmark::format($Suite->started, $Suite->finished);
      $dim = self::wrap(self::_DIM_STYLE);
      $reset = self::_RESET_FORMAT;
      $unreached = 0;
      foreach ($Suite->records as $record) {
         if ($record['status'] === 'skipped' && $record['message'] === Suite::UNREACHED) {
            $unreached++;
         }
      }
      $left = self::wrap(self::_BLACK_BRIGHT_FOREGROUND)
         . ($unreached > 0 ? "Not reached: {$unreached} test cases" : 'Ran all test cases')
         . $reset;
      $right = self::wrap(self::_WHITE_FOREGROUND) . "Total Duration:{$reset} "
         . self::wrap(self::_MAGENTA_BRIGHT_FOREGROUND) . "{$duration}s{$reset}";

      // @ Final frame — replaces the live frame when one was painted
      $frame = $this->compose($Meter, $Heatmap, $title, $left, $right);
      $live = $this->painted > 0.0 && getmypid() === $this->owner;
      if ($live && $this->rows > 0) {
         $Output->Cursor->up($this->rows, column: 1);
         $Output->Text->clear(lines: $this->rows);
      }
      $Output->write($frame);
      if ($live) {
         $Output->Cursor->show();
      }
      $this->rows = 0;
      $this->painted = 0.0;

      // @ Failures — raw SGR: assertion messages may contain markup-like text
      $red = self::wrap(self::_RED_FOREGROUND);
      foreach ($Suite->records as $record) {
         if ($record['status'] !== 'failed') {
            continue;
         }

         $description = $record['description'] ?? ('Assertion #' . count($record['results']));
         $elapsed = $record['elapsed'] !== null ? " {$dim}(+{$record['elapsed']}s){$reset}" : '';
         $Output->write(" {$red}✘{$reset} {$record['file']} — {$description}{$elapsed}\n");

         $message = (string) $record['message'];
         if ($message !== '') {
            $Output->write("   {$dim}↪ {$message}{$reset}\n");
         }

         // ? Captured debug (dump output) — quiet runs swallow it mid-suite,
         //   so it surfaces here or CI logs lose the failure evidence
         $debug = (string) ($record['debug'] ?? '');
         if ($debug !== '') {
            $Output->write(rtrim($debug, "\n") . "\n");
         }
      }

      $Output->write("\n");
   }

   /**
    * Fill the card labels from the suite state — the Meter gauges cases, the
    * Heatmap tallies assertions.
    */
   private function fill (Meter $Meter, Heatmap $Heatmap, Suite $Suite, int $totalCases, int $passed): void
   {
      $cases = count($Suite->records);
      $assertions = count($Heatmap->cells);

      $heading = self::wrap(self::_WHITE_BRIGHT_FOREGROUND);
      $bold = self::wrap(self::_BOLD_STYLE, self::_WHITE_BRIGHT_FOREGROUND);
      $dim = self::wrap(self::_DIM_STYLE);
      $reset = self::_RESET_FORMAT;

      $Meter->value = $totalCases > 0 ? $cases * 100 / $totalCases : 100.0;
      $Meter->heading = "{$heading}Cases{$reset}";
      $Meter->summary = "@:error:{$Suite->failed} failed@;, @:notice:{$Suite->skipped} skipped@;, @:success:{$Suite->passed} passed@;";
      $Meter->caption = "{$dim}{$cases} / {$totalCases} cases{$reset}";
      $Meter->note = $bold . ((int) round($Meter->value)) . "%{$reset}";

      $Heatmap->heading = "{$heading}Assertions{$reset}";
      $Heatmap->caption = "{$dim}{$passed} / {$assertions} assertions{$reset}";
   }

   /**
    * Compose the suite dashboard card — a Fieldset boxing the Meter (cases)
    * and the Heatmap (assertions), with optional captions below.
    */
   private function compose (Meter $Meter, Heatmap $Heatmap, string $title, string $left = '', string $right = ''): string
   {
      $width = min(isSet(Terminal::$width) === true ? Terminal::$width : 80, 100);
      $width = max($width, 20);
      $inner = $width - 4;

      $Meter->width = $inner;
      $Heatmap->width = $inner;

      $bold = self::wrap(self::_BOLD_STYLE, self::_WHITE_BRIGHT_FOREGROUND);
      $reset = self::_RESET_FORMAT;

      $meter = $Meter->render(Meter::RETURN_OUTPUT);
      $meter = rtrim(is_string($meter) ? $meter : '', "\n");
      $grid = rtrim((string) $Heatmap->render(Heatmap::RETURN_OUTPUT), "\n");

      $Fieldset = new Fieldset(CLI->Terminal->Output);
      $Fieldset->width = $inner;
      $Fieldset->borders = [
         'top'          => '─',
         'top-left'     => '╭',
         'top-right'    => '╮',

         'mid'          => '─',
         'left'         => '│',
         'right'        => '│',

         'bottom'       => '─',
         'bottom-left'  => '╰',
         'bottom-right' => '╯',
      ];
      $Fieldset->content = "{$bold}{$title}{$reset}\n\n{$meter}\n\n{$grid}";
      $frame = (string) $Fieldset->render(Fieldset::RETURN_OUTPUT);

      // # Captions — plain text below the box, aligned to the box content
      //   columns: 2-space left margin (matching "│ "), no trailing pad
      if ($left !== '' || $right !== '') {
         $gap = max(1, $inner - $this->measure($left) - $this->measure($right));
         $frame .= "  {$left}" . str_repeat(' ', $gap) . "{$right}\n";
      }

      // :
      return $frame;
   }

   /**
    * Repaint the live card over its previous frame (the card grows as cells arrive).
    */
   private function repaint (string $frame): void
   {
      $Output = CLI->Terminal->Output;

      // ! The first live frame hides the cursor
      if ($this->painted === 0.0) {
         $Output->Cursor->hide();
      }
      $this->painted = microtime(true);

      // ? Clear the previous frame
      if ($this->rows > 0) {
         $Output->Cursor->up($this->rows, column: 1);
         $Output->Text->clear(lines: $this->rows);
      }

      $this->rows = substr_count($frame, "\n");

      $Output->write($frame);
   }

   /**
    * Measure the visible columns of a caption (escapes occupy none).
    */
   private function measure (string $caption): int
   {
      // :
      return mb_strlen((string) preg_replace(__String::ANSI_ESCAPE_SEQUENCE_REGEX, '', $caption));
   }

   private function locate (string $scope): null|string
   {
      $subject = ltrim($scope, '/') . '.php';

      $working = BOOTGLY_WORKING_DIR . $subject;
      if (is_file($working)) {
         $resolved = realpath($working);
         return $resolved !== false ? $resolved : $working;
      }

      $root = BOOTGLY_ROOT_DIR . $subject;
      if (is_file($root)) {
         $resolved = realpath($root);
         return $resolved !== false ? $resolved : $root;
      }

      return null;
   }

   // # Benchmark
   /**
    * Measure microbenchmark cases — the ns/op mode of `test benchmark`.
    *
    * A case file returns a `Microbenchmark`; this drives it. Storing results always goes
    * through the multi-process sweep, because one process cannot be trusted:
    * PHP's tracing JIT does not make the same compilation decisions on every
    * run, so a case can be consistently fast in one process and consistently
    * slow in the next.
    *
    * Usage:
    *   bootgly test benchmark micro <case|dir> [--processes=5] [--<input>=<value>]
    *   bootgly test benchmark micro <case> --once     (one process; used by the sweep)
    *
    * @param array<int,string> $arguments
    * @param array<string,mixed> $options
    */
   public function gauge (array $arguments, array $options): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Help
      if ( isSet($options['help']) || isSet($options['h']) ) {
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#Cyan: test benchmark micro @;';
         $Fieldset->content = 'Measure microbenchmark cases (ns/op).@.;'
            . 'Each case file returns a Microbenchmark and is named @#Cyan:<name>.Microbenchmark.php@;.@.;@.;'
            . '@#Cyan:bootgly test benchmark micro <dir>@;   every case in the folder@.;'
            . '@#Cyan:bootgly test benchmark micro <case>@;  one case file@.;@.;'
            . '@#Cyan:--processes=N@;      fresh processes per case (default 5; more = more confidence)@.;'
            . '@#Cyan:--render@;           rebuild results/RESULTS.md from stored runs, measuring nothing@.;'
            . '@#Cyan:--once@;             single process (iterating only — never for stored numbers)@.;'
            . '@#Cyan:--<input>=<value>@;  override an input the case declares, e.g. --sizes=8,1000';
         $Fieldset->render();

         return true;
      }

      // ? A target is required — there is no sensible "measure everything"
      $target = $arguments[0] ?? '';
      if ($target === '') {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = 'Usage: bootgly test benchmark micro <case|dir> [--processes=N]';
         $Alert->render();

         return false;
      }

      // ! Resolve the case files — a directory measures every case in it
      $target = str_starts_with($target, '/') ? $target : BOOTGLY_WORKING_DIR . $target;

      $files = is_dir($target)
         ? (glob(rtrim($target, '/') . '/*.Microbenchmark.php') ?: [])
         : [$target];

      if ($files === [] || ($files === [$target] && is_file($target) === false)) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "No microbenchmark case found at: {$target}";
         $Alert->render();

         return false;
      }

      sort($files);

      // ! Declared inputs are overridden by any option the case declares
      $reserved = ['once' => true, 'processes' => true, 'format' => true];
      $overrides = [];
      foreach ($options as $name => $value) {
         if ( isSet($reserved[$name]) === false ) {
            $overrides[$name] = is_scalar($value) ? (string) $value : '';
         }
      }

      $once = isSet($options['once']);
      $processes = max(1, (int) (is_scalar($options['processes'] ?? null) ? $options['processes'] : 5));

      // ? Re-render only — rebuild RESULTS.md from stored runs, measuring nothing
      if ( isSet($options['render']) ) {
         $directory = (is_dir($target) ? rtrim($target, '/') : dirname($target)) . '/results';

         file_put_contents("{$directory}/RESULTS.md", Microbenchmark\Results::render($directory));

         echo 'rendered -> ', str_replace(BOOTGLY_WORKING_DIR, '', $directory), '/RESULTS.md', PHP_EOL;

         return true;
      }

      // @@
      foreach ($files as $file) {
         $directory = dirname($file) . '/results';

         if ($once) {
            // ! Only a sweep child stores. A `--once` the user typed is for
            //   iterating on a case, and letting it persist would replace a
            //   committed multi-process result with a single-process one —
            //   silently, since the file name is the same.
            Microbenchmark::sample(
               $file,
               Environment::get('BOOTGLY_MICROBENCHMARK_SWEEP') ? $directory : '',
               $overrides
            );

            continue;
         }

         echo PHP_EOL, "=== ", basename($file, '.Microbenchmark.php'), " — {$processes} processes ===", PHP_EOL;

         $Merged = Microbenchmark::sweep($file, $directory, $processes, $overrides);

         // ? Every process failed
         if ($Merged === null) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = 'No usable process — nothing stored.';
            $Alert->render();

            return false;
         }

         // @ Show the merged outcome — the child processes' own tables were
         //   captured, so without this a sweep would print nothing
         foreach ($Merged['sections'] as $Section) {
            Microbenchmark::show($Section);
         }

         foreach ($Merged['sections'] as $Section) {
            if ($Section['stable'] === false) {
               printf(
                  '  UNSTABLE across processes (%.2fx) in "%s" — treat its ratios as indicative only.%s',
                  $Section['cross_process_spread'] ?? $Section['worst_spread'],
                  $Section['section'],
                  PHP_EOL
               );
            }
         }

         file_put_contents("{$directory}/RESULTS.md", Microbenchmark\Results::render($directory));

         echo '  stored -> ', str_replace(BOOTGLY_WORKING_DIR, '', $directory), PHP_EOL;
      }

      // :
      return true;
   }

   /**
    * Run a benchmark case.
    *
    * Usage: bootgly test benchmark <CASE> [--opponents=name1,name2] [--loads=set:selector]
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function benchmark (array $arguments, array $options): bool
   {
      // ? Subcommand: micro — the ns/op counterpart of the server benchmark
      if (($arguments[0] ?? null) === 'micro') {
         return $this->gauge(array_slice($arguments, 1), $options);
      }

      $machine = strtolower((string) ($options['format'] ?? 'text')) === 'json';
      $supervised = $machine
         && getenv('BENCHMARK_JSON_INNER') === '1'
         && $this->authorize();
      if ($supervised) {
         $expectedRuntime = getenv('BENCHMARK_RUNTIME_FINGERPRINT');
         $runtimeMatches = is_string($expectedRuntime)
            && $expectedRuntime !== ''
            && hash_equals($expectedRuntime, Runtime::fingerprint());

         // The run identity remains available to descendants for artifact
         // scoping; the one-use authorization material does not.
         putenv('BENCHMARK_JSON_INNER');
         putenv('BENCHMARK_JSON_TOKEN');
         putenv('BENCHMARK_RUNTIME_FINGERPRINT');

         if ($runtimeMatches === false) {
            fwrite(STDERR, "Supervised benchmark PHP runtime differs from its parent; measurement refused.\n");
            return false;
         }
      }

      // # Machine-mode supervisor. The outer process is intentionally small:
      //   it re-executes this exact CLI invocation and owns the only write to
      //   the caller's STDOUT. Every byte produced by the benchmark process or
      //   one of its inherited children is redirected into run-local logs.
      if (
         $machine
         && $supervised === false
      ) {
         return $this->supervise($arguments, $options);
      }

      $Output = CLI->Terminal->Output;
      $Alert = new Alert($Output);

      // ! Case name
      $caseName = $arguments[0] ?? null;
      // ! Help function
      $help = function (null|string $caseName = null) use ($options) {
         // @ List available cases
         $benchDirs = [
            BOOTGLY_WORKING_DIR . 'benchmarks/',
            BOOTGLY_WORKING_DIR . '../bootgly_benchmarks/',
         ];
         $cases = [];
         $caseDir = null;
         foreach ($benchDirs as $dir) {
            if (is_dir($dir)) {
               foreach (scandir($dir) as $entry) {
                  if ($entry === '.' || $entry === '..')
                     continue;
                  if (is_dir("$dir$entry") && is_file("$dir$entry/" . BOOTSTRAP_FILENAME)) {
                     $cases[] = $entry;
                     if ($entry === $caseName) {
                        $caseDir = "$dir$entry";
                     }
                  }
               }
               break;
            }
         }
         $cases = array_unique($cases);
         sort($cases);

         $BOLD = self::wrap(self::_BOLD_STYLE);
         $WHITE = self::wrap(self::_WHITE_BOLD);
         $CYAN = self::wrap(self::_CYAN_FOREGROUND);
         $GREEN = self::wrap(self::_GREEN_FOREGROUND);
         $MAGENTA = self::wrap(self::_MAGENTA_FOREGROUND);
         $RESET = self::_RESET_FORMAT;

         echo "\n";
         if ($caseName !== null) {
            echo "{$BOLD}{$WHITE}  Bootgly Benchmarks — {$caseName}{$RESET}\n";
         } else {
            echo "{$BOLD}{$WHITE}  Bootgly Benchmarks{$RESET}\n";
         }
         echo "\n";
         echo "  {$BOLD}Usage:{$RESET}\n";
         if ($caseName !== null) {
            echo "    bootgly test benchmark {$MAGENTA}{$caseName} --opponents{$RESET}=bootgly {$MAGENTA}--loads{$RESET}=<set>:*\n";
         } else {
            echo "    bootgly test benchmark {$MAGENTA}<CASE> --opponents{$RESET}=bootgly {$MAGENTA}--loads{$RESET}=<set>:*\n";
         }
         echo "\n";

         // @ Available cases (only in generic help)
         if ($caseName === null) {
            echo "  {$BOLD}Available cases:{$RESET}\n";
            foreach ($cases as $case) {
               echo "    {$MAGENTA}{$case}{$RESET}\n";
            }
            echo "\n";
         }

         // @ Global options (common to every case) — required first, then optional
         echo "  {$BOLD}Global options:{$RESET}\n";
         echo "    {$MAGENTA}--opponents{$RESET}=LIST  Comma-separated opponent names ({$MAGENTA}*{$RESET} required)\n";
         echo "    {$MAGENTA}--loads{$RESET}=SET:SELECTOR  Load set + 1-based selector: N | A..B | A..B:S | N,N | *, e.g. techempower:3..7\n";
         echo "    {$CYAN}--runner{$RESET}=TYPE     Runner (default: case-dependent)\n";
         echo "    {$CYAN}--output{$RESET}=STYLE    Output style: full | compact (default: auto — compact when sweeping)\n";
         echo "    {$CYAN}--format{$RESET}=FORMAT   Results serialization: text | json (default: text)\n";
         echo "                      json: prints only the JSON document (human output suppressed)\n";
         echo "    {$CYAN}--results{$RESET}=LEVEL   Generated artifacts: marks | report | charts (default: marks)\n";
         echo "\n";

         // @ Case-local options + Runner options (only in contextual help)
         if ($caseName !== null && $caseDir !== null) {
            // # Case-local options from the options.php schema
            try {
               $caseOptions = Options::load("$caseDir/options.php")->render();

               if ($caseOptions !== []) {
                  echo "  {$BOLD}Case options - {$caseName}:{$RESET}\n";
                  foreach ($caseOptions as $flag => $desc) {
                     echo "    {$CYAN}{$flag}{$RESET}  {$desc}\n";
                  }
                  echo "\n";
               }
            }
            catch (Throwable $Throwable) {
               $DIM = self::wrap(self::_DIM_STYLE);
               echo "  {$DIM}Invalid {$caseName} options schema: {$Throwable->getMessage()}{$RESET}\n\n";
            }

            // # Runner options (load autoboot.php to get Runner instance)
            $casePath = "$caseDir/" . BOOTSTRAP_FILENAME;
            // ? Help only needs the runner selector; malformed run selectors
            //   must not prevent the usage reference from being rendered.
            $Configs = Configs::parse(array_intersect_key($options, ['runner' => true]));
            if ($Configs->runner !== null) {
               putenv('BENCHMARK_RUNNER=' . $Configs->runner);
            }
            // ? Help only needs the Runner's options() — signal the case to skip
            //   its mandatory load-set validation (which would otherwise exit).
            putenv('BENCHMARK_HELP=1');
            $Runner = include $casePath;
            putenv('BENCHMARK_HELP');
            if ($Runner instanceof Runner) {
               $runnerOptions = $Runner->options();
               if ($runnerOptions !== []) {
                  $runnerName = $Runner->name ?: 'unknown';
                  echo "  {$BOLD}Runner options - {$runnerName}:{$RESET}\n";
                  foreach ($runnerOptions as $flag => $desc) {
                     echo "    {$CYAN}{$flag}{$RESET}  {$desc}\n";
                  }
                  echo "\n";
               }
            }
         }

         echo "  {$GREEN}--help{$RESET}, {$GREEN}-h{$RESET}          Show help\n";
         echo "\n";

         return false;
      };

      // ? Validate case name
      if ($caseName === null) {
         return $help();
      }

      // ? Help requested with case name
      if (isset($options['help']) || isset($options['h'])) {
         return $help($caseName);
      }

      // @ Resolve autoboot.php path
      $casePath = BOOTGLY_WORKING_DIR . 'benchmarks/' . $caseName . '/' . BOOTSTRAP_FILENAME;
      // ? Fallback: check parent directory (bootgly_benchmarks/ sibling repo)
      if (!is_file($casePath)) {
         $parentPath = BOOTGLY_WORKING_DIR . '../bootgly_benchmarks/' . $caseName . '/' . BOOTSTRAP_FILENAME;
         if (is_file($parentPath)) {
            $casePath = $parentPath;
         }
      }
      if ( !is_file($casePath) ) {
         $Alert->Type::Failure->set();
         $Alert->message = "Benchmark case not found: {$casePath}";
         $Alert->render();
         return false;
      }

      // # Capture source state before loading or running the benchmark case.
      //   Git-backed local checkouts are inspected directly; packaged sources
      //   can supply the documented BOOTGLY_* provenance environment fallbacks.
      $frameworkPath = BOOTGLY_ROOT_DIR;
      $benchmarksPath = dirname($casePath);
      $provenance = [
         'framework-version' => BOOTGLY_VERSION,
         ...Provenance::collect($frameworkPath, $benchmarksPath),
      ];
      if (Provenance::validate($provenance) === false) {
         $Alert->Type::Failure->set();
         $Alert->message = 'Benchmark source provenance is incomplete or inconsistent; '
            . 'use attributable Git checkouts or complete validated BOOTGLY_* fallbacks.';
         $Alert->render();
         return false;
      }

      // @ Parse options
      try {
         $Configs = Configs::parse($options);
      }
      catch (Throwable $Throwable) {
         $Alert->Type::Failure->set();
         $Alert->message = $Throwable->getMessage() . '@.;';
         $Alert->render();
         return false;
      }

      // ? --vary was replaced by sweep values on the case options themselves
      if (isset($options['vary'])) {
         $Alert->Type::Failure->set();
         $Alert->message = "--vary was removed — pass sweep values directly, e.g. --server-workers=1..24:4.";
         $Alert->render();
         return false;
      }
      // ? Global output/format/results enums
      if ($Configs->output !== null && in_array($Configs->output, ['full', 'compact'], true) === false) {
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid --output '{$Configs->output}'. Use: full | compact.";
         $Alert->render();
         return false;
      }
      if (in_array($Configs->format, ['text', 'json'], true) === false) {
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid --format '{$Configs->format}'. Use: text | json.";
         $Alert->render();
         return false;
      }
      if (in_array($Configs->results, ['marks', 'report', 'charts'], true) === false) {
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid --results '{$Configs->results}'. Use: marks | report | charts.";
         $Alert->render();
         return false;
      }

      // # One exclusive workspace owns every artifact from this invocation.
      //   A JSON supervisor passes its already-claimed identity to the inner
      //   process; text mode claims the same structure directly.
      try {
         if ($supervised) {
            $runID = getenv('BENCHMARK_RUN_ID');
            $runDirectory = getenv('BENCHMARK_RUN_DIR');
            if (
               $runID === false || $runID === ''
               || $runDirectory === false || $runDirectory === ''
            ) {
               throw new RuntimeException('Incomplete supervised benchmark run workspace environment.');
            }

            $Artifacts = Artifacts::open($runID, $runDirectory);
         }
         else {
            $Artifacts = Artifacts::create($caseName);
         }
      }
      catch (Throwable $Throwable) {
         $Alert->Type::Failure->set();
         $Alert->message = $Throwable->getMessage();
         $Alert->render();
         return false;
      }

      $Manifest = $supervised
         ? null
         : new Manifest(
            $Artifacts,
            $caseName,
            self::normalize($_SERVER['argv'] ?? []),
            getcwd() ?: BOOTGLY_WORKING_DIR,
         );
      $Manifest?->select([
         'case' => $caseName,
         'runner' => $Configs->runner,
         'format' => $Configs->format,
         'results' => $Configs->results,
         'load_set' => $Configs->loadSet,
         'loads' => $Configs->loads,
         'opponents' => $Configs->opponents,
         'round_options' => [],
         'config' => $provenance,
      ]);
      $manifestExit = 1;
      $manifestFinished = false;
      $footerRendered = false;

      // ! The command is normally one process per invocation, but tests and
      //   embedding callers may reuse it. Restore every harness-owned variable
      //   even when a runner throws or an early validation return is taken.
      $benchmarkEnvironment = [];
      foreach ([
         'BENCHMARK_RUN_ID',
         'BENCHMARK_RUN_DIR',
         'BENCHMARK_ROUND',
         'BENCHMARK_PROFILE_SCOPE',
         'BENCHMARK_RESULT_FILE',
         'BENCHMARK_LOAD_SET',
         'BENCHMARK_FORMAT',
         'BENCHMARK_RUNNER',
         'BOOTGLY_WORKERS',
         'DB_POOL_MAX',
      ] as $name) {
         $benchmarkEnvironment[$name] = getenv($name);
      }

      try {
      putenv('BENCHMARK_RUN_ID=' . $Artifacts->ID);
      putenv('BENCHMARK_RUN_DIR=' . $Artifacts->directory);

      // # Machine mode — STDOUT carries only the JSON document; every
      //   human-readable byte from here on (banner, progress, tables) is
      //   discarded so terminals, pipes and AI agents get pure JSON
      if ($Configs->format === 'json') {
         ob_start(static fn (string $chunk): string => '', 1);
      }

      // ? Opponents are mandatory — at least one must be selected.
      $selectedOpponents = $Configs->opponents;
      if ($selectedOpponents === null) {
         $Alert->Type::Failure->set();
         $Alert->message = "Benchmark requires --opponents=<name>[,<name>...] (e.g. --opponents=bootgly).@.;";
         $Alert->render();
         return false;
      }

      // ? Load selection is mandatory and must use the `<set>:<selector>` form
      //   (e.g. `techempower:3..7` or `benchmark:*`). Cases without multiple sets
      //   use the explicit `default` set (`--loads=default:*`).
      if ($Configs->loadSet === null) {
         $Alert->Type::Failure->set();
         $Alert->message = "Benchmark requires --loads=<set>:<selector> (use <set>:* for all loads).@.;";
         $Alert->render();
         return false;
      }
      if ($Configs->loads === []) {
         $Alert->Type::Failure->set();
         $Alert->message = "No load selector in --loads. Use --loads={$Configs->loadSet}:*, --loads={$Configs->loadSet}:3..7 or --loads={$Configs->loadSet}:1,2.";
         $Alert->render();
         return false;
      }

      // @ Resolve case options against the options.php schema (sweep expansion)
      try {
         $Options = Options::load(dirname($casePath) . '/options.php');
         $Options->parse($options);
      }
      catch (Throwable $Throwable) {
         $Alert->Type::Failure->set();
         $Alert->message = $Throwable->getMessage();
         $Alert->render();
         return false;
      }

      // @ Expose the load set to the case autoboot.php + opponents (mirrors BENCHMARK_RUNNER)
      putenv('BENCHMARK_LOAD_SET=' . $Configs->loadSet);

      // @ Surface the serialization format so case files can silence diagnostics
      putenv('BENCHMARK_FORMAT=' . $Configs->format);

      // @ Set runner env var before loading autoboot.php
      if ($Configs->runner !== null) {
         putenv('BENCHMARK_RUNNER=' . $Configs->runner);
      }
      // @ Load Runner from autoboot.php
      $Runner = include $casePath;
      if ( !($Runner instanceof Runner) ) {
         $Alert->Type::Failure->set();
         $Alert->message = "Benchmark autoboot.php must return a Runner instance.";
         $Alert->render();
         return false;
      }
      $Runner->bind($Artifacts);

      // @ Apply runner-specific CLI options
      $Runner->configure($options);

      // ! Reject typos before a runner can silently filter every opponent and
      //   publish an empty benchmark as a successful invocation.
      $availableOpponents = [];
      foreach ($Runner->opponents as $Opponent) {
         $availableOpponents[Configs::slug($Opponent->name)] = $Opponent->name;
      }
      $unknownOpponents = [];
      foreach ($selectedOpponents as $opponent) {
         if (!isset($availableOpponents[Configs::slug($opponent)])) {
            $unknownOpponents[] = $opponent;
         }
      }
      if ($unknownOpponents !== []) {
         $Alert->Type::Failure->set();
         $Alert->message = 'Unknown benchmark opponent(s): ' . implode(', ', $unknownOpponents)
            . '. Available: ' . implode(', ', array_values($availableOpponents)) . '.@.;';
         $Alert->render();
         return false;
      }

      if ($Configs->loads !== null) {
         $maximumLoad = max(1, count($Runner->loads));
         $invalidLoads = array_values(array_filter(
            $Configs->loads,
            static fn (int $load): bool => $load < 1 || $load > $maximumLoad,
         ));
         if ($invalidLoads !== []) {
            $Alert->Type::Failure->set();
            $Alert->message = 'Invalid load index(es): ' . implode(', ', $invalidLoads)
               . ". Valid range for {$Configs->loadSet}: 1..{$maximumLoad}.@.;";
            $Alert->render();
            return false;
         }
      }

      // ! Sweep state
      $rounds = $Options->rounds;
      $total = count($rounds);
      $sweeping = $total > 1;
      $style = $Configs->output ?? ($sweeping ? 'compact' : 'full');

      // ! Case-level fairness/capability checks need the resolved opponents,
      //   loads and effective runner metadata. Reject before publishing the
      //   resolved runner config, rendering a banner or starting any measured
      //   process.
      try {
         $Runner->validate($Configs, $rounds);
      }
      catch (Throwable $Throwable) {
         $Alert->Type::Failure->set();
         $Alert->message = $Throwable->getMessage() . '@.;';
         $Alert->render();
         return false;
      }

      $Manifest?->select([
         'case' => $caseName,
         'runner' => $Runner->name,
         'format' => $Configs->format,
         'results' => $Configs->results,
         'load_set' => $Configs->loadSet,
         'loads' => $Configs->loads,
         'opponents' => $Configs->opponents,
         'round_options' => $rounds,
         'config' => [...$Runner->meta, ...$provenance],
      ]);

      // @ Banner + summary — once per run, regardless of rounds
      $Info = Info::collect();
      Summary::banner($Info, $Runner, $Configs, $caseName, $Options, $style);

      // @@ Execution rounds — one benchmark run per resolved value map
      $exports = [];
      foreach ($rounds as $index => $round) {
         $roundID = 'r' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
         putenv("BENCHMARK_ROUND={$roundID}");
         putenv('BENCHMARK_PROFILE_SCOPE');

         // @ Apply case option values (framework-known keys, e.g. server-workers)
         $Runner->apply($round);

         if ($sweeping) {
            Summary::open(array_intersect_key($round, $Options->sweeps), $index + 1, $total);
         }

         $results = $Runner->run($Configs);

         // # Runners may discover provenance-relevant execution metadata only
         //   while running (for example the Code runner's stdio sink). Refresh
         //   the text-mode manifest selection before any terminal validation.
         $Manifest?->select([
            'case' => $caseName,
            'runner' => $Runner->name,
            'format' => $Configs->format,
            'results' => $Configs->results,
            'load_set' => $Configs->loadSet,
            'loads' => $Configs->loads,
            'opponents' => $Configs->opponents,
            'round_options' => $rounds,
            'config' => [...$Runner->meta, ...$provenance],
         ]);

         // ! Optional unavailable opponents may retain an empty N/A map, but a
         //   missing selected opponent or an entirely empty round is failure.
         $outcomeError = Outcome::check($results, $selectedOpponents);
         if ($outcomeError !== null) {
            $Alert->Type::Failure->set();
            $Alert->message = $outcomeError . '@.;';
            $Alert->render();
            return false;
         }

         // ! Re-capture at the round boundary. A mismatch cannot prove when the
         //   change occurred, so the result is rejected before it is persisted.
         //   Git-less packages can only reconfirm their supplied tuple and must
         //   keep the attributed source layer/mount immutable during execution.
         $currentProvenance = [
            'framework-version' => BOOTGLY_VERSION,
            ...Provenance::collect($frameworkPath, $benchmarksPath),
         ];
         if (Provenance::confirm($provenance, $currentProvenance) === false) {
            $Alert->Type::Failure->set();
            $Alert->message = 'Benchmark source provenance changed or became incomplete during the round; '
               . 'the result was not saved.';
            $Alert->render();
            return false;
         }

         Summary::report($results, $Runner->metric, compact: $style === 'compact');

         // # Build run configuration metadata for the .marks header.
         //   Runner subclasses surface their own keys via $Runner->meta; the case
         //   file (e.g. HTTP_Server_CLI/autoboot.php) adds case-level keys to the same
         //   bag. TestCommand only contributes runner-agnostic fields here.
         $config = [];

         if ($Runner->name !== '') {
            $config['runner'] = $Runner->name;
         }

         $Opponents = $Runner->opponents;
         if (isset($Opponents[0]) && $Opponents[0]->workers !== null && $Opponents[0]->workers > 0) {
            $config['server-workers'] = $Opponents[0]->workers;
         }

         foreach ($Runner->meta as $metaKey => $metaValue) {
            $config[$metaKey] = $metaValue;
         }

         // ! Provenance is runner-agnostic and authoritative: a case cannot
         //   accidentally shadow the source tree that actually produced a run.
         foreach ($provenance as $metaKey => $metaValue) {
            $config[$metaKey] = $metaValue;
         }

         // # Stable names are safe because the containing run is exclusive.
         $marks = Summary::save(
            caseName: $caseName,
            results: $results,
            config: $config,
            suffix: $sweeping ? $roundID : 'result',
            Artifacts: $Artifacts,
         );

         // ! The round's raw telemetry (latency histograms, one-second series)
         //   now lives in its sidecars: retain only the aggregates the report,
         //   the charts and the JSON document read, and drop the full results
         //   before the next round runs, so a sweep's memory no longer grows
         //   with each round's distributions.
         $exports[] = [
            'options' => $round,
            'results' => array_map(
               static fn (array $loads): array => array_map(
                  static fn (Result $Result): Result => $Result->strip(),
                  $loads,
               ),
               $results,
            ),
            'marks' => $marks,
            'config' => $config,
         ];
         unset($results);
      }

      // @ Telemetry sidecars are first-class run artifacts even when marks are
      //   the only requested report level. This makes the raw one-second
      //   series discoverable without parsing each .marks file first.
      $telemetry = array_values(array_filter(
         $Artifacts->collect(),
         static fn (string $file): bool
            => str_contains(str_replace('\\', '/', $file), '/telemetry/')
      ));

      // @ --results=report|charts — generate the Markdown report (+ SVG charts)
      $generated = $telemetry;
      if ($Configs->results !== 'marks') {
         $run = self::extract(
            $caseName,
            $Info,
            $Runner,
            $Configs,
            $Options,
            $exports,
            $options,
            $telemetry,
         );
         $resultsDir = $Artifacts->directory . '/reports';

         $Report = new Report(charts: $Configs->results === 'charts');
         foreach ($Report->save($resultsDir, $run) as $file) {
            $generated[] = $Artifacts->relate("reports/{$file}");
         }
      }

      // @ Serialize the whole run as the ONLY stdout document (machine mode)
      if ($Configs->format === 'json') {
         // ! Swept keys live in `sweep`/per-round `options` — not in the shared config
         $config = $exports !== [] ? $exports[0]['config'] : [];
         foreach (array_keys($Options->sweeps) as $swept) {
            unset($config[$swept]);
         }

         // ? Release the suppression. The inner process commits the document
         //   to a dedicated file; only its supervisor may write to STDOUT.
         ob_end_clean();

         $JSON = Summary::export(
            $caseName,
            $Runner->metric,
            $config,
            $Options->sweeps,
            $exports,
            $generated,
            $Artifacts->ID,
            $Artifacts->relativeDirectory,
            $Artifacts->pathBase,
         );
         $Document = json_decode($JSON, false, 512, JSON_THROW_ON_ERROR);
         if (!($Document instanceof stdClass)) {
            throw new RuntimeException('Benchmark JSON result must be an object.');
         }

         $JSON = json_encode($Document, JSON_THROW_ON_ERROR) . "\n";
         $resultFile = getenv('BENCHMARK_JSON_RESULT');
         if ($resultFile === false || $resultFile === '') {
            throw new RuntimeException('BENCHMARK_JSON_RESULT is not configured for the inner benchmark process.');
         }
         Artifacts::commit($resultFile, $JSON);

         // ! Re-arm the suppression: late shutdown output must not trail the
         //   machine-readable result in the captured inner-process log.
         ob_start(static fn (string $chunk): string => '', 1);

         return true;
      }

      // @ Artifacts footer — full AND compact styles always point at the files
      if ($Manifest instanceof Manifest) {
         // # Advertise the stable run-local path now, then publish the manifest
         //   only after every remaining text-mode rendering step succeeds.
         $generated[] = $Artifacts->relate('manifest.json');
      }
      $marks = [];
      foreach ($exports as $export) {
         $marks[] = $export['marks'];
      }
      Summary::locate(
         $marks,
         $generated,
         $Artifacts->relativeDirectory,
         $Artifacts->pathBase,
      );
      $footerRendered = true;

      // @ ANSI chart — opponents × mean throughput of the last round (server runs)
      if ($exports !== []) {
         $series = [];
         foreach ($exports[array_key_last($exports)]['results'] as $opponent => $loads) {
            $sum = 0.0;
            $counted = 0;
            foreach ($loads as $Result) {
               if ($Result->rps !== null) {
                  $sum += $Result->rps;
                  $counted++;
               }
            }

            if ($counted > 0) {
               $series[(string) $opponent] = $sum / $counted;
            }
         }

         if (count($series) > 1) {
            echo "\n";

            $Bars = new Bars(CLI->Terminal->Output);
            $Bars->precision = 0;
            $Bars->series = $series;
            $Bars->render();
         }
      }

      // @ Post-run message
      if ($Runner->postMessage !== '') {
         $DIM   = self::wrap(self::_DIM_STYLE);
         $RESET = self::_RESET_FORMAT;
         echo "\n  {$DIM}{$Runner->postMessage}{$RESET}\n";
      }

      if ($Manifest instanceof Manifest) {
         try {
            $Manifest->finish(0);
            $manifestFinished = true;
         }
         catch (Throwable $Throwable) {
            // # A retry in finally records the command failure if the first
            //   atomic publication failed for a transient reason.
            $manifestExit = 1;
            throw $Throwable;
         }
      }

      return true;
      }
      finally {
         if ($Manifest instanceof Manifest && $manifestFinished === false) {
            try {
               $Manifest->finish($manifestExit);
               $manifestFinished = true;

               // # Early text-mode validation failures still need a stable
               //   pointer to their terminal manifest. Machine mode carries
               //   the same paths in its one public JSON document.
               if ($Configs->format === 'text' && $footerRendered === false) {
                  Summary::locate(
                     [],
                     [$Artifacts->relate('manifest.json')],
                     $Artifacts->relativeDirectory,
                     $Artifacts->pathBase,
                  );
                  $footerRendered = true;
               }
            }
            catch (Throwable) {
               // Preserve the original benchmark error or false return.
            }
         }
         foreach ($benchmarkEnvironment as $name => $value) {
            $value === false
               ? putenv($name)
               : putenv("{$name}={$value}");
         }
      }
   }

   /**
    * Execute a JSON benchmark in an isolated child process.
    *
    * @param array<string> $arguments Parsed benchmark arguments.
    * @param array<string,bool|int|string> $options Parsed benchmark options.
    */
   private function supervise (array $arguments, array $options): bool
   {
      $caseName = (string) ($arguments[0] ?? 'unknown');
      $ID = null;
      $directory = null;
      $STDOUTFile = null;
      $STDERRFile = null;
      $STDOUTCapture = null;
      $STDERRCapture = null;
      $resultFile = null;
      $claimFile = null;
      $exitCode = null;
      $Artifacts = null;
      $Manifest = null;

      try {
         $Artifacts = Artifacts::create($caseName);
         $Manifest = new Manifest(
            $Artifacts,
            $caseName,
            self::normalize($_SERVER['argv'] ?? []),
            getcwd() ?: BOOTGLY_WORKING_DIR,
         );
         $Requested = Configs::parse($options);
         $Manifest->select([
            'case' => $caseName,
            'runner' => $Requested->runner,
            'format' => $Requested->format,
            'results' => $Requested->results,
            'load_set' => $Requested->loadSet,
            'loads' => $Requested->loads,
            'opponents' => $Requested->opponents,
            'round_options' => [],
            'config' => [],
         ]);
         $ID = $Artifacts->ID;
         $directory = $Artifacts->directory;
         $STDOUTFile = $Artifacts->resolve('logs/harness.stdout.log');
         $STDERRFile = $Artifacts->resolve('logs/harness.stderr.log');
         $STDOUTCapture = $STDOUTFile . '.capture';
         $STDERRCapture = $STDERRFile . '.capture';
         $resultFile = $Artifacts->resolve('result.json');
         $claimFile = $Artifacts->resolve('.supervisor.claim');
         $token = bin2hex(random_bytes(32));
         Artifacts::commit($claimFile, hash('sha256', $token));

         $CLIArguments = self::normalize($_SERVER['argv'] ?? []);
         $entry = $_SERVER['SCRIPT_FILENAME'] ?? ($CLIArguments[0] ?? '');
         $entry = is_string($entry) ? $entry : '';
         $resolved = $entry !== '' ? realpath($entry) : false;
         if ($resolved === false || !is_file($resolved)) {
            throw new RuntimeException('Unable to resolve the active Bootgly CLI entry point.');
         }

         $command = [
            PHP_BINARY,
            ...Runtime::replay(),
            $resolved,
            ...array_slice($CLIArguments, 1),
         ];
         $descriptors = [
            0 => STDIN,
            1 => ['file', $STDOUTCapture, 'xb'],
            2 => ['file', $STDERRCapture, 'xb'],
         ];

         $environment = getenv();
         $environment['BENCHMARK_JSON_INNER'] = '1';
         $environment['BENCHMARK_RUN_ID'] = $ID;
         $environment['BENCHMARK_RUN_DIR'] = $directory;
         $environment['BENCHMARK_JSON_RESULT'] = $resultFile;
         $environment['BENCHMARK_JSON_TOKEN'] = $token;
         $environment['BENCHMARK_RUNTIME_FINGERPRINT'] = Runtime::fingerprint();

         $pipes = [];
         $process = @proc_open(
            $command,
            $descriptors,
            $pipes,
            getcwd() ?: null,
            $environment,
            ['bypass_shell' => true]
         );
         if (!is_resource($process)) {
            @unlink($STDOUTCapture);
            @unlink($STDERRCapture);
            throw new RuntimeException('Unable to start the isolated benchmark process.');
         }

         $exitCode = proc_close($process);
         $STDOUTPublished = @rename($STDOUTCapture, $STDOUTFile);
         $STDERRPublished = @rename($STDERRCapture, $STDERRFile);
         if ($STDOUTPublished === false || $STDERRPublished === false) {
            throw new RuntimeException('Unable to atomically publish the isolated benchmark logs.');
         }
         if ($exitCode !== 0) {
            throw new RuntimeException("The isolated benchmark process exited with status {$exitCode}.");
         }
         if (!is_file($resultFile)) {
            throw new RuntimeException('The isolated benchmark process did not produce result.json.');
         }

         $JSON = file_get_contents($resultFile);
         if ($JSON === false) {
            throw new RuntimeException('Unable to read the isolated benchmark result.');
         }

         // ! JSON_THROW_ON_ERROR validates the whole file, including trailing
         //   data. Re-encoding normalizes it to exactly one object + one LF.
         $Document = json_decode($JSON, false, 512, JSON_THROW_ON_ERROR);
         if (!($Document instanceof stdClass)) {
            throw new RuntimeException('The isolated benchmark result is not a JSON object.');
         }

         $Document->run = [
            'id' => $Artifacts->ID,
            'directory' => $Artifacts->relativeDirectory,
            'path_base' => $Artifacts->pathBase,
            'stdout' => $Artifacts->relate('logs/harness.stdout.log'),
            'stderr' => $Artifacts->relate('logs/harness.stderr.log'),
            'result' => $Artifacts->relate('result.json'),
            'exit_code' => $exitCode,
         ];
         $artifacts = isset($Document->artifacts) && is_array($Document->artifacts)
            ? array_filter($Document->artifacts, is_string(...))
            : [];
         $Document->artifacts = array_values(array_unique([
            ...$artifacts,
            ...$Artifacts->collect(),
            $Artifacts->relate('manifest.json'),
         ]));
         $JSON = json_encode($Document, JSON_THROW_ON_ERROR) . "\n";
         Artifacts::commit($resultFile, $JSON);
         $Manifest->finish($exitCode, $Document);
         self::emit($JSON);

         return true;
      }
      catch (Throwable $Throwable) {
         if (is_string($claimFile)) {
            @unlink($claimFile);
         }
         // # Publish or replace any partially-created capture with an atomic
         //   final log so failure metadata never points at `.capture` files.
         if ($Artifacts instanceof Artifacts) {
            foreach ([
               [$STDOUTCapture, $STDOUTFile],
               [$STDERRCapture, $STDERRFile],
            ] as [$capture, $file]) {
               if (!is_string($file)) {
                  continue;
               }
               if (is_string($capture) && is_file($capture)) {
                  if (is_file($file) || @rename($capture, $file) === false) {
                     @unlink($capture);
                  }
               }
               if (!is_file($file)) {
                  try {
                     Artifacts::commit($file, '');
                  }
                  catch (Throwable) {
                     // The in-memory failure document remains available.
                  }
               }
            }
         }

         $Document = new stdClass;
         $Document->error = [
            'code' => 'benchmark_isolation_failed',
            'message' => $Throwable->getMessage(),
         ];
         $Document->run = [
            'id' => $ID,
            'directory' => $Artifacts instanceof Artifacts ? $Artifacts->relativeDirectory : $directory,
            'path_base' => $Artifacts instanceof Artifacts ? $Artifacts->pathBase : null,
            'stdout' => $Artifacts instanceof Artifacts
               ? $Artifacts->relate('logs/harness.stdout.log')
               : $STDOUTFile,
            'stderr' => $Artifacts instanceof Artifacts
               ? $Artifacts->relate('logs/harness.stderr.log')
               : $STDERRFile,
            'result' => $Artifacts instanceof Artifacts
               ? $Artifacts->relate('result.json')
               : $resultFile,
            'exit_code' => $exitCode,
         ];

         try {
            $JSON = json_encode($Document, JSON_THROW_ON_ERROR) . "\n";
         }
         catch (Throwable) {
            $JSON = "{\"error\":{\"code\":\"benchmark_isolation_failed\",\"message\":\"Unable to encode benchmark failure\"}}\n";
         }

         // # Preserve a machine-readable failure artifact whenever the run
         //   workspace itself was successfully allocated.
         if ($resultFile !== null) {
            try {
               Artifacts::commit($resultFile, $JSON);

               if ($Artifacts instanceof Artifacts) {
                  $Document->artifacts = [
                     ...$Artifacts->collect(),
                     $Artifacts->relate('manifest.json'),
                  ];
                  $JSON = json_encode($Document, JSON_THROW_ON_ERROR) . "\n";
                  Artifacts::commit($resultFile, $JSON);

                  if ($Manifest instanceof Manifest) {
                     try {
                        $Manifest->finish($exitCode ?? 1, $Document);
                     }
                     catch (Throwable $ManifestThrowable) {
                        $Document->error['manifest'] = $ManifestThrowable->getMessage();
                        $Document->artifacts = array_values(array_filter(
                           $Document->artifacts,
                           static fn (string $artifact): bool => !str_ends_with($artifact, '/manifest.json')
                        ));
                        $JSON = json_encode($Document, JSON_THROW_ON_ERROR) . "\n";
                        Artifacts::commit($resultFile, $JSON);
                     }
                  }
               }
            }
            catch (Throwable) {
               // The caller still receives the validated in-memory document.
            }
         }
         self::emit($JSON);

         return false;
      }
   }

   /** Validate the process argument vector at the untyped superglobal boundary.
    * @return array<int,string>
    */
   private static function normalize (mixed $arguments): array
   {
      if (is_array($arguments) === false) {
         throw new RuntimeException('Process argument vector must be an array.');
      }

      $normalized = [];
      foreach ($arguments as $argument) {
         if (is_string($argument) === false) {
            throw new RuntimeException('Process argument vector must contain only strings.');
         }

         $normalized[] = $argument;
      }

      return $normalized;
   }

   /**
    * Consume the one-use claim created by this invocation's JSON supervisor.
    */
   private function authorize (): bool
   {
      $ID = getenv('BENCHMARK_RUN_ID');
      $directory = getenv('BENCHMARK_RUN_DIR');
      $token = getenv('BENCHMARK_JSON_TOKEN');
      if (
         !is_string($ID) || $ID === ''
         || !is_string($directory) || $directory === ''
         || !is_string($token) || $token === ''
      ) {
         return false;
      }

      $resolved = realpath($directory);
      if ($resolved === false || !is_dir($resolved) || basename($resolved) !== $ID) {
         return false;
      }

      $claim = $resolved . DIRECTORY_SEPARATOR . '.supervisor.claim';
      if (!is_file($claim) || is_link($claim)) {
         return false;
      }

      $expected = file_get_contents($claim);
      if (!is_string($expected) || !hash_equals($expected, hash('sha256', $token))) {
         return false;
      }

      $consumed = $resolved . DIRECTORY_SEPARATOR . '.supervisor.claimed-'
         . bin2hex(random_bytes(16));
      if (!@rename($claim, $consumed)) {
         return false;
      }
      @unlink($consumed);

      return true;
   }

   /**
    * Write a complete machine-readable document to STDOUT.
    */
   private static function emit (string $JSON): void
   {
      $length = strlen($JSON);
      $offset = 0;
      while ($offset < $length) {
         $bytes = @fwrite(STDOUT, substr($JSON, $offset));
         if ($bytes === false || $bytes === 0) {
            return;
         }
         $offset += $bytes;
      }
   }

   /**
    * Extract the scalar run structure consumed by Report from the round exports.
    *
    * @param array<int,array{options:array<string,scalar>,results:array<string,array<string,\Bootgly\ACI\Tests\Benchmark\Result>>,marks:string,config:array<string,scalar|array<int,scalar>>}> $exports
    * @param array<string,bool|int|string> $options
    * @param array<int,string> $telemetry
    *
    * @return array{
    *    case: string, loadSet: string, metric: string, command: string,
    *    env: array<string,string>, config: array<string,scalar>,
    *    sweep: array<string,array<int,int>>, loads: array<int,string>,
    *    opponents: array<int,string>,
    *    data: array<string,array<string,array<int,null|float>>>,
    *    latencies: array<string,array<string,array<int,null|float>>>,
    *    percentiles: array<string,array<string,array<int,null|array<string,mixed>>>>,
    *    marks: array<int,string>, telemetry: array<int,string>
    * }
    */
   private static function extract (
      string $caseName,
      Info $Info,
      Runner $Runner,
      Configs $Configs,
      Options $Options,
      array $exports,
      array $options,
      array $telemetry,
   ): array
   {
      // ! Opponent + load label unions (insertion order across rounds)
      $opponents = [];
      $loads = [];
      foreach ($exports as $export) {
         foreach ($export['results'] as $opponent => $labels) {
            if (in_array($opponent, $opponents, true) === false) {
               $opponents[] = $opponent;
            }
            foreach (array_keys($labels) as $label) {
               if (in_array($label, $loads, true) === false) {
                  $loads[] = $label;
               }
            }
         }
      }

      // ! Series — load => opponent => value per round
      $data = [];
      $latencies = [];
      $percentiles = [];
      foreach ($exports as $index => $export) {
         foreach ($loads as $label) {
            foreach ($opponents as $opponent) {
               $Result = $export['results'][$opponent][$label] ?? null;

               $data[$label][$opponent][$index] = $Result?->rps;

               // # Latency strings ("458.55us", "2.97ms", "1.2s") → milliseconds
               $latency = null;
               if ($Result?->latency !== null && preg_match('/^([\d.,]+)(µs|us|ms|s)$/', $Result->latency, $matches) === 1) {
                  $value = (float) str_replace(',', '', $matches[1]);
                  $latency = match ($matches[2]) {
                     'us', 'µs' => $value / 1000,
                     's' => $value * 1000,
                     default => $value,
                  };
               }
               $latencies[$label][$opponent][$index] = $latency;
               $percentiles[$label][$opponent][$index] = $Result?->latencySummary;
            }
         }
      }

      // ! Reproduction command (from the received CLI options) — a value stays only under a
      //   name the runner (`Configs::parse()`) or the case's options declare, shaped like a
      //   setting, under a name that does not name a credential; any other value — an
      //   unknown option's, a token, a URL, a path — is redacted
      $declared = ['opponents', 'runner', 'loads', 'output', 'format', 'results', ...array_keys($Options->schema)];
      $command = "bootgly test benchmark {$caseName}";
      foreach ($options as $name => $value) {
         $value = match (true) {
            $value === true => null,
            in_array((string) $name, $declared, true) === true
               && preg_match('/key|token|secret|pass|auth|credential|cookie|session|dsn/i', (string) $name) === 0
               && preg_match('/\A[\w.,:*+-]{1,64}\z/', (string) $value) === 1 => (string) $value,
            default => '<redacted>'
         };
         $command .= $value === null ? " --{$name}" : " --{$name}={$value}";
      }

      // ! Non-swept config from the first round's .marks metadata
      $config = [];
      foreach ($exports !== [] ? $exports[0]['config'] : [] as $key => $value) {
         if (isset($Options->sweeps[$key]) || is_array($value)) {
            continue;
         }
         $config[$key] = $value;
      }

      // : Scalar run structure
      return [
         'case' => $caseName,
         'loadSet' => (string) $Configs->loadSet,
         'metric' => $Runner->metric,
         'command' => $command,
         'env' => [
            'OS' => $Info->os,
            'CPU' => "{$Info->cpuModel} ({$Info->cpuCount} cores)",
            'RAM' => $Info->ram,
         ],
         'config' => $config,
         'sweep' => $Options->sweeps,
         'loads' => $loads,
         'opponents' => $opponents,
         'data' => $data,
         'latencies' => $latencies,
         'percentiles' => $percentiles,
         'marks' => array_values(array_map(static fn (array $export): string => $export['marks'], $exports)),
         'telemetry' => $telemetry,
      ];
   }
}
