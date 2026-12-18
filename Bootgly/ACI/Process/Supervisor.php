<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Process;


use const PCNTL_EINTR;
use const SIGCHLD;
use const SIGINT;
use const SIGKILL;
use const SIGQUIT;
use const SIGSTOP;
use const SIGTERM;
use function array_keys;
use function constant;
use function defined;
use function function_exists;
use function is_finite;
use function is_int;
use function max;
use function min;
use function pcntl_fork;
use function pcntl_get_last_error;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function pcntl_wifsignaled;
use function pcntl_wtermsig;
use function posix_kill;
use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

use Bootgly\ABI\Clock;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Process\Children;
use Bootgly\ACI\Process\Events;
use Bootgly\ACI\Process\Supervisor\Restarts;


/**
 * Process supervisor over `ACI\Events\Watcher` and `ACI\Process\Children`.
 *
 * Manages a fixed pool of worker slots: traps `SIGCHLD` for prompt reaping,
 * classifies voluntary recycles (`RECYCLE = 75`), clean exits (`0`) and
 * crashes, applies exponential crash-loop backoff with a stability reset and
 * optional max-restart ceiling, and performs graceful drain on
 * `SIGTERM`/`SIGINT`/`SIGQUIT` with `SIGKILL` escalation past `$drain`.
 *
 * Usable by any layer from `ACI` upwards (`Queues`, `Schedule`, `CLI`, `WPI`)
 * with zero `ACI → WPI` dependency.
 */
class Supervisor
{
   /**
    * Exit code signaling a clean voluntary worker recycle (e.g. memory limit):
    * resets the slot's crash streak and reforks immediately with zero backoff.
    */
   public const int RECYCLE = 75;

   // * Config
   /** Number of worker slots to maintain. */
   public private(set) int $workers;
   /** Restart policy governing clean exits, crashes and recycles. */
   public private(set) Restarts $Restarts;
   /** Base exponential restart backoff delay in seconds. */
   public private(set) float $backoff;
   /** Maximum restart backoff delay in seconds. */
   public private(set) float $backoffCap;
   /** Uptime in seconds past which a slot's consecutive crash streak resets. */
   public private(set) float $stability;
   /** Maximum consecutive crashes per slot before giving up (`0` = unlimited). */
   public private(set) int $maxRestarts;
   /** Graceful drain timeout in seconds before escalating stragglers to `SIGKILL`. */
   public private(set) float $drain;
   /** Default signal forwarded to children when initiating graceful drain. */
   public private(set) int $signal;
   /** Monotonic/wall clock used for stability windows and backoff timers. */
   public private(set) Clock $Clock;
   /** Optional logger for supervisor lifecycle messages. */
   public private(set) null|Logger $Logger;

   // * Data
   private null|Closure $Worker = null;

   // * Metadata
   /** Owned child PIDs (serving slots and draining retirees). */
   public private(set) Children $Children;
   /** Whether `run()` is currently active. */
   public private(set) bool $running = false;
   /** Whether graceful drain has been initiated. */
   public private(set) bool $draining = false;
   /** Total reforks performed across all slots in the last/current run. */
   public private(set) int $restarts = 0;
   /** Total voluntary recycles (`RECYCLE`) observed in the last/current run. */
   public private(set) int $recycles = 0;
   /** Total crashes observed in the last/current run. */
   public private(set) int $crashes = 0;
   /**
    * Consecutive crash streak per slot index.
    *
    * @var array<int,int>
    */
   public private(set) array $streaks = [];
   /**
    * Slots that exhausted `$maxRestarts` and are no longer reforked.
    *
    * @var array<int,bool>
    */
   public private(set) array $exhausted = [];
   /** @var array<int,int> Slot index => monotonic spawn tick (ns). */
   private array $spawned = [];
   /** @var array<int,int> Slot index => pending backoff defer() timer id. */
   private array $pending = [];
   private null|Watcher $Loop = null;
   private null|int $drainTimer = null;
   private bool $healthy = true;


