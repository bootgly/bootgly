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


use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * What a transport brings back for one `Exchange`: the answer message whose id
 * matches (never another one) and, on HTTP, the status, the session id, the
 * authentication challenge and any `Retry-After` hint. The client reads the rest.
 */
final class Reply
{
   use Redactable;


   // * Config
   /** The HTTP status; null on stdio. */
   public private(set) null|int $status;
   /** The `Mcp-Session-Id` the server sent; null when none. */
   #[Secret]
   public private(set) null|string $session;
   /**
    * The answer: the raw JSON text of the JSON-RPC response whose id matches
    * the exchange's (an HTTP error body that is a JSON-RPC response, whatever
    * its id); null when none came (a notification, an empty error body).
    */
   public private(set) null|string $message;
   /** The `WWW-Authenticate` challenge the server sent; null when none. */
   public private(set) null|string $challenge;
   /** The server's `Retry-After` delay in raw non-negative seconds; null when absent or invalid. */
   public private(set) null|int $retryAfter;


   /**
    * @param null|int $status The HTTP status (null on stdio).
    * @param null|string $session The session id received.
    * @param null|string $message The answer, raw JSON text.
    * @param null|string $challenge The `WWW-Authenticate` challenge.
    * @param null|int $retryAfter The server's `Retry-After` delay in raw seconds.
    */
   public function __construct (
      null|int $status = null,
      #[SensitiveParameter] null|string $session = null,
      null|string $message = null,
      null|string $challenge = null,
      null|int $retryAfter = null
   )
   {
      // * Config
      $this->status = $status;
      $this->session = $session;
      $this->message = $message;
      $this->challenge = $challenge;
      $this->retryAfter = $retryAfter;
   }
}
