<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Proto\AST;


/**
 * Immutable AST node for a single `rpc` declaration inside a `service`.
 */
final class Method
{
   // * Config
   /** RPC method identifier. */
   public readonly string $name;
   /** Raw request message type token as written in `.proto`. */
   public readonly string $requestType;
   /** Resolved fully-qualified request message symbol, or `''` before resolution. */
   public readonly string $resolvedRequest;
   /** Whether the request is `stream`. */
   public readonly bool $clientStreaming;
   /** Raw response message type token as written in `.proto`. */
   public readonly string $responseType;
   /** Resolved fully-qualified response message symbol, or `''` before resolution. */
   public readonly string $resolvedResponse;
   /** Whether the response is `stream`. */
   public readonly bool $serverStreaming;
   /** Whether `option deprecated = true;` was declared in the RPC body. */
   public readonly bool $deprecated;
   /** 1-based source line of declaration. */
   public readonly int $line;
   /** 1-based source column of declaration. */
   public readonly int $column;


   /**
    * @param string $name RPC method identifier.
    * @param string $requestType Raw request type token.
    * @param string $resolvedRequest Resolved FQ request message symbol.
    * @param bool $clientStreaming Whether request is streaming.
    * @param string $responseType Raw response type token.
    * @param string $resolvedResponse Resolved FQ response message symbol.
    * @param bool $serverStreaming Whether response is streaming.
    * @param bool $deprecated Whether deprecated.
    * @param int $line 1-based source line.
    * @param int $column 1-based source column.
    */
   public function __construct (
      string $name,
      string $requestType,
      string $resolvedRequest = '',
      bool $clientStreaming = false,
      string $responseType = '',
      string $resolvedResponse = '',
      bool $serverStreaming = false,
      bool $deprecated = false,
      int $line = 0,
      int $column = 0,
   )
   {
      // * Config
      $this->name = $name;
      $this->requestType = $requestType;
      $this->resolvedRequest = $resolvedRequest;
      $this->clientStreaming = $clientStreaming;
      $this->responseType = $responseType;
      $this->resolvedResponse = $resolvedResponse;
      $this->serverStreaming = $serverStreaming;
      $this->deprecated = $deprecated;
      $this->line = $line;
      $this->column = $column;
   }
}
