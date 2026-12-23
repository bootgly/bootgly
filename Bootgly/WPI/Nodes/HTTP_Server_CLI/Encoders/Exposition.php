<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders;


use function is_string;
use function str_contains;
use function strlen;
use function strncmp;

use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Data\Snapshot;
use Bootgly\ACI\Observability\Exporters\Prometheus;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Census;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * Built-in metrics responder (Prometheus text exposition).
 *
 * Dispatched by the encoders BEFORE the middleware pipeline when the request
 * path is `Server::$metrics` (its query and trailing slashes ignored, as the
 * router ignores them): no middleware or route ever sees a request to it. The
 * access policy (`Server::$Access`) decides on the socket peer and the Bearer
 * token; a refused scrape — or any method but `GET`/`HEAD` — is answered `404`
 * with an empty body. An allowed one gets every worker's metrics merged
 * (`Server::$Census`), never cached: Prometheus text, or the JSON exporter's
 * document when the request's `Accept` names `application/json` (a non-finite
 * sample, which JSON cannot hold, written as the token the text prints:
 * `Census::encode()`) — or `503` with an empty body when the answering worker
 * could not write its own snapshot (a frozen view of it would pass for a live
 * one).
 */
abstract class Exposition
{
   /**
    * The request headers a forwarding proxy adds: a request carrying one came
    * through a proxy, whose own address is the socket peer.
    */
   public const array FORWARDING = [
      'forwarded',
      'via',
      'x-forwarded-for',
      'x-forwarded-host',
      'x-forwarded-proto',
      'x-real-ip',
      'x-client-ip',
      'x-cluster-client-ip',
      'cf-connecting-ip',
      'true-client-ip',
      'fastly-client-ip',
      'x-envoy-external-address',
   ];


   /**
    * Check whether a request-target is the metrics endpoint: the configured
    * path, with any trailing slashes and any query (`/metrics/`,
    * `/metrics?x=1`) — what the router would route to that path.
    *
    * @param string $URI The raw request-target (`Request->URI`).
    */
   public static function match (string $URI): bool
   {
      $path = Server::$metrics;
      // ?:
      if ($path === null) {
         return false;
      }

      // ? Not even its prefix: the common case, one compare
      $length = strlen($path);
      if (strncmp($URI, $path, $length) !== 0) {
         return false;
      }

      // @ What follows the path: nothing, slashes, then a query
      $end = strlen($URI);
      $at = $length;
      while ($at < $end && $URI[$at] === '/') {
         $at++;
      }

      // :
      return $at === $end || $URI[$at] === '?';
   }

   /**
    * Respond one scrape: `404` when the policy refuses it, `503` with an
    * empty body when this worker's own snapshot could not be written (its
    * log names why), the merged Prometheus text otherwise.
    */
   public static function respond (Request $Request, Response $Response): Response
   {
      // ? Only `GET`/`HEAD` scrape: anything else finds nothing here
      $method = $Request->method;
      if ($method !== 'GET' && $method !== 'HEAD') {
         // :
         return $Response->code(404)->send('');
      }

      // ! Came through a proxy — its own address is the socket peer
      $fields = $Request->headers;
      $forwarded = false;
      foreach (self::FORWARDING as $field) {
         if (isSet($fields[$field])) {
            $forwarded = true;
            break;
         }
      }

      // ?: Refused — answered like a path nothing serves
      $Access = Server::$Access;
      $Census = Server::$Census;
      $Observability = Observability::$Instance;
      // ! A hook read passed straight to a call crashes PHP 8.5's tracing JIT
      $token = $Request->token;
      if (
         $Access === null
         || $Census === null
         || $Observability === null
         || $Access->authorize($Request->peer, $token, $forwarded) === false
      ) {
         // :
         return $Response->code(404)->send('');
      }

      // @ This worker live, published first — a later scrape answered by
      //   another worker reads at least what this one exposes — then merged
      //   with every other worker's snapshot
      $Live = $Observability->gather();
      $written = $Census->write($Live);
      // ?: Not written (the directory gone or read-only, a full disk): no
      //   frozen view of this worker — its log names why
      if ($written === false && $Census->failure !== null) {
         $Response->Header->set('Cache-Control', 'no-store');

         // :
         return $Response->code(503)->send('');
      }
      // ! Refused for its size: the last written one is exposed
      $Exposed = $written ? $Live : ($Census->Published ?? new Snapshot);
      $Snapshot = $Census->merge($Exposed);

      // @ Never cached
      $Response->Header->set('Cache-Control', 'no-store');

      // ?: JSON on an explicit `Accept` — the JSON exporter's document, a
      //   non-finite sample as its token, as the worker files hold it
      $accept = $Request->headers['accept'] ?? '';
      if (is_string($accept) && str_contains($accept, 'application/json')) {
         $Response->Header->type = 'application/json';

         return $Response->send(Census::encode($Snapshot));
      }

      // : Prometheus text exposition
      $Response->Header->type = 'text/plain; version=0.0.4';

      return $Response->send(new Prometheus()->export($Snapshot));
   }
}
