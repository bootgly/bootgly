<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\DNS_Client_CLI\Tests\Names;


use const JSON_INVALID_UTF8_SUBSTITUTE;
use const STREAM_SERVER_BIND;
use function array_column;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function fclose;
use function is_string;
use function json_encode;
use function microtime;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_get_name;
use function stream_socket_recvfrom;
use function stream_socket_sendto;
use function stream_socket_server;
use function strrpos;
use function substr;
use Fiber;

use Bootgly\ABI\Data\DNS;
use Bootgly\ABI\Data\DNS\Message;
use Bootgly\ABI\Data\DNS\Message\Question;
use Bootgly\ABI\Data\DNS\Message\Record;
use Bootgly\ABI\IO\Resolver;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\DNS_Client_CLI\Answer;
use Bootgly\WPI\Nodes\DNS_Client_CLI\tests\fixtures\Harness;


return new Test(
   description: 'DNS_Client_CLI names: read in presentation form, asked, cached and matched in their canonical form',
   test: function () {
      $Harness = Harness::start('dns-names');
      $NS = $Harness->Nameserver;
      $DNS = new DNS_Client_CLI()->configure($Harness->configure());
      $Bridge = static fn (mixed $value = null): mixed => Fiber::suspend($value);
      // ! A system resolver that records the names it is given and answers nothing
      $seen = [];
      $Ladder = new Resolver(
         Lookup: static function (string $host) use (&$seen): false {
            $seen[] = $host;
            return false;
         },
         List: static function (string $host) use (&$seen): false {
            $seen[] = $host;
            return false;
         },
         Query: static fn (string $host): false => false
      );
      $asked = static fn (): array => array_column($NS->log(), 'name');
      $read = static fn (Answer $Answer): array => [
         $Answer->Outcome->name, $Answer->name, array_map(static fn (Record $Record): mixed => $Record->data, $Answer->Records),
      ];
      $show = static fn (mixed $value): string => (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);

      try {
         // @ Names that need an escape: answered at once, one query each, under their canonical form
         //   (a space, raw UTF-8, a tab, DEL, a non-canonical escape, a last label ending in `\.`)
         $names = [
            'Foo Bar.test' => 'foo\\032bar.test',
            "m\xC3\xBCnchen.test" => 'm\\195\\188nchen.test',
            "tab\x09here.test" => 'tab\\009here.test',
            "del\x7F.test" => 'del\\127.test',
            'A\\066c.test' => 'abc.test',
            'end.dot\\.' => 'end.dot\\.',
         ];
         $expected = [];
         $octet = 1;
         foreach ($names as $canonical) {
            $NS->script($canonical, DNS::TYPE_A, ['answers' => [[$canonical, DNS::TYPE_A, 60, "192.0.2.{$octet}"]]]);
            $expected[] = ['Answered', $canonical, ["192.0.2.{$octet}"]];
            $octet++;
         }
         $Answers = [];
         $started = microtime(true);
         foreach (array_keys($names) as $name) {
            $Answers[] = $read($DNS->query($name, DNS::TYPE_A));
         }
         $elapsed = microtime(true) - $started;
         $shown = $show([$Answers, $asked(), $elapsed]);
         // ! One try per lookup: a dropped answer would be `Failed`, and asked again by nobody
         yield assert(
            assertion: $Answers === $expected && $asked() === array_values($names),
            description: "a name holding a space, UTF-8, a tab, DEL, a non-canonical escape or a trailing `\\.` is answered by its first query: {$shown}"
         );

         // @ A last label ending in `\.` along a CNAME chain and under its zone's SOA: kept whole
         $NS->script('alias.test', DNS::TYPE_A, ['answers' => [
            ['alias.test', DNS::TYPE_CNAME, 60, 'tail.dot\\.'], ['tail.dot\\.', DNS::TYPE_A, 60, '192.0.2.7'],
         ]]);
         $NS->script('void.zone\\.', DNS::TYPE_A, ['authorities' => [['zone\\.', DNS::TYPE_SOA, 60, [
            'mname' => 'ns.zone\\.', 'rname' => 'admin.zone\\.', 'serial' => 1, 'refresh' => 60, 'retry' => 60, 'expire' => 60, 'minimum' => 20,
         ]]]]);
         $Chain = $DNS->query('alias.test', DNS::TYPE_A);
         $Void = $DNS->query('void.zone\\.', DNS::TYPE_A);
         $shown = $show([$read($Chain), $read($Void), $Void->TTL]);
         yield assert(
            assertion: $read($Chain) === ['Answered', 'tail.dot\\.', ['192.0.2.7']]
               && $read($Void) === ['Empty', 'void.zone\\.', []] && $Void->TTL === 20,
            description: "a CNAME target and an SOA owner ending in `\\.` are matched whole: {$shown}"
         );

         // @ Other spellings of those names: their cache entries, no other query
         $queries = count($NS->log());
         $Spellings = [
            $read($DNS->query('FOO\\032bar.TEST.', DNS::TYPE_A)),
            $read($DNS->query('foo\\ bar.test', DNS::TYPE_A)),
            $read($DNS->query("M\xC3\xBCNCHEN.test", DNS::TYPE_A)),
         ];
         $shown = $show([$Spellings, $queries, count($NS->log())]);
         yield assert(
            assertion: $Spellings === [$expected[0], $expected[0], $expected[1]] && count($NS->log()) === $queries,
            description: "another spelling of a name (case, an escape, a trailing dot) reads its cache entry: {$shown}"
         );

         // @ Decoys for an escaped name (wrong id, name, type, class, opcode, QR, size, source): never
         //   read, never cached
         $NS->reset();
         $spoofed = 'spoof\\032me.test';
         $decoy = static fn (string $spoof, string $IP, int $type = DNS::TYPE_A): array => [
            'spoof' => $spoof, 'answers' => [[$spoofed, $type, 60, $IP]],
         ];
         $NS->script($spoofed, DNS::TYPE_A, [
            'answers' => [[$spoofed, DNS::TYPE_A, 60, '192.0.2.31']],
            'decoys' => [
               $decoy('id', '198.51.100.66'),
               $decoy('name', '198.51.100.67'),
               $decoy('type', '2001:db8::66', DNS::TYPE_AAAA),
               $decoy('class', '198.51.100.71'),
               $decoy('opcode', '198.51.100.72'),
               $decoy('response', '198.51.100.68'),
               $decoy('size', '198.51.100.69'),
               $decoy('source', '198.51.100.70'),
            ],
         ]);
         $Spoofed = $DNS->query('Spoof Me.TEST.', DNS::TYPE_A);
         $Cached = $DNS->query('spoof me.test', DNS::TYPE_A);
         $shown = $show([$read($Spoofed), $read($Cached), $Spoofed->TTL, count($NS->log())]);
         yield assert(
            assertion: $read($Spoofed) === ['Answered', $spoofed, ['192.0.2.31']] && $Spoofed->TTL === 60
               && $read($Cached) === ['Answered', $spoofed, ['192.0.2.31']] && count($NS->log()) === 1,
            description: "decoys for an escaped name are ignored; the real answer is cached: {$shown}"
         );

         // @ Replies with the right id whose question differs only in its escapes, its labels or a
         //   non-ASCII byte are noise; one that differs in ASCII case only is the answer (RFC 4343)
         $Socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
         $local = (string) stream_socket_get_name($Socket, false);
         stream_set_blocking($Socket, false);
         // # Asked (canonical) => the questions of its replies, in order: near misses, then the answer
         $Replies = [
            'a\\032b.test' => ['a\\\\032b.test', 'a\\032b.test.test', 'A\\032B.TEST'],
            'a\\.b.test' => ['a.b.test', 'a\\.b\\.test', 'A\\.B.test'],
            'm\\195\\188nchen.test' => ['m\\195\\156nchen.test', 'm\\195\\188nchen\\.test', 'M\\195\\188NCHEN.test'],
         ];
         $Responder = static function () use ($Socket, $Replies): void {
            $served = 0;
            $until = microtime(true) + 5.0;
            // @@ Answer each query: a near miss carries the asked name's record, so only the question tells it apart
            while ($served < count($Replies) && microtime(true) < $until) {
               $bytes = @stream_socket_recvfrom($Socket, 65535, 0, $peer);
               if (is_string($bytes) === false || $bytes === '') {
                  Fiber::suspend(Readiness::read($Socket, microtime(true) + 0.5));
                  continue;
               }
               $Query = DNS::decode($bytes);
               if ($Query instanceof Message === false || $Query->Questions === []) {
                  continue;
               }
               $Question = $Query->Questions[0];
               $questions = $Replies[$Question->name] ?? [];
               $last = count($questions) - 1;
               foreach ($questions as $index => $name) {
                  $real = $index === $last;
                  $Reply = DNS::encode(new Message(
                     id: $Query->id,
                     response: true,
                     recursion: true,
                     recursive: true,
                     Questions: [new Question($name, $Question->type)],
                     Answers: [new Record(
                        $real ? $name : $Question->name, $Question->type, 60, $real ? "192.0.2.4{$served}" : "198.51.100.1{$index}"
                     )]
                  ));
                  if (is_string($Reply)) {
                     @stream_socket_sendto($Socket, $Reply, 0, (string) $peer);
                  }
               }
               $served++;
            }
         };
         $Near = new DNS_Client_CLI()->configure($Harness->configure(['port' => (int) substr($local, (int) strrpos($local, ':') + 1)]));
         $Results = [];
         Harness::run([
            static function () use ($Near, $Bridge, $read, &$Results): void {
               foreach (['a b.test', 'a\\.b.test', "m\xC3\xBCnchen.test"] as $name) {
                  $Results[] = $read($Near->query($name, DNS::TYPE_A, $Bridge));
               }
            },
            $Responder,
         ], 8.0);
         fclose($Socket);
         $shown = $show($Results);
         yield assert(
            assertion: $Results === [
               ['Answered', 'a\\032b.test', ['192.0.2.40']],
               ['Answered', 'a\\.b.test', ['192.0.2.41']],
               ['Answered', 'm\\195\\188nchen.test', ['192.0.2.42']],
            ],
            description: "a reply whose question is another wire name is dropped, one in another ASCII case is read: {$shown}"
         );

         // @ resolve() on a worker loop: the search list joins the canonical name (its length measured
         //   on the wire); the hosts file reads the name as given
         $NS->reset();
         $long = str_repeat('\\032', 32) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 60);
         foreach (['my\\032box.corp.test' => '192.0.2.51', "{$long}.corp.test" => '192.0.2.53'] as $candidate => $IP) {
            $NS->script($candidate, DNS::TYPE_A, ['answers' => [[$candidate, DNS::TYPE_A, 60, $IP]]]);
            $NS->script($candidate, DNS::TYPE_AAAA, ['answers' => []]);
         }
         $Worker = new DNS_Client_CLI()->configure($Harness->configure([
            'search' => ['corp.test'], 'ndots' => 5, 'Resolver' => $Ladder,
            'hosts' => $Harness->write('hosts', "192.0.2.52 m\xC3\xBCnchen.example\n"),
         ]));
         $Found = [];
         Harness::run([
            static function () use ($Worker, $Bridge, $long, &$Found): void {
               $Found[] = $Worker->resolve('My Box', $Bridge);
               $Found[] = $Worker->resolve("M\xC3\xBCnchen.example", $Bridge);
               $Found[] = $Worker->resolve($long, $Bridge);
            },
         ]);
         $candidates = array_values(array_unique($asked()));
         $shown = $show([$Found, $candidates, $seen]);
         yield assert(
            assertion: $Found === [['192.0.2.51'], ['192.0.2.52'], ['192.0.2.53']]
               && $candidates === ['my\\032box.corp.test', "{$long}.corp.test"] && $seen === [],
            description: "a parked resolve() asks the canonical name through the search list; the hosts file matches the name as given: {$shown}"
         );

         // @ Limits on the wire: an escape counts as the byte it stands for; a malformed escape is refused
         $NS->reset();
         $sixteen = str_repeat('\\032', 16) . '.test';
         // # 255 bytes on the wire in 256 characters: labels of 63 (one byte a space), 63, 63 and 61 bytes
         $widest = str_repeat('a', 62) . '\\032.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 61);
         $NS->script($sixteen, DNS::TYPE_A, ['answers' => [[$sixteen, DNS::TYPE_A, 60, '192.0.2.61']]]);
         $NS->script($widest, DNS::TYPE_A, ['answers' => [[$widest, DNS::TYPE_A, 60, '192.0.2.62']]]);
         $Wide = [$read($DNS->query($sixteen, DNS::TYPE_A)), $read($DNS->query($widest, DNS::TYPE_A))];
         $Wired = new DNS_Client_CLI()->configure($Harness->configure(['Resolver' => $Ladder]));
         $refused = [str_repeat('\\032', 64) . '.test', "{$widest}d", 'a\\', 'a\\25.test', '\\256.test'];
         $Refusals = [];
         foreach ($refused as $name) {
            $Refusals[] = [$DNS->query($name, DNS::TYPE_A)->Outcome->name, $Wired->resolve($name)];
         }
         $shown = $show([$Wide, $Refusals, $asked(), $seen]);
         yield assert(
            assertion: $Wide === [['Answered', $sixteen, ['192.0.2.61']], ['Answered', $widest, ['192.0.2.62']]]
               && $Refusals === array_map(static fn (): array => ['Failed', []], $refused)
               && $asked() === [$sixteen, $widest] && $seen === [],
            description: "a label of 16 escaped bytes and a 255-byte name are asked; 64 bytes, 256 bytes and a malformed escape are refused unasked: {$shown}"
         );

         // @ Off a worker the system resolver reads the name as given (its escapes are its own to parse)
         $Wired->resolve('Foo Bar.Test');
         $Wired->resolve('foo\\032bar.test.');
         $shown = $show($seen);
         yield assert(
            assertion: $seen === ['foo bar.test', 'foo\\032bar.test.'],
            description: "a blocking resolve() hands the system resolver the name as given, lowercased: {$shown}"
         );

         // @ On a worker, `myhostname` before `dns`: the machine's own name is read as the asked one
         //   is, so every spelling of it goes to the system resolver (as given) whatever bytes it
         //   holds; another name is asked over DNS
         $NS->reset();
         $seen = [];
         $nsswitch = $Harness->write('nsswitch', "hosts: files myhostname dns\n");
         // # Host name => names asked: its text, another case with the root's dot, an escape; another name
         $hostnames = [
            "M\xC3\xBCnchen." => ["m\xC3\xBCnchen", "M\xC3\xBCnchen.", 'm\\195\\188nchen', "m\xC3\xBCnchen.corp"],
            'My Box' => ['my box', 'MY BOX.', 'My\\032box', 'my'],
         ];
         foreach ($hostnames as $hostname => $spellings) {
            $Machine = new DNS_Client_CLI()->configure($Harness->configure([
               'hostname' => $hostname, 'search' => ['corp.test'], 'nsswitch' => $nsswitch, 'Resolver' => $Ladder,
            ]));
            Harness::run([
               static function () use ($Machine, $Bridge, $spellings): void {
                  foreach ($spellings as $spelling) {
                     $Machine->resolve($spelling, $Bridge);
                  }
               },
            ]);
         }
         $candidates = array_values(array_unique($asked()));
         $shown = $show([$seen, $candidates]);
         yield assert(
            assertion: $seen === ["m\xC3\xBCnchen", "m\xC3\xBCnchen.", 'm\\195\\188nchen', 'my box', 'my box.', 'my\\032box']
               && $candidates === ['m\\195\\188nchen.corp', 'm\\195\\188nchen.corp.corp.test', 'my.corp.test', 'my'],
            description: "a parked resolve() hands the machine's own name, in any spelling and whatever bytes it holds, to the system resolver: {$shown}"
         );
      }
      finally {
         $Harness->stop();
      }
   }
);
