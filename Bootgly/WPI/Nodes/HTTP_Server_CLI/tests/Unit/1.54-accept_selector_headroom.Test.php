<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Connections as WPIConnections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Io\Poll\Context;


/**
 * Client sockets and the worker's own dependency waits (deferred DB/KV
 * responses, the embedded HTTP client) share one event loop, which watches
 * `capacity` descriptors: `Select::CAPACITY` entries per table on `Select`,
 * and `soft RLIMIT_NOFILE - open` on `Poll`. The accept gate keeps
 * `TCP_Server_CLI::$headroom` of them free by shedding clients earlier, so an
 * idle-connection flood can no longer leave every dependency wait refused.
 *
 * The gate reserves from the capacity of the loop the worker built
 * (`TCP_Server_CLI::$Event`) — `Select`, and `Poll` where PHP ships
 * `Io\Poll`, whose capacity follows the descriptor limit — and from
 * `Select::CAPACITY` while no server built a loop, or when its loop declares
 * no `Events\Capacity`.
 *
 * The reserve is clamped — a negative one means none, an oversized one still
 * lets the worker admit clients — the global connection ceiling still applies
 * when it is lower, and both server Configs carry the knob into the static.
 *
 * `Connections::check()` answers from the same ceilings `connect()` consults
 * once per accept (the private `classify()` it wraps): driven with a synthetic
 * census, no socket, no race. Two legs run in a fresh PHP on this tree: the
 * one with no loop when an earlier case already built one (a typed static
 * cannot be unset), and the one that declares a loop with no capacity member,
 * a declaration that would end the process if the contract required one.
 */
