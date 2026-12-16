<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI;


use function count;
use function fclose;
use function fread;
use function fwrite;
use function getmypid;
use function max;
use function pack;
use function stream_set_blocking;
use function stream_set_chunk_size;
use function strlen;
use function substr;
use function unpack;

use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI\Connections\Drain;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Channels;


/**
 * Cross-worker broadcast bus.
 *
 * Channels live per worker (each fork+SO_REUSEPORT process has its own
 * registry), so a same-worker `broadcast()` reaches only local members. The
 * Relay closes that gap: the node creates one datagram socketpair per worker
 * before forking, and each worker keeps its own receive mailbox plus the send
 * ends of every peer mailbox. Publishing a broadcast sends a framed envelope
 * to every peer; each peer delivers it to its local room members.
 *
 * Best-effort and event-loop-native: the mailbox is a non-blocking datagram
 * socket registered for reads, a single broadcast is one datagram per peer,
 * and a peer whose mailbox is full (a worker that falls behind, a slot whose
 * worker is gone) drops the envelope at once (`$dropped`) instead of
 * stopping the broadcasting worker. An envelope longer than `$maxDatagram`
 * (the channel name and the encoded frame) reaches no peer: it counts as
 * dropped for each of them, and the worker logs a warning the first time.
 *
 * A worker joins the bus once (`wire()`, from the node that built it — the
 * dedicated server, or the HTTP node for the endpoints its routes upgrade
 * to) and leaves it when it drains for a recycle (`detach()`), so its slot's
 * mailbox is read by the replacement.
 */
class Relay implements Drain
{
   // * Config
   public static int $maxDatagram = 65536;     // 64 KiB — envelope cap per worker hop


   // * Metadata
   public static null|Relay $Instance = null;
   // The process that wired its relay (`getmypid()`): a second `wire()` in it
   // — after a `detach()` too — is a no-op; a fork wires its own
   private static int $wired = 0;
   // The process that warned of an envelope over the cap (`getmypid()`):
   // one warning per worker
   private static int $warned = 0;

   /** @var resource Per-worker receive mailbox (datagram socket). */
   public $Socket;
   /** @var array<int, resource> Send ends of every peer worker's mailbox. */
   public array $Peers = [];
   /**
    * Envelopes a peer did not get, one per peer: refused by its full
    * mailbox, or longer than `$maxDatagram`.
    */
   public private(set) int $dropped = 0;
   /**
    * Whether the `reading()` dispatch that just ended drained the datagram mailbox.
    */
   public private(set) bool $drained = false;


   /**
    * @param array<int, array<int, resource>> $buses One datagram socketpair per worker.
    */
   public function __construct (array $buses, int $index, int $workers)
   {
      // ! Keep my own receive end (non-blocking) — the rest are peers'.
      $this->Socket = $buses[$index][0];
      stream_set_blocking($this->Socket, false);
      // ! PHP streams never recv() more than their chunk_size (8192 by
      //   default), and a short recv() on a datagram socket DISCARDS the
      //   rest of the datagram — the mailbox must read whole envelopes.
      stream_set_chunk_size($this->Socket, self::$maxDatagram);

      // @ Keep the send end of every peer mailbox; close the ends I do not own.
      for ($worker = 0; $worker < $workers; $worker++) {
         if ($worker === $index) {
            // ? My own send end is unused — local delivery is direct.
            @fclose($buses[$worker][1]);
            continue;
         }
         // ! Never wait on a peer: a full mailbox refuses the envelope at once
         stream_set_blocking($buses[$worker][1], false);
         $this->Peers[] = $buses[$worker][1];
         // ? Peer receive ends belong to the peer worker's process.
         @fclose($buses[$worker][0]);
      }
   }

