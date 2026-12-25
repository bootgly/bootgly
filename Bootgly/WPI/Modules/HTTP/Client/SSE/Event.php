<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP\Client\SSE;


/**
 * One decoded Server-Sent Event dispatched by `Bootgly\WPI\Modules\HTTP\Client\SSE`.
 */
final class Event
{
   // * Config
   /** Event payload (all `data:` lines joined with LF). */
   public private(set) string $data;
   /** Event type (`'message'` when no `event:` field was specified). */
   public private(set) string $event;
   /** Active last-event-ID string at dispatch, or `null` when empty/unset. */
   public private(set) null|string $id;
   /** Reconnection delay in milliseconds announced on this event, or `null`. */
   public private(set) null|int $retry;


   public function __construct (
      string $data,
      string $event = 'message',
      null|string $id = null,
      null|int $retry = null
   )
   {
      // * Config
      $this->data = $data;
      $this->event = $event;
      $this->id = $id;
      $this->retry = $retry;
   }
}
