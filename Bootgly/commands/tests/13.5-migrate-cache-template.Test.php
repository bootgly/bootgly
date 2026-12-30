<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\commands;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function array_merge;
use function array_values;
use function assert;
use function count;
use function dirname;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function glob;
use function is_dir;
use function is_resource;
use function mkdir;
use function preg_replace;
use function proc_close;
use function proc_open;
use function str_contains;
use function stream_get_contents;
use function unlink;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;
use Bootgly\API\Environment\Agent;


return new Test(
   description: 'CLI: `project <Name> migrate create --template=cache` generates a license-free runnable cache migration (default name, custom name, case-insensitive CACHE, help & empty-template alert)',
   skip: function_exists('proc_open') === false || extension_loaded('sqlite3') === false,
   test: function () {
      $dir = Temporaries::reserve('cli-migrate-cache-template');

      $environment = getenv();
      foreach ([...array_merge(...array_values(Agent::MARKERS)), 'AI_AGENT', 'BOOTGLY_AGENT_STDOUT_REDIRECTED', 'BOOTGLY_TTY'] as $variable) {
         unset($environment[$variable]);
      }
      $environment['COLUMNS'] = '300';

      $write = static function (string $file, string $content): void {
         $parent = dirname($file);
         if (is_dir($parent) === false) {
            mkdir($parent, 0775, true);
         }
         file_put_contents($file, $content);
      };

      $plain = static fn (string $raw): string => (string) preg_replace('/\e\[[0-9;?]*[a-zA-Z]/', '', $raw);

      $run = static function (string $cwd, array $args) use ($environment): array {
         /** @var list<string> $args */
         $proc = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', "{$cwd}/bootgly", ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $environment
         );
         if (is_resource($proc) === false) {
            return [-1, '', ''];
         }
         $stdout = (string) stream_get_contents($pipes[1]);
         $stderr = (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $code = proc_close($proc);

         return [$code, $stdout, $stderr];
      };

      try {
         $kit = "{$dir}/kit";
         $project = "{$kit}/projects/Ledger";
         $root = BOOTGLY_ROOT_DIR;
         $sqlitePath = "{$project}/database/app.sqlite";

         $write("{$kit}/bootgly", <<<PHP
<?php
define('BOOTGLY_WORKING_BASE', __DIR__);
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
(include '{$root}autoboot.php') || exit(1);
PHP);
         $write("{$kit}/projects/Bootgly.projects.php", "<?php\nreturn ['Ledger' => ['interfaces' => ['CLI']]];\n");
         $write("{$project}/Ledger.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(name: 'Ledger', exportable: false, boot: static function (): void {});
PHP);
         $write("{$project}/configs/database/database.Config.php", <<<'PHP'
<?php
use Bootgly\API\Environment\Configs\Config;
return new Config(scope: 'database')
   ->Default->bind(key: '', default: 'sqlite')
   ->Connections
      ->SQLite
         ->Driver->bind(key: '', default: 'sqlite')
         ->Database->bind(key: '', default: __DIR__ . '/../../database/app.sqlite')
         ->up()
      ->up();
PHP);

         // # 1. Help and empty `--template` mention `cache, queues or sessions`
         [$helpExit, $helpOut] = $run($kit, ['project', 'Ledger', 'migrate', '--help']);
         [$emptyExit, $emptyOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create', '--template']);

         yield assert(
            assertion: $helpExit === 0
               && str_contains($plain($helpOut), 'cache, queues or sessions')
               && $emptyExit === 1
               && str_contains($plain($emptyOut), 'cache, queues or sessions'),
            description: 'migrate --help and empty --template alert advertise cache, queues or sessions'
         );

         // # 2. `--template=cache` (default name) and custom name with case-insensitive `--template=CACHE`
         [$defaultExit, $defaultOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create', '--template=cache']);
         [$customExit, $customOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create', 'custom_cache', '--template=CACHE']);

         $defaultFiles = glob("{$project}/database/migrations/*_create_bootgly_cache_table.php") ?: [];
         $customFiles = glob("{$project}/database/migrations/*_custom_cache.php") ?: [];
         $defaultBody = isset($defaultFiles[0]) ? (string) file_get_contents($defaultFiles[0]) : '';
         $customBody = isset($customFiles[0]) ? (string) file_get_contents($customFiles[0]) : '';

         // Remove the extra custom copy so MigrationRunner applies a single bootgly_cache table
         foreach ($customFiles as $extra) {
            @unlink($extra);
         }

         // # 3. Apply the CLI-generated migration via MigrationRunner and exercise Cache(Database) against it
         $DB = new SQL(['driver' => 'sqlite', 'database' => $sqlitePath]);
         $Runner = new MigrationRunner($DB, "{$project}/database/migrations", "{$project}/database/migrations.lock");
         $applied = $Runner->up();

         $Cache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'cli:',
            'runner' => $DB->pin(),
         ]);
         $Cache->store('hello', ['ok' => true], 60, ['t']);
         $fetched = $Cache->fetch('hello');
         $reverted = $Runner->down(1);

         yield assert(
            assertion: $defaultExit === 0 && str_contains($plain($defaultOut), 'Migration created:')
               && $customExit === 0 && str_contains($plain($customOut), 'Migration created:')
               && count($defaultFiles) === 1
               && count($customFiles) === 1
               && str_contains($defaultBody, "create('bootgly_cache'")
               && str_contains($defaultBody, 'bootgly_cache_prefix_expires_idx')
               && str_contains($defaultBody, 'bootgly_cache_expires_idx')
               && str_contains($defaultBody, 'Licensed under MIT') === false
               && str_contains($customBody, "create('bootgly_cache'")
               && str_contains($customBody, 'Licensed under MIT') === false
               && count($applied) === 1
               && $fetched === ['ok' => true]
               && count($reverted) === 1,
            description: 'migrate create --template=cache and --template=CACHE generate license-free migrations that run cleanly through MigrationRunner and back Cache(Database)'
         );
      }
      finally {
         remove_recursively($dir);
      }
   }
);
