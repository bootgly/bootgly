<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP_Client\tests;


use const JSON_UNESCAPED_SLASHES;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use Closure;
use SensitiveParameter;

use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Reply;
use Bootgly\API\RPC\MCP_Client\Transport;


/**
 * Shared in-process transport of the MCP client suite.
 *
 * Required (not autoloaded) by each test file so the class is declared once
 * across the whole suite run. Every exchange is recorded; the `Script`
 * answers first (a `Reply`, or null to pass the message on), then the
 * `RPC\MCP` server, through `handle()`. With `HTTP` on, a server answer comes
 * back as `200` and a notification as `202`.
 */
final class Loopback extends Transport
{
   // * Config
   public null|MCP $Server;
   /** fn (Exchange $Exchange, array $message, Loopback $Loopback): null|Reply */
   public null|Closure $Script;

   // * Data
   /** @var array<int,Exchange> */
   public array $Exchanges = [];
   public int $closes = 0;
   /** @var array<int,array{string,string}> The sessions ended, with the revision named. */
   public array $ends = [];


   public function __construct (null|MCP $Server = null, string $peer = '', bool $HTTP = false, null|Closure $Script = null)
   {
      // * Config
      $this->Server = $Server;
      $this->Script = $Script;

      // * Metadata
      $this->peer = $peer;
      $this->HTTP = $HTTP;
   }

   public function send (Exchange $Exchange): Reply
   {
      // !
      $this->Exchanges[] = $Exchange;
      /** @var array<string,mixed> $message */
      $message = json_decode($Exchange->message, associative: true);

      // ? The script
      if ($this->Script !== null) {
         $Reply = ($this->Script)($Exchange, $message, $this);
         if ($Reply !== null) {
            return $Reply;
         }
      }

      // @ The server
      $answer = $this->Server?->handle($Exchange->message);

      // :
      return new Reply(
         status: $this->HTTP ? ($answer === null ? 202 : 200) : null,
         message: $answer
      );
   }

   public function close (): void
   {
      $this->closes++;
   }

   public function end (#[SensitiveParameter] string $session, string $revision): void
   {
      $this->ends[] = [$session, $revision];
   }

   /**
    * A result answer to `$message`.
    *
    * @param array<string,mixed> $message
    */
   public static function answer (array $message, mixed $result, null|int $status = null, null|string $session = null): Reply
   {
      return new Reply(
         status: $status,
         session: $session,
         message: (string) json_encode(['jsonrpc' => '2.0', 'id' => $message['id'] ?? null, 'result' => $result], JSON_UNESCAPED_SLASHES)
      );
   }

   /**
    * An error answer to `$message`.
    *
    * @param array<string,mixed> $message
    */
   public static function refuse (array $message, int $code, string $text = 'Refused', mixed $data = null, null|int $status = null): Reply
   {
      $error = ['code' => $code, 'message' => $text];
      if ($data !== null) {
         $error['data'] = $data;
      }

      return new Reply(
         status: $status,
         message: (string) json_encode(['jsonrpc' => '2.0', 'id' => $message['id'] ?? null, 'error' => $error], JSON_UNESCAPED_SLASHES)
      );
   }

   /**
    * Pretend the peer started again (stdio: a new server process).
    */
   public function restart (): void
   {
      $this->generation++;
   }

   /**
    * The methods sent, in order (`null` for an answer to the server).
    *
    * @return array<int,null|string>
    */
   public function trace (): array
   {
      $methods = [];
      foreach ($this->Exchanges as $Exchange) {
         $message = json_decode($Exchange->message, associative: true);
         $methods[] = is_array($message) && is_string($message['method'] ?? null) ? $message['method'] : null;
      }

      return $methods;
   }
}
