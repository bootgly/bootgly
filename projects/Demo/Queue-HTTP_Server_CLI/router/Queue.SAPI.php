<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Demo\Queue_HTTP_Server_CLI\router;


use const GET;
use Generator;
use RuntimeException;

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Queues;
use Demo\Queue_HTTP_Server_CLI\SendEmail;


return static function
(Request $Request, Response $Response, Router $Router): Generator
{
   // ? Home — quick help
   yield $Router->route('/', function (Request $Request, Response $Response) {
      return $Response->JSON->send([
         'demo' => 'Queue + HTTP_Server_CLI',
         'try'  => 'GET /email/:to  → enqueues a SendEmail job, responds instantly',
         'then' => 'run `bootgly project Demo/Queue-HTTP_Server_CLI queue run emails`, then watch projects/Demo/Queue-HTTP_Server_CLI/storage/queue-demo.log',
      ]);
   }, GET);

   // @ Enqueue a background job and respond immediately — the slow work never
   //   touches the request: the worker process runs SendEmail later.
   yield $Router->route('/email/:to', function (Request $Request, Response $Response) {
      try {
         $Job = Queues::dispatch(SendEmail::class, [
            'to'      => $this->Params->to,
            'subject' => 'Welcome!',
         ], 'emails');
      }
      catch (RuntimeException) {
         return $Response->code(503)->JSON->send([
            'queued' => false,
            'queue'  => 'emails',
            'error'  => 'Queue unavailable',
         ]);
      }

      return $Response->JSON->send([
         'queued' => true,
         'queue'  => 'emails',
         'job'    => $Job->id,
      ]);
   }, GET);

   // ? Inspect the queue depth (ready jobs not yet processed)
   yield $Router->route('/queue', function (Request $Request, Response $Response) {
      $ready = Queues::$Messenger->Queues->fetch('emails')->count();

      return $Response->JSON->send(['queue' => 'emails', 'ready' => $ready]);
   }, GET);
};
