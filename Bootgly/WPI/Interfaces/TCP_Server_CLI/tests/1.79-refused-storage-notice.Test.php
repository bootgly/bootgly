<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;


use function array_map;
use function assert;
use function chmod;
use function class_exists;
use function count;
use function implode;
use function is_dir;
use function mkdir;
use function posix_getuid;
use function str_contains;
use ReflectionProperty;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Context;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Logs\Handlers\Memory as MemoryHandler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs as TCPConfigs;


if (! class_exists(TCPServerCLIRefusalProbe::class, false)) {
   class TCPServerCLIRefusalProbe extends TCPServer
   {
      public function store (bool $starting = false): void
      {
         parent::store($starting);
      }
   }
}


/**
 * A Daemon whose project storage is refused has no log file to say it in: the
 * launch says it, with the command that corrects it, instead of promising the
 * files it will never write.
 */
return new Test(
   description: 'A Daemon launch over a storage others may write to says so, and which chmod to run',
   test: function () {
      $base = Temporaries::reserve('tcp-refused-storage');
      $Previous = Logger::$Sinks;
      $display = Display::$segments;
      $project = Context::$project;
      $root = Context::$root;
      // ! What a launch says first, read from a sink that needs no file —
      //   `$yielding`: pushed beside the fallback, which then gives way to it,
      //   as the Web App does
      $launch = static function (int $port, bool $yielding = false): array {
         Logger::$Sinks = null;
         MemoryHandler::release();
         $Probe = new TCPServerCLIRefusalProbe(Modes::Daemon);
         $Probe->configure(new TCPConfigs(host: '127.0.0.1', port: $port, workers: 1));
         $Fallback = Logger::$Sinks;
         $sinks = count($Fallback->Handlers ?? []);
         $Memory = new MemoryHandler;
         if ($yielding) {
            $Fallback?->push($Memory);
         }
         else {
            $Handlers = new Handlers;
            $Handlers->push($Memory);
            // ! Kept beside the fallback's place, so nothing yields
            Logger::$Sinks = $Handlers;
            $Reflection = new ReflectionProperty(TCPServer::class, 'Fallback');
            $Reflection->setValue($Probe, null);
         }
         $Probe->store(starting: true);

         return [$sinks, array_map(
            static fn (Record $Record): string => $Record->message,
            $Memory->Records
         )];
      };

      try {
         Display::show(Display::NONE);
         mkdir("{$base}/App", 0755);
         Context::bind('App', "{$base}/App/storage/");

         chmod("{$base}/App", 0775);
         [$sinks, $messages] = $launch(65021);
         $said = implode("\n", $messages);
         yield assert(
            assertion: $sinks === 1 && count($messages) === 1
               && str_contains($said, "{$base}/App/storage/ is refused")
               && str_contains($said, "`chmod g-w {$base}/App`")
               && str_contains($said, 'will persist') === false
               && is_dir("{$base}/App/storage") === false,
            description: "the refusal and its remedy take the place of the notice: {$said}"
         );

         [$sinks, $messages] = $launch(65023, yielding: true);
         $said = implode("\n", $messages);
         yield assert(
            assertion: $sinks === 1 && count($messages) === 1
               && str_contains($said, "{$base}/App/storage/ is refused")
               && str_contains($said, "`chmod g-w {$base}/App`"),
            description: "a sink registered after configure() does not silence it: {$said}"
         );

         // @ The log files of a storage that worked before are still written
         mkdir("{$base}/App/storage/logs", 0755, true);
         [$sinks, $messages] = $launch(65024);
         $said = implode("\n", $messages);
         $kept = posix_getuid() !== 0;
         yield assert(
            assertion: $sinks === 1 && count($messages) === 1
               && str_contains($said, "will persist to {$base}/App/storage/logs/{channel}.log") === $kept
               && str_contains($said, 'no session or upload is kept there') === $kept
               && str_contains($said, "`chmod g-w {$base}/App`"),
            description: "logs that are kept are not said to be lost: {$said}"
         );
         remove_recursively("{$base}/App/storage");

         chmod("{$base}/App", 0755);
         [$sinks, $messages] = $launch(65022);
         $said = implode("\n", $messages);
         yield assert(
            assertion: $sinks === 1 && count($messages) === 1
               && str_contains($said, "will persist to {$base}/App/storage/logs/{channel}.log")
               && str_contains($said, 'is refused') === false,
            description: "a sound storage keeps the notice: {$said}"
         );
      }
      finally {
         Logger::$Sinks = $Previous;
         MemoryHandler::release();
         Display::show($display);
         Context::bind($project, $root);
         remove_recursively($base);
      }
   }
);
