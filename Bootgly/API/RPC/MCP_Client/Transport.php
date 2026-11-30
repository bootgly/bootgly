<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP_Client;


use const JSON_THROW_ON_ERROR;
use function json_decode;
use function strcspn;
use function strlen;
use function strpos;
use function substr_count;
use JsonException;
use LogicException;
use SensitiveParameter;

use Bootgly\API\RPC\MCP_Client\Failure\Kinds;


/**
 * The wire under an MCP client. The client owns the protocol — the eras, the
 * ids, every message and header value; a transport only maps an `Exchange` to
 * its wire (frames it, sends it), parses what comes back and returns the
 * answer whose id matches, as a `Reply`.
 *
 * The shipped transports are the supported ones: Streamable HTTP
 * (`WPI\Nodes\MCP_Client_CLI`) and stdio (`CLI\MCP\Client`). An application
 * transport extends this class at its own risk. Later members (a streamed
 * read, a listening stream) arrive with default bodies (that throw, or do
 * nothing, as `end()` does), never as new abstract methods within 1.x.
 */
abstract class Transport
{
   /**
    * The most arrays and objects one message may hold. Decoded, an object
    * costs some 420 bytes and a list some 230 for a few bytes of JSON (`[1],`
    * is four), so without it a bounded answer could cost some sixty times its
    * size in memory; past this bound the message is refused before it is
    * decoded. Within it the worst answer (containers, then short strings)
    * still costs about 25 times its size: some 95 MiB under a 4 MiB answer.
    */
   public const int CONTAINERS = 131_072;

   // * Config
   // ...

   // * Data
   // ...

   // * Metadata
   /**
    * Where the transport leads — the key of the client's per-worker era cache:
    * the endpoint URL without its userinfo (HTTP), a digest of the command,
    * directory and environment (stdio). Empty: never cached.
    */
   public protected(set) string $peer = '';
   /**
    * Whether the wire is Streamable HTTP: the client composes the HTTP
    * headers, reads the HTTP status of the era probe and, in the stateless
    * era, lets the closed answer be the cancellation.
    */
   public protected(set) bool $HTTP = false;
   /**
    * How many times the transport has started its peer (stdio: the server
    * process). A legacy session lives only as long as one start: the client
    * opens a new one when this changes.
    */
   public protected(set) int $generation = 0;


   /**
    * Decode one JSON message of the peer — the one way the client and the
    * shipped transports read what a server wrote. A message with more than
    * `CONTAINERS` arrays and objects (counted outside its strings) is refused
    * before it is decoded.
    *
    * @param string $JSON The message.
    *
    * @return mixed The message decoded (objects as arrays).
    *
    * @throws JsonException Not JSON.
    * @throws Failure `Protocol`: past `CONTAINERS`.
    */
   public static function decode (string $JSON): mixed
   {
      // ? Arrays and objects are counted outside the strings only when the
      //   brackets alone could pass the bound — one linear walk, string by
      //   string (a regex gives up on long, escaped text)
      if (
         strlen($JSON) > self::CONTAINERS
         && substr_count($JSON, '{') + substr_count($JSON, '[') > self::CONTAINERS
      ) {
         $length = strlen($JSON);
         $offset = 0;
         $count = 0;
         // @@
         while ($offset < $length) {
            $quote = strpos($JSON, '"', $offset);
            $end = $quote === false ? $length : $quote;
            $count += substr_count($JSON, '{', $offset, $end - $offset)
               + substr_count($JSON, '[', $offset, $end - $offset);
            if ($count > self::CONTAINERS) {
               throw new Failure(Kinds::Protocol, 'MCP client: the message holds more arrays and objects than Transport::CONTAINERS.');
            }
            if ($quote === false) {
               break;
            }
            // @@ Past the string: its escapes, then its closing quote
            $offset = $quote + 1;
            while (true) {
               $offset += strcspn($JSON, '"\\', $offset);
               if ($offset >= $length) {
                  // (an unterminated string: not JSON, refused by the decoding)
                  break 2;
               }
               if ($JSON[$offset] === '\\') {
                  $offset += 2;

                  continue;
               }
               $offset++;

               break;
            }
         }
      }

      // :
      return json_decode($JSON, associative: true, flags: JSON_THROW_ON_ERROR);
   }

   /**
    * A copy would share the peer — the stdio child, the HTTP session — and
    * end it when either copy is closed or destroyed, so none is made.
    *
    * @throws LogicException Always: build a new transport instead.
    */
   public function __clone (): void
   {
      throw new LogicException('MCP client: a transport is never copied — build a new transport.');
   }

   /**
    * Get the wire ready before the client composes a message: a transport
    * whose peer ended while idle releases it here, and its `generation`
    * changes — so a legacy session is opened again before the message, and
    * the next `send()` starts a new peer. Nothing by default.
    */
   public function prepare (): void
   {
      // (nothing to get ready)
   }

   /**
    * End a legacy session the client was handed but refused before using it
    * — an `initialize` answer naming a revision it does not speak, or
    * offering no tools: the HTTP transport sends that session's `DELETE`,
    * best effort, so the server does not keep it until it expires. Nothing
    * by default (stdio has no sessions).
    *
    * @param string $session The `Mcp-Session-Id` the server sent (visible ASCII, at most 256 bytes: checked by the client).
    * @param string $revision The protocol revision the `DELETE` names (one this client speaks).
    */
   public function end (#[SensitiveParameter] string $session, string $revision): void
   {
      // (no session to end)
   }

   /**
    * Send one message and, for a request, return the answer whose id matches.
    *
    * @param Exchange $Exchange The message, composed by the client.
    *
    * @return Reply The answer (and, on HTTP, the status and headers read).
    *
    * @throws Failure `Transport` (no answer), `Timeout` (past the deadline) or
    *         `Protocol` (an answer without the matching id, an unexpected media type).
    */
   abstract public function send (Exchange $Exchange): Reply;

   /**
    * End the conversation: close the legacy session (HTTP `DELETE`) or the
    * server process (stdio), and release the wire. Safe to call twice.
    */
   abstract public function close (): void;
}
