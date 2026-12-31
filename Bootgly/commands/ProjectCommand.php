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


use const ARRAY_FILTER_USE_KEY;
use const BOOTGLY_ROOT_DIR;
use const BOOTGLY_STORAGE_BASE;
use const BOOTGLY_WORKING_DIR;
use const INI_SCANNER_RAW;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use const PHP_BINARY;
use const PHP_EOL;
use const PHP_OS_FAMILY;
use const SIGCONT;
use const SIGKILL;
use const SIGSTOP;
use const SIGTERM;
use const SIGUSR2;
use const STDERR;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function constant;
use function count;
use function ctype_digit;
use function defined;
use function dirname;
use function escapeshellarg;
use function explode;
use function fclose;
use function feof;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function flock;
use function fopen;
use function fread;
use function fstat;
use function function_exists;
use function fwrite;
use function getenv;
use function glob;
use function hash;
use function hrtime;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_bool;
use function is_dir;
use function is_file;
use function is_finite;
use function is_int;
use function is_link;
use function is_numeric;
use function is_readable;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function lstat;
use function max;
use function mb_scrub;
use function microtime;
use function min;
use function mkdir;
use function parse_ini_file;
use function posix_get_last_error;
use function posix_geteuid;
use function posix_getpid;
use function posix_getuid;
use function posix_kill;
use function posix_strerror;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function putenv;
use function random_bytes;
use function realpath;
use function register_shutdown_function;
use function rename;
use function rtrim;
use function shell_exec;
use function str_contains;
use function str_ends_with;
use function str_pad;
use function str_replace;
use function str_starts_with;
use function stream_select;
use function stream_set_blocking;
use function strlen;
use function strtolower;
use function substr;
use function sys_get_temp_dir;
use function time;
use function trim;
use function umask;
use function unlink;
use function usleep;
use InvalidArgumentException;
use Throwable;

use const Bootgly\CLI;
use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ABI\Context;
use Bootgly\ABI\Data\URI;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Process;
use Bootgly\ACI\Process\Inits;
use Bootgly\ACI\Process\Service;
use Bootgly\ACI\Process\State;
use Bootgly\ACI\Process\States;
use Bootgly\ACI\Process\User;
use Bootgly\ACI\Process\Waiter;
use Bootgly\ACI\Queues\Config as QueueConfig;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Migrations;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;
use Bootgly\ADI\Databases\SQL\Seed\Runner as SeedRunner;
use Bootgly\ADI\Databases\SQL\Seed\Seeders;
use Bootgly\API\Environment\Build;
use Bootgly\API\Environment\Configs\DatabaseConfig;
use Bootgly\API\Environment\Configs\KVConfig;
use Bootgly\API\Projects;
use Bootgly\API\Projects\Configs;
use Bootgly\API\Projects\Project;
use Bootgly\CLI\Command;
use Bootgly\CLI\Terminal;
use Bootgly\CLI\UI\Base\Fieldset;
use Bootgly\CLI\UI\Components\Alert;
use Bootgly\commands\ProjectCommand\Proto;


/**
 * CLI command for managing Bootgly projects.
 *
 * Provides subcommands to list, set, start, and inspect projects
 * registered in the projects/ directory (consumer or framework).
 */
class ProjectCommand extends Command
{
   // * Config
   public bool $separate = false;
   public int $group = 2;

   // * Data
   // # Command
   public string $name = 'project';
   public string $description = 'Manage one project of this kit by name';
   /** @phpstan-ignore property.phpDocType */
   /** @var array<string,array<string,array<string,string>|string>> */
   public array $arguments = [ // @phpstan-ignore property.phpDocType
      'boot' => [
         'description' => 'Boot a project — initialize its own resources (projects create runs this as a hook)',
         'arguments'   => [
            '<name>' => 'Project path to boot (e.g. App or Blog)'
         ]
      ],
      'start' => [
         'description' => 'Start a project by name',
         'arguments'   => [
            '<name>' => 'Project name to start'
         ]
      ],
      'stop' => [
         'description' => 'Stop a running project (all instances, or one by port)',
         'arguments'   => [
            '<name>' => 'Project name to stop',
            '[port]' => 'Stop only one instance — bound port (servers) or master PID (console/TUI)'
         ]
      ],
      'show' => [
         'description' => 'Show status of a running project (all instances)',
         'arguments'   => [
            '<name>' => 'Project name'
         ]
      ],
      'reload' => [
         'description' => 'Hot-reload a running project (all instances, or one by port)',
         'arguments'   => [
            '<name>' => 'Project name to reload',
            '[port]' => 'Reload only the instance bound to this port'
         ]
      ],
      'restart' => [
         'description' => 'Restart a running project by name',
         'arguments'   => [
            '<name>' => 'Project name to restart',
            '[port]' => 'Restart the instance bound to this port'
         ]
      ],
      'info' => [
         'description' => 'Show detailed info about a project',
         'arguments'   => [
            '<name>' => 'Project name'
         ]
      ],
      'migrate' => [
         'description' => 'Run project database migrations',
         'arguments'   => [
            '<name>'   => 'Project name',
            '[action]' => 'status (default), up, down, sync, or create',
            '[value]'  => 'Migration name for create, step count for down (required), or the most migrations to apply for up (default: all)'
         ]
      ],
      'seed' => [
         'description' => 'Run project database seeders',
         'arguments'   => [
            '<name>'   => 'Project name',
            '[action]' => 'list (default), run, or create',
            '[value]'  => 'Seeder name for create or run'
         ]
      ],
      'proto' => [
         'description' => 'Parse proto3 schemas and generate PHP messages & gRPC stubs',
         'arguments'   => [
            '<name>'        => 'Project name',
            '<action>'      => 'generate or check',
            '[entry.proto]' => 'Entry .proto file relative to project root (default: sole proto/*.proto)'
         ]
      ],
      'logs' => [
         'description' => 'View and follow a project\'s logs (backlog + live tap)',
         'arguments'   => [
            '<name>' => 'Project name (never a port — use --instance to pick one)'
         ]
      ],
      'schedule' => [
         'description' => 'Run a project\'s cron-style scheduled jobs',
         'arguments'   => [
            '<name>'   => 'Project name',
            '<action>' => 'run (minute-aligned worker loop) or list'
         ]
      ],
      'queue' => [
         'description' => 'Run a project\'s queue workers',
         'arguments'   => [
            '<name>'   => 'Project name',
            '<action>' => 'run or list',
            '[queue]'  => 'Queue name for run (default: default)'
         ]
      ],
      'startup' => [
         'description' => 'Install the OS service that boots the project at startup (systemd)',
         'arguments'   => [
            '<name>' => 'Project name'
         ]
      ],
      'unstartup' => [
         'description' => 'Remove the OS service installed by startup',
         'arguments'   => [
            '<name>' => 'Project name'
         ]
      ],
      'status' => [
         'description' => 'Show the OS service of the project — installed, enabled, active',
         'arguments'   => [
            '<name>' => 'Project name'
         ]
      ],
   ];
   /** @var array<string,array<string>> */
   public array $options = [
      'Increase the verbosity of the command' => ['-v', '-vv', '-vvv'],
      'Show help information' => ['--help', '-h'],
      'Server mode — foreground, interactive or monitor; the scaffold maps them (start)' => ['-f', '-i', '-m'],
      'Generate a built-in table migration: cache, queues or sessions (migrate)' => ['--template=NAME'],
      'Preview returned SQL without executing it (seed)' => ['--dry-run'],
      'Output directory inside the project for generated PHP files (proto)' => ['--out=<dir>'],
      'Include search root for .proto imports; repeatable (proto)' => ['--include=<dir>'],
      'Override target PHP namespace (proto)' => ['--namespace=<Ns>'],
      'Preview planned file writes without touching disk (proto)' => ['--dry-run'],
      'Verify existing files match generated output byte-for-byte (proto)' => ['--check'],
      'Keep following new records — unrelated to `start -f` (logs)' => ['-f', '--follow'],
      'Log filters and output shape (logs)' => ['--instance=<id>', '--channel=<channel>', '--level=<level>', '--since=<time>', '--json'],
      'Number of supervised worker processes — default: 1 (queue)' => ['--workers=N'],
      'Memory ceiling per worker before clean recycle, e.g. 128M, 512MB, 1G (queue)' => ['--memory=SIZE'],
      'Stop cleanly once the queue has no due job (queue)' => ['--stop-when-empty'],
      'Graceful drain timeout in seconds before SIGKILL — default: 30 (queue)' => ['--drain=SECONDS'],
      'Idle poll interval in seconds — default: 0.1 (queue)' => ['--sleep=SECONDS'],
      'Account the OS service runs as — the current one by default (startup)' => ['--user=<name>'],
      'Enable and start the OS service right away (startup)' => ['--now'],
      'Wait for dependency targets before booting — auto or comma-separated host:port / unix:///path (start) (schedule) (queue) (startup)' => ['--wait=auto|targets'],
      'Readiness wait timeout in seconds — default: 60 (start) (schedule) (queue) (startup)' => ['--wait-timeout=<seconds>'],
      'Skip readiness waiting and omit --wait from generated systemd units (start) (schedule) (queue) (startup)' => ['--no-wait'],
   ];
   // # Project boot seams
   protected string $base = Projects::CONSUMER_DIR;
   protected null|KitCommand $Kit = null;


   /**
    * Dispatch the appropriate subcommand based on arguments.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function run (array $arguments = [], array $options = []): bool
   {
      // @ Normalize argument order
      // Supports both: `project <subcommand> <name>` and `project <name> <subcommand>`
      $subcommands = array_keys($this->arguments);
      if (
         isSet($arguments[0], $arguments[1])
         && in_array($arguments[0], $subcommands) === false
      ) {
         if (in_array($arguments[1], $subcommands)) {
            // Swap: project <name> <subcommand> → project <subcommand> <name>
            [$arguments[0], $arguments[1]] = [$arguments[1], $arguments[0]];
         }
         else {
            // project <name> <invalid> → report the invalid subcommand, not the project name
            [$arguments[0], $arguments[1]] = [$arguments[1], $arguments[0]];
         }
      }

      return match ($arguments[0] ?? null) {
         'boot'    => $this->boot(
            array_slice($arguments, 1),
            $options
         ),
         'start'   => $this->start(
            array_slice($arguments, 1),
            $options
         ),
         'stop'    => $this->stop(array_slice($arguments, 1)),
         'show'    => $this->show(array_slice($arguments, 1)),
         'reload'  => $this->reload(array_slice($arguments, 1)),
         'restart' => $this->restart(
            array_slice($arguments, 1),
            $options
         ),
         'info'    => $this->info(array_slice($arguments, 1)),
         'migrate' => $this->migrate(
            array_slice($arguments, 1),
            $options
         ),
         'seed'    => $this->seed(
            array_slice($arguments, 1),
            $options
         ),
         'proto'   => $this->compile(
            array_slice($arguments, 1),
            $options
         ),
         'logs'    => $this->logs(
            array_slice($arguments, 1),
            $options
         ),
         'schedule' => $this->schedule(
            array_slice($arguments, 1),
            $options
         ),
         'queue' => $this->queue(
            array_slice($arguments, 1),
            $options
         ),

         'startup' => $this->install(
            array_slice($arguments, 1),
            $options
         ),
         'unstartup' => $this->uninstall(
            array_slice($arguments, 1),
            $options
         ),
         'status'  => $this->inspect(
            array_slice($arguments, 1),
            $options
         ),
         default   => $this->help($arguments)
      };
   }

   // # Subcommands
   /**
    * Boot a project — initialize the resources a project of the user's own
    * carries: its `AGENTS.md` guide, its gitignored physical `.agents/` mirror,
    * ignore rules for `.agents/` and local overrides, and version control (a
    * git repository of its own, with the current tree as the initial commit).
    * Refuses before writing anything if the kit itself is not booted (`kit boot`).
    *
    * `projects create` runs the same hook for every project the user creates from
    * scratch. The shipped platform examples arrive UNBOOTED on purpose — they
    * are guides, not the user's work — and this subcommand is how the user
    * adopts one.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function boot (array $arguments = [], array $options = []): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Refuse before anything is written, as create() does.
      if ($this->admit([], $options) === false) {
         return false;
      }

      // ! Target
      $path = $arguments[0] ?? '';
      if ($path === '' || Projects::check($path) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $prefix = KitCommand::suggest();
         $Alert->message = "Usage: @#cyan:{$prefix}bootgly project <Name> boot@;";
         $Alert->render();

         return false;
      }
      // ? Only ever a project of this kit — never through a symbolic link
      $root = rtrim($this->base, '/');
      $base = "{$root}/";
      $target = "{$root}/{$path}";
      if (is_dir($target) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Project @#cyan:projects/{$path}@; was not found.";
         $Alert->render();

         return false;
      }
      if (KitCommand::contain($root, $target) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Project @#cyan:projects/{$path}@; traverses a symbolic link.";
         $Alert->render();

         return false;
      }
      // ? A symlinked `.git` at this project or any ancestor project would let
      //   `git init` write repository metadata into an arbitrary target
      for ($walk = $target; $walk !== $root && str_starts_with($walk, "{$root}/"); $walk = dirname($walk)) {
         if (is_link("{$walk}/.git") === true) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Project @#cyan:projects/{$path}@; has a symbolic link at @#cyan:.git@;.";
            $Alert->render();

            return false;
         }
      }
      // ? A directory is not a project — booting one would version a folder
      //   nothing can start, and the mistake is invisible (projects/ is ignored)
      if ((glob("{$base}{$path}/*.Project.php") ?: []) === []) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Directory @#cyan:projects/{$path}@; carries no project signature "
            . '(@#cyan:<Name>.Project.php@;).';
         $Alert->render();

         return false;
      }

      // ? The kit must be booted (resources + `.agents/`) before booting a project
      $Alert = new Alert($Output);
      $Kit = $this->Kit ?? new KitCommand;
      if ($Kit->validate($Alert) === false) {
         return false;
      }

      // @ Project agent guide + gitignored physical `.agents/` mirror (consumer kits only)
      $this->equip($base, $path, $Kit, $Alert);

      // @ Version control — commits `AGENTS.md` and `.gitignore`; `.agents/` stays ignored
      $this->track($base, $path, $options);

      // :
      return true;
   }

   /**
    * Equip a project with ignore rules (`/.agents/`, `*.local.md`, `*.override.md`),
    * a physical `.agents/` mirror synced from the kit, and an initial `AGENTS.md`
    * guide (only when absent and only after `.agents/` is both ignored and laid).
    * Skipped in framework/platform checkouts and for nested projects already
    * governed by a parent project's `.git/`.
    */
   private function equip (string $base, string $path, KitCommand $Kit, Alert $Alert): bool
   {
      // ? Author context: never write `.agents/` or `AGENTS.md` into the framework's own projects/
      if (BOOTGLY_ROOT_DIR === BOOTGLY_WORKING_DIR && $base === Projects::CONSUMER_DIR) {
         return true;
      }
      $kit = rtrim(dirname(rtrim($base, '/')), '/');
      foreach (['CONSOLE_ROOT_BASE', 'WEB_ROOT_BASE'] as $root) {
         if (defined($root) === true && realpath((string) constant($root)) === realpath($kit)) {
            return true;
         }
      }

      $root = rtrim($base, '/');
      $target = "{$root}/{$path}";
      if (KitCommand::contain($root, $target) === false || is_dir($target) === false) {
         return false;
      }

      // ? Never proceed when `.git` on this project or an ancestor is a symlink,
      //   and let nested projects governed by a parent project's `.git/` share it
      if (is_link("{$target}/.git") === true) {
         return false;
      }
      for ($parent = dirname($target); $parent !== $root && str_starts_with($parent, "{$root}/"); $parent = dirname($parent)) {
         if (is_link("{$parent}/.git") === true) {
            return false;
         }
         if (is_dir("{$parent}/.git") === true || is_file("{$parent}/.git") === true) {
            return true;
         }
      }

      $tracked = is_dir("{$target}/.git") === true || is_file("{$target}/.git") === true;
      if ($this->shield($root, $target, $tracked) === false) {
         $Alert->Type::Attention->set();
         $Alert->message = 'Agent mirror skipped: could not ignore @#cyan:/.agents/@;.';
         $Alert->render();

         return false;
      }

      if ($Kit->equip($target) === false) {
         $Alert->Type::Attention->set();
         $Alert->message = 'Agent guide skipped: could not equip @#cyan:.agents/@;.';
         $Alert->render();

         return false;
      }

      // @ Place `AGENTS.md` only after `.agents/` is in place so its `@.agents/rules/*` imports resolve
      $guide = "{$target}/AGENTS.md";
      if (file_exists($guide) === false && is_link($guide) === false) {
         if (KitCommand::place(BOOTGLY_ROOT_DIR . 'Bootgly/commands/stubs/project.AGENTS.md', $guide) === true) {
            KitCommand::grant($guide);
         }
      }

      // :
      return true;
   }

