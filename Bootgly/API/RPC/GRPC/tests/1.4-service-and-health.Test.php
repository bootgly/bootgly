<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC\Tests;


use function assert;
use function bin2hex;
use function count;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Field;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC;
use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Health;
use Bootgly\API\RPC\GRPC\Health\CheckRequest;
use Bootgly\API\RPC\GRPC\Health\CheckResponse;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;
use Bootgly\API\RPC\GRPC\Method;
use Bootgly\API\RPC\GRPC\Service;
use Bootgly\API\RPC\GRPC\Status;


final class SumRequest_1_4 extends Message
{
   // * Data
   #[Field(1, Types::Int32)]
   public int $a = 0;

   #[Field(2, Types::Int32)]
   public int $b = 0;
}

final class SumReply_1_4 extends Message
{
   // * Data
   #[Field(1, Types::Int32)]
   public int $result = 0;
}

abstract class AbstractMsg_1_4 extends Message {}


return new Test(
   description: 'gRPC Calls, Method, Service descriptors, Health Protobuf round-trip, Watch & GRPC::serve()',
   test: function () {
      // # Calls enum cardinalities
      yield assert(
         assertion: count(Calls::cases()) === 4
            && Calls::Unary->value === 'unary'
            && Calls::ServerStream->value === 'server_stream'
            && Calls::ClientStream->value === 'client_stream'
            && Calls::BidiStream->value === 'bidi_stream',
         description: 'Calls enum exposes all 4 gRPC call cardinalities'
      );

      // # Method validation and Service registration / O(1) resolution
      $Service = new Service('benchmark.BenchmarkService');
      $Service->bind(
         name: 'GetSum',
         Call: Calls::Unary,
         request: SumRequest_1_4::class,
         response: SumReply_1_4::class,
         Handler: static function (SumRequest_1_4 $Request): SumReply_1_4 {
            $Reply = new SumReply_1_4;
            $Reply->result = $Request->a + $Request->b;

            return $Reply;
         },
         maxReceiveSize: 1024,
         maxSendSize: 2048,
      );

      $Resolved = $Service->resolve('GetSum');
      $Matched = $Service->match('/benchmark.BenchmarkService/GetSum');
      $Req = new SumRequest_1_4;
      $Req->a = 19;
      $Req->b = 23;
      $Out = $Resolved !== null ? ($Resolved->Handler)($Req) : null;

      yield assert(
         assertion: $Service->name === 'benchmark.BenchmarkService'
            && $Resolved !== null
            && $Resolved === $Matched
            && $Resolved->Call === Calls::Unary
            && $Resolved->request === SumRequest_1_4::class
            && $Resolved->response === SumReply_1_4::class
            && $Resolved->maxReceiveSize === 1024
            && $Resolved->maxSendSize === 2048
            && $Service->resolve('Missing') === null
            && $Service->match('/benchmark.BenchmarkService/Missing') === null
            && $Out instanceof SumReply_1_4
            && $Out->result === 42,
         description: 'Service::bind(), resolve() and match() register and invoke typed gRPC Methods'
      );

      // # Method & Service invalid input rejections
      $invalidMethodInputsOk = true;
      $badMethods = [
         ['', SumRequest_1_4::class, SumReply_1_4::class, null, null],
         ['1Bad', SumRequest_1_4::class, SumReply_1_4::class, null, null],
         ['Bad/Name', SumRequest_1_4::class, SumReply_1_4::class, null, null],
         ['Bad.Name', SumRequest_1_4::class, SumReply_1_4::class, null, null],
         ['Ok', stdClass::class, SumReply_1_4::class, null, null],
         ['Ok', Message::class, SumReply_1_4::class, null, null],
         ['Ok', AbstractMsg_1_4::class, SumReply_1_4::class, null, null],
         ['Ok', SumRequest_1_4::class, stdClass::class, null, null],
         ['Ok', SumRequest_1_4::class, SumReply_1_4::class, -1, null],
         ['Ok', SumRequest_1_4::class, SumReply_1_4::class, null, -5],
      ];
      foreach ($badMethods as [$name, $req, $res, $maxRx, $maxTx]) {
         try {
            /** @phpstan-ignore argument.type */
            new Method($name, Calls::Unary, $req, $res, static fn (): null => null, $maxRx, $maxTx);
            $invalidMethodInputsOk = false;
            break;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }

      $invalidServicesOk = true;
      foreach (['', '.leading', 'trailing.', 'a..b', '1pkg.Svc', 'pkg/Svc', 'pkg Svc'] as $badSvc) {
         try {
            new Service($badSvc);
            $invalidServicesOk = false;
            break;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }

      $dupMethodRejected = false;
      try {
         $Service->add(new Method('GetSum', Calls::Unary, SumRequest_1_4::class, SumReply_1_4::class, static fn (): null => null));
      }
      catch (InvalidArgumentException) {
         $dupMethodRejected = true;
      }

      yield assert(
         assertion: $invalidMethodInputsOk === true
            && $invalidServicesOk === true
            && $dupMethodRejected === true,
         description: 'Method and Service validate identifiers, concrete Message classes, size caps and duplicates'
      );

      // # Health CheckRequest / CheckResponse Protobuf wire round-trip
      $HealthReq = new CheckRequest;
      $HealthReq->service = 'foo.Bar';
      $reqWire = Protobuf::encode($HealthReq);
      $DecodedReq = Protobuf::decode($reqWire, CheckRequest::class);

      $HealthRep = new CheckResponse;
      $HealthRep->status = Statuses::Serving;
      $repWire = Protobuf::encode($HealthRep);
      $DecodedRep = Protobuf::decode($repWire, CheckResponse::class);

      $UnknownRep = new CheckResponse;
      $NotServingRep = new CheckResponse;
      $NotServingRep->status = Statuses::NotServing;
      $SvcUnknownRep = new CheckResponse;
      $SvcUnknownRep->status = Statuses::ServiceUnknown;

      yield assert(
         assertion: bin2hex($reqWire) === '0a07666f6f2e426172'
            && $DecodedReq->service === 'foo.Bar'
            && bin2hex($repWire) === '0801'
            && $DecodedRep->status === Statuses::Serving
            && Protobuf::encode($UnknownRep) === ''
            && bin2hex(Protobuf::encode($NotServingRep)) === '0802'
            && bin2hex(Protobuf::encode($SvcUnknownRep)) === '0803',
         description: 'Health CheckRequest and CheckResponse encode/decode to canonical grpc.health.v1 Protobuf wire bytes'
      );

      // # Health stateful registry: set, query, clear, snapshot, subscribe, unsubscribe & ServiceUnknown guard
      $EmptyHealth = new Health(null);
      $Health = new Health;
      $ctorReservedRejected = false;
      try {
         new Health(Statuses::ServiceUnknown);
      }
      catch (InvalidArgumentException) {
         $ctorReservedRejected = true;
      }
      $setReservedRejected = false;
      try {
         $Health->set('app.Orders', Statuses::ServiceUnknown);
      }
      catch (InvalidArgumentException) {
         $setReservedRejected = true;
      }

      $events = [];
      $sub1 = $Health->subscribe('app.Orders', static function (Statuses $Status) use (&$events): void {
         $events[] = $Status;
      });
      $sub2 = 0;
      $sub2Calls = 0;
      $sub2 = $Health->subscribe('app.Orders', static function (Statuses $Status) use ($Health, &$sub2, &$sub2Calls): void {
         $sub2Calls++;
         // Self-unsubscribe mid-broadcast
         $Health->unsubscribe($sub2);
      });

      $Health->set('app.Orders', Statuses::Serving)
         ->set('app.Orders', Statuses::Serving) // duplicate: no event
         ->set('app.Orders', Statuses::NotServing)
         ->clear('app.Orders')
         ->clear('app.Orders'); // absent: no event

      $Health->unsubscribe($sub1);
      $Health->unsubscribe(99999); // unknown id no-op
      $Health->set('app.Orders', Statuses::Serving); // no subscribers left

      yield assert(
         assertion: $EmptyHealth->query('') === null
            && $EmptyHealth->snapshot() === []
            && $ctorReservedRejected === true
            && $setReservedRejected === true
            && $Health->query('') === Statuses::Serving
            && $Health->query('app.Orders') === Statuses::Serving
            && $Health->snapshot() === ['' => Statuses::Serving, 'app.Orders' => Statuses::Serving]
            && $events === [Statuses::Serving, Statuses::NotServing, Statuses::ServiceUnknown]
            && $sub2Calls === 1,
         description: 'Health registry forbids explicit ServiceUnknown, deduplicates transitions, and supports safe mid-broadcast unsubscribe'
      );

      // # GRPC::serve() standard grpc.health.v1.Health Service (Check + Watch + watcher fault isolation)
      $HealthSvc = GRPC::serve($Health);
      $CheckMethod = $HealthSvc->match('/grpc.health.v1.Health/Check');
      $WatchMethod = $HealthSvc->match('/grpc.health.v1.Health/Watch');

      $CheckOkReq = new CheckRequest;
      $CheckOkReq->service = 'app.Orders';
      $CheckOkRep = $CheckMethod !== null ? ($CheckMethod->Handler)($CheckOkReq) : null;

      $CheckMissingReq = new CheckRequest;
      $CheckMissingReq->service = 'app.Missing';
      $missingCode = null;
      try {
         if ($CheckMethod !== null) {
            ($CheckMethod->Handler)($CheckMissingReq);
         }
      }
      catch (Status $Status) {
         $missingCode = $Status->Code;
      }

      // Watch an already-registered service ('app.Orders') -> immediately emits Serving
      $ordersWatched = [];
      $OrdersWatchReq = new CheckRequest;
      $OrdersWatchReq->service = 'app.Orders';
      $CancelOrders = $WatchMethod !== null
         ? ($WatchMethod->Handler)($OrdersWatchReq, static function (CheckResponse $Response) use (&$ordersWatched): void {
            $ordersWatched[] = $Response->status;
         })
         : null;
      if ($CancelOrders !== null) {
         $CancelOrders();
      }

      // Watch an initially unknown service -> receives ServiceUnknown, then Serving, then stops after cancel
      $watched = [];
      $WatchReq = new CheckRequest;
      $WatchReq->service = 'app.Payments';
      $Cancel = $WatchMethod !== null
         ? ($WatchMethod->Handler)($WatchReq, static function (CheckResponse $Response) use (&$watched): void {
            $watched[] = $Response->status;
         })
         : null;

      $Health->set('app.Payments', Statuses::Serving);
      $Health->set('app.Payments', Statuses::NotServing);
      if ($Cancel !== null) {
         $Cancel();
      }
      $Health->set('app.Payments', Statuses::Serving);

      // Fault isolation: watcher #1 throws on a subsequent transition; watcher #1 is unsubscribed and watcher #2 keeps receiving
      $w1Calls = 0;
      $w2Events = [];
      $CancelW1 = $WatchMethod !== null
         ? ($WatchMethod->Handler)($WatchReq, static function (CheckResponse $Response) use (&$w1Calls): void {
            $w1Calls++;
            if ($Response->status === Statuses::NotServing) {
               throw new RuntimeException('watcher #1 disconnected');
            }
         })
         : null;
      $CancelW2 = $WatchMethod !== null
         ? ($WatchMethod->Handler)($WatchReq, static function (CheckResponse $Response) use (&$w2Events): void {
            $w2Events[] = $Response->status;
         })
         : null;

      $Health->set('app.Payments', Statuses::NotServing); // w1 throws & auto-unsubscribes; w2 receives NotServing
      $Health->set('app.Payments', Statuses::Serving);    // w1 NOT invoked; w2 receives Serving
      if ($CancelW1 !== null) {
         $CancelW1();
      }
      if ($CancelW2 !== null) {
         $CancelW2();
      }

      // Watch cleans up subscription if initial $Emit throws
      $emitThrew = false;
      $emitAttempts = 0;
      try {
         if ($WatchMethod !== null) {
            ($WatchMethod->Handler)($WatchReq, static function () use (&$emitAttempts): void {
               $emitAttempts++;
               throw new RuntimeException('stream closed');
            });
         }
      }
      catch (RuntimeException) {
         $emitThrew = true;
      }
      $Health->set('app.Payments', Statuses::NotServing);

      yield assert(
         assertion: $HealthSvc->name === GRPC::HEALTH_SERVICE
            && $CheckMethod !== null && $CheckMethod->Call === Calls::Unary
            && $WatchMethod !== null && $WatchMethod->Call === Calls::ServerStream
            && $CheckOkRep instanceof CheckResponse && $CheckOkRep->status === Statuses::Serving
            && $missingCode === Codes::NotFound
            && $ordersWatched === [Statuses::Serving]
            && $watched === [Statuses::ServiceUnknown, Statuses::Serving, Statuses::NotServing]
            && $w1Calls === 2
            && $w2Events === [Statuses::Serving, Statuses::NotServing, Statuses::Serving]
            && $emitThrew === true && $emitAttempts === 1,
         description: 'GRPC::serve() serves grpc.health.v1.Health Check and Watch with watcher fault isolation and leak-free cleanup'
      );
   }
);
