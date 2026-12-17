<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Environment\Configs;


use function in_array;
use function is_scalar;
use InvalidArgumentException;

use Bootgly\ADI\Databases\SQL\Config as ADIConfig;
use Bootgly\API\Environment\Configs\Config;


/**
 * Converts the native `database` config scope into an ADI database config.
 *
 * This adapter lives in API so ADI remains independent from the higher
 * `Environment\Configs` feature while WPI/project code can use the canonical
 * Bootgly configuration loader. Callers may pass an already-merged scope or
 * call `merge()` before `configure()` when they hold a base scope separately.
 */
class DatabaseConfig
{
   // * Config
   public Config $Config;

   // * Data
   // ...

   // * Metadata
   // ...


   public function __construct (Config $Config)
   {
      // ?
      if ($Config->scope !== 'database') {
         throw new InvalidArgumentException('Database config adapter expects the database scope.');
      }

      // * Config
      $this->Config = $Config;
   }

   /**
    * Merge a base database config scope under the current scope.
    */
   public function merge (Config $Base): self
   {
      if ($Base->scope !== 'database') {
         throw new InvalidArgumentException('Database config adapter can merge only database scopes.');
      }

      $this->Config->merge($Base);

      return $this;
   }

   /**
    * Build the ADI-native database configuration value.
    *
    * @throws InvalidArgumentException when the selected driver has no declared
    *   canonical connection subtree or contains an invalid value.
    */
   public function configure (): ADIConfig
   {
      $driver = $this->normalize($this->resolve($this->Config, 'Default') ?? ADIConfig::DEFAULT_DRIVER);
      $Connection = $this->select($driver);
      $Secure = $Connection->Secure;
      $Pool = $Connection->Pool;
      $config = [
         'driver' => $this->normalize($this->resolve($Connection, 'Driver') ?? $driver),
      ];

      foreach ([
         'host' => 'Host',
         'port' => 'Port',
         'database' => 'Database',
         'username' => 'Username',
         'password' => 'Password',
         'timeout' => 'Timeout',
         'statements' => 'Statements',
         'datetime' => 'DateTime',
      ] as $key => $name) {
         $value = $this->resolve($Connection, $name);

         if ($value !== null) {
            $config[$key] = $value;
         }
      }

      $secure = [];
      $mode = $this->resolve($Secure, 'Mode');

      if ($mode !== null) {
         $secure['mode'] = $this->validate($mode);
      }

      foreach ([
         'verify' => 'Verify',
         'peer' => 'Peer',
         'cafile' => 'CAFile',
         'key' => 'Key',
      ] as $key => $name) {
         $value = $this->resolve($Secure, $name);

         if ($value !== null) {
            $secure[$key] = $value;
         }
      }

      if ($secure !== []) {
         $config['secure'] = $secure;
      }

      $pool = [];

      foreach ([
         'min' => 'Min',
         'max' => 'Max',
      ] as $key => $name) {
         $value = $this->resolve($Pool, $name);

         if ($value !== null) {
            $pool[$key] = $value;
         }
      }

      if ($pool !== []) {
         $config['pool'] = $pool;
      }

      $Routing = $Connection->Routing;
      $sticky = $this->resolve($Routing, 'Sticky');

      if ($sticky !== null) {
         $config['routing'] = [
            'sticky' => $sticky,
         ];
      }

      $parameters = $this->gather($Connection->Parameters);

      if ($parameters !== []) {
         $config['parameters'] = $parameters;
      }

      $replicas = $this->extract($Connection->Replicas);

      if ($replicas !== []) {
         $config['replicas'] = $replicas;
      }

      return new ADIConfig($config);
   }

