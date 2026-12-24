<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;


use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI\Connections\TLS;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;


/**
 * Cold per-connection transfer state lazily allocated by `Packages` only when
 * backpressure, file streaming, lingering close, incomplete receive-carry
 * deadlines, transport logging, or buffer accounting activates.
 *
 * Holds no reference back to `Packages` or `Connection` so releasing it
 * never creates a GC cycle.
 *
 * @internal
 */
final class Transfer
{
   use Redactable;

   // * Data
   // # Backpressure
   public int $pendingOffset = 0;
   public float $pendingDeadline = 0.0;
   public int $pendingSince = 0;
   public int $pendingSinceNS = 0;
   public int $pendingProgress = 0;
   public int $writeDeadlineNS = 0;
   public int $writeTimer = 0;
   public null|Scheduler $WriteEvent = null;
   public null|object $WriteToken = null;
   /** Set with the first write of a TLS session that moved nothing. */
   public null|TLS $TLS = null;
   // # File streaming & queued pipeline responses
   /** @var array<int, array<string, mixed>> */
   public array $downloading = [];
   /** @var array<int, array<string, mixed>> */
   public array $uploading = [];
   /** @var array<int, array<string, mixed>> */
   public array $stagedUploading = [];
   /** @var array<int, array{buffer:string, uploads:array<int, array<string, mixed>>}> */
   #[Secret(['buffer'])]
   public array $pendingResponses = [];
   /** @var null|resource */
   public mixed $directUploadHandler = null;
   public int $directUploadRate = 0;
   public int $directUploadRemaining = 0;
   public int $owedResponses = 0;
   // # Lingering close
   public int $lingerTimer = 0;
   public null|Scheduler $LingerEvent = null;
   public int $lingeringSinceNS = 0;
   public int $lingerQueued = -1;
   // # Incomplete receive-carry deadlines
   public int $carryStarted = 0;
   public int $carryDeadline = 0;
   // # Lazy transport companions
   public null|Logger $Logger = null;
   public null|Buffers $Accountant = null;
}
