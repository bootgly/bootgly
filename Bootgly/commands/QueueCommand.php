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


use const BOOTGLY_PROJECT;
use const BOOTGLY_WORKING_DIR;
use const FILTER_VALIDATE_INT;
use const PHP_EOL;
use const SIG_DFL;
use const SIG_IGN;
use const SIGUSR2;
use const STDERR;
use function defined;
use function filter_var;
use function function_exists;
use function fwrite;
use function getcwd;
use function is_array;
use function is_bool;
use function is_dir;
use function is_file;
use function is_finite;
use function is_numeric;
use function is_resource;
use function is_string;
use function mb_scrub;
use function memory_get_usage;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function scandir;
use InvalidArgumentException;
use Throwable;

use const Bootgly\CLI;
use Bootgly\ABI\Code\__String\Bytes;
use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Process\Supervisor;
use Bootgly\ACI\Process\Supervisor\Restarts;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Drivers;
use Bootgly\ACI\Queues\Worker;
use Bootgly\CLI\Command;
use Bootgly\CLI\UI\Components\Alert;


/**
 * Queue worker.
 *
 * - `bootgly queue run [queue]` — run supervised queue worker(s) (default `default`) until SIGTERM/SIGINT.
 * - `bootgly queue list`        — print known queues and their ready counts.
 *
 * Configuration is optional via `<project>/queues.php`, which returns a config
 * array (or `Queues\Config`); without it the defaults run (file driver).
 */
class QueueCommand extends Command
{
   // * Config
   public int $group = 1;

   public string $name = 'queue';
   public string $description = 'Run queue workers';

   /** @var array<string,array<string>> */
   public array $options = [
      // Global options
      'Increase the verbosity of the command' => ['-v', '-vv', '-vvv'],
      'Show help information' => ['--help', '-h'],
      // Local options
      'Number of supervised worker processes (run, default: 1)' => ['--workers=N'],
      'Memory ceiling per worker before clean recycle, e.g. 128M, 512MB, 1G (run)' => ['--memory=SIZE'],
      'Stop cleanly once the queue has no due job (run)' => ['--stop-when-empty'],
      'Graceful drain timeout in seconds before SIGKILL (run, default: 30)' => ['--drain=SECONDS'],
      'Idle poll interval in seconds (run, default: 0.1)' => ['--sleep=SECONDS'],
   ];


   /**
    * Route the `run` / `list` action, or print usage.
    *
    * @param array<string> $arguments The arguments passed to the command.
    * @param array<string,bool|int|string> $options The options passed to the command.
    */
   public function run (array $arguments = [], array $options = []): bool
   {
      $Output = CLI->Terminal->Output;

      $action = $arguments[0] ?? null;

      // ? Worker loop (supervised)
      if ($action === 'run') {
         if ($this->admit(['workers', 'memory', 'stop-when-empty', 'drain', 'sleep'], $options) === false) {
            return false;
         }

         $settings = $this->parse($options);
         if ($settings === null) {
            return false;
         }

         // ! Defense in depth: queue supervisors do not hot-reload on SIGUSR2;
         //   ignore it so an accidental signal never kills the supervisor and orphans children
         $ignoreReload = function_exists('pcntl_signal');
         $previousReload = null;
         if ($ignoreReload) {
            if (function_exists('pcntl_signal_get_handler')) {
               $previousReload = pcntl_signal_get_handler(SIGUSR2);
            }
            @pcntl_signal(SIGUSR2, SIG_IGN);
         }

         try {
            try {
               $Config = $this->boot();
            }
            catch (Throwable $Throwable) {
               $this->fail($this->clean(URI::redact($Throwable->getMessage())));
               $this->report('queue.boot', $Throwable);

               return false;
            }
            $name = $arguments[1] ?? 'default';

            // :
            return $this->work(
               $Config,
               $name,
               $settings['workers'],
               $settings['memory'],
               $settings['stopWhenEmpty'],
               $settings['drain'],
               $settings['sleep']
            );
         }
         finally {
            if ($ignoreReload) {
               @pcntl_signal(SIGUSR2, $previousReload ?? SIG_DFL);
            }
         }
      }

      // ? List queues and their ready counts
      if ($action === 'list') {
         if ($this->admit([], $options) === false) {
            return false;
         }

         try {
            $Queues = new Queues($this->boot());

            $path = $Queues->Config->path;
            $names = is_dir($path) === true ? $this->scan($path) : [];

            // ?
            if ($names === []) {
               $Output->render('@.;@#Black:No queues found.@;@.;' . PHP_EOL);

               return true;
            }

            foreach ($names as $name) {
               $count = $Queues->fetch($name)->count();
               $Output->render("@#cyan:{$name}@;\t@#Black:ready: {$count}@;" . PHP_EOL);
            }
         }
         catch (Throwable $Throwable) {
            $this->fail($this->clean(URI::redact($Throwable->getMessage())));
            $this->report('queue.list', $Throwable);

            return false;
         }

         // :
         return true;
      }

      // : Usage
      $Output->render('@.;@#green:Usage:@; bootgly queue @#cyan:run@; [queue] [--workers=N] [--memory=SIZE] [--stop-when-empty] [--drain=SECONDS] [--sleep=SECONDS] | @#cyan:list@;@.;' . PHP_EOL);

      return true;
   }