   /**
    * Ensure `/.agents/`, `*.local.md` and `*.override.md` are ignored by git:
    * in `.gitignore` for an unversioned project (prior to initial commit), or
    * in `.git/info/exclude` for an already-versioned repository so its tracked
    * `.gitignore` stays clean. Refuses links, hardlinks (`nlink > 1`) and
    * unreadable files so existing ignore rules are never truncated or written
    * through to another path.
    */
   private function shield (string $root, string $target, bool $tracked): bool
   {
      if (KitCommand::contain($root, $target) === false) {
         return false;
      }

      $rules = ['/.agents/', '*.local.md', '*.override.md'];
      $gitignore = "{$target}/.gitignore";

      $content = self::read($gitignore);
      if ($content === false) {
         return false;
      }
      $existing = [];
      if ($content !== null) {
         foreach (explode("\n", $content) as $line) {
            $existing[] = trim($line);
         }
      }
      $missing = [];
      foreach ($rules as $rule) {
         if (in_array($rule, $existing, true) === false) {
            $missing[] = $rule;
         }
      }
      if ($missing === []) {
         return true;
      }

      if ($tracked === false) {
         if ($content === null) {
            if (KitCommand::place(BOOTGLY_ROOT_DIR . 'Bootgly/commands/stubs/project/.gitignore', $gitignore) === false) {
               return false;
            }
            KitCommand::grant($gitignore);

            return true;
         }

         $prefix = $content === '' || str_ends_with($content, "\n") ? '' : "\n";
         $block = $prefix . "# Agent rules and local overrides\n" . implode("\n", $missing) . "\n";

         return self::rewrite($gitignore, $content . $block);
      }

      // @ Already-versioned repo: keep tracked `.gitignore` clean via `.git/info/exclude`
      $git = "{$target}/.git";
      $info = "{$git}/info";
      $exclude = "{$info}/exclude";
      if (is_link($git) === true || is_dir($git) === false || is_link($info) === true || is_link($exclude) === true) {
         return false;
      }
      if (is_dir($info) === false) {
         if (file_exists($info) === true || @mkdir($info, 0755, true) === false) {
            return false;
         }
         KitCommand::grant($info);
      }
      if (KitCommand::contain($target, $info) === false) {
         return false;
      }

      $read = self::read($exclude);
      if ($read === false) {
         return false;
      }
      $current = $read ?? '';
      $excluded = [];
      foreach (explode("\n", $current) as $line) {
         $excluded[] = trim($line);
      }
      $add = [];
      foreach ($missing as $rule) {
         if (in_array($rule, $excluded, true) === false) {
            $add[] = $rule;
         }
      }
      if ($add === []) {
         return true;
      }
      $prefix = $current === '' || str_ends_with($current, "\n") ? '' : "\n";

      return self::rewrite($exclude, $current . $prefix . implode("\n", $add) . "\n");
   }

   /**
    * Read a bounded (<= 512 KiB) regular single-link file with `lstat` +
    * `fopen` + `fstat` dev/ino verification. Returns `null` when the file is
    * absent, `false` on a link, hardlink (`nlink !== 1`), non-regular entry,
    * oversized file, read failure or concurrent swap, or the file contents.
    */
   private static function read (string $path): null|false|string
   {
      $limit = 524288;
      $before = @lstat($path);
      if ($before === false) {
         return null;
      }
      if (($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1 || (int) $before['size'] > $limit) {
         return false;
      }
      $handle = @fopen($path, 'rb');
      if ($handle === false) {
         return false;
      }
      $after = @fstat($handle);
      if ($after === false || ($after['mode'] & 0170000) !== 0100000 || $after['nlink'] !== 1
         || $after['dev'] !== $before['dev'] || $after['ino'] !== $before['ino']
         || (int) $after['size'] > $limit
      ) {
         fclose($handle);

         return false;
      }

      $content = '';
      while (strlen($content) <= $limit) {
         $chunk = @fread($handle, 8192);
         if ($chunk === false) {
            fclose($handle);

            return false;
         }
         if ($chunk === '') {
            break;
         }
         $content .= $chunk;
      }
      fclose($handle);

      // :
      return strlen($content) <= $limit ? $content : false;
   }

   /**
    * Atomically write `$content` to a regular single-link file via an
    * exclusive sibling temporary and `rename()`, never following a symlink or
    * mutating a hardlinked inode in place.
    */
   private static function rewrite (string $path, string $content): bool
   {
      $before = @lstat($path);
      if ($before !== false && (($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1)) {
         return false;
      }

      $directory = dirname($path);
      $name = basename($path);
      $temporary = "{$directory}/.{$name}." . bin2hex(random_bytes(8)) . '.tmp';
      $handle = @fopen($temporary, 'x');
      if ($handle === false) {
         return false;
      }
      $written = @fwrite($handle, $content) === strlen($content);
      $created = @fstat($handle);
      fclose($handle);
      if ($written === false || $created === false) {
         @unlink($temporary);

         return false;
      }

      // ? Re-check destination before swap: never replace a link or newly hardlinked file
      clearstatcache(true, $path);
      $now = @lstat($path);
      if ($before !== false) {
         if ($now === false || ($now['mode'] & 0170000) !== 0100000 || $now['nlink'] !== 1
            || $now['dev'] !== $before['dev'] || $now['ino'] !== $before['ino']
         ) {
            @unlink($temporary);

            return false;
         }
      }
      else if ($now !== false) {
         @unlink($temporary);

         return false;
      }

      $swapped = @rename($temporary, $path);
      if (is_link($temporary) === true || file_exists($temporary) === true) {
         @unlink($temporary);
      }
      if ($swapped === false) {
         return false;
      }

      $entry = @lstat($path);
      $verified = $entry !== false
         && ($entry['mode'] & 0170000) === 0100000 && $entry['nlink'] === 1
         && $entry['dev'] === $created['dev'] && $entry['ino'] === $created['ino'];
      if ($verified === true) {
         KitCommand::grant($path);
      }

      // :
      return $verified;
   }

   /**
    * Start a project by loading and booting its project file.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function start (array $arguments, array $options): bool
   {
      $Output = CLI->Terminal->Output;

      // @ Determine project name
      $projectName = $arguments[0] ?? null;

      // ? Require project name
      if ($projectName === null || $projectName === '') {
         return $this->help(['start']);
      }

      // @ Resolve project directory
      $projectDir = $this->resolve($projectName);
      if ($projectDir === null) {
         return false;
      }

      // ? Validate readiness wait options before loading project code
      $waitPlan = $this->plan($options);
      if ($waitPlan === null) {
         return false;
      }

      // ? No preventive by-name guard here: the port is only known after the
      //   project boot closure runs — the server takes a non-blocking lock on
      //   the port-qualified state files and aborts on a same-port duplicate.

      // @ Slice out the project name from arguments for boot
      $bootArguments = $projectName === $arguments[0] // @phpstan-ignore identical.alwaysTrue
         ? array_slice($arguments, 1)
         : $arguments;

      // @ Load and boot the project file
      $projectFile = $projectDir . basename($projectName) . '.Project.php';
      if (is_file($projectFile) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "No project file found for @#cyan:{$projectName}@;.";
         $Alert->render();

         return false;
      }

      // ! Per-project Composer autoload — before the signature, so its
      //   top-level third-party references resolve
      Projects::load($projectDir);

      $Project = require $projectFile;
      if ($Project instanceof Project === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid project file for @#cyan:{$projectName}@;.";
         $Alert->render();

         return false;
      }

      // @ Wait for configured or explicit dependency targets before enrolling/booting
      if ($this->wait($projectDir, $waitPlan) === false) {
         return false;
      }
      unset($options['wait'], $options['wait-timeout'], $options['no-wait']);

      // @ Console-interface projects get a registry identity (instance = master PID)
      //   so show/stop/logs can address them. WPI projects register their own
      //   port-qualified State inside the server; TUI apps adopt this entry (Input).
      $interfaces = Projects::read()[$projectName]['interfaces'] ?? [];
      if ($interfaces === ['CLI']) {
         $this->enroll($projectName, role: 'cli', projectDir: $projectDir);
      }

      $Project->boot($bootArguments, $options);

      return true;
   }

   /**
    * Register this console process in the instance registry (PID-qualified),
    * tombstoning it on exit — the identity `show`/`stop`/`logs` address — and
    * stamp that PID as the instance of every record this process writes.
    */
   private function enroll (string $projectName, string $role = 'cli', string $projectDir = ''): void
   {
      try {
         $encoded = Projects::encode($projectName);
         $root = $projectDir !== ''
            ? rtrim($projectDir, '/') . '/storage/'
            : (Context::$project === $encoded ? Context::$root : '');
         Context::bind($encoded, $root);

         $ownerPID = posix_getpid();
         $State = new State($encoded, (string) $ownerPID);
         if ($State->lock(LOCK_EX | LOCK_NB) === true) {
            $State->save([
               'master'  => $ownerPID,
               'workers' => [$ownerPID],
               'type'    => 'CLI',
               'role'    => $role,
               'started' => time(),
               'project' => $projectName
            ]);
            // @ Every record from here on carries this instance's registry qualifier
            Record::$qualifier = (string) $ownerPID;
            register_shutdown_function(static function () use ($State, $ownerPID): void {
               // ? Only the registering process cleans — forks inherit this hook
               if (posix_getpid() === $ownerPID) {
                  $State->clean();
               }
            });
         }
      }
      catch (Throwable) {
         // ? Registry identity is best-effort — an unsafe storage dir never blocks a boot
      }
   }

   /**
    * Stop a running project.
    *
    * @param array<string> $arguments
    *
    * @return bool
    */
   public function stop (array $arguments): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Require project name
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['stop']);
      }

      // ? Validate project exists
      if ($this->resolve($projectName) === null) {
         return false;
      }

      // @ Collect all instances to stop
      $instances = $this->scan($projectName);

      // ? Filter by port when given (instance qualifier = port)
      $port = $arguments[1] ?? null;
      if ($port !== null && $port !== '') {
         $instances = array_filter(
            $instances,
            fn (string $instance): bool => $instance === $port,
            ARRAY_FILTER_USE_KEY
         );
      }

      // ! State this account cannot verify is not "not running" — it is an
      //   instance the command cannot act on, and success must not cover it
      $unreachable = $this->audit($projectName);
      if ($port !== null && $port !== '') {
         $unreachable = array_values(array_filter(
            $unreachable,
            fn (string $instance): bool => $instance === $port
         ));
      }

