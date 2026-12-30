<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema;


use function basename;
use function bin2hex;
use function clearstatcache;
use function date;
use function fclose;
use function file_exists;
use function fopen;
use function fwrite;
use function glob;
use function implode;
use function in_array;
use function is_dir;
use function is_link;
use function link;
use function mkdir;
use function preg_replace;
use function random_bytes;
use function sort;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use function unlink;
use InvalidArgumentException;
use RuntimeException;


/**
 * Migration file discovery, loading and creation.
 */
class Migrations
{
   /**
    * Supported built-in migration table templates.
    *
    * @var list<string>
    */
   public const array TEMPLATES = ['cache', 'queues', 'sessions'];

   // * Config
   public private(set) string $path;

   // * Data
   // ...

   // * Metadata
   // ...


   public function __construct (string $path)
   {
      // * Config
      $this->path = $path;
   }

   /**
    * Discover migration files ordered by filename.
    *
    * @return array<string,string>
    */
   public function discover (): array
   {
      $files = glob($this->path . '/*.php') ?: [];
      sort($files);

      $migrations = [];
      foreach ($files as $file) {
         $migrations[$this->resolve($file)] = $file;
      }

      return $migrations;
   }

   /**
    * Load one migration file.
    */
   public function load (string $file): Migration
   {
      $Migration = require $file;

      if ($Migration instanceof Migration === false) {
         throw new InvalidArgumentException('Migration file must return a Migration object.');
      }

      if ($Migration->name === '') {
         $Migration->rename($this->resolve($file));
      }

      return $Migration;
   }

   /**
    * Create one migration file stub and return its path.
    *
    * When `$template` is given (`'cache'`, `'queues'` or `'sessions'`), writes
    * a portable table migration that runs up and down on PostgreSQL, MySQL and
    * SQLite. Refuses to overwrite an existing migration file.
    *
    * @throws InvalidArgumentException On an unsupported template or same-second slug collision.
    * @throws RuntimeException When the migration file cannot be written.
    */
   public function create (string $name, null|string $template = null): string
   {
      if ($template !== null && in_array($template, self::TEMPLATES, true) === false) {
         $expected = implode(', ', self::TEMPLATES);
         throw new InvalidArgumentException(
            "Unsupported migration template: {$template}. Expected one of: {$expected}."
         );
      }

      if (is_dir($this->path) === false) {
         mkdir($this->path, 0775, true);
      }

      $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
      if ($slug === '') {
         $slug = 'migration';
      }

      $filename = date('YmdHis') . "_{$slug}";
      $file = "{$this->path}/{$filename}.php";

      // ? Refuse an existing migration or dangling symlink up front
      clearstatcache(true, $file);
      if (is_link($file) === true || file_exists($file) === true) {
         throw new InvalidArgumentException("Migration already exists: {$filename}.");
      }

      // @ Stage into a unique sibling temp file and publish atomically via link()
      //   (link() never follows a dangling/live symlink at $file and fails atomically on races)
      $tmp = "{$this->path}/.{$filename}." . bin2hex(random_bytes(8)) . '.tmp';
      $handle = @fopen($tmp, 'xb');
      if ($handle === false) {
         throw new RuntimeException("Failed to write migration file: {$file}.");
      }

      $contents = $this->render($template);
      $total = strlen($contents);
      $written = 0;
      try {
         while ($written < $total) {
            $chunk = @fwrite($handle, substr($contents, $written));
            if ($chunk === false || $chunk === 0) {
               throw new RuntimeException("Failed to write migration file: {$file}.");
            }
            $written += $chunk;
         }
         fclose($handle);
         $handle = null;

         if (@link($tmp, $file) === false) {
            clearstatcache(true, $file);
            if (is_link($file) === true || file_exists($file) === true) {
               throw new InvalidArgumentException("Migration already exists: {$filename}.");
            }

            throw new RuntimeException("Failed to write migration file: {$file}.");
         }
      }
      finally {
         if ($handle !== null) {
            fclose($handle);
         }
         @unlink($tmp);
      }

      // :
      return $file;
   }

   /**
    * Resolve one migration name from its file path.
    */
   public function resolve (string $file): string
   {
      return basename($file, '.php');
   }

   /**
    * Render the default or built-in table migration stub.
    */
   private function render (null|string $template = null): string
   {
      if ($template === 'cache') {
         return <<<'PHP'
<?php

use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;


return new Migration(
   Up: function (Migrating $Schema) {
      return $Schema->create('bootgly_cache', function (Blueprint $Table): void {
         $Table->add('key_hash', Types::Char)->limit(64)->constrain(Keys::Primary);
         $Table->add('prefix', Types::String)->limit(128);
         $Table->add('payload', Types::Text);
         $Table->add('tags', Types::Text);
         $Table->add('expires_at', Types::BigInteger);
         $Table->add('updated_at', Types::BigInteger);
         $Table->index(['prefix', 'expires_at'], name: 'bootgly_cache_prefix_expires_idx');
         $Table->index(['expires_at'], name: 'bootgly_cache_expires_idx');
      });
   },
   Down: function (Migrating $Schema) {
      return $Schema->drop('bootgly_cache');
   }
);
PHP;
      }

      if ($template === 'queues') {
         return <<<'PHP'
<?php

use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;


return new Migration(
   Up: function (Migrating $Schema) {
      return $Schema->create('bootgly_jobs', function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate()->constrain(Keys::Primary);
         $Table->add('queue', Types::String)->limit(128);
         $Table->add('status', Types::String)->limit(16);
         $Table->add('payload', Types::Text);
         $Table->add('attempts', Types::Integer)->default = 0;
         $Table->add('available_at', Types::BigInteger);
         $Table->add('reserved_at', Types::BigInteger)->nullable = true;
         $Table->add('reserved_until', Types::BigInteger)->nullable = true;
         $Table->add('claim_token', Types::String)->limit(64)->nullable = true;
         $Table->add('created_at', Types::BigInteger);
         $Table->index(['queue', 'status', 'available_at', 'id'], name: 'bootgly_jobs_claim_idx');
         $Table->index(['queue', 'status', 'reserved_until'], name: 'bootgly_jobs_recover_idx');
         $Table->index(['claim_token'], name: 'bootgly_jobs_token_idx');
      });
   },
   Down: function (Migrating $Schema) {
      return $Schema->drop('bootgly_jobs');
   }
);
PHP;
      }

      if ($template === 'sessions') {
         return <<<'PHP'
<?php

use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;


return new Migration(
   Up: function (Migrating $Schema) {
      return $Schema->create('bootgly_sessions', function (Blueprint $Table): void {
         $Table->add('id', Types::Char)->limit(64)->constrain(Keys::Primary);
         $Table->add('revision', Types::String)->limit(64);
         $Table->add('payload', Types::Text);
         $Table->add('expires_at', Types::BigInteger);
         $Table->add('updated_at', Types::BigInteger);
         $Table->index(['expires_at'], name: 'bootgly_sessions_expires_idx');
      });
   },
   Down: function (Migrating $Schema) {
      return $Schema->drop('bootgly_sessions');
   }
);
PHP;
      }

      return <<<'PHP'
<?php

use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Defaults;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\References;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;


return new Migration(
   Up: function (Migrating $Schema) {
      return $Schema->create('example', function (Blueprint $Table): void {
         // @ Define columns here.
      });
   },
   Down: function (Migrating $Schema) {
      return $Schema->drop('example');
   }
);
PHP;
   }
}
