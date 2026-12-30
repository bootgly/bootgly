<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC;


use function explode;
use function strlen;
use function strspn;
use Closure;
use InvalidArgumentException;

use Bootgly\ABI\Data\Protobuf\Message;


/**
 * Transport-independent gRPC service descriptor and method registry.
 *
 * Precomputes full HTTP/2 `:path` routes (`/{service}/{method}`) on
 * registration so transports can resolve incoming calls in O(1) without
 * per-request string allocation.
 */
final class Service
{
   /** Leading identifier characters (`[A-Za-z_]`). */
   private const string IDENT_START = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';
   /** Subsequent identifier characters (`[A-Za-z0-9_]`). */
   private const string IDENT_BODY = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';

   // * Config
   /** Fully-qualified Protobuf service name (e.g. `benchmark.BenchmarkService`). */
   public readonly string $name;

   // * Metadata
   /**
    * Registered RPC methods keyed by method name.
    *
    * @var array<string,Method>
    */
   public private(set) array $Methods = [];
   /**
    * Precomputed full gRPC paths (`/{service}/{method}`) mapped to methods.
    *
    * @var array<string,Method>
    */
   public private(set) array $Routes = [];


   /**
    * @param string $name Fully-qualified service name matching `[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*`.
    *
    * @throws InvalidArgumentException When `$name` is not a valid dot-separated Protobuf service name.
    */
   public function __construct (string $name)
   {
      // ? Validate dot-separated Protobuf identifier segments
      if ($name === '') {
         throw new InvalidArgumentException('gRPC service name cannot be empty.');
      }

      foreach (explode('.', $name) as $segment) {
         if (
            $segment === ''
            || strspn($segment[0], self::IDENT_START) !== 1
            || strspn($segment, self::IDENT_BODY) !== strlen($segment)
         ) {
            throw new InvalidArgumentException("Invalid gRPC service name '{$name}': expected dot-separated [A-Za-z_][A-Za-z0-9_]* segments.");
         }
      }

      // * Config
      $this->name = $name;
   }

   /**
    * Register a `Method` descriptor on this service.
    *
    * @param Method $Method RPC method descriptor.
    *
    * @return static
    *
    * @throws InvalidArgumentException When a method with the same name is already registered.
    */
   public function add (Method $Method): static
   {
      if (isSet($this->Methods[$Method->name])) {
         throw new InvalidArgumentException("gRPC method '{$this->name}/{$Method->name}' is already registered.");
      }

      $this->Methods[$Method->name] = $Method;
      $this->Routes["/{$this->name}/{$Method->name}"] = $Method;

      // :
      return $this;
   }

   /**
    * Construct and register an RPC method fluently on this service.
    *
    * @param string $name Method name (`[A-Za-z_][A-Za-z0-9_]*`).
    * @param Calls $Call RPC call cardinality.
    * @param class-string<Message> $request Concrete request `Protobuf\Message` class.
    * @param class-string<Message> $response Concrete response `Protobuf\Message` class.
    * @param Closure $Handler RPC handler closure.
    * @param null|int $maxReceiveSize Optional inbound message byte limit (`>= 0`).
    * @param null|int $maxSendSize Optional outbound message byte limit (`>= 0`).
    *
    * @return static
    *
    * @throws InvalidArgumentException When method parameters are invalid or duplicate.
    */
   public function bind (
      string $name,
      Calls $Call,
      string $request,
      string $response,
      Closure $Handler,
      null|int $maxReceiveSize = null,
      null|int $maxSendSize = null,
   ): static
   {
      // :
      return $this->add(new Method(
         $name,
         $Call,
         $request,
         $response,
         $Handler,
         $maxReceiveSize,
         $maxSendSize,
      ));
   }

   /**
    * Look up a registered method by its unqualified method name.
    *
    * @param string $method Method name (e.g. `GetSum`).
    *
    * @return null|Method
    */
   public function resolve (string $method): null|Method
   {
      // :
      return $this->Methods[$method] ?? null;
   }

   /**
    * Look up a registered method by its full HTTP/2 `:path` (`/{service}/{method}`).
    *
    * @param string $path Full gRPC request path.
    *
    * @return null|Method
    */
   public function match (string $path): null|Method
   {
      // :
      return $this->Routes[$path] ?? null;
   }
}
