<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit\Algorithms;


return new Test(
   description: 'RateLimit: an IPv4 client of a dual-stack listener is limited by its IPv4 address',
   test: function () {
      $createMocks = require __DIR__ . '/0.mock.php';
      $Passthrough = static fn (object $Request, object $Response): object => $Response;
      $Clock = new Clock(100);
      $RateLimit = new RateLimit(
         limit: 2,
         window: 60,
         algorithm: Algorithms::Fixed,
         clock: $Clock,
         Cache: new Cache(['driver' => 'memory', 'prefix' => 'mapped:', 'clock' => $Clock]),
         scope: 'mapped',
      );
      $send = static function (string $peer) use ($RateLimit, $createMocks, $Passthrough): int {
         [$Request, $Response] = $createMocks(requestProps: ['peer' => $peer]);

         return $RateLimit->process($Request, $Response, $Passthrough)->code;
      };
      $mask = static fn (string $IP, int $prefix = 64): string
         => (fn (): string => RateLimit::mask($IP, $prefix))->bindTo(null, RateLimit::class)();

      // # Behavior
      $first = [$send('::ffff:192.0.2.1'), $send('::ffff:192.0.2.1'), $send('::ffff:192.0.2.1')];
      yield assert(
         assertion: $first === [200, 200, 429] && $send('::ffff:192.0.2.2') === 200,
         description: 'One mapped client that spent its limit leaves another one its own'
      );
      yield assert(
         assertion: $send('192.0.2.1') === 429 && $send('::1') === 200 && $send('2001:db8::1') === 200,
         description: 'The mapped and the plain form of one address share one counter; IPv6 clients have others'
      );

      // # The address a trusted proxy forwards is the one that arrives mapped: the
      //   transport peer is already IPv4 by then (Peer::parse())
      $Forwarded = new RateLimit(
         limit: 1,
         window: 60,
         trustForwarded: true,
         algorithm: Algorithms::Fixed,
         clock: $Clock,
         Cache: new Cache(['driver' => 'memory', 'prefix' => 'forwarded:', 'clock' => $Clock]),
         scope: 'forwarded',
      );
      $codes = [];
      foreach (['::ffff:192.0.2.1', '::ffff:192.0.2.2', '::ffff:192.0.2.1'] as $address) {
         [$Request, $Response] = $createMocks(requestProps: ['peer' => '127.0.0.1', 'address' => $address]);
         $codes[] = $Forwarded->process($Request, $Response, $Passthrough)->code;
      }
      yield assert(
         assertion: $codes === [200, 200, 429],
         description: 'Two mapped addresses behind a trusted proxy have separate limits: ' . json_encode($codes)
      );

      // # Keys
      yield assert(
         assertion: $mask('::ffff:192.0.2.1') === '192.0.2.1'
            && $mask('::FFFF:c000:201') === '192.0.2.1'
            && $mask('::ffff:192.0.2.1', 128) === '192.0.2.1'
            && $mask('192.0.2.1') === '192.0.2.1'
            && $mask('not-an-ip') === 'not-an-ip',
         description: 'Every spelling of a mapped address is its IPv4 address'
      );
      yield assert(
         assertion: $mask('2001:db8::1') === '2001:db8::/64'
            && $mask('2001:db8::dead:beef') === '2001:db8::/64'
            && $mask('::1') === '::/64'
            && $mask('::192.0.2.1') === '::/64'
            && $mask('::fffe:192.0.2.1') === '::/64',
         description: 'Any other IPv6 address is still aggregated to its network'
      );
   }
);
