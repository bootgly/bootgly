<?php

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Io\Poll\Context;


/**
 * Past `Select::CAPACITY` (the FD_SETSIZE ceiling `stream_select()` lives
 * under), the Poll loop keeps admitting and dispatching: 1 500 socket pairs
 * are watched, and readiness on an early and on the last one reaches its
 * payload.
 */
return new Test(
   description: 'Poll: admits and dispatches 1 500 descriptors, past Select::CAPACITY',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $count = 1500;

      // ! 2 descriptors per pair, plus the runner's own
      $limits = posix_getrlimit();
      $rawSoft = $limits['soft openfiles'] ?? null;
      $rawHard = $limits['hard openfiles'] ?? null;
      $soft = $rawSoft === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawSoft;
      $hard = $rawHard === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawHard;
      $needed = $count * 2 + 512;
      $raised = false;
      if (is_int($rawSoft) && $rawSoft < $needed && is_int($hard) && ($rawHard === 'unlimited' || $hard >= $needed)) {
         $raised = posix_setrlimit(POSIX_RLIMIT_NOFILE, $needed, $hard);
      }

      $Readers = [];
      $Pairs = [];
      try {
         $available = posix_getrlimit()['soft openfiles'] ?? null;
         if (is_int($available) && $available < $needed) {
            yield new Assertion(
               description: "Host RLIMIT_NOFILE ({$available}) below {$needed}"
            )->skip();

            return;
         }

         $Loop = new Poll($Connections);
         $admitted = 0;
         for ($i = 0; $i < $count; $i++) {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               break;
            }
            $Pairs[$i] = $Pair;
            $Readers[$i] = new class {
               public int $bytes = 0;
               public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
            };
            $admitted += $Loop->add($Pair[0], Poll::EVENT_READ, $Readers[$i]) ? 1 : 0;
         }
         $watched = count((fn () => $this->Watchers)->call((fn () => $this->Kernel)->call($Loop)));

         yield assert(
            assertion: $admitted === $count && $watched === $count && $count > Select::CAPACITY,
            description: "Every descriptor is admitted into the kernel context — observed admitted {$admitted}, watched {$watched}"
         );

         $last = $count - 1;
         fwrite($Pairs[3][1], 'z');
         fwrite($Pairs[$last][1], 'z');
         $Loop->repeat(0.002, function () use ($Readers, $last, $Loop): void {
            if ($Readers[3]->bytes === 1 && $Readers[$last]->bytes === 1) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 1, fn () => $Loop->destroy());
         $Loop->loop();

         $quiet = 0;
         foreach ($Readers as $i => $Reader) {
            if ($i !== 3 && $i !== $last && $Reader->bytes === 0) {
               $quiet++;
            }
         }

         yield assert(
            assertion: $Readers[3]->bytes === 1 && $Readers[$last]->bytes === 1 && $quiet === $count - 2,
            description: "Only the descriptors with data are dispatched, the last one included — observed early {$Readers[3]->bytes}, last {$Readers[$last]->bytes}, quiet {$quiet}"
         );
      }
      finally {
         foreach ($Pairs as $Pair) {
            fclose($Pair[0]);
            fclose($Pair[1]);
         }
         if ($raised && is_int($soft) && is_int($hard)) {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
         }
      }
   }
);
