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


use function class_exists;
use function is_subclass_of;
use function strlen;
use function strspn;
use Closure;
use InvalidArgumentException;
use ReflectionClass;

use Bootgly\ABI\Data\Protobuf\Message;


/**
 * Immutable descriptor for one RPC method registered on a gRPC `Service`.
 */
final class Method
{
   /** Leading identifier characters (`[A-Za-z_]`). */
   private const string IDENT_START = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';
   /** Subsequent identifier characters (`[A-Za-z0-9_]`). */
   private const string IDENT_BODY = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';

   // * Config
   /** Method name (e.g. `GetSum`, `Check`, `Watch`). */
   public readonly string $name;
   /** RPC call cardinality (`Unary`, `ServerStream`, `ClientStream`, `BidiStream`). */
   public readonly Calls $Call;
   /**
    * Concrete proto3 request message class.
    *
    * @var class-string<Message>
    */
   public readonly string $request;
   /**
    * Concrete proto3 response message class.
    *
    * @var class-string<Message>
    */
   public readonly string $response;
   /** RPC handler closure invoked by the transport. */
   public readonly Closure $Handler;
   /** Optional per-method maximum inbound message size in bytes (`null` = transport default). */
   public readonly null|int $maxReceiveSize;
   /** Optional per-method maximum outbound message size in bytes (`null` = transport default). */
   public readonly null|int $maxSendSize;


   /**
    * @param string $name Valid Protobuf method identifier (`[A-Za-z_][A-Za-z0-9_]*`).
    * @param Calls $Call RPC call cardinality.
    * @param class-string<Message> $request Concrete `Protobuf\Message` subclass for requests.
    * @param class-string<Message> $response Concrete `Protobuf\Message` subclass for responses.
    * @param Closure $Handler RPC handler closure.
    * @param null|int $maxReceiveSize Optional inbound message byte limit (`>= 0`).
    * @param null|int $maxSendSize Optional outbound message byte limit (`>= 0`).
    *
    * @throws InvalidArgumentException When the method name, message classes or size limits are invalid.
    */
   public function __construct (
      string $name,
      Calls $Call,
      string $request,
      string $response,
      Closure $Handler,
      null|int $maxReceiveSize = null,
      null|int $maxSendSize = null,
   )
   {
      // ? Validate method identifier
      if (
         $name === ''
         || strspn($name[0], self::IDENT_START) !== 1
         || strspn($name, self::IDENT_BODY) !== strlen($name)
      ) {
         throw new InvalidArgumentException("Invalid gRPC method name '{$name}': expected [A-Za-z_][A-Za-z0-9_]*.");
      }

      // ? Validate request and response message classes
      self::verify($request, 'request');
      self::verify($response, 'response');

      // ? Validate optional per-method size caps
      if ($maxReceiveSize !== null && $maxReceiveSize < 0) {
         throw new InvalidArgumentException("gRPC method '{$name}' maxReceiveSize cannot be negative ({$maxReceiveSize}).");
      }
      if ($maxSendSize !== null && $maxSendSize < 0) {
         throw new InvalidArgumentException("gRPC method '{$name}' maxSendSize cannot be negative ({$maxSendSize}).");
      }

      // * Config
      $this->name = $name;
      $this->Call = $Call;
      $this->request = $request;
      $this->response = $response;
      $this->Handler = $Handler;
      $this->maxReceiveSize = $maxReceiveSize;
      $this->maxSendSize = $maxSendSize;
   }

   /**
    * Verify that a class name resolves to a concrete `Protobuf\Message`
    * subclass.
    *
    * @throws InvalidArgumentException When the class does not exist, does not extend `Message` or is abstract.
    */
   private static function verify (string $class, string $role): void
   {
      if (class_exists($class) === false || is_subclass_of($class, Message::class) === false) {
         throw new InvalidArgumentException("gRPC {$role} class '{$class}' must be a concrete subclass of " . Message::class . '.');
      }

      $Reflection = new ReflectionClass($class);
      if ($Reflection->isAbstract()) {
         throw new InvalidArgumentException("gRPC {$role} class '{$class}' cannot be abstract.");
      }
   }
}
