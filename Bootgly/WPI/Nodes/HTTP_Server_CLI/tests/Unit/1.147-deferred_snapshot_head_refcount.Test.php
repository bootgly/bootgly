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
use Bootgly\ABI\Data\Language;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Io\Poll\Context;


/**
 * OL-DEFER-1: a finished deferral leaves nothing of its request snapshot to
 * the cycle collector — its head (`Request\Raw\Header`) included — while the
 * cookies its work parses are still charged to the snapshot's ledger token.
 *
 * `capture()` used to build the snapshot's cookie jar only to hand it the
 * token; the jar referred back to the head, so every deferral left a
 * Header ↔ Cookies pair for the collector, even one whose work never read a
 * cookie. Pinned, through the real `defer()` and job loop on a pooled Fiber
 * with the worker reactor installed, over a real connection on a socket
 * pair, the cycle collector disabled:
 *
 * - the control: the collector counter is live, so every leg below that
 *   shows it unchanged saw no collection, and what that leg saw go was freed
 *   by refcounting;
 * - a deferral whose work never reads a cookie (its request carries some):
 *   once answered and the worker's Response moved on, the snapshot, its head
 *   and its token are gone, and the token was never handed to a jar;
 * - a deferral whose work parses its cookies: the parse is charged to the
 *   snapshot's token — its head grows by exactly what the parsed jar keeps
 *   (`Buffers::tally()`) — and once answered the snapshot, its head, its jar
 *   and its token are gone the same way (`clean()` drops the jar), the
 *   Inbound ledger back at its base;
 * - outside the loop, a captured snapshot returns its charge once, however
 *   it goes: cleaned twice after its cookies were parsed, and dropped without
 *   `clean()` and with no cookie read, its head is freed by refcounting; one
 *   dropped without `clean()` after a parse is the destructors' job, credited
 *   once by the collection that frees its head and jar;
 * - a `Cookie` field the snapshot removes or appends again keeps the head's
 *   ledger — a parse after the change is charged on top — a copy of the head
 *   carries no token, and a cleared head, like a cleaned snapshot, charges a
 *   later parse to nothing.
 */
