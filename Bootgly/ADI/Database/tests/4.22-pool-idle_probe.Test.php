<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Database;


use const STREAM_IPPROTO_IP;
use const STREAM_PEEK;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function chr;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function hrtime;
use function is_resource;
use function json_encode;
use function pack;
use function spl_object_id;
use function str_contains;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_recvfrom;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function usleep;
use Fiber;
use ReflectionClassConstant;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\KV;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Events;


/**
 * A server ends the sessions it finds idle — a restart, an idle timeout, a kill — and the pool
 * still held them: each one failed the operation it was lent to. The pool now asks the driver
 * before it lends a session that idled past `Pool::GRACE`: an ended one is torn down and another
 * serves, one that only received an unasked message is kept, and one used a moment ago is lent
 * without the look, so a busy pool pays nothing for it — until any session is lost, which puts
 * every other one under suspicion. The scan that asks runs no caller's code and reads a bounded
 * amount: what died with a session is announced only once the pool call that found it has ended.
 *
 * Idle time is written into the pool's own record, never waited for, and no operation here is meant to
 * expire: a host stalled for less than a minute changes nothing.
 */
return new Test(
   description: 'Pool: a session the server ended while it idled is replaced before it is lent',
   test: function () {
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      if ($Listener === false) {
         throw new RuntimeException('Could not open the listener that counts new dials.');
      }
      $name = (string) stream_socket_get_name($Listener, false);
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);

      // # The half second the manual promises: shorter, a busy pool would pay for looks it does not need
      $grace = (new ReflectionClassConstant(Pool::class, 'GRACE'))->getValue();
      yield assert(
         assertion: $grace === 500_000_000,
         description: 'A session idle for up to half a second is lent without the look: ' . json_encode($grace)
      );

      $Clock = new ReflectionProperty(Pool::class, 'parked');
      // ! Make every idle session `$idled` nanoseconds idle; a negative time keeps it recent
      $Age = static function (Pool $Pool, int $idled = 600_000_000) use ($Clock): void {
         $parked = [];
         foreach ($Pool->idle as $id => $Connection) {
            $parked[$id] = hrtime(true) - $idled;
         }
         $Clock->setValue($Pool, $parked);
      };
      $drain = static function ($peer): string {
         $bytes = '';
         while (($chunk = (string) fread($peer, 65536)) !== '') {
            $bytes = "{$bytes}{$chunk}";
         }

         return $bytes;
      };
      // ! One frame of each protocol
      $PG = static function (string $type, string $payload): string {
         $size = pack('N', strlen($payload) + 4);

         return "{$type}{$size}{$payload}";
      };
      $MY = static function (string $payload, int $sequence): string {
         $size = substr(pack('V', strlen($payload)), 0, 3);
         $id = chr($sequence);

         return "{$size}{$id}{$payload}";
      };
      $answers = [
         'pgsql' => "{$PG('C', "SELECT 0\0")}{$PG('Z', 'I')}",
         'mysql' => $MY("\x00\x00\x00\x02\x00\x00\x00", 1),
         'redis' => "+PONG\r\n"
      ];

      /**
       * Lend and return one session, let the server do `$say` / `$close` while it
       * idles for `$idle`, then ask for the next operation.
       *
       * @return array{kept:bool,dialed:bool,reached:bool,created:int,idle:int,busy:int,error:null|string,Protocol:null|Driver}
       */
      $Run = static function (string $driver, string $say, bool $close, bool $idle = true) use ($Listener, $port, $Age, $drain, $answers): array {
         [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($client, false);
         stream_set_blocking($peer, false);

         $config = [
            'driver' => $driver,
            'host' => '127.0.0.1',
            'port' => $port,
            'timeout' => 60.0,
            'secure' => ['mode' => 'disable'],
            'pool' => ['min' => 0, 'max' => 1],
         ];
         $Database = $driver === 'redis' ? new KV($config) : new SQL($config);
         $Ask = static fn (): Operation => $Database instanceof KV
            ? $Database->command('PING')
            : $Database->query('SELECT 1');
         $Database->Connection->attach($client);

         // @ One operation, so the session is back in `idle`
         $First = $Ask();
         $Database->advance($First);
         $drain($peer);
         fwrite($peer, $answers[$driver]);
         for ($turn = 0; $turn < 50 && $First->finished === false; $turn++) {
            $Database->advance($First);
            usleep(1_000);
         }
         if ($First->error !== null || count($Database->Pool->idle) !== 1) {
            throw new RuntimeException("The {$driver} session did not return to idle: " . json_encode($First->error));
         }

         // @ The server speaks or leaves while it idles
         if ($say !== '') {
            fwrite($peer, $say);
         }
         if ($close) {
            fclose($peer);
         }
         $Age($Database->Pool, $idle ? 600_000_000 : -60_000_000_000);

         $Protocol = $Database->Connection->Protocol;
         $Next = $Ask();
         $idles = count($Database->Pool->idle);
         $busy = count($Database->Pool->busy);
         $Database->advance($Next);
         $kept = is_resource($client);
         $Accepted = @stream_socket_accept($Listener, $kept || $idle === false ? 0.0 : 1.0);
         $result = [
            'kept' => $kept,
            'dialed' => $Accepted !== false,
            'reached' => $close === false && $drain($peer) !== '',
            'created' => $Database->Pool->created,
            'idle' => $idles,
            'busy' => $busy,
            'error' => $Next->error,
            'Protocol' => $Protocol
         ];

         $Database->Connection->disconnect();
         if ($Accepted !== false) {
            fclose($Accepted);
         }
         if ($close === false) {
            fclose($peer);
         }

         return $result;
      };
      $Show = static fn (array $result): string => (string) json_encode(['Protocol' => null] + $result);

      $goodbyes = [
         'pgsql' => $PG('E', "SFATAL\0VFATAL\0C57P05\0Mterminating connection due to idle-session timeout\0\0"),
         'mysql' => $MY("\xFF" . pack('v', 4031) . '#HY000The client was disconnected by the server because of inactivity.', 0),
         'redis' => "-ERR max number of clients reached\r\n"
      ];

      foreach ($goodbyes as $driver => $goodbye) {
         // # Closed, with and without a word; a goodbye ends it before the hang-up arrives
         foreach (['closed silently' => ['', true], 'closed after its goodbye' => [$goodbye, true], 'said goodbye to' => [$goodbye, false]] as $how => [$say, $close]) {
            $result = $Run($driver, $say, $close);
            yield assert(
               assertion: $result['kept'] === false
                  && $result['dialed']
                  && $result['created'] === 1
                  && $result['idle'] === 0
                  && $result['busy'] === 1
                  && $result['error'] === null,
               description: "{$driver}: a session the server {$how} is replaced, and the operation goes to a new one: {$Show($result)}"
            );
         }

         // # Open and silent
         $result = $Run($driver, '', false);
         yield assert(
            assertion: $result['kept'] && $result['dialed'] === false && $result['reached'] && $result['error'] === null,
            description: "{$driver}: a session still open is lent again after any idle time: {$Show($result)}"
         );

         // # Used a moment ago: lent without the look
         $result = $Run($driver, '', true, idle: false);
         yield assert(
            assertion: $result['dialed'] === false && $result['error'] !== null,
            description: "{$driver}: a session used within the grace is not probed: {$Show($result)}"
         );
      }

      // # Messages an idle session receives while it is healthy
      $payload = pack('N', 7) . "jobs\0job-1\0";
      $result = $Run('pgsql', $PG('A', $payload), false);
      $notifications = $result['Protocol']->notifications ?? [];
      yield assert(
         assertion: $result['kept']
            && $result['reached']
            && $result['error'] === null
            && count($notifications) === 1
            && str_contains((string) json_encode($notifications), 'job-1'),
         description: 'pgsql: a NOTIFY received while idle is recorded and the session kept: '
            . $Show($result) . json_encode($notifications)
      );

      $result = $Run('redis', ">2\r\n+invalidate\r\n+key\r\n", false);
      yield assert(
         assertion: $result['kept'] && $result['reached'] && $result['error'] === null,
         description: "redis: a push received while idle leaves the session usable: {$Show($result)}"
      );

      // # Bytes no protocol allows: nothing after them can be read, so the session goes
      foreach (['pgsql' => "A\x00\x00\x00\x01", 'redis' => "?\r\n"] as $driver => $malformed) {
         $result = $Run($driver, $malformed, false);
         yield assert(
            assertion: $result['kept'] === false && $result['dialed'] && $result['error'] === null,
            description: "{$driver}: a session that received a malformed message is replaced: {$Show($result)}"
         );
      }

      // # Every other unasked message PostgreSQL may send
      $unasked = "{$PG('S', "TimeZone\0UTC\0")}{$PG('N', "SNOTICE\0VNOTICE\0C00000\0Mreloaded\0\0")}";
      $result = $Run('pgsql', $unasked, false);
      yield assert(
         assertion: $result['kept']
            && $result['reached']
            && $result['error'] === null
            && ($result['Protocol']->parameters['TimeZone'] ?? null) === 'UTC'
            && count($result['Protocol']->notices ?? []) === 1,
         description: "pgsql: a parameter change and a notice are recorded and the session kept: {$Show($result)}"
      );

      // # An unasked message with the hang-up behind it: the probe reads on
      $pushes = ['pgsql' => $PG('A', $payload), 'redis' => ">2\r\n+invalidate\r\n+key\r\n"];
      foreach ($pushes as $driver => $push) {
         $result = $Run($driver, $push, true);
         yield assert(
            assertion: $result['kept'] === false && $result['dialed'] && $result['error'] === null,
            description: "{$driver}: a session closed behind an unasked message is replaced: {$Show($result)}"
         );
      }

      // # The same behind several reads: the bound leaves room for them
      foreach ($pushes as $driver => $push) {
         $backlog = str_repeat($push, (int) (40_960 / strlen($push)));
         $result = $Run($driver, $backlog, true);
         yield assert(
            assertion: $result['kept'] === false && $result['dialed'] && $result['error'] === null,
            description: "{$driver}: a session closed behind 40 KiB of unasked messages is replaced: {$Show($result)}"
         );
      }

      // ! A pool of two sessions, both over a socketpair and both back in `idle` or lent
      $Pair = static function (string $driver) use ($port): array {
         $config = [
            'driver' => $driver,
            'host' => '127.0.0.1',
            'port' => $port,
            'timeout' => 60.0,
            'secure' => ['mode' => 'disable'],
            'pool' => ['min' => 0, 'max' => 2],
         ];
         $Database = $driver === 'redis' ? new KV($config) : new SQL($config);
         $Connections = [new Connection($Database->Config), new Connection($Database->Config)];
         $peers = [];

         foreach ($Connections as $Connection) {
            [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($client, false);
            stream_set_blocking($peer, false);
            $Connection->attach($client);
            $Database->Pool->attach($Connection);
            $peers[] = $peer;
         }

         return [$Database, $Connections, $peers];
      };
      $Ask = static fn (SQL|KV $Database): Operation => $Database instanceof KV
         ? $Database->command('PING')
         : $Database->query('SELECT 1');
      // @ Answer one operation already handed a session
      $Answer = static function (SQL|KV $Database, Operation $Operation, $peer, string $answer) use ($drain): void {
         $Database->advance($Operation);
         $drain($peer);
         fwrite($peer, $answer);
         for ($turn = 0; $turn < 50 && $Operation->finished === false; $turn++) {
            $Database->advance($Operation);
            usleep(1_000);
         }
      };
      // @ Take the dial the pool made, if any
      $Take = static function () use ($Listener): bool {
         $Accepted = @stream_socket_accept($Listener, 0.5);
         if ($Accepted === false) {
            return false;
         }
         fclose($Accepted);

         return true;
      };

      foreach ($answers as $driver => $answer) {
         // # The connection is reset, not closed: the peer goes with bytes it never read
         $Remote = stream_socket_server('tcp://127.0.0.1:0');
         if ($Remote === false) {
            throw new RuntimeException('Could not open the listener that resets.');
         }
         $client = stream_socket_client('tcp://' . (string) stream_socket_get_name($Remote, false));
         $peer = stream_socket_accept($Remote, 5.0);
         if ($client === false || $peer === false) {
            throw new RuntimeException('Could not open the connection that is reset.');
         }
         stream_set_blocking($client, false);
         stream_set_blocking($peer, false);
         [$Database, $Connections, $peers] = $Pair($driver);
         $Connections[0]->disconnect();
         $Connections[0]->attach($client);
         $One = $Ask($Database);
         $Two = $Ask($Database);
         $Reset = $One->Connection === $Connections[0] ? $One : $Two;
         $Answer($Database, $Reset, $peer, $answer);
         fwrite($client, 'unread');
         fclose($peer);
         $Age($Database->Pool);
         $Next = $Ask($Database);
         $state = json_encode([$Reset->error, $Connections[0]->socket !== null, $Next->error, $Next->Connection === $Connections[0]]);
         yield assert(
            assertion: $Reset->Connection === $Connections[0]
               && $Reset->error === null
               && $Connections[0]->socket === null
               && $Next->error === null
               && $Next->Connection !== $Connections[0],
            description: "{$driver}: a session whose connection was reset is replaced: {$state}"
         );
         $One->Connection?->disconnect();
         $Two->Connection?->disconnect();
         $Next->Connection?->disconnect();
         fclose($Remote);

         // # Both sessions end inside the grace: the first loss puts the other under suspicion
         [$Database, , $peers] = $Pair($driver);
         $First = $Ask($Database);
         $Second = $Ask($Database);
         $Answer($Database, $First, $peers[0], $answer);
         $Answer($Database, $Second, $peers[1], $answer);
         $idle = count($Clock->getValue($Database->Pool));
         fclose($peers[0]);
         fclose($peers[1]);
         $Age($Database->Pool, -60_000_000_000);
         $Lost = $Ask($Database);
         for ($turn = 0; $turn < 50 && $Lost->finished === false; $turn++) {
            $Database->advance($Lost);
         }
         $Next = $Ask($Database);
         $Database->advance($Next);
         $state = json_encode([$idle, $Lost->error, $Next->error, $Database->Pool->created]);
         yield assert(
            assertion: $idle === 2
               && $Lost->error !== null
               && $Next->error === null
               && $Database->Pool->created === 1
               && $Take(),
            description: "{$driver}: after one session is lost, the next is probed however recent: {$state}"
         );
         $Next->Connection?->disconnect();

         // # An idle session still owing an answer: only a hang-up ends it. SQL owes it to a
         //   withdrawn statement; Redis drops that session, but a co-located command may be
         //   written after its session idled
         foreach ([false, true] as $close) {
            [$Database, $Connections, $peers] = $Pair($driver);
            $Session = $Connections[0];
            $One = $Ask($Database);
            $Two = $Ask($Database);
            if ($driver === 'redis') {
               $Owed = $Ask($Database);
               $Answer($Database, $One, $peers[0], $answer);
               $Database->advance($Owed);
            }
            else {
               $Database->advance($One);
               $Database->Pool->withdraw($One);
            }
            $drain($peers[0]);
            $idle = isset($Database->Pool->idle[spl_object_id($Session)]) && $Two->Connection === $Connections[1];
            if ($close) {
               fclose($peers[0]);
            }
            $Age($Database->Pool);
            $Next = $Ask($Database);
            $open = $Session->socket !== null;
            $lent = $Next->Connection === $Session;
            $state = json_encode([$idle, $open, $lent, $Next->error, $Database->Pool->created]);
            $how = $close ? 'closed by the server is torn down' : 'still open is lent';
            yield assert(
               assertion: $idle && $Next->error === null && $open === ($close === false) && $lent === ($close === false),
               description: "{$driver}: an idle session owing an answer {$how}: {$state}"
            );
            $Session->disconnect();
            $Connections[1]->disconnect();
            $Next->Connection?->disconnect();
         }
      }

      // # The dead session carries a sibling's work while a BEGIN is parked: settling it promotes
      //   nobody mid-scan, so the next session is lent once — never to the BEGIN and to this caller
      [$Database, $Connections, $peers] = $Pair('pgsql');
      $One = $Database->query('SELECT 1');
      $Two = $Database->query('SELECT 1');
      $Sibling = $Database->query('SELECT 1');
      $Dropped = $Database->query('SELECT 1');
      $Answer($Database, $One, $peers[0], $answers['pgsql']);
      $Answer($Database, $Two, $peers[1], $answers['pgsql']);
      $Begin = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
      $Begin->lock = true;
      $Database->Pool->assign($Begin);
      $parked = count($Database->Pool->pending) === 1 && count($Database->Pool->idle) === 2;
      $Database->advance($Sibling);
      $drain($peers[0]);
      fclose($peers[0]);
      unset($Dropped);
      gc_collect_cycles();
      $Age($Database->Pool);
      $Next = $Database->query('SELECT 1');
      $state = json_encode([
         $parked, $Begin->state->name, $Sibling->error, $Next->error, $Database->Pool->created, count($Database->Pool->pending)
      ]);
      yield assert(
         assertion: $parked
            && $Next->Connection === $Connections[1]
            && $Begin->Connection !== $Connections[1]
            && $Sibling->error !== null
            && $Next->error === null
            && $Database->Pool->created === 1,
         description: "pgsql: a session is lent once when a dead one is settled while a BEGIN is parked: {$state}"
      );
      // @ The BEGIN is served when the caller returns the session
      $Answer($Database, $Next, $peers[1], $answers['pgsql']);
      yield assert(
         assertion: $Next->error === null && $Begin->Connection !== null && $Database->Pool->pending === [],
         description: "pgsql: the parked BEGIN is served by the next release: {$Begin->state->name}"
      );

      foreach ($answers as $driver => $answer) {
         // # The idle time is recorded by every release, not by the first
         [$Database, $Connections, $peers] = $Pair($driver);
         $First = $Ask($Database);
         $Answer($Database, $First, $peers[0], $answer);
         $Age($Database->Pool, -60_000_000_000);
         $Other = $Ask($Database);
         $Again = $Ask($Database);
         $Clock->setValue($Database->Pool, [spl_object_id($Connections[0]) => 1]);
         $Answer($Database, $Again, $peers[0], $answer);
         $recorded = $Clock->getValue($Database->Pool)[spl_object_id($Connections[0])] ?? 0;
         yield assert(
            assertion: $Again->Connection === $Connections[0] && $Again->error === null && $recorded > 1,
            description: "{$driver}: a release renews the idle time: " . json_encode([$Again->error, $recorded])
         );
         $Other->Connection?->disconnect();
         $Connections[0]->disconnect();

         // # Two sessions ended: one request replaces both, a BEGIN included
         [$Database, $Connections, $peers] = $Pair($driver);
         $One = $Ask($Database);
         $Two = $Ask($Database);
         $Answer($Database, $One, $peers[0], $answer);
         $Answer($Database, $Two, $peers[1], $answer);
         fclose($peers[0]);
         fclose($peers[1]);
         $Age($Database->Pool);
         if ($driver === 'redis') {
            $Next = $Ask($Database);
         }
         else {
            $Next = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
            $Next->lock = true;
            $Database->Pool->assign($Next);
         }
         $state = json_encode([$Next->state->name, $Next->error, $Database->Pool->created, count($Database->Pool->idle)]);
         yield assert(
            assertion: $Connections[0]->socket === null
               && $Connections[1]->socket === null
               && $Next->Connection !== null
               && $Next->error === null
               && $Database->Pool->created === 1
               && $Database->Pool->idle === [],
            description: "{$driver}: every ended session one request meets is replaced: {$state}"
         );

         // # A sibling's answer that arrived while the session idled stays the sibling's; when the
         //   server closed the session, a sibling not written yet fails and never drives a new socket
         foreach ([false, true] as $close) {
            [$Database, $Connections, $peers] = $Pair($driver);
            $One = $Ask($Database);
            $Two = $Ask($Database);
            $Sibling = $Ask($Database);
            $Answer($Database, $One, $peers[0], $answer);
            if ($close) {
               fclose($peers[0]);
            }
            else {
               $Database->advance($Sibling);
               $drain($peers[0]);
               fwrite($peers[0], $answer);
            }
            $Age($Database->Pool);
            $Next = $Ask($Database);
            $Database->advance($Sibling);
            $state = json_encode([$Sibling->state->name, $Sibling->error, $Next->error, count($Database->Pool->idle)]);
            yield assert(
               assertion: $close
                  ? $Sibling->error !== null && $Next->error === null && $Database->Pool->idle === []
                  : $Sibling->finished && $Sibling->error === null && $Next->Connection === $Connections[0],
               description: $close
                  ? "{$driver}: an unwritten sibling of an ended session fails, and only it: {$state}"
                  : "{$driver}: an answer that waited unread reaches its sibling: {$state}"
            );
            $Two->Connection?->disconnect();
            $Next->Connection?->disconnect();
         }

         // # A sibling already written fails as any in-flight operation does: it may have run. Its
         //   awaiter wakes once the caller holds its session, never inside the scan
         [$Database, $Connections, $peers] = $Pair($driver);
         $One = $Ask($Database);
         $Two = $Ask($Database);
         $Sibling = $Ask($Database);
         $Answer($Database, $One, $peers[0], $answer);
         $Answer($Database, $Two, $peers[1], $answer);
         $Database->advance($Sibling);
         $drain($peers[0]);
         fclose($peers[0]);
         $Age($Database->Pool);
         $held = null;
         $Pool = $Database->Pool;
         $id = spl_object_id($Connections[1]);
         $Sibling->Waker = static function () use ($Pool, $id, &$held): void {
            $held = isset($Pool->busy[$id]);
         };
         $Next = $Ask($Database);
         $name = ['pgsql' => 'PostgreSQL', 'mysql' => 'MySQL', 'redis' => 'Redis'][$driver];
         yield assert(
            assertion: $Sibling->error === "{$name} socket closed."
               && $held === true
               && $Next->Connection === $Connections[1]
               && $Next->error === null,
            description: "{$driver}: a written sibling reads the error of a lost connection, after the scan: " . json_encode([$Sibling->error, $held])
         );
         $Connections[1]->disconnect();

         // # Three siblings die with it: each has ended before the first one's awaiter wakes, so
         //   nothing that one does changes how
         [$Database, $Connections, $peers] = $Pair($driver);
         $One = $Ask($Database);
         $Two = $Ask($Database);
         $Siblings = [$Ask($Database), $Ask($Database), $Ask($Database), $Ask($Database)];
         $owners = [];
         foreach ($Siblings as $Sibling) {
            $owners[] = $Sibling->Connection === $Connections[0];
         }
         // ! Only the ones handed the first session; MySQL sends one of them, the others all
         $Doomed = [];
         foreach ($Siblings as $index => $Sibling) {
            $owners[$index] && $Doomed[] = $Sibling;
         }
         while (count($Doomed) < 3) {
            $Sibling = $Ask($Database);
            $Sibling->Connection === $Connections[0] && $Doomed[] = $Sibling;
            $Siblings[] = $Sibling;
         }
         $Answer($Database, $One, $peers[0], $answer);
         $Answer($Database, $Two, $peers[1], $answer);
         foreach ($Doomed as $Sibling) {
            $Database->advance($Sibling);
         }
         $drain($peers[0]);
         fclose($peers[0]);
         $Age($Database->Pool);
         $Doomed[0]->Waker = static function () use ($Database, $Doomed): void {
            $Database->Pool->withdraw($Doomed[1]);
            $Database->advance($Doomed[2]);
         };
         $Next = $Ask($Database);
         $errors = [$Doomed[0]->error, $Doomed[1]->error, $Doomed[2]->error];
         yield assert(
            assertion: $errors === ["{$name} socket closed.", "{$name} socket closed.", "{$name} socket closed."]
               && $Next->error === null,
            description: "{$driver}: siblings that die together end once each, before any of them is announced: " . json_encode($errors)
         );
         $Connections[1]->disconnect();
         $Next->Connection?->disconnect();

         // # Two sessions die, each with a statement sent: the first one's awaiter advances the other,
         //   which reads that its connection was lost — not that it was never sent
         [$Database, $Connections, $peers] = $Pair($driver);
         $Ones = [$Ask($Database), $Ask($Database)];
         $Sent = [];
         $Kept = [];
         while (count($Sent) < 2) {
            $Sibling = $Ask($Database);
            $index = $Sibling->Connection === $Connections[0] ? 0 : 1;
            isset($Sent[$index]) ? $Kept[] = $Sibling : $Sent[$index] = $Sibling;
         }
         foreach ([0, 1] as $index) {
            $Answer($Database, $Ones[$index], $peers[$index], $answer);
            $Database->advance($Sent[$index]);
            $drain($peers[$index]);
            fclose($peers[$index]);
         }
         $Age($Database->Pool);
         $Sent[0]->Waker = static function () use ($Database, $Sent): void {
            $Database->advance($Sent[1]);
         };
         $Next = $Ask($Database);
         $errors = [$Sent[0]->error, $Sent[1]->error];
         yield assert(
            assertion: $errors === ["{$name} socket closed.", "{$name} socket closed."] && $Next->error === null,
            description: "{$driver}: statements sent on two ended sessions read the loss of theirs: " . json_encode($errors)
         );
         $Next->Connection?->disconnect();

         // # An awaiter that never comes back — it throws, or its Fiber is destroyed while suspended:
         //   the operation being assigned never reaches its caller, so the connection it was handed
         //   goes with it, and the other sibling's awaiter wakes all the same
         foreach (['throws', 'is destroyed'] as $how) {
            [$Database, $Connections, $peers] = $Pair($driver);
            $One = $Ask($Database);
            $Two = $Ask($Database);
            $Doomed = [];
            $Kept = [];
            while (count($Doomed) < 2) {
               $Sibling = $Ask($Database);
               $Sibling->Connection === $Connections[0] ? $Doomed[] = $Sibling : $Kept[] = $Sibling;
            }
            $Answer($Database, $One, $peers[0], $answer);
            $Database->advance($Doomed[0]);
            $Database->advance($Doomed[1]);
            $drain($peers[0]);
            fclose($peers[0]);
            $Age($Database->Pool);
            $Doomed[0]->Waker = static function () use ($how): void {
               if ($how === 'throws') {
                  throw new RuntimeException('The awaiter failed.');
               }
               Fiber::suspend();
            };
            $woken = 0;
            $Doomed[1]->Waker = static function () use (&$woken): void {
               $woken++;
            };
            $thrown = null;
            $Fiber = new Fiber(static fn () => $Ask($Database));
            try {
               $Fiber->start();
            }
            catch (RuntimeException $Exception) {
               $thrown = $Exception->getMessage();
            }
            unset($Fiber);
            gc_collect_cycles();
            $Pool = $Database->Pool;
            $books = [$Pool->created, count($Pool->busy), count($Pool->pending)];
            $told = $Doomed[1]->error !== null && $woken === 1;
            $Next = $Ask($Database);
            $state = json_encode([$thrown, $books, $told, $woken, $Next->error]);
            yield assert(
               assertion: $thrown === ($how === 'throws' ? 'The awaiter failed.' : null)
                  && $books === [1, 1, 0]
                  && $told
                  && $woken === 1
                  && $Next->error === null,
               description: "{$driver}: an awaiter that {$how} leaves no slot behind: {$state}"
            );
            $Connections[1]->disconnect();
            $Next->Connection?->disconnect();
         }
      }

      foreach ($pushes as $driver => $push) {
         // # A message cut in two: the first half waits in the driver's own decoder
         [$Database, $Connections, $peers] = $Pair($driver);
         $One = $Ask($Database);
         $Two = $Ask($Database);
         $Answer($Database, $One, $peers[0], $answers[$driver]);
         fwrite($peers[0], substr($push, 0, 9));
         $Age($Database->Pool);
         $Next = $Ask($Database);
         $rest = substr($push, 9);
         $Answer($Database, $Next, $peers[0], "{$rest}{$answers[$driver]}");
         yield assert(
            assertion: $Next->Connection === $Connections[0] && $Next->finished && $Next->error === null,
            description: "{$driver}: a message cut in two is completed by the next reader: " . json_encode([$Next->state->name, $Next->error])
         );
         $Two->Connection?->disconnect();
         $Connections[0]->disconnect();

         // # A backlog: the probe takes a bounded part, and the next reader the rest
         [$Database, $Connections, $peers] = $Pair($driver);
         $One = $Ask($Database);
         $Two = $Ask($Database);
         $Answer($Database, $One, $peers[0], $answers[$driver]);
         $backlog = str_repeat($push, 4_000);
         $written = fwrite($peers[0], $backlog);
         $Age($Database->Pool);
         $Next = $Ask($Database);
         /** @var resource $socket */
         $socket = $Connections[0]->socket;
         $left = (string) @stream_socket_recvfrom($socket, 1, STREAM_PEEK) !== '';
         $Answer($Database, $Next, $peers[0], $answers[$driver]);
         yield assert(
            assertion: $written === strlen($backlog)
               && $left
               && $Next->Connection === $Connections[0]
               && $Next->finished
               && $Next->error === null,
            description: "{$driver}: a backlog never holds the caller: " . json_encode([$written, $left, $Next->state->name, $Next->error])
         );
         $Two->Connection?->disconnect();
         $Connections[0]->disconnect();
      }

      // # A session passed over is looked at once per grace, not by every request
      [$Database, $Connections, $peers] = $Pair('pgsql');
      $One = $Database->query('SELECT 1');
      $Two = $Database->query('SELECT 1');
      $Database->advance($One);
      $Database->Pool->withdraw($One);
      $Answer($Database, $Two, $peers[1], $answers['pgsql']);
      $Age($Database->Pool);
      $id = spl_object_id($Connections[0]);
      $before = $Clock->getValue($Database->Pool)[$id];
      $Next = $Database->query('SELECT 1');
      $after = $Clock->getValue($Database->Pool)[$id];
      yield assert(
         assertion: $Next->Connection === $Connections[1]
            && isset($Database->Pool->idle[$id])
            && $after - $before >= 600_000_000,
         description: 'pgsql: a detached session passed over is not probed again within the grace: ' . json_encode($after - $before)
      );

      // # A batch half written on an idle session: what the server answers early is not a goodbye, and
      //   when the server closed the session its awaiter wakes after the scan too
      foreach ([['pgsql', false], ['pgsql', true], ['redis', true]] as [$driver, $close]) {
         [$Database, $Connections, $peers] = $Pair($driver);
         $One = $Ask($Database);
         $Two = $Ask($Database);
         $large = str_repeat('x', 4_000_000);
         $Sibling = $Database instanceof KV
            ? $Database->command('SET', ['k', $large])
            : $Database->query('SELECT $1::text', [$large]);
         $Answer($Database, $One, $peers[0], $answers[$driver]);
         $Answer($Database, $Two, $peers[1], $answers[$driver]);
         $Database->advance($Sibling);
         $Pool = $Database->Pool;
         $writing = $Sibling->write !== '' && isset($Pool->idle[spl_object_id($Connections[0])]);
         if ($close) {
            $drain($peers[0]);
            fclose($peers[0]);
         }
         else {
            fwrite($peers[0], $PG('1', ''));
         }
         $Age($Pool);
         $held = null;
         $id = spl_object_id($Connections[1]);
         $Sibling->Waker = static function () use ($Pool, $id, &$held): void {
            $held = isset($Pool->busy[$id]);
         };
         $Next = $Ask($Database);
         $name = $driver === 'redis' ? 'Redis' : 'PostgreSQL';
         $state = json_encode([$writing, $Sibling->state->name, $Sibling->error, $held, $Next->error]);
         yield assert(
            assertion: $writing
               && $Next->error === null
               && ($close
                  ? $Sibling->error === "{$name} socket closed." && $held === true && $Next->Connection === $Connections[1]
                  : $Sibling->finished === false && $Next->Connection === $Connections[0]),
            description: "{$driver}: a sibling halfway through its batch " . ($close ? 'fails with its session, after the scan' : 'keeps its session') . ": {$state}"
         );
         $Connections[1]->disconnect();
         $Connections[0]->disconnect();
      }

      // # A listener that uses the pool while an ended session is replaced: it runs once the caller
      //   holds its session, so they never share one — and only for the operation somebody ran
      $Listen = static function (callable $Do): array {
         $Heard = (object) ['SQL' => []];
         $Handler = static function ($Emission) use ($Heard, $Do): void {
            $Heard->SQL[] = $Emission->payload[0]->SQL;
            count($Heard->SQL) === 1 && $Do();
         };
         Emitter::$Instance->listen(Events::Failed, $Handler);

         return [$Heard, $Handler];
      };
      foreach (['pgsql', 'mysql'] as $driver) {
         [$Database, $Connections, $peers] = $Pair($driver);
         $One = $Database->query('SELECT 1');
         $Two = $Database->query('SELECT 1');
         $Sibling = $Database->query('SELECT 2');
         $Answer($Database, $One, $peers[0], $answers[$driver]);
         $Answer($Database, $Two, $peers[1], $answers[$driver]);
         $Database->advance($Sibling);
         $drain($peers[0]);
         fclose($peers[0]);
         $Age($Database->Pool);
         $Begin = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
         $Begin->lock = true;
         [$Heard, $Handler] = $Listen(static fn () => $Database->Pool->assign($Begin));
         try {
            $Next = $Database->query('INSERT INTO t VALUES (1)');
         }
         finally {
            Emitter::$Instance->forget(Events::Failed, $Handler);
         }
         $state = json_encode([$Heard->SQL, $Next->error, $Begin->state->name, $Database->Pool->created]);
         yield assert(
            assertion: $Heard->SQL === ['SELECT 2']
               && $Next->Connection === $Connections[1]
               && $Begin->Connection !== null
               && $Begin->Connection !== $Next->Connection,
            description: "{$driver}: a listener's transaction never holds the caller's session: {$state}"
         );
      }

      // # The operation being assigned is still parked while the scan runs: an ended session that owed
      //   a withdrawn answer announces nothing, so no listener gets that operation promoted meanwhile
      [$Database, $Connections, $peers] = $Pair('pgsql');
      $One = $Database->query('SELECT 1');
      $Two = $Database->query('SELECT 1');
      $Claimant = $Database->query('SELECT 1');
      $Database->advance($One);
      $Database->advance($Two);
      $Database->Pool->withdraw($One);
      $drain($peers[0]);
      $drain($peers[1]);
      $Begin = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
      $Begin->lock = true;
      $Database->Pool->assign($Begin);
      $parked = $Begin->state->name;
      unset($Claimant);
      gc_collect_cycles();
      fclose($peers[0]);
      $Age($Database->Pool);
      [$Heard, $Handler] = $Listen(static fn () => $Answer($Database, $Two, $peers[1], $answers['pgsql']));
      try {
         $Database->advance($Begin);
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
      }
      $wire = $drain($peers[1]);
      $state = json_encode([$parked, $Heard->SQL, $Begin->state->name, $Begin->error, $wire]);
      yield assert(
         assertion: $parked === 'Pending'
            && $Connections[0]->socket === null
            && $Heard->SQL === []
            && $Begin->error === null
            && str_contains($wire, 'BEGIN') === false,
         description: "pgsql: a parked BEGIN is not sent behind the scan that serves it: {$state}"
      );

      // # No room for the caller either — the withdrawn statement keeps its slot and a transaction
      //   holds the other session: the caller parks, and the sibling still fails at once. When its
      //   awaiter throws, the caller leaves the queue: nobody would wait for what it runs later
      foreach ([false, true] as $throws) {
         [$Database, $Connections, $peers] = $Pair('pgsql');
         $One = $Database->query('SELECT 1');
         $Begin = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
         $Begin->lock = true;
         $Database->Pool->assign($Begin);
         $Sibling = $Database->query('SELECT 2');
         $Database->advance($One);
         $Database->Pool->withdraw($One);
         $Database->advance($Sibling);
         $drain($peers[0]);
         fclose($peers[0]);
         $Age($Database->Pool);
         if ($throws) {
            $Sibling->Waker = static function (): void {
               throw new RuntimeException('The awaiter failed.');
            };
         }
         $Next = new SQL\Operation(null, 'SELECT 3', timeout: 60.0);
         $thrown = null;
         try {
            $Database->Pool->assign($Next);
         }
         catch (RuntimeException $Exception) {
            $thrown = $Exception->getMessage();
         }
         $parked = count($Database->Pool->pending);
         $state = json_encode([$Sibling->error, $Next->state->name, $Next->error, $thrown, $parked]);
         yield assert(
            assertion: $Sibling->error === 'PostgreSQL socket closed.'
               && ($throws
                  ? $thrown === 'The awaiter failed.' && $Next->error !== null && $parked === 0
                  : $thrown === null && $Next->state->name === 'Pending' && $Next->error === null && $parked === 1),
            description: 'pgsql: a sibling of an ended session fails although the caller parks'
               . ($throws ? ', which leaves the queue when its awaiter throws' : '') . ": {$state}"
         );
      }

      // # A driver with no server keeps its connection — and its data
      $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
      $Database->await($Database->query('CREATE TABLE kept (value INTEGER)'));
      $Age($Database->Pool);
      $Protocol = $Database->Connection->Protocol;
      $Insert = $Database->await($Database->query('INSERT INTO kept VALUES (1)'));
      yield assert(
         assertion: $Insert->error === null
            && $Protocol !== null
            && $Protocol->probe()
            && $Database->Connection->Protocol === $Protocol,
         description: 'sqlite: an in-memory database survives any idle time: ' . json_encode($Insert->error)
      );

      fclose($Listener);
   }
);