      if (count($instances) === 0) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         if ($unreachable !== []) {
            $list = implode(', ', $this->label($unreachable));
            $Alert->message = "Unverifiable instance(s) @#cyan:{$list}@; — nothing stopped.@.;";
         }
         else {
            $Alert->message = $port !== null && $port !== ''
               ? "Project @#cyan:{$projectName}@; is not running on port @#cyan:{$port}@;.@.;"
               : "Project @#cyan:{$projectName}@; is not running.@.;";
         }
         $Alert->render();
         $this->hint($projectName, 'stop', $port);
         return false;
      }

      $stopped = 0;
      $skipped = [];
      $lingering = [];
      foreach ($instances as $instance => $PIDs) {
         $masterPID = $PIDs['master'];
         // ? Gone or changed hands between the scan and now — a master that
         //   exited by itself IS stopped; only one still alive slipped away
         if ($this->authenticate($projectName, $instance, $masterPID) === false) {
            if (Process::check($masterPID) === false) {
               $stopped++;
            }
            else {
               $skipped[] = (string) $instance;
            }
            continue;
         }

         // @ Send SIGTERM to master
         if (posix_kill($masterPID, SIGTERM) === false) {
            $error = posix_get_last_error();
            // ? EPERM: the daemon lineage belongs to another user (root boot)
            $hint = $error === 1
               ? ' The daemon runs as another user (started as root?) — retry with sudo.'
               : '';
            $reason = posix_strerror($error);
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Verified project instance @#cyan:{$projectName}@; could not be signaled (PID {$masterPID}: {$reason}).{$hint}@.;";
            $Alert->render();
            return false;
         }

         // @ Wait for graceful shutdown (covers default 5 s `$stopTimeout` + 2 s
         //   worker escalation + 1 s headroom, staying below 10 s)
         $elapsed = 0.0;
         while (
            $elapsed < 8.0
            && $this->authenticate($projectName, $instance, $masterPID)
         ) {
            usleep(100000); // 100ms
            $elapsed += 0.1;
         }

         // ! Freeze a non-responsive authenticated master before terminating
         //   its authenticated children. It cannot refork a worker between the
         //   worker signal and the final master kill.
         if ($this->authenticate($projectName, $instance, $masterPID)) {
            if (posix_kill($masterPID, SIGSTOP) === false) {
               $skipped[] = (string) $instance;
               continue;
            }

            // ! The retirees too: workers still draining a recycle
            $current = $this->locate($projectName, $instance !== '' ? $instance : null);
            $workers = $current !== null && $current['master'] === $masterPID
               ? array_merge($current['workers'], $current['retirees'])
               : array_merge($PIDs['workers'], $PIDs['retirees']);

            foreach ($workers as $workerPID) {
               if ($this->authenticate($projectName, $instance, $workerPID, $masterPID)) {
                  posix_kill($workerPID, SIGTERM);
               }
            }
            usleep(100000);
            foreach ($workers as $workerPID) {
               if ($this->authenticate($projectName, $instance, $workerPID, $masterPID)) {
                  posix_kill($workerPID, SIGKILL);
               }
            }

            // @ Force-kill only the same kernel-bound master identity. A reused
            //   numeric PID does not hold the qualified lock and is never hit.
            if (
               $this->authenticate($projectName, $instance, $masterPID)
               && posix_kill($masterPID, SIGKILL) === false
            ) {
               // ? Do not strand a verified service in SIGSTOP if SIGKILL was
               //   denied or failed for an external reason.
               posix_kill($masterPID, SIGCONT);
               $skipped[] = (string) $instance;
               continue;
            }
         }

         // @ The ACME helper never joins the worker pool — a SIGKILLed master
         //   orphans it still holding the HTTP-01 port. Signal it only when
         //   its process title proves it is an ACME helper.
         $lease = $PIDs['AutoTLS'] ?? null;
         $helper = is_array($lease) && is_int($lease['helper'] ?? null) ? $lease['helper'] : 0;
         if ($helper > 1) {
            $cmdline = @file_get_contents("/proc/{$helper}/cmdline");
            if (is_string($cmdline) && str_contains($cmdline, ': ACME helper')) {
               posix_kill($helper, SIGTERM);
            }
            else {
               $helper = 0;
            }
         }

         // ! Success must mean TERMINATED: verify the whole lineage (master,
         //   workers and helper) actually exited instead of trusting signal
         //   dispatch — survivors keep ports bound and break the next start.
         $survivors = array_merge([$masterPID], $PIDs['workers'], $PIDs['retirees'], $helper > 1 ? [$helper] : []);
         $deadline = microtime(true) + 3.0;
         // @@
         while (microtime(true) < $deadline) {
            $survivors = array_values(array_filter(
               $survivors,
               static fn (int $PID): bool => Process::check($PID)
            ));
            if ($survivors === []) {
               break;
            }
            usleep(100000);
         }
         if ($survivors !== []) {
            $list = implode(', ', $survivors);
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Project @#cyan:{$projectName}@; did not fully terminate — surviving PID(s): @#cyan:{$list}@;.@.;";
            $Alert->render();
            return false;
         }

         // @ Tombstone PID/command state. The lock inode is preserved so a
         //   concurrent restart cannot split flock exclusivity across inodes.
         //   Success requires the complete process lineage to release it.
         $cleaned = false;
         $elapsed = 0.0;
         while ($elapsed < 2.0) {
            if ($this->scrub($projectName, $instance, $masterPID)) {
               $cleaned = true;
               break;
            }
            usleep(100000);
            $elapsed += 0.1;
         }
         // ! The lineage is verified gone: this instance IS stopped. A state
         //   that could not be reclaimed in time is reported as such — never
         //   as "not running", which would deny the stop that just happened.
         $stopped++;
         if ($cleaned === false) {
            $lingering[] = (string) $instance;
         }
      }

      // ! Success must cover the whole request. Anything the command could
      //   not act on — state it cannot verify, an instance that slipped away
      //   between the scan and the signal, state it could not reclaim — is
      //   named, and the exit status says the project is not fully stopped.
      if ($stopped === 0 && $unreachable === [] && $skipped === []) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = $port !== null && $port !== ''
            ? "Project @#cyan:{$projectName}@; is not running on port @#cyan:{$port}@;.@.;"
            : "Project @#cyan:{$projectName}@; is not running.@.;";
         $Alert->render();
         $this->hint($projectName, 'stop', $port);
         return false;
      }

      $remarks = [];
      if ($unreachable !== []) {
         $remarks[] = 'unverified ' . implode(', ', $this->label($unreachable));
      }
      if ($skipped !== []) {
         $remarks[] = 'slipped ' . implode(', ', $this->label($skipped));
      }
      if ($lingering !== []) {
         $remarks[] = 'unreclaimed ' . implode(', ', $this->label($lingering));
      }

      $Alert = new Alert($Output);
      if ($remarks === []) {
         $Alert->Type::Success->set();
         $Alert->message = "Project @#cyan:{$projectName}@; stopped.@.;";
         $Alert->render();

         return true;
      }

      $Alert->Type::Failure->set();
      $Alert->message = "Stopped {$stopped}; " . implode('; ', $remarks) . ".@.;";
      $Alert->render();
      if ($unreachable !== []) {
         $this->hint($projectName, 'stop', $port);
      }

      return false;
   }

   /**
    * Show status of a running project.
    *
    * @param array<string> $arguments
    *
    * @return bool
    */
   public function show (array $arguments): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Require project name
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['show']);
      }

      // ? Validate project exists
      if ($this->resolve($projectName) === null) {
         return false;
      }

      $instances = $this->scan($projectName);
      if (count($instances) === 0) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "No running instance found for project @#cyan:{$projectName}@;.@.;";
         $Alert->render();
         $this->hint($projectName, 'show');

         return false;
      }

      foreach ($instances as $instance => $PIDs) {
         // @ Check master
         $masterAlive = $this->authenticate(
            $projectName,
            $instance,
            $PIDs['master'],
         );
         // ? The state document's `status` is discovery data — trust it only
         //   over an authenticated (live) master. A paused server is alive and
         //   holds its lock, so without this it would print as plain running.
         $status = match (true) {
            $masterAlive === false => '@#red:stopped@;',
            ($PIDs['status'] ?? '') === 'Paused' => '@#yellow:paused@;',
            default => '@#green:running@;'
         };

         // @ locate() already retained only workers authenticated as direct
         //   children holding this exact qualified instance lock.
         $workers = $PIDs['workers'];
         $aliveWorkers = count($workers);
         $totalWorkers = count($workers);

         // @ Calculate uptime
         $uptime = '';
         if ($masterAlive) {
            $seconds = time() - $PIDs['started'];
            $hours = intdiv($seconds, 3600);
            $minutes = intdiv($seconds % 3600, 60);
            $secs = $seconds % 60;
            $uptime = "{$hours}h {$minutes}m {$secs}s";
         }

         // @ Build Fieldset content
         $displayName = $instance !== '' ? $projectName . '.' . $instance : $projectName;

         $content = '';
         $content .= '@#Green:' . str_pad('Project', 14) . ' @; ' . $displayName . PHP_EOL;
         $content .= '@#Green:' . str_pad('Type', 14) . ' @; ' . $PIDs['type'] . PHP_EOL;
         $content .= '@#Green:' . str_pad('Status', 14) . ' @; ' . $status . PHP_EOL;
         $content .= '@#Green:' . str_pad('Master PID', 14) . ' @; ' . $PIDs['master'] . PHP_EOL;

         if ($PIDs['type'] === 'WPI' || $PIDs['type'] === 'WPI-Client') {
            $content .= '@#Green:' . str_pad('Workers', 14) . ' @; ' . $aliveWorkers . '/' . $totalWorkers . PHP_EOL;
         }

         if (
            $PIDs['type'] === 'WPI'
            && is_string($PIDs['host'] ?? null)
            && is_int($PIDs['port'] ?? null)
         ) {
            $content .= '@#Green:' . str_pad('Address', 14) . ' @; ' . $PIDs['host'] . ':' . $PIDs['port'] . PHP_EOL;
         }

         if ($uptime !== '') {
            $content .= '@#Green:' . str_pad('Uptime', 14) . ' @; ' . $uptime;
         }

         $content = rtrim($content);

         $Output->write(PHP_EOL);
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#Cyan: Project Status @;';
         $Fieldset->content = $content;
         $Fieldset->render();
      }

      return true;
   }

   /**
    * Hot-reload a running project.
    *
    * @param array<string> $arguments
    *
    * @return bool
    */
   public function reload (array $arguments): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Require project name
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['reload']);
      }

      // ? Validate project exists
      if ($this->resolve($projectName) === null) {
         return false;
      }

      // @ Collect running instances (optionally filtered by port)
      $instances = $this->scan($projectName);

      // ? Filter by port when given (instance qualifier = port)
      $port = $arguments[1] ?? null;
      if ($port !== null && $port !== '') {
         $instances = array_filter(
            $instances,
            fn (string $instance): bool => $instance === $port,
            ARRAY_FILTER_USE_KEY
         );
      }

      $reloaded = 0;
      foreach ($instances as $instance => $PIDs) {
         // ? Only WPI servers and schedule workers trap SIGUSR2 for live reload;
         //   queue supervisors and plain CLI/TUI processes must never receive it
         if ($PIDs['type'] === 'CLI' && ($PIDs['role'] ?? '') !== 'schedule') {
            continue;
         }
         if (
            $this->authenticate($projectName, $instance, $PIDs['master']) === false
            || posix_kill($PIDs['master'], SIGUSR2) === false
         ) {
            continue;
         }

         $reloaded++;
      }

      if ($reloaded === 0) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = $port !== null && $port !== ''
            ? "Project @#cyan:{$projectName}@; is not running on port @#cyan:{$port}@;.@.;"
            : "Project @#cyan:{$projectName}@; is not running.@.;";
         $Alert->render();

         return false;
      }

      $Alert = new Alert($Output);
      $Alert->Type::Success->set();
      $Alert->message = "Reload signal sent to @#cyan:{$reloaded}@; instance(s) of project @#cyan:{$projectName}@;.@.;";
      $Alert->render();

      return true;
   }

   /**
    * Restart a running project (stop then start).
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function restart (array $arguments, array $options): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Require project name
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['restart']);
      }

      // ? Validate project exists
      if ($this->resolve($projectName) === null) {
         return false;
      }

      // @ Collect live instances
      $port = $arguments[1] ?? null;
      if ($port === '') {
         $port = null;
      }
      $live = [];
      foreach ($this->scan($projectName) as $instance => $PIDs) {
         if ($this->authenticate($projectName, $instance, $PIDs['master'])) {
            $live[$instance] = $PIDs;
         }
      }

      // ? An instance this account cannot verify cannot be stopped, so a
      //   restart would leave it running and start a second master beside it
      $unreachable = $this->audit($projectName);
      if ($port !== null) {
         $unreachable = array_values(array_filter(
            $unreachable,
            fn (string $instance): bool => $instance === $port
         ));
      }
      if ($unreachable !== []) {
         $list = implode(', ', $this->label($unreachable));
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Unverifiable instance(s) @#cyan:{$list}@; — restart refused.@.;";
         $Alert->render();
         $this->hint($projectName, 'restart', $port);

         return false;
      }

      // ? Ambiguous target: multiple instances and no port
      if ($port === null && count($live) > 1) {
         $ports = implode(', ', array_map(
            fn (array $PIDs): string => (string) ($PIDs['port'] ?? ''),
            $live
         ));
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Project @#cyan:{$projectName}@; has multiple running instances (ports: {$ports}). Use `project restart {$projectName} <port>`.@.;";
         $Alert->render();

         return false;
      }

      // ! Resolve the target instance to stop and the port to re-bind
      $stopKey = null;
      if ($port !== null) {
         $stopKey = isSet($live[$port]) ? $port : null;
      }
      else if (count($live) === 1) {
         $stopKey = (string) array_key_first($live);
         $port = (string) ($live[$stopKey]['port'] ?? $stopKey);
      }

      // @ Stop the running target instance
      if ($stopKey !== null) {
         $Output->render('@.;@#yellow:Stopping project...@;@.;');
         $this->stop($stopKey === '' ? [$projectName] : [$projectName, $stopKey]);
      }

      // @ Preserve the instance port on the new start
      if ($port !== null) {
         putenv("PORT={$port}");
      }

      // @ Start
      return $this->start([$projectName], $options);
   }

   /**
    * Run project database migrations.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function migrate (array $arguments, array $options): bool
   {
      $Output = CLI->Terminal->Output;

      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['migrate']);
      }

      $projectDir = $this->resolve($projectName);
      if ($projectDir === null) {
         return false;
      }

      $action = $arguments[1] ?? 'status';
      $migrationsPath = $projectDir . 'database/migrations';

      // ? Refuse unexpected options (including dash-led negative counts such as `migrate up -1`)
      $allowedOptions = $action === 'create' ? ['template'] : [];
      if ($this->admit($allowedOptions, $options) === false) {
         return false;
      }

      $previousContext = Context::$project;
      $previousRoot = Context::$root;
      $bound = false;

      try {
         if ($action === 'create') {
            $template = null;
            if (isset($options['template'])) {
               if (is_bool($options['template']) || trim((string) $options['template']) === '') {
                  $Alert = new Alert($Output);
                  $Alert->Type::Failure->set();
                  $Alert->message = 'Option @#cyan:--template@; requires a template name (cache, queues or sessions).@.;';
                  $Alert->render();

                  return false;
               }

               $template = strtolower(trim((string) $options['template']));
            }

            $name = $arguments[2] ?? null;
            if (($name === null || $name === '') && $template !== null) {
               $name = match ($template) {
                  'cache' => 'create_bootgly_cache_table',
                  'queues' => 'create_bootgly_jobs_table',
                  'sessions' => 'create_bootgly_sessions_table',
                  default => $template,
               };
            }

            if ($name === null || $name === '') {
               $Alert = new Alert($Output);
               $Alert->Type::Failure->set();
               $Alert->message = 'Missing required argument: [value] (the migration name).@.;';
               $Alert->render();

               return false;
            }

            $Migrations = new Migrations($migrationsPath);
            $file = $Migrations->create($name, $template);

            $Alert = new Alert($Output);
            $Alert->Type::Success->set();
            $Alert->message = "Migration created: @#cyan:{$file}@;@.;";
            $Alert->render();

            return true;
         }

         if (in_array($action, ['status', 'sync', 'up', 'down'], true) === false) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Invalid migration action: @#cyan:{$action}@;@.;";
            $Alert->render();

            return false;
         }

         if ($action === 'up' && isset($arguments[2])) {
            if (ctype_digit($arguments[2]) === false || (int) $arguments[2] <= 0) {
               $Alert = new Alert($Output);
               $Alert->Type::Failure->set();
               $Alert->message = 'Migration up limit must be a positive step count.@.;';
               $Alert->render();

               return false;
            }
         }

         if ($action === 'down' && (isset($arguments[2]) === false || is_numeric($arguments[2]) === false)) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = 'Migration down requires a numeric step count.@.;';
            $Alert->render();

            return false;
         }

         $Project = $this->open($projectName);
         if ($Project === null) {
            return false;
         }

         $Database = $this->configure($Project);
         if ($Database === null) {
            return false;
         }

         $encoded = Projects::encode($projectName);
         Context::bind($encoded, rtrim($projectDir, '/') . '/storage/');
         $bound = true;

         $lockFile = Context::locate("locks/migrations/{$encoded}.lock");
         $Runner = new MigrationRunner($Database, $migrationsPath, $lockFile);

         if ($action === 'status') {
            $Status = $Runner->report();

            $content = '';
            $content .= '@#Green:' . str_pad('Applied', 12) . ' @; ' . count($Status['applied']) . PHP_EOL;
            $content .= '@#Green:' . str_pad('Local only', 12) . ' @; ' . count($Status['pending']) . PHP_EOL;
            $content .= '@#Green:' . str_pad('DB only', 12) . ' @; ' . count($Status['missing']);

            // ! A migration name is read back from the database too — shown as
            //   text, never obeyed (`clean()`)
            if ($Status['pending'] !== []) {
               $content .= PHP_EOL . '@#Green:' . str_pad('Next', 12) . ' @; ' . $this->clean($Status['pending'][0]);
            }

            if ($Status['missing'] !== []) {
               $content .= PHP_EOL . '@#Green:' . str_pad('Remove', 12) . ' @; ' . $this->clean($Status['missing'][0]);
            }

            $Output->write(PHP_EOL);
            $Fieldset = new Fieldset($Output);
            $Fieldset->title = '@#Cyan: Migration Status @;';
            $Fieldset->content = $content;
            $Fieldset->render();
            $Output->write(PHP_EOL);

            return true;
         }

         if ($action === 'sync') {
            $Status = $Runner->report();

            $content = '';
            $content .= '@#Green:' . str_pad('Applied', 12) . ' @; ' . count($Status['applied']) . PHP_EOL;
            $content .= '@#Green:' . str_pad('Add', 12) . ' @; ' . count($Status['pending']) . PHP_EOL;
            $content .= '@#Green:' . str_pad('Delete', 12) . ' @; ' . count($Status['missing']);

            if ($Status['pending'] !== []) {
               $content .= PHP_EOL . '@#Green:' . str_pad('Add first', 12) . ' @; ' . $this->clean($Status['pending'][0]);
            }

            if ($Status['missing'] !== []) {
               $content .= PHP_EOL . '@#Green:' . str_pad('Delete first', 12) . ' @; ' . $this->clean($Status['missing'][0]);
            }

            $Output->write(PHP_EOL);
            $Fieldset = new Fieldset($Output);
            $Fieldset->title = '@#Cyan: Migration Sync Check @;';
            $Fieldset->content = $content;
            $Fieldset->render();
            $Output->write(PHP_EOL);

            if ($Status['pending'] === [] && $Status['missing'] === []) {
               $Alert = new Alert($Output);
               $Alert->Type::Success->set();
               $Alert->message = 'Migration history is already synchronized.@.;';
               $Alert->render();

               return true;
            }

            if ($this->confirm("Apply migration sync to {$Runner->Repository->table}?") === false) {
               $Alert = new Alert($Output);
               $Alert->Type::Attention->set();
               $Alert->message = 'Migration sync cancelled.@.;';
               $Alert->render();

               return true;
            }

            $Sync = $Runner->sync();

            $content = '';
            $content .= '@#Green:' . str_pad('Added', 12) . ' @; ' . count($Sync['added']) . PHP_EOL;
            $content .= '@#Green:' . str_pad('Deleted', 12) . ' @; ' . count($Sync['deleted']);

            $Output->write(PHP_EOL);
            $Fieldset = new Fieldset($Output);
            $Fieldset->title = '@#Cyan: Migration Sync Applied @;';
            $Fieldset->content = $content;
            $Fieldset->render();
            $Output->write(PHP_EOL);

            return true;
         }

         if ($action === 'up') {
            $limit = isset($arguments[2]) ? (int) $arguments[2] : 0;
            $applied = $Runner->up($limit);

            $Alert = new Alert($Output);
            $Alert->Type::Success->set();
            $Alert->message = 'Migrations applied: @#cyan:' . count($applied) . '@;@.;';
            $Alert->render();

            return true;
         }

         $reverted = $Runner->down((int) $arguments[2]);

         $Alert = new Alert($Output);
         $Alert->Type::Success->set();
         $Alert->message = 'Migrations reverted: @#cyan:' . count($reverted) . '@;@.;';
         $Alert->render();

         return true;
      }
      catch (Throwable $Throwable) {
         // ! A driver's message may quote credentials or database contents — redact URIs then clean
         $message = $this->clean(URI::redact($Throwable->getMessage()), breaks: true);
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "{$message}@.;";
         $Alert->render();
         if (defined('STDERR') && is_resource(STDERR)) {
            $detail = Controls::escape(mb_scrub(URI::redact($Throwable->getMessage()), 'UTF-8'));
            @fwrite(STDERR, "[project.migrate] {$detail}" . PHP_EOL);
         }

         return false;
      }
      finally {
         if ($bound) {
            Context::bind($previousContext, $previousRoot);
         }
      }
   }

   /**
    * Run project database seeders.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function seed (array $arguments, array $options): bool
   {
      $Output = CLI->Terminal->Output;

      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['seed']);
      }

      $projectDir = $this->resolve($projectName);
      if ($projectDir === null) {
         return false;
      }

      $action = $arguments[1] ?? 'list';
      $seedersPath = "{$projectDir}database/seeders";
      $Seeders = new Seeders($seedersPath);

      try {
         if ($action === 'create') {
            $name = $arguments[2] ?? null;
            if ($name === null || $name === '') {
               $Alert = new Alert($Output);
               $Alert->Type::Failure->set();
               $Alert->message = 'Missing required argument: [value] (the seeder name).@.;';
               $Alert->render();

               return false;
            }

            $file = $Seeders->create($name);

            $Alert = new Alert($Output);
            $Alert->Type::Success->set();
            $Alert->message = "Seeder created: @#cyan:{$file}@;@.;";
            $Alert->render();

            return true;
         }

         if ($action === 'list') {
            $files = $Seeders->discover();

            $content = '';
            $content .= '@#Green:' . str_pad('Count', 12) . ' @; ' . count($files);

            foreach (array_keys($files) as $name) {
               $content .= PHP_EOL . '@#Green:' . str_pad('Seeder', 12) . ' @; ' . $name;
            }

            $Output->write(PHP_EOL);
            $Fieldset = new Fieldset($Output);
            $Fieldset->title = '@#Cyan: Seeder List @;';
            $Fieldset->content = $content;
            $Fieldset->render();
            $Output->write(PHP_EOL);

            return true;
         }

         if ($action === 'run') {
            $Project = $this->open($projectName);
            if ($Project === null) {
               return false;
            }

            $Database = $this->configure($Project);
            if ($Database === null) {
               return false;
            }

            $encoded = Projects::encode($projectName);
            $previousContext = Context::$project;
            $previousRoot = Context::$root;
            Context::bind($encoded, rtrim($projectDir, '/') . '/storage/');
            try {
               $lockFile = Context::locate("locks/seeders/{$encoded}.lock");
               $Runner = new SeedRunner($Database, $seedersPath, $lockFile);
               $name = $arguments[2] ?? null;

               if (isset($options['dry-run'])) {
                  $Preview = $Runner->preview($name === '' ? null : $name);

                  $content = '';
                  $content .= '@#Green:' . str_pad('Seeders', 12) . ' @; ' . count($Preview);

                  foreach ($Preview as $seeder => $queries) {
                     $content .= PHP_EOL . '@#Green:' . str_pad('Seeder', 12) . " @; {$seeder}";

                     if ($queries === []) {
                        $content .= PHP_EOL . '@#Green:' . str_pad('SQL', 12) . ' @; (none)';
                        continue;
                     }

                     foreach ($queries as $index => $query) {
                        $number = $index + 1;
                        $content .= PHP_EOL . '@#Green:' . str_pad("SQL {$number}", 12) . " @; {$query['sql']}";

                        if ($query['parameters'] !== []) {
                           $parameters = json_encode($query['parameters']) ?: '[]';
                           $content .= PHP_EOL . '@#Green:' . str_pad('Parameters', 12) . " @; {$parameters}";
                        }
                     }
                  }

                  $Output->write(PHP_EOL);
                  $Fieldset = new Fieldset($Output);
                  $Fieldset->title = '@#Cyan: Seeder Dry Run @;';
                  $Fieldset->content = $content;
                  $Fieldset->render();
                  $Output->write(PHP_EOL);

                  $Alert = new Alert($Output);
                  $Alert->Type::Attention->set();
                  $Alert->message = 'Dry run only; seeder closures ran, returned SQL was not executed.@.;';
                  $Alert->render();

                  return true;
               }

               $ran = $Runner->run($name === '' ? null : $name);

               $Alert = new Alert($Output);
               $Alert->Type::Success->set();
               $Alert->message = 'Seeders run: @#cyan:' . count($ran) . '@;@.;';
               $Alert->render();

               return true;
            }
            finally {
               Context::bind($previousContext, $previousRoot);
            }
         }
      }
      catch (Throwable $Throwable) {
         // ! A driver's message may quote credentials or database contents — redact URIs then clean
         $message = $this->clean(URI::redact($Throwable->getMessage()), breaks: true);
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "{$message}@.;";
         $Alert->render();
         if (defined('STDERR') && is_resource(STDERR)) {
            $detail = Controls::escape(mb_scrub(URI::redact($Throwable->getMessage()), 'UTF-8'));
            @fwrite(STDERR, "[project.seed] {$detail}" . PHP_EOL);
         }

         return false;
      }

      $Alert = new Alert($Output);
      $Alert->Type::Failure->set();
      $Alert->message = "Invalid seeder action: @#cyan:{$action}@;@.;";
      $Alert->render();

      return false;
   }

   /**
    * Parse proto3 schemas and generate PHP messages & gRPC stubs for one project.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function compile (array $arguments, array $options): bool
   {
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['proto']);
      }

      $projectDir = $this->resolve($projectName);
      if ($projectDir === null) {
         return false;
      }

      // ? Enforce symlink-free project containment under the resolved `projects/` base
      $workingBase = rtrim(BOOTGLY_WORKING_DIR . 'projects', '/');
      $rootBase = rtrim(BOOTGLY_ROOT_DIR . 'projects', '/');
      $projectPath = rtrim($projectDir, '/');
      $fromWorking = str_starts_with($projectPath, "{$workingBase}/");
      $projectsBase = $fromWorking ? $workingBase : $rootBase;

      if (KitCommand::contain($projectsBase, $projectPath) === false) {
         $Output = CLI->Terminal->Output;
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = 'Project @#cyan:projects/' . $this->clean($projectName) . '@; traverses a symbolic link.';
         $Alert->render();

         return false;
      }

      $readOnly = $fromWorking === false && BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR;

      $Proto = new Proto(
         $projectName,
         $projectDir,
         $this->clean(...),
         $this->admit(...),
         $readOnly,
      );

      // :
      return $Proto->execute(array_slice($arguments, 1), $options);
   }

   /**
    * View and follow one project's logs — the project-scoped face of `bootgly logs`.
    *
    * Addressed by NAME, never by port: a console project has no port, and a server's
    * port (or a console master PID) is the `--instance` qualifier — a record filter on
    * both lanes and, with -f, the live-tap tiebreaker when several instances are live.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function logs (array $arguments, array $options): bool
   {
      // ? Refuse flags this subcommand does not implement
      if ($this->admit(['follow', 'f', 'instance', 'channel', 'level', 'since', 'json'], $options) === false) {
         return false;
      }

      // ? Require project name
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['logs']);
      }

      // ? Only registered, resolvable projects
      if ($this->resolve($projectName) === null) {
         return false;
      }

      // : One implementation — the kit `logs` command, project-scoped
      $options['project'] = $projectName;
      return CLI->Commands->find('logs')?->run([], $options) ?? false;
   }

   /**
    * Run a project's cron-style scheduled jobs — the project-scoped face of
    * `bootgly schedule`.
    *
    * Mounts the project environment (BOOTGLY_PROJECT, configs, catalogs,
    * autoload) WITHOUT running its boot entry, so the existing ScheduleCommand
    * resolves `<project>/schedule.php` — a WPI project's server never starts.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function schedule (array $arguments, array $options): bool
   {
      // ? Refuse flags this subcommand does not implement
      $action = $arguments[1] ?? null;
      $allowed = $action === 'run'
         ? ['wait', 'wait-timeout', 'no-wait']
         : [];
      if ($this->admit($allowed, $options) === false) {
         return false;
      }

      // ? Require project name and action
      $projectName = $arguments[0] ?? null;
      if (
         $projectName === null || $projectName === ''
         || ($action !== 'run' && $action !== 'list')
      ) {
         return $this->help(['schedule']);
      }

      $waitPlan = null;
      if ($action === 'run') {
         $waitPlan = $this->plan($options);
         if ($waitPlan === null) {
            return false;
         }
      }

      // @ Mount the project environment (no boot entry — no server)
      $Project = $this->open($projectName);
      if ($Project === null) {
         return false;
      }
      if ($action === 'run' && $this->wait($Project->path, $waitPlan) === false) {
         return false;
      }
      unset($options['wait'], $options['wait-timeout'], $options['no-wait']);
      $Project->mount();

      // @ The worker is a long-lived console process: give it the registry
      //   identity `show`/`stop`/`logs` address (PID-qualified, like `start`)
      if ($action === 'run') {
         $this->enroll($projectName, role: 'schedule');
      }

      // : One implementation — the kit `schedule` command, project-mounted
      return CLI->Commands->find('schedule')?->run([$action], $options) ?? false;
   }

   /**
    * Run or list a project's queue workers — the project-scoped face of
    * `bootgly queue`.
    *
    * Mounts the project environment (`BOOTGLY_PROJECT`, `ABI\Context`,
    * configs, catalogs, autoload) WITHOUT running its boot entry, so
    * `QueueCommand` resolves `<project>/queues.php` and project-isolated
    * queue storage — a WPI project's server never starts.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function queue (array $arguments, array $options): bool
   {
      // ? Refuse flags this subcommand/action does not implement before mounting
      $action = $arguments[1] ?? null;
      $allowed = $action === 'list'
         ? []
         : ['workers', 'memory', 'stop-when-empty', 'drain', 'sleep', 'wait', 'wait-timeout', 'no-wait'];
      if ($this->admit($allowed, $options) === false) {
         return false;
      }

      // ? Require project name and action
      $projectName = $arguments[0] ?? null;
      if (
         $projectName === null || $projectName === ''
         || ($action !== 'run' && $action !== 'list')
      ) {
         return $this->help(['queue']);
      }

      $waitPlan = null;
      if ($action === 'run') {
         $waitPlan = $this->plan($options);
         if ($waitPlan === null) {
            return false;
         }
      }

      // @ Mount the project environment (no boot entry — no server)
      $Project = $this->open($projectName);
      if ($Project === null) {
         return false;
      }
      if ($action === 'run' && $this->wait($Project->path, $waitPlan) === false) {
         return false;
      }
      unset($options['wait'], $options['wait-timeout'], $options['no-wait']);
      $Project->mount();

      // @ The worker supervisor is a long-lived console process: give it the
      //   registry identity `show`/`stop`/`logs` address (PID-qualified, like `schedule`)
      if ($action === 'run') {
         $this->enroll($projectName, role: 'queue');
      }

      $queueArguments = [$action];
      if ($action === 'run' && isSet($arguments[2]) && $arguments[2] !== '') {
         $queueArguments[] = $arguments[2];
      }

      // : One implementation — the kit `queue` command, project-mounted
      return CLI->Commands->find('queue')?->run($queueArguments, $options) ?? false;
   }

   /**
    * `startup` — install the OS service that boots the project at startup,
    * the `pm2 startup` of one project. systemd only, for now: a machine booted
    * by anything else is named and refused, with the command a hand-written
    * service must run.
    *
    * The unit runs `project <Name> start -f` — foreground, so `Type=simple`
    * holds the process and the journal keeps its output — as `--user` (the
    * current account by default) from this kit, restarted on failure; a
    * project carrying `schedule.php` or `queues.php` gets dedicated worker
    * units too. Root installs under /etc/systemd/system and, with `--now`,
    * enables and starts right away. Anyone else gets the units staged under
    * `projects/<Name>/storage/systemd/` and the exact commands that install
    * them.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function install (array $arguments, array $options): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Refuse before anything is written
      if ($this->admit(['user', 'now', 'wait', 'wait-timeout', 'no-wait'], $options) === false) {
         return false;
      }

      // ? Require project name
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['startup']);
      }

      // ? Validate project exists
      $projectDir = $this->resolve($projectName);
      if ($projectDir === null) {
         return false;
      }

      // ? Validate readiness wait options before composing or staging units
      $waitPlan = $this->plan($options);
      if ($waitPlan === null) {
         return false;
      }

      // ? `--now` is a switch, never a value
      if (isSet($options['now']) === true && $options['now'] !== true) {
         $Output->render('@#red:Invalid --now value.@; It takes no value: pass @#cyan:--now@; alone.@.;');

         return false;
      }

      // ! Service account — the current one unless `--user` names another
      $user = $options['user'] ?? null;
      if ($user !== null && (is_string($user) === false || $user === '')) {
         // ? A bare `--user` is refused, not ignored
         $Output->render('@#red:Invalid --user value.@; Pass the account: --user=<name>.@.;');

         return false;
      }
      $User = new User;
      if ($user === null) {
         // ! Under sudo the invoking account owns the service, not root — an
         //   environment variable only root's caller could have set honestly
         $invoker = posix_geteuid() === 0 ? (string) getenv('SUDO_USER') : '';
         $user = $invoker !== '' && $User->info($invoker) !== false ? $invoker : $User->current;
      }
      if ($user === '' || $User->info($user) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Unknown user @#cyan:{$user}@;.";
         $Alert->render();
         $Output->render('The service must run as an existing account: @#cyan:--user=<name>@;.@.;');

         return false;
      }
      // ? Only a machine booted by systemd is managed
      if ($this->verify($projectName) === false) {
         return false;
      }

      // ? The unit runs this very interpreter, by absolute path
      if (str_starts_with(PHP_BINARY, '/') === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = 'This PHP build reports no absolute binary path — nothing a unit could run.';
         $Alert->render();

         return false;
      }

      // ! Units — the server, schedule worker, and queue worker when present
      $Services = $this->compose($projectName, $projectDir, $user, wait: $waitPlan);
      if ($Services === []) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Nothing to boot at startup: @#cyan:{$projectName}@; is a console project without a schedule.php or queues.php.";
         $Alert->render();

         return false;
      }
      $units = implode(' ', array_map(static fn (Service $Service): string => $Service->unit, $Services));
      if ($user === 'root') {
         foreach ($Services as $Service) {
            $Output->render(match (true) {
               str_ends_with($Service->name, '.schedule') => '@#yellow:Warning:@; the schedule worker runs as @#cyan:root@; and never demotes — pass @#cyan:--user=<name>@;.@.;',
               str_ends_with($Service->name, '.queue') => '@#yellow:Warning:@; the queue worker runs as @#cyan:root@; and never demotes — pass @#cyan:--user=<name>@;.@.;',
               default => '@#yellow:Note:@; the server runs as @#cyan:root@; — it demotes itself to the @#cyan:user@;/@#cyan:group@; of its own configure().@.;',
            });
         }
      }

      // ? The server unit holds the process with `start -f`: a project file
      //   that never maps `-f` to the foreground mode detaches and exits 0,
      //   which systemd reads as "done", not "failed"
      $projectFile = $projectDir . basename($projectName) . '.Project.php';
      $interfaces = Projects::read()[$projectName]['interfaces'] ?? [];
      if (
         in_array('WPI', $interfaces, true) === true
         && str_contains((string) @file_get_contents($projectFile), 'Foreground') === false
      ) {
         $Output->render("@#yellow:Warning:@; @#cyan:projects/{$projectName}@; does not seem to map @#cyan:-f@; to @#cyan:Modes::Foreground@; — under systemd the server must stay in the foreground, as the shipped project files do.@.;");
      }

      // ? A unit of the same name stamped by another project or kit is a
      //   collision, never an upgrade — refused before anything is staged or written
      foreach ($Services as $Service) {
         if ($Service->owned === true) {
            continue;
         }
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "@#cyan:{$Service->unit}@; is not this project's to write.";
         $Alert->render();
         $Output->render($this->describe($Service));

         return false;
      }

      // ? A unit that cannot be written as given — a storage directory from the
      //   environment whose path a unit line cannot carry — is refused by name,
      //   before anything is staged or written
      try {
         foreach ($Services as $Service) {
            $Service->render();
         }
      }
      catch (InvalidArgumentException $Unwritable) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = $Unwritable->getMessage();
         $Alert->render();

         return false;
      }

      // ! What is already running — a rewritten unit reaches it only through a
      //   restart, and an instance started by hand holds the port and the state
      //   record the unit would claim (per unit and role: WPI against the server
      //   unit, schedule against `.schedule`, queue against `.queue`)
      $now = isSet($options['now']);
      $running = [];
      foreach ($Services as $Service) {
         $running[$Service->unit] = $Service->installed && $Service->inspect()['active'] === 'active';
      }
      $activeUnits = array_keys(array_filter($running));
      $conflicts = [];
      $instances = $this->scan($projectName);
      foreach ($Services as $Service) {
         if ($running[$Service->unit] === true) {
            continue;
         }
         $expectedRole = match (true) {
            str_ends_with($Service->name, '.schedule') => 'schedule',
            str_ends_with($Service->name, '.queue') => 'queue',
            default => null,
         };
         foreach ($instances as $qualifier => $data) {
            if ($expectedRole === null) {
               if ($data['type'] === 'WPI') {
                  $conflicts[$Service->unit] = (string) $qualifier;
               }
               continue;
            }
            if ($data['type'] !== 'CLI') {
               continue;
            }
            $role = $data['role'] ?? '';
            if ($role === $expectedRole) {
               $conflicts[$Service->unit] = (string) $qualifier;
               continue;
            }
            // ? Legacy pre-role CLI state can only conflict with `.schedule`,
            //   and never when another active unit of this project owns its PID
            if ($expectedRole === 'schedule' && $role === '') {
               $cgroup = (string) @file_get_contents("/proc/{$data['master']}/cgroup");
               $ownedElsewhere = false;
               foreach ($activeUnits as $activeUnit) {
                  if (preg_match('#/' . preg_quote($activeUnit, '#') . '(?:/|\R|$)#', $cgroup) === 1) {
                     $ownedElsewhere = true;
                     break;
                  }
               }
               if ($ownedElsewhere === false) {
                  $conflicts[$Service->unit] = (string) $qualifier;
               }
            }
         }
      }

      // ? Anyone but root gets the units staged and the commands that install them
      if (posix_geteuid() !== 0) {
         // ! The staging directory is scoped per project and belongs to this account
         //   alone: root will copy out of it, so a link on any ancestor, a foreign
         //   owner, or a mode others can enter/write is refused, never followed.
         //   Scoping under `projects/<Name>/storage/systemd/` lets distinct non-root users
         //   in the same kit stage their own projects without fighting over one dir;
         //   when an ancestor above the project dir is untrusted (e.g. non-sticky
         //   group-writable `/var/www` or foreign-owned project parent/storage), fall back to a
         //   verified 0700 directory under root-owned sticky `sys_get_temp_dir()`.
         $EUID = posix_geteuid();
         $encoded = Projects::encode($projectName);
         $previousContext = Context::$project;
         $previousRoot = Context::$root;
         Context::bind($encoded, rtrim($projectDir, '/') . '/storage/');
         $ready = false;
         $prepareReason = '';
         try {
            // ! Ancestors: <parent>/<Name>/storage/systemd
            $stagingDir = rtrim(Context::locate('systemd'), '/');
            $projectStorage = dirname($stagingDir);
            $projects = dirname($projectStorage);
            $storage = dirname($projects);
            $staging = "{$stagingDir}/";

            // ? Explicit symlinks along the project staging path are refused outright
            $explicitLink = is_link($storage) === true
               || is_link($projects) === true
               || is_link($projectStorage) === true
               || is_link($stagingDir) === true;

            // ? An existing leaf directory with unsafe ownership/mode is refused outright
            $existingLeaf = $explicitLink === false ? @lstat($stagingDir) : false;
            $unsafeLeaf = is_array($existingLeaf) === true
               && (
                  ((int) $existingLeaf['mode'] & 0170000) !== 0040000
                  || (int) $existingLeaf['uid'] !== $EUID
                  || ((int) $existingLeaf['mode'] & 0077) !== 0
               );

            if ($explicitLink === false && $unsafeLeaf === false) {
               if (is_dir($storage) === false && $this->trust($storage) === true) {
                  @mkdir($storage, 0755, true);
               }
               if (
                  is_dir($storage) === true
                  && $this->trust("{$storage}/_") === true
               ) {
                  $prepared = Context::prepare($stagingDir);
                  if ($prepared === false) {
                     $prepareReason = Context::$reason;
                  }
                  if ($prepared === true && $this->trust($stagingDir) === true) {
                     if (@lstat($stagingDir) === false) {
                        $previousMask = umask(0077);
                        try {
                           @mkdir($stagingDir, 0700);
                        }
                        finally {
                           umask($previousMask);
                        }
                     }
                     clearstatcache(true, $stagingDir);
                     $stat = @lstat($stagingDir);
                     $ready = is_array($stat) === true
                        && ((int) $stat['mode'] & 0170000) === 0040000
                        && (int) $stat['uid'] === $EUID
                        && ((int) $stat['mode'] & 0077) === 0
                        && $this->trust($stagingDir) === true;
                  }
               }

               // ? Primary path failed due to untrusted/unwritable ancestors: fall back
               //   to a verified 0700 directory under root-owned sticky sys_get_temp_dir() or /tmp
               if ($ready === false) {
                  $rootState = @lstat('/');
                  $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;
                  $digest = substr(hash('sha256', Context::identify()), 0, 16);
                  $tempCandidates = [];
                  foreach ([sys_get_temp_dir(), '/tmp'] as $candidate) {
                     $normalized = rtrim($candidate, '/');
                     if ($normalized === '') {
                        $normalized = '/';
                     }
                     if (in_array($normalized, $tempCandidates, true) === false) {
                        $tempCandidates[] = $normalized;
                     }
                  }

                  foreach ($tempCandidates as $tempRoot) {
                     $tempRootState = is_link($tempRoot) === false ? @lstat($tempRoot) : false;
                     $tempMode = is_array($tempRootState) ? (int) $tempRootState['mode'] : 0;
                     $tempOwner = is_array($tempRootState) ? (int) $tempRootState['uid'] : -1;
                     $tempOwn = $tempOwner === $EUID && ($tempMode & 0022) === 0;
                     $tempShared = in_array($tempOwner, [0, $rootUID], true) === true && ($tempMode & 01000) !== 0;
                     $tempTrusted = is_array($tempRootState) === true
                        && ($tempMode & 0170000) === 0040000
                        && ($tempOwn === true || $tempShared === true)
                        && $this->trust("{$tempRoot}/_") === true;

                     if ($tempTrusted === false) {
                        continue;
                     }

                     $userTemp = "{$tempRoot}/bootgly-{$EUID}";
                     $fallbackDir = "{$userTemp}/systemd-{$digest}";

                     $previousMask = umask(0077);
                     try {
                        if (is_link($userTemp) === false && @lstat($userTemp) === false) {
                           @mkdir($userTemp, 0700);
                        }
                        clearstatcache(true, $userTemp);
                        $userTempState = is_link($userTemp) === false ? @lstat($userTemp) : false;
                        $userTempOk = is_array($userTempState) === true
                           && ((int) $userTempState['mode'] & 0170000) === 0040000
                           && (int) $userTempState['uid'] === $EUID
                           && ((int) $userTempState['mode'] & 0077) === 0;

                        if ($userTempOk === true && is_link($fallbackDir) === false && @lstat($fallbackDir) === false) {
                           @mkdir($fallbackDir, 0700);
                        }
                     }
                     finally {
                        umask($previousMask);
                     }

                     clearstatcache(true, $fallbackDir);
                     $fallbackState = is_link($fallbackDir) === false ? @lstat($fallbackDir) : false;
                     if (
                        is_array($fallbackState) === true
                        && ((int) $fallbackState['mode'] & 0170000) === 0040000
                        && (int) $fallbackState['uid'] === $EUID
                        && ((int) $fallbackState['mode'] & 0077) === 0
                        && $this->trust($fallbackDir) === true
                     ) {
                        $stagingDir = $fallbackDir;
                        $staging = "{$fallbackDir}/";
                        $ready = true;
                        break;
                     }
                  }
               }
            }
         }
         finally {
            Context::bind($previousContext, $previousRoot);
         }

         if ($ready === false) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Refusing to stage into @#cyan:{$staging}@;.";
            $Alert->render();
            if ($prepareReason !== '') {
               $Output->render('Reason: ' . $this->clean($prepareReason) . '@.;');
            }
            $Output->render('It must be a directory of this account that nobody else can enter, under a @#cyan:storage@; that is not a link — root installs out of it.@.;');

            return false;
         }

         $files = [];
         $previousMask = umask(0077);
         try {
            foreach ($Services as $Service) {
               $file = $staging . $Service->unit;
               if (is_link($file) === true || @file_put_contents($file, $Service->render()) === false) {
                  $Alert = new Alert($Output);
                  $Alert->Type::Failure->set();
                  $Alert->message = "Could not write @#cyan:{$file}@;.";
                  $Alert->render();

                  return false;
               }
               // ! The staged unit is the caller's alone until root installs it
               @chmod($file, 0600);
               $files[] = escapeshellarg($file);
               $Output->render("@#green:Generated@; @#cyan:{$file}@;@.;");
            }
         }
         finally {
            umask($previousMask);
         }

         $Output->render('@#yellow:Warning:@; installing under @#cyan:/etc/systemd/system@; needs root — the units were staged instead.@.;');
         foreach ($conflicts as $unit => $qualifier) {
            $prefix = KitCommand::suggest();
            $Output->render("@#yellow:Warning:@; @#cyan:{$projectName}@; is already running by hand (instance @#cyan:{$qualifier}@;) — stop it with @#Blue:{$prefix}bootgly project {$projectName} stop@; before starting @#cyan:{$unit}@;.@.;");
         }
         $Output->render(
            '@#Green:Install:@; @#Blue:sudo install -m 0644 -o root -g root ' . implode(' ', $files) . ' ' . Service::$directory
            . ' && sudo systemctl daemon-reload && sudo systemctl enable ' . ($now === true ? '--now ' : '') . "{$units}@;@.;"
         );

         return false;
      }

      // ? With `--now` a hand-started instance would be fought for its port and
      //   its state record: refused up front
      if ($now === true && $conflicts !== []) {
         $unit = array_key_first($conflicts);
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "@#cyan:{$projectName}@; is already running (instance @#cyan:{$conflicts[$unit]}@;).";
         $Alert->render();
         $prefix = KitCommand::suggest();
         $Output->render("Stop the hand-started instance first — @#Blue:{$prefix}bootgly project {$projectName} stop@; — then let systemd own it.@.;");

         return false;
      }

      // @ Install — every unit, then one reload, even when one of them failed
      $installed = true;
      foreach ($Services as $Service) {
         if ($Service->install() === false) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Could not write @#cyan:{$Service->file}@;.";
            $Alert->render();
            $installed = false;

            continue;
         }
         $Output->render("@#green:Installed@; @#cyan:{$Service->file}@;@.;");
      }
      if (Service::reload() === false) {
         $Output->render('@#yellow:Note:@; @#cyan:systemctl daemon-reload@; failed — run it yourself before enabling.@.;');
      }
      // ?
      if ($installed === false) {
         $Output->render('@#yellow:Note:@; the units that were written stay under @#cyan:' . Service::$directory . '@;, not enabled — fix the cause and run @#cyan:startup@; again, or @#cyan:unstartup@; to remove them.@.;');

         return false;
      }

      // @ Enable at boot — that is what `startup` promises; `--now` also starts
      foreach ($Services as $Service) {
         if ($Service->enable(now: $now) === false) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Could not enable @#cyan:{$Service->unit}@; — see @#cyan:systemctl status {$Service->unit}@;.";
            $Alert->render();

            return false;
         }
         // ? A service already running keeps the previous unit until restarted
         if ($running[$Service->unit] === true) {
            if ($Service->restart() === false) {
               $Output->render("@#yellow:Note:@; could not restart @#cyan:{$Service->unit}@; — the running service still follows the previous unit.@.;");
            }
            else {
               $Output->render("@#green:Restarted@; @#cyan:{$Service->unit}@;@.;");
            }
         }
         // ?
         if ($now === false && $running[$Service->unit] === false) {
            $Output->render("@#green:Enabled@; @#cyan:{$Service->unit}@;@.;");

            continue;
         }
         // ! `start` returns once the process is forked, not once it works:
         //   a port already taken exits the master a moment later
         usleep(1500000);
         $state = $Service->inspect();
         if ($state['active'] !== 'active') {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Started, but @#cyan:{$state['active']}@;: @#cyan:{$Service->unit}@;";
            $Alert->render();
            $Output->render("See @#cyan:journalctl -u {$Service->unit}@; — a port already taken by a hand-started instance is the usual cause.@.;");

            return false;
         }
         $Output->render("@#green:Enabled and started@; @#cyan:{$Service->unit}@;@.;");
      }
      $stopped = implode(' ', array_keys(array_filter($running, static fn (bool $active): bool => $active === false)));
      if ($now === false && $stopped !== '') {
         $Output->render("@#Green:Tip:@; start now with @#Blue:systemctl start {$stopped}@;.@.;");
      }

      $Alert = new Alert($Output);
      $Alert->Type::Success->set();
      $Alert->message = "Project @#cyan:{$projectName}@; boots at startup.";
      $Alert->render();

      // :
      return true;
   }

   /**
    * `unstartup` — remove the OS service `startup` installed, the
    * `pm2 unstartup` of one project: disabled and stopped first, the unit files deleted, systemd
    * reloaded. Root only; anyone else gets the commands.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function uninstall (array $arguments, array $options): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Refuse before anything is touched
      if ($this->admit([], $options) === false) {
         return false;
      }

      // ? Require project name
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['unstartup']);
      }

      // ? A unit outlives its project: a path-safe name is enough to manage it
      $projectDir = $this->find($projectName);
      if ($projectDir === null) {
         return false;
      }

      // ? Only a machine booted by systemd is managed
      if ($this->verify($projectName) === false) {
         return false;
      }

      // ! What an earlier install left, whatever the project carries today
      $skipped = false;
      $Services = array_filter(
         $this->compose($projectName, $projectDir, '', every: true),
         function (Service $Service) use ($Output, &$skipped): bool {
            // ? A unit that is not this project's to remove is named and left alone
            if ($Service->installed === true && $Service->owned === false) {
               $Output->render("@#yellow:Note:@; @#cyan:{$Service->unit}@; left alone: " . $this->describe($Service));
               $skipped = true;

               return false;
            }

            return $Service->installed;
         }
      );
      if ($Services === []) {
         if ($skipped === false) {
            $Output->render("@#yellow:Note:@; no service is installed for @#cyan:{$projectName}@;.@.;");
         }

         // :
         return $skipped === false;
      }
      $units = implode(' ', array_map(static fn (Service $Service): string => $Service->unit, $Services));
      $files = implode(' ', array_map(static fn (Service $Service): string => escapeshellarg($Service->file), $Services));

      // ? Anyone but root gets the commands
      if (posix_geteuid() !== 0) {
         $Output->render('@#yellow:Warning:@; removing from @#cyan:/etc/systemd/system@; needs root.@.;');
         $Output->render(
            "@#Green:Remove:@; @#Blue:sudo systemctl disable --now {$units} && sudo rm {$files} && sudo systemctl daemon-reload@;@.;"
         );

         return false;
      }

      // @ Disable, stop and remove
      foreach ($Services as $Service) {
         if ($Service->disable(now: true) === false) {
            $Output->render("@#yellow:Note:@; could not disable @#cyan:{$Service->unit}@; — see @#cyan:systemctl status {$Service->unit}@;.@.;");
         }
         if ($Service->uninstall() === false) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = "Could not remove @#cyan:{$Service->file}@;.";
            $Alert->render();

            return false;
         }
         $Output->render("@#green:Removed@; @#cyan:{$Service->file}@;@.;");
      }
      if (Service::reload() === false) {
         $Output->render('@#yellow:Note:@; @#cyan:systemctl daemon-reload@; failed — run it yourself.@.;');
      }

      $Alert = new Alert($Output);
      $Alert->Type::Success->set();
      $Alert->message = "Project @#cyan:{$projectName}@; no longer boots at startup.";
      $Alert->render();

      // :
      return true;
   }

   /**
    * `status` — show the OS service of a project as systemd sees it: installed where,
    * enabled at boot, active now. The instances themselves are `show`'s.
    *
    * @param array<string> $arguments
    * @param array<string, bool|int|string> $options
    *
    * @return bool
    */
   public function inspect (array $arguments, array $options): bool
   {
      $Output = CLI->Terminal->Output;

      // ?
      if ($this->admit([], $options) === false) {
         return false;
      }

      // ? Require project name
      $projectName = $arguments[0] ?? null;
      if ($projectName === null || $projectName === '') {
         return $this->help(['status']);
      }

      // ? A unit outlives its project: a path-safe name is enough to manage it
      $projectDir = $this->find($projectName);
      if ($projectDir === null) {
         return false;
      }

      // ? Only a machine booted by systemd is managed
      if ($this->verify($projectName) === false) {
         return false;
      }

      // @ One Fieldset per installed unit
      $installed = false;
      $skipped = false;
      foreach ($this->compose($projectName, $projectDir, '', every: true) as $Service) {
         if ($Service->installed === false) {
            continue;
         }
         // ? A unit that is not this project's to show is named and skipped
         if ($Service->owned === false) {
            $Output->render("@.;@#yellow:Note:@; @#cyan:{$Service->unit}@; is not this project's: " . $this->describe($Service));
            $skipped = true;

            continue;
         }
         $installed = true;

         $state = $Service->inspect();

         $content = '';
         $content .= '@#Green:' . str_pad('Unit', 14) . ' @; ' . $Service->unit . PHP_EOL;
         $content .= '@#Green:' . str_pad('File', 14) . ' @; ' . $Service->file . PHP_EOL;
         $content .= '@#Green:' . str_pad('Enabled', 14) . ' @; ' . $state['enabled'] . PHP_EOL;
         $content .= '@#Green:' . str_pad('Active', 14) . ' @; ' . $state['active'];

         $Output->write(PHP_EOL);
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#Cyan: Service Status @;';
         $Fieldset->content = $content;
         $Fieldset->render();

         // ? A systemctl that cannot answer is not a unit with nothing to say
         if ($state['enabled'] === 'unknown' && $state['active'] === 'unknown') {
            $Output->render('@.;@#yellow:Note:@; @#cyan:systemctl@; could not be queried — ask as root, or check the system bus.@.;');
         }
      }

      // ?
      if ($installed === false) {
         if ($skipped === false) {
            $prefix = KitCommand::suggest();
            $Output->render("@.;@#yellow:Note:@; no service is installed for @#cyan:{$projectName}@; — install one with @#Blue:{$prefix}bootgly project {$projectName} startup@;.@.;");
         }

         return true;
      }

      $prefix = KitCommand::suggest();
      $Output->render("@.;@#Green:Tip:@; Use @#Blue:{$prefix}bootgly project {$projectName} show@; for the running instances.@.;");

      // :
      return true;
   }

   // @ Helpers
   /**
    * Verify that every ancestor of `$directory` up to `/` is a plain directory
    * (never a symlink) owned by root (uid 0 or the owner of `/`) or the
    * effective user, and is never group- or world-writable without the sticky
    * bit.
    *
    * @phpstan-impure Filesystem ownership, permissions and symlinks can change between checks.
    */
   private function trust (string $directory): bool
   {
      if (str_starts_with($directory, '/') === false) {
         return false;
      }

      $EUID = posix_geteuid();
      $rootState = @lstat('/');
      $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;

      // @@ Walk every ancestor up to `/`
      $ancestor = dirname($directory);
      while (true) {
         if (is_link($ancestor) === true) {
            return false;
         }
         $state = @lstat($ancestor);
         if (
            is_array($state) === false
            || ((int) $state['mode'] & 0170000) !== 0040000
            || in_array((int) $state['uid'], [0, $rootUID, $EUID], true) === false
            || (((int) $state['mode'] & 0022) !== 0 && ((int) $state['mode'] & 01000) === 0)
         ) {
            return false;
         }

         $parent = dirname($ancestor);
         if ($parent === $ancestor) {
            break;
         }
         $ancestor = $parent;
      }

      // :
      return true;
   }

   /**
    * Confirm this machine is booted by systemd — the only init `startup`
    * manages. Anything else is named, with the command a hand-written service
    * must run, so no platform is refused in silence.
    */
   private function verify (string $projectName): bool
   {
      $Output = CLI->Terminal->Output;

      // ?:
      $Init = PHP_OS_FAMILY === 'Linux' ? Inits::detect() : Inits::None;
      if ($Init === Inits::Systemd) {
         return true;
      }

      // ! Name the platform
      $release = PHP_OS_FAMILY === 'Linux' ? @parse_ini_file('/etc/os-release', false, INI_SCANNER_RAW) : false;
      $distro = is_array($release) && is_string($release['PRETTY_NAME'] ?? null)
         ? trim($release['PRETTY_NAME'], '"')
         : PHP_OS_FAMILY;
      $comm = trim((string) @file_get_contents('/proc/1/comm'));
      $booted = match (true) {
         PHP_OS_FAMILY !== 'Linux' => 'is not Linux',
         $Init === Inits::None => 'has no init running' . ($comm !== '' ? " (PID 1 is @#cyan:{$comm}@;)" : ''),
         default => "is booted by @#cyan:{$Init->value}@;"
      };

      $Output->render("@#yellow:Warning:@; @#cyan:{$distro}@; {$booted}, which @#cyan:startup@; does not manage yet — only systemd is supported.@.;");
      $Output->render('Register the service with your init by hand; from @#cyan:' . rtrim(BOOTGLY_WORKING_DIR, '/') . '@; it must run:@.;');
      $Output->render(
         '  @#Blue:' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BOOTGLY_WORKING_DIR . 'bootgly')
         . ' project ' . escapeshellarg($projectName) . ' start -f@;@.;'
      );

      return false;
   }

   /**
    * Locate a project for the verbs that manage a unit which may outlive
    * it: the registry when the project is still there, the path alone
    * when it is not — the unit name derives from the path and nothing is
    * executed. A path that fails the safety rules is refused either way.
    */
   private function find (string $projectName): null|string
   {
      // ?:
      $registered = Projects::validate($projectName);
      if (
         $registered === true
         && (is_dir(BOOTGLY_WORKING_DIR . "projects/{$projectName}/") || is_dir(BOOTGLY_ROOT_DIR . "projects/{$projectName}/"))
      ) {
         return $this->resolve($projectName);
      }
      if (Projects::check($projectName) === false) {
         $Alert = new Alert(CLI->Terminal->Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid project path: @#cyan:{$projectName}@;.";
         $Alert->render();

         return null;
      }

      CLI->Terminal->Output->render($registered === true
         ? "@#yellow:Note:@; @#cyan:{$projectName}@; is registered but its directory is gone — managing its service by name.@.;"
         : "@#yellow:Note:@; @#cyan:{$projectName}@; is not registered — managing its service by name.@.;");

      // :
      return BOOTGLY_WORKING_DIR . "projects/{$projectName}/";
   }

   /**
    * Describe why a unit at a project's path is not that project's to touch —
    * masked or linked, unstamped, or stamped by another project or kit.
    */
   private function describe (Service $Service): string
   {
      // ?:
      if (is_link($Service->file) === true) {
         return "@#cyan:{$Service->file}@; is a link — a masked unit, or a trap. @#cyan:systemctl unmask {$Service->unit}@; or remove the link first.@.;";
      }
      [$project, $kit] = $Service->owner;
      if ($project === '' && $kit === '') {
         return "@#cyan:{$Service->file}@; carries no Bootgly stamp — it was not installed by @#cyan:startup@;. Remove it by hand first.@.;";
      }

      // :
      return "@#cyan:{$Service->file}@; is stamped for @#cyan:{$project}@; of @#cyan:{$kit}@; — rename one of the projects or remove that unit first.@.;";
   }

   /**
    * Compose the units one project needs: its server (a WPI project), its
    * schedule worker (a project carrying `schedule.php`), and its queue worker
    * (a project carrying `queues.php`) — or all three candidates regardless,
    * with `$every`, to find what an earlier install left.
    *
    * @param string $projectName Canonical project path.
    * @param string $projectDir Resolved project directory, with a trailing separator.
    * @param string $user Account the units run as.
    * @param bool $every All candidate units, whatever the project carries today.
    * @param null|array{mode:null|string,targets:list<string>,timeout:float,timeoutExplicit:bool,disabled:bool} $wait Readiness wait plan from CLI options.
    *
    * @return array<Service>
    */
   private function compose (
      string $projectName,
      string $projectDir,
      string $user,
      bool $every = false,
      null|array $wait = null
   ): array
   {
      $launcher = BOOTGLY_WORKING_DIR . 'bootgly';
      $directory = rtrim(BOOTGLY_WORKING_DIR, '/');
      $hasDatabase = is_dir("{$projectDir}configs/database") === true;
      $hasKV = is_dir("{$projectDir}configs/kv") === true;
      $queueFile = "{$projectDir}queues.php";
      $hasQueues = is_link($queueFile) === false && is_file($queueFile) === true;
      // ! A project with a database or Redis/Valkey backend starts after the usual services, when they exist
      $after = [];
      if ($hasDatabase === true) {
         $after = [...$after, 'postgresql.service', 'mysql.service', 'mysqld.service', 'mariadb.service'];
      }
      if (
         $hasQueues === true
         || $hasKV === true
         || is_dir("{$projectDir}configs/cache") === true
      ) {
         $after = [...$after, 'redis.service', 'redis-server.service', 'valkey.service'];
      }
      // ! Storage directory taken from the environment: propagates into the unit
      //   for global `pids/` and mounted-project storage (`<dir>/projects/<slug>/`)
      $storage = getenv('BOOTGLY_STORAGE_DIR');
      $environment = $storage !== false && rtrim($storage, '/') === BOOTGLY_STORAGE_BASE
         ? ['BOOTGLY_STORAGE_DIR' => BOOTGLY_STORAGE_BASE]
         : [];

      // ! Default generated units to `--wait=auto` when DB/KV/queues.php exist unless `--no-wait` is set;
      //   never execute project code during unit composition (Redis detection runs under the service user at runtime)
      $waitArgs = [];
      if ($every === false && ($wait['disabled'] ?? false) === false) {
         $mode = $wait['mode'] ?? null;
         if ($mode === 'auto') {
            $waitArgs[] = '--wait=auto';
         }
         else if ($mode === 'targets' && ($wait['targets'] ?? []) !== []) {
            $waitArgs[] = '--wait=' . implode(',', $wait['targets']);
         }
         else if ($hasDatabase === true || $hasKV === true || $hasQueues === true) {
            $waitArgs[] = '--wait=auto';
         }

         if ($waitArgs !== [] && ($wait['timeoutExplicit'] ?? false) === true) {
            $waitArgs[] = '--wait-timeout=' . (string) $wait['timeout'];
         }
      }

      $Services = [];

      $interfaces = Projects::read()[$projectName]['interfaces'] ?? [];
      if ($every === true || in_array('WPI', $interfaces, true) === true) {
         $Services[] = new Service(
            name: Service::identify($projectName),
            project: $projectName,
            kit: $directory,
            description: "Bootgly project {$projectName}",
            command: [PHP_BINARY, $launcher, 'project', $projectName, 'start', '-f', ...$waitArgs],
            user: $user,
            after: $after,
            // ! The master re-execs on SIGUSR2 — `systemctl reload` is a hot reload
            reload: '/bin/kill -USR2 $MAINPID',
            environment: $environment
         );
      }
      if ($every === true || is_file("{$projectDir}schedule.php") === true) {
         $Services[] = new Service(
            name: Service::identify($projectName, 'schedule'),
            project: $projectName,
            kit: $directory,
            description: "Bootgly project {$projectName} — schedule worker",
            command: [PHP_BINARY, $launcher, 'project', $projectName, 'schedule', 'run', ...$waitArgs],
            user: $user,
            after: $after,
            // ! The worker reloads schedule.php live on SIGUSR2 — `systemctl reload`
            reload: '/bin/kill -USR2 $MAINPID',
            environment: $environment
         );
      }
      if ($every === true || is_file("{$projectDir}queues.php") === true) {
         $Services[] = new Service(
            name: Service::identify($projectName, 'queue'),
            project: $projectName,
            kit: $directory,
            description: "Bootgly project {$projectName} — queue worker",
            command: [PHP_BINARY, $launcher, 'project', $projectName, 'queue', 'run', ...$waitArgs],
            user: $user,
            after: $after,
            environment: $environment
         );
      }

      // :
      return $Services;
   }

   /**
    * Parse and validate `--wait`, `--wait-timeout`, and `--no-wait` CLI options.
    *
    * @param array<string, bool|int|string> $options
    *
    * @return null|array{mode:null|string,targets:list<string>,timeout:float,timeoutExplicit:bool,disabled:bool}
    */
   private function plan (array $options): null|array
   {
      $Output = CLI->Terminal->Output;

      // # --no-wait
      $disabled = false;
      if (isSet($options['no-wait']) === true) {
         if ($options['no-wait'] !== true) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = 'Invalid @#cyan:--no-wait@; value — it takes no value.';
            $Alert->render();

            return null;
         }
         $disabled = true;
      }

      // ? Conflicting flags
      if ($disabled === true && isSet($options['wait']) === true) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = 'Cannot combine @#cyan:--wait@; and @#cyan:--no-wait@;.';
         $Alert->render();

         return null;
      }

      // # --wait-timeout=<seconds>
      $timeout = 60.0;
      $timeoutExplicit = false;
      if (isSet($options['wait-timeout']) === true) {
         $rawTimeout = $options['wait-timeout'];
         if (
            is_bool($rawTimeout)
            || is_numeric($rawTimeout) === false
            || is_finite((float) $rawTimeout) === false
            || (float) $rawTimeout < 0.0
            || (float) $rawTimeout > Watcher::HORIZON
         ) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = 'Option @#cyan:--wait-timeout@; must be zero or a positive number of seconds up to the horizon.';
            $Alert->render();

            return null;
         }
         $timeout = (float) $rawTimeout;
         $timeoutExplicit = true;
      }

      // # --wait[=auto|targets]
      $mode = null;
      $targets = [];
      if ($disabled === false && isSet($options['wait']) === true) {
         $rawWait = $options['wait'];
         if ($rawWait === true || $rawWait === 'auto') {
            $mode = 'auto';
         }
         else if (is_string($rawWait) === false || trim($rawWait) === '') {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = 'Option @#cyan:--wait@; expects @#cyan:auto@; or comma-separated @#cyan:host:port@; / @#cyan:unix:///path@; targets.';
            $Alert->render();

            return null;
         }
         else {
            $Validator = new Waiter();
            foreach (explode(',', $rawWait) as $entry) {
               $target = trim($entry);
               if ($target === '') {
                  $Alert = new Alert($Output);
                  $Alert->Type::Failure->set();
                  $Alert->message = 'Option @#cyan:--wait@; contains an empty target.';
                  $Alert->render();

                  return null;
               }
               try {
                  $Validator->add($target);
               }
               catch (InvalidArgumentException $Invalid) {
                  $Alert = new Alert($Output);
                  $Alert->Type::Failure->set();
                  $Alert->message = $this->clean($Invalid->getMessage());
                  $Alert->render();

                  return null;
               }
               $targets[] = $target;
            }
            $mode = 'targets';
         }
      }

      // :
      return [
         'mode' => $mode,
         'targets' => $targets,
         'timeout' => $timeout,
         'timeoutExplicit' => $timeoutExplicit,
         'disabled' => $disabled,
      ];
   }

   /**
    * Wait until all planned dependency targets accept connections.
    *
    * @param array{mode:null|string,targets:list<string>,timeout:float,timeoutExplicit:bool,disabled:bool} $plan
    */
   private function wait (string $projectDir, array $plan): bool
   {
      if ($plan['disabled'] === true || $plan['mode'] === null) {
         return true;
      }

      $deadline = (hrtime(true) / 1_000_000_000) + $plan['timeout'];
      $targets = $plan['mode'] === 'auto'
         ? $this->collect($projectDir, $plan['timeout'])
         : $plan['targets'];
      if ($targets === []) {
         return true;
      }

      $Output = CLI->Terminal->Output;
      $Waiter = new Waiter();
      try {
         foreach ($targets as $target) {
            $Waiter->add($target);
         }
      }
      catch (InvalidArgumentException $Invalid) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = $this->clean($Invalid->getMessage());
         $Alert->render();

         return false;
      }

      $label = $this->clean(implode(', ', $targets));
      $Output->render("@#Black:Waiting for dependencies:@; {$label}@.;");

      $remaining = max(0.0, $deadline - (hrtime(true) / 1_000_000_000));
      if ($Waiter->wait(timeout: $remaining) === true) {
         return true;
      }

      $Alert = new Alert($Output);
      $Alert->Type::Failure->set();
      $Alert->message = $this->clean($Waiter->reason);
      $Alert->render();

      // :
      return false;
   }

   /**
    * Resolve dependency targets from a project's `database`, `kv`, and Redis
    * `queues.php` configurations.
    *
    * @return list<string>
    */
   private function collect (string $projectDir, float $timeout = 5.0): array
   {
      $targets = [];
      $format = static function (string $host, int $port): null|string {
         $host = trim($host);
         if ($host === '' || $port < 1 || $port > 65535) {
            return null;
         }
         if (str_contains($host, ':') && str_starts_with($host, '[') === false) {
            return "[{$host}]:{$port}";
         }

         return "{$host}:{$port}";
      };

      $configsDir = "{$projectDir}configs/";
      $enabledKey = 'Enabled';

      // # Database scope (non-SQLite primary and replicas)
      if (is_file("{$configsDir}database/database.Config.php") === true) {
         try {
            $Configs = new Configs($configsDir);
            if ($Configs->load('database') === true) {
               $Scope = $Configs->Scopes->get('database');
               $enabled = $Scope !== null && ($Scope->check($enabledKey) === false || $Scope->{$enabledKey}->get() !== false);
               if ($Scope !== null && $enabled === true) {
                  $Config = new DatabaseConfig($Scope)->configure();
                  if ($Config->driver !== 'sqlite') {
                     $primary = $format($Config->host, $Config->port);
                     if ($primary !== null) {
                        $targets[] = $primary;
                     }
                     foreach ($Config->replicas as $replica) {
                        $replicaDriver = is_string($replica['driver'] ?? null) ? $replica['driver'] : $Config->driver;
                        $replicaHost = is_string($replica['host'] ?? null) ? $replica['host'] : '';
                        $replicaPort = is_int($replica['port'] ?? null) ? $replica['port'] : $Config->port;
                        if ($replicaDriver !== 'sqlite') {
                           $endpoint = $format($replicaHost, $replicaPort);
                           if ($endpoint !== null) {
                              $targets[] = $endpoint;
                           }
                        }
                     }
                  }
               }
            }
         }
         catch (Throwable) {
         }
      }

      // # KV scope (Redis)
      if (is_file("{$configsDir}kv/kv.Config.php") === true) {
         try {
            $Configs = new Configs($configsDir);
            if ($Configs->load('kv') === true) {
               $Scope = $Configs->Scopes->get('kv');
               $enabled = $Scope !== null && ($Scope->check($enabledKey) === false || $Scope->{$enabledKey}->get() !== false);
               if ($Scope !== null && $enabled === true) {
                  $Config = new KVConfig($Scope)->configure();
                  $endpoint = $format($Config->host, $Config->port);
                  if ($endpoint !== null) {
                     $targets[] = $endpoint;
                  }
               }
            }
         }
         catch (Throwable) {
         }
      }

      // # Queue configuration (Redis driver only)
      $redis = $this->detect($projectDir, $timeout);
      if ($redis !== null) {
         $targets[] = $redis;
      }

      // :
      return array_values(array_unique($targets));
   }

   /**
    * Detect the Redis endpoint configured by `<project>/queues.php`, if any.
    *
    * Refuses symlinked or escaping files and always evaluates `queues.php` in
    * an isolated child PHP process with a bounded deadline and stdout cap so
    * project declarations, constants, or hangs cannot affect the parent CLI.
    */
   private function detect (string $projectDir, float $timeout = 5.0): null|string
   {
      $queueFile = "{$projectDir}queues.php";
      clearstatcache(true, $queueFile);
      if (is_link($queueFile) === true || is_file($queueFile) === false) {
         return null;
      }

      $realProject = realpath($projectDir);
      $realQueue = realpath($queueFile);
      if (
         $realProject === false
         || $realQueue === false
         || str_starts_with($realQueue, rtrim($realProject, '/') . '/') === false
      ) {
         return null;
      }

      clearstatcache(true, $realQueue);
      $queueStat = @lstat($realQueue);
      if (
         is_array($queueStat) === false
         || ((int) $queueStat['mode'] & 0170000) !== 0100000
         || (int) $queueStat['nlink'] !== 1
      ) {
         return null;
      }

      if (
         function_exists('proc_open') === false
         || function_exists('proc_get_status') === false
         || function_exists('proc_terminate') === false
         || function_exists('proc_close') === false
         || str_starts_with(PHP_BINARY, '/') === false
      ) {
         return null;
      }

      $budget = is_finite($timeout) ? min(5.0, max(0.5, $timeout)) : 5.0;
      $probe = <<<'PHP'
require rtrim($argv[1], '/') . '/autoboot.php';
clearstatcache(true, $argv[2]);
if (is_link($argv[2]) === true) {
   exit(0);
}
$stat = @lstat($argv[2]);
if (
   is_array($stat) === false
   || ((int) $stat['mode'] & 0170000) !== 0100000
   || (int) $stat['nlink'] !== 1
   || (string) $stat['dev'] !== $argv[3]
   || (string) $stat['ino'] !== $argv[4]
) {
   exit(0);
}
try {
   $cfg = require $argv[2];
   if ($cfg instanceof Bootgly\ACI\Queues\Config) {
      echo json_encode(['driver' => $cfg->driver, 'host' => $cfg->host, 'port' => $cfg->port]);
   }
   else if (is_array($cfg)) {
      echo json_encode(['driver' => $cfg['driver'] ?? '', 'host' => $cfg['host'] ?? null, 'port' => $cfg['port'] ?? null]);
   }
}
catch (Throwable) {
}
PHP;

      $pipes = [];
      $Process = @proc_open(
         [
            PHP_BINARY,
            '-r',
            $probe,
            BOOTGLY_ROOT_DIR,
            $realQueue,
            (string) $queueStat['dev'],
            (string) $queueStat['ino'],
         ],
         [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
         $pipes,
         $realProject
      );
      if (is_resource($Process) === false) {
         return null;
      }

      $output = '';
      $truncated = false;
      $timedOut = false;
      $maxBytes = 65536;
      $selectErrors = 0;
      $deadline = (hrtime(true) / 1_000_000_000) + $budget;
      $stdout = $pipes[1] ?? null;

      try {
         if (is_resource($stdout) === true) {
            stream_set_blocking($stdout, false);
            while (true) {
               $remaining = $deadline - (hrtime(true) / 1_000_000_000);
               if ($remaining <= 0.0) {
                  $timedOut = true;
                  break;
               }
               $read = [$stdout];
               $write = null;
               $except = null;
               $sec = (int) $remaining;
               $usec = (int) (($remaining - $sec) * 1_000_000);
               $ready = @stream_select($read, $write, $except, $sec, $usec);
               if ($ready === false) {
                  if (++$selectErrors < 8 && feof($stdout) === false && $deadline - (hrtime(true) / 1_000_000_000) > 0.0) {
                     continue;
                  }
                  break;
               }
               $selectErrors = 0;
               if ($ready === 0) {
                  continue;
               }
               $chunk = @fread($stdout, 8192);
               if ($chunk === false || $chunk === '') {
                  if (feof($stdout) === true) {
                     break;
                  }
                  continue;
               }
               $left = $maxBytes - strlen($output);
               if (strlen($chunk) > $left) {
                  $output .= substr($chunk, 0, $left);
                  $truncated = true;
                  break;
               }
               $output .= $chunk;
            }
         }
      }
      finally {
         foreach ($pipes as $pipe) {
            if (is_resource($pipe) === true) {
               @fclose($pipe);
            }
         }
         $status = @proc_get_status($Process);
         if ($status['running'] === true) {
            @proc_terminate($Process, SIGKILL);
         }
         @proc_close($Process);
      }

      if ($timedOut === true || $truncated === true || $output === '') {
         return null;
      }

      $decoded = json_decode($output, true);
      if (is_array($decoded) === false) {
         return null;
      }

      $driver = is_string($decoded['driver'] ?? null) ? $decoded['driver'] : '';
      $host = QueueConfig::DEFAULT_HOST;
      $port = QueueConfig::DEFAULT_PORT;
      if (is_string($decoded['host'] ?? null) && trim($decoded['host']) !== '') {
         $host = trim($decoded['host']);
      }
      if (is_int($decoded['port'] ?? null) || (is_string($decoded['port'] ?? null) && is_numeric($decoded['port']))) {
         $port = (int) $decoded['port'];
      }

      if ($driver !== 'redis' || $host === '' || $port < 1 || $port > 65535) {
         return null;
      }
      if (str_contains($host, ':') && str_starts_with($host, '[') === false) {
         return "[{$host}]:{$port}";
      }

      // :
      return "{$host}:{$port}";
   }

   /**
    * Track a freshly minted project in a git repository of its own.
    *
    * Projects are the unit of versioning — the kit is never committed to —
    * so every project starts as a repository of its own, with the scaffold
    * as its first commit. Best-effort by design: whatever refuses here (a
    * disabled shell, a missing git, an unset identity) degrades to a note
    * and never fails the create that already succeeded.
    *
    * @param string $base Projects base directory, with a trailing separator.
    * @param string $path Canonical project path (e.g. `App/API`).
    * @param array<string, bool|int|string> $options
    *
    * @return void
    */
   private function track (string $base, string $path, array $options): void
   {
      // ? Opt-out
      if (isSet($options['no-git']) === true) {
         return;
      }
      // ? Author context: the framework checkout tracks `projects/` itself —
      //   an embedded repository would dirty the author tree
      if (BOOTGLY_ROOT_DIR === BOOTGLY_WORKING_DIR && $base === Projects::CONSUMER_DIR) {
         return;
      }

      $Output = CLI->Terminal->Output;

      // ? A host with `shell_exec` disabled loses the repository, not the project
      if (function_exists('shell_exec') === false) {
         $Output->render("@#yellow:Note:@; shell access is disabled — initialize git in @#cyan:projects/{$path}@; yourself.@.;");

         return;
      }
      // ? git availability
      if (trim((string) shell_exec('command -v git 2>/dev/null')) === '') {
         $Output->render("@#yellow:Note:@; git was not found — initialize a repository in @#cyan:projects/{$path}@; yourself.@.;");

         return;
      }

      // ! Paths — every shell line quotes them; comparisons normalize slashes
      $root = rtrim($base, '/');
      $target = "{$root}/{$path}";
      $dir = escapeshellarg($target);

      // ? An existing project repository at or above this directory (below the
      //   projects base) already governs it — checked natively before invoking
      //   git so root in Docker over a UID-1000 mount never misses an existing
      //   `.git/` due to git's `safe.directory` ownership check. A symlinked
      //   `.git` is refused outright so `git init` never writes through it.
      for ($walk = $target; $walk !== $root && str_starts_with($walk, "{$root}/"); $walk = dirname($walk)) {
         if (is_link("{$walk}/.git") === true) {
            $Output->render(
               "@#yellow:Note:@; symbolic link at @#cyan:.git@; in @#cyan:projects/{$path}@; — refusing to initialize git.@.;"
            );

            return;
         }
         if (is_dir("{$walk}/.git") === true || is_file("{$walk}/.git") === true) {
            $owner = substr($walk, strlen($root) + 1);
            $Output->render(
               $owner === $path
                  ? "@#yellow:Note:@; git repository already exists in @#cyan:projects/{$path}@; — nothing to initialize.@.;"
                  : "@#yellow:Note:@; @#cyan:projects/{$path}@; is versioned by @#cyan:projects/{$owner}@; — nothing to initialize.@.;"
            );

            return;
         }
      }

      // ? Fallback check via git for non-standard repository layouts below the
      //   projects base (the kit repository ABOVE the base proves nothing)
      $toplevel = trim((string) shell_exec("git -C {$dir} rev-parse --show-toplevel 2>/dev/null"));
      if ($toplevel !== '') {
         $projects = str_replace('\\', '/', (string) realpath($base));
         $governor = str_replace('\\', '/', (string) realpath($toplevel));
         if ($projects !== '' && str_starts_with("{$governor}/", rtrim($projects, '/') . '/') === true) {
            // ! Silence here reads as success: `project <Name> boot` would
            //   print nothing and exit 0 after declining to do anything
            $owner = str_replace(str_replace('\\', '/', (string) realpath($base)) . '/', '', $governor);

            $Output->render(
               $owner === $path
                  ? "@#yellow:Note:@; git repository already exists in @#cyan:projects/{$path}@; — nothing to initialize.@.;"
                  : "@#yellow:Note:@; @#cyan:projects/{$path}@; is versioned by @#cyan:projects/{$owner}@; — nothing to initialize.@.;"
            );

            return;
         }
      }

      // @ Init — `init.defaultBranch` is the user's to set (re-verify `.git` is not a link)
      clearstatcache(true, "{$target}/.git");
      if (is_link("{$target}/.git") === true) {
         $Output->render(
            "@#yellow:Note:@; symbolic link at @#cyan:.git@; in @#cyan:projects/{$path}@; — refusing to initialize git.@.;"
         );

         return;
      }
      shell_exec("git -C {$dir} init --quiet 2>/dev/null");
      // ?
      clearstatcache(true, "{$target}/.git");
      if (is_link("{$target}/.git") === true || is_dir("{$target}/.git") === false) {
         $Output->render("@#yellow:Note:@; could not initialize a git repository in @#cyan:projects/{$path}@;.@.;");

         return;
      }

      try {
         // @ Stage — an anchored pathspec inside a directory this command just
         //   minted in full: nothing user-authored can exist in it yet
         shell_exec("git -C {$dir} add . 2>/dev/null");

         // ? Identity — never fabricated: only one the user set, in git's config
         //   or handed down by the environment (the kit image ships one in
         //   `GIT_AUTHOR_*`/`GIT_COMMITTER_*`), every half of it — name and email,
         //   author and committer. What git would auto-detect for a missing half
         //   (a hostname, `EMAIL`, the OS account's name) is not the user's word,
         //   so it does not author
         $configured = static fn (string $key): string => trim((string) shell_exec("git -C {$dir} config {$key} 2>/dev/null"));
         $name = $configured('user.name');
         $email = $configured('user.email');
         $explicit = (trim((string) getenv('GIT_AUTHOR_NAME')) !== '' || $name !== '')
            && (trim((string) getenv('GIT_AUTHOR_EMAIL')) !== '' || $email !== '')
            && (trim((string) getenv('GIT_COMMITTER_NAME')) !== '' || $name !== '')
            && (trim((string) getenv('GIT_COMMITTER_EMAIL')) !== '' || $email !== '');
         if ($explicit === false) {
            $Output->render(
               '@#yellow:Note:@; git identity unset — repository initialized, initial commit skipped. '
               . 'Set @#cyan:git config user.name/user.email@; and commit.@.;'
            );

            return;
         }

         // @ Commit — machine-authored, so it ships unsigned: a configured
         //   signing key would park the CLI behind a pinentry prompt
         $message = escapeshellarg("chore: create {$path} project scaffold");
         $committed = trim((string) shell_exec(
            "git -C {$dir} -c commit.gpgsign=false commit --quiet -m {$message} 2>/dev/null && echo committed"
         ));
         // ?
         if ($committed !== 'committed') {
            $Output->render("@#yellow:Note:@; repository initialized, but the initial commit failed in @#cyan:projects/{$path}@;.@.;");

            return;
         }

         // :
         $Output->render("@#green:Initialized@; a git repository in @#cyan:projects/{$path}@;.@.;");
      }
      finally {
         // @ Hand `.git/` over to the host user when `project <Name> boot` runs as root in Docker
         KitCommand::grant("{$target}/.git");
      }
   }

   /**
    * Open one project file without booting it.
    */
   private function open (string $projectName): null|Project
   {
      $Output = CLI->Terminal->Output;
      $projectDir = $this->resolve($projectName);
      if ($projectDir === null) {
         return null;
      }

      $projectFile = $projectDir . basename($projectName) . '.Project.php';
      if (is_file($projectFile) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "No project file found for @#cyan:{$projectName}@;.";
         $Alert->render();

         return null;
      }

      // ! Per-project Composer autoload — before the signature, so its
      //   top-level third-party references resolve
      Projects::load($projectDir);

      $Project = require $projectFile;
      if ($Project instanceof Project === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid project file for @#cyan:{$projectName}@;.";
         $Alert->render();

         return null;
      }

      return $Project;
   }

   /**
    * Configure the project database facade from the database config scope.
    */
   private function configure (Project $Project): null|SQL
   {
      $Output = CLI->Terminal->Output;
      $configsDir = $Project->path . 'configs/';

      if (is_dir($configsDir) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Project has no configs directory: @#cyan:{$Project->folder}@;@.;";
         $Alert->render();

         return null;
      }

      $Configs = new Configs($configsDir);
      if ($Configs->load('database') === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Project has no database config scope: @#cyan:{$Project->folder}@;@.;";
         $Alert->render();

         return null;
      }

      $Scope = $Configs->Scopes->get('database');
      if ($Scope === null) {
         return null;
      }

      $Config = new DatabaseConfig($Scope)->configure();

      return new SQL($Config);
   }

   /**
    * Resolve the project directory path.
    *
    * @param string $projectName
    *
    * @return null|string The resolved directory path, or null if not found.
    */
   private function resolve (string $projectName): null|string
   {
      $Output = CLI->Terminal->Output;

      $safeName = $this->clean($projectName);

      // ? Security gate: path-safety + allow-list membership
      if (Projects::validate($projectName) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Project not registered: @#cyan:{$safeName}@;@.;";
         $Alert->render();

         $prefix = KitCommand::suggest();
         $Output->render(
            "@#Green:Tip:@; Register it in @#Cyan:projects/Bootgly.projects.php@; or use @#Blue:{$prefix}bootgly projects list@;.@..;"
         );

         return null;
      }

      // @ Resolve dir (consumer dir wins, framework fallback)
      $projectsBase = BOOTGLY_WORKING_DIR . 'projects/';
      $projectDir = $projectsBase . $projectName . '/';
      if (is_dir($projectDir) === false) {
         $projectsBase = BOOTGLY_ROOT_DIR . 'projects/';
         $projectDir = $projectsBase . $projectName . '/';
      }
      if (is_dir($projectDir) === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Project not found: @#cyan:{$safeName}@;@.;";
         $Alert->render();

         $prefix = KitCommand::suggest();
         $Output->render(
            "@#Green:Tip:@; Use @#Blue:{$prefix}bootgly projects list@; to see all available projects.@..;"
         );

         return null;
      }

      // ? Defense-in-depth: jail the resolved dir under the projects base
      $real = realpath($projectDir);
      $realBase = realpath($projectsBase);
      if ($real === false || $realBase === false || str_starts_with($real, $realBase . '/') === false) {
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Project path escapes the projects directory: @#cyan:{$safeName}@;@.;";
         $Alert->render();

         return null;
      }

      // :
      return $projectDir;
   }

   /**
    * Locate a running project's authenticated process data.
    *
    * @param string $projectName
    * @param null|string $instance Optional instance qualifier — the bound port (e.g. '8080').
    *
    * @return null|array{master:int,workers:array<int>,retirees:array<int>,started:int,status?:string,type:string,role?:string,host?:string,port?:int,tap?:string,project?:string,AutoTLS?:array<string,mixed>}
    */
   private function locate (string $projectName, null|string $instance = null): null|array
   {
      // : Shared discovery lives in ACI (States); commands only translate the name
      return States::locate(Projects::encode($projectName), $instance);
   }

   /** Best-effort cleanup without tombstoning a replacement instance. */
   private function scrub (string $projectName, string $instance, int $masterPID): bool
   {
      try {
         $State = States::resolve(
            Projects::encode($projectName),
            $instance !== '' ? $instance : null
         );
         if ($State === null) {
            return false;
         }
         // ! Cleanup authority comes from acquiring the exact stable lock,
         //   not merely from observing an unauthenticated/stale JSON snapshot.
         //   A replacement master or surviving lineage keeps this acquisition
         //   contended, so a delayed stop can never tombstone the new state.
         if ($State->lock(LOCK_EX | LOCK_NB) === false) {
            return false;
         }
         $current = $State->read();
         if (
            is_array($current)
            && ($current['master'] ?? null) !== $masterPID
         ) {
            $State->lock(LOCK_UN);
            return false;
         }

         $cleaned = $State->clean();
         if ($cleaned === false) {
            $State->lock(LOCK_UN);
         }

         return $cleaned;
      }
      catch (Throwable) {
         // ? State cleanup has always been best-effort here. An unsafe storage
         //   directory fails closed instead of falling back to raw pathname IO.
         return false;
      }
   }

   /**
    * List all running instances for a project.
    *
    * @param string $projectName
    *
    * @return array<string, array{master:int,workers:array<int>,retirees:array<int>,started:int,status?:string,type:string,role?:string,host?:string,port?:int,tap?:string,project?:string,AutoTLS?:array<string,mixed>}>
    *         Keys are instance qualifiers ('' for legacy unqualified files, the bound port otherwise)
    */
   private function scan (string $projectName): array
   {
      // : Shared discovery lives in ACI (States); commands only translate the name
      return States::scan(Projects::encode($projectName));
   }

   /**
    * Re-authenticate the master immediately before a project-control action.
    *
    * @phpstan-impure The kernel process and flock state can change between calls.
    */
   private function authenticate (
      string $projectName,
      string $instance,
      int $PID,
      null|int $parent = null
   ): bool
   {
      // : Shared discovery lives in ACI (States); commands only translate the name
      return States::authenticate(Projects::encode($projectName), $instance, $PID, $parent);
   }

   /**
    * Instances of a project that exist but that this account cannot act on:
    * their state names a master that is ALIVE, yet `States::locate()` refuses
    * to verify it — the lock is not this process's to read, its mode is not
    * the one identity demands, or the master runs under another account.
    * Two ordinary leftovers are not that and used to be mistaken for it: the
    * zero-byte tombstone `State::clean()` writes on every successful stop
    * (it truncates in place, because a demoted runtime UID cannot unlink),
    * and a readable state whose master is simply gone — stale, not foreign.
    *
    * @return array<int, string> Instance qualifiers ('' for the unqualified file).
    */
   private function audit (string $projectName): array
   {
      $encoded = Projects::encode($projectName);
      $states = States::list($encoded);

      // @@
      $unreachable = [];
      $seen = [];
      foreach ($states as $state) {
         // ? The project's own clean-stop marker
         $size = @filesize($state);
         if ($size === false || $size === 0) {
            continue;
         }

         $basename = basename($state, '.json');
         $instance = strlen($basename) > strlen($encoded)
            ? substr($basename, strlen($encoded) + 1)
            : '';
         if (isSet($seen[$instance]) === true) {
            continue;
         }

         // ? Verified — the command can act on it
         if (States::locate($encoded, $instance === '' ? null : $instance) !== null) {
            $seen[$instance] = true;
            continue;
         }

         // ! Liveness is the instance LOCK, never the document: a free (or
         //   absent) lock means nobody runs that instance, whatever the JSON
         //   claims — a crash, a zombie or a reused PID all leave it free.
         //   The probe never seals or keeps the lock; it only asks.
         $lock = dirname($state) . "/{$basename}.lock";
         if (is_link($lock) === false) {
            $Probe = @fopen($lock, 'r+b');
            if ($Probe === false) {
               if (is_file($lock) === false) {
                  continue;
               }
            }
            else {
               $free = flock($Probe, LOCK_EX | LOCK_NB);
               $free && flock($Probe, LOCK_UN);
               fclose($Probe);
               if ($free) {
                  continue;
               }
            }
         }

         // ? No state document the framework writes is this large — a padded
         //   one beside a HELD lock is something this account must not trust
         if ($size > 65536) {
            $seen[$instance] = true;
            $unreachable[] = $instance;
            continue;
         }

         // ? Unreadable here is a boundary in itself
         if (is_readable($state) === false) {
            $seen[$instance] = true;
            $unreachable[] = $instance;
            continue;
         }

         // ! The document is runtime-writable, so the read is bounded — a
         //   truncated prefix simply fails to decode and yields no master
         $data = json_decode(
            (string) @file_get_contents($state, false, null, 0, 65536),
            true
         );
         $master = is_array($data) ? ($data['master'] ?? null) : null;

         // ? No usable master — stale, not an instance
         //   (never probe 0 or a negative: those signal a whole process group)
         if (is_int($master) === false || $master <= 0) {
            continue;
         }

         // ? Alive — ours yet refused by identity, or another account's (EPERM);
         //   zombies and absent PIDs return false.
         if (Process::check($master)) {
            $seen[$instance] = true;
            $unreachable[] = $instance;
         }
      }

      // :
      return $unreachable;
   }

   /**
    * Instance qualifiers as the operator reads them — the unqualified file
    * is the project's default instance, not a blank.
    *
    * @param array<int, string> $instances
    *
    * @return array<int, string>
    */
   private function label (array $instances): array
   {
      // ! A qualifier comes from a filename in a runtime-writable directory:
      //   it must never carry template markup into the alert
      // :
      return array_map(
         static fn (string $instance): string => $instance === ''
            ? 'default'
            : (string) preg_replace('/[^A-Za-z0-9._-]/', '?', $instance),
         $instances
      );
   }

   /**
    * Explain the privilege boundary when root-owned project state cannot be
    * verified by the current runtime user.
    */
   private function hint (string $projectName, string $action, null|string $instance = null): void
   {
      // ? Running as root already sees everything
      if (posix_getuid() === 0) {
         return;
      }

      // ? Only a state this account genuinely cannot reach earns the tip —
      //   and only for the instance the caller asked about, when it named one
      $unreachable = $this->audit($projectName);
      if ($instance !== null && $instance !== '') {
         $unreachable = array_values(array_filter(
            $unreachable,
            fn (string $candidate): bool => $candidate === $instance
         ));
      }
      if ($unreachable === []) {
         return;
      }

      CLI->Terminal->Output->render(
         "@#Green:Tip:@; state files exist but could not be verified — manage the process from its original service account. If this is an intentional root-controlled deployment, invoke that deployment's absolute PHP binary and launcher directly for @#Blue:project {$projectName} {$action}@; (never @#red:sudo bootgly@;).@..;"
      );
   }

   /**
    * Show detailed information about a specific project.
    *
    * @param array<string> $arguments
    *
    * @return bool
    */
   public function info (array $arguments): bool
   {
      $Output = CLI->Terminal->Output;

      // ? Require project name
      $folder = $arguments[0] ?? null;
      if ($folder === null || $folder === '') {
         return $this->help(['info']);
      }

      // @ Resolve project directory
      $projectDir = $this->resolve($folder);
      if ($projectDir === null) {
         return false;
      }

      // @ Read the signature (leaf-named) for its metadata — as tokens: info
      //   never runs project code, its own or any other project's
      $projectFile = $projectDir . basename($folder) . '.Project.php';
      $meta = Projects::inspect($projectFile, $folder);

      // @ Interfaces — the registry binds them (resolve() proved membership)
      $interfaces = Projects::read()[$folder]['interfaces'] ?? [];

      // @ Build Fieldset content — every value is outside text
      $content = '';
      $content .= '@#Green:' . str_pad('Name', 14) . ' @; ' . $this->clean($meta['name']) . PHP_EOL;
      $content .= '@#Green:' . str_pad('Folder', 14) . ' @; ' . $this->clean($folder) . PHP_EOL;
      $content .= '@#Green:' . str_pad('Description', 14) . ' @; ' . ($this->clean($meta['description']) ?: '(none)') . PHP_EOL;
      $content .= '@#Green:' . str_pad('Version', 14) . ' @; ' . ($this->clean($meta['version']) ?: '(none)') . PHP_EOL;
      $content .= '@#Green:' . str_pad('Author', 14) . ' @; ' . ($this->clean($meta['author']) ?: '(none)') . PHP_EOL;
      $content .= '@#Green:' . str_pad('Interfaces', 14) . ' @; ' . ($this->clean(implode(', ', $interfaces)) ?: '(none)') . PHP_EOL;
      if ($meta['error'] !== '') {
         $content .= '@#Yellow:' . str_pad('Signature', 14) . ' @; ' . $this->clean("invalid — {$meta['error']}") . PHP_EOL;
      }
      $content .= '@#Green:' . str_pad('Path', 14) . ' @; ' . $this->clean($projectDir);

      $Output->write(PHP_EOL);
      $Fieldset = new Fieldset($Output);
      $Fieldset->title = '@#Cyan: Project Info @;';
      $Fieldset->content = $content;
      $Fieldset->render();
      $Output->write(PHP_EOL);

      return true;
   }

   // ...
   /**
    * Display usage help or report invalid arguments.
    *
    * @param array<string> $arguments
    *
    * @return bool
    */
   public function help (array $arguments = []): bool
   {
      // ! The launcher the tips name: bare `bootgly` only where it means this kit
      $prefix = KitCommand::suggest();
      $Output = CLI->Terminal->Output;

      // @
      $output = '';
      $status = true;

      if ( empty($arguments) ) {
         $Output->write(PHP_EOL);

         // # Header
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = "@#Cyan: {$this->name} @;";
         $Fieldset->content = $this->description;
         $Fieldset->render();

         // # Arguments
         $content = '';
         foreach ($this->arguments as $name => $value) {
            /** @var array{description: string, arguments: array<string,string>}|string $value */
            $description = is_array($value) ? $value['description'] : $value;
            $label = $name;
            $content .= '@#Yellow:' . $name . '@;';
            $content .= str_pad('', 10 - strlen($label)) . '  ' . $description . PHP_EOL;
         }
         $content = rtrim($content);
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#Cyan: Project arguments @;';
         $Fieldset->content = $content;
         $Fieldset->render();

         // # Usage
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#green: Project usage @;';
         $Fieldset->content = "{$prefix}bootgly project @#Black: <argument> @;@.;";
         $Fieldset->content .= "{$prefix}bootgly project @#Black: <argument> <name> @;@.;";
         $Fieldset->content .= "{$prefix}bootgly project @#Black: <name> <argument> @;";
         $Fieldset->render();

         // # Examples
         $exampleLines = "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI start@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI stop@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI show@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI restart@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI info@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI logs -f@; @#Black:(follow live — unrelated to `start -f`)@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI schedule run@; @#Black:(cron-style worker — no server started)@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI queue run@; @#Black:(queue worker — no server started)@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI startup --now@; @#Black:(systemd service — boots at startup)@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI status@;" . PHP_EOL;
         $exampleLines .= PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project start Demo/HTTP_Server_CLI@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project stop Demo/HTTP_Server_CLI@;" . PHP_EOL;
         $exampleLines .= "@#Blue:{$prefix}bootgly project show Demo/HTTP_Server_CLI@;";
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#green: Project examples @;';
         $Fieldset->content = $exampleLines;
         $Fieldset->render();
      }
      else if ( isSet($this->arguments[$arguments[0]]) || isSet($arguments[1], $this->arguments[$arguments[1]]) ) {
         $status = false;
         // ! `project <name> <verb> --help` names the verb second — the same
         //   order run() accepts, so help answers for the same command line
         $named = null;
         if (isSet($this->arguments[$arguments[0]]) === false) {
            [$arguments[0], $arguments[1]] = [$arguments[1], $arguments[0]];
         }
         if (isSet($arguments[1]) && isSet($this->arguments[$arguments[1]]) === false) {
            $named = $arguments[1];
         }

         // @ Show usage for a valid subcommand
         $subcommand = $arguments[0];
         /** @var array{description: string, arguments: array<string,string>} $meta */
         $meta = $this->arguments[$subcommand];

         $Output->write(PHP_EOL);
         $Output->render("@#Black: {$meta['description']}@;@.;");

         // @ Alert missing <name> — only when none was given
         if ($named === null) {
            $Alert = new Alert($Output);
            $Alert->Type::Failure->set();
            $Alert->message = 'Missing required argument: @#cyan:<name>@;';
            $Alert->render();
            $Output->write(PHP_EOL);
         }
         else {
            $status = true;
         }

         // @ Show arguments if any
         if ( !empty($meta['arguments']) ) {
            $argPad = max(9, ...array_map(strlen(...), array_keys($meta['arguments'])));
            $argLines = '';
            foreach ($meta['arguments'] as $arg => $argDesc) {
               $argLines .= '@#cyan:' . str_pad($arg, $argPad) . '@; ' . $argDesc . PHP_EOL;
            }
            $argLines = rtrim($argLines);

            $Fieldset = new Fieldset($Output);
            $Fieldset->title = '@#Cyan: Project ' . $subcommand . ' arguments @;';
            $Fieldset->content = $argLines;
            $Fieldset->render();
         }

         // # Usage
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#Cyan: Project ' . $subcommand . ' usage @;';
         $Fieldset->content = "{$prefix}bootgly project " . $subcommand . ' @#Black: <name> @;' . PHP_EOL
            . "{$prefix}bootgly project @#Black: <name>  @;" . $subcommand;
         $Fieldset->render();

         // # Options — the ones tagged for this verb, then the global ones
         $optionLines = '';
         foreach ($this->options as $description => $flags) {
            $tagged = str_contains($description, "({$subcommand})");
            $global = str_contains($description, 'help') || str_contains($description, 'verbosity');
            if ($tagged === false && $global === false) {
               continue;
            }
            $label = implode(', ', $flags);
            $optionLines .= '@#cyan:' . str_pad($label, 44) . '@; ' . str_replace(" ({$subcommand})", '', $description) . PHP_EOL;
         }
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#Cyan: Project ' . $subcommand . ' options @;';
         $Fieldset->content = rtrim($optionLines);
         $Fieldset->render();
         // # Example
         $Fieldset = new Fieldset($Output);
         $Fieldset->title = '@#Cyan: Project ' . $subcommand . ' example @;';
         $Fieldset->content = "@#Blue:{$prefix}bootgly project Demo/HTTP_Server_CLI " . $subcommand . '@;' . PHP_EOL
            . "@#Blue:{$prefix}bootgly project " . $subcommand . ' Demo/HTTP_Server_CLI@;';
         $Fieldset->render();

         // # Hint
         $Output->render(
            '@.;@#Green:Tip:@; Use @#Blue:bootgly projects list@; to see all available projects.@.;'
         );
      }
      else {
         $status = false;

         // @ Show invalid argument alert then general help
         $Alert = new Alert($Output);
         $Alert->Type::Failure->set();
         $Alert->message = "Invalid argument: @#cyan:{$arguments[0]}@;.";
         $Alert->render();

         $this->help([]);

         return false;
      }

      $output .= '@.;';

      $Output->render($output);

      return $status;
   }
}
