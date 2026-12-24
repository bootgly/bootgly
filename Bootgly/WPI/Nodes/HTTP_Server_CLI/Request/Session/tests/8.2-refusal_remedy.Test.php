<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Context;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File;


return new Test(
   description: 'A session refused because others may write to a folder above it says which chmod to run',
   test: function () {
      $base = Temporaries::reserve('session-refusal-remedy');
      $project = Context::$project;
      $root = Context::$root;
      // ! The message a handler refuses with ('' when it accepts)
      $refuse = static function (Closure $Open): string {
         try {
            $Open();
         }
         catch (RuntimeException $Exception) {
            return $Exception->getMessage();
         }

         return '';
      };
      $App = "{$base}/App";
      $sessions = "{$App}/storage/sessions";
      $remedy = "`chmod g-w {$App}`";

      try {
         mkdir($App, 0755);
         chmod($App, 0775);
         Context::bind('App', "{$App}/storage/");

         // @ A first session, on a project folder the group can write to
         $created = $refuse(static fn () => new Cache);
         $saved = $refuse(static fn () => new File(['save_path' => $sessions]));
         yield assert(
            assertion: str_contains($created, $remedy) && str_contains($saved, $remedy)
               && is_dir("{$App}/storage") === false,
            description: "the first session creates nothing and names the command — Cache: {$created} — File: {$saved}"
         );

         // @ Sessions that worked before the folder was refused
         chmod($App, 0755);
         new Cache;
         new File(['save_path' => "{$App}/storage/files"]);
         chmod($App, 0775);
         $imported = $refuse(static fn () => new Cache);
         $reopened = $refuse(static fn () => new File(['save_path' => "{$App}/storage/files"]));
         yield assert(
            assertion: str_contains($imported, $remedy) && str_contains($reopened, $remedy),
            description: "a store that already exists names it too — Cache: {$imported} — File: {$reopened}"
         );

         // @ With a secret of its own there is no key to refuse: the store does
         $stored = $refuse(static fn () => new Cache(['secret' => bin2hex(random_bytes(32))]));
         yield assert(
            assertion: str_starts_with($stored, 'Session Cache store directory ') && str_contains($stored, $remedy),
            description: "the store names it when no key does — Cache: {$stored}"
         );

         // @ Several folders: one refusal names them all
         chmod("{$App}/storage", 0775);
         $reopened = $refuse(static fn () => new File(['save_path' => "{$App}/storage/files"]));
         yield assert(
            assertion: str_contains($reopened, $remedy) && str_contains($reopened, "`chmod g-w {$App}/storage`")
               && str_contains($reopened, "chmod +t {$App}/storage") === false,
            description: "every folder to correct is named at once — File: {$reopened}"
         );
      }
      finally {
         Context::bind($project, $root);
         remove_recursively($base);
      }
   }
);
