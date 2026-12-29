<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Levels;
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Poll\Kernel;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Time\Duration;


/**
 * Regression guard against PHP 8.6's sticky `buffered_readers` per-wait scan
 * (`OL-POLL-1` §5 & Phase 5):
 *
 * (a) Timing canary against PHP itself: `wait(0)` p50 over 3000 calls on
 *     `Poll`'s `Kernel` with N = 2048 idle sockets vs N = 16 must stay < 3x,
 *     with `$Kernel->scanning === false`. Fails loudly if `RLIMIT_NOFILE`
 *     cannot be raised;
 * (b) In-test positive control: a fresh standalone `Io\Poll\Context` with
 *     2048 ET watchers + ONE stray level `[Event::Read]` watcher must exceed
 *     5x on this host, proving the canary discriminates;
 * (c) One-time worker warning log: when `$scanning` flips to `true` on an
 *     ET-capable backend (`Backend::Epoll`), `Poll::warn()` logs exactly one
 *     warning on channel `'WPI.Events.Poll'` across multiple loop passes;
 * (d) Worker telemetry surface: `TCP_Server_CLI::observe()` exposes
 *     `event_loop_poll_scanning`, `event_loop_poll_forced_rearms_total`,
 *     `event_loop_poll_exemptions_total`, and `event_loop_poll_revisits_total`;
 * (e) Detection path driven for real: a level `[Event::Read]` list reaching
 *     the Epoll Context (a `configure()` slip, assertions off as in
 *     production) flips `$scanning`, warns exactly once across passes that
 *     each re-check it, and the `event_loop_poll_scanning` gauge reads 1.
 */