return new Test(
   description: 'A finished deferral leaves no request snapshot head to the cycle collector, its parsed cookies still charged',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $Parked = new ReflectionProperty(Response::class, 'Pool');
      $Contexts = new ReflectionProperty(Language::class, 'Contexts');
      $Token = new ReflectionProperty(Request::class, 'Bodies');
      $Jar = new ReflectionProperty(Header::class, 'Cookies');

      // ! Statics this case writes — directly, or through defer() and the
      //   job loop
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldRouter = isset($WPI->Router) ? $WPI->Router : null;
      $OldAmbient = isset($WPI->Request) ? $WPI->Request : null;
      $OldAnswer = isset($WPI->Response) ? $WPI->Response : null;
      $OldPool = $Parked->getValue();
      $OldContexts = $Contexts->getValue();
      $oldTimeout = Response::$deferredTimeout;
      $collectable = gc_enabled();

      $Sockets = [];
      $Loop = null;

      // ! A decoded per-connection Request carrying cookies
      $Decode = static function (string $path, string $cookies = 'sid=4f2a; theme=dark; lang=en'): Request {
         $Connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         $Connection->ip = '127.0.0.1';
         $Connection->port = 40147;
         $Connection->encrypted = false;
         $Connection->writes = 1;
         $Package = new class extends TCPPackages {
            public function __construct () {}

            public function reject (string $raw): void
            {
               throw new RuntimeException("A 1.147 head was rejected: {$raw}");
            }
         };
         $Package->Connection = $Connection;
         $Request = new Request;
         $Request->reset();
         $buffer = "GET {$path} HTTP/1.1\r\nHost: localhost\r\nCookie: {$cookies}\r\n\r\n";
         $Request->decode($Package, $buffer, strlen($buffer));

         return $Request;
      };
      // ! The worker's Response for one live request on a socket pair
      $respond = static function () use (&$Sockets, $Decode): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U1147 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         $Sockets[] = $Server;
         $Sockets[] = $Client;

         $Connection = new Connection($Server, '127.0.0.1', 40147);
         $Response = new Response;
         $Response->reset($Connection, $Decode('/u1147'));

         return [$Response, $Connection, $Client];
      };
      // ! Whatever reached the client end, without blocking
      $Receive = static function (mixed $Client): string {
         $wire = '';
         while (is_resource($Client)) {
            $chunk = @fread($Client, 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $wire .= $chunk;
         }

         return $wire;
      };
      // ! Bounded run: short reactor slices until `$Done` holds
      $run = static function (Poll|Select $Loop, Closure $Done, float $bound): null|string {
         $deadline = microtime(true) + $bound;

         do {
            $Loop->defer(microtime(true) + 0.010, static function () use ($Loop): void {
               $Loop->loop = false; // @phpstan-ignore-line (property on the reactor impl)
            });
            $Loop->loop = true; // @phpstan-ignore-line (property on the reactor impl)

            try {
               $Loop->loop();
            }
            catch (Throwable $Throwable) {
               return "{$Throwable->getMessage()}";
            }
         } while ($Done() === false && microtime(true) < $deadline);

         return null;
      };
      $runs = static fn (): int => gc_status()['runs'];

      try {
         $Peers = new class implements Connections {
            public function connect (): bool
            {
               return false;
            }
         };
         // ! The worker reactor: Poll where Io\Poll exists (unless
         //   BOOTGLY_TEST_LOOP=select), Select otherwise
         $Loop = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
            ? new Poll($Peers)
            : new Select($Peers);
         TCP_Server_CLI::$Event = $Loop;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $WPI->Router = new Router;
         $WPI->Request = $Decode('/ambient');
         $WPI->Response = new Response;
         $Parked->setValue(null, []);
         Response::$deferredTimeout = 0;

         // ! No cycle collection from here on: only refcounting can free
         //   what the legs below observe
         gc_collect_cycles();
         gc_disable();

         // @ The control behind every count below: a collection over a
         //   garbage cycle is counted
         $Cycle = new stdClass;
         $Cycle->self = $Cycle;
         $Control = WeakReference::create($Cycle);
         unset($Cycle);
         $before = $runs();
         gc_collect_cycles();
         $counted = ['counted' => $runs() > $before, 'collected' => $Control->get() === null];
         unset($Control);

         yield assert(
            assertion: $counted === ['counted' => true, 'collected' => true],
            description: 'the collector counter is live: a collection over a garbage cycle is counted — observed: ' . json_encode($counted)
         );

         // ! One deferral parked once on the reactor, then answered; `$Parse`
         //   runs inside its work on the snapshot. What it left behind.
         $generate = static function (Closure $Parse) use ($Loop, $respond, $Decode, $Receive, $run, $runs, $Token, $Jar): array {
            [$Response, $Connection, $Client] = $respond();
            $base = Buffers::measure(Shares::Inbound);
            $before = $runs();
            $Weak = [];
            $seen = [];

            $Response->defer(static function (Response $Deferred) use ($Parse, $Token, $Jar, &$Weak, &$seen): void {
               $Snapshot = $Deferred->Request;
               if ($Snapshot === null) {
                  throw new RuntimeException('U1147 deferral without a snapshot.');
               }
               $Bodies = $Token->getValue($Snapshot);
               $Weak = [
                  'Request' => WeakReference::create($Snapshot),
                  'Header' => WeakReference::create($Snapshot->Header),
                  'Bodies' => $Bodies instanceof Bodies ? WeakReference::create($Bodies) : null,
               ];
               $seen['handed'] = $Bodies instanceof Bodies && $Snapshot->Header->Bodies === $Bodies;
               $seen['jar'] = $Jar->isInitialized($Snapshot->Header);
               $seen['captured'] = $Bodies instanceof Bodies ? $Bodies->head : -1;
               $seen += $Parse($Snapshot, $Bodies);
               if ($Jar->isInitialized($Snapshot->Header)) {
                  $Weak['Cookies'] = WeakReference::create($Snapshot->Header->Cookies);
               }
               unset($Snapshot, $Bodies);

               $Deferred->wait();
               $seen['resumed'] = true;
               $Deferred->JSON->send(['leg' => 'answered']);
            });
            $escaped = $run($Loop, static function () use (&$seen): bool {
               return isset($seen['resumed']);
            }, 2.0);
            $wire = $Receive($Client);
            // ! The worker's Response moves on to the next request
            $Response->reset($Connection, $Decode('/next'));
            $wire .= $Receive($Client);

            $alive = [];
            foreach (['Request', 'Header', 'Cookies', 'Bodies'] as $part) {
               $Reference = $Weak[$part] ?? null;
               $alive[$part] = $Reference === null ? null : $Reference->get() !== null;
            }
            $observed = [
               'escaped' => $escaped,
               'answered' => str_contains($wire, '{"leg":"answered"}'),
               'alive' => $alive,
               'collections' => $runs() - $before,
               'ledger' => Buffers::measure(Shares::Inbound) - $base,
               'seen' => $seen,
            ];
            unset($Response, $Connection, $Client);

            return $observed;
         };

         // @@ A) The work never reads a cookie
         $Unread = $generate(static fn (Request $Snapshot, null|Bodies $Bodies): array => []);
         $evidence = json_encode($Unread);

         yield assert(
            assertion: $Unread['escaped'] === null
               && $Unread['answered'] === true
               && $Unread['seen']['handed'] === true
               && $Unread['seen']['jar'] === false
               && $Unread['alive'] === ['Request' => false, 'Header' => false, 'Cookies' => null, 'Bodies' => false]
               && $Unread['collections'] === 0
               && $Unread['ledger'] === 0,
            description: "a deferral whose work reads no cookie builds no jar: its snapshot, head and token are freed by refcounting once answered, with no collection, the ledger back at its base — observed: {$evidence}"
         );

         // @@ B) The work parses its cookies
         $Read = $generate(static function (Request $Snapshot, null|Bodies $Bodies): array {
            $before = $Bodies?->head ?? -1;
            $cookies = $Snapshot->cookies;
            $sid = $Snapshot->Cookies->get('sid');

            return [
               'charged' => ($Bodies?->head ?? -1) - $before,
               'tally' => Buffers::tally($cookies),
               'sid' => $sid,
               'jarToken' => $Snapshot->Header->Cookies->Bodies === $Bodies,
            ];
         });
         $evidence = json_encode($Read);

         yield assert(
            assertion: $Read['escaped'] === null
               && $Read['answered'] === true
               && $Read['seen']['handed'] === true
               && $Read['seen']['sid'] === '4f2a'
               && $Read['seen']['jarToken'] === true
               && $Read['seen']['tally'] > 0
               && $Read['seen']['charged'] === $Read['seen']['tally']
               && $Read['alive'] === ['Request' => false, 'Header' => false, 'Cookies' => false, 'Bodies' => false]
               && $Read['collections'] === 0
               && $Read['ledger'] === 0,
            description: "a deferral whose work parses its cookies is charged exactly what the jar keeps, and its snapshot, head, jar and token are freed by refcounting once answered, with no collection, the ledger back at its base — observed: {$evidence}"
         );

         // @@ C) Outside the loop: one credit, however the snapshot goes
         $credits = [];
         foreach (['cleaned', 'unread', 'dropped'] as $way) {
            $base = Buffers::measure(Shares::Inbound);
            $Snapshot = $Decode('/u1147-' . $way)->capture();
            $captured = Buffers::measure(Shares::Inbound) - $base;
            $count = $way === 'unread' ? 0 : count($Snapshot->cookies[0] ?? []);
            $parsed = Buffers::measure(Shares::Inbound) - $base;
            $Head = WeakReference::create($Snapshot->Header);
            if ($way === 'cleaned') {
               $Snapshot->clean();
               $Snapshot->clean();
            }
            $kept = Buffers::measure(Shares::Inbound) - $base;
            unset($Snapshot);
            $credits[$way] = [
               'cookies' => $count,
               'charged' => $captured > 0 && ($way === 'unread' ? $parsed === $captured : $parsed > $captured),
               'kept' => $kept === ($way === 'cleaned' ? 0 : $parsed),
            ];
            // ? A parsed jar dropped without clean() still refers back to its
            //   head: that pair is left to a collection, which credits it
            if ($way === 'dropped') {
               gc_collect_cycles();
            }
            else {
               $credits[$way]['head'] = $Head->get() !== null;
            }
            $credits[$way]['left'] = Buffers::measure(Shares::Inbound) - $base;
         }
         $evidence = json_encode($credits);

         yield assert(
            assertion: $credits === [
               'cleaned' => ['cookies' => 3, 'charged' => true, 'kept' => true, 'head' => false, 'left' => 0],
               'unread' => ['cookies' => 0, 'charged' => true, 'kept' => true, 'head' => false, 'left' => 0],
               'dropped' => ['cookies' => 3, 'charged' => true, 'kept' => true, 'left' => 0],
            ],
            description: "a captured snapshot returns its charge once — cleaned twice after a parse, or dropped without clean() and with no cookie read, its head freed by refcounting; dropped without clean() after a parse, by the collection that frees it — observed: {$evidence}"
         );

         // @@ D) A Cookie field the snapshot edits keeps the head's ledger; a
         //    cleared head charges nothing more
         $base = Buffers::measure(Shares::Inbound);
         $Snapshot = $Decode('/u1147-edits')->capture();
         $Bodies = $Token->getValue($Snapshot);
         $Header = $Snapshot->Header;
         $edits = [];
         $edits['first'] = $Snapshot->Cookies->get('sid');
         $head = $Bodies instanceof Bodies ? $Bodies->head : -1;
         $edits['removed'] = $Header->remove('Cookie') && $Snapshot->Cookies->get('sid') === '';
         $edits['appended'] = $Header->append('Cookie', 'sid=9c1e; extra=' . str_repeat('x', 512));
         $edits['second'] = $Snapshot->Cookies->get('sid');
         $edits['onTop'] = ($Bodies instanceof Bodies ? $Bodies->head : -1) > $head;
         $edits['jarToken'] = $Snapshot->Cookies->Bodies === $Bodies;
         // ! A copy of the head is charged to no ledger until a capture hands it one
         $edits['clone'] = $Header->Bodies === $Bodies && (clone $Header)->Bodies === null;
         $Header->clear();
         $edits['cleared'] = $Snapshot->cookies === []
            && $Header->Bodies === null
            && $Snapshot->Cookies->Bodies === null;
         $Snapshot->clean();
         $edits['released'] = $Header->Bodies === null && Buffers::measure(Shares::Inbound) === $base;
         $Header->append('Cookie', 'late=' . str_repeat('y', 512));
         $edits['late'] = $Snapshot->Cookies->get('late') !== '' && Buffers::measure(Shares::Inbound) === $base;
         unset($Snapshot, $Bodies, $Header);
         $edits['left'] = Buffers::measure(Shares::Inbound) - $base;
         $evidence = json_encode($edits);

         yield assert(
            assertion: $edits === [
               'first' => '4f2a',
               'removed' => true,
               'appended' => true,
               'second' => '9c1e',
               'onTop' => true,
               'jarToken' => true,
               'clone' => true,
               'cleared' => true,
               'released' => true,
               'late' => true,
               'left' => 0,
            ],
            description: "on a captured snapshot, removing and appending the Cookie field keeps the head's ledger — a parse after a change is charged on top — a copy of the head carries no token, and a cleared head, like a cleaned snapshot, charges a later parse to nothing — observed: {$evidence}"
         );
      }
      finally {
         if ($collectable) {
            gc_enable();
         }

         if ($Loop !== null) {
            try {
               $Loop->destroy();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }

         $Parked->setValue(null, $OldPool);
         $Contexts->setValue(null, $OldContexts);
         Response::$deferredTimeout = $oldTimeout;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         foreach (['Router' => $OldRouter, 'Request' => $OldAmbient, 'Response' => $OldAnswer] as $slot => $Previous) {
            if ($Previous !== null) {
               $WPI->{$slot} = $Previous;
            }
            else {
               unset($WPI->{$slot});
            }
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }

         gc_collect_cycles();
      }
   })
);