   /**
    * Parse and validate `queue run` options.
    *
    * @param array<string,bool|int|string> $options
    *
    * @return null|array{workers:int,memory:int,stopWhenEmpty:bool,drain:float,sleep:float}
    */
   private function parse (array $options): null|array
   {
      // # --workers=N
      $workers = 1;
      if (isset($options['workers'])) {
         $raw = $options['workers'];
         $parsed = is_bool($raw) ? false : filter_var((string) $raw, FILTER_VALIDATE_INT);
         if ($parsed === false || $parsed < 1) {
            $this->fail('Option @#cyan:--workers@; must be a positive integer.');

            return null;
         }
         $workers = $parsed;
      }

      // # --memory=SIZE
      $memory = 0;
      if (isset($options['memory'])) {
         $raw = $options['memory'];
         if (is_bool($raw)) {
            $this->fail('Option @#cyan:--memory@; requires a size value (e.g. @#cyan:128M@;).');

            return null;
         }

         try {
            $memory = Bytes::parse((string) $raw);
         }
         catch (InvalidArgumentException) {
            $this->fail('Option @#cyan:--memory@; must be a valid byte size (e.g. @#cyan:128M@;, @#cyan:512MB@;, @#cyan:1G@;).');

            return null;
         }
      }

      // # --stop-when-empty
      $stopWhenEmpty = false;
      if (isset($options['stop-when-empty'])) {
         if ($options['stop-when-empty'] !== true) {
            $this->fail('Option @#cyan:--stop-when-empty@; takes no value.');

            return null;
         }
         $stopWhenEmpty = true;
      }

      // # --drain=SECONDS
      $drain = 30.0;
      if (isset($options['drain'])) {
         $raw = $options['drain'];
         if (
            is_bool($raw)
            || is_numeric($raw) === false
            || is_finite((float) $raw) === false
            || (float) $raw < 0.0
            || (float) $raw > Watcher::HORIZON
         ) {
            $this->fail('Option @#cyan:--drain@; must be zero or a positive number of seconds up to the horizon.');

            return null;
         }
         $drain = (float) $raw;
      }

      // # --sleep=SECONDS
      $sleep = 0.1;
      if (isset($options['sleep'])) {
         $raw = $options['sleep'];
         if (
            is_bool($raw)
            || is_numeric($raw) === false
            || is_finite((float) $raw) === false
            || (float) $raw <= 0.0
            || (float) $raw > Watcher::HORIZON
         ) {
            $this->fail('Option @#cyan:--sleep@; must be a positive number of seconds up to the horizon.');

            return null;
         }
         $sleep = (float) $raw;
      }

      // :
      return [
         'workers' => $workers,
         'memory' => $memory,
         'stopWhenEmpty' => $stopWhenEmpty,
         'drain' => $drain,
         'sleep' => $sleep,
      ];
   }

