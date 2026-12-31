<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI;


use const BOOTGLY_ROOT_DIR;
use const BOOTGLY_VERSION;
use const PHP_EOL;
use const PHP_VERSION;
use function array_merge;
use function array_values;
use function count;
use function is_array;
use function preg_replace;
use function spl_object_id;
use function str_replace;
use Closure;
use Error;

use const Bootgly\ABI\BOOTSTRAP_FILENAME;
use const Bootgly\CLI;
use Bootgly\CLI\Command;
use Bootgly\CLI\Commands\Arguments;
use Bootgly\CLI\Commands\Middlewares;


class Commands
{
   // * Config
   /** The command-line argument parser. */
   public Arguments $Arguments;
   /** The command middleware pipeline. */
   public Middlewares $Middlewares;

   // * Data
   protected null|string $banner;
   // # Command
   /** @var array<string,array<Command>> */
   protected array $commands;
   /** @var array<int,object> Exact registry scope, keyed by command object ID. */
   protected array $Sources;
   // # Commands/Arguments
   protected null|Closure $Helper;
   // ...

   // * Metadata
   // # Command
   protected string $script;
   /**
    * Raw argument vector of the active `route()` invocation.
    *
    * @var array<int,string>
    */
   public private(set) array $argv;
   // ...


   public function __construct (
      Arguments $Arguments = new Arguments,
      Middlewares $Middlewares = new Middlewares
   )
   {
      // * Config
      $this->Arguments = $Arguments;
      $this->Middlewares = $Middlewares;

      // * Data
      $this->banner = null;
      // # Command
      $this->commands = [];
      $this->Sources = [];

      // * Metadata
      $this->argv = [];
      // ...
   }

   /**
    * Load commands from a location
    *
    * @param string $location
    * @param object|null $Context
    * @param object|null $Script
    *
    * @return bool
    */
   public function autoload (
      string $location,
      null|object $Context = null,
      null|object $Script = null
   ): bool
   {
      // !?
      // Keep command bootstrap path normalization local so the Path SUT
      // remains autoloadable under Native coverage.
      $file = str_replace('\\', '/', BOOTGLY_ROOT_DIR . $location . '/commands/' . BOOTSTRAP_FILENAME);
      $file = preg_replace('#(?<!:)/{2,}#', '/', $file) ?? $file;
      $commands = require $file;
      if (
         $commands === false
         || !is_array($commands)
         || count($commands) === 0
      ) {
         return false;
      }

      // @
      foreach ($commands as $namespace => $command) {
         // # Pre command load
         // TODO

         // # Post command load
         // !
         $Command = require $command;
         // ?
         if ($Command instanceof Command === false) {
            throw new Error("Command must be an instance of Command.");
         }

         $Command($Context);

         $this->register($Command, $Script);
      }

      return true;
   }
   /**
    * Register a command
    * 
    * @param Command $Command
    * @param null|object $Script
    *
    * @return bool
    */
   public function register (
      Command $Command,
      null|object $Script = null,
      null|object $Context = null
   ): bool
   {
      if ($Script === null) {
         $Script = $this;
      }

      if ($Context !== null) {
         $Command($Context);
      }

      $this->commands[$Script::class][] = $Command;
      $this->Sources[spl_object_id($Command)] = $Script;

      return true;
   }

   /**
    * List commands from a namespace or all commands
    *
    * @param null|object $From
    *
    * @return array<Command>|array<string,array<Command>>
    */
   public function list (null|object $From = null): array
   {
      // ?!
      if ($From === null) {
         return $this->commands;
      }

      $commands = [];

      foreach ($this->commands as $namespace => $Commands) {
         if ($namespace !== $From::class) {
            continue;  
         }

         foreach ($Commands as $Command) {
            $commands[] = $Command;
         }
      }

      return $commands;
   }
   /**
    * Find a command by its name (with namespace if provided) and return it if found
    *
    * @param null|string $command
    * @param object|null $From
    *
    * @return Command|null
    */
   public function find (
      null|string $command,
      null|object $From = null,
      null|string $input = null
   ): Command|null
   {
      if ($command === null || $command === '') {
         return null;
      }

      // ! `From: null` searches every registered namespace — list(null)
      //   returns the namespace-keyed map (the HelpCommand contract), so
      //   flatten the groups before matching
      $commands = $From === null
         ? array_merge(...array_values($this->commands))
         : $this->list($From);

      // ! Prefer the exact registry scope before the historical class-level
      //   fallback. Long-lived processes may construct multiple servers of
      //   the same class; their commands carry instance-bound contexts.
      if ($From !== null) {
         /** @var Command $Command */
         foreach ($commands as $Command) {
            if (
               $Command->name === $command
               && ($this->Sources[spl_object_id($Command)] ?? null) === $From
            ) {
               $Command->input = $input;

               return $Command;
            }
         }
      }

      /** @var Command $Command */
      foreach ($commands as $Command) {
         if ($Command->name === $command) {
            $Command->input = $input;

            return $Command;
         }
      }

      return null;
   }

   /**
    * Route a command by its signature to the corresponding command.
    * 
    * The command signature is an array containing the script name, the command name
    * and the command arguments (used to programmaticaly command route).
    * 
    * If no command is provided, the command signature is taken from native PHP CLI arguments.
    * If no command is found, the help message is shown.
    *
    * @param array<string>|null $route
    * @param object|null $From
    *
    * @return bool
    */
   public function route (null|array $route = null, null|object $From = null): bool
   {
      // !
      // # Signature
      /** @var array<int,string> $argv */
      $argv = (array) ($_SERVER['argv'] ?? []);
      $input = array_values($route ?? $argv);
      $previous = $this->argv;
      $this->argv = $input;

      try {
         [
            $this->script,
            $command,
            $arguments,
            $options
         ] = $this->Arguments->parse($input);

         // ?: The version is the one flag every CLI answers — before any
         //    routing, so a script can read it without parsing the help
         if ($command === '' && (isSet($options['version']) || isSet($options['V']))) {
            CLI->Terminal->Output->write('Bootgly v' . BOOTGLY_VERSION . ' | PHP v' . PHP_VERSION . PHP_EOL);

            return true;
         }

         // @ Get the command | help command
         $Command = $this->find(
            $command,
            $command === 'help'
               ? $this
               : $From
         );

         // ? Unknown command — show help, but the route itself FAILED: the
         //   exit code must reflect the miss (tooling that shells out to the
         //   binary relies on a non-zero status, not on parsing the output)
         $unknown = $Command === null && $command !== '';

         $Command ??= $this->find(
            command: 'help',
            From: $this,
            input: $unknown
               ? "Unknown command: @#Yellow:$command@;"
               : null
         );

         /** @var Command $Command */
         $Command->script = $this->script;

         // @ Prerun the command
         // Parse verbosity options
         if ($options['v'] ?? false) {
            $verbosity = (int) $options['v'];
            if ($verbosity > 3) {
               $verbosity = 3;
            }
            unset($options['v']);

            $Command->verbosity = $verbosity;
         }

         // @ Run the command
         $routed = $this->Middlewares->process(
            $Command,
            $arguments,
            $options,
            handler: function (Command $Command, array $arguments, array $options): bool {
               // ? Global --help/-h → render the command's own help, never run it
               if (isset($options['help']) || isset($options['h'])) {
                  return $Command->help($arguments);
               }

               return $Command->run($arguments, $options);
            }
         );

         // ?: An unknown command never routes successfully — even though the
         //   help fallback rendered fine
         return $unknown ? false : $routed;
      }
      finally {
         $this->argv = $previous;
      }
   }
}
