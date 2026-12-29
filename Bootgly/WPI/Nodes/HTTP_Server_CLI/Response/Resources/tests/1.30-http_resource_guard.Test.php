<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests\HTTP\GuardResource;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SHUT_WR;
use const STREAM_SOCK_STREAM;
use function assert;
use function class_exists;
use function explode;
use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function in_array;
use function is_resource;
use function microtime;
use function pcntl_fork;
use function pcntl_waitpid;
use function str_contains;
use function stream_get_contents;
use function stream_select;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function stream_socket_shutdown;
use function strlen;
use function strrpos;
use function substr;
use function trim;
use Closure;
use Fiber;

use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Hop;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Reasons;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;
use Io\Poll\Context;


return new Test(
   description: 'Resources: HTTP response resource accepts Guard, enforces SSRF/Veto refusals on deferred Fibers (sync, batch, streaming), and populates peer address',
   test: function () {
      $Spawn = static function (string $bind, Closure $Answer): array {
         $Server = stream_socket_server("tcp://{$bind}:0", $ec, $em);
         $Stop = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         assert($Server !== false && $Stop !== false);
         $name = (string) stream_socket_get_name($Server, false);
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);

         $pid = pcntl_fork();
         assert($pid >= 0);
         if ($pid === 0) {
            fclose($Stop[0]);
            $hits = 0;
            $deadline = hrtime(true) + 15_000_000_000;
            while (hrtime(true) < $deadline) {
               $Read = [$Server, $Stop[1]];
               $Write = $Except = null;
               if (@stream_select($Read, $Write, $Except, 1, 0) < 1) {
                  continue;
               }
               if (in_array($Stop[1], $Read, true)) {
                  break;
               }
               if (in_array($Server, $Read, true) === false) {
                  continue;
               }
               $Peer = @stream_socket_accept($Server, 0);
               if (is_resource($Peer) === false) {
                  continue;
               }
               $raw = '';
               while (str_contains($raw, "\r\n\r\n") === false) {
                  $c = @fread($Peer, 8192);
                  if ($c === false || $c === '') {
                     break;
                  }
                  $raw .= $c;
               }
               if ($raw !== '') {
                  $hits++;
                  [$line] = explode("\r\n", $raw, 2);
                  $target = explode(' ', $line)[1] ?? '/';
                  @fwrite($Peer, $Answer($target));
               }
               @fclose($Peer);
            }
            @fwrite($Stop[1], (string) $hits);
            @fclose($Stop[1]);
            @fclose($Server);
            exit(0);
         }

         fclose($Server);
         fclose($Stop[1]);

         return ['port' => $port, 'pid' => $pid, 'stop' => $Stop[0]];
      };

      $Reap = static function (array &$S): int {
         $hits = 0;
         if (is_resource($S['stop'] ?? null)) {
            @fwrite($S['stop'], '1');
            @stream_socket_shutdown($S['stop'], STREAM_SHUT_WR);
            $hits = (int) trim((string) @stream_get_contents($S['stop']));
            @fclose($S['stop']);
            $S['stop'] = null;
         }
         if (($S['pid'] ?? 0) > 0) {
            pcntl_waitpid($S['pid'], $st);
            $S['pid'] = 0;
         }

         return $hits;
      };

      $Victim = $Spawn('127.0.0.2', static fn (string $target): string =>
         "HTTP/1.1 200 OK\r\nContent-Length: 6\r\nConnection: close\r\n\r\nSECRET"
      );
      $victimPort = $Victim['port'];

      $Origin = $Spawn('127.0.0.1', static fn (string $target): string => match ($target) {
         '/to-victim' => "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.2:{$victimPort}/secret\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
         default => "HTTP/1.1 200 OK\r\nContent-Length: " . strlen("OK:{$target}") . "\r\nConnection: close\r\n\r\nOK:{$target}",
      });
      $originPort = $Origin['port'];

      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];
      $blockedOk = true;
      $allowedOk = true;

      try {
         foreach ($Loops as $Loop) {
            // ! Host reactor standing in for the worker's — restored on teardown
            $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
            if ($Loop === Poll::class) {
               $Connections = $Host->Connections;
               $Host->react(new Poll($Connections));
            }
            $Event = $Host->Event;
            $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
            TCP_Server_CLI::$Event = $Event;
            $Pump = static function (mixed $value = null) use ($Event): mixed {
               $Event->loop = true; // @phpstan-ignore-line (property on Select/Poll impl)
               $Event->defer(microtime(true) + 0.05, static function () use ($Event): void {
                  $Event->loop = false; // @phpstan-ignore-line (property on Select/Poll impl)
               });
               $Event->loop();

               return null;
            };

            $RunFiber = static function (Closure $Body) use ($Pump): mixed {
               $result = null;
               $done = false;
               $Fiber = new Fiber(static function () use ($Body, &$result, &$done): void {
                  $result = $Body();
                  $done = true;
               });
               $Token = Cancellation::open($Fiber);
               $Fiber->start();
               for ($slice = 0; $slice < 80 && $done === false; $slice++) {
                  $Fiber->isSuspended() ? $Fiber->resume() : $Pump();
               }
               $Token->finish();

               return $result;
            };

            try {
               // @ 1. Default Guard (Scopes::Public) blocks loopback upstream with Reasons::Address and 0 hits
               $Blocked = new HTTP(
                  host: '127.0.0.2',
                  port: $victimPort,
                  connectTimeout: 1,
                  timeout: 2,
                  Guard: new Guard(ports: [])
               );
               $Blocked->schedule($Pump);
               $rBlocked = $RunFiber(static function () use ($Blocked): array {
                  $R = $Blocked->request('GET', '/secret');

                  return [$R->code, $R->refusal, $R->address];
               });

               // @ 2. Guard with Scopes::Loopback + Veto works across sync, batch, and streaming Receive inside defer()
               $Guard = new Guard(
                  ports: [],
                  scopes: [Scopes::Loopback],
                  Veto: static fn (Hop $Hop): bool => $Hop->host === '127.0.0.1' && $Hop->URI !== '/deny'
               );
               $Allowed = new HTTP(
                  host: '127.0.0.1',
                  port: $originPort,
                  pool: ['max' => 2],
                  connectTimeout: 1,
                  timeout: 2,
                  Guard: $Guard
               );
               // Clear pin() so Guard::$Veto alone governs cross-origin redirect to 127.0.0.2
               $Allowed->Client->Redirection = null;
               $Allowed->schedule($Pump);
               $rAllowed = $RunFiber(static function () use ($Allowed): array {
                  $Sync = $Allowed->request('GET', '/sync');
                  $Redir = $Allowed->request('GET', '/to-victim');

                  $Allowed->batch();
                  $B1 = $Allowed->request('GET', '/b1');
                  $B2 = $Allowed->request('GET', '/deny');
                  $Allowed->drain();

                  $sinkBytes = '';
                  $StrDenied = $Allowed
                     ->on(RequestEvents::Receive, static function (string $c) use (&$sinkBytes): void {
                        $sinkBytes .= $c;
                     })
                     ->request('GET', '/deny');

                  return [
                     'sync' => [$Sync->code, $Sync->body, $Sync->address, $Sync->refusal],
                     'redir' => [$Redir->code, $Redir->refusal],
                     'b1' => [$B1->code, $B1->body, $B1->address],
                     'b2' => [$B2->code, $B2->refusal],
                     'str' => [$StrDenied->code, $StrDenied->refusal, $sinkBytes],
                  ];
               });
            }
            finally {
               if ($OldEvent !== null) {
                  TCP_Server_CLI::$Event = $OldEvent;
               }
            }

            if (
               ($Blocked->Client->Guard instanceof Guard) === false
               || $rBlocked !== [0, Reasons::Address, '']
            ) {
               $blockedOk = false;
            }
            if (
               ($rAllowed['sync'] ?? null) !== [200, 'OK:/sync', '127.0.0.1', null]
               || ($rAllowed['redir'] ?? null) !== [0, Reasons::Redirect]
               || ($rAllowed['b1'] ?? null) !== [200, 'OK:/b1', '127.0.0.1']
               || ($rAllowed['b2'] ?? null) !== [0, Reasons::Redirect]
               || ($rAllowed['str'] ?? null) !== [0, Reasons::Redirect, '']
            ) {
               $allowedOk = false;
            }
         }
      }
      finally {
         $Reap($Origin);
         $victimHits = $Reap($Victim);
      }

      yield assert(
         assertion: $blockedOk && $victimHits === 0,
         description: 'HTTP resource wires Guard to embedded client and blocks disallowed IP with Reasons::Address and 0 victim hits across Select and Poll'
      );

      yield assert(
         assertion: $allowedOk,
         description: 'HTTP resource enforces Guard across deferred sync, cross-origin redirect, batch, and streaming Receive across Select and Poll'
      );
   }
);
