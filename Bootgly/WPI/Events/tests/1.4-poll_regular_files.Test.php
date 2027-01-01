<?php

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Fibers;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * `Io\Poll` refuses what the kernel cannot watch — a regular file, a memory
 * stream — at registration: `add()` reports it and keeps it out of the sets.
 * A Fiber awaiting a regular file is never stranded: its wait is parked on
 * the tick and resumes on the next pass, as `stream_select()` reports such a
 * file ready. A wait on a memory stream is rejected into the Fiber, as
 * `Select` rejects it — with `Select`'s message, the one the clients match.
 */
return new Test(
   description: 'Poll: add() refuses regular files and memory streams; a regular-file wait resumes on the tick, a memory-stream wait is rejected',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Reader = new class {
         public function reading ($Socket): void {}
      };

      $File = fopen(__FILE__, 'r');
      $Temp = fopen('php://temp', 'r+');
      $Null = fopen('/dev/null', 'r');
      $Dir = @fopen(sys_get_temp_dir(), 'r');
      $Memory = fopen('php://memory', 'r+');
      try {
         // @ Refused at registration
         $Loop = new Poll($Connections);
         $file = $Loop->add($File, Poll::EVENT_READ, $Reader);
         $memory = $Loop->add($Memory, Poll::EVENT_WRITE, $Reader);
         $sets = [
            count((fn () => $this->reads)->call($Loop)),
            count((fn () => $this->writes)->call($Loop)),
         ];

         yield assert(
            assertion: $file === false && $memory === false && $sets === [0, 0],
            description: 'add() refuses a regular file and a memory stream, and keeps both out of the sets — observed: '
               . json_encode([$file, $memory, $sets])
         );
         $Loop->destroy();

         // @ Regular file, php://temp and /dev/null: waits resume on the tick
         $Loop = new Poll($Connections);
         $read = null;
         $writable = false;
         $tempResumed = false;
         $nullResumed = false;
         $Reading = new Fiber(function () use ($File, &$read): void {
            Fiber::suspend(Readiness::read($File, microtime(true) + 2));
            $read = fread($File, 5);
         });
         $Writing = new Fiber(function () use ($File, &$writable): void {
            Fiber::suspend(Readiness::write($File, microtime(true) + 2));
            $writable = true;
         });
         $TempFiber = new Fiber(function () use ($Temp, &$tempResumed): void {
            Fiber::suspend(Readiness::read($Temp, microtime(true) + 2));
            $tempResumed = true;
         });
         $NullFiber = new Fiber(function () use ($Null, &$nullResumed): void {
            Fiber::suspend(Readiness::read($Null, microtime(true) + 2));
            $nullResumed = true;
         });
         $Loop->schedule($Reading, $Reading->start());
         $Loop->schedule($Writing, $Writing->start());
         $Loop->schedule($TempFiber, $TempFiber->start());
         $Loop->schedule($NullFiber, $NullFiber->start());
         $Loop->repeat(0.002, function () use (&$read, &$writable, &$tempResumed, &$nullResumed, $Loop): void {
            if ($read !== null && $writable && $tempResumed && $nullResumed) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 1, fn () => $Loop->destroy());
         $started = microtime(true);
         $Loop->loop();
         $elapsed = (microtime(true) - $started) * 1000;

         yield assert(
            assertion: $read === '<?php' && $writable && $tempResumed && $nullResumed && $elapsed < 500,
            description: sprintf(
               'Regular file, php://temp and /dev/null waits resume on the tick, well before their 2 s deadlines — observed read %s, write %s, temp %s, null %s, %.1f ms',
               var_export($read, true),
               var_export($writable, true),
               var_export($tempResumed, true),
               var_export($nullResumed, true),
               $elapsed
            )
         );

         // @ Multi-suspension tick -> regular file read -> regular file write -> php://temp -> /dev/null -> rejected memory stream
         $Loop = new Poll($Connections);
         $steps = [];
         $ticksMax = 0;
         $ticksUnseatedEmpty = true;
         $Multi = null;
         $FibersObj = (fn () => $this->Fibers)->call($Loop);
         $sampleTicks = static function (bool $expectAbsent = false) use ($FibersObj, &$Multi, &$ticksMax, &$ticksUnseatedEmpty): void {
            $present = Closure::bind(
               fn (): bool => $Multi instanceof Fiber && $this->Ticks !== null && isSet($this->Ticks[$Multi]),
               $FibersObj,
               Fibers::class
            )();
            if ($expectAbsent && $present) {
               $ticksUnseatedEmpty = false;
            }
            $count = $present
               ? Closure::bind(
                  function () use (&$Multi): int {
                     if ($this->Ticks === null || isSet($this->Ticks[$Multi]) === false) {
                        return 0;
                     }
                     $entry = $this->Ticks[$Multi];

                     return is_array($entry) ? count($entry) : 1;
                  },
                  $FibersObj,
                  Fibers::class
               )()
               : 0;
            if ($count > $ticksMax) {
               $ticksMax = $count;
            }
         };
         $Multi = new Fiber(static function () use ($File, $Temp, $Null, $Memory, &$steps, $sampleTicks): void {
            Fiber::suspend();
            $sampleTicks(true);
            $steps[] = 'after-tick';
            Fiber::suspend(Readiness::read($File, microtime(true) + 2));
            $sampleTicks(true);
            $steps[] = 'after-regfile-read';
            Fiber::suspend(Readiness::write($File, microtime(true) + 2));
            $sampleTicks(true);
            $steps[] = 'after-regfile-write';
            Fiber::suspend(Readiness::read($Temp, microtime(true) + 2));
            $sampleTicks(true);
            $steps[] = 'after-temp';
            Fiber::suspend(Readiness::read($Null, microtime(true) + 2));
            $sampleTicks(true);
            $steps[] = 'after-null';
            try {
               Fiber::suspend(Readiness::write($Memory, microtime(true) + 2));
               $steps[] = 'memory-not-rejected';
            }
            catch (RuntimeException) {
               $steps[] = 'after-memory-reject';
            }
         });
         $Loop->schedule($Multi, $Multi->start());
         $Loop->repeat(0.002, static function () use (&$steps, $Loop, $sampleTicks): void {
            $sampleTicks();
            if (count($steps) === 6) {
               $Loop->loop = false;
            }
         });
         $Loop->defer(microtime(true) + 1, static fn () => $Loop->loop = false);
         $Loop->loop();
         $ticksAfter = Closure::bind(
            fn (): bool => $this->Ticks !== null && isSet($this->Ticks[$Multi]),
            $FibersObj,
            Fibers::class
         )();
         $Loop->destroy();

         yield assert(
            assertion: $steps === ['after-tick', 'after-regfile-read', 'after-regfile-write', 'after-temp', 'after-null', 'after-memory-reject']
               && $ticksMax <= 1
               && $ticksUnseatedEmpty
               && $ticksAfter === false,
            description: 'A tick-parked Fiber transitioning across regular-file read/write, php://temp, /dev/null, and rejected php://memory keeps O(1) $Ticks and preserves rejection — observed: '
               . json_encode([$steps, $ticksMax, $ticksUnseatedEmpty, $ticksAfter])
         );

         // @ Memory stream and directory handle: both waits are rejected into the Fiber
         $Loop = new Poll($Connections);
         $outcome = null;
         $Rejected = new Fiber(function () use ($Memory, &$outcome): void {
            try {
               Fiber::suspend(Readiness::write($Memory, microtime(true) + 2));
               $outcome = 'resumed';
            }
            catch (RuntimeException $Exception) {
               $outcome = $Exception->getMessage();
            }
         });
         $scheduled = $Loop->schedule($Rejected, $Rejected->start());

         $dirOutcome = null;
         $dirScheduled = false;
         if (is_resource($Dir)) {
            $RejectedDir = new Fiber(function () use ($Dir, &$dirOutcome): void {
               try {
                  Fiber::suspend(Readiness::read($Dir, microtime(true) + 2));
                  $dirOutcome = 'resumed';
               }
               catch (RuntimeException $Exception) {
                  $dirOutcome = $Exception->getMessage();
               }
            });
            $dirScheduled = $Loop->schedule($RejectedDir, $RejectedDir->start());
         }

         $Loop->defer(microtime(true) + 0.05, fn () => $Loop->destroy());
         $Loop->loop();

         // ! Select's text, word for word: the clients (TCP, UDP, DNS, HTTP)
         //   tell this refusal from any other failure by "selector admission"
         $observed = json_encode([$scheduled, $outcome, $dirScheduled, $dirOutcome]);

         yield assert(
            assertion: $scheduled === false
               && $outcome === 'Fiber I/O resource failed selector admission.'
               && str_contains($outcome, 'selector admission')
               && (is_resource($Dir) === false || ($dirScheduled === false && $dirOutcome === 'Fiber I/O resource failed selector admission.')),
            description: "schedule() reports the refused waits (php://memory and directory) and delivers Select's rejection — observed: {$observed}"
         );
      }
      finally {
         foreach ([$File, $Temp, $Null, $Dir, $Memory] as $Stream) {
            if (is_resource($Stream)) {
               fclose($Stream);
            }
         }
      }
   }
);
