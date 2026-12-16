<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Connections;


/**
 * Optional capability of a read-event owner (`WPI\Connections\Packages` or a
 * standalone reader such as `WS_Server_CLI\Relay`): whether the `reading()`
 * dispatch that just ended proved the socket drained.
 *
 * Detected by `Bootgly\WPI\Events\Poll` with `instanceof`, following the
 * `Capacity` and `Acceptor` pattern so existing owners stay valid without
 * implementing it.
 *
 * Contract: `$drained` may be `true` only when the last `fread()` in
 * `reading()` proved the kernel receive queue empty (an `EAGAIN` empty read,
 * or a plain unencrypted TCP read returning strictly fewer bytes than
 * requested on a socket whose PHP stream read buffer is `0`) and no unread
 * bytes remain in PHP's read buffer or in OpenSSL.
 *
 * Implementing `Drain` also opts the owner out of the loop's buffered-bytes
 * probe (`unread_bytes`, OpenSSL plaintext) that non-`Drain` owners get after
 * each dispatch. So, whatever `$drained` says, `reading()` must leave nothing
 * in PHP's read buffer or in OpenSSL: read with a stream read buffer of `0`
 * and take whole TLS records (or read until `''`). Leaving `$drained` `false`
 * is then always safe: the loop re-arms the edge via `EPOLL_CTL_MOD`, which
 * re-reports whatever the kernel receive queue still holds.
 *
 * TCP urgent data (`MSG_OOB`) breaks the short-read proof: Linux stops a read
 * at the urgent mark, so a short read can leave queued bytes behind it with
 * no new edge (`TCP-94`).
 */
interface Drain
{
   /**
    * Whether the `reading()` dispatch that just ended proved the socket drained.
    */
   public bool $drained { get; }
}
