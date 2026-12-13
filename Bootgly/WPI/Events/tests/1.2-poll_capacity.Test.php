<?php

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Io\Poll\Context;


/**
 * `capacity` is what the process may still open under `RLIMIT_NOFILE`: the
 * soft limit minus the descriptors open when it is first read and an explicit
 * reserve (2 before the kernel context exists, 1 after) — then cached, so a
 * worker measures once, at its first accept (`PHP_INT_MAX` when unlimited,
 * failing closed at uncached `0` when spare descriptors do not exceed the
 * reserve). Unlike `Select` (`1000`), no `FD_SETSIZE` cap limits `Poll`.
 */
return new Test(
   description: 'Poll: capacity follows soft RLIMIT_NOFILE past 1024 with accept-shed reserve, fail-closed uncached 0, and caching',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      // ! `scandir()` lists its own directory handle besides `.` and `..`
      $open = static fn (): int => max(0, count(@scandir('/proc/self/fd') ?: @scandir('/dev/fd') ?: []) - 3);

      $limits = posix_getrlimit();
      $rawSoft = $limits['soft openfiles'] ?? null;
      $rawHard = $limits['hard openfiles'] ?? null;
      $softLimit = $rawSoft === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawSoft;
      $hardLimit = $rawHard === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawHard;

      // ? Unlimited soft RLIMIT_NOFILE reports PHP_INT_MAX directly
      if ($rawSoft === 'unlimited') {
         $Unlimited = new Poll($Connections);

         yield assert(
            assertion: $Unlimited->capacity === PHP_INT_MAX,
            description: 'An unlimited soft RLIMIT_NOFILE reports PHP_INT_MAX — observed: ' . $Unlimited->capacity
         );
      }

      if (is_int($softLimit) === false || is_int($hardLimit) === false) {
         yield new Assertion(
            description: 'RLIMIT_NOFILE cannot be queried or lowered on this host'
         )->skip();

         return;
      }

      try {
         // @ A lowered soft limit, read at the first access (reserve = 2 before Context)
         $lowered = $open() + 64;
         posix_setrlimit(POSIX_RLIMIT_NOFILE, $lowered, $hardLimit);

         $Loop = new Poll($Connections);
         $expected = $lowered - $open() - 2;
         $measured = $Loop->capacity;

         yield assert(
            assertion: $measured === $expected,
            description: "The first read is soft limit minus open descriptors and reserve (2) — expected {$expected}, observed {$measured}"
         );

         // @ Reserve drops to 1 once Context is open (which itself consumes 1 open FD -> net equal)
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $Loop->add($Pair[0], Poll::EVENT_READ, new class { public function reading ($s): void {} });
         $afterRenew = $Loop->capacity;
         $expectedAfter = $lowered - $open() - 1;
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         yield assert(
            assertion: $afterRenew === $expectedAfter,
            description: "After renew() opens the kernel Context, ceiling resets and reserves 1 for accept-shed — expected {$expectedAfter}, observed {$afterRenew}"
         );

         // @ Fail closed with uncached 0 when soft limit leaves <= reserve spare descriptors
         //   (prevents EMFILE accept-spin and transient ceiling=2 collapse during recovery)
         $tight = $open() + 1;
         posix_setrlimit(POSIX_RLIMIT_NOFILE, $tight, $hardLimit);
         $Tight = new Poll($Connections);
         $atTight = $Tight->capacity;
         posix_setrlimit(POSIX_RLIMIT_NOFILE, $open() + 40, $hardLimit);
         $afterTightRecover = $Tight->capacity;

         yield assert(
            assertion: $atTight === 0 && $afterTightRecover >= 30,
            description: "Capacity fails closed with uncached 0 when spare FDs do not exceed reserve and recovers when FDs free up — atTight={$atTight}, recovered={$afterTightRecover}"
         );

         // @ The limit raised back: a cached loop keeps its first measure, a new loop reads the current limit
         $beforeRestore = $open() + 64;
         posix_setrlimit(POSIX_RLIMIT_NOFILE, $beforeRestore, $hardLimit);
         $Cached = new Poll($Connections);
         $firstMeasure = $Cached->capacity;

         posix_setrlimit(POSIX_RLIMIT_NOFILE, $softLimit, $hardLimit);
         $cached = $Cached->capacity;
         $Fresh = new Poll($Connections);
         $fresh = $Fresh->capacity;
         $restored = $rawSoft === 'unlimited' ? PHP_INT_MAX : max(0, $softLimit - $open() - 2);

         yield assert(
            assertion: $cached === $firstMeasure && $fresh === $restored,
            description: "The measure is cached per loop; a new loop reads the current limit — observed cached {$cached} (first {$firstMeasure}), fresh {$fresh} (expected {$restored})"
         );

         // @ Unlimited hard limit: raising soft to POSIX_RLIMIT_INFINITY pins PHP_INT_MAX
         if ($rawHard === 'unlimited' && $rawSoft !== 'unlimited') {
            if (@posix_setrlimit(POSIX_RLIMIT_NOFILE, POSIX_RLIMIT_INFINITY, POSIX_RLIMIT_INFINITY)) {
               $Inf = new Poll($Connections);

               yield assert(
                  assertion: $Inf->capacity === PHP_INT_MAX,
                  description: 'Setting soft RLIMIT_NOFILE to unlimited reports PHP_INT_MAX — observed: ' . $Inf->capacity
               );
               posix_setrlimit(POSIX_RLIMIT_NOFILE, $softLimit, $hardLimit);
            }
         }

         // @ EMFILE (0 spare FDs): measure() detects readable /proc/self/fd and fails
         //   closed with 0 WITHOUT latching 0 into $ceiling (recovers once FDs free up)
         $emfileLimit = $open() + 12;
         $emSetOk = posix_setrlimit(POSIX_RLIMIT_NOFILE, $emfileLimit, $hardLimit);
         $emFillers = [];
         $emReached = false;
         $atEmfile = -1;
         $afterRecover = -1;
         try {
            if ($emSetOk) {
               while (($fh = @fopen('/dev/null', 'r')) !== false) {
                  $emFillers[] = $fh;
                  if (count($emFillers) > 64) {
                     break;
                  }
               }
               $emReached = (@fopen('/dev/null', 'r') === false);
               $EmLoop = new Poll($Connections);
               $atEmfile = $EmLoop->capacity;
            }
         }
         finally {
            foreach ($emFillers as $fh) {
               fclose($fh);
            }
            // ! Restore soft limit BEFORE proc_open() below so child PHP never inherits tiny RLIMIT_NOFILE
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $softLimit, $hardLimit);
         }
         if ($emSetOk && isset($EmLoop)) {
            $afterRecover = $EmLoop->capacity;
         }

         yield assert(
            assertion: $emSetOk && $emReached && $atEmfile === 0 && $afterRecover >= 2,
            description: "At EMFILE (0 spare FDs) Poll::capacity fails closed with 0 and does not latch it — setOk=" . var_export($emSetOk, true) . ", emReached=" . var_export($emReached, true) . ", emfile={$atEmfile}, recovered={$afterRecover}"
         );

         // @ Unreadable procfs/devfd (open_basedir): fails closed to min(1000, max(2, soft - 64))
         if (function_exists('proc_open')) {
            $root = BOOTGLY_ROOT_BASE;
            $code = 'define("BOOTGLY_WORKING_BASE", ' . var_export($root, true) . ');'
               . 'define("BOOTGLY_WORKING_DIR", BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);'
               . 'require BOOTGLY_WORKING_DIR . "autoboot.php";'
               . '$c = new class implements Bootgly\WPI\Connections { public function connect(): bool { return true; } };'
               . '$l = posix_getrlimit();'
               . '$rs = $l["soft openfiles"]; $rh = $l["hard openfiles"];'
               . '$h = $rh === "unlimited" ? POSIX_RLIMIT_INFINITY : $rh;'
               . 'if ($rh === "unlimited" || (is_int($h) && $h >= 2048)) { posix_setrlimit(POSIX_RLIMIT_NOFILE, 2048, $h); }'
               . '$cur = posix_getrlimit()["soft openfiles"];'
               . '$expHigh = is_int($cur) ? min(1000, max(2, $cur - 64)) : PHP_INT_MAX;'
               . '$high = (new Bootgly\WPI\Events\Poll($c))->capacity;'
               . 'posix_setrlimit(POSIX_RLIMIT_NOFILE, 200, $h);'
               . '$low = (new Bootgly\WPI\Events\Poll($c))->capacity;'
               . 'echo json_encode([$high === $expHigh, $high, $expHigh, $low]);';
            $env = getenv();
            unset($env['BOOTGLY_STORAGE_DIR']);
            $Proc = proc_open(
               [PHP_BINARY, '-d', 'open_basedir=' . $root, '-r', $code],
               [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $Pipes,
               null,
               $env
            );
            $fallbackOut = null;
            if (is_resource($Proc)) {
               fclose($Pipes[0]);
               $fallbackOut = json_decode((string) stream_get_contents($Pipes[1]), true);
               fclose($Pipes[1]);
               fclose($Pipes[2]);
               proc_close($Proc);
            }

            yield assert(
               assertion: is_array($fallbackOut) && ($fallbackOut[0] ?? false) === true && ($fallbackOut[3] ?? null) === 136,
               description: 'When /proc/self/fd and /dev/fd are unreadable (open_basedir), Poll::measure() fails closed to min(1000, max(2, soft - 64)) — observed: ' . json_encode($fallbackOut)
            );
         }

         // @ A soft limit above 1 024 + open + reserve: no FD_SETSIZE ceiling holds it back
         $neededAbove = $open() + 1025 + 2;
         $canRaise = $rawHard === 'unlimited' || $hardLimit >= $neededAbove;
         if ($canRaise === false) {
            yield new Assertion(
               description: "The hard RLIMIT_NOFILE ({$hardLimit}) cannot rise to {$neededAbove}: the uncapped limit is not measured"
            )->skip();
         }
         else {
            $above = $rawSoft === 'unlimited'
               ? max(2048, $neededAbove)
               : ($softLimit >= $neededAbove ? $softLimit : min($rawHard === 'unlimited' ? max(2048, $neededAbove) : $hardLimit, max(2048, $neededAbove)));
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $above, $hardLimit);
            $Uncapped = new Poll($Connections);
            $uncapped = $Uncapped->capacity;
            $expected = $above - $open() - 2;

            yield assert(
               assertion: $uncapped === $expected && $uncapped > 1024,
               description: "A soft limit of {$above} lifts capacity past 1024 — expected {$expected}, observed {$uncapped}"
            );
         }
      }
      finally {
         posix_setrlimit(POSIX_RLIMIT_NOFILE, $softLimit, $hardLimit);
      }

      // @ Select's capacity stays its fixed descriptor ceiling
      $Select = new Select($Connections);

      yield assert(
         assertion: $Select->capacity === Select::CAPACITY,
         description: "Select reports its fixed CAPACITY — observed: {$Select->capacity}"
      );
   }
);
