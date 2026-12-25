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
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as Endpoint_Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;


/**
 * A full worker takes a slot back from a client that stalls or idles. A request
 * head that has arrived in part is neither for 2 s, and stalled after them.
 * Over TLS the part may sit inside a record that has not ended, which OpenSSL
 * does not hand over: the connection then looks as old as its last answer.
 *
 * - The verdict (`Connection::probe()`) for each kind of connection, with a
 *   clock of the spec's own: a head inside a record is judged as a plain one,
 *   and every other kind as it was — an idle one, a silent one, one whose
 *   answer is still going out, a body, HTTP/2, and raw TCP, which has no head.
 * - What dates that part (`Packages::reading()`): the read that finds it, and
 *   none of the later ones, however many bytes follow, until the record ends.
 *   A socket with nothing to read answers a read as OpenSSL does then. The
 *   read that ends a deferral, of a socket nothing says is ready, dates none:
 *   it only releases the request pipelined behind it.
 */
return new Test(
   description: 'Reclaim: over TLS, a request head inside a record that has not ended keeps its slot for 2 s, as a plain one does, and no longer',
   test: new Assertions(Case: function (): Generator {
      $Event = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $Decoder = TCP_Server_CLI::$Decoder;
      $Decoders = TCP_Server_CLI::$Decoders;
      $segments = Display::$segments;
      $idle = TCP_Server_CLI::$connectionIdleTimeout;
      $GetCarrying = Closure::bind(static fn (): array => Connections::$Carrying, null, Connections::class);
      $SetCarrying = Closure::bind(static function (array $Carrying): void {
         Connections::$Carrying = $Carrying;
      }, null, Connections::class);
      $GetTorn = Closure::bind(static fn (): null|WeakMap => Packages::$Torn, null, Packages::class);
      $SetTorn = Closure::bind(static function (null|WeakMap $Torn): void {
         Packages::$Torn = $Torn;
      }, null, Packages::class);
      $SavedCarrying = $GetCarrying();
      $SavedTorn = $GetTorn();
      $Pairs = [];
      $Opened = [];

      // ! A protocol whose request never ends
      $Head = new class implements Decoder {
         public function decode (Endpoint_Packages $Package, string $buffer, int $size): States
         {
            $Package->consumed = 0;

            return States::Incomplete;
         }
      };
      /** @param array<string,mixed> $state */
      $Open = static function (array $state) use (&$Pairs, &$Opened): Connection {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open a socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         $Pairs[] = $Pair;
         $Connection = new Connection($Pair[0], '127.0.0.1', 40_000 + count($Pairs));
         $Opened[] = $Connection;
         Closure::bind(function () use ($state): void {
            foreach ($state as $property => $value) {
               if ($property === 'tornAt') {
                  self::$Torn ??= new WeakMap;
                  self::$Torn[$this] = $value;
                  continue;
               }
               $this->{$property} = $value;
            }
         }, $Connection, Packages::class)();

         return $Connection;
      };

      try {
         Display::show(Display::NONE);
         TCP_Server_CLI::$Decoders = [];
         // ! No idle timer: without a loop it arms this process's SIGALRM, which
         //   nothing handles here — the runner would die a second later
         TCP_Server_CLI::$connectionIdleTimeout = 0;

         // @@ The verdict
         // ! A minute of life, the last answer or read long ago; the reclaim's age is 2 s
         $now = 1_000_000;
         $answered = ['started' => $now - 60, 'startedNS' => 1, 'writes' => 3, 'expiredWrites' => 3, 'used' => $now - 50];
         $silent = ['started' => $now - 60, 'startedNS' => 1, 'writes' => 0, 'expiredWrites' => 0];
         $torn = static fn (int $age): array => ['encrypted' => true, 'expired' => true, 'tornAt' => $now - $age];
         $Judge = Closure::bind(static fn (): Closure => Connection::probe(), null, Connection::class)();
         /** @param array<string,mixed> $state */
         $Score = static function (array $state, null|Decoder $Protocol = null) use ($Open, $Judge, $Head, $now): string {
            TCP_Server_CLI::$Decoder = $Protocol ?? $Head;
            $score = $Judge($Open($state), $now, 60_000_000_001, 2);

            // :
            return match (true) {
               $score < 0 => 'stalled for ' . ($now + $score + 1) . ' s',
               $score > 0 => 'idle for ' . ($now - $score + 1) . ' s',
               default => 'spared',
            };
         };
         // ! The two states of an HTTP/2 connection and of a body live in a decoder of the connection
         $Own = clone $Head;
         $Verdicts = [
            'plain head, 1 s' => $Score([...$answered, 'carry' => 'GET', 'carryStarted' => $now - 1]),
            'plain head, 2 s' => $Score([...$answered, 'carry' => 'GET', 'carryStarted' => $now - 2]),
            'answered, a head in a record, 1 s' => $Score([...$answered, ...$torn(1)]),
            'answered, a head in a record, 2 s' => $Score([...$answered, ...$torn(2)]),
            'never answered, a head in a record, 1 s' => $Score([...$silent, ...$torn(1)]),
            'never answered, a head in a record, 2 s' => $Score([...$silent, ...$torn(2)]),
            // # The sweep notices earlier bytes and dates them now: that is not the head
            'never answered, a head in a record, 3 s, swept since' => $Score([...$silent, ...$torn(3), 'readAt' => $now - 1]),
            // # Every other kind
            'idle' => $Score($answered),
            'idle over TLS' => $Score([...$answered, 'encrypted' => true]),
            'idle over TLS, a date left behind' => $Score([...$answered, 'encrypted' => true, 'tornAt' => $now - 1]),
            'silent' => $Score($silent),
            'silent over TLS' => $Score([...$silent, 'encrypted' => true]),
            'a head in a record behind an answer going out' => $Score([...$answered, ...$torn(9), 'pendingBuffer' => 'x', 'pendingSince' => $now]),
            'a head in a record behind an answer nobody reads' => $Score([...$answered, ...$torn(1), 'pendingBuffer' => 'x', 'pendingSince' => $now - 7]),
            'HTTP/2 idle, part of a record here' => $Score([
               ...$answered, ...$torn(1), 'Decoder' => $Own, 'ReclaimableDecoder' => $Own, 'reclaimIdle' => true, 'readAt' => $now - 50,
            ]),
            'HTTP/2 idle, part of a record here, 2 s' => $Score([
               ...$answered, ...$torn(2), 'Decoder' => $Own, 'ReclaimableDecoder' => $Own, 'reclaimIdle' => true, 'readAt' => $now - 50,
            ]),
            'a body that stalls, part of a record here' => $Score([
               ...$answered, ...$torn(1), 'Decoder' => $Own, 'ReclaimableDecoder' => $Own, 'readAt' => $now - 5,
            ]),
            'a deferred answer, part of a record here' => $Score([...$answered, ...$torn(9), 'Decoder' => $Own]),
         ];
         // # No protocol: bytes, not heads
         TCP_Server_CLI::$Decoder = null;
         $Raw = $Open([...$answered, ...$torn(1)]);
         $score = $Judge($Raw, $now, 60_000_000_001, 2);
         $Verdicts['raw TCP over TLS, part of a record here'] = $score > 0 ? 'idle for ' . ($now - $score + 1) . ' s' : "score {$score}";

         // @@ The date
         TCP_Server_CLI::$Decoder = $Head;
         $Tell = Closure::bind(static fn (Packages $Package): array => [$Package->expired, Packages::$Torn[$Package] ?? null], null, Packages::class);
         $Date = Closure::bind(static function (Packages $Package, int $second): void {
            Packages::$Torn[$Package] = $second;
         }, null, Packages::class);
         $Dates = [];
         foreach (['TLS' => true, 'plain' => false] as $transport => $encrypted) {
            $Connection = $Open(['encrypted' => $encrypted]);
            [$Socket, $Client] = $Pairs[array_key_last($Pairs)];
            $before = time();
            $Connection->reading($Socket);
            [$here, $first] = $Tell($Connection);
            // ! Dated by hand, to see whether a later read moves it
            $encrypted && $Date($Connection, 7);
            $Connection->reading($Socket);
            $Connection->reading($Socket);
            [, $later] = $Tell($Connection);
            fwrite($Client, 'GET /');
            $Connection->reading($Socket);
            $ended = $Tell($Connection);
            // ! That request is over: a head still held has a date of its own (`carryStarted`)
            Closure::bind(function (): void {
               $this->carry = '';
            }, $Connection, Packages::class)();
            $Connection->reading($Socket);
            [$again, $next] = $Tell($Connection);
            $Dates[$transport] = [
               'part of a record is here' => $here,
               'dated by the read that finds it' => $first >= $before && $first <= time(),
               'then' => $later,
               'here once it ended, and its date' => $ended,
               'here with the next one' => $again,
               'which has a date of its own' => $next >= $before && $next <= time(),
            ];
         }
         // # A request held behind a deferred one: the read that releases it, once the
         //   deferral is over, and one of a ready socket while it is not
         $Held = [];
         foreach (['released' => null, 'still held' => $Own] as $when => $Holder) {
            $Connection = $Open(['encrypted' => true, 'carry' => 'GET /', 'Decoder' => $Holder]);
            [$Socket] = $Pairs[array_key_last($Pairs)];
            $Connection->reading($Socket);
            [$here, $date] = $Tell($Connection);
            $Held[$when] = [$here, $date !== null];
         }

         // @@ TCP-115: scan() enforces the 5 s head-read deadline on an encrypted
         //    protocol connection with a torn/data-less TLS record and no decoder,
         //    never on raw TCP or active decoders, and clears stale pre-answer
         //    KeyUpdate torn state when a stateful decoder (`Decoder_Holding`) ends.
         $Scan = Closure::bind(static fn (): Closure => Connection::scan(), null, Connection::class)();
         TCP_Server_CLI::$Decoder = $Head;
         $DeferConn = $Open([...$answered, 'encrypted' => true]);
         $DeferConn->Decoder = new Decoder_Holding;
         Closure::bind(function () use ($now): void {
            $this->expired = true;
            self::$Torn ??= new WeakMap;
            self::$Torn[$this] = $now - 6;
         }, $DeferConn, Packages::class)();
         $scanDuringDefer = $Scan($DeferConn, $now, true);
         $DeferConn->Decoder = null;
         $deferTornCleared = $GetTorn() === null || isSet($GetTorn()[$DeferConn]) === false;
         $scanAfterDefer = $Scan($DeferConn, $now, true);

         // R2-F1: clearing `$Decoder = null` on a connection with latched `$Torn`
         // and `$expired === false` (bytes cleared `$expired` on a reclaimable
         // decoder) still unsets `$Torn` and resets `$Torn = null`.
         $LatchedDecConn = $Open([...$answered, 'encrypted' => true]);
         $LatchedDecConn->Decoder = new Decoder_Holding;
         Closure::bind(function () use ($now): void {
            $this->expired = false;
            self::$Torn ??= new WeakMap;
            self::$Torn[$this] = $now - 6;
         }, $LatchedDecConn, Packages::class)();
         $LatchedDecConn->Decoder = null;
         $latchedClearedWithoutExpired = $GetTorn() === null || isSet($GetTorn()[$LatchedDecConn]) === false;

         $TornScan = [
            'protocol TLS torn, 4 s' => $Scan($Open([...$answered, ...$torn(4)]), $now, true),
            'protocol TLS torn, 5 s' => $Scan($Open([...$answered, ...$torn(5)]), $now, true),
            'active decoder TLS torn, 10 s' => $Scan($Open([...$answered, ...$torn(10), 'Decoder' => $Own]), $now, true),
            'defer KeyUpdate during defer' => $scanDuringDefer,
            'defer KeyUpdate cleared on Decoder = null' => $scanAfterDefer,
            'defer KeyUpdate cleared $Torn' => $deferTornCleared,
            'latched $Torn cleared on Decoder = null even when expired=false' => $latchedClearedWithoutExpired,
         ];
         TCP_Server_CLI::$Decoder = null;
         $TornScan['raw TCP TLS torn, 10 s'] = $Scan($Open([...$answered, ...$torn(10)]), $now, true);

         // @@ TCP-115: Connections::$Carrying enrollment & drop/release cleanup,
         //    plus Packages::$Torn reset to null when empty.
         $SetCarrying([]);
         $SetTorn(null);
         $Release = Closure::bind(static function (Packages $Package): void {
            $Package->release();
         }, null, Packages::class);

         // 1) Protocol TLS torn enrolls in $Carrying; complete read drops & resets $Torn to null
         TCP_Server_CLI::$Decoder = $Head;
         $CarryProto = $Open(['encrypted' => true]);
         [$CarrySock, $CarryPeer] = $Pairs[array_key_last($Pairs)];
         $CarryProto->reading($CarrySock);
         $protoEnrolled = isSet($GetCarrying()[spl_object_id($CarryProto)]);
         fwrite($CarryPeer, 'GET /');
         $CarryProto->reading($CarrySock);
         $protoDropped = isSet($GetCarrying()[spl_object_id($CarryProto)]) === false;
         $tornResetAfterRead = $GetTorn() === null;

         // 2) release() drops enrolled torn connection and resets $Torn to null
         $CarryRel = $Open(['encrypted' => true]);
         [$RelSock] = $Pairs[array_key_last($Pairs)];
         $CarryRel->reading($RelSock);
         $relEnrolled = isSet($GetCarrying()[spl_object_id($CarryRel)]);
         $Release($CarryRel);
         $relDropped = isSet($GetCarrying()[spl_object_id($CarryRel)]) === false;
         $tornResetAfterRelease = $GetTorn() === null;

         // 3) Raw TCP TLS and active-decoder TLS do NOT enroll in $Carrying
         $CarryDec = $Open(['encrypted' => true, 'Decoder' => $Own]);
         [$DecSock] = $Pairs[array_key_last($Pairs)];
         $CarryDec->reading($DecSock);
         $decNotEnrolled = isSet($GetCarrying()[spl_object_id($CarryDec)]) === false;
         $Release($CarryDec);

         TCP_Server_CLI::$Decoder = null;
         $CarryRaw = $Open(['encrypted' => true]);
         [$RawSock] = $Pairs[array_key_last($Pairs)];
         $CarryRaw->reading($RawSock);
         $rawNotEnrolled = isSet($GetCarrying()[spl_object_id($CarryRaw)]) === false;
         $Release($CarryRaw);

         $CarryingLifecycle = [
            'protocol TLS torn enrolled' => $protoEnrolled,
            'protocol TLS dropped on bytes' => $protoDropped,
            'Torn reset to null after read' => $tornResetAfterRead,
            'release enrolled' => $relEnrolled,
            'release dropped' => $relDropped,
            'Torn reset to null after release' => $tornResetAfterRelease,
            'active decoder not enrolled' => $decNotEnrolled,
            'raw TCP not enrolled' => $rawNotEnrolled,
         ];

         // @@ TCP-116 (TLS F1): idle HTTP/2 over TLS latches its FIRST torn
         //    timestamp while idle (`flags & 1`), so alternating split TLS
         //    records carrying ignored frames cannot refresh the 2 s grace;
         //    only real stream dispatch (`unmark()`) clears the latch.
         TCP_Server_CLI::$Decoder = $Head;
         $H2TlsConn = $Open(['encrypted' => true, ...$answered]);
         [$H2TlsSock, $H2TlsPeer] = $Pairs[array_key_last($Pairs)];
         $H2TlsDec = new Decoder_HTTP2;
         $H2TlsConn->Decoder = $H2TlsDec;
         $pastTls = time() - 50;
         Closure::bind(function () use ($H2TlsConn, $pastTls): void {
            $this->Package = $H2TlsConn;
            $this->prefaced = true;
            $this->settled = true;
            $this->dispatched = true;
            $this->streamAtSec = $pastTls;
            $this->mark($H2TlsConn, $pastTls, idle: true, now: time());
         }, $H2TlsDec, Decoder_HTTP2::class)();
         $H2TlsConn->reading($H2TlsSock);
         $Date($H2TlsConn, $now - 3);
         // Complete record #1 with an ignored 0xFF frame (no stream dispatch), then partial record #2
         fwrite($H2TlsPeer, "\x00\x00\x00\xff\x00\x00\x00\x00\x00");
         $H2TlsConn->reading($H2TlsSock);
         $H2TlsConn->reading($H2TlsSock);
         [$tlsStillExpired, $tlsLatchedAt] = $Tell($H2TlsConn);
         $tlsAfterRefreshScore = $Judge($H2TlsConn, $now, 60_000_000_001, 2);
         // R2-F1: toggling `flags & 1` via SETTINGS(INITIAL_WINDOW_SIZE=0) -> 65535
         // across split TLS records must NOT clear `Packages::$Torn[$H2TlsConn]`
         Closure::bind(function () use ($H2TlsConn, $pastTls): void {
            $this->mark($H2TlsConn, $pastTls, idle: false, now: time());
         }, $H2TlsDec, Decoder_HTTP2::class)();
         fwrite($H2TlsPeer, "\x00\x00\x06\x04\x00\x00\x00\x00\x00\x00\x04\x00\x00\xff\xff");
         $H2TlsConn->reading($H2TlsSock);
         Closure::bind(function () use ($H2TlsConn, $pastTls): void {
            $this->mark($H2TlsConn, $pastTls, idle: true, now: time());
         }, $H2TlsDec, Decoder_HTTP2::class)();
         $H2TlsConn->reading($H2TlsSock);
         [$tlsToggleExpired, $tlsToggleLatchedAt] = $Tell($H2TlsConn);
         $tlsToggleScore = $Judge($H2TlsConn, $now, 60_000_000_001, 2);
         // Real stream dispatch (`unmark()`) clears the latched `$Torn` entry
         Closure::bind(function () use ($H2TlsConn): void {
            $this->unmark($H2TlsConn);
         }, $H2TlsDec, Decoder_HTTP2::class)();
         [, $tlsAfterUnmark] = $Tell($H2TlsConn);
         $Release($H2TlsConn);

         // F11: `Packages::release()` on an idle TLS HTTP/2 connection whose
         // `$Torn` is latched while `$expired === false` (after an ignored frame,
         // before `unmark()`) must unset `$Torn` and reset `Packages::$Torn = null`.
         $SetTorn(null);
         $H2TlsRel = $Open(['encrypted' => true, ...$answered]);
         [$H2RelSock, $H2RelPeer] = $Pairs[array_key_last($Pairs)];
         $H2RelDec = new Decoder_HTTP2;
         $H2TlsRel->Decoder = $H2RelDec;
         Closure::bind(function () use ($H2TlsRel, $pastTls): void {
            $this->Package = $H2TlsRel;
            $this->prefaced = true;
            $this->settled = true;
            $this->dispatched = true;
            $this->streamAtSec = $pastTls;
            $this->mark($H2TlsRel, $pastTls, idle: true, now: time());
         }, $H2RelDec, Decoder_HTTP2::class)();
         $H2TlsRel->reading($H2RelSock);
         fwrite($H2RelPeer, "\x00\x00\x00\xff\x00\x00\x00\x00\x00");
         $H2TlsRel->reading($H2RelSock);
         [$relExpiredBefore, $relDateBefore] = $Tell($H2TlsRel);
         $Release($H2TlsRel);
         $h2TlsReleaseClearedTorn = $relExpiredBefore === false
            && $relDateBefore !== null
            && $GetTorn() === null;

         // @@ TCP-116 (cleartext & Decoder_HTTP2 F2):
         //    - PING and partial non-HEADERS frames stay idle (not spared)
         //    - partial HEADERS spared for 2 s anchored once (backdated readAt/readAtNS
         //      not refreshed by drips)
         //    - HEADERS without END_HEADERS (`expected !== 0`, CONTINUATION) spared 2 s
         //    - zero-dispatch stream error (`RST_STREAM`) does NOT reset FLAG_PARTIAL_HEAD
         //    - real stream dispatch (`unmark()`) DOES reset FLAG_PARTIAL_HEAD
         //    - unhealthy (`Remote->window = 0`, `uncompletedAborts = 3`, `guardExpired`)
         //      and `retired` connections are NEVER spared by partial HEADERS
         $MakeH2Idle = static function (null|Closure $Mutate = null) use ($Open, $answered): array {
            $Conn = $Open([...$answered]);
            $Dec = new Decoder_HTTP2;
            $Conn->Decoder = $Dec;
            $past = time() - 50;
            Closure::bind(function () use ($Conn, $past, $Mutate): void {
               $this->Package = $Conn;
               $this->prefaced = true;
               $this->settled = true;
               $this->dispatched = true;
               $this->streamAtSec = $past;
               if ($Mutate !== null) {
                  Closure::bind($Mutate, null, Decoder_HTTP2::class)($this, $Conn, $past);
               }
               else {
                  $this->mark($Conn, $past, idle: true, now: time());
               }
            }, $Dec, Decoder_HTTP2::class)();

            return [$Conn, $Dec, $past];
         };
         $ReadAnchor = Closure::bind(
            static fn (Packages $P): array => [$P->readAt, $P->readAtNS],
            null,
            Packages::class
         );
         $BackdateAnchor = Closure::bind(
            static function (Packages $P, int $sec, int $ns): void {
               $P->readAt = $sec;
               $P->readAtNS = $ns;
            },
            null,
            Packages::class
         );

         // 1) PING and partial non-HEADERS frame stay idle
         [$H2Conn, $H2Dec] = $MakeH2Idle();
         $ping = "\x00\x00\x08\x06\x00\x00\x00\x00\x0012345678";
         $H2Dec->decode($H2Conn, $ping, strlen($ping));
         $nowLive = time();
         $pingScore = $Judge($H2Conn, $nowLive, (int) hrtime(true), 2);
         $partialPing = "\x00\x00\x08\x06\x00";
         $H2Dec->decode($H2Conn, $partialPing, strlen($partialPing));
         $partialPingScore = $Judge($H2Conn, $nowLive, (int) hrtime(true), 2);

         // 2) Partial HEADERS anchored once: backdate readAt/readAtNS by -1 s before drip
         [$H2HeadConn, $H2HeadDec] = $MakeH2Idle();
         $partial1 = "\x00\x03\xe8\x01\x05\x00\x00\x00\x03" . str_repeat('a', 91);
         $H2HeadDec->decode($H2HeadConn, $partial1, strlen($partial1));
         [$anchoredAt, $anchoredNS] = $ReadAnchor($H2HeadConn);
         $backAt = $anchoredAt - 1;
         $backNS = $anchoredNS - 1_000_000_000;
         $BackdateAnchor($H2HeadConn, $backAt, $backNS);
         $headScore1s = $Judge($H2HeadConn, $backAt + 1, $backNS + 1_000_000_000, 2);
         $drip = str_repeat('b', 20);
         $H2HeadDec->decode($H2HeadConn, $drip, strlen($drip));
         [$afterDripAt, $afterDripNS] = $ReadAnchor($H2HeadConn);
         $headScore2s = $Judge($H2HeadConn, $backAt + 2, $backNS + 2_000_000_000, 2);

         // 3) HEADERS without END_HEADERS (awaiting CONTINUATION, `$expected !== 0`) spared 2 s
         [$H2ContConn, $H2ContDec] = $MakeH2Idle();
         // 9-byte header: len=1, type=HEADERS(1), flags=0x01(END_STREAM only, no END_HEADERS), stream=3, payload="\x82"
         $noEndHeaders = "\x00\x00\x01\x01\x01\x00\x00\x00\x03\x82";
         $contBefore = time();
         $contNSBefore = (int) hrtime(true);
         $H2ContDec->decode($H2ContConn, $noEndHeaders, strlen($noEndHeaders));
         $contAfter = time();
         $contNSAfter = (int) hrtime(true);
         [$contAt] = $ReadAnchor($H2ContConn);
         $contScore1s = $Judge($H2ContConn, $contBefore + 1, $contNSBefore + 1_000_000_000, 2);
         $contScore2s = $Judge($H2ContConn, $contAfter + 2, $contNSAfter + 2_000_000_000, 2);

         // 4) Zero-dispatch stream error (self-dependent PRIORITY HEADERS -> RST_STREAM)
         //    must NOT allow a second partial HEADERS to gain another 2 s shield
         [$H2OscConn, $H2OscDec] = $MakeH2Idle();
         $H2OscDec->decode($H2OscConn, "\x00\x00\x05\x01", 4);
         // Complete as self-dependent PRIORITY on stream 3 -> RST_STREAM(PROTOCOL_ERROR), opened=0
         $H2OscDec->decode($H2OscConn, "\x25\x00\x00\x00\x03\x00\x00\x00\x03\x00", 10);
         // Immediately send next 4-byte partial HEADERS: must NOT be spared!
         $H2OscDec->decode($H2OscConn, "\x00\x00\x05\x01", 4);
         $oscScore = $Judge($H2OscConn, time(), (int) hrtime(true), 2);

         // 5) Real stream dispatch (`unmark()`) resets FLAG_PARTIAL_HEAD so a subsequent
         //    partial HEADERS gets a fresh 2 s anchor (checked against current wall time)
         [$H2ResetConn, $H2ResetDec, $resetPast] = $MakeH2Idle();
         $H2ResetDec->decode($H2ResetConn, "\x00\x00\x10\x01", 4);
         Closure::bind(function () use ($H2ResetConn, $resetPast): void {
            $this->buffer = '';
            $this->unmark($H2ResetConn);
            $this->mark($H2ResetConn, $resetPast, idle: true, now: time());
         }, $H2ResetDec, Decoder_HTTP2::class)();
         $resetBefore = time();
         $resetNSBefore = (int) hrtime(true);
         $H2ResetDec->decode($H2ResetConn, "\x00\x00\x10\x01", 4);
         [$resetAt] = $ReadAnchor($H2ResetConn);
         $resetSpared = $resetAt >= $resetBefore
            && $Judge($H2ResetConn, $resetBefore + 1, $resetNSBefore + 1_000_000_000, 2) === 0;

         // 6) Unhealthy and retired peers are NEVER spared by partial HEADERS
         $UnhealthyNotSpared = [];
         foreach ([
            'retired' => static function (Decoder_HTTP2 $D, Connection $C, int $p): void {
               $D->retired = true;
               $D->closing = true;
               $D->mark($C, $p, idle: true, now: time());
            },
            'zero remote window' => static function (Decoder_HTTP2 $D, Connection $C, int $p): void {
               $D->Remote->window = 0;
               $D->mark($C, $p, idle: false, now: time());
            },
            'uncompleted aborts' => static function (Decoder_HTTP2 $D, Connection $C, int $p): void {
               $D->uncompletedAborts = 3;
               $D->abortedAt = time() - 1;
               $D->mark($C, $p, idle: false, now: time());
            },
            'guard expired' => static function (Decoder_HTTP2 $D, Connection $C, int $p): void {
               $D->guardExpired = true;
               $D->mark($C, $p, idle: false, now: time());
            },
         ] as $label => $Mutate) {
            [$UConn, $UDec] = $MakeH2Idle($Mutate);
            $UDec->decode($UConn, "\x00\x01\x00\x01", 4);
            $UnhealthyNotSpared[$label] = $Judge($UConn, time(), (int) hrtime(true), 2) !== 0;
         }

         $H2Partial = [
            'PING stays idle' => $pingScore > 0 && ($nowLive - $pingScore + 1) >= 49,
            'partial non-HEADERS stays idle' => $partialPingScore > 0 && ($nowLive - $partialPingScore + 1) >= 49,
            'partial HEADERS spared at 1 s' => $headScore1s === 0,
            'drip did not advance readAt/readAtNS' => $afterDripAt === $backAt && $afterDripNS === $backNS,
            'partial HEADERS stalled at 2 s after drip' => $headScore2s < 0,
            'CONTINUATION spared at 1 s and stalled at 2 s' => $contAt >= $contBefore && $contScore1s === 0 && $contScore2s < 0,
            'zero-dispatch RST_STREAM cannot oscillate' => $oscScore < 0,
            'real dispatch resets partial-head grace' => $resetSpared,
            'unhealthy and retired never spared' => $UnhealthyNotSpared,
            'TLS idle H2 torn latch blocks refresh and unmark clears' => $tlsStillExpired
               && $tlsLatchedAt === ($now - 3)
               && $tlsAfterRefreshScore < 0
               && $tlsToggleExpired
               && $tlsToggleLatchedAt === ($now - 3)
               && $tlsToggleScore < 0
               && $tlsAfterUnmark === null,
            'TLS idle H2 release clears latched $Torn without expired' => $h2TlsReleaseClearedTorn,
         ];
      }
      finally {
         foreach ($Opened as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {
               // ...
            }
         }
         $SetCarrying($SavedCarrying);
         $SetTorn($SavedTorn);
         Display::show($segments);
         TCP_Server_CLI::$Decoder = $Decoder;
         TCP_Server_CLI::$Decoders = $Decoders;
         TCP_Server_CLI::$connectionIdleTimeout = $idle;
         if ($Event !== null) {
            TCP_Server_CLI::$Event = $Event;
         }
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
         }
      }

      yield new Assertion(description: 'a head inside a TLS record is spared for 2 s and stalled after them, as a plain one; every other kind is judged as before')
         ->expect($Verdicts, Op::Identical, [
            'plain head, 1 s' => 'spared',
            'plain head, 2 s' => 'stalled for 2 s',
            'answered, a head in a record, 1 s' => 'spared',
            'answered, a head in a record, 2 s' => 'stalled for 2 s',
            'never answered, a head in a record, 1 s' => 'spared',
            'never answered, a head in a record, 2 s' => 'stalled for 2 s',
            'never answered, a head in a record, 3 s, swept since' => 'stalled for 3 s',
            'idle' => 'idle for 50 s',
            'idle over TLS' => 'idle for 50 s',
            'idle over TLS, a date left behind' => 'idle for 50 s',
            'silent' => 'stalled for 60 s',
            'silent over TLS' => 'stalled for 60 s',
            'a head in a record behind an answer going out' => 'spared',
            'a head in a record behind an answer nobody reads' => 'stalled for 7 s',
            'HTTP/2 idle, part of a record here' => 'spared',
            'HTTP/2 idle, part of a record here, 2 s' => 'stalled for 2 s',
            'a body that stalls, part of a record here' => 'stalled for 5 s',
            'a deferred answer, part of a record here' => 'spared',
            'raw TCP over TLS, part of a record here' => 'idle for 50 s',
         ])
         ->assert();

      yield new Assertion(description: 'the first read that finds part of a record dates it, a later one does not, and the next record has its own date; a plain connection has none')
         ->expect($Dates, Op::Identical, [
            'TLS' => [
               'part of a record is here' => true,
               'dated by the read that finds it' => true,
               'then' => 7,
               'here once it ended, and its date' => [false, null],
               'here with the next one' => true,
               'which has a date of its own' => true,
            ],
            'plain' => [
               'part of a record is here' => true,
               'dated by the read that finds it' => false,
               'then' => null,
               'here once it ended, and its date' => [true, null],
               'here with the next one' => true,
               'which has a date of its own' => false,
            ],
         ])
         ->assert();

      yield new Assertion(description: 'with a request held behind a deferred one: the read that releases it finds no part of a record, one before it does')
         ->expect($Held, Op::Identical, ['released' => [false, false], 'still held' => [true, true]])
         ->assert();

      yield new Assertion(description: 'TCP-115: scan() expires torn TLS records at 5 s on protocol servers only and clears stale pre-answer KeyUpdate state on Decoder = null')
         ->expect($TornScan, Op::Identical, [
            'protocol TLS torn, 4 s' => 0,
            'protocol TLS torn, 5 s' => 2,
            'active decoder TLS torn, 10 s' => 0,
            'defer KeyUpdate during defer' => 0,
            'defer KeyUpdate cleared on Decoder = null' => 0,
            'defer KeyUpdate cleared $Torn' => true,
            'latched $Torn cleared on Decoder = null even when expired=false' => true,
            'raw TCP TLS torn, 10 s' => 0,
         ])
         ->assert();

      yield new Assertion(description: 'TCP-115: Connections::$Carrying enrolls only protocol TLS torn connections without a decoder, drops them on bytes/release, and resets Packages::$Torn to null')
         ->expect($CarryingLifecycle, Op::Identical, [
            'protocol TLS torn enrolled' => true,
            'protocol TLS dropped on bytes' => true,
            'Torn reset to null after read' => true,
            'release enrolled' => true,
            'release dropped' => true,
            'Torn reset to null after release' => true,
            'active decoder not enrolled' => true,
            'raw TCP not enrolled' => true,
         ])
         ->assert();

      yield new Assertion(description: 'TCP-116: idle HTTP/2 grants one 2 s grace window per dispatched stream (cleartext partial HEADERS / CONTINUATION and TLS torn latch) without letting drips, zero-dispatch RST_STREAM, unhealthy, or retired peers bypass eviction')
         ->expect($H2Partial, Op::Identical, [
            'PING stays idle' => true,
            'partial non-HEADERS stays idle' => true,
            'partial HEADERS spared at 1 s' => true,
            'drip did not advance readAt/readAtNS' => true,
            'partial HEADERS stalled at 2 s after drip' => true,
            'CONTINUATION spared at 1 s and stalled at 2 s' => true,
            'zero-dispatch RST_STREAM cannot oscillate' => true,
            'real dispatch resets partial-head grace' => true,
            'unhealthy and retired never spared' => [
               'retired' => true,
               'zero remote window' => true,
               'uncompleted aborts' => true,
               'guard expired' => true,
            ],
            'TLS idle H2 torn latch blocks refresh and unmark clears' => true,
            'TLS idle H2 release clears latched $Torn without expired' => true,
         ])
         ->assert();
   })
);
