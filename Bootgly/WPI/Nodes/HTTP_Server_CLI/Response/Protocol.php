<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


use SensitiveParameter;

use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


/**
 * A protocol a route can switch its connection to with `101 Switching
 * Protocols` — `$Response->upgrade($Protocol)`.
 *
 * The HTTP node only knows this contract: the protocol's endpoint (a WebSocket
 * `WS_Server_CLI\Upgrade`) implements it, so the HTTP server never names the
 * protocol server it hands the connection to.
 *
 * The switch takes two calls. `negotiate()` decides, while the route runs,
 * whether the request may switch; `upgrade()` hands the connection over once
 * the response is emitted, after every middleware and the `Handled` event.
 */
interface Protocol
{
   /**
    * Decide whether `$Request` may switch to this protocol, with no effect on
    * the connection.
    *
    * @param Request $Request The upgrade request.
    * @param array<string,mixed> $fields Filled by the call: on `101`, what
    *        `upgrade()` needs to answer (for a WebSocket, the accept key, the
    *        subprotocol and the extensions); on a refusal, the header fields
    *        of the refusal response (name => value).
    * @param-out array<string,mixed> $fields
    *
    * @return int `101` to accept; any other status refuses, and the route's
    *         response is sent with that status and `$fields`.
    */
   public function negotiate (Request $Request, array &$fields): int;

   /**
    * Write the `101` head and take the connection over.
    *
    * The Request is live only during the call: copy what the protocol keeps
    * (an identity) before returning. The callee may close the Connection
    * synchronously; the caller writes nothing more to it afterwards — it only
    * drops the connection's HTTP decode state (its template and known slot),
    * and closes it when the call throws.
    *
    * @param Connection $Connection The connection to take over.
    * @param Request $Request The upgrade request.
    * @param array<string,mixed> $fields What `negotiate()` returned with `101`.
    * @param string $extra Header lines the `101` carries besides the protocol's
    *        own — the `Set-Cookie` lines the response's head would carry
    *        (queued, set as a field, prepared or preset), each ending in
    *        CRLF.
    */
   public function upgrade (
      Connection $Connection,
      Request $Request,
      #[SensitiveParameter] array $fields,
      #[SensitiveParameter] string $extra
   ): void;
}
