<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI;


use function array_map;
use function assert;
use function chmod;
use function class_exists;
use function count;
use function implode;
use function is_dir;
use function mkdir;
use function posix_geteuid;
use function str_contains;
use function symlink;
use stdClass;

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
use Bootgly\WPI\Endpoints\Demotable;


if (! class_exists(DemotableForegroundProbe::class, false)) {
   class DemotableForegroundProbe
   {
      use Demotable;

      // * Config
      public Modes $Mode;
      public null|string $user = null;
      public null|string $group = null;
      public Logger $Logger;
      public stdClass $Process;

      public function __construct (Modes $Mode, null|string $user = null)
      {
         $this->Mode = $Mode;
         $this->user = $user;
         $this->Logger = new Logger(channel: 'probe', global: true);
         $this->Process = (object) ['level' => 'master'];
      }

      public function record (bool $starting = false): void
      {
         $this->store($starting);
      }

      public function finish (): void
      {
         $this->settle();
      }

      /**
       * @return array{0:null|string,1:null|array{dev:int,ino:int,uid:int}}
       */
      public function verify (string $base, int $UID): array
      {
         return $this->confirm($base, $UID);
      }
   }
}


return new Test(
   description: 'Demotable: Foreground launch warns on refused storage (store and post-demotion settle) and confirm() preserves loose ancestors',
   test: function () {
      $base = Temporaries::reserve('demotable-foreground-refusal');
      $Previous = Logger::$Sinks;
      $PreviousTap = Logger::$Tap;
      $display = Display::$segments;
      $project = Context::$project;
      $root = Context::$root;

      $capture = static function (callable $action): array {
         Logger::$Sinks = null;
         MemoryHandler::release();
         $Memory = new MemoryHandler;
         $action($Memory);

         return array_map(
            static fn (Record $Record): string => $Record->message,
            $Memory->Records
         );
      };

      try {
         Display::show(Display::NONE);
         mkdir("{$base}/App", 0755);
         Context::bind('App', "{$base}/App/storage/");

         // # 1. Foreground + refused storage (0775) + two-step configure() then start() emits notice once
         chmod("{$base}/App", 0775);
         $messages = $capture(static function (MemoryHandler $Memory): void {
            $Probe = new DemotableForegroundProbe(Modes::Foreground);
            // ! Simulate configure() with Logger::$Sinks === null
            $Probe->record(starting: false);
            // ! Attach Memory sink after configure() to observe what start() logs
            $Handlers = new Handlers;
            $Handlers->push($Memory);
            Logger::$Sinks = $Handlers;
            $Probe->record(starting: true);
            // ! Second start() call must not repeat the notice
            $Probe->record(starting: true);
         });
         $said = implode("\n", $messages);
         yield assert(
            assertion: count($messages) === 1
               && str_contains($said, "{$base}/App/storage/ is refused")
               && str_contains($said, 'no session or upload is kept there')
               && str_contains($said, "`chmod g-w {$base}/App`")
               && is_dir("{$base}/App/storage") === false,
            description: "Foreground two-step store() logs the refusal notice once without creating storage: {$said}"
         );

         // # 2. Foreground + refused storage + direct store(starting: true) emits notice immediately via Tap
         //      and settle() does not double-log afterwards
         $tapRecords = [];
         $Tap = new MemoryHandler;
         Logger::$Tap = $Tap;
         $direct = $capture(static function (MemoryHandler $Memory): void {
            $Probe = new DemotableForegroundProbe(Modes::Foreground);
            $Probe->record(starting: true);
            // ! Ensure settle() does not double-log after store() already recorded $this->issue
            $Handlers = new Handlers;
            $Handlers->push($Memory);
            Logger::$Sinks = $Handlers;
            $Probe->finish();
         });
         Logger::$Tap = $PreviousTap;
         $tapRecords = array_map(
            static fn (Record $Record): string => $Record->message,
            $Tap->Records
         );
         $tapText = implode("\n", $tapRecords);
         yield assert(
            assertion: count($tapRecords) === 1
               && str_contains($tapText, "{$base}/App/storage/ is refused")
               && str_contains($tapText, "`chmod g-w {$base}/App`")
               && count($direct) === 0,
            description: "Direct store(starting: true) emits refusal notice immediately and settle() emits no duplicate: tap={$tapText} settle=" . implode("\n", $direct)
         );

         // # 3. Post-demotion settle() with $Sinks === null and $issue === null emits once for master (idempotent)
         $settled = $capture(static function (MemoryHandler $Memory): void {
            $Probe = new DemotableForegroundProbe(Modes::Foreground, user: 'nobody');
            $Handlers = new Handlers;
            $Handlers->push($Memory);
            Logger::$Sinks = $Handlers;
            $Probe->finish();
            // ! Calling settle() a second time must be a no-op
            $Probe->finish();
         });
         $settledText = implode("\n", $settled);
         yield assert(
            assertion: count($settled) === 1
               && str_contains($settledText, "{$base}/App/storage/ is refused")
               && str_contains($settledText, "`chmod g-w {$base}/App`"),
            description: "Post-demotion Foreground settle() emits refusal notice once for master: {$settledText}"
         );

         // # 4. Worker process never emits the Foreground settle() notice
         $workerSettled = $capture(static function (MemoryHandler $Memory): void {
            $Probe = new DemotableForegroundProbe(Modes::Foreground, user: 'nobody');
            $Probe->Process->level = 'worker';
            $Handlers = new Handlers;
            $Handlers->push($Memory);
            Logger::$Sinks = $Handlers;
            $Probe->finish();
         });
         yield assert(
            assertion: count($workerSettled) === 0,
            description: 'Worker settle() stays silent on Foreground storage refusal: ' . implode("\n", $workerSettled)
         );

         // # 5. Control: sound 0755 storage emits no refusal notice in Foreground mode and does not create storage/
         chmod("{$base}/App", 0755);
         $sound = $capture(static function (MemoryHandler $Memory): void {
            $Probe = new DemotableForegroundProbe(Modes::Foreground);
            $Probe->record(starting: false);
            $Handlers = new Handlers;
            $Handlers->push($Memory);
            Logger::$Sinks = $Handlers;
            $Probe->record(starting: true);
         });
         yield assert(
            assertion: count($sound) === 0 && is_dir("{$base}/App/storage") === false,
            description: 'Sound storage emits no Foreground refusal notice and create:false does not create storage/: ' . implode("\n", $sound)
         );

         // # 6. Demotable::confirm() preserves loose folders collected before a symlink ancestor
         $real = "{$base}/real";
         $link = "{$base}/link";
         mkdir("{$real}/App/storage", 0755, true);
         symlink($real, $link);
         chmod("{$real}/App", 0775);
         $Probe = new DemotableForegroundProbe(Modes::Foreground, user: 'nobody');
         [$cause] = $Probe->verify("{$link}/App/storage/", posix_geteuid());
         yield assert(
            assertion: $cause !== null
               && str_contains($cause, "{$link}/App")
               && str_contains($cause, "{$link} is a symbolic link"),
            description: 'Demotable::confirm() preserves loose ancestors discovered before a symlink: ' . (string) $cause
         );

         // # 7. BOOT-13 / Item 33: Demotable::confirm() preserves loose folders when encountering a foreign owner
         $foreign = "{$base}/foreign";
         mkdir("{$foreign}/projects/App/storage", 0755, true);
         chmod("{$foreign}/projects/App", 0775);
         chmod("{$foreign}/projects", 0775);
         // ! Pass a non-matching runtime UID (65533) so existing dirs owned by current EUID are foreign-owned
         [$foreignCause] = $Probe->verify("{$foreign}/projects/App/storage/", 65533);
         yield assert(
            assertion: $foreignCause !== null
               && str_contains($foreignCause, 'is owned by uid')
               && str_contains($foreignCause, "`chmod g-w {$foreign}/projects/App`")
               && str_contains($foreignCause, "`chmod g-w {$foreign}/projects`"),
            description: 'Demotable::confirm() reports foreign ownership AND every loose 0775 ancestor together: ' . (string) $foreignCause
         );
      }
      finally {
         Logger::$Sinks = $Previous;
         Logger::$Tap = $PreviousTap;
         MemoryHandler::release();
         Display::show($display);
         Context::bind($project, $root);
         @chmod("{$base}/App", 0755);
         @chmod("{$base}/real/App", 0755);
         @chmod("{$base}/foreign/projects/App", 0755);
         @chmod("{$base}/foreign/projects", 0755);
         remove_recursively($base);
      }
   }
);
