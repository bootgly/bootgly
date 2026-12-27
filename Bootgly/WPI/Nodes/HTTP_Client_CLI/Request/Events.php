<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;


use Bootgly\WPI\Event;


/**
 * Per-request streaming events for `HTTP_Client_CLI::on()` and
 * `HTTP_Server_CLI\Response\Resources\HTTP::on()`.
 *
 * - `Receive`: decoded response body chunk arriving on the caller's stack/Fiber:
 *   `Closure(string $chunk, Response $Response): mixed` (return `false` to stop
 *   early while preserving response status and headers).
 * - `Send`: outbound request body credit available on the caller's stack/Fiber:
 *   `Closure(int $budget): (null|string)` (non-empty `string` sends bytes, `''`
 *   waits without ending the stream, `null` signals EOF).
 */
enum Events : string implements Event
{
   case Receive = 'receive';
   case Send = 'send';
}
