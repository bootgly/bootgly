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
 * Contract: `$drained` may be `true` only when `reading()` ended with a proof
 * that the kernel receive queue is empty and no unread bytes remain in PHP's
 * read buffer or in OpenSSL. On plain TCP the proof is an `EAGAIN` empty read,
 * or a read returning strictly fewer bytes than requested on a socket whose PHP
 * stream read buffer is `0`. Over TLS it is a raw peek of the queue
 * (`stream_socket_recvfrom()` with `STREAM_PEEK`) that returns `false` right
 * after a whole record was read. An empty TLS `fread()` proves nothing: OpenSSL
 * also gives one when it has to write first, or at the end of the stream.
 *
 * Implementing `Drain` also opts the owner out of the loop's buffered-bytes
 * probe (`unread_bytes`, OpenSSL plaintext) that non-`Drain` owners get after
 * each dispatch. So, whatever `$drained` says, `reading()` must leave nothing
 * in PHP's read buffer or in OpenSSL: read with a stream read buffer of `0`
 * and take whole TLS records (or read until `''`). Leaving `$drained` `false`
 * is then always safe: the loop re-arms the edge via `EPOLL_CTL_MOD`, which
 * re-reports whatever the kernel receive queue still holds.
 *
 * TCP urgent data (`MSG_OOB`) is not supported: Linux stops a read at the urgent
 * mark, so a short read can leave bytes behind it that no edge reports. They
 * are not lost: they are read with the next bytes of that peer. `Io\Poll` has
 * no event for the mark, and a system call that looked for it after each
 * short read would cost more than the rearm this proof saves.
 */
interface Drain
{
   /**
    * Whether the `reading()` dispatch that just ended proved the socket drained.
    */
   public bool $drained { get; }
}
