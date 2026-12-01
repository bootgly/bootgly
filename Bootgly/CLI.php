<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly;


use const BOOTGLY_ROOT_DIR;
use const BOOTGLY_SAPI;
use const BOOTGLY_WORKING_DIR;
use function get_included_files;
use function is_array;
use function str_starts_with;
use Exception;

use const Bootgly\ABI\BOOTSTRAP_FILENAME;
use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\API\Projects;
use Bootgly\CLI\Command;
use Bootgly\CLI\Commands;
use Bootgly\CLI\Scripts;
use Bootgly\CLI\Terminal;
use Bootgly\commands\HelpCommand;
use Bootgly\commands\VersionFooterMiddleware;


class CLI extends Projects // Command Line Interface
{
   // * Config
   public static bool $interactive = false;

   // * Data
   // ...

   // * Metadata
   // ...

   public readonly Commands $Commands;
   public readonly Scripts $Scripts;
   public readonly Terminal $Terminal;


   /**
    * Boot the CLI for the running script, by its `Scripts::validate()` status.
    *
    * A launcher (`1`) registers and routes the commands; a registered script
    * (`0`) or no script at all (`-2`) boots nothing CLI-specific. An unregistered
    * script (`-1`) throws, unless no launcher moved the working directory and the
    * script lies outside the framework root — a Composer consumer, booted like a
    * registered script. An unregistered custom launcher outside the root is then a
    * silent no-op: it must define `BOOTGLY_WORKING_BASE` to route commands.
    *
    * @throws Exception An unregistered script inside the root or under a launcher.
    */
   public function autoboot (): void
   {
      // ?
      if (BOOTGLY_SAPI !== 'cli')
         return;

      // @
      // Debugging Vars
      Vars::$debug = true;
      Vars::$exit = false;

      // @ Instance variables
      $Commands = $this->Commands = new Commands;
      $Scripts = $this->Scripts  = new Scripts;
      $this->Terminal = new Terminal;

      // @ Validate scripts
      $status = $Scripts->validate();

      // ---

      // @ Boot CLI
      switch ($status) {
         case -2:
            break;
         case -1:
            // ? Library consumer: Composer's `files` autoload booted Bootgly for a script
            //   outside the framework root, and no launcher moved the working directory —
            //   boot nothing CLI-specific and route no command (as status `0`).
            //   `get_included_files()[0]` is the entry script as PHP resolved it (absolute,
            //   symlink-free, whatever `PWD`, `chdir()` or a relative `SCRIPT_FILENAME` say);
            //   `BOOTGLY_ROOT_DIR` comes from `__DIR__`, resolved the same way, and ends with
            //   a separator. `BOOTGLY_WORKING_DIR === BOOTGLY_ROOT_DIR` holds for the core
            //   launcher too: the resolved path is what keeps it (and every in-root
            //   script) loud. An unregistered launcher wrapper outside the root that
            //   defines no working directory is a silent no-op.
            $entry = get_included_files()[0] ?? '';
            if (
               BOOTGLY_WORKING_DIR === BOOTGLY_ROOT_DIR
               && $entry !== ''
               && str_starts_with($entry, BOOTGLY_ROOT_DIR) === false
            ) {
               break;
            }

            // TODO custom bootgly exception
            throw new Exception(<<<MESSAGE
               Invalid script: script `{$Scripts->filename}` not registered in bootstrap file!
               Please, register it in `scripts/autoboot.php`.
               MESSAGE
            );
         case 0: // @ Running external script
            break;
         default: // @ Boot CLI
            // @ Register Help command
            $Commands->register(Command: new HelpCommand, Script: $Commands);

            // @ Register framework commands
            /** @var array<Command> $commands */
            $commands = require(__DIR__ . '/commands/' . BOOTSTRAP_FILENAME);
            foreach ($commands as $Command) {
               $Commands->register($Command, Script: $this);
            }

            // @ Register framework command middlewares
            $Commands->Middlewares->pipe(new VersionFooterMiddleware);

            // @ Register consumer commands
            if (BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR) {
               $consumer_commands = @include(Projects::CONSUMER_DIR . 'Bootgly/commands/' . BOOTSTRAP_FILENAME);
               if (is_array($consumer_commands)) {
                  /** @var array<Command> $consumer_commands */
                  foreach ($consumer_commands as $Command) {
                     $Commands->register($Command, Script: $this);
                  }
               }
            }

            // @ Route commands
            if ($Commands->route(From: $this) === false) {
               exit(1);
            }
      }
   }
}
