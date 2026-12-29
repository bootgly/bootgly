<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


use InvalidArgumentException;

use Bootgly\ABI\Argument;
use Bootgly\ABI\Configs as Configuring;


/**
 * Request limits of an HTTP Server.
 *
 * Handed to `HTTP_Server_CLI->configure()`; every limit left `null` keeps
 * whatever is currently configured — these are process-global statics, not
 * per-instance state, so `null` never resets one to the framework default.
 *
 * Named arguments only: `$Named` is a guard slot no named call ever fills, so
 * a positional `new Configs(1048576)` is rejected by the engine (and flagged
 * by static analysis) before it can silently bind the wrong limit.
 */
class Configs implements Configuring
{
   // * Config
   /** Maximum bytes of a multipart body, and of each uploaded file in it. */
   public private(set) null|int $maxFileSize;
   /** Maximum bytes of any other request body. */
   public private(set) null|int $maxBodySize;
   /** Maximum header field lines of one HTTP/1 request (more is answered `431`). */
   public private(set) null|int $maxHeaderFields;
   /** Maximum bytes of one multipart field value. */
   public private(set) null|int $maxMultipartFieldSize;
   /** Maximum bytes of one multipart part header block. */
   public private(set) null|int $maxMultipartHeaderSize;
   /** Maximum number of multipart fields. */
   public private(set) null|int $maxMultipartFields;
   /** Maximum number of multipart files. */
   public private(set) null|int $maxMultipartFiles;
   /** Maximum bytes every spooled download may keep on disk. */
   public private(set) null|int $downloadsMaxBytesOnDisk;
   /** Maximum decoded body bytes of one opt-in streamed HTTP/2 request. */
   public private(set) null|int $maxStreamBodySize;
   /** Maximum seconds a streamed HTTP/2 request may go without >= 16 KiB real DATA progress while its receive window is open. */
   public private(set) null|int $maxStreamIdleTime;
   /** Maximum total wall-clock seconds an opt-in streamed HTTP/2 request body may stay open. */
   public private(set) null|int $maxStreamWallTime;
   /**
    * Maximum total wall-clock seconds to receive a complete request body across
    * HTTP/1.1 (Content-Length, multipart/form-data, chunked) and HTTP/2
    * buffered/multipart paths (`null` keeps each decoder's built-in default:
    * 60 s Content-Length/multipart, 30 s chunked, 300 s HTTP/2).
    */
   public private(set) null|int $maxBodyTime;


   /**
    * @param Argument $Named Guard slot — never pass it; it only rejects positional calls.
    *
    * @throws InvalidArgumentException When any body or streamed-request limit is out of range.
    */
   public function __construct (
      Argument $Named = Argument::Undefined,
      null|int $maxFileSize = null,
      null|int $maxBodySize = null,
      null|int $maxHeaderFields = null,
      null|int $maxMultipartFieldSize = null,
      null|int $maxMultipartHeaderSize = null,
      null|int $maxMultipartFields = null,
      null|int $maxMultipartFiles = null,
      null|int $downloadsMaxBytesOnDisk = null,
      null|int $maxStreamBodySize = null,
      null|int $maxStreamIdleTime = null,
      null|int $maxStreamWallTime = null,
      null|int $maxBodyTime = null
   )
   {
      if ($maxStreamBodySize !== null && $maxStreamBodySize < 0) {
         throw new InvalidArgumentException(
            '`maxStreamBodySize` must be non-negative.'
         );
      }
      if ($maxStreamIdleTime !== null && $maxStreamIdleTime < 1) {
         throw new InvalidArgumentException(
            '`maxStreamIdleTime` must be at least 1 second.'
         );
      }
      if ($maxStreamWallTime !== null && $maxStreamWallTime < 1) {
         throw new InvalidArgumentException(
            '`maxStreamWallTime` must be at least 1 second.'
         );
      }
      if ($maxBodyTime !== null && $maxBodyTime < 1) {
         throw new InvalidArgumentException(
            '`maxBodyTime` must be at least 1 second.'
         );
      }

      // * Config
      $this->maxFileSize = $maxFileSize;
      $this->maxBodySize = $maxBodySize;
      $this->maxHeaderFields = $maxHeaderFields;

      $this->maxMultipartFieldSize = $maxMultipartFieldSize;
      $this->maxMultipartHeaderSize = $maxMultipartHeaderSize;
      $this->maxMultipartFields = $maxMultipartFields;
      $this->maxMultipartFiles = $maxMultipartFiles;

      $this->downloadsMaxBytesOnDisk = $downloadsMaxBytesOnDisk;
      $this->maxStreamBodySize = $maxStreamBodySize;
      $this->maxStreamIdleTime = $maxStreamIdleTime;
      $this->maxStreamWallTime = $maxStreamWallTime;
      $this->maxBodyTime = $maxBodyTime;
   }
}
