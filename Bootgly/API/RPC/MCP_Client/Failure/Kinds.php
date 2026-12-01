<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP_Client\Failure;


/**
 * What went wrong with an MCP client call, in the terms a caller branches on.
 *
 * Each case is backed by its lowercase name (`Kinds::Transport->value` is
 * `'transport'`), so a kind can be stored or logged and read back with
 * `Kinds::from()`.
 */
enum Kinds: string
{
   /**
    * No answer arrived: the connection failed or dropped, the server answered
    * `5xx`, `408` or `429`, or the stdio server process exited. Trying again
    * may help.
    */
   case Transport = 'transport';
   /**
    * The request deadline passed before the answer arrived (or, on HTTP, before
    * the answer's stream ended). A tool with side effects may still have run:
    * a blind retry may run it twice.
    */
   case Timeout = 'timeout';
   /**
    * An answer arrived that is not the MCP answer to the request: no answer with
    * the request's id, an unexpected HTTP status or media type, a malformed
    * message, an invalid result type, too many `input_required` rounds or a
    * walk past its bounds.
    */
   case Protocol = 'protocol';
   /**
    * The HTTP server refused the credentials (`401` or `403`): the status and
    * the `WWW-Authenticate` challenge are on the failure, so the application's
    * OAuth can act and call again.
    */
   case Authentication = 'authentication';
   /**
    * The client and the server share no protocol revision: the message names
    * both lists.
    */
   case Version = 'version';
}