   /**
    * Configure a process supervisor.
    *
    * @param int $workers Number of worker slots (`>= 1`).
    * @param Restarts $Restarts Restart policy (`Failure` by default).
    * @param float $backoff Base exponential backoff delay in seconds (`>= 0.0`).
    * @param float $backoffCap Upper bound on backoff delay in seconds (`>= $backoff`).
    * @param float $stability Uptime in seconds required to reset a slot's crash streak (`0.0` disables streak reset).
    * @param int $maxRestarts Maximum consecutive crashes per slot (`0` = unlimited).
    * @param float $drain Graceful drain budget in seconds before `SIGKILL` (`>= 0.0`).
    * @param int $signal Default stop signal forwarded to children (`SIGTERM`).
    * @param null|Clock $Clock Optional clock (defaults to system Clock).
    * @param null|Logger $Logger Optional logger.
    *
    * @throws InvalidArgumentException On invalid configuration bounds.
    */
   public function __construct (
      int $workers = 1,
      Restarts $Restarts = Restarts::Failure,
      float $backoff = 0.25,
      float $backoffCap = 30.0,
      float $stability = 5.0,
      int $maxRestarts = 0,
      float $drain = 30.0,
      int $signal = SIGTERM,
      null|Clock $Clock = null,
      null|Logger $Logger = null
   )
   {
      // ? Validate bounds
      if ($workers < 1) {
         throw new InvalidArgumentException("Supervisor requires at least 1 worker slot, {$workers} given.");
      }
      if (is_finite($backoff) === false || $backoff < 0.0 || $backoff > Watcher::HORIZON) {
         throw new InvalidArgumentException('Supervisor backoff must be zero or a positive finite number of seconds up to the horizon.');
      }
      if (is_finite($backoffCap) === false || $backoffCap < $backoff || $backoffCap > Watcher::HORIZON) {
         throw new InvalidArgumentException('Supervisor backoffCap must be finite, at least equal to backoff, and up to the horizon.');
      }
      if (is_finite($stability) === false || $stability < 0.0 || $stability > Watcher::HORIZON) {
         throw new InvalidArgumentException('Supervisor stability window must be zero or a positive finite number of seconds up to the horizon.');
      }
      if ($maxRestarts < 0) {
         throw new InvalidArgumentException("Supervisor maxRestarts must be zero or positive, {$maxRestarts} given.");
      }
      if (is_finite($drain) === false || $drain < 0.0 || $drain > Watcher::HORIZON) {
         throw new InvalidArgumentException('Supervisor drain timeout must be zero or a positive finite number of seconds up to the horizon.');
      }
      self::validate($signal);

      // * Config
      $this->workers = $workers;
      $this->Restarts = $Restarts;
      $this->backoff = $backoff;
      $this->backoffCap = $backoffCap;
      $this->stability = $stability;
      $this->maxRestarts = $maxRestarts;
      $this->drain = $drain;
      $this->signal = $signal;
      $this->Clock = $Clock ?? new Clock;
      $this->Logger = $Logger;

      // * Metadata
      $this->Children = new Children;
   }

   /**
    * Fork `$workers` slots running `$Worker` and supervise them until all slots
    * complete cleanly, drain finishes, or every slot exhausts `$maxRestarts`.
    *
    * Each child receives its 0-based slot index: returning an integer (or
    * calling `exit($code)`) supplies the exit code (`0` = clean completion,
    * `Supervisor::RECYCLE` = immediate recycle without backoff, any other code
    * = crash). An uncaught `Throwable` in a worker is reported via
    * `Throwables::notify()` and exits with code `1`.
    *
    * @param Closure(int): (int|void) $Worker Worker entrypoint receiving the 0-based slot index.
    *
    * @throws LogicException When called reentrantly while already running.
    * @throws RuntimeException When pcntl/posix extensions are missing or initial forking fails.
    *
    * @return bool True when supervision ended cleanly; false if any slot exhausted
    *    `$maxRestarts` or exited non-zero under `Restarts::Never`.
    */
   public function run (Closure $Worker): bool
   {
      // ?
      if (
         function_exists('pcntl_fork') === false
         || function_exists('pcntl_waitpid') === false
         || function_exists('posix_kill') === false
      ) {
         throw new RuntimeException('pcntl and posix extensions are required to run Supervisor.');
      }
      if ($this->running) {
         throw new LogicException('Supervisor is already running.');
      }

      // ! Reset run state
      $this->Children = new Children;
      $this->Worker = $Worker;
      $this->running = true;
      $this->draining = false;
      $this->healthy = true;
      $this->restarts = 0;
      $this->recycles = 0;
      $this->crashes = 0;
      $this->streaks = [];
      $this->exhausted = [];
      $this->spawned = [];
      $this->pending = [];
      $this->drainTimer = null;

      $Loop = new Watcher($this->Clock);
      $this->Loop = $Loop;

      try {
         // ! Install traps BEFORE forking so no early SIGCHLD or stop signal is missed
         $Loop->trap(SIGCHLD, function (): void {
            $this->reap();
         });
         $Loop->trap(SIGTERM, function (): void {
            $this->stop($this->signal);
         });
         $Loop->trap(SIGINT, function (): void {
            $this->stop($this->signal);
         });
         $Loop->trap(SIGQUIT, function (): void {
            $this->stop(SIGQUIT);
         });

         // @ Fork initial worker slots
         for ($index = 0; $index < $this->workers; $index++) {
            if ($this->spawn($index) === false) {
               $this->healthy = false;
               $this->Children->terminate(timeout: (int) max(1, $this->drain), signal: $this->signal);

               throw new RuntimeException("Supervisor could not fork worker #{$index}.");
            }
         }

         // @ Catch any child that exited before entering the loop
         $this->reap();

         if ($this->Children->PIDs !== [] || $this->Children->retirees !== [] || $this->pending !== []) {
            $Loop->loop();
         }
      }
      finally {
         try {
            if ($this->drainTimer !== null) {
               $Loop->cancel($this->drainTimer);
               $this->drainTimer = null;
            }
            foreach ($this->pending as $timerID) {
               $Loop->cancel($timerID);
            }
            $this->pending = [];

            // ? Reap any remaining children if an unexpected exception escaped reap()/loop()
            if ($this->Children->PIDs !== [] || $this->Children->retirees !== []) {
               $this->escalate(abort: true);
            }
         }
         finally {
            $Loop->destroy();
            $this->Loop = null;
            $this->Worker = null;
            $this->running = false;
         }
      }

      // :
      return $this->healthy;
   }

