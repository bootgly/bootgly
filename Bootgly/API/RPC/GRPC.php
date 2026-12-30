<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC;


use function strlen;
use function substr;
use Closure;
use Throwable;

use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Health;
use Bootgly\API\RPC\GRPC\Health\CheckRequest;
use Bootgly\API\RPC\GRPC\Health\CheckResponse;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;
use Bootgly\API\RPC\GRPC\Service;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;


/**
 * Transport-independent gRPC protocol core facade.
 *
 * Exposes canonical protocol constants and builds standard gRPC service
 * descriptors such as `grpc.health.v1.Health` (`Check` unary and `Watch`
 * server-streaming).
 */
final class GRPC
{
   /** Base gRPC media type (`application/grpc`). */
   public const string CONTENT_TYPE = Wire::CONTENT_TYPE;
   /** Default maximum gRPC message payload size in bytes (4 MiB). */
   public const int DEFAULT_MAX_SIZE = Wire::DEFAULT_MAX_SIZE;
   /** Official gRPC Health Checking Protocol service name. */
   public const string HEALTH_SERVICE = 'grpc.health.v1.Health';
   /** Maximum inbound `CheckRequest` payload size for built-in Health RPCs (4 KiB). */
   private const int HEALTH_MAX_RECEIVE_SIZE = 4_096;


   /**
    * Build the standard `grpc.health.v1.Health` service descriptor backed by
    * a `Health` registry.
    *
    * Registers:
    * - `Check` (`Calls::Unary`): returns `CheckResponse` with the service's
    *   current status, or throws `Status(Codes::NotFound)` when unregistered.
    * - `Watch` (`Calls::ServerStream`): accepts `(CheckRequest $Request, Closure $Emit)`
    *   where `$Emit` receives each `CheckResponse` (starting immediately with
    *   the current status or `Statuses::ServiceUnknown`), and returns a
    *   zero-argument unsubscribe `Closure`.
    *
    * @param Health $Health Stateful health registry.
    *
    * @return Service
    */
   public static function serve (Health $Health): Service
   {
      $Service = new Service(self::HEALTH_SERVICE);

      // @ Unary Check RPC
      $Service->bind(
         name: 'Check',
         Call: Calls::Unary,
         request: CheckRequest::class,
         response: CheckResponse::class,
         Handler: static function (CheckRequest $Request) use ($Health): CheckResponse {
            $Status = $Health->query($Request->service);
            if ($Status === null) {
               if (strlen($Request->service) <= 128) {
                  $label = $Request->service;
               }
               else {
                  $prefix = substr($Request->service, 0, 128);
                  $label = "{$prefix}...";
               }

               throw new Status(
                  Codes::NotFound,
                  "Service '{$label}' is not registered."
               );
            }

            $Response = new CheckResponse;
            $Response->status = $Status;

            // :
            return $Response;
         },
         maxReceiveSize: self::HEALTH_MAX_RECEIVE_SIZE,
      );

      // @ Server-streaming Watch RPC
      $Service->bind(
         name: 'Watch',
         Call: Calls::ServerStream,
         request: CheckRequest::class,
         response: CheckResponse::class,
         Handler: static function (CheckRequest $Request, Closure $Emit) use ($Health): Closure {
            $service = $Request->service;
            // ! Drop any captured unknown fields before subscribing so parked watchers never retain them
            $Request->Unknowns = [];

            $id = 0;
            $id = $Health->subscribe(
               $service,
               static function (Statuses $Status) use ($Emit, $Health, &$id): void {
                  $Update = new CheckResponse;
                  $Update->status = $Status;

                  // @ Isolate subscriber faults so one dead watcher never stalls sibling watchers
                  try {
                     $Emit($Update);
                  }
                  catch (Throwable) {
                     $Health->unsubscribe($id);
                  }
               }
            );

            try {
               $Initial = new CheckResponse;
               $Initial->status = $Health->query($service) ?? Statuses::ServiceUnknown;
               $Emit($Initial);
            }
            catch (Throwable $Throwable) {
               $Health->unsubscribe($id);

               throw $Throwable;
            }

            // :
            return static function () use ($Health, $id): void {
               $Health->unsubscribe($id);
            };
         },
         maxReceiveSize: self::HEALTH_MAX_RECEIVE_SIZE,
      );

      // :
      return $Service;
   }
}
