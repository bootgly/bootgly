<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Faults;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Events;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Suspects;


return new Test(
   description: 'It should end the dial, blaming no address, when the connect hook closes the connection',
   test: new Assertions(Case: function (): Generator {
      // ! Two reachable upstreams on one port: 127.0.0.2 and 127.0.0.3
      $First = @stream_socket_server('tcp://127.0.0.2:0', $code, $message);
      // ? A system with only 127.0.0.1 on its loopback (macOS without an alias)
      if ($First === false) {
         yield new Assertion(description: '127.0.0.2 cannot be bound: a closing hook is not measured')->skip();

         return;
      }
      $port = (int) explode(':', (string) stream_socket_get_name($First, false))[1];
      $Second = @stream_socket_server("tcp://127.0.0.3:{$port}", $code, $message);
      if ($Second === false) {
         fclose($First);

         yield new Assertion(description: "port {$port} is taken on 127.0.0.3: a closing hook is not measured")->skip();

         return;
      }
      // ! No memory of either address on this port
      Suspects::clear('127.0.0.2', $port);
      Suspects::clear('127.0.0.3', $port);
      // ! What each upstream received from the dials so far (one accept each)
      $receive = static function () use ($First, $Second): array {
         $received = [];
         foreach (['127.0.0.2' => $First, '127.0.0.3' => $Second] as $address => $Listener) {
            $Peer = @stream_socket_accept($Listener, 0.3);
            $received[$address] = null;
            if ($Peer !== false) {
               stream_set_timeout($Peer, 1);
               $received[$address] = trim((string) fread($Peer, 64));
               fclose($Peer);
            }
         }

         return $received;
      };

      // ! A one-shot notifier: its connect hook sends one event and closes the connection
      $fired = 0;
      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
      $Client->configure(new TCP_Client_CLI\Configs(host: 'notify.test', port: $port));
      $Client->connectTimeout = 2;
      $Client->Resolution = static fn (): array => ['127.0.0.2', '127.0.0.3'];
      $Client->on(Events::ClientConnect, static function ($Socket, $Connection) use (&$fired): void {
         $fired++;
         fwrite($Socket, "event#{$fired}\n");
         $Connection->close();
      });
      $errors = $Client->Connections->errors['connection'];

      // @ By name: the first address is reached, and its hook closes the connection
      $Socket = @$Client->connect();
      $received = $receive();
      $shown = json_encode([$Socket !== false, $fired, $received]);

      yield new Assertion(
         description: 'the hook runs once, on the first address: the next address is never dialed',
         fallback: "The dial went on past a closing hook: {$shown}"
      )
         ->expect([$Socket, $fired, $received])
         ->to->be([false, 1, ['127.0.0.2' => 'event#1', '127.0.0.3' => null]])
         ->assert();

      $outcome = [
         $Client->Connections->Fault,
         $Client->Connections->errors['connection'] - $errors,
         Suspects::split(['127.0.0.2', '127.0.0.3'], $port)[1],
      ];
      $shown = json_encode([$outcome[0]?->name, $outcome[1], $outcome[2]]);

      yield new Assertion(
         description: 'a closing hook is a local outcome: one error, and no address becomes a suspect',
         fallback: "A closing hook was not reported as a local outcome: {$shown}"
      )
         ->expect($outcome)
         ->to->be([Faults::Local, 1, []])
         ->assert();

      // @ By literal (no lookup): the one dial ends the same way
      $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.2', port: $port));
      $Socket = @$Client->connect();
      $received = $receive();
      $shown = json_encode([$Socket !== false, $fired, $received, $Client->Connections->Fault?->name]);

      yield new Assertion(
         description: 'on a literal host, a closing hook is a local outcome too',
         fallback: "A closing hook on a literal host was misreported: {$shown}"
      )
         ->expect([$Socket, $fired, $received, $Client->Connections->Fault])
         ->to->be([false, 2, ['127.0.0.2' => 'event#2', '127.0.0.3' => null], Faults::Local])
         ->assert();

      // ! Leave no entry behind for the next cases
      Suspects::clear('127.0.0.2', $port);
      Suspects::clear('127.0.0.3', $port);
      fclose($First);
      fclose($Second);
   })
);