return new Test(
   description: 'Poll scan guard: 2048-watcher timing canary (<3x), >5x positive control, one-time scan warning, and telemetry metrics',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      // # (a) & (b) Timing canary (N = 2048 vs N = 16) + positive control
      $limits = posix_getrlimit();
      $rawSoft = $limits['soft openfiles'] ?? 0;
      $rawHard = $limits['hard openfiles'] ?? 0;
      $needed = 4600;
      $minRequired = 2400;
      $raised = false;
      $origSoft = $rawSoft;
      $origHard = $rawHard;

      if (is_int($rawSoft) && $rawSoft < $needed) {
         $hard = $rawHard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $rawHard;
         $target = $rawHard === 'unlimited' ? $needed : min($needed, $hard);
         if ($target >= $minRequired) {
            $raised = @posix_setrlimit(POSIX_RLIMIT_NOFILE, $target, $hard);
         }
      }

      $effective = posix_getrlimit()['soft openfiles'] ?? 0;
      $enoughFds = $effective === 'unlimited' || (is_int($effective) && $effective >= $minRequired);

      // ! Fail loudly (never skip) if RLIMIT_NOFILE cannot fit 2048 sockets
      yield assert(
         assertion: $enoughFds,
         description: "Precondition: soft RLIMIT_NOFILE ({$effective}) must be >= {$minRequired} to run the 2048-watcher scan canary"
      );
      if ($enoughFds === false) {
         return;
      }

      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Reader = new class {
         public function reading (mixed $Socket): void {}
      };
      $getKernel = static fn (Poll $Loop): Kernel => (fn (): Kernel => $this->Kernel)->call($Loop);

      // ! The quietest of six rounds: other work on the machine slows some of
      //   them, and a ratio takes the two sides from different moments
      $measure = static function (Closure $Wait, int $rounds = 6, int $samples = 500): int {
         for ($i = 0; $i < 200; $i++) {
            $Wait();
         }
         $medians = [];
         for ($round = 0; $round < $rounds; $round++) {
            $times = [];
            for ($i = 0; $i < $samples; $i++) {
               $t0 = hrtime(true);
               $Wait();
               $times[] = hrtime(true) - $t0;
            }
            sort($times);
            $medians[] = $times[(int) ($samples / 2)];
         }

         return min($medians);
      };
      $Zero = Duration::fromNanoseconds(0);
      $measureKernel = static fn (Kernel $Kernel): int => $measure(static function () use ($Kernel, $Zero): void {
         $Kernel->poll($Zero);
      });
      $measureContext = static fn (Context $Context): int => $measure(static function () use ($Context, $Zero): void {
         $Context->wait($Zero);
      });

      $Pairs = [];
      $Stray = null;
      try {
         // ! Open 1024 unix pairs = 2048 sockets (reused across 16, 2048 and positive control)
         for ($i = 0; $i < 1024; $i++) {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException("Could not open socket pair #{$i}.");
            }
            $Pairs[] = $Pair;
         }
         $Stray = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Stray === false) {
            throw new RuntimeException('Could not open stray socket pair.');
         }

         // @ 16 watchers on Poll's Kernel
         $Loop16 = new Poll($Connections);
         for ($i = 0; $i < 8; $i++) {
            $Loop16->add($Pairs[$i][0], Poll::EVENT_READ, $Reader);
            $Loop16->add($Pairs[$i][1], Poll::EVENT_READ, $Reader);
         }
         $Kernel16 = $getKernel($Loop16);
         $Kernel16->flush((fn (): array => $this->reads)->call($Loop16), (fn (): array => $this->writes)->call($Loop16), true);
         $isEpoll = $Loop16->Backend === Backend::Epoll;
         $p50_16 = $measureKernel($Kernel16);
         $scan16 = $Kernel16->scanning;
         $Loop16->destroy();

         // @ 2048 watchers on Poll's Kernel
         $Loop2048 = new Poll($Connections);
         foreach ($Pairs as $Pair) {
            $Loop2048->add($Pair[0], Poll::EVENT_READ, $Reader);
            $Loop2048->add($Pair[1], Poll::EVENT_READ, $Reader);
         }
         $Kernel2048 = $getKernel($Loop2048);
         $Kernel2048->flush((fn (): array => $this->reads)->call($Loop2048), (fn (): array => $this->writes)->call($Loop2048), true);
         $p50_2048 = $measureKernel($Kernel2048);
         $scan2048 = $Kernel2048->scanning;
         $Loop2048->destroy();

         // @ In-test positive control: 2048 ET watchers + ONE stray level [Event::Read] watcher
         $Control16 = new Context;
         $etEvents = [Event::Read, Event::ReadHangUp, Event::EdgeTriggered];
         for ($i = 0; $i < 8; $i++) {
            $Control16->add(new StreamPollHandle($Pairs[$i][0]), $etEvents, $i * 2);
            $Control16->add(new StreamPollHandle($Pairs[$i][1]), $etEvents, $i * 2 + 1);
         }
         $ctrlBase = $measureContext($Control16);
         unset($Control16);

         $Control2048 = new Context;
         foreach ($Pairs as $idx => $Pair) {
            $Control2048->add(new StreamPollHandle($Pair[0]), $etEvents, $idx * 2);
            $Control2048->add(new StreamPollHandle($Pair[1]), $etEvents, $idx * 2 + 1);
         }
         // ! The single stray level Read watcher flips PHP 8.6's sticky buffered_readers flag
         $Control2048->add(new StreamPollHandle($Stray[0]), [Event::Read], 999_999);
         $ctrlStray = $measureContext($Control2048);
         unset($Control2048);

         $ratio = $p50_2048 / max(1, $p50_16);
         $controlRatio = $ctrlStray / max(1, $ctrlBase);

         yield assert(
            assertion: $isEpoll === false || ($scan16 === false && $scan2048 === false && $ratio < 3.0),
            description: sprintf(
               '(a) Poll Kernel 2048-watcher wait(0) p50 ratio < 3.0x with scanning=false — 16=%dns, 2048=%dns, ratio=%.2fx, scanning=%s',
               $p50_16,
               $p50_2048,
               $ratio,
               var_export($scan2048, true)
            )
         );

         yield assert(
            assertion: $isEpoll === false || $controlRatio > 5.0,
            description: sprintf(
               '(b) Positive control (2048 ET + 1 level Read watcher) exceeds 5.0x on this host — base16=%dns, stray2048=%dns, ratio=%.2fx',
               $ctrlBase,
               $ctrlStray,
               $controlRatio
            )
         );

         // # (c) One-time worker warning log when scanning flips true on an ET backend
         $oldTap = Logger::$Tap;
         $oldDisplay = Display::$segments;
         $Memory = new Memory;
         $pollWarnings = 0;
         $warnEdge = false;
         try {
            Display::show(Display::NONE);
            Logger::$Tap = $Memory;

            $WarnLoop = new Poll($Connections);
            $WarnLoop->add($Stray[0], Poll::EVENT_READ, $Reader);
            $WarnKernel = $getKernel($WarnLoop);
            $warnEdge = $WarnKernel->edge;
            // ! Simulate a production (zend.assertions=0) slip that flipped $scanning=true
            (function (): void {
               $this->scanning = true;
            })->call($WarnKernel);

            // @ Run 3 passes so warn() is checked multiple times; must log only ONCE per PID
            $passes = 0;
            $WarnLoop->repeat(0.002, static function () use (&$passes, $WarnLoop): void {
               $passes++;
               if ($passes >= 3) {
                  $WarnLoop->loop = false;
               }
            });
            $WarnLoop->defer(microtime(true) + 0.5, static function () use ($WarnLoop): void {
               $WarnLoop->loop = false;
            });
            $WarnLoop->loop();
            $WarnLoop->destroy();

            foreach ($Memory->Records as $Record) {
               if ($Record->channel === 'WPI.Events.Poll' && $Record->Level === Levels::Warning) {
                  $pollWarnings++;
               }
            }
         }
         finally {
            Logger::$Tap = $oldTap;
            Display::show($oldDisplay);
         }

         yield assert(
            assertion: ($warnEdge === false) || $pollWarnings === 1,
            description: "(c) Poll emits exactly one warning on WPI.Events.Poll when scanning flips true across multiple passes — observed: {$pollWarnings}"
         );

         // # (d) Telemetry metrics registered by TCP_Server_CLI::observe()
         $oldObs = Observability::$Instance;
         $oldCollectors = TCP_Server_CLI::$collectors;
         $OldEventProp = new ReflectionProperty(TCP_Server_CLI::class, 'Event');
         $hadEvent = $OldEventProp->isInitialized();
         $oldEvent = $hadEvent ? TCP_Server_CLI::$Event : null;
         $oldDisplay2 = Display::$segments;
         $metricMap = [];
         try {
            Display::show(Display::NONE);
            Observability::$Instance = null;
            TCP_Server_CLI::$collectors = true;
            $Server = new TCP_Server_CLI(Mode: Modes::Test);
            $TelLoop = new Poll($Server->Connections);
            $TelLoop->add($Stray[0], Poll::EVENT_READ, $Reader);
            TCP_Server_CLI::$Event = $TelLoop;

            (function (): void {
               $this->observe();
            })->call($Server);

            $Obs = Observability::$Instance;
            if ($Obs !== null) {
               foreach ($Obs->Metrics->Metrics as $Metric) {
                  $metricMap[$Metric->name] = $Metric->read()['value'] ?? null;
               }
            }
            $TelLoop->destroy();
         }
         finally {
            Observability::$Instance = $oldObs;
            TCP_Server_CLI::$collectors = $oldCollectors;
            if ($hadEvent && $oldEvent !== null) {
               TCP_Server_CLI::$Event = $oldEvent;
            }
            Display::show($oldDisplay2);
         }

         yield assert(
            assertion: isSet(
               $metricMap['event_loop_poll_scanning'],
               $metricMap['event_loop_poll_forced_rearms_total'],
               $metricMap['event_loop_poll_exemptions_total'],
               $metricMap['event_loop_poll_revisits_total']
            )
               && (int) $metricMap['event_loop_poll_scanning'] === 0,
            description: '(d) TCP_Server_CLI::observe() registers all 4 Poll readiness telemetry metrics with scanning=0 — observed: '
               . json_encode(array_intersect_key($metricMap, [
                  'event_loop_poll_scanning' => true,
                  'event_loop_poll_forced_rearms_total' => true,
                  'event_loop_poll_exemptions_total' => true,
                  'event_loop_poll_revisits_total' => true,
               ]))
         );

         // # (e) A real level Read list reaching the Epoll Context flips the mirror,
         //   warns once across passes and turns the scanning gauge to 1
         $slipEdge = false;
         $slipScanning = false;
         $slipPasses = 0;
         $slipWarnings = 0;
         $slipGauge = null;
         $oldAssertions = (string) ini_get('zend.assertions');
         $oldTap3 = Logger::$Tap;
         $oldDisplay3 = Display::$segments;
         $oldObs3 = Observability::$Instance;
         $oldCollectors3 = TCP_Server_CLI::$collectors;
         $OldEventProp3 = new ReflectionProperty(TCP_Server_CLI::class, 'Event');
         $hadEvent3 = $OldEventProp3->isInitialized();
         $oldEvent3 = $hadEvent3 ? TCP_Server_CLI::$Event : null;
         $Memory3 = new Memory;
         $Writer = new class {
            public function writing (mixed $Socket): void {}
         };
         try {
            Display::show(Display::NONE);
            Logger::$Tap = $Memory3;
            Observability::$Instance = null;
            TCP_Server_CLI::$collectors = true;
            $SlipServer = new TCP_Server_CLI(Mode: Modes::Test);
            $SlipLoop = new Poll($SlipServer->Connections);
            // ! Seat one owner first so the Kernel opens its Context (configure() runs)
            $SlipLoop->add($Pairs[0][0], Poll::EVENT_READ, $Reader);
            $SlipKernel = $getKernel($SlipLoop);
            $slipEdge = $SlipKernel->edge;
            // ! Simulate configure() choosing a level read list on Epoll
            (function (): void {
               $this->Interests[1] = [Event::Read];
               $this->scans[1] = true;
            })->call($SlipKernel);
            // @ Production runs with assertions off: the guard does not stop the slip
            if ($oldAssertions === '1') {
               ini_set('zend.assertions', '0');
            }
            try {
               $SlipLoop->add($Pairs[1][0], Poll::EVENT_READ, $Reader);
               $SlipKernel->flush((fn (): array => $this->reads)->call($SlipLoop), (fn (): array => $this->writes)->call($SlipLoop), true);
            }
            finally {
               if ($oldAssertions === '1') {
                  ini_set('zend.assertions', '1');
               }
            }
            $slipScanning = $SlipKernel->scanning;

            // @ 3 passes, each re-checking the warning through a write-only add()
            $SlipLoop->repeat(0.002, static function () use (&$slipPasses, $SlipLoop, $Pairs, $Writer): void {
               $slipPasses++;
               $SlipLoop->del($Pairs[2][0], Poll::EVENT_WRITE);
               $SlipLoop->add($Pairs[2][0], Poll::EVENT_WRITE, $Writer);
               if ($slipPasses >= 3) {
                  $SlipLoop->loop = false;
               }
            });
            $SlipLoop->defer(microtime(true) + 0.5, static function () use ($SlipLoop): void {
               $SlipLoop->loop = false;
            });
            $SlipLoop->loop();

            TCP_Server_CLI::$Event = $SlipLoop;
            (function (): void {
               $this->observe();
            })->call($SlipServer);
            $Obs3 = Observability::$Instance;
            if ($Obs3 !== null) {
               foreach ($Obs3->Metrics->Metrics as $Metric) {
                  if ($Metric->name === 'event_loop_poll_scanning') {
                     $slipGauge = $Metric->read()['value'] ?? null;
                  }
               }
            }
            $SlipLoop->destroy();

            foreach ($Memory3->Records as $Record) {
               if ($Record->channel === 'WPI.Events.Poll' && $Record->Level === Levels::Warning) {
                  $slipWarnings++;
               }
            }
         }
         finally {
            if ((string) ini_get('zend.assertions') !== $oldAssertions && $oldAssertions === '1') {
               ini_set('zend.assertions', '1');
            }
            Logger::$Tap = $oldTap3;
            Observability::$Instance = $oldObs3;
            TCP_Server_CLI::$collectors = $oldCollectors3;
            if ($hadEvent3 && $oldEvent3 !== null) {
               TCP_Server_CLI::$Event = $oldEvent3;
            }
            Display::show($oldDisplay3);
         }

         yield assert(
            assertion: $slipEdge === false
               || ($slipScanning === true && $slipPasses >= 3 && $slipWarnings === 1 && (int) $slipGauge === 1),
            description: '(e) A real level Read list on the Epoll Context flips $scanning, warns once across passes, and the gauge reads 1 — observed: '
               . json_encode([
                  'scanning' => $slipScanning,
                  'passes' => $slipPasses,
                  'warnings' => $slipWarnings,
                  'gauge' => $slipGauge,
               ])
         );
      }
      finally {
         foreach ($Pairs as $Pair) {
            @fclose($Pair[0]);
            @fclose($Pair[1]);
         }
         if (is_array($Stray)) {
            @fclose($Stray[0]);
            @fclose($Stray[1]);
         }
         if ($raised && is_int($origSoft)) {
            $hard = $origHard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $origHard;
            @posix_setrlimit(POSIX_RLIMIT_NOFILE, $origSoft, $hard);
         }
      }
   }
);
