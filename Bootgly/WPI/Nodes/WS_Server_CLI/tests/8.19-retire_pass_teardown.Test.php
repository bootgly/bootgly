<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Resident;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;


/**
 * The worker side of a protocol upgrade's lifetime, in this process.
 *
 * - The retire pass (`dismiss()`, run when a worker drains or stops) tells
 *   every resident unit on the worker's connections to leave: one that
 *   throws is reported (`exceptions`, phase `Retire`, its peer) and the pass
 *   goes on to the next; a connection with no resident unit is skipped.
 * - The HTTP node's teardown (`disband()`, on unload and conclude) closes
 *   the protocol buses it built and forgets the protocols its routes
 *   registered: `unload()` (a reload) and `conclude()` (a stop) both run it.
 */
return new Test(
   description: 'The retire pass survives a throwing resident unit; the HTTP node tears its upgrade buses and registry down',
   test: function () {
      $Evidence = ['error' => '', 'dismiss' => null, 'disband' => null, 'callers' => null];
      $Pairs = [];
      $Peers = Connections::$Connections;
      $PreviousReporters = Throwables::$reporters;
      $SavedUpgrades = HTTP_Server_CLI::$Upgrades;
      $SavedCensus = HTTP_Server_CLI::$Census;
      // ! A TLS context an earlier suite left would make every in-process Connection handshake
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      // ! An idle timeout would arm `SIGALRM` for every Connection built here
      $previousIdle = TCP_Server_CLI::$connectionIdleTimeout;

      try {
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         // ! Resident units that record their retirement, the first one throwing
         $Retired = [];
         $Unit = static function (string $name, bool $throws) use (&$Retired): Resident {
            return new class ($name, $throws, $Retired) implements Resident {
               // * Config
               public string $name;
               public bool $throws;

               // * Data
               /** @var array<int,string> */
               private array $Retired;


               /**
                * @param array<int,string> $Retired
                */
               public function __construct (string $name, bool $throws, array &$Retired)
               {
                  $this->name = $name;
                  $this->throws = $throws;
                  $this->Retired = &$Retired;
               }

               public function retire (): void
               {
                  $this->Retired[] = $this->name;
                  if ($this->throws) {
                     throw new RuntimeException("U819 {$this->name} failed to retire");
                  }
               }
            };
         };
         // ! A connection on a socket pair carrying `$Decoded`
         $Open = static function (null|object $Decoded) use (&$Pairs): Connection {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('U819 could not open a socket pair.');
            }
            $Pairs[] = $Pair;
            $Connection = new Connection($Pair[0], '127.0.0.1', 48190 + count($Pairs));
            $Connection->decoded = $Decoded;

            return $Connection;
         };

         // @ The retire pass: a throwing unit is reported, the next one still retires
         $Reports = [];
         Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$Reports): void {
            $Reports[] = [$Throwable->getMessage(), $context['phase'] ?? null, $context['peer'] ?? null];
         }];
         Connections::$Connections = [
            1 => $Open($Unit('first', true)),
            2 => $Open(new stdClass),
            3 => $Open($Unit('second', false)),
         ];
         $Node = (new ReflectionClass(TCP_Server_CLI::class))->newInstanceWithoutConstructor();
         $escaped = '';
         try {
            Closure::bind(fn () => $this->dismiss(), $Node, TCP_Server_CLI::class)();
         }
         catch (Throwable $Throwable) {
            $escaped = $Throwable->getMessage();
         }
         $Evidence['dismiss'] = [$escaped, $Retired, $Reports];
         Connections::$Connections = $Peers;

         // @ The HTTP node's teardown: its buses closed, its registry emptied
         $Bus = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, STREAM_IPPROTO_IP);
         if ($Bus === false) {
            throw new RuntimeException('U819 could not open a datagram pair.');
         }
         $Pairs[] = $Bus;
         $HTTP = (new ReflectionClass(HTTP_Server_CLI::class))->newInstanceWithoutConstructor();
         $Buses = new ReflectionProperty(HTTP_Server_CLI::class, 'buses');
         $Buses->setValue($HTTP, ['U819' => [0 => $Bus]]);
         HTTP_Server_CLI::$Upgrades = ['U819' => ['wire' => static function (): void {}, 'detach' => static function (): void {}, 'limit' => 1]];
         Closure::bind(fn () => $this->disband(), $HTTP, HTTP_Server_CLI::class)();
         $Evidence['disband'] = [
            $Buses->getValue($HTTP),
            HTTP_Server_CLI::$Upgrades,
            is_resource($Bus[0]),
            is_resource($Bus[1]),
         ];

         // @ Its callers: a reload's unload() and a stop's conclude()
         //   (no metrics census here: conclude() would remove its directory)
         HTTP_Server_CLI::$Census = null;
         $Callers = [];
         foreach (['unload', 'conclude'] as $caller) {
            $Ends = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, STREAM_IPPROTO_IP);
            if ($Ends === false) {
               throw new RuntimeException('U819 could not open a datagram pair.');
            }
            $Pairs[] = $Ends;
            $Buses->setValue($HTTP, ['U819' => [0 => $Ends]]);
            HTTP_Server_CLI::$Upgrades = ['U819' => ['wire' => static function (): void {}, 'detach' => static function (): void {}, 'limit' => 1]];
            Closure::bind(fn () => $this->{$caller}(), $HTTP, HTTP_Server_CLI::class)();
            $Callers[$caller] = [
               $Buses->getValue($HTTP),
               HTTP_Server_CLI::$Upgrades,
               is_resource($Ends[0]),
            ];
         }
         $Evidence['callers'] = $Callers;
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         Connections::$Connections = $Peers;
         Throwables::$reporters = $PreviousReporters;
         HTTP_Server_CLI::$Upgrades = $SavedUpgrades;
         HTTP_Server_CLI::$Census = $SavedCensus;
         TCP_Server_CLI::$connectionIdleTimeout = $previousIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
         }
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the fixture runs: {$Evidence['error']}"
      );
      yield assert(
         assertion: $Evidence['dismiss'] === ['', ['first', 'second'], [['U819 first failed to retire', 'Retire', '127.0.0.1']]],
         description: 'the retire pass reports a unit that throws and retires the next one; a connection with no resident unit is skipped: '
            . json_encode($Evidence['dismiss'])
      );
      yield assert(
         assertion: $Evidence['disband'] === [[], [], false, false],
         description: 'disband() closes the HTTP node\'s upgrade buses and empties its protocol registry: ' . json_encode($Evidence['disband'])
      );
      yield assert(
         assertion: $Evidence['callers'] === ['unload' => [[], [], false], 'conclude' => [[], [], false]],
         description: 'unload() and conclude() both tear the upgrade buses and the registry down: ' . json_encode($Evidence['callers'])
      );
   }
);
