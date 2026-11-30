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
 * One message the MCP client hands its transport — composed whole by the
 * client: the transport only maps it to its wire (an HTTP `POST`, a stdio
 * line) and never changes a byte or a header value.
 */
final class Exchange
{
   use Redactable;


   // * Config
   /** The JSON-RPC message, encoded (one line: no raw line break inside). */
   public private(set) string $message;
   /** The request id the answer must carry; null for a notification (no answer awaited). */
   public private(set) null|int $id;
   /** The protocol revision this message speaks. */
   public private(set) string $revision;
   /** The legacy session id to send (HTTP `Mcp-Session-Id`); null when none. */
   #[Secret]
   public private(set) null|string $session;
   /**
    * The MCP headers the client composed, by name (`MCP-Protocol-Version`,
    * `Mcp-Method`, `Mcp-Name`, `Mcp-Param-*`), values ready for the wire.
    * HTTP sends them; stdio has no headers.
    *
    * @var array<string,string>
    */
   public private(set) array $headers;
   /**
    * An absolute deadline (`hrtime(true)` nanoseconds) tighter than the
    * transport's own timeout — the probe's, a cancellation's; null: the
    * transport's own timeout alone.
    */
   public private(set) null|int $deadline;


   /**
    * @param string $message The encoded JSON-RPC message.
    * @param null|int $id The request id (null for a notification).
    * @param string $revision The protocol revision.
    * @param null|string $session The legacy session id.
    * @param array<string,string> $headers The MCP headers.
    * @param null|int $deadline An absolute `hrtime(true)` deadline.
    */
   public function __construct (
      string $message,
      null|int $id = null,
      string $revision = '',
      #[SensitiveParameter] null|string $session = null,
      array $headers = [],
      null|int $deadline = null
   )
   {
      // * Config
      $this->message = $message;
      $this->id = $id;
      $this->revision = $revision;
      $this->session = $session;
      $this->headers = $headers;
      $this->deadline = $deadline;
   }
}