   /**
    * Build the queue configuration from the active `queues.php` file.
    *
    * When a project is mounted (`BOOTGLY_PROJECT`), only that project's own
    * `queues.php` is consulted (preventing cross-project bleed from `$cwd` or
    * the kit root). Standalone invocations fall back from `$cwd` to
    * `BOOTGLY_WORKING_DIR`, then defaults.
    *
    * Returns `Config` rather than an open `Queue`/`Driver` so supervised
    * workers each build their own backend connection after `pcntl_fork()`.
    *
    * @throws InvalidArgumentException When an existing `queues.php` does not return an array or `Config`.
    */
   private function boot (): Config
   {
      // ! Mounted projects stay strictly inside their own directory; standalone checks cwd then kit root
      if (defined('BOOTGLY_PROJECT')) {
         $bases = [BOOTGLY_PROJECT->path];
      }
      else {
         $bases = [];
         $cwd = getcwd();
         if ($cwd !== false) {
            $bases[] = "{$cwd}/";
         }
         $bases[] = BOOTGLY_WORKING_DIR;
      }

      // @ First file wins (requiring it also loads any handlers it pulls in)
      foreach ($bases as $base) {
         $file = "{$base}queues.php";
         if (is_file($file) === false) {
            continue;
         }

         $config = require $file;

         // ?: A prepared Config value
         if ($config instanceof Config) {
            return $config;
         }
         // ?: A plain config array
         if (is_array($config) === true) {
            /** @var array<string,mixed> $config */
            return new Config($config);
         }

         throw new InvalidArgumentException("Queue configuration at {$file} must return an array or Config instance.");
      }

      // : No config file — run with defaults (file driver, project-scoped via Context)
      return new Config();
   }

   /**
    * Host one or more queue workers under `ACI\Process\Supervisor` (falling
    * back to an in-process worker only when `pcntl_fork()` is unavailable).
    */
   private function work (
      Config $Config,
      string $name,
      int $workers,
      int $memory,
      bool $stopWhenEmpty,
      float $drain,
      float $sleep
   ): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Validate driver registration before forking so misconfigured queues.php fails loudly
      if ((new Drivers($Config))->check($Config->driver) === false) {
         $driver = $this->clean($Config->driver);
         $this->fail("Queue driver \"{$driver}\" is not registered.");

         return false;
      }

      // ? Warn loudly when the requested memory ceiling is already at or below boot baseline
      $baseline = memory_get_usage(true);
      if ($memory > 0 && $memory <= $baseline) {
         $given = Bytes::format($memory);
         $used = Bytes::format($baseline);
         $Output->render(
            "@#yellow:Warning:@; --memory ({$given}) is not above the {$used} boot baseline; memory recycling is disabled." . PHP_EOL
         );
         $memory = 0;
      }

      $canFork = function_exists('pcntl_fork')
         && function_exists('pcntl_waitpid')
         && function_exists('posix_kill');

      // ? Multi-worker supervision requires pcntl/posix
      if ($canFork === false && $workers > 1) {
         $this->fail('pcntl and posix extensions are required to run multiple workers.');

         return false;
      }

      $label = $workers === 1 ? '1 worker' : "{$workers} workers";
      $cleanName = $this->clean($name);
      $Output->render("@#green:Queue worker started@; @#Black:({$cleanName}, {$label} — Ctrl+C to stop)@;" . PHP_EOL);

