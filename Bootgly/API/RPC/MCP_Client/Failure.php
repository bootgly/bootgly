<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP_Client;


use RuntimeException;
use Throwable;

use Bootgly\API\RPC\MCP_Client\Failure\Kinds;


/**
 * A transport or protocol failure of an MCP client call — anything but an
 * error the server answered (that is a `Rejection`). Branch on `$kind`.
 *
 * It carries no request bytes and no token: only the HTTP status (`0` when
 * none arrived or on stdio), for `Kinds::Authentication` the server's
 * `WWW-Authenticate` challenge, and any server `Retry-After` delay in raw
 * non-negative seconds.
 */
final class Failure extends RuntimeException
{
   // * Config
   /** Transport, Timeout, Protocol, Authentication or Version. */
   public private(set) Kinds $kind;
   /** The HTTP status of the answer; `0` when none arrived, and on stdio. */
   public private(set) int $status;
   /**
    * The `WWW-Authenticate` challenge of a `401`/`403` answer, as the server
    * sent it (its `resource_metadata` included); null otherwise.
    */
   public private(set) null|string $challenge;
   /**
    * The server's `Retry-After` hint in raw non-negative seconds (unclamped),
    * e.g. on `429` or `503`; null when absent or invalid.
    */
   public private(set) null|int $retryAfter;


   /**
    * @param Kinds $kind What went wrong.
    * @param string $message The reason, in words.
    * @param int $status The HTTP status (`0` when none).
    * @param null|string $challenge The `WWW-Authenticate` challenge, if any.
    * @param null|Throwable $Previous The cause, if any.
    * @param null|int $retryAfter The server's `Retry-After` delay in raw seconds, if any.
    */
   public function __construct (
      Kinds $kind,
      string $message,
      int $status = 0,
      null|string $challenge = null,
      null|Throwable $Previous = null,
      null|int $retryAfter = null
   )
   {
      parent::__construct($message, 0, $Previous);

      // * Config
      $this->kind = $kind;
      $this->status = $status;
      $this->challenge = $challenge;
      $this->retryAfter = $retryAfter;
   }
}
