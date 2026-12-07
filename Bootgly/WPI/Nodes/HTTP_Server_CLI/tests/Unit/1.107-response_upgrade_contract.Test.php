<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;


/**
 * `Response::upgrade()` decides a protocol switch while the route runs and
 * writes nothing; `Response::transfer()` performs it when the response is
 * emitted.
 *
 * `upgrade()`:
 * - throws `LogicException` on a Response bound to no request, a second
 *   call, a response already sent, streamed, deferred or hinted (a 103 left),
 *   one whose request already ended, and one outside the generation that
 *   holds the request's lease;
 * - refuses as a normal response, before the protocol is asked: a draining
 *   or recycling worker (`503`), an HTTP/2 stream (`400`), a request with a
 *   body or a `Transfer-Encoding` (`400`);
 * - a protocol refusal sets its status and its string header fields;
 * - an accepted switch sets `101 Switching Protocols` and the protocol; then
 *   `hint()` writes nothing, `defer()`, an SSE stream, `send()`, `append()`,
 *   `upload()` and `View->render()` throw, a status set afterwards (`code()`, `__invoke()`) or
 *   `reset()` cancels it, an in-place `__invoke(code: 101)` throws like
 *   `code(101)` and sets no body, and a clone keeps the `101` without the
 *   protocol, its own `__invoke(code: 101)` throwing too.
 *
 * `transfer()`:
 * - with the switch still holding: ends the exchange with `101`, hands the
 *   protocol the connection, the live Request, the negotiated fields and the
 *   `Set-Cookie` lines alone (CRLF-terminated) — queued, set as a field
 *   under any casing or prepared, as the head would serialize them — and drops the
 *   connection's decode template; a protocol that throws while it takes
 *   the connection is reported and the connection closed, and the exchange
 *   ends as a cancellation (`null`), never `101`, the request and the
 *   decode template still released;
 * - otherwise — no protocol (a copy), a closed socket, a connection no
 *   longer established, one lingering after a rejection, one asked to close,
 *   a draining worker — never switches: the response becomes `503`,
 *   says `Connection: close` and closes the connection after it.
 */
if (! class_exists('U1107Protocol', false)) {
   /**
    * A protocol endpoint that records what it was asked.
    */
   final class U1107Protocol implements Protocol
   {
      // * Config
      public int $answer;
      /** @var array<string,mixed> */
      public array $fields;
      public null|string $failure;

      // * Metadata
      public private(set) int $negotiations = 0;
      /** @var array<int,array{0:Connection,1:Request,2:array<string,mixed>,3:string}> */
      public private(set) array $Upgrades = [];


      /**
       * @param array<string,mixed> $fields
       */
      public function __construct (int $answer = 101, array $fields = ['accept' => 'k'], null|string $failure = null)
      {
         $this->answer = $answer;
         $this->fields = $fields;
         $this->failure = $failure;
      }

      public function negotiate (Request $Request, array &$fields): int
      {
         $this->negotiations++;
         $fields = $this->fields;

         return $this->answer;
      }

      public function upgrade (
         Connection $Connection,
         Request $Request,
         #[SensitiveParameter] array $fields,
         #[SensitiveParameter] string $extra
      ): void
      {
         $this->Upgrades[] = [$Connection, $Request, $fields, $extra];
         if ($this->failure !== null) {
            throw new RuntimeException($this->failure);
         }
      }
   }
}