      $previousReporters = Throwables::$reporters;
      Throwables::$reporters[] = static function (Throwable $Throwable, array $context): void {
         if (defined('STDERR') && is_resource(STDERR)) {
            $rawOrigin = is_string($context['origin'] ?? null) ? $context['origin'] : 'queue.worker';
            $origin = Controls::escape(mb_scrub($rawOrigin, 'UTF-8'));
            $message = Controls::escape(mb_scrub(URI::redact($Throwable->getMessage()), 'UTF-8'));
            @fwrite(STDERR, "[{$origin}] {$message}" . PHP_EOL);
         }
      };

      try {
         if ($canFork) {
            $Supervisor = new Supervisor(
               workers: $workers,
               Restarts: Restarts::Failure,
               drain: $drain
            );

            $ok = $Supervisor->run(static function (int $slot) use ($Config, $name, $sleep, $memory, $stopWhenEmpty): int {
               // ! Build fresh manager/driver inside each child so no socket is shared across fork
               $Queues = new Queues($Config);
               $Queue = $Queues->fetch($name);
               $Worker = new Worker($Queue, $Queues->Config);

               // ? Surface post-fork child baseline exceeding --memory instead of failing silently
               $childBaseline = memory_get_usage(true);
               if ($memory > 0 && $memory <= $childBaseline && defined('STDERR') && is_resource(STDERR)) {
                  $given = Bytes::format($memory);
                  $used = Bytes::format($childBaseline);
                  @fwrite(
                     STDERR,
                     "[queue.worker#{$slot}] Warning: --memory ({$given}) is not above child baseline ({$used}); memory recycling disabled." . PHP_EOL
                  );
               }

               return $Worker->run(
                  sleep: $sleep,
                  memory: $memory,
                  stopWhenEmpty: $stopWhenEmpty
               );
            });
         }
         else {
            // # Fallback when pcntl_fork is unavailable: single in-process worker on Watcher
            if ($memory > 0) {
               $Output->render('@#yellow:Warning:@; pcntl is unavailable; memory recycle requires supervision.' . PHP_EOL);
            }

            $Queues = new Queues($Config);
            $Queue = $Queues->fetch($name);
            $Worker = new Worker($Queue, $Queues->Config);
            $status = $Worker->run(
               sleep: $sleep,
               memory: 0,
               stopWhenEmpty: $stopWhenEmpty
            );
            $ok = $status === 0;
         }
      }
      catch (Throwable $Throwable) {
         $this->fail($this->clean(URI::redact($Throwable->getMessage())));
         $this->report('queue.worker', $Throwable);
         $ok = false;
      }
      finally {
         Throwables::$reporters = $previousReporters;
      }

      $Output->render(PHP_EOL . '@#yellow:Queue worker stopped.@;' . PHP_EOL);

      // :
      return $ok;
   }

   /**
    * Write a sanitized, URI-redacted diagnostic line to STDERR.
    */
   private function report (string $origin, Throwable $Throwable): void
   {
      if (defined('STDERR') && is_resource(STDERR)) {
         $message = Controls::escape(mb_scrub(URI::redact($Throwable->getMessage()), 'UTF-8'));
         @fwrite(STDERR, "[{$origin}] {$message}" . PHP_EOL);
      }
   }

   /**
    * Render a failure alert message.
    */
   private function fail (string $message): void
   {
      $Alert = new Alert(CLI->Terminal->Output);
      $Alert->Type::Failure->set();
      $Alert->message = $message;
      $Alert->render();
   }

   /**
    * List queue sub-directory names under the base path.
    *
    * @return array<int,string>
    */
   private function scan (string $path): array
   {
      $entries = scandir($path);
      // ?
      if ($entries === false) {
         return [];
      }

      $names = [];
      foreach ($entries as $entry) {
         if ($entry === '.' || $entry === '..') {
            continue;
         }
         if (is_dir("{$path}/{$entry}") === true) {
            $names[] = $entry;
         }
      }

      // :
      return $names;
   }
}
