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
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;


/**
 * A route's WebSocket endpoint (`WS_Server_CLI\Upgrade`) decides an upgrade
 * with no effect on the connection, secure by default.
 *
 * - The handshake: malformed `400`, unsupported version `426` (with the
 *   version it speaks), `Connection: close` `400`, any `Expect` `417`.
 * - The Origin (Cross-Site WebSocket Hijacking): the server's own origin — the
 *   `Origin` authority equals the `Host`, case and default port aside, the
 *   scheme ignored on plaintext and required on TLS — or an allowed one; no
 *   `Origin` passes, `null` never does. An incoming `Origin` is read as a
 *   browser sends it (a label that starts or ends with a hyphen included);
 *   only the configured entries take the strict host form. Even an `['*']`
 *   endpoint refuses what is not a serialized origin (a path, userinfo).
 * - The identity: a request the route left unauthenticated is refused `403`
 *   unless the endpoint is `anonymous`, with one warning per worker — a
 *   second endpoint (one a route builds per request) logs no second one.
 * - The order: handshake, `Connection: close`, `Expect`, Origin, identity.
 *
 * Also: the `origins` list is validated and normalized at construction, and
 * `on()` takes only the session events, once each.
 */
return new Test(
   description: 'A WebSocket Upgrade endpoint should negotiate the handshake, the Origin and the identity, in order',
   test: function () {
      $Evidence = [
         'error' => '',
         'origins' => null,
         'invalid' => null,
         'messages' => null,
         'on' => null,
         'codes' => null,
         'accepted' => null,
         'negotiated' => null,
         'warnings' => null,
         'registry' => null,
      ];
      $SavedUpgrades = HTTP_Server_CLI::$Upgrades;
      $previousSegments = Display::$segments;
      $PreviousTap = Logger::$Tap;
      $Warned = new ReflectionProperty(Upgrade::class, 'warned');
      $previousWarned = $Warned->getValue();

      try {
         // ! A worker that logged nothing yet
         $Warned->setValue(null, []);
         // ! Warnings land on a tap, never on the terminal
         Display::$segments = Display::NONE;
         $Tap = new Memory;
         Logger::$Tap = $Tap;

         // @ Construction registers the protocol with the HTTP node, once, sized
         //   for the largest message any endpoint relays
         HTTP_Server_CLI::$Upgrades = [];
         new Upgrade(maxMessageSize: 100, maxFrameSize: 10);
         $first = HTTP_Server_CLI::$Upgrades[Upgrade::class]['limit'] ?? null;
         new Upgrade(maxMessageSize: 50, maxFrameSize: 5);
         $smaller = HTTP_Server_CLI::$Upgrades[Upgrade::class]['limit'] ?? null;
         new Upgrade(maxMessageSize: 1000, maxFrameSize: 24);
         $Entry = HTTP_Server_CLI::$Upgrades[Upgrade::class] ?? [];
         $Evidence['registry'] = [
            array_keys(HTTP_Server_CLI::$Upgrades) === [Upgrade::class],
            $first,
            $smaller,
            $Entry['limit'] ?? null,
            ($Entry['wire'] ?? null) instanceof Closure && ($Entry['detach'] ?? null) instanceof Closure,
         ];

         // @ Construction: the origins list, lowercased and with its default port
         $Evidence['origins'] = [
            new Upgrade(origins: ['https://App.Example.com'])->origins,
            new Upgrade(origins: ['http://a.test:8080', 'https://b.test:443', 'http://[::1]'])->origins,
            new Upgrade(origins: ['*'])->origins,
            new Upgrade()->origins,
         ];
         $Invalid = [];
         $Messages = [];
         foreach ([
            'trailing slash' => ['https://a.test/'],
            'path' => ['https://a.test/app'],
            'userinfo' => ['https://user@a.test'],
            'no scheme' => ['a.test'],
            'star with others' => ['*', 'https://a.test'],
            'null' => ['null'],
            'port out of range' => ['https://a.test:70000'],
            'wildcard' => ['https://*.example.com'],
            'non-ASCII' => ['https://bücher.example'],
            'percent' => ['https://app%2eexample.com'],
            'whitespace' => [' https://a.test'],
         ] as $case => $origins) {
            try {
               new Upgrade(origins: $origins);
               $Invalid[$case] = 'accepted';
            }
            catch (InvalidArgumentException $Exception) {
               $Invalid[$case] = 'refused';
               $Messages[$case] = $Exception->getMessage();
            }
         }
         $Evidence['invalid'] = $Invalid;
         // @ Each kind of bad entry says what is wrong with it
         $Evidence['messages'] = [
            str_contains($Messages['wildcard'] ?? '', 'has a wildcard'),
            str_contains($Messages['non-ASCII'] ?? '', 'is not ASCII'),
            str_contains($Messages['whitespace'] ?? '', 'whitespace or a control character'),
            str_contains($Messages['percent'] ?? '', 'is not a serialized origin'),
         ];

         // @ on(): the session events, once each; the Policy follows
         $Upgrade = new Upgrade(anonymous: true, maxFrameSize: 7, idleTimeout: 9);
         $Message = static fn ($Session, $Message): null => null;
         $Connected = static function ($Session): void {};
         $On = [];
         $On['chained'] = $Upgrade->on(Events::MessageReceived, $Message) === $Upgrade;
         $Upgrade->on(Events::Connected, $Connected);
         $On['policy'] = $Upgrade->Policy->Handler === $Message
            && $Upgrade->Policy->Connected === $Connected
            && $Upgrade->Policy->Disconnected === null
            && $Upgrade->Policy->maxFrameSize === 7
            && $Upgrade->Policy->idleTimeout === 9;
         foreach ([
            'duplicate' => Events::MessageReceived,
            'handshake' => Events::HandshakeRequested,
            'server' => Events::ServerStarted,
         ] as $case => $Event) {
            try {
               $Upgrade->on($Event, $Message);
               $On[$case] = 'accepted';
            }
            catch (InvalidArgumentException) {
               $On[$case] = 'refused';
            }
         }
         $Evidence['on'] = $On;

         // ! A request as the HTTP decoder leaves it for the route
         $Make = static function (
            array $Lines,
            string $method = 'GET',
            string $protocol = 'HTTP/1.1',
            string $scheme = 'http',
            mixed $identity = null
         ): Request {
            $Request = new Request;
            $Request->method = $method;
            $Request->protocol = $protocol;
            $Request->scheme = $scheme;
            $Request->identity = $identity;
            $Request->Header->define(implode("\r\n", $Lines) . "\r\n");

            return $Request;
         };
         $Head = static fn (string $host = 'app.test:8080', array $Extra = [], string $connection = 'Upgrade', bool $upgrade = true, string $version = '13'): array => [
            "Host: {$host}",
            ...($upgrade ? ['Upgrade: websocket'] : []),
            "Connection: {$connection}",
            'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==',
            "Sec-WebSocket-Version: {$version}",
            ...$Extra,
         ];
         $Anonymous = new Upgrade(anonymous: true);
         $Listed = new Upgrade(anonymous: true, origins: ['https://partner.test']);
         $Star = new Upgrade(anonymous: true, origins: ['*']);
         $Authenticated = new Upgrade();
         $Code = static function (Upgrade $Upgrade, Request $Request): int {
            $fields = [];

            return $Upgrade->negotiate($Request, $fields);
         };

         // @ Codes, each row one rule
         $Evidence['codes'] = [
            'well-formed, no Origin' => $Code($Anonymous, $Make($Head())),
            'POST' => $Code($Anonymous, $Make($Head(), method: 'POST')),
            'HTTP/1.0' => $Code($Anonymous, $Make($Head(), protocol: 'HTTP/1.0')),
            'plain GET' => $Code($Anonymous, $Make($Head(upgrade: false))),
            'version 8' => $Code($Anonymous, $Make($Head(version: '8'))),
            'Connection: Upgrade, close' => $Code($Anonymous, $Make($Head(connection: 'Upgrade, close'))),
            'Connection: keep-alive, Upgrade' => $Code($Anonymous, $Make($Head(connection: 'keep-alive, Upgrade'))),
            'Expect' => $Code($Anonymous, $Make($Head(Extra: ['Expect: 100-continue']))),
            'same origin' => $Code($Anonymous, $Make($Head(Extra: ['Origin: http://app.test:8080']))),
            'same origin, other case' => $Code($Anonymous, $Make($Head(Extra: ['Origin: http://APP.Test:8080']))),
            'cross origin' => $Code($Anonymous, $Make($Head(Extra: ['Origin: http://evil.test:8080']))),
            'null origin' => $Code($Anonymous, $Make($Head(Extra: ['Origin: null']))),
            'origin with a path' => $Code($Anonymous, $Make($Head(Extra: ['Origin: http://app.test:8080/']))),
            'repeated origin' => $Code($Anonymous, $Make($Head(Extra: ['Origin: http://app.test:8080', 'Origin: http://app.test:8080']))),
            'default port, both sides' => $Code($Anonymous, $Make($Head('app.test', ['Origin: http://app.test']))),
            'default port, explicit Host' => $Code($Anonymous, $Make($Head('app.test:80', ['Origin: http://app.test']))),
            'https page, plaintext server' => $Code($Anonymous, $Make($Head('app.test', ['Origin: https://app.test']))),
            'other port' => $Code($Anonymous, $Make($Head('app.test:8080', ['Origin: https://app.test']))),
            'IPv6' => $Code($Anonymous, $Make($Head('[::1]:8080', ['Origin: http://[::1]:8080']))),
            'IPv6 canonical' => $Code($Anonymous, $Make($Head('[0:0:0:0:0:0:0:1]:8080', ['Origin: http://[::1]:8080']))),
            'Host trailing LF' => $Code($Anonymous, $Make($Head("app.test:8080\n", ['Origin: http://app.test:8080']))),
            'Host leading zero port' => $Code($Anonymous, $Make($Head('app.test:08080', ['Origin: http://app.test:8080']))),
            'Origin leading zero port' => $Code($Anonymous, $Make($Head('app.test:8080', ['Origin: http://app.test:08080']))),
            'plaintext non-http scheme' => $Code($Anonymous, $Make($Head('app.test:8080', ['Origin: ftp://app.test:8080']))),
            'TLS, http page' => $Code($Anonymous, $Make($Head('app.test:8443', ['Origin: http://app.test:8443']), scheme: 'https')),
            'TLS, https page' => $Code($Anonymous, $Make($Head('app.test:8443', ['Origin: https://app.test:8443']), scheme: 'https')),
            'listed' => $Code($Listed, $Make($Head(Extra: ['Origin: https://partner.test']))),
            'listed, explicit port' => $Code($Listed, $Make($Head(Extra: ['Origin: https://partner.test:443']))),
            'listed host, other scheme' => $Code($Listed, $Make($Head(Extra: ['Origin: http://partner.test']))),
            'star' => $Code($Star, $Make($Head(Extra: ['Origin: https://anything.test']))),
            'star, null' => $Code($Star, $Make($Head(Extra: ['Origin: null']))),
            'same origin, hyphen-edge label' => $Code($Anonymous, $Make($Head('foo-.app.test:8080', ['Origin: http://foo-.app.test:8080']))),
            'star, browser-valid host' => $Code($Star, $Make($Head(Extra: ['Origin: http://a~b.test']))),
            'star, origin with a path' => $Code($Star, $Make($Head(Extra: ['Origin: http://a.test/app']))),
            'star, origin with userinfo' => $Code($Star, $Make($Head(Extra: ['Origin: http://u@a.test']))),
            'unauthenticated' => $Code($Authenticated, $Make($Head())),
            'unauthenticated, again' => $Code($Authenticated, $Make($Head())),
            'authenticated' => $Code($Authenticated, $Make($Head(), identity: 'user')),
         ];
         $warnings = count($Tap->Records);
         // @ A second endpoint in the same worker: refused, no second warning
         $Second = new Upgrade();
         $Evidence['codes']['unauthenticated, another endpoint'] = $Code($Second, $Make($Head()));
         $secondWarnings = count($Tap->Records);
         // ! A worker that logged nothing yet: an identity check reached below would warn
         $Warned->setValue(null, []);

         // @ The order: handshake < Connection: close < Expect < Origin < identity
         $Order = new Upgrade();
         $Evidence['codes'] += [
            'plain GET, cross origin' => $Code($Anonymous, $Make($Head(upgrade: false, Extra: ['Origin: http://evil.test']))),
            'close and Expect' => $Code($Anonymous, $Make($Head(connection: 'Upgrade, close', Extra: ['Expect: 100-continue']))),
            'Expect, cross origin' => $Code($Anonymous, $Make($Head(Extra: ['Expect: 100-continue', 'Origin: http://evil.test']))),
            'cross origin, unauthenticated' => $Code($Order, $Make($Head(Extra: ['Origin: http://evil.test']))),
         ];
         $Evidence['warnings'] = [
            $warnings,
            $secondWarnings,
            count($Tap->Records),
            $Tap->Records[0]->Level->name ?? null,
            str_contains($Tap->Records[0]->message ?? '', 'anonymous: true'),
         ];

         // @ What 101 hands to upgrade(), and what 426 answers with
         $fields = [];
         $Anonymous->negotiate($Make($Head()), $fields);
         $Evidence['accepted'] = $fields;
         $Refused = [];
         $Anonymous->negotiate($Make($Head(version: '8')), $Refused);
         $Chat = new Upgrade(anonymous: true, subprotocols: ['chat']);
         $Plain = new Upgrade(anonymous: true, compression: false);
         $Offered = $Head(Extra: ['Sec-WebSocket-Protocol: superchat, chat', 'Sec-WebSocket-Extensions: permessage-deflate']);
         $Chatted = [];
         $Chat->negotiate($Make($Offered), $Chatted);
         $Uncompressed = [];
         $Plain->negotiate($Make($Offered), $Uncompressed);
         $Evidence['negotiated'] = [
            $Refused,
            $Chatted['subprotocol'] ?? null,
            ($Chatted['extensions'] ?? [])['permessage-deflate'] ?? null,
            $Uncompressed['subprotocol'] ?? null,
            $Uncompressed['extensions'] ?? null,
         ];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ': ' . $Throwable->getMessage();
      }
      finally {
         HTTP_Server_CLI::$Upgrades = $SavedUpgrades;
         Display::$segments = $previousSegments;
         Logger::$Tap = $PreviousTap;
         $Warned->setValue(null, $previousWarned);
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the fixture runs: {$Evidence['error']}"
      );
      yield assert(
         assertion: $Evidence['registry'] === [true, 110, 110, 1024, true],
         description: 'each endpoint registers its protocol with the HTTP node, sized for the largest message: ' . json_encode($Evidence['registry'])
      );
      yield assert(
         assertion: $Evidence['origins'] === [
            ['https://app.example.com:443'],
            ['http://a.test:8080', 'https://b.test:443', 'http://[::1]:80'],
            ['*'],
            [],
         ],
         description: 'the origins list is lowercased with its default port made explicit: ' . json_encode($Evidence['origins'])
      );
      yield assert(
         assertion: $Evidence['invalid'] === array_fill_keys(
            [
               'trailing slash', 'path', 'userinfo', 'no scheme', 'star with others', 'null', 'port out of range',
               'wildcard', 'non-ASCII', 'percent', 'whitespace',
            ],
            'refused'
         ),
         description: 'an entry that is not a serialized origin is refused at construction: ' . json_encode($Evidence['invalid'])
      );
      yield assert(
         assertion: $Evidence['messages'] === [true, true, true, true],
         description: 'a wildcard, a non-ASCII host, whitespace and any other malformed entry each get their own message: ' . json_encode($Evidence['messages'])
      );
      yield assert(
         assertion: $Evidence['on'] === [
            'chained' => true,
            'policy' => true,
            'duplicate' => 'refused',
            'handshake' => 'refused',
            'server' => 'refused',
         ],
         description: 'on() takes each session event once, rebuilds the Policy, and refuses the handshake and server events: ' . json_encode($Evidence['on'])
      );
      yield assert(
         assertion: $Evidence['codes'] === [
            'well-formed, no Origin' => 101,
            'POST' => 400,
            'HTTP/1.0' => 400,
            'plain GET' => 400,
            'version 8' => 426,
            'Connection: Upgrade, close' => 400,
            'Connection: keep-alive, Upgrade' => 101,
            'Expect' => 417,
            'same origin' => 101,
            'same origin, other case' => 101,
            'cross origin' => 403,
            'null origin' => 403,
            'origin with a path' => 403,
            'repeated origin' => 403,
            'default port, both sides' => 101,
            'default port, explicit Host' => 101,
            'https page, plaintext server' => 101,
            'other port' => 403,
            'IPv6' => 101,
            'IPv6 canonical' => 101,
            'Host trailing LF' => 403,
            'Host leading zero port' => 403,
            'Origin leading zero port' => 403,
            'plaintext non-http scheme' => 403,
            'TLS, http page' => 403,
            'TLS, https page' => 101,
            'listed' => 101,
            'listed, explicit port' => 101,
            'listed host, other scheme' => 403,
            'star' => 101,
            'star, null' => 403,
            'same origin, hyphen-edge label' => 101,
            'star, browser-valid host' => 101,
            'star, origin with a path' => 403,
            'star, origin with userinfo' => 403,
            'unauthenticated' => 403,
            'unauthenticated, again' => 403,
            'authenticated' => 101,
            'unauthenticated, another endpoint' => 403,
            'plain GET, cross origin' => 400,
            'close and Expect' => 400,
            'Expect, cross origin' => 417,
            'cross origin, unauthenticated' => 403,
         ],
         description: 'each rule answers its code: ' . json_encode($Evidence['codes'])
      );
      yield assert(
         assertion: $Evidence['warnings'] === [1, 1, 1, 'Warning', true],
         description: 'an unauthenticated refusal warns once per worker, a second endpoint included, and an Origin refusal never reaches the identity rule: ' . json_encode($Evidence['warnings'])
      );
      yield assert(
         assertion: $Evidence['accepted'] === [
            'accept' => 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
            'subprotocol' => '',
            'extensions' => [],
         ],
         description: '101 hands the accept key, the subprotocol and the extensions to upgrade(): ' . json_encode($Evidence['accepted'])
      );
      yield assert(
         assertion: $Evidence['negotiated'] === [['Sec-WebSocket-Version' => '13'], 'chat', true, '', []],
         description: '426 answers the version it speaks; the subprotocol and the compression follow the endpoint: ' . json_encode($Evidence['negotiated'])
      );
   }
);