return new Test(
   description: 'Response: upgrade() decides a protocol switch and transfer() performs it, or answers 503 and closes',
   test: function () {
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      // ! A TLS context an earlier suite left would make every in-process Connection handshake
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldDraining = TCP_Server_CLI::$draining;
      $oldRecycling = TCP_Server_CLI::$recycling;
      $Sockets = [];
      $Evidence = ['error' => ''];

      // ! A decoded Request from a head of its own
      $Decode = static function (string $head): Request {
         $Connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         $Connection->ip = '127.0.0.1';
         $Connection->port = 41107;
         $Connection->encrypted = false;
         $Connection->writes = 1;
         $Package = new class extends TCPPackages {
            // ! decode() only reads the connection truth and the reject slot
            public function __construct () {}

            public function reject (string $raw): void
            {
               throw new RuntimeException("A 1.107 head was rejected: {$raw}");
            }
         };
         $Package->Connection = $Connection;
         $Request = new Request;
         $Request->reset();
         $Request->decode($Package, $head, strlen($head));

         return $Request;
      };
      $upgrade = "GET /ws HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\r\n";
      // ! A Response bound to a live connection on a socket pair, and the
      //   client end, which never blocks
      $Bind = static function (null|string $head = null) use (&$Sockets, $Decode, $upgrade): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U1107 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         $Sockets[] = $Server;
         $Sockets[] = $Client;
         $Connection = new Connection($Server, '127.0.0.1', 41000 + count($Sockets));
         $Request = $Decode($head ?? $upgrade);
         $Response = new Response;
         $Response->reset($Connection, $Request);

         return [$Response, $Connection, $Request, $Client];
      };
      // ! The exception class and message an upgrade() call threw, or ''
      $Throws = static function (Closure $Call): string {
         try {
            $Call();
         }
         catch (Throwable $Throwable) {
            return $Throwable::class . ": {$Throwable->getMessage()}";
         }

         return '';
      };

      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$draining = false;
         TCP_Server_CLI::$recycling = false;

         // @ LogicException: no request, twice, sent, streamed, deferred, hinted
         $Protocol = new U1107Protocol;
         $thrown = [];
         $thrown['unbound'] = $Throws(static fn () => new Response()->upgrade($Protocol));
         [$Twice] = $Bind();
         $Twice->upgrade($Protocol);
         $thrown['twice'] = $Throws(static fn () => $Twice->upgrade($Protocol));
         [$Sent] = $Bind();
         $Sent->send('done');
         $thrown['sent'] = $Throws(static fn () => $Sent->upgrade($Protocol));
         [$Streamed] = $Bind();
         $Streamed->stream = true;
         $thrown['streamed'] = $Throws(static fn () => $Streamed->upgrade($Protocol));
         [$Deferred] = $Bind();
         $Deferred->deferred = true;
         $thrown['deferred'] = $Throws(static fn () => $Deferred->upgrade($Protocol));
         [$Hinted, , , $HintedClient] = $Bind();
         $Hinted->hint('</app.css>; rel=preload');
         $hinted = (string) fread($HintedClient, 8192);
         $thrown['hinted'] = $Throws(static fn () => $Hinted->upgrade($Protocol));
         // ! A request that already ended: its exchange finished
         [$Ended, , $EndedRequest] = $Bind();
         $Copy = clone $Ended;
         Exchange::fetch($EndedRequest)?->finish(200);
         $thrown['ended'] = $Throws(static fn () => $Ended->upgrade($Protocol));
         // ! Another generation holds the request's lease
         [$Leased, , $LeasedRequest] = $Bind();
         $LeasedCopy = clone $Leased;
         $LeasedExchange = Exchange::fetch($LeasedRequest);
         if ($LeasedExchange !== null) {
            Cancellation::claim($LeasedExchange, Cancellation::open($LeasedCopy));
         }
         $thrown['leased'] = $Throws(static fn () => $Leased->upgrade($Protocol));
         $Evidence['thrown'] = array_map(
            static fn (string $thrown): bool => str_starts_with($thrown, 'LogicException: '),
            $thrown
         );
         $Evidence['hinted'] = [str_starts_with($hinted, 'HTTP/1.1 103 Early Hints'), $Protocol->negotiations];
         unset($Copy, $LeasedCopy);

         // @ Refused before the protocol is asked
         $Asked = new U1107Protocol;
         $refused = [];
         TCP_Server_CLI::$draining = true;
         [$Draining] = $Bind();
         $refused['draining'] = $Draining->upgrade($Asked)->code;
         TCP_Server_CLI::$draining = false;
         TCP_Server_CLI::$recycling = true;
         [$Recycling] = $Bind();
         $refused['recycling'] = $Recycling->upgrade($Asked)->code;
         TCP_Server_CLI::$recycling = false;
         [$Stream, , $StreamRequest] = $Bind();
         $StreamRequest->stream = 1;
         $refused['HTTP/2'] = $Stream->upgrade($Asked)->code;
         [$Bodied, , $BodiedRequest] = $Bind();
         $BodiedRequest->Body->length = 5;
         $refused['body'] = $Bodied->upgrade($Asked)->code;
         [$Chunked] = $Bind("GET /ws HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nTransfer-Encoding: chunked\r\n\r\n");
         $refused['transfer-encoding'] = $Chunked->upgrade($Asked)->code;
         $Evidence['refused'] = [$refused, $Asked->negotiations, $Draining->Protocol, $Bodied->Protocol];

         // @ The protocol refuses: its status and string fields
         $Refusing = new U1107Protocol(426, ['Sec-WebSocket-Version' => '13', 'X-Ignored' => 13]);
         [$Refused] = $Bind();
         $Refused->upgrade($Refusing);
         $Evidence['refusal'] = [
            $Refused->code,
            $Refused->Header->get('Sec-WebSocket-Version'),
            $Refused->Header->get('X-Ignored'),
            $Refused->Protocol,
         ];

         // @ Accepted: 101, the protocol pending; hint() writes nothing,
         //   defer() and an SSE stream throw
         $Accepting = new U1107Protocol;
         [$Accepted, , , $AcceptedClient] = $Bind();
         $returned = $Accepted->upgrade($Accepting);
         $Accepted->hint('</app.css>; rel=preload');
         $Evidence['accepted'] = [
            $returned === $Accepted,
            $Accepted->code,
            // ! The status line is internal: read it in the Response's scope
            (fn (): string => "{$this->status}|{$this->response}")->call($Accepted),
            $Accepted->Protocol === $Accepting,
            (string) fread($AcceptedClient, 8192),
            $Accepted->hints,
            str_starts_with($Throws(static fn () => $Accepted->defer(static function (): void {})), 'LogicException: '),
            str_starts_with($Throws(static fn () => $Accepted->SSE->open()), 'LogicException: '),
            str_starts_with($Throws(static fn () => $Accepted->code(101)), 'InvalidArgumentException: '),
            str_starts_with($Throws(static fn () => $Accepted->send('sent body')), 'LogicException: '),
            str_starts_with($Throws(static fn () => $Accepted->upload('uploaded.txt')), 'LogicException: '),
            str_starts_with($Throws(static fn () => $Accepted->View->render('page')), 'LogicException: '),
            $Accepted->Body->raw,
            $Accepted->Protocol === $Accepting,
            str_starts_with($Throws(static fn () => $Accepted->append('appended body')), 'LogicException: '),
            // ! The content is internal: read it in the Response's scope
            (fn (): mixed => $this->content)->call($Accepted),
         ];

         // @ Cancelled: a status set afterwards, an in-place __invoke(), reset()
         [$Coded] = $Bind();
         $Coded->upgrade($Accepting)->code(500);
         [$Invoked] = $Bind();
         $Invoked->upgrade($Accepting)(code: 500);
         [$Reset, $ResetConnection, $ResetRequest] = $Bind();
         $Reset->upgrade($Accepting);
         $Reset->reset($ResetConnection, $ResetRequest);
         [$Invoked101] = $Bind();
         $Invoked101->upgrade($Accepting);
         $invoked101 = $Throws(static fn () => $Invoked101(code: 101, body: 'dropped body'));
         $Evidence['cancelled'] = [
            [$Coded->code, $Coded->Protocol],
            [$Invoked->code, $Invoked->Protocol],
            [$Reset->code, $Reset->Protocol],
            [str_starts_with($invoked101, 'InvalidArgumentException: '), $Invoked101->Body->raw],
         ];

         // @ A clone keeps the 101, never the protocol
         [$Source] = $Bind();
         $Source->upgrade($Accepting);
         $Clone = clone $Source;
         $cloned = $Throws(static fn () => $Clone(code: 101, body: 'clone body'));
         $Evidence['clone'] = [
            $Clone->code,
            $Clone->Protocol,
            $Source->Protocol === $Accepting,
            str_starts_with($cloned, 'InvalidArgumentException: '),
            $Clone->Body->raw,
         ];

         // @ transfer(): the switch holds
         $Switching = new U1107Protocol(101, ['accept' => 'key', 'subprotocol' => 'chat']);
         [$Switched, $SwitchedConnection, $SwitchedRequest] = $Bind();
         $SwitchedConnection->Template = new stdClass;
         $SwitchedConnection->known = 'GET /ws';
         $Switched->Header->queue('Set-Cookie', 'session=abc; HttpOnly');
         $Switched->Header->set('X-Other', 'dropped');
         $Switched->Header->queue('X-Queued', 'dropped');
         $Switched->Header->queue('Set-Cookie', 'theme=dark');
         $Switched->Header->set('set-cookie', 'lang=en');
         $Switched->Header->prepare(['X-Prepared' => 'dropped']);
         $Switched->upgrade($Switching);
         $SwitchExchange = new Exchange;
         $codes = [];
         $SwitchExchange->observe(static function (Exchange $Exchange, null|int $code) use (&$codes): void {
            $codes[] = $code;
         });
         $switched = $Switched->transfer($SwitchedConnection, $SwitchExchange);
         $Upgrade = $Switching->Upgrades[0] ?? null;
         $Evidence['transfer'] = [
            $switched,
            count($Switching->Upgrades),
            $Upgrade !== null && $Upgrade[0] === $SwitchedConnection,
            $Upgrade !== null && $Upgrade[1] === $SwitchedRequest,
            $Upgrade[2] ?? null,
            $Upgrade[3] ?? null,
            $codes,
            $SwitchedConnection->Template,
            $SwitchedConnection->known,
            $Switched->Protocol,
            $SwitchedConnection->closeAfterWrite,
         ];

         // @ transfer(): a cookie only prepared reaches the 101 too
         $Preparing = new U1107Protocol;
         [$Prepared, $PreparedConnection] = $Bind();
         $Prepared->Header->prepare(['Set-Cookie' => 'prepared=1', 'X-Prepared' => 'dropped']);
         $Prepared->upgrade($Preparing);
         $Prepared->transfer($PreparedConnection, null);
         $Evidence['prepared'] = $Preparing->Upgrades[0][3] ?? null;

         // @ transfer(): a protocol that throws — reported, closed, the
         //   exchange cancelled rather than switched
         $Failing = new U1107Protocol(failure: 'U1107 protocol failure');
         [$Failed, $FailedConnection, $FailedRequest] = $Bind();
         $FailedConnection->Template = new stdClass;
         $FailedConnection->known = 'GET /ws';
         $Failed->upgrade($Failing);
         // ! A payload the request still held: the switch's cleanup releases it
         $FailedRequest->Body->raw = 'held body';
         $FailedExchange = new Exchange;
         $failedCodes = [];
         $FailedExchange->observe(static function (Exchange $Exchange, null|int $code) use (&$failedCodes): void {
            $failedCodes[] = $code;
         });
         $PreviousReporters = Throwables::$reporters;
         $failedReports = [];
         Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$failedReports): void {
            $failedReports[] = [$Throwable->getMessage(), $context['phase'] ?? null];
         }];
         try {
            $failed = $Failed->transfer($FailedConnection, $FailedExchange);
         }
         finally {
            Throwables::$reporters = $PreviousReporters;
         }
         $Evidence['failed'] = [
            $failed,
            count($Failing->Upgrades),
            $failedCodes,
            $failedReports,
            $FailedConnection->Connection->status === Connections::STATUS_CLOSED,
            [$FailedConnection->Template, $FailedConnection->known, $FailedRequest->Body->raw],
         ];

         // @ transfer(): the switch no longer holds — 503, close
         $Refuse = static function (Response $Response, Connection $Connection): array {
            $switched = $Response->transfer($Connection, null);

            return [
               $switched,
               $Response->code,
               $Response->Header->get('Connection'),
               $Connection->closeAfterWrite,
               $Response->Protocol,
            ];
         };
         $Late = new U1107Protocol;
         $unheld = [];
         // ! A copy: the 101 without the protocol
         [$Original, $CopyConnection] = $Bind();
         $Original->upgrade($Late);
         $unheld['copy'] = $Refuse(clone $Original, $CopyConnection);
         // ! The socket closed
         [$Closed, $ClosedConnection] = $Bind();
         $Closed->upgrade($Late);
         fclose($ClosedConnection->Socket);
         $unheld['closed'] = $Refuse($Closed, $ClosedConnection);
         // ! The connection is no longer established
         [$Ending, $EndingConnection] = $Bind();
         $Ending->upgrade($Late);
         $EndingConnection->status = Connections::STATUS_CLOSING;
         $unheld['ending'] = $Refuse($Ending, $EndingConnection);
         // ! The connection lingers after a rejection
         [$Lingering, $LingeringConnection] = $Bind();
         $Lingering->upgrade($Late);
         Closure::bind(static function (TCPPackages $Packages): void {
            $Packages->lingering = 1;
         }, null, TCPPackages::class)($LingeringConnection);
         $unheld['lingering'] = $Refuse($Lingering, $LingeringConnection);
         // ! The connection was asked to close
         [$Closing, $ClosingConnection] = $Bind();
         $Closing->upgrade($Late);
         $ClosingConnection->closeAfterWrite = true;
         $unheld['closing'] = $Refuse($Closing, $ClosingConnection);
         // ! The worker started draining after the route accepted
         [$Drained, $DrainedConnection] = $Bind();
         $Drained->upgrade($Late);
         TCP_Server_CLI::$draining = true;
         $unheld['draining'] = $Refuse($Drained, $DrainedConnection);
         TCP_Server_CLI::$draining = false;
         $Evidence['unheld'] = [$unheld, count($Late->Upgrades)];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$draining = $oldDraining;
         TCP_Server_CLI::$recycling = $oldRecycling;
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the fixture runs: {$Evidence['error']}"
      );
      yield assert(
         assertion: ($Evidence['thrown'] ?? null) === [
            'unbound' => true,
            'twice' => true,
            'sent' => true,
            'streamed' => true,
            'deferred' => true,
            'hinted' => true,
            'ended' => true,
            'leased' => true,
         ] && ($Evidence['hinted'] ?? null) === [true, 1],
         description: 'upgrade() throws LogicException unbound, twice, sent, streamed, deferred, hinted, ended and outside the lease: '
            . json_encode([$Evidence['thrown'] ?? null, $Evidence['hinted'] ?? null])
      );
      yield assert(
         assertion: ($Evidence['refused'] ?? null) === [
            ['draining' => 503, 'recycling' => 503, 'HTTP/2' => 400, 'body' => 400, 'transfer-encoding' => 400],
            0,
            null,
            null,
         ],
         description: 'a draining or recycling worker answers 503, an HTTP/2 stream or a body 400, the protocol never asked: '
            . json_encode($Evidence['refused'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['refusal'] ?? null) === [426, '13', '', null],
         description: 'a protocol refusal sets its status and its string header fields: ' . json_encode($Evidence['refusal'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['accepted'] ?? null) === [
            true,
            101,
            '101 Switching Protocols|HTTP/1.1 101 Switching Protocols',
            true,
            '',
            '',
            true,
            true,
            true,
            true,
            true,
            true,
            '',
            true,
            true,
            '',
         ],
         description: 'an accepted switch is 101 with the protocol pending; hint() writes nothing; defer(), an SSE stream, code(101), send(), append(), upload() and View->render() throw and set no body: '
            . json_encode($Evidence['accepted'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['cancelled'] ?? null) === [[500, null], [500, null], [200, null], [true, '']],
         description: 'code(), __invoke() and reset() cancel a pending switch; __invoke(code: 101) throws like code(101) and sets no body: ' . json_encode($Evidence['cancelled'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['clone'] ?? null) === [101, null, true, true, ''],
         description: 'a clone keeps the 101 without the protocol, and its __invoke(code: 101) throws and sets no body: ' . json_encode($Evidence['clone'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['transfer'] ?? null) === [
            true,
            1,
            true,
            true,
            ['accept' => 'key', 'subprotocol' => 'chat'],
            "Set-Cookie: session=abc; HttpOnly\r\nSet-Cookie: theme=dark\r\nset-cookie: lang=en\r\n",
            [101],
            null,
            '',
            null,
            false,
         ],
         description: 'transfer() ends the exchange with 101 and hands the protocol the connection, the Request, the fields and the Set-Cookie lines alone, from every source: '
            . json_encode($Evidence['transfer'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['prepared'] ?? null) === "Set-Cookie: prepared=1\r\n",
         description: 'a Set-Cookie only prepared (no queued line, no field) reaches the 101 alone: ' . json_encode($Evidence['prepared'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['failed'] ?? null) === [true, 1, [null], [['U1107 protocol failure', 'upgrade']], true, [null, '', '']],
         description: 'a protocol that throws while it takes the connection is reported, the connection closed, the exchange ends as a cancellation, never 101, and the request is still released: '
            . json_encode($Evidence['failed'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['unheld'] ?? null) === [
            [
               'copy' => [false, 503, 'close', true, null],
               'closed' => [false, 503, 'close', true, null],
               'ending' => [false, 503, 'close', true, null],
               'lingering' => [false, 503, 'close', true, null],
               'closing' => [false, 503, 'close', true, null],
               'draining' => [false, 503, 'close', true, null],
            ],
            0,
         ],
         description: 'without the switch holding — a copy, a closed socket, a connection no longer established, a lingering one, one asked to close, a draining worker — transfer() answers 503 and closes: '
            . json_encode($Evidence['unheld'] ?? null)
      );
   }
);
