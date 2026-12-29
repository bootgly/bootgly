<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;


// ? M2 — the 16 MiB default makes the HTTP/2 response cap reachable without any setting: a
//   stream past maxResponseBytes must fail as 'Response Too Large' — deterministic, never
//   retried — not as the RST_STREAM code the client sent ('HTTP/2 Stream Error: Cancel').
return new Test(
   description: 'It should fail an HTTP/2 stream past maxResponseBytes as Response Too Large, without retrying it',
   test: new Assertions(Case: function (): Generator {
      $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
      $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: 8087, enableHTTP2: true));
      // @ Reset server counter before probing
      $Client->request(method: 'GET', URI: '/large-hits');

      $Client->maxResponseBytes = 65536;
      $Client->maxRetries = 1;
      $Client->retryDelay = 1.0;
      $Client->retryJitter = 0;

      $started = microtime(true);
      $Response = $Client->request(method: 'GET', URI: '/large-counted');
      $elapsed = microtime(true) - $started;

      yield new Assertion(description: "the stream fails as Response Too Large: {$Response->code} {$Response->status}")
         ->expect([$Response->code, $Response->status])
         ->to->be([0, 'Response Too Large'])
         ->assert();

      yield new Assertion(description: sprintf('no retry backoff was spent (%.2fs < 0.9s)', $elapsed))
         ->expect($elapsed < 0.9)
         ->to->be(true)
         ->assert();

      // @ Verify explicitly on the server that the capped request was sent once and never retried (HCLI-27)
      $Client->maxResponseBytes = 16_777_216;
      $Hits = $Client->request(method: 'GET', URI: '/large-hits');
      yield new Assertion(description: "server recorded exactly 1 hit for the over-cap request: {$Hits->Body->raw}")
         ->expect([$Hits->code, $Hits->Body->raw])
         ->to->be([200, '1'])
         ->assert();

      // @ Verify maxWireBytes is synced to Session::$wireLimit on both pooled (submit) and fresh (wire) h2c streamed calls
      $Client->maxWireBytes = 65536;
      $PooledWire = $Client->on(RequestEvents::Receive, static fn (): bool => true)->request(method: 'GET', URI: '/large-counted');
      yield new Assertion(description: "pooled h2c streamed call past maxWireBytes fails Response Too Large: {$PooledWire->code} {$PooledWire->status}")
         ->expect([$PooledWire->code, $PooledWire->status])
         ->to->be([0, 'Response Too Large'])
         ->assert();

      $Fresh = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
      $Fresh->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: 8087, enableHTTP2: true));
      $Fresh->maxResponseBytes = 16_777_216;
      $Fresh->maxWireBytes = 65536;
      $FreshWire = $Fresh->on(RequestEvents::Receive, static fn (): bool => true)->request(method: 'GET', URI: '/large-counted');
      yield new Assertion(description: "fresh h2c streamed call past maxWireBytes fails Response Too Large: {$FreshWire->code} {$FreshWire->status}")
         ->expect([$FreshWire->code, $FreshWire->status])
         ->to->be([0, 'Response Too Large'])
         ->assert();
   })
);
