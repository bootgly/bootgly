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


/**
 * A JSON-RPC error the MCP server answered: its code (`getCode()`), message
 * (`getMessage()`) and `data`.
 *
 * It is never a `JSON\Fault`: thrown inside a tool of the application's own
 * Bootgly MCP server, a `Rejection` the application does not catch becomes
 * that server's Internal error (`-32603`), so a remote server's code and data
 * never leak out as the local server's answer. Forward one on purpose:
 *
 * ```php
 * catch (Rejection $Rejection) {
 *    throw new JSON\Fault(JSON::INTERNAL_ERROR, 'The engine refused the job.');
 * }
 * ```
 */
final class Rejection extends RuntimeException
{
   // * Config
   /** The error's `data`, decoded (null when the server sent none). */
   public private(set) mixed $data;


   /**
    * @param int $code The JSON-RPC error code.
    * @param string $message The error message.
    * @param mixed $data The error data, decoded.
    */
   public function __construct (int $code, string $message, mixed $data = null)
   {
      parent::__construct($message, $code);

      // * Config
      $this->data = $data;
   }
}