return new Test(
   description: 'The accept gate should keep the loop headroom free for dependency waits — from the capacity of the loop the worker built (Select, Poll), from Select::CAPACITY without one, clamped, under a lower global ceiling, configurable through the server Configs',
   test: new Assertions(Case: function (): Generator {
      // ! The loops this spec runs on: `Select` always, `Poll` where PHP ships `Io\Poll` (8.6+);
      //   `BOOTGLY_REQUIRE_IO_POLL=1` turns a missing `Io\Poll` into a failure
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];
      // ! Statics survive the suite: snapshot every one this case writes —
      //   directly, through the loops it installs, or through a server
      //   constructor and configure()
      $Statics = [];
      $Classes = [
         TCP_Server_CLI::class,
         HTTP_Server_CLI::class,
         WS_Server_CLI::class,
         Connections::class,
         Decoders::class,
         Handshake::class,
         Session::class,
         Vars::class,
      ];
      foreach ($Classes as $class) {
         foreach (new ReflectionClass($class)->getProperties(ReflectionProperty::IS_STATIC) as $Property) {
            if ($Property->getDeclaringClass()->name === $class && $Property->isInitialized()) {
               $Statics[] = [$Property, $Property->getValue()];
            }
         }
      }
      $OldServer = isSet(WPI->Server) ? WPI->Server : null;

      $peer = '192.0.2.1';
      $Connections = new class implements WPIConnections {
         public function connect (): bool
         {
            return true;
         }
      };
      // ! The gate for a census of `$count` live connections
      $gate = static function (int $count) use ($peer): bool {
         Connections::$Connections = $count > 0 ? array_fill(0, $count, true) : [];

         return Connections::check($peer);
      };
      // ! Where the gate starts refusing, up to a census of `$capacity`: the
      //   smallest census it sheds at (linear scan catches non-monotonic gates)
      $edge = static function (int $capacity) use ($gate): null|int {
         // @@
         for ($count = 0; $count <= $capacity; $count++) {
            if ($gate($count) === false) {
               return $count;
            }
         }

         // :
         return null;
      };
      // ! A fresh PHP on this tree, where no server built a loop: `none` keeps
      //   it so, `legacy` installs a loop written against `Events`, `Loops`
      //   and `Scheduler` alone — no capacity member. It prints one line,
      //   `HEADROOM <json>`: what the gate answers with a headroom of 32
      $script = <<<'PHP'
         require getenv('BOOTGLY_HEADROOM_AUTOBOOT');

         use Bootgly\ACI\Events\Loops;
         use Bootgly\ACI\Events\Scheduler;
         use Bootgly\WPI\Events;
         use Bootgly\WPI\Events\Select;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;

         // ! Only the headroom may refuse
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$headroom = 32;

         // ! Declared only here: a contract that required a capacity would end this process
         if (getenv('BOOTGLY_HEADROOM_LOOP') === 'legacy') {
            TCP_Server_CLI::$Event = new class implements Events, Loops, Scheduler {
               public function add ($Socket, int $flag, $payload): bool { return true; }
               public function del ($Socket, int $flag): bool { return true; }
               public function loop (): void {}
               public function destroy (): void {}
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool { return false; }
               public function defer (float|int $deadline, Closure $Callback): int { return 0; }
               public function cancel (int $ID): bool { return false; }
               public function interrupt (Fiber $Fiber, Throwable $Throwable): bool { return false; }
            };
         }

         $gate = static function (int $count): bool {
            Connections::$Connections = $count > 0 ? array_fill(0, $count, true) : [];

            return Connections::check('192.0.2.1');
         };
         // @ The smallest census refused up to Select::CAPACITY, as the spec's own edge
         $edge = null;
         for ($count = 0; $count <= Select::CAPACITY; $count++) {
            if ($gate($count) === false) {
               $edge = $count;

               break;
            }
         }

         $JSON = json_encode([
            'installed' => isSet(TCP_Server_CLI::$Event),
            'check' => $gate(0),
            'refused' => $gate(Select::CAPACITY - 32),
            'admitted' => $gate(Select::CAPACITY - 33),
            'edge' => $edge,
         ]);
         echo "HEADROOM {$JSON}\n";
         PHP;
      // ! Run the child, its errors on its output; 60 s at most, then killed.
      //   Returns the gate's answers, or its exit code and output instead
      $spawn = static function (string $loop) use ($script): array {
         $root = BOOTGLY_ROOT_DIR;
         $environment = (array) getenv();
         $environment['BOOTGLY_HEADROOM_AUTOBOOT'] = "{$root}autoboot.php";
         $environment['BOOTGLY_HEADROOM_LOOP'] = $loop;
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $environment
         );
         // ?
         if (is_resource($Process) === false) {
            return ['exit' => null, 'output' => 'proc_open() failed'];
         }

         stream_set_blocking($Pipes[1], false);
         $output = '';
         $deadline = hrtime(true) + 60_000_000_000;
         // @@ Drain the pipe until the child exits
         do {
            $output .= (string) stream_get_contents($Pipes[1]);
            $status = proc_get_status($Process);
            if ($status['running'] === false) {
               break;
            }
            usleep(10_000);
         }
         while (hrtime(true) < $deadline);
         if ($status['running']) {
            proc_terminate($Process, SIGKILL);
         }
         $output .= (string) stream_get_contents($Pipes[1]);
         fclose($Pipes[1]);
         $exit = proc_close($Process);

         $answers = preg_match('/^HEADROOM (.+)$/m', $output, $matches) === 1
            ? json_decode($matches[1], true)
            : null;

         // :
         return $exit === 0 && is_array($answers)
            ? $answers
            : [
               'exit' => $exit,
               // ! Its first lines, without the terminal colors of the error page
               'output' => substr(trim((string) preg_replace('/\e\[[0-9;]*m/', '', $output)), 0, 400),
            ];
      };

      yield assert(
         assertion: class_exists(Context::class) || getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
         description: 'Io\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
      );

      try {
         // ! Only the headroom may refuse: no global or per-IP ceiling
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         Connections::$ipConnections = [];

         // @ A) The shipped reserve is real
         $default = new ReflectionProperty(TCP_Server_CLI::class, 'headroom')->getDefaultValue();
         $JSON = json_encode(['headroom' => $default, 'capacity' => Select::CAPACITY]);

         yield assert(
            assertion: is_int($default) && $default > 0 && $default < Select::CAPACITY,
            description: "a worker ships a positive loop reserve below Select::CAPACITY — observed: {$JSON}"
         );

         // @ B) No loop built yet: the gate reserves from Select::CAPACITY —
         //    here when this process holds none, else in a fresh PHP (an
         //    earlier case built one, and a typed static cannot be unset)
         TCP_Server_CLI::$headroom = 32;
         if (isSet(TCP_Server_CLI::$Event)) {
            $where = 'a fresh PHP';
            $observed = $spawn('none');
         }
         else {
            $where = 'this process';
            try {
               $observed = [
                  'installed' => false,
                  'check' => $gate(0),
                  'refused' => $gate(Select::CAPACITY - 32),
                  'admitted' => $gate(Select::CAPACITY - 33),
                  'edge' => $edge(Select::CAPACITY),
               ];
            }
            catch (Throwable $Throwable) {
               $type = $Throwable::class;
               $observed = ['error' => "{$type}: {$Throwable->getMessage()}"];
            }
         }
         $JSON = json_encode($observed);

         yield assert(
            assertion: $observed === [
               'installed' => false,
               'check' => true,
               'refused' => false,
               'admitted' => true,
               'edge' => Select::CAPACITY - 32,
            ],
            description: "before any server built a loop ({$where}), check() answers and the gate reserves from Select::CAPACITY: it sheds at exactly Select::CAPACITY - 32 and admits one below — observed: {$JSON}"
         );

         // @ C) A loop with no capacity member — written against `Events`,
         //    `Loops` and `Scheduler` alone — is declared, installed, and the
         //    gate reserves from Select::CAPACITY (in a fresh PHP: a fatal
         //    declaration would end that process, not this one)
         $observed = $spawn('legacy');
         $JSON = json_encode($observed);

         yield assert(
            assertion: $observed === [
               'installed' => true,
               'check' => true,
               'refused' => false,
               'admitted' => true,
               'edge' => Select::CAPACITY - 32,
            ],
            description: "a loop implementing Events, Loops and Scheduler with no capacity member is declared and installed, and the gate reserves from Select::CAPACITY: it sheds at exactly Select::CAPACITY - 32 and admits one below — observed: {$JSON}"
         );

         // @ C2) A custom Capacity loop reporting capacity <= 0 or 1 refuses
         //    strictly instead of admitting 2 via negative `$capacity - 2`
         $LowCap = new class ($Connections) extends Select {
            public int $reported = 0;
            public int $capacity {
               get => $this->reported;
            }
         };
         TCP_Server_CLI::$Event = $LowCap;
         TCP_Server_CLI::$headroom = 32;
         $lowCaps = [];
         foreach ([0, -5, PHP_INT_MIN] as $capVal) {
            $LowCap->reported = $capVal;
            $lowCaps[$capVal] = $gate(0);
         }
         $LowCap->reported = 1;
         $capOne = ['zero' => $gate(0), 'one' => $gate(1)];

         yield assert(
            assertion: $lowCaps === [0 => false, -5 => false, PHP_INT_MIN => false]
               && $capOne === ['zero' => true, 'one' => false],
            description: 'Custom Capacity reporting <= 0 refuses all connections and capacity 1 admits at most 1 — observed: '
               . json_encode(['nonPositive' => $lowCaps, 'one' => $capOne])
         );

         // @ D) A Poll measured under a lowered descriptor limit: the edge
         //    moves with its capacity, away from Select::CAPACITY
         if (class_exists(Context::class)) {
            $limits = posix_getrlimit();
            // ! `unlimited` is RLIM_INFINITY, to set it back
            [$soft, $hard] = array_map(
               static fn (mixed $limit): mixed => $limit === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limit,
               [$limits['soft openfiles'] ?? null, $limits['hard openfiles'] ?? null]
            );
            $open = 0;
            $lowered = false;
            $capacity = 0;
            $observed = [];
            if (is_int($soft) && is_int($hard)) {
               try {
                  // ! 200 above the open descriptors: well below Select::CAPACITY.
                  //   `scandir()` lists its own directory handle besides `.` and `..`
                  $open = count(@scandir('/proc/self/fd') ?: @scandir('/dev/fd') ?: []) - 3;
                  $lowered = posix_setrlimit(POSIX_RLIMIT_NOFILE, $open + 200, $hard);

                  // ! Its first read measures it, under the lowered limit
                  $Lowered = new Poll($Connections);
                  TCP_Server_CLI::$Event = $Lowered;
                  TCP_Server_CLI::$headroom = 32;
                  $capacity = $Lowered->capacity;
                  $observed = [
                     'refused' => $gate($capacity - 32),
                     'admitted' => $gate($capacity - 33),
                     'edge' => $edge($capacity),
                  ];
               }
               finally {
                  posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
               }
            }
            $JSON = json_encode(['open' => $open, 'lowered' => $lowered, 'capacity' => $capacity] + $observed);

            yield assert(
               assertion: $lowered === true
                  && $capacity > 34 && $capacity < Select::CAPACITY
                  && $observed === ['refused' => false, 'admitted' => true, 'edge' => $capacity - 32],
               description: "[Poll] a loop measured under a soft RLIMIT_NOFILE of the open descriptors + 200 has fewer than Select::CAPACITY left, and the gate sheds at exactly that capacity - 32 and admits one below — observed: {$JSON}"
            );
         }

         // @@ E–I) The loop a worker built: the gate reserves from its capacity.
         //    On Poll, cap soft RLIMIT_NOFILE temporarily around E–I so the
         //    O(capacity^2) linear edge scan exercises capacity > Select::CAPACITY
         //    without allocating half a million array entries on high-limit hosts.
         foreach ($Loops as $Loop) {
            $name = $Loop === Poll::class ? 'Poll' : 'Select';
            $rlimitRestored = null;
            if ($Loop === Poll::class) {
               $limits = posix_getrlimit();
               [$softLoop, $hardLoop] = array_map(
                  static fn (mixed $limit): mixed => $limit === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limit,
                  [$limits['soft openfiles'] ?? null, $limits['hard openfiles'] ?? null]
               );
               $openNow = count(@scandir('/proc/self/fd') ?: @scandir('/dev/fd') ?: []) - 3;
               $bounded = $openNow + Select::CAPACITY + 200;
               if (
                  is_int($softLoop)
                  && is_int($hardLoop)
                  && ($softLoop === POSIX_RLIMIT_INFINITY || $softLoop > $bounded)
                  && posix_setrlimit(POSIX_RLIMIT_NOFILE, $bounded, $hardLoop)
               ) {
                  $rlimitRestored = [$softLoop, $hardLoop];
               }
            }

            try {
               $Reactor = new $Loop($Connections);
               TCP_Server_CLI::$Event = $Reactor;
               $capacity = $Reactor->capacity;

               // @ E) The reserve is exact: refuse at capacity - headroom, admit one below
               TCP_Server_CLI::$headroom = 32;
               $observed = [
                  'refused' => $gate($capacity - 32),
                  'admitted' => $gate($capacity - 33),
                  'edge' => $edge($capacity),
               ];
               $JSON = json_encode(['capacity' => $capacity] + $observed);

               yield assert(
                  assertion: $observed === ['refused' => false, 'admitted' => true, 'edge' => $capacity - 32],
                  description: "[{$name}] headroom 32 sheds at exactly the loop's capacity - 32 live connections and admits one below — observed: {$JSON}"
               );

               // @ F) No reserve: only the loop's capacity itself refuses
               TCP_Server_CLI::$headroom = 0;
               $observed = [
                  'refused' => $gate($capacity),
                  'admitted' => $gate($capacity - 1),
                  'edge' => $edge($capacity),
               ];
               $JSON = json_encode(['capacity' => $capacity] + $observed);

               yield assert(
                  assertion: $observed === ['refused' => false, 'admitted' => true, 'edge' => $capacity],
                  description: "[{$name}] headroom 0 sheds only at the loop's capacity — observed: {$JSON}"
               );

               // @ G) A negative reserve is no reserve — never a larger census
               $observed = [];
               foreach ([-1, -500, PHP_INT_MIN] as $headroom) {
                  TCP_Server_CLI::$headroom = $headroom;
                  $observed[] = [
                     'refused' => $gate($capacity),
                     'admitted' => $gate($capacity - 1),
                  ];
               }
               $JSON = json_encode(['capacity' => $capacity, 'gates' => $observed]);

               yield assert(
                  assertion: $observed === array_fill(0, 3, ['refused' => false, 'admitted' => true]),
                  description: "[{$name}] a negative headroom is treated as 0: shed at the loop's capacity, never past it — observed: {$JSON}"
               );

               // @ H) An oversized reserve is clamped: the worker still admits
               //    clients (sheds at 2 live connections)
               $headrooms = [$capacity - 2, $capacity, $capacity * 5, PHP_INT_MAX];
               $observed = [];
               foreach ($headrooms as $headroom) {
                  TCP_Server_CLI::$headroom = $headroom;
                  $observed[$headroom] = [
                     'empty' => $gate(0),
                     'one' => $gate(1),
                     'two' => $gate(2),
                  ];
               }
               $JSON = json_encode(['capacity' => $capacity, 'gates' => $observed]);

               yield assert(
                  assertion: $observed === array_fill_keys($headrooms, ['empty' => true, 'one' => true, 'two' => false]),
                  description: "[{$name}] a headroom at or past the loop's capacity - 2 is clamped so a worker still admits a client — observed: {$JSON}"
               );

               // @ I) The global ceiling still applies when it is the lower one —
               //    and the headroom still applies under a higher one
               TCP_Server_CLI::$headroom = 32;
               TCP_Server_CLI::$maxConnections = 10;
               $lower = ['refused' => $gate(10), 'admitted' => $gate(9)];
               TCP_Server_CLI::$maxConnections = $capacity * 10;
               $higher = ['refused' => $gate($capacity - 32), 'admitted' => $gate($capacity - 33)];
               TCP_Server_CLI::$maxConnections = 0;
               $JSON = json_encode(['capacity' => $capacity, 'maxConnections 10' => $lower, 'maxConnections capacity * 10' => $higher]);

               yield assert(
                  assertion: $lower === ['refused' => false, 'admitted' => true]
                     && $higher === ['refused' => false, 'admitted' => true],
                  description: "[{$name}] a lower maxConnections sheds first; under a higher one the headroom does — observed: {$JSON}"
               );
            }
            finally {
               if ($rlimitRestored !== null) {
                  posix_setrlimit(POSIX_RLIMIT_NOFILE, $rlimitRestored[0], $rlimitRestored[1]);
               }
            }
         }

         // @ J) HTTP_Server_CLI\Configs carries the knob through configure()
         //    into the static the gate reads; omitted, it leaves it alone. The
         //    server builds the configured loop: the gate reserves from it.
         //    Cap soft RLIMIT_NOFILE temporarily on PHP 8.6+ so hosts with
         //    1e9 or unlimited NOFILE do not allocate gigabytes in `$gate()`.
         $Omitted = new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1);
         $Given = new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, headroom: 7);

         $rlimitRestoredJ = null;
         if (class_exists(Context::class)) {
            $limitsJ = posix_getrlimit();
            [$softJ, $hardJ] = array_map(
               static fn (mixed $limit): mixed => $limit === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limit,
               [$limitsJ['soft openfiles'] ?? null, $limitsJ['hard openfiles'] ?? null]
            );
            $openJ = count(@scandir('/proc/self/fd') ?: @scandir('/dev/fd') ?: []) - 3;
            $boundedJ = $openJ + Select::CAPACITY + 200;
            if (
               is_int($softJ)
               && is_int($hardJ)
               && ($softJ === POSIX_RLIMIT_INFINITY || $softJ > $boundedJ)
               && posix_setrlimit(POSIX_RLIMIT_NOFILE, $boundedJ, $hardJ)
            ) {
               $rlimitRestoredJ = [$softJ, $hardJ];
            }
         }
         try {
            TCP_Server_CLI::$headroom = 32;
            $Server = new HTTP_Server_CLI(Mode: Modes::Test);
            $Server->configure($Given);
            $configured = TCP_Server_CLI::$headroom;
            $capacity = TCP_Server_CLI::$Event->capacity;
            $gated = ['refused' => $gate($capacity - 7), 'admitted' => $gate($capacity - 8)];
            $Server->configure($Omitted);
            $kept = TCP_Server_CLI::$headroom;
         }
         finally {
            if ($rlimitRestoredJ !== null) {
               posix_setrlimit(POSIX_RLIMIT_NOFILE, $rlimitRestoredJ[0], $rlimitRestoredJ[1]);
            }
         }
         $JSON = json_encode([
            'omitted' => $Omitted->headroom,
            'given' => $Given->headroom,
            'configured' => $configured,
            'capacity' => $capacity,
            'gated' => $gated,
            'kept' => $kept,
         ]);

         yield assert(
            assertion: $Omitted->headroom === null
               && $Given->headroom === 7
               && $configured === 7
               && $gated === ['refused' => false, 'admitted' => true]
               && $kept === 7,
            description: "HTTP_Server_CLI->configure() applies Configs(headroom: 7) to the gate; a Configs without it keeps the current reserve — observed: {$JSON}"
         );

         // @ K) WS_Server_CLI\Configs carries the same knob
         $Given = new WS_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, headroom: 9);

         TCP_Server_CLI::$headroom = 32;
         $WS = new WS_Server_CLI(Mode: Modes::Test);
         $WS->configure($Given);
         $configured = TCP_Server_CLI::$headroom;
         $JSON = json_encode(['given' => $Given->headroom, 'configured' => $configured]);

         yield assert(
            assertion: $Given->headroom === 9 && $configured === 9,
            description: "WS_Server_CLI->configure() applies Configs(headroom: 9) — observed: {$JSON}"
         );

         // @ L) Connections::limit() and evaluate() respect dynamic Capacity
         //    (covering 4000, 1, 0, -5, PHP_INT_MAX overflow guard, and non-multiple-of-4 3/4 threshold)
         $readLimit = Closure::bind(static fn (): int => Connections::limit(), null, Connections::class);
         $getPressured = Closure::bind(static fn (): bool => Connections::$pressured, null, Connections::class);
         $setPressured = Closure::bind(static function (bool $value): void {
            Connections::$pressured = $value;
         }, null, Connections::class);
         $runEvaluate = Closure::bind(static function (): bool {
            Connections::evaluate();

            return Connections::$pressured;
         }, null, Connections::class);
         $oldPressured = $getPressured();
         try {
            TCP_Server_CLI::$maxConnections = 0;
            TCP_Server_CLI::$headroom = 32;
            Connections::$Connections = [];
            TCP_Server_CLI::$Event = $LowCap;

            $LowCap->reported = 4000;
            $bigLimit = $readLimit();

            $LowCap->reported = 1;
            $oneLimit = $readLimit();

            $LowCap->reported = 0;
            $zeroLimit = $readLimit();

            $LowCap->reported = -5;
            $negLimit = $readLimit();

            $LowCap->reported = PHP_INT_MAX;
            $setPressured(false);
            $infLimit = $readLimit();
            $infPressured = $runEvaluate();

            // Non-multiple-of-4 ceiling (51 - 32 = 19 -> exact floor(19 * 3 / 4) = 14)
            $LowCap->reported = 51;
            $setPressured(false);
            $dummy = (new ReflectionClass(Connections\Connection::class))->newInstanceWithoutConstructor();
            Connections::$Connections = array_fill(1, 13, $dummy);
            $below14 = $runEvaluate();
            Connections::$Connections = array_fill(1, 14, $dummy);
            $at14 = $runEvaluate();
            // Dropping capacity to 0 ($ceiling < 16) clears pressured hysteresis
            $LowCap->reported = 0;
            $clearedAtZero = $runEvaluate();
            Connections::$Connections = [];
         }
         finally {
            $setPressured($oldPressured);
         }

         yield assert(
            assertion: $bigLimit === 3968 && $oneLimit === 1 && $zeroLimit === 0 && $negLimit === 0
               && $infLimit === PHP_INT_MAX - 32 && $infPressured === false
               && $below14 === false && $at14 === true && $clearedAtZero === false,
            description: "Connections::limit() and evaluate() honor active loop Capacity across bounds and non-multiple-of-4 thresholds — observed: "
               . json_encode(['big' => $bigLimit, 'one' => $oneLimit, 'zero' => $zeroLimit, 'neg' => $negLimit, 'inf' => $infLimit, 'infP' => $infPressured, 'below14' => $below14, 'at14' => $at14, 'cleared' => $clearedAtZero])
         );

         // @ M) Connections::limit() reflects live Poll capacity across destroy()/RLIMIT changes and Poll subclasses (no stale static cache)
         if (class_exists(Context::class)) {
            $DummyConnections = new class implements WPIConnections {
               public function connect (): bool { return true; }
            };
            $SubPoll = new class($DummyConnections) extends Poll {
               public int $reported = 500;
               public int $capacity {
                  get => $this->reported;
               }
            };
            TCP_Server_CLI::$maxConnections = 0;
            TCP_Server_CLI::$headroom = 32;
            TCP_Server_CLI::$Event = $SubPoll;
            $subFirst = $readLimit();
            $SubPoll->reported = 200;
            $subSecond = $readLimit();

            $LivePoll = new Poll($DummyConnections);
            $rlimitRestoredM = null;
            $limitsM = posix_getrlimit();
            [$softM, $hardM] = array_map(
               static fn (mixed $limit): mixed => $limit === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limit,
               [$limitsM['soft openfiles'] ?? null, $limitsM['hard openfiles'] ?? null]
            );
            $pollBefore = 0;
            $pollAfter = 0;
            try {
               TCP_Server_CLI::$Event = $LivePoll;
               $openM = count(@scandir('/proc/self/fd') ?: @scandir('/dev/fd') ?: []) - 3;
               $capHigh = $openM + 400;
               $capLow = $openM + 150;
               if (
                  is_int($softM)
                  && is_int($hardM)
                  && ($softM === POSIX_RLIMIT_INFINITY || $softM >= $capHigh)
                  && posix_setrlimit(POSIX_RLIMIT_NOFILE, $capHigh, $hardM)
               ) {
                  $rlimitRestoredM = [$softM, $hardM];
                  $pollBefore = $readLimit();
                  $LivePoll->destroy();
                  posix_setrlimit(POSIX_RLIMIT_NOFILE, $capLow, $hardM);
                  $pollAfter = $readLimit();
               }
            }
            finally {
               $LivePoll->destroy();
               $SubPoll->destroy();
               if ($rlimitRestoredM !== null) {
                  posix_setrlimit(POSIX_RLIMIT_NOFILE, $rlimitRestoredM[0], $rlimitRestoredM[1]);
               }
            }

            yield assert(
               assertion: $subFirst === 468
                  && $subSecond === 168
                  && ($rlimitRestoredM === null || ($pollBefore > 0 && $pollAfter > 0 && $pollAfter < $pollBefore)),
               description: 'Connections::limit() reads live Poll capacity after destroy()+RLIMIT change and on Poll subclasses — observed: '
                  . json_encode(['subFirst' => $subFirst, 'subSecond' => $subSecond, 'pollBefore' => $pollBefore, 'pollAfter' => $pollAfter])
            );
         }
      }
      finally {
         foreach ($Statics as [$Property, $value]) {
            $Property->setValue(null, $value);
         }
         $WPI = WPI;
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         else {
            unset($WPI->Server);
         }
      }
   })
);