   /**
    * Extract read replica connection configs from a connection subtree.
    *
    * @return array<int,array<string,mixed>>
    */
   private function extract (Config $Replicas): array
   {
      $replicas = [];

      foreach ($Replicas->walk() as $Replica) {
         $host = $this->resolve($Replica, 'Host');

         if (is_scalar($host) === false || (string) $host === '') {
            continue;
         }

         $config = [
            'host' => $host,
         ];

         foreach ([
            'driver' => 'Driver',
            'port' => 'Port',
            'database' => 'Database',
            'username' => 'Username',
            'password' => 'Password',
            'timeout' => 'Timeout',
            'statements' => 'Statements',
         ] as $key => $name) {
            $value = $this->resolve($Replica, $name);

            if ($value !== null) {
               $config[$key] = $value;
            }
         }

         $Secure = $Replica->Secure;
         $secure = [];
         $mode = $this->resolve($Secure, 'Mode');

         if ($mode !== null) {
            $secure['mode'] = $this->validate($mode);
         }

         foreach ([
            'verify' => 'Verify',
            'peer' => 'Peer',
            'cafile' => 'CAFile',
            'key' => 'Key',
         ] as $key => $name) {
            $value = $this->resolve($Secure, $name);

            if ($value !== null) {
               $secure[$key] = $value;
            }
         }

         if ($secure !== []) {
            $config['secure'] = $secure;
         }

         $Pool = $Replica->Pool;
         $pool = [];

         foreach ([
            'min' => 'Min',
            'max' => 'Max',
         ] as $key => $name) {
            $value = $this->resolve($Pool, $name);

            if ($value !== null) {
               $pool[$key] = $value;
            }
         }

         if ($pool !== []) {
            $config['pool'] = $pool;
         }

         $parameters = $this->gather($Replica->Parameters);

         if ($parameters !== []) {
            $config['parameters'] = $parameters;
         }

         $replicas[] = $config;
      }

      return $replicas;
   }

   /**
    * Gather the session parameters of one `Parameters` subtree: each child
    * node is one parameter, its name the node name and its value the bound
    * one; an unbound child is left out. The ADI config validates the map.
    *
    * @throws InvalidArgumentException when `Parameters` itself holds a value
    *   instead of one child node per parameter, or a parameter node holds
    *   child nodes of its own.
    *
    * @return array<string,mixed>
    */
   private function gather (Config $Parameters): array
   {
      // ? A value bound to `Parameters` itself would be dropped in silence.
      if ($Parameters->get() !== null) {
         throw new InvalidArgumentException(
            'Database `Parameters` config takes one child node per session parameter (Parameters->search_path), not a value of its own.'
         );
      }

      $parameters = [];

      // @@
      foreach ($Parameters->walk() as $name => $Parameter) {
         // ? A nested node (`Parameters->auto_explain->log_min_duration`)
         //   would be dropped in silence: a dotted name is one node.
         foreach ($Parameter->walk() as $child => $_) {
            throw new InvalidArgumentException(
               "Database `Parameters->{$name}` holds child nodes: name a dotted session parameter as one node, Parameters->{'{$name}.{$child}'}."
            );
         }

         $value = $Parameter->get();

         if ($value !== null) {
            $parameters[$name] = $value;
         }
      }

      // :
      return $parameters;
   }

   /**
    * Resolve one node value.
    */
   private function resolve (Config $Config, string $name): mixed
   {
      return $Config->{$name}->get();
   }

   /**
    * Normalize one supported database driver.
    */
   private function normalize (mixed $driver): string
   {
      if (is_scalar($driver) === false) {
         throw new InvalidArgumentException('Database driver config value must be scalar.');
      }

      return match ((string) $driver) {
         'pgsql', 'postgres', 'postgresql' => ADIConfig::DEFAULT_DRIVER,
         'mysql', 'mariadb' => 'mysql',
         'sqlite', 'sqlite3' => 'sqlite',
         default => throw new InvalidArgumentException("Unsupported database driver: {$driver}."),
      };
   }

   /**
    * Select one driver connection subtree.
    *
    * New drivers must add their `Connections->{Driver}` scope here and in the
    * project `database` config file.
    */
   private function select (string $driver): Config
   {
      $name = match ($driver) {
         ADIConfig::DEFAULT_DRIVER => 'PostgreSQL',
         'mysql' => 'MySQL',
         'sqlite' => 'SQLite',
         default => throw new InvalidArgumentException("Unsupported database driver: {$driver}."),
      };

      if ($this->Config->check('Connections') === false) {
         throw new InvalidArgumentException(
            "Database config is missing the selected connection scope: Connections->{$name}."
         );
      }

      $Connections = $this->Config->Connections;
      if ($Connections->check($name) === false) {
         throw new InvalidArgumentException(
            "Database config is missing the selected connection scope: Connections->{$name}."
         );
      }

      return $Connections->{$name};
   }

   /**
    * Validate one TLS mode at the API config boundary.
    */
   private function validate (mixed $mode): string
   {
      if (is_scalar($mode) === false) {
         throw new InvalidArgumentException('Database TLS mode config value must be scalar.');
      }

      $mode = (string) $mode;

      if (in_array($mode, ADIConfig::SECURE_MODES, true)) {
         return $mode;
      }

      throw new InvalidArgumentException("Unsupported database TLS mode: {$mode}.");
   }
}
