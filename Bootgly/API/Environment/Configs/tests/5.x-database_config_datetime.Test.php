<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Environment\Configs\Tests\DatabaseConfigDateTime;


use const BOOTGLY_ROOT_DIR;
use function assert;
use function getenv;
use function putenv;
use function str_starts_with;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Config as ADIConfig;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\API\Environment\Configs\Config;
use Bootgly\API\Environment\Configs\DatabaseConfig;


return new Test(
   description: 'Configs: database scope maps DateTime into ADI SQL Config and MySQL Schema compilation',
   test: function () {
      // # Absent — defaults to false
      $Default = new Config(scope: 'database');
      $Default->Default->bind(default: 'mysql');
      $Default->Connections->MySQL->Host->bind(default: 'mysql.local');

      $DefaultConfig = (new DatabaseConfig($Default))->configure();

      yield assert(
         assertion: $DefaultConfig->datetime === false
            && (new SQL($DefaultConfig))->structure()->create('events', static function (Blueprint $Table): void {
               $Table->add('at', Types::Timestamp);
               $Table->add('seen_at', Types::Timestamptz);
            })->SQL === 'CREATE TABLE `events` (`at` TIMESTAMP NOT NULL, `seen_at` TIMESTAMP NOT NULL)',
         description: 'Absent DateTime node defaults to false and compiles TIMESTAMP'
      );

      // # Enabled — propagates end-to-end into SQL::structure() (mysql and mariadb aliases)
      foreach (['mysql', 'mariadb'] as $alias) {
         $Scope = new Config(scope: 'database');
         $Scope->Default->bind(default: $alias);
         $Scope->Connections->MySQL->Host->bind(default: 'mysql.local');
         $Scope->Connections->MySQL->DateTime->bind(default: true);

         $Config = (new DatabaseConfig($Scope))->configure();
         $SQL = (new SQL($Config))->structure()->create('events', static function (Blueprint $Table): void {
            $Table->add('at', Types::Timestamp);
            $Table->add('seen_at', Types::Timestamptz);
         })->SQL;

         yield assert(
            assertion: $Config->driver === 'mysql'
               && $Config->datetime === true
               && $SQL === 'CREATE TABLE `events` (`at` DATETIME NOT NULL, `seen_at` TIMESTAMP NOT NULL)',
            description: "DateTime node propagates under driver alias `{$alias}` into DATETIME compilation"
         );
      }

      // # String boolean words accepted; invalid values refused
      $Word = new Config(scope: 'database');
      $Word->Default->bind(default: 'mysql');
      $Word->Connections->MySQL->DateTime->bind(default: 'yes');

      yield assert(
         assertion: (new DatabaseConfig($Word))->configure()->datetime === true,
         description: 'String boolean word on DateTime node resolves through strict boolean caster'
      );

      $Invalid = new Config(scope: 'database');
      $Invalid->Default->bind(default: 'mysql');
      $Invalid->Connections->MySQL->DateTime->bind(default: 'DATETIME');
      $refusal = '';

      try {
         (new DatabaseConfig($Invalid))->configure();
      }
      catch (InvalidArgumentException $Exception) {
         $refusal = $Exception->getMessage();
      }

      yield assert(
         assertion: $refusal === 'Database `datetime` must be a boolean.',
         description: "Invalid DateTime value is rejected at configure() — {$refusal}"
      );

      // # Merge — base scope fills in under project overrides
      $Base = new Config(scope: 'database');
      $Base->Default->bind(default: 'mysql');
      $Base->Connections->MySQL->DateTime->bind(default: true);

      $Project = new Config(scope: 'database');
      $Project->Default->bind(default: 'mysql');
      $Project->Connections->MySQL->Host->bind(default: 'project.local');

      $Override = new Config(scope: 'database');
      $Override->Default->bind(default: 'mysql');
      $Override->Connections->MySQL->DateTime->bind(default: false);

      yield assert(
         assertion: (new DatabaseConfig($Project))->merge($Base)->configure()->datetime === true
            && (new DatabaseConfig($Override))->merge($Base)->configure()->datetime === false,
         description: 'Merged database scopes inherit and override DateTime'
      );

      // # Demo scaffold — binds DB_DATETIME on MySQL only, defaulting to false
      /**
       * @param array<string, string> $env
       * @return array{0: Config, 1: ADIConfig}
       */
      $loadDemo = static function (array $env): array {
         $saved = [];
         foreach (getenv() as $key => $value) {
            if (str_starts_with($key, 'DB_')) {
               $saved[$key] = $value;
               putenv($key);
            }
         }
         foreach ($env as $key => $value) {
            putenv("{$key}={$value}");
         }

         try {
            $Scope = require BOOTGLY_ROOT_DIR . 'projects/Demo/HTTP_Server_CLI/configs/database/database.Config.php';
         }
         finally {
            foreach ($env as $key => $_) {
               putenv($key);
            }
            foreach ($saved as $key => $value) {
               putenv("{$key}={$value}");
            }
         }

         if ($Scope instanceof Config === false) {
            throw new RuntimeException('The Demo database scope did not return a Config.');
         }

         while ($Scope->parent !== null) {
            $Scope = $Scope->parent;
         }

         return [$Scope, (new DatabaseConfig($Scope))->configure()];
      };

      [$DemoDefaultScope, $DemoDefault] = $loadDemo(['DB_CONNECTION' => 'mysql']);
      [$DemoOnScope, $DemoOn] = $loadDemo(['DB_CONNECTION' => 'mysql', 'DB_DATETIME' => 'true']);
      [, $DemoPgSQL] = $loadDemo(['DB_CONNECTION' => 'pgsql', 'DB_DATETIME' => 'true']);

      yield assert(
         assertion: $DemoDefaultScope->Connections->MySQL->DateTime->get() === false
            && $DemoDefault->datetime === false
            && $DemoOnScope->Connections->MySQL->DateTime->get() === true
            && $DemoOn->datetime === true
            && $DemoPgSQL->datetime === false,
         description: 'Demo scaffold binds DB_DATETIME on MySQL with Types::Boolean cast (default false) and leaves PostgreSQL unbound'
      );
   }
);