   /**
    * Join this worker to its server's bus and read its mailbox on the worker
    * loop — once per process: a second call, or one after `detach()`, does
    * nothing. No bus (a single worker, or one the master could not build):
    * nothing to join.
    *
    * @param array<int, array<int, resource>> $buses One datagram socketpair per worker.
    * @param int $index This worker's slot.
    * @param int $workers The server's worker count.
    */
   public static function wire (array $buses, int $index, int $workers): void
   {
      // ? No bus, or this process already joined it
      $process = (int) getmypid();
      if ($buses === [] || self::$wired === $process) {
         return;
      }
      self::$wired = $process;

      // @
      $Relay = new self($buses, $index, $workers);
      self::$Instance = $Relay;
      $Event = TCP_Server_CLI::$Event;
      $Event->add($Relay->Socket, $Event::EVENT_READ, $Relay);
   }

   /**
    * Leave the bus: this worker's mailbox is no longer read here (a
    * recycling worker hands its slot to the replacement), and its broadcasts
    * reach its own members only.
    */
   public static function detach (): void
   {
      // ?
      $Relay = self::$Instance;
      if ($Relay === null) {
         return;
      }

      // @
      self::$Instance = null;
      $Event = TCP_Server_CLI::$Event;
      $Event->del($Relay->Socket, $Event::EVENT_READ);
   }

   /**
    * Forward a broadcast frame to every peer worker (no-op when single-worker).
    */
   public static function publish (string $channel, string $frame): void
   {
      self::$Instance?->relay($channel, $frame);
   }

   /**
    * Send the framed envelope to each peer mailbox (best-effort, non-blocking).
    */
   public function relay (string $channel, string $frame): void
   {
      // ! Envelope: 4-byte channel length + channel + pre-encoded WS frame.
      $envelope = pack('N', strlen($channel)) . $channel . $frame;

      $length = strlen($envelope);

      // ? A single datagram must carry the whole envelope: over the cap, no
      //   peer gets it — counted for each, and said once per worker
      if ($length > self::$maxDatagram) {
         $this->dropped += count($this->Peers);
         self::warn($length);

         return;
      }

      // @@ A full peer refuses the datagram at once: it is dropped for that peer
      foreach ($this->Peers as $Peer) {
         if (@fwrite($Peer, $envelope) !== $length) {
            $this->dropped++;
         }
      }
   }

   /**
    * Log, once per worker, that a broadcast was too long for the peers.
    */
   private static function warn (int $length): void
   {
      // ?
      $process = (int) getmypid();
      if (self::$warned === $process) {
         return;
      }
      self::$warned = $process;

      // @
      $cap = self::$maxDatagram;
      $Logger = new Logger(channel: 'WS.Relay', global: true);
      $Logger->log(
         warning: "@\\;A broadcast envelope of {$length} bytes is over the relay's {$cap}-byte datagram cap: only this worker's members got it (logged once per worker).@\\;"
      );
   }

   /**
    * Drain inbound envelopes and deliver each to local room members. Invoked by
    * the event loop when the mailbox socket is readable.
    *
    * @param resource $Socket
    */
   public function reading ($Socket): void
   {
      $this->drained = false;
      while (true) {
         $datagram = @fread($Socket, max(1, self::$maxDatagram));
         if ($datagram === '' || $datagram === false) {
            // ! Only an empty read proves the mailbox empty: a failed read
            //   keeps the rearm so queued envelopes are reported again
            $this->drained = $datagram === '';
            break;
         }
         if (strlen($datagram) < 4) {
            continue;
         }

         $header = unpack('N', substr($datagram, 0, 4));
         if ($header === false) {
            continue;
         }
         $length = $header[1];

         // ? A short or malformed envelope must be undeliverable — a
         //   partial frame written to members corrupts their stream
         //   framing beyond recovery.
         if (strlen($datagram) < 4 + $length + 2) {
            continue;
         }

         $channel = substr($datagram, 4, $length);
         $frame = substr($datagram, 4 + $length);

         // @ Local delivery only — never re-publish (avoids a cross-worker loop).
         Channels::find($channel)?->broadcast($frame, null);
      }
   }
}
