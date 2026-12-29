<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Client_CLI\Tests\ResolutionLiteralsAndPort;


use function array_filter;
use function array_values;
use function assert;
use function explode;
use function fclose;
use function is_resource;
use function json_encode;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use Closure;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ABI\IO\Resolver;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI\Configs;


return new Test(
   description: 'It should apply $Resolution, $port and $resolveLiterals on WS_Client_CLI and strip brackets from default IPv6 peer_name',
   test: function () {
      $Server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      assert($Server !== false);
      $port = (int) explode(':', (string) stream_socket_get_name($Server, false))[1];

      // @ 1. Default resolveLiterals is false, bracketed IPv6 strips brackets, non-IPv6 bracketed hosts keep brackets
      $WS = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
      $defaultFlag = $WS->resolveLiterals;
      $WS->configure(new Configs(host: '[::1]', port: 8443, secure: []));
      $peerNameV6 = $WS->secure['peer_name'] ?? null;
      $WS->configure(new Configs(host: '[example.com]', port: 8443, secure: []));
      $peerNameHost = $WS->secure['peer_name'] ?? null;
      $WS->configure(new Configs(host: '[127.0.0.1]', port: 8443, secure: []));
      $peerNameV4 = $WS->secure['peer_name'] ?? null;
      yield assert(
         assertion: $defaultFlag === false
            && $peerNameV6 === '::1'
            && $peerNameHost === '[example.com]'
            && $peerNameV4 === '[127.0.0.1]',
         description: 'WS_Client_CLI defaults resolveLiterals to false, strips brackets only for valid IPv6 peer_name'
      );

      // @ 2. With resolveLiterals = true, IP literals and target port reach $Resolution and [] refuses dial (0 sockets accepted)
      $seen = [];
      $DNS = new DNS_Client_CLI();
      $WS = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
      $WS->connectTimeout = 0.5;
      $WS->resolveLiterals = true;
      $WS->Resolution = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $targetPort
      ) use ($DNS, &$seen): array {
         $seen[] = [$host, $targetPort];

         return array_values(array_filter(
            $DNS->resolve($host, $Wait, $deadline, $Reactor, $targetPort),
            static fn (string $address): bool => Resolver::classify($address) === Scopes::Public
         ));
      };

      $refused = [];
      foreach (['127.0.0.1', '[::ffff:127.0.0.1]', '[::1]'] as $literal) {
         $WS->configure(new Configs(host: $literal, port: $port));
         $refused[] = $WS->connect('/') === false;
      }
      $accepted = 0;
      while (($Peer = @stream_socket_accept($Server, 0.02)) !== false) {
         $accepted++;
         fclose($Peer);
      }

      $wsReport = (string) json_encode([$refused, $accepted, $seen]);
      yield assert(
         assertion: $refused === [true, true, true]
            && $accepted === 0
            && $seen === [['127.0.0.1', $port], ['[::ffff:127.0.0.1]', $port], ['[::1]', $port]],
         description: "WS_Client_CLI vets IP literals and target port through \$Resolution when resolveLiterals is true: {$wsReport}"
      );

      // @ 3. Disallowed port on a hostname also refuses dial via 5th $port argument
      $portSeen = null;
      $WS->Resolution = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $targetPort
      ) use (&$portSeen): array {
         $portSeen = [$host, $targetPort];

         return $targetPort === 443 ? ['127.0.0.1'] : [];
      };
      $WS->configure(new Configs(host: 'ws.example.test', port: $port));
      $portBlocked = $WS->connect('/') === false;
      while (($Peer = @stream_socket_accept($Server, 0.02)) !== false) {
         $accepted++;
         fclose($Peer);
      }

      yield assert(
         assertion: $portBlocked && $accepted === 0 && $portSeen === ['ws.example.test', $port],
         description: 'WS_Client_CLI passes target port to $Resolution and blocks disallowed ports'
      );

      // @ 4. Throwing $Resolution in open() rolls back both leader and follower reactor state cleanly
      $LeaderProp = new ReflectionProperty(WS_Client_CLI::class, 'Leader');
      $MultiProp = new ReflectionProperty(WS_Client_CLI::class, 'multi');

      $Leader = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
      $Leader->connectTimeout = 0.5;
      $Leader->resolveLiterals = true;
      $Leader->Resolution = static function (): array {
         throw new RuntimeException('ws policy refused');
      };
      $Leader->configure(new Configs(host: '127.0.0.1', port: $port));
      $openThrew = null;
      try {
         $Leader->open('/');
      }
      catch (RuntimeException $Exception) {
         $openThrew = $Exception->getMessage();
      }
      $afterThrowLeader = $LeaderProp->getValue();
      $afterThrowMulti = $MultiProp->getValue();

      $Next = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
      $Next->connectTimeout = 0.5;
      $Next->resolveLiterals = true;
      $Next->Resolution = static fn (): array => [];
      $Next->configure(new Configs(host: '127.0.0.1', port: $port));
      $nextResult = $Next->open('/');
      $afterFalseLeader = $LeaderProp->getValue();
      $afterFalseMulti = $MultiProp->getValue();

      // # Live leader + re-open throw while self::$open > 0 (must NOT clear Leader/multi) + follower throw rollback
      $LiveLeader = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
      $LiveLeader->connectTimeout = 1;
      $LiveLeader->configure(new Configs(host: '127.0.0.1', port: $port));
      $LeaderSocket = $LiveLeader->open('/');
      $leaderOpened = is_resource($LeaderSocket);
      $liveAdoptedDead = $LiveLeader->Event === $Leader->Event;

      $LiveLeader->resolveLiterals = true;
      $LiveLeader->Resolution = static function (): array {
         throw new RuntimeException('ws live leader reopen refused');
      };
      $reopenThrew = null;
      try {
         $LiveLeader->open('/');
      }
      catch (RuntimeException $Exception) {
         $reopenThrew = $Exception->getMessage();
      }
      $afterReopenLeader = $LeaderProp->getValue();
      $afterReopenMulti = $MultiProp->getValue();

      $Follower = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
      $Follower->connectTimeout = 0.5;
      $Follower->resolveLiterals = true;
      $Follower->Resolution = static function (): array {
         throw new RuntimeException('ws follower refused');
      };
      $Follower->configure(new Configs(host: '127.0.0.1', port: $port));
      $followerThrew = null;
      try {
         $Follower->open('/');
      }
      catch (RuntimeException $Exception) {
         $followerThrew = $Exception->getMessage();
      }

      $AcceptedLeader = @stream_socket_accept($Server, 0.5);
      if (is_resource($AcceptedLeader)) {
         fclose($AcceptedLeader);
      }
      WS_Client_CLI::run();
      fclose($Server);

      yield assert(
         assertion: $openThrew === 'ws policy refused'
            && $afterThrowLeader === null
            && $afterThrowMulti === false
            && $nextResult === false
            && $afterFalseLeader === null
            && $afterFalseMulti === false
            && $Next->Event !== $Leader->Event
            && $leaderOpened
            && $liveAdoptedDead === false
            && $reopenThrew === 'ws live leader reopen refused'
            && $afterReopenLeader === $LiveLeader
            && $afterReopenMulti === true
            && $followerThrew === 'ws follower refused'
            && $Follower->Event !== $LiveLeader->Event
            && $LeaderProp->getValue() === null
            && $MultiProp->getValue() === false,
         description: 'WS_Client_CLI::open() rolls back leader/multi on throw/false, keeps active leader when self::$open > 0, and rolls back follower reactor state'
      );
   }
);
