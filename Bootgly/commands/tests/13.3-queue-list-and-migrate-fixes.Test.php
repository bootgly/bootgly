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
use function substr_count;
use function unlink;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;
use Bootgly\API\Environment\Agent;


final class CliDbListProbeHandler implements Handler
{
   public function handle (Job $Job): void
   {
   }
}


return new Test(
   description: 'CLI: `queue list` reads database-only queues & reports unsupported drivers; `migrate`/`seed` close SCH-22, CMD-29, CMD-30, CMD-32, I-30, I-33 and --template=queues|sessions',
   skip: function_exists('proc_open') === false || extension_loaded('sqlite3') === false,
   test: function () {
      $dir = Temporaries::reserve('cli-queue-list-migrate');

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

      $run = static function (string $cwd, array $args, array $extraEnv = []) use ($environment): array {
         /** @var list<string> $args */
         $env = [...$environment, ...$extraEnv];
         $proc = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', "{$cwd}/bootgly", ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env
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
         // # 1. `bootgly queue list` shows queues living ONLY in a SQLite database (no queue dirs on disk)
         $dbKit = "{$dir}/db-queue";
         $root = BOOTGLY_ROOT_DIR;
         $write("{$dbKit}/bootgly", <<<PHP
<?php
define('BOOTGLY_WORKING_BASE', __DIR__);
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
(include '{$root}autoboot.php') || exit(1);
PHP);

         $sqlitePath = "{$dbKit}/jobs.sqlite";
         $DB = new SQL(['driver' => 'sqlite', 'database' => $sqlitePath]);
         $MigRunner = new MigrationRunner($DB, "{$dbKit}/migs", "{$dbKit}/migs.lock");
         $MigRunner->create('create_bootgly_jobs_table', 'queues');
         $MigRunner->up();

         $DbQueues = new Queues([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'proj:',
            'runner' => $DB->pin(),
         ]);
         $DbQueues->fetch('invoices')->enqueue(new Job(CliDbListProbeHandler::class, ['id' => 1]));
         $DbQueues->fetch('invoices')->enqueue(new Job(CliDbListProbeHandler::class, ['id' => 2]));
         $DbQueues->fetch('notifications')->enqueue(new Job(CliDbListProbeHandler::class, ['id' => 3]));
         // Different prefix should NOT appear
         (new Queues([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'other:',
            'runner' => $DB->pin(),
         ]))->fetch('secret')->enqueue(new Job(CliDbListProbeHandler::class, ['id' => 9]));

         $write("{$dbKit}/queues.php", <<<PHP
<?php
\$DB = new Bootgly\\ADI\\Databases\\SQL(['driver' => 'sqlite', 'database' => '{$sqlitePath}']);
return [
   'driver' => 'database',
   'dialect' => 'sqlite',
   'prefix' => 'proj:',
   'runner' => \$DB->pin(),
];
PHP);

         [$dbListExit, $dbListOut] = $run($dbKit, ['queue', 'list']);
         $dbListPlain = $plain($dbListOut);

         // # 2. `bootgly queue list` on a driver that cannot list (redis) says so instead of "No queues found."
         $redisKit = "{$dir}/redis-queue";
         $write("{$redisKit}/bootgly", <<<PHP
<?php
define('BOOTGLY_WORKING_BASE', __DIR__);
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
(include '{$root}autoboot.php') || exit(1);
PHP);
         $write("{$redisKit}/queues.php", "<?php\nreturn ['driver' => 'redis'];\n");

         [$redisListExit, $redisListOut] = $run($redisKit, ['queue', 'list']);
         $redisListPlain = $plain($redisListOut);

         // # 2b. `bootgly queue list` sanitizes terminal ANSI control sequences in queue & driver names
         $ansiKit = "{$dir}/ansi-queue";
         $write("{$ansiKit}/bootgly", <<<PHP
<?php
define('BOOTGLY_WORKING_BASE', __DIR__);
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
(include '{$root}autoboot.php') || exit(1);
PHP);
         $write("{$ansiKit}/queues.php", <<<'PHP'
<?php
return [
   'driver' => 'database',
   'dialect' => 'sqlite',
   'runner' => static function (string $SQL): array {
      if (str_contains($SQL, 'DISTINCT')) {
         return ['rows' => [['queue' => "bad\x1b[31mqueue"]], 'affected' => 1];
      }
      return ['rows' => [['total' => 1]], 'affected' => 1];
   },
];
PHP);
         [$ansiQExit, $ansiQOut] = $run($ansiKit, ['queue', 'list']);

         $ansiDriverKit = "{$dir}/ansi-driver";
         $write("{$ansiDriverKit}/bootgly", <<<PHP
<?php
define('BOOTGLY_WORKING_BASE', __DIR__);
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
(include '{$root}autoboot.php') || exit(1);
PHP);
         $write("{$ansiDriverKit}/queues.php", <<<'PHP'
<?php
use Bootgly\ACI\Queues\Config;
return new class (['driver' => 'redis']) extends Config {
   private int $reads = 0;
   public string $driver {
      get {
         $this->reads++;
         return $this->reads === 1 ? 'redis' : "bad\x1b[31mdrv";
      }
   }
};
PHP);
         [$ansiDrvExit, $ansiDrvOut] = $run($ansiDriverKit, ['queue', 'list']);

         yield assert(
            assertion: $dbListExit === 0
               && str_contains($dbListPlain, 'invoices')
               && str_contains($dbListPlain, 'ready: 2')
               && str_contains($dbListPlain, 'notifications')
               && str_contains($dbListPlain, 'ready: 1')
               && str_contains($dbListPlain, 'secret') === false
               && is_dir("{$dbKit}/storage/queues") === false
               && $redisListExit === 0
               && str_contains($redisListPlain, 'not supported by the "redis" driver')
               && str_contains($redisListPlain, 'No queues found.') === false
               && $ansiQExit === 0
               && str_contains($ansiQOut, "\x1b[31m") === false
               && str_contains($plain($ansiQOut), 'bad')
               && $ansiDrvExit === 0
               && str_contains($ansiDrvOut, "\x1b[31m") === false
               && str_contains($plain($ansiDrvOut), 'not supported by the "bad')
               && str_contains($plain($ansiDrvOut), 'drv" driver'),
            description: 'bootgly queue list enumerates database-only queues with prefix scoping, reports unsupported drivers, and cleans control sequences from queue and driver names'
         );

         // # 3. Scratch kit for project migrate/seed fixes (I-30, CMD-29, CMD-30, CMD-32, I-33, SCH-22, --template)
         $kit = "{$dir}/kit";
         $project = "{$kit}/projects/Ledger";
         $write("{$kit}/bootgly", <<<PHP
<?php
define('BOOTGLY_WORKING_BASE', __DIR__);
define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
(include '{$root}autoboot.php') || exit(1);
PHP);
         $write("{$kit}/projects/Bootgly.projects.php", "<?php\nreturn ['Ledger' => ['interfaces' => ['CLI']], 'Broken' => ['interfaces' => ['CLI']]];\n");
         foreach (['Ledger', 'Broken'] as $pName) {
            $write("{$kit}/projects/{$pName}/{$pName}.Project.php", <<<PHP
<?php
use Bootgly\\API\\Projects\\Project;
return new Project(name: '{$pName}', exportable: false, boot: static function (): void {});
PHP);
         }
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
         // Broken project: invalid driver configured (tests I-33 clean FAIL alert) + database obstacle
         $write("{$kit}/projects/Broken/configs/database/database.Config.php", <<<'PHP'
<?php
use Bootgly\API\Environment\Configs\Config;
return new Config(scope: 'database')
   ->Default->bind(key: '', default: 'bad')
   ->Connections
      ->Bad
         ->Driver->bind(key: '', default: 'oracle')
         ->up()
      ->up();
PHP);
         $write("{$kit}/projects/Broken/database", 'not-a-directory');

         // Seed three pending migrations in Ledger
         foreach (['20260101000001_one', '20260101000002_two', '20260101000003_three'] as $mName) {
            $write("{$project}/database/migrations/{$mName}.php", <<<'PHP'
<?php
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;
return new Migration(
   Up: fn (Migrating $Schema) => null,
   Down: fn (Migrating $Schema) => null
);
PHP);
         }

         // # 3a. I-30: help shows [action], default actions, up limit, and --template
         [$mHelpExit, $mHelpOut] = $run($kit, ['project', 'Ledger', 'migrate', '--help']);
         [$sHelpExit, $sHelpOut] = $run($kit, ['project', 'Ledger', 'seed', '--help']);
         $mHelpPlain = $plain($mHelpOut);
         $sHelpPlain = $plain($sHelpOut);

         yield assert(
            assertion: $mHelpExit === 0
               && str_contains($mHelpPlain, '[action]')
               && str_contains($mHelpPlain, 'status (default)')
               && str_contains($mHelpPlain, 'most migrations to apply for up')
               && str_contains($mHelpPlain, '--template=NAME')
               && $sHelpExit === 0
               && str_contains($sHelpPlain, '[action]')
               && str_contains($sHelpPlain, 'list (default)'),
            description: 'I-30: migrate and seed --help declare [action] with defaults, up [N] limit, and --template=NAME'
         );

         // # 3b. CMD-30: migrate up 2x / 2.5 / 0 / -1 / --template / unexpected options fail and apply ZERO migrations; up 1 applies 1
         [$up2xExit, $up2xOut] = $run($kit, ['project', 'Ledger', 'migrate', 'up', '2x']);
         [$upFloatExit, $upFloatOut] = $run($kit, ['project', 'Ledger', 'migrate', 'up', '2.5']);
         [$up0Exit, $up0Out] = $run($kit, ['project', 'Ledger', 'migrate', 'up', '0']);
         [$upNegExit, $upNegOut] = $run($kit, ['project', 'Ledger', 'migrate', 'up', '-1']);
         [$upTplExit, $upTplOut] = $run($kit, ['project', 'Ledger', 'migrate', 'up', '--template=queues']);
         [$upOptExit, $upOptOut] = $run($kit, ['project', 'Ledger', 'migrate', 'up', '--bogus']);
         [$statusBeforeExit, $statusBeforeOut] = $run($kit, ['project', 'Ledger', 'migrate']);
         [$up1Exit, $up1Out] = $run($kit, ['project', 'Ledger', 'migrate', 'up', '1']);
         [$upRestExit, $upRestOut] = $run($kit, ['project', 'Ledger', 'migrate', 'up']);

         yield assert(
            assertion: $up2xExit !== 0 && str_contains($plain($up2xOut), 'positive step count')
               && $upFloatExit !== 0 && str_contains($plain($upFloatOut), 'positive step count')
               && $up0Exit !== 0 && str_contains($plain($up0Out), 'positive step count')
               && $upNegExit !== 0 && str_contains($plain($upNegOut), 'Unknown option')
               && $upTplExit !== 0 && str_contains($plain($upTplOut), 'Unknown option')
               && $upOptExit !== 0 && str_contains($plain($upOptOut), 'Unknown option')
               && $statusBeforeExit === 0 && str_contains($plain($statusBeforeOut), 'Applied') && str_contains($plain($statusBeforeOut), 'Local only') && str_contains($plain($statusBeforeOut), '3')
               && $up1Exit === 0 && str_contains($plain($up1Out), 'Migrations applied: 1')
               && $upRestExit === 0 && str_contains($plain($upRestOut), 'Migrations applied: 2'),
            description: 'CMD-30: migrate up refuses 2x, 2.5, 0, -1, --template and unknown options without running migrations, while up 1 and bare up apply exact counts'
         );

         // # 3c. CMD-29: migrate sync prompt has [y/N] exactly once (never [y/N] [y/N])
         $write("{$project}/database/migrations/20260101000004_four.php", <<<'PHP'
<?php
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;
return new Migration(Up: fn (Migrating $Schema) => null, Down: fn (Migrating $Schema) => null);
PHP);
         [$syncExit, $syncOut] = $run($kit, ['project', 'Ledger', 'migrate', 'sync']);
         $syncPlain = $plain($syncOut);

         yield assert(
            assertion: $syncExit === 0
               && substr_count($syncPlain, '[y/N]') === 1
               && str_contains($syncPlain, '[y/N] [y/N]') === false
               && str_contains($syncPlain, 'Migration sync cancelled.'),
            description: 'CMD-29: migrate sync prompt displays [y/N] exactly once'
         );

         // # 3d. CMD-32: migrate create / seed create without name report [value], NOT <name>
         [$mCreateNoNameExit, $mCreateNoNameOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create']);
         [$sCreateNoNameExit, $sCreateNoNameOut] = $run($kit, ['project', 'Ledger', 'seed', 'create']);
         $mNoNamePlain = $plain($mCreateNoNameOut);
         $sNoNamePlain = $plain($sCreateNoNameOut);

         yield assert(
            assertion: $mCreateNoNameExit !== 0
               && str_contains($mNoNamePlain, 'Missing required argument: [value] (the migration name).')
               && str_contains($mNoNamePlain, '<name>') === false
               && $sCreateNoNameExit !== 0
               && str_contains($sNoNamePlain, 'Missing required argument: [value] (the seeder name).')
               && str_contains($sNoNamePlain, '<name>') === false,
            description: 'CMD-32: migrate create and seed create without a name report missing [value] instead of blaming <name>'
         );

         // # 3e. I-33: bad DB config and unwritable migrations path render FAIL alert with exit 1 (not uncaught trace / exit 255)
         [$badCfgExit, $badCfgOut] = $run($kit, ['project', 'Broken', 'migrate', 'status']);
         [$badDirExit, $badDirOut] = $run($kit, ['project', 'Broken', 'migrate', 'create', 'add_users']);

         yield assert(
            assertion: $badCfgExit === 1
               && str_contains($plain($badCfgOut), 'FAIL')
               && str_contains($plain($badCfgOut), 'Unsupported database driver:')
               && $badDirExit === 1
               && str_contains($plain($badDirOut), 'FAIL'),
            description: 'I-33: migrate status config error and migrate create filesystem error render FAIL alerts with exit 1'
         );

         // # 3f. migrate create --template=queues, --template=sessions, explicit name + uppercase --template=QUEUES; invalid template fails cleanly
         [$tplQExit, $tplQOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create', '--template=queues']);
         [$tplSExit, $tplSOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create', '--template=sessions']);
         [$tplCustomExit, $tplCustomOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create', 'custom_jobs', '--template=QUEUES']);
         [$tplBadExit, $tplBadOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create', '--template=unknown']);
         [$tplEmptyExit, $tplEmptyOut] = $run($kit, ['project', 'Ledger', 'migrate', 'create', '--template']);
         $jobsFiles = glob("{$project}/database/migrations/*_create_bootgly_jobs_table.php") ?: [];
         $sessFiles = glob("{$project}/database/migrations/*_create_bootgly_sessions_table.php") ?: [];
         $customFiles = glob("{$project}/database/migrations/*_custom_jobs.php") ?: [];
         $jobsBody = isset($jobsFiles[0]) ? (string) file_get_contents($jobsFiles[0]) : '';
         $sessBody = isset($sessFiles[0]) ? (string) file_get_contents($sessFiles[0]) : '';
         $customBody = isset($customFiles[0]) ? (string) file_get_contents($customFiles[0]) : '';

         // Remove the extra custom_jobs copy so migrate up doesn't try to create bootgly_jobs twice
         foreach ($customFiles as $extra) {
            @unlink($extra);
         }

         // Apply the newly generated queues and sessions migrations via CLI migrate up!
         [$tplUpExit, $tplUpOut] = $run($kit, ['project', 'Ledger', 'migrate', 'up']);
         [$tplDownExit, $tplDownOut] = $run($kit, ['project', 'Ledger', 'migrate', 'down', '2']);

         yield assert(
            assertion: $tplQExit === 0 && str_contains($plain($tplQOut), 'Migration created:')
               && $tplSExit === 0 && str_contains($plain($tplSOut), 'Migration created:')
               && $tplCustomExit === 0 && str_contains($plain($tplCustomOut), 'Migration created:')
               && $tplBadExit === 1 && str_contains($plain($tplBadOut), 'Unsupported migration template: unknown')
               && $tplEmptyExit === 1 && str_contains($plain($tplEmptyOut), '--template')
               && count($jobsFiles) === 1 && str_contains($jobsBody, "create('bootgly_jobs'")
               && count($sessFiles) === 1 && str_contains($sessBody, "create('bootgly_sessions'")
               && count($customFiles) === 1 && str_contains($customBody, "create('bootgly_jobs'")
               && $tplUpExit === 0 && str_contains($plain($tplUpOut), 'Migrations applied: 3')
               && $tplDownExit === 0 && str_contains($plain($tplDownOut), 'Migrations reverted: 2'),
            description: 'migrate create --template=queues|sessions (including explicit custom name and case-insensitive QUEUES) generates runnable portable migrations and refuses invalid --template values'
         );
      }
      finally {
         remove_recursively($dir);
      }
   }
);