   /**
    * Initiate graceful drain: cancel pending reforks, forward the stop signal
    * to every live child, and escalate stragglers to `SIGKILL` after `$drain`.
    *
    * @param null|int $signal Optional signal override (defaults to configured `$signal`).
    *
    * @throws InvalidArgumentException On invalid or stop-only signal overrides.
    */
   public function stop (null|int $signal = null): void
   {
      if ($signal !== null) {
         self::validate($signal);
      }

      // ? Idempotent
      if ($this->draining || $this->running === false) {
         return;
      }

      $this->draining = true;

      // @ Notify shutdown observers without letting a throwing listener block drain
      $Emitter = Emitter::$Instance;
      if ($Emitter->check(Events::Shutdown)) {
         try {
            $Emitter->emit(Events::Shutdown, 'master');
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'supervisor.stop']);
         }
      }

      // @ Cancel every pending backoff refork timer
      if ($this->Loop !== null) {
         foreach ($this->pending as $timerID) {
            $this->Loop->cancel($timerID);
         }
      }
      $this->pending = [];

      // @ Reap children already gone before signalling survivors
      while ($this->Children->reap() !== null) {
      }

      if ($this->Children->PIDs === [] && $this->Children->retirees === []) {
         $this->finish();

         return;
      }

      $stopSignal = $signal ?? $this->signal;
      $this->log(notice: "Supervisor draining {$this->Children->count()} worker(s) (signal {$stopSignal}).");

      // @ Forward stop signal to serving workers and retirees
      foreach ($this->Children->PIDs as $PID) {
         @posix_kill($PID, $stopSignal);
      }
      foreach (array_keys($this->Children->retirees) as $PID) {
         @posix_kill($PID, $stopSignal);
      }

      // @ Arm drain deadline for SIGKILL escalation
      if ($this->Loop !== null) {
         $deadline = $this->Clock->tick + (int) ($this->drain * 1_000_000_000);
         $this->drainTimer = $this->Loop->defer($deadline, $this->escalate(...));
      }
   }

   // ---

   /**
    * Fork one worker process into slot `$index`.
    *
    * @return bool False when `pcntl_fork()` fails (`-1`); true in the parent once tracked.
    */
   private function spawn (int $index): bool
   {
      $Worker = $this->Worker;
      // ?
      if ($Worker === null) {
         return false;
      }

      $PID = pcntl_fork();
      if ($PID === -1) {
         $this->log(error: "Supervisor failed to fork worker #{$index}.");

         return false;
      }

      // # Child process — release parent loop/traps and sibling PIDs before running
      if ($PID === 0) {
         $this->Loop?->destroy();
         $this->Loop = null;
         $this->Children = new Children;
         $this->pending = [];
         $this->drainTimer = null;
         $this->running = false;
         $this->draining = false;

         $Emitter = Emitter::$Instance;
         if ($Emitter->check(Events::Boot)) {
            try {
               $Emitter->emit(Events::Boot, $index);
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'supervisor.boot', 'worker' => $index]);
            }
         }

         $code = 0;
         try {
            $result = $Worker($index);
            if (is_int($result)) {
               // ? Clamp out-of-range codes so 8-bit exit() wrapping cannot spoof 0 or RECYCLE
               $code = ($result < 0 || $result > 255) ? 1 : $result;
            }
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'supervisor.worker', 'worker' => $index]);
            $code = 1;
         }

         exit($code);
      }

      // # Parent process
      $this->Children->push($PID, $index);
      $this->spawned[$index] = $this->Clock->tick;

      // :
      return true;
   }

   /**
    * Drain all exited tracked children and end supervision once nothing remains.
    */
   private function reap (): void
   {
      // @@
      while (($dead = $this->Children->reap()) !== null) {
         [$index, $PID, $status, $retired] = $dead;
         $this->classify($index, $PID, $status, $retired);
      }

      // ? All slots exited and no refork is pending: finish cleanly
      if (
         $this->Children->PIDs === []
         && $this->Children->retirees === []
         && $this->pending === []
      ) {
         $this->finish();
      }
   }

   /**
    * Classify one reaped child exit and schedule a refork when policy dictates.
    */
   private function classify (int $index, int $PID, int $status, bool $retired): void
   {
      // ? Retirees were already replaced in their slot; never refork again
      if ($retired) {
         $this->log(notice: "Retiree worker #{$index} (PID: {$PID}) exited.");

         return;
      }

      // ? Never refork while draining
      if ($this->draining) {
         return;
      }

      $exited = pcntl_wifexited($status);
      $code = $exited ? pcntl_wexitstatus($status) : -1;
      $termSignal = pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : 0;

      // # Case 1: Clean voluntary recycle (RECYCLE = 75)
      if ($exited && $code === self::RECYCLE) {
         if ($this->Restarts === Restarts::Never) {
            return;
         }

         $this->streaks[$index] = 0;
         $this->recycles++;
         $this->log(notice: "Worker #{$index} (PID: {$PID}) recycled, reforking.");
         $this->schedule($index, 0.0);

         return;
      }

      // # Case 2: Clean voluntary completion (exit 0)
      if ($exited && $code === 0) {
         if ($this->Restarts !== Restarts::Always) {
            $this->streaks[$index] = 0;

            return;
         }

         // ? Restarts::Always: guard tight exit-0 loops with the same stability backoff
         $uptime = ($this->Clock->tick - ($this->spawned[$index] ?? $this->Clock->tick)) / 1_000_000_000;
         if ($this->stability > 0.0 && $uptime >= $this->stability) {
            $this->streaks[$index] = 0;
            $this->schedule($index, 0.0);

            return;
         }

         $streak = ($this->streaks[$index] ?? 0) + 1;
         $this->streaks[$index] = $streak;
         if ($this->maxRestarts > 0 && $streak > $this->maxRestarts) {
            $this->exhausted[$index] = true;
            $this->healthy = false;
            $this->log(error: "Worker #{$index} exceeded max restarts ({$this->maxRestarts}); slot stopped.");

            return;
         }

         $delay = $this->delay($streak);
         $this->schedule($index, $delay);

         return;
      }

      // # Case 3: Crash (non-zero exit or signal)
      $this->crashes++;

      if ($this->Restarts === Restarts::Never) {
         $this->healthy = false;

         return;
      }

      $uptime = ($this->Clock->tick - ($this->spawned[$index] ?? $this->Clock->tick)) / 1_000_000_000;
      if ($this->stability > 0.0 && $uptime >= $this->stability) {
         $this->streaks[$index] = 0;
      }

      $streak = ($this->streaks[$index] ?? 0) + 1;
      $this->streaks[$index] = $streak;

      if ($this->maxRestarts > 0 && $streak > $this->maxRestarts) {
         $this->exhausted[$index] = true;
         $this->healthy = false;
         $this->log(
            error: "Worker #{$index} (PID: {$PID}) crashed {$streak} times in a row (max {$this->maxRestarts}); slot stopped."
         );

         return;
      }

      $delay = $this->delay($streak);
      $reason = $exited ? "exit {$code}" : "signal {$termSignal}";
      $this->log(
         warning: "Worker #{$index} (PID: {$PID}) crashed ({$reason}), reforking in {$delay}s."
      );
      $this->schedule($index, $delay);
   }

   /**
    * Compute the exponential backoff delay in seconds for the given crash streak.
    */
   private function delay (int $streak): float
   {
      // ?:
      if ($this->backoff <= 0.0) {
         return 0.0;
      }

      // :
      return min($this->backoffCap, $this->backoff * (2 ** min(max(0, $streak - 1), 20)));
   }

   /**
    * Defer a slot refork on the loop (never forking directly inside a signal handler).
    */
   private function schedule (int $index, float $delay): void
   {
      $Loop = $this->Loop;
      // ?
      if ($Loop === null || $this->draining) {
         return;
      }

      if (isset($this->pending[$index])) {
         $Loop->cancel($this->pending[$index]);
      }

      $deadline = $this->Clock->tick + (int) ($delay * 1_000_000_000);
      $this->pending[$index] = $Loop->defer($deadline, function () use ($index): void {
         unset($this->pending[$index]);
         if ($this->draining) {
            return;
         }

         if ($this->spawn($index)) {
            $this->restarts++;

            return;
         }

         // @ Retry fork failure under the same backoff policy
         $streak = ($this->streaks[$index] ?? 0) + 1;
         $this->streaks[$index] = $streak;
         if ($this->maxRestarts > 0 && $streak > $this->maxRestarts) {
            $this->exhausted[$index] = true;
            $this->healthy = false;

            if ($this->Children->PIDs === [] && $this->Children->retirees === [] && $this->pending === []) {
               $this->finish();
            }

            return;
         }

         $this->schedule($index, $this->delay($streak));
      });
   }

   /**
    * Escalate remaining workers to `SIGKILL` (either past `$drain` or on abort).
    */
   private function escalate (bool $abort = false): void
   {
      $this->drainTimer = null;

      // ! Every remaining owned child (serving and retirees)
      $remaining = [];
      foreach ($this->Children->PIDs as $PID) {
         $remaining[$PID] = $PID;
      }
      foreach (array_keys($this->Children->retirees) as $PID) {
         $remaining[$PID] = $PID;
      }

      if ($remaining !== []) {
         $this->log(
            warning: $abort
               ? 'Supervisor aborted unexpectedly; sending SIGKILL to remaining worker(s).'
               : 'Supervisor drain deadline expired; sending SIGKILL to remaining worker(s).'
         );
      }

      // @@ Signal every straggler first so they terminate in parallel
      foreach ($remaining as $PID) {
         @posix_kill($PID, SIGKILL);
      }

      // @@ Reap every killed PID, retrying on EINTR (SA_RESTART is false)
      $hasErrno = function_exists('pcntl_get_last_error') && defined('PCNTL_EINTR');
      foreach ($remaining as $PID) {
         do {
            $reaped = pcntl_waitpid($PID, $status);
         } while ($reaped === -1 && $hasErrno && pcntl_get_last_error() === PCNTL_EINTR);

         $this->Children->remove($PID);
      }

      if ($abort === false) {
         $this->finish();
      }
   }

   /**
    * Forward a lifecycle message to `$this->Logger` under exception containment
    * so a failing log sink can never abort supervision, drain or escalation.
    */
   private function log (
      null|string $notice = null,
      null|string $warning = null,
      null|string $error = null
   ): void
   {
      if ($this->Logger === null) {
         return;
      }

      try {
         if ($notice !== null) {
            $this->Logger->log(notice: $notice);
         }
         if ($warning !== null) {
            $this->Logger->log(warning: $warning);
         }
         if ($error !== null) {
            $this->Logger->log(error: $error);
         }
      }
      catch (Throwable $Throwable) {
         Throwables::notify($Throwable, ['origin' => 'supervisor.log']);
      }
   }

   /**
    * Stop the supervisor loop cleanly once all children are reaped.
    */
   private function finish (): void
   {
      if ($this->Loop === null) {
         return;
      }

      if ($this->drainTimer !== null) {
         $this->Loop->cancel($this->drainTimer);
         $this->drainTimer = null;
      }

      $this->Loop->destroy();
   }

   /**
    * Validate that a POSIX signal number can be forwarded to workers.
    *
    * @throws InvalidArgumentException On invalid or stop-only signal numbers.
    */
   private static function validate (int $signal): void
   {
      if (
         $signal < 1 || $signal === SIGSTOP
         || (
            $signal > 31
            && (
               defined('SIGRTMIN') === false
               || $signal < constant('SIGRTMIN')
               || $signal > constant('SIGRTMAX')
            )
         )
      ) {
         throw new InvalidArgumentException("Supervisor stop signal {$signal} is invalid.");
      }
   }
}
