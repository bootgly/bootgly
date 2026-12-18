<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP;


/**
 * HTTP protocol selection mode for HTTP servers.
 */
enum Protocols
{
   /** Serve HTTP/1.x and HTTP/2 (`h2` via TLS-ALPN, `h2c` prior knowledge in cleartext). */
   case Auto;
   /** Serve HTTP/1.x only (no `h2` ALPN offer, no `h2c` prior-knowledge probe). */
   case HTTP1;
   /** Serve HTTP/2 only (`h2` via TLS-ALPN and `h2c` prior knowledge from byte 0). */
   case HTTP2;
}
