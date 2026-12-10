<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * REQ-1 — RFC 9112 §3.2 / §3.2.4 and RFC 3986: validate request-target octets
 * and form (`origin-form`, `OPTIONS *` only for asterisk-form), answer
 * `OPTIONS *` server-wide before middleware/routing with `200 OK`, `Allow` and
 * `Content-Length: 0`, and replace `strtok()` in `Request::$URL`.
 */
return new Test(
   description: 'REQ-1: request-target rejects non-ASCII, fragments, backslashes, and non-OPTIONS *; OPTIONS * answers 200 with Allow',
   test: new Assertions(Case: function (): Generator {
      $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($pair === false) {
         throw new RuntimeException('stream_socket_pair failed');
      }

      $Connection = new Connection($pair[0], '127.0.0.1', 51003);
      $Connection->encrypted = false;

      $Package = new class($Connection) extends TCPPackages {
         public string $rejection = '';

         public function reject (string $raw): void
         {
            $this->rejected = true;
            $this->rejection = $raw;
         }
      };

      $Parse = static function (string $head) use ($Package): string {
         $Package->rejected = false;
         $Package->rejection = '';
         $buf = $head;
         $Frame = Frame::parse($Package, $buf, strlen($head));

         return $Frame !== null ? "{$Frame->method} {$Frame->URI}" : $Package->rejection;
      };

      $r400 = "HTTP/1.1 400 Bad Request\r\n\r\n";
      $h = "Host: 127.0.0.1:8080\r\n\r\n";

      // @ Invalid request-target octets and forms → 400
      $cases400 = [
         'asterisk_get' => "GET * HTTP/1.1\r\n{$h}",
         'asterisk_head' => "HEAD * HTTP/1.1\r\n{$h}",
         'asterisk_post' => "POST * HTTP/1.1\r\nHost: 127.0.0.1:8080\r\nContent-Length: 0\r\n\r\n",
         'non_ascii_utf8' => "GET /caf\xC3\xA9 HTTP/1.1\r\n{$h}",
         'non_ascii_query' => "GET /spec?x=\xC3\xA9 HTTP/1.1\r\n{$h}",
         'overlong_utf8' => "GET /\xC0\xAF HTTP/1.1\r\n{$h}",
         'fragment' => "GET /spec#frag HTTP/1.1\r\n{$h}",
         'backslash' => "GET /path\\file HTTP/1.1\r\n{$h}",
         'query_only_admin' => "GET ?/admin HTTP/1.1\r\n{$h}",
         'query_only_bare' => "GET ? HTTP/1.1\r\n{$h}",
         'slashless' => "GET spec HTTP/1.1\r\n{$h}",
         'authority_form_get' => "GET 127.0.0.1:8080 HTTP/1.1\r\n{$h}",
      ];
      $got400 = [];
      $exp400 = [];
      foreach ($cases400 as $label => $wire) {
         $got400[$label] = $Parse($wire);
         $exp400[$label] = $r400;
      }

      yield new Assertion(
         description: 'Invalid request-target forms and non-RFC3986 octets all answer 400',
      )
         ->expect($got400)
         ->to->be($exp400)
         ->assert();

      // @ Valid targets: origin-form (with query & brackets) and OPTIONS *
      yield new Assertion(
         description: 'Valid origin-form targets and OPTIONS * pass Frame::parse()',
      )
         ->expect([
            'origin' => $Parse("GET /spec HTTP/1.1\r\n{$h}"),
            'origin_query' => $Parse("GET /spec?a[0]=1&b=2%203 HTTP/1.1\r\n{$h}"),
            'options_star' => $Parse("OPTIONS * HTTP/1.1\r\n{$h}"),
         ])
         ->to->be([
            'origin' => 'GET /spec',
            'origin_query' => 'GET /spec?a[0]=1&b=2%203',
            'options_star' => 'OPTIONS *',
         ])
         ->assert();

      // @ Request::$URL no longer uses strtok() (leading '?' is not skipped)
      $Req = new Request;
      $RefURI = new ReflectionProperty(Request::class, 'URI');
      $RefURL = new ReflectionProperty(Request::class, '_URL');
      $RefURI->setValue($Req, '?/admin');
      $RefURL->setValue($Req, null);
      $leadingQueryURL = $Req->URL;
      $RefURI->setValue($Req, '/users/42/?page=1');
      $RefURL->setValue($Req, null);
      $normalURL = $Req->URL;
      yield new Assertion(
         description: 'Request::$URL splits on first ? without strtok() autocorrection',
      )
         ->expect([$leadingQueryURL, $normalURL])
         ->to->be(['', '/users/42'])
         ->assert();

      // @ OPTIONS * answered server-wide by Encoder_ before routing/catch-all
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldReq = $WPI->Request ?? null;
      $OldRes = $WPI->Response ?? null;
      $OldRouter = $WPI->Router ?? null;
      $OldHandler = SAPI::$Handler ?? null;
      $OldMws = SAPI::$Middlewares ?? null;
      $OldEnv = SAPI::$Environment;

      try {
         SAPI::$Environment = Environments::Production;
         $Server = new Server;
         pcntl_alarm(0);
         $Server::$Request = new Request;
         $Server::$Response = new Response;
         $Server::$Router = new Router;
         $WPI->Server = $Server;
         $WPI->Request = $Server::$Request;
         $WPI->Response = $Server::$Response;
         $WPI->Router = $Server::$Router;
         SAPI::$Middlewares = new SAPI\Middlewares;
         SAPI::$Handler = static function (Request $Request, Response $Response, Router $Router): Generator {
            yield $Router->route('/*', static fn (Request $Req, Response $Res): Response => $Res(code: 404, body: 'Not Found'));
         };

         $Decoder = new Decoder_;
         $Encoder = new Encoder_;
         $raw = "OPTIONS * HTTP/1.1\r\n{$h}";
         $Package->rejected = false;
         $Decoder->decode($Package, $raw, strlen($raw));
         $WPI->Request = $Server::$Request;
         $len = 0;
         $wire = $Encoder->encode($Package, $len);

         yield new Assertion(
            description: 'OPTIONS * answers 200 OK with Allow header and Content-Length: 0 before catch-all',
         )
            ->expect([
               'status_200' => str_starts_with($wire, "HTTP/1.1 200 OK\r\n"),
               'has_allow' => str_contains($wire, "Allow: GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS\r\n"),
               'empty_body' => str_ends_with($wire, "Content-Length: 0\r\n\r\n"),
            ])
            ->to->be([
               'status_200' => true,
               'has_allow' => true,
               'empty_body' => true,
            ])
            ->assert();
      }
      finally {
         SAPI::$Environment = $OldEnv;
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         if ($OldReq !== null) {
            $WPI->Request = $OldReq;
         }
         if ($OldRes !== null) {
            $WPI->Response = $OldRes;
         }
         if ($OldRouter !== null) {
            $WPI->Router = $OldRouter;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMws !== null) {
            SAPI::$Middlewares = $OldMws;
         }
         fclose($pair[0]);
         fclose($pair[1]);
      }
   })
);
