<?php

namespace Bootgly\commands;


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_STORAGE_DIR;
use const BOOTGLY_WORKING_DIR;
use const PHP_BINARY;
use function array_map;
use function assert;
use function chmod;
use function escapeshellarg;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function is_array;
use function is_file;
use function is_link;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function posix_geteuid;
use function posix_getpwuid;
use function proc_close;
use function proc_open;
use function putenv;
use function rewind;
use function rmdir;
use function rtrim;
use function scandir;
use function str_contains;
use function stream_get_contents;
use function symlink;
use function unlink;
use ReflectionMethod;
use ReflectionProperty;

use const Bootgly\CLI;
use Bootgly\ACI\Process\Inits;
use Bootgly\ACI\Process\Service;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Projects;
use Bootgly\CLI\Terminal\Output;


/**
 * `project <Name> startup|unstartup|status` without root, on whatever booted
 * this machine: under systemd the units are staged with the commands that
 * install them; under anything else the platform is named and refused. Root
 * installs and `--now` are the Docker end-to-end, not this suite.
 */

return new Test(
   description: '`project startup`: stages the units and the install commands without root; names an unsupported init; refuses a bad account',
   test: function () {
      $Command = new ProjectCommand;
      $probe = static function (array $arguments, array $options = []) use ($Command): array {
         $Host = new Output('php://memory');
         $Terminal = CLI->Terminal;
         $Restore = $Terminal->Output;
         $Terminal->Output = $Host;
         try {
            $result = $Command->run($arguments, $options);
         }
         finally {
            $Terminal->Output = $Restore;
         }
         rewind($Host->stream);
         return [$result, (string) stream_get_contents($Host->stream)];
      };

      $project = 'Demo/HTTP_Server_CLI';
      $unit = 'bootgly-Demo-HTTP_Server_CLI.service';
      $workBase = Temporaries::reserve('startup-units');
      $storageBase = "{$workBase}/storage";
      $projectRoot = "{$workBase}/projects/{$project}/storage";
      $staging = "{$projectRoot}/systemd";
      $staged = "{$staging}/{$unit}";
      $removeTree = static function (string $path) use (&$removeTree): void {
         if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
         }
         $entries = @scandir($path);
         if ($entries === false) {
            return;
         }
         foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $removeTree("{$path}/{$entry}");
         }
         @rmdir($path);
      };
      mkdir("{$workBase}/storage", 0755, true);
      mkdir("{$workBase}/projects/{$project}/configs/database", 0755, true);
      mkdir("{$workBase}/projects/{$project}/configs/kv", 0755, true);
      file_put_contents(
         "{$workBase}/projects/Bootgly.projects.php",
         "<?php return ['{$project}' => ['interfaces' => ['WPI']]];"
      );
      file_put_contents("{$workBase}/projects/{$project}/HTTP_Server_CLI.Project.php", <<<'PROJECT'
<?php
use Bootgly\API\Projects\Project;
return new Project(
   boot: static function (): void {
      // Modes::Foreground
   },
   exportable: false,
   name: 'HTTP_Server_CLI'
);
PROJECT);
      $stageProbe = static function (array $arguments, array $options = [], array $env = []) use ($workBase, $storageBase): array {
         $bootstrap = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', $argv[2]);
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[3], '/') . '/autoboot.php';
$Command = new Bootgly\commands\ProjectCommand;
$Host = new Bootgly\CLI\Terminal\Output('php://memory');
$Terminal = Bootgly\CLI->Terminal;
$Restore = $Terminal->Output;
$Terminal->Output = $Host;
$args = json_decode($argv[4], true);
$opts = json_decode($argv[5], true);
try {
   $result = $Command->run($args, $opts);
}
finally {
   $Terminal->Output = $Restore;
}
rewind($Host->stream);
echo json_encode(['result' => $result, 'output' => (string) stream_get_contents($Host->stream)]);
PHP;
         $childEnv = getenv();
         unset($childEnv['BOOTGLY_STORAGE_DIR'], $childEnv['SUDO_USER']);
         foreach ($env as $key => $value) {
            if ($value === null) {
               unset($childEnv[$key]);
            }
            else {
               $childEnv[$key] = $value;
            }
         }
         $pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-r', $bootstrap, $workBase, $storageBase, BOOTGLY_ROOT_BASE, json_encode($arguments), json_encode($options)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $workBase,
            $childEnv
         );
         if (is_resource($Process) === false) {
            return [false, ''];
         }
         $stdout = (string) stream_get_contents($pipes[1]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         proc_close($Process);
         $decoded = json_decode($stdout, true);

         return is_array($decoded)
            ? [(bool) ($decoded['result'] ?? false), (string) ($decoded['output'] ?? '')]
            : [false, $stdout];
      };
      $systemd = Inits::detect() === Inits::Systemd;
      // ! A box where the feature was used for real has the unit installed:
      //   the "nothing installed" probes would answer about that unit instead
      $installed = is_file(Service::$directory . $unit);
      // ! The invoking shell's sudo trail must not leak into the staged account
      $sudo = getenv('SUDO_USER');
      putenv('SUDO_USER');
      // ! …nor a storage directory of the invoking shell into the staged unit
      $inherited = getenv('BOOTGLY_STORAGE_DIR');
      putenv('BOOTGLY_STORAGE_DIR');

      try {
         // # A bad account is refused before anything is written
         [$result, $output] = $probe(['startup', $project], ['user' => 'bootgly-no-such-account']);

         yield assert(
            assertion: $result === false && str_contains($output, 'Unknown user') && is_file($staged) === false,
            description: '--user naming an unknown account is refused and nothing is staged'
         );

         [$result, $output] = $probe(['startup', $project], ['user' => true]);

         yield assert(
            assertion: $result === false && str_contains($output, 'Invalid --user value'),
            description: 'a bare --user is refused, not ignored'
         );

         // # Conflicting or invalid --wait options are refused before anything is written
         [$conflictResult, $conflictOutput] = $probe(['startup', $project], ['wait' => 'auto', 'no-wait' => true]);
         [$badWaitResult, $badWaitOutput] = $probe(['startup', $project], ['wait' => 'http://u:secret@example.test:80']);

         yield assert(
            assertion: $conflictResult === false && str_contains($conflictOutput, 'Cannot combine')
               && $badWaitResult === false && str_contains($badWaitOutput, 'Invalid')
               && str_contains($badWaitOutput, 'secret') === false,
            description: 'startup refuses conflicting --wait/--no-wait and malformed --wait targets without leaking credentials'
         );

         // # A storage directory the boot took from the environment travels in all
         //   units — server, schedule worker, and queue worker: a service starts with
         //   none of the caller's variables — with or without its trailing separator;
         //   one the boot did not take (a pre-defined constant won) does not
         $base = rtrim(BOOTGLY_STORAGE_DIR, '/');
         $Compose = new ReflectionMethod(ProjectCommand::class, 'compose');
         $compose = static function (string $value) use ($Command, $Compose, $project): array {
            putenv("BOOTGLY_STORAGE_DIR={$value}");
            try {
               $Services = $Compose->invoke($Command, $project, BOOTGLY_WORKING_DIR . "projects/{$project}/", 'deploy', true);
            }
            finally {
               putenv('BOOTGLY_STORAGE_DIR');
            }

            return array_map(static fn (Service $Service): array => $Service->environment, $Services);
         };
         $carried = ['BOOTGLY_STORAGE_DIR' => $base];
         $allCandidates = $Compose->invoke($Command, $project, BOOTGLY_WORKING_DIR . "projects/{$project}/", 'deploy', true);

         yield assert(
            assertion: $compose($base) === [$carried, $carried, $carried]
               && $compose("{$base}/") === [$carried, $carried, $carried]
               && $compose('/somewhere/else') === [[], [], []]
               && $compose('') === [[], [], []]
               && $allCandidates[1]->environment === []
               && $allCandidates[1]->reload === '/bin/kill -USR2 $MAINPID'
               && $allCandidates[2]->unit === 'bootgly-Demo-HTTP_Server_CLI.queue.service'
               && $allCandidates[2]->reload === ''
               && $allCandidates[2]->environment === [],
            description: 'the server, schedule and queue units carry the storage directory the boot took from the environment; schedule carries ExecReload and queue omits it'
         );

         // # The platform decides the rest
         [$result, $output] = $stageProbe(['startup', $project]);

         if ($systemd === true) {
            $account = posix_getpwuid(posix_geteuid());
            $user = $account === false ? '' : $account['name'];
            $rendered = is_file($staged) ? (string) file_get_contents($staged) : '';

            yield assert(
               assertion: $result === false && is_file($staged)
                  && str_contains($rendered, "User={$user}\n")
                  && str_contains($rendered, 'ExecStart=' . PHP_BINARY . ' ')
                  && str_contains($rendered, " project {$project} start -f --wait=auto\n")
                  && str_contains($rendered, 'After=network-online.target postgresql.service mysql.service mysqld.service mariadb.service redis.service redis-server.service valkey.service')
                  && str_contains($rendered, "StartLimitIntervalSec=0\n")
                  && str_contains($rendered, "Restart=always\n")
                  && str_contains($rendered, 'StartLimitBurst=') === false
                  && str_contains($rendered, 'Environment=') === false
                  && str_contains($output, 'needs root')
                  && str_contains($output, 'sudo install -m 0644 -o root -g root ')
                  && str_contains($output, "sudo systemctl enable {$unit}")
                  && str_contains($output, '--now') === false,
               description: 'without root the unit is staged under projects/<Name>/storage/systemd with Restart=always, StartLimitIntervalSec=0, --wait=auto, DB+Redis After=, and install commands — got: ' . $output
            );

            // # --no-wait omits --wait; explicit --wait + --wait-timeout appear in ExecStart=
            @unlink($staged);
            [, $noWaitOut] = $stageProbe(['startup', $project], ['no-wait' => true]);
            $noWaitRendered = is_file($staged) ? (string) file_get_contents($staged) : '';
            @unlink($staged);
            $stageProbe(['startup', $project], ['wait' => '127.0.0.1:5432,unix:///run/redis.sock', 'wait-timeout' => '15']);
            $customWaitRendered = is_file($staged) ? (string) file_get_contents($staged) : '';

            yield assert(
               assertion: str_contains($noWaitRendered, " project {$project} start -f\n")
                  && str_contains($noWaitRendered, '--wait') === false
                  && str_contains($customWaitRendered, " project {$project} start -f --wait=127.0.0.1:5432,unix:///run/redis.sock --wait-timeout=15\n")
                  && str_contains($noWaitOut, $staged),
               description: '--no-wait omits --wait from ExecStart=; explicit --wait and --wait-timeout are emitted verbatim'
            );

            // # compose()/startup/unstartup/status never execute queues.php; startup emits --wait=auto only for non-symlink queues.php
            $sideEffectMarker = "{$workBase}/queues-side-effect.marker";
            $queueFile = "{$workBase}/projects/{$project}/queues.php";
            $queueRealTarget = "{$workBase}/real-queues.php";
            @unlink($queueFile);
            @unlink($sideEffectMarker);
            file_put_contents($queueFile, "<?php\nfile_put_contents('{$sideEffectMarker}', 'ran');\nreturn ['driver' => 'redis', 'host' => '127.0.0.1', 'port' => 6399];\n");
            @unlink($staged);
            $stageProbe(['startup', $project]);
            $autoWithQueue = is_file($staged) ? (string) file_get_contents($staged) : '';
            @unlink($staged);
            $stageProbe(['startup', $project], ['no-wait' => true]);
            @unlink($staged);
            $stageProbe(['startup', $project], ['wait' => '127.0.0.1:6399']);
            $stageProbe(['unstartup', $project]);
            $stageProbe(['status', $project]);
            $markerAfterRegular = is_file($sideEffectMarker);
            @unlink($queueFile);

            // Regular non-symlink vs symlinked queues.php without configs/database or configs/kv
            $noCfgProject = 'Demo/SymQueueOnly';
            $regQueueProject = 'Demo/RegQueueOnly';
            mkdir("{$workBase}/projects/{$noCfgProject}", 0755, true);
            mkdir("{$workBase}/projects/{$regQueueProject}", 0755, true);
            file_put_contents(
               "{$workBase}/projects/Bootgly.projects.php",
               "<?php return ['{$project}' => ['interfaces' => ['WPI']], '{$noCfgProject}' => ['interfaces' => ['CLI']], '{$regQueueProject}' => ['interfaces' => ['CLI']]];"
            );
            file_put_contents("{$workBase}/projects/{$noCfgProject}/SymQueueOnly.Project.php", "<?php\nuse Bootgly\\API\\Projects\\Project;\nreturn new Project(boot: static function (): void {}, exportable: false, name: 'SymQueueOnly');\n");
            file_put_contents("{$workBase}/projects/{$regQueueProject}/RegQueueOnly.Project.php", "<?php\nuse Bootgly\\API\\Projects\\Project;\nreturn new Project(boot: static function (): void {}, exportable: false, name: 'RegQueueOnly');\n");
            file_put_contents("{$workBase}/projects/{$regQueueProject}/queues.php", "<?php\nfile_put_contents('{$sideEffectMarker}', 'reg-only-ran');\nreturn ['driver' => 'redis', 'host' => '127.0.0.1', 'port' => 6399];\n");
            $stageProbe(['startup', $regQueueProject]);
            $regQueueUnit = "{$workBase}/projects/{$regQueueProject}/storage/systemd/bootgly-Demo-RegQueueOnly.queue.service";
            $regQueueRendered = is_file($regQueueUnit) ? (string) file_get_contents($regQueueUnit) : '';
            $markerAfterRegOnly = is_file($sideEffectMarker);
            @unlink("{$workBase}/projects/{$regQueueProject}/queues.php");

            file_put_contents($queueRealTarget, "<?php\nfile_put_contents('{$sideEffectMarker}', 'sym-ran');\nreturn ['driver' => 'redis', 'host' => '127.0.0.1', 'port' => 6399];\n");
            symlink($queueRealTarget, "{$workBase}/projects/{$noCfgProject}/queues.php");
            $stageProbe(['startup', $noCfgProject]);
            $symQueueUnit = "{$workBase}/projects/{$noCfgProject}/storage/systemd/bootgly-Demo-SymQueueOnly.queue.service";
            $symQueueRendered = is_file($symQueueUnit) ? (string) file_get_contents($symQueueUnit) : '';
            $markerAfterSymlink = is_file($sideEffectMarker);
            @unlink("{$workBase}/projects/{$noCfgProject}/queues.php");
            @unlink($queueRealTarget);

            file_put_contents(
               "{$workBase}/projects/Bootgly.projects.php",
               "<?php return ['{$project}' => ['interfaces' => ['WPI']]];"
            );
            @unlink($staged);
            @unlink("{$staging}/bootgly-Demo-HTTP_Server_CLI.queue.service");
            @rmdir($staging);

            yield assert(
               assertion: $markerAfterRegular === false
                  && $markerAfterRegOnly === false
                  && $markerAfterSymlink === false
                  && str_contains($autoWithQueue, " project {$project} start -f --wait=auto\n")
                  && $regQueueRendered !== ''
                  && str_contains($regQueueRendered, " project {$regQueueProject} queue run --wait=auto\n")
                  && $symQueueRendered !== ''
                  && str_contains($symQueueRendered, '--wait') === false,
               description: 'startup, startup --no-wait, startup --wait=targets, unstartup, and status never execute queues.php; --wait=auto is emitted for regular non-symlink queues.php only (even without configs/database or configs/kv)'
            );

            // # …and `--now` reaches the printed command only when asked for
            [, $nowOutput] = $stageProbe(['startup', $project], ['now' => true]);
            [$valueResult, $valueOutput] = $stageProbe(['startup', $project], ['now' => 'yes']);

            yield assert(
               assertion: str_contains($nowOutput, "sudo systemctl enable --now {$unit}")
                  && $valueResult === false && str_contains($valueOutput, 'Invalid --now value'),
               description: '--now is printed only when asked, and a valued --now is refused'
            );

            // # …and the staged unit has the line, right before the command; when
            //   BOOTGLY_STORAGE_DIR comes from the environment, staging honors
            //   <BOOTGLY_STORAGE_DIR>/projects/<slug>/systemd/ too; a mismatched
            //   env value is ignored and staging stays in projects/<Name>/storage/systemd/
            $envStaged = "{$storageBase}/projects/Demo~HTTP_Server_CLI/systemd/{$unit}";
            @unlink($staged);
            @unlink($envStaged);
            [, $movedOutput] = $stageProbe(['startup', $project], [], ['BOOTGLY_STORAGE_DIR' => $storageBase]);
            $moved = is_file($envStaged) ? (string) file_get_contents($envStaged) : '';
            @unlink($envStaged);
            @unlink($staged);
            [, $ignoredOutput] = $stageProbe(['startup', $project], [], ['BOOTGLY_STORAGE_DIR' => '/somewhere/else']);
            $ignored = is_file($staged) ? (string) file_get_contents($staged) : '';

            yield assert(
               assertion: str_contains($moved, "Environment=\"BOOTGLY_STORAGE_DIR={$storageBase}\"\nExecStart=" . PHP_BINARY . ' ')
                  && str_contains($movedOutput, $envStaged)
                  && $ignored !== '' && str_contains($ignored, 'Environment=') === false
                  && str_contains($ignoredOutput, $staged),
               description: 'BOOTGLY_STORAGE_DIR from the environment propagates into the staged unit and relocates staging to <BOOTGLY_STORAGE_DIR>/projects/<slug>/systemd/, while a mismatched env value stays project-local'
            );

            // # A caller's SUDO_USER means nothing below root — the staged account stays the caller's
            @unlink($staged);
            [$sudoResult, $sudoOutput] = $stageProbe(['startup', $project], [], ['SUDO_USER' => 'root']);
            $sudoRendered = is_file($staged) ? (string) file_get_contents($staged) : '';

            yield assert(
               assertion: $sudoResult === false && str_contains($sudoRendered, "User={$user}\n")
                  && str_contains($sudoRendered, 'User=root') === false,
               description: 'SUDO_USER exported by a non-root caller never reaches User='
            );

            // # The staging directory is refused when it is a link — root installs out of it
            @unlink($staged);
            @unlink("{$staging}/bootgly-Demo-HTTP_Server_CLI.queue.service");
            @rmdir($staging);
            $elsewhere = Temporaries::reserve('staging');
            symlink($elsewhere, $staging);
            [$linkResult, $linkOutput] = $stageProbe(['startup', $project]);
            $planted = is_file("{$elsewhere}/{$unit}");
            @unlink($staging);
            @rmdir($elsewhere);

            yield assert(
               assertion: $linkResult === false && str_contains($linkOutput, 'Refusing to stage') && $planted === false,
               description: 'a symlinked projects/<Name>/storage/systemd is refused and nothing is written through it'
            );

            // # …and when others can write it
            mkdir($staging, 0777);
            chmod($staging, 0777);
            [$modeResult, $modeOutput] = $stageProbe(['startup', $project]);
            $written = is_file($staged);
            @unlink($staged);
            @unlink("{$staging}/bootgly-Demo-HTTP_Server_CLI.queue.service");
            @rmdir($staging);

            yield assert(
               assertion: $modeResult === false && str_contains($modeOutput, 'Refusing to stage') && $written === false,
               description: 'a group- or world-writable projects/<Name>/storage/systemd is refused'
            );

            // # Units at this project's path that are not its own: named, never touched
            $scratch = Temporaries::reserve('units') . '/';
            $directory = Service::$directory;
            Service::$directory = $scratch;
            try {
               $Foreign = new Service('bootgly-Demo-HTTP_Server_CLI', 'Other/Project', '/srv/other-kit', 'x', ['/bin/true'], 'deploy');
               $Foreign->install();
               [$foreignStatus, $foreignStatusOutput] = $probe(['status', $project]);
               [$foreignRemove, $foreignRemoveOutput] = $probe(['unstartup', $project]);
               $kept = is_file($scratch . 'bootgly-Demo-HTTP_Server_CLI.service');
               unlink($scratch . 'bootgly-Demo-HTTP_Server_CLI.service');

               symlink('/dev/null', $scratch . 'bootgly-Demo-HTTP_Server_CLI.service');
               [$maskedStatus, $maskedStatusOutput] = $probe(['status', $project]);
               [$maskedStart, $maskedStartOutput] = $probe(['startup', $project]);
               $link = is_link($scratch . 'bootgly-Demo-HTTP_Server_CLI.service');
               unlink($scratch . 'bootgly-Demo-HTTP_Server_CLI.service');

               // ! …and an unstamped one, which startup never wrote
               file_put_contents($scratch . 'bootgly-Demo-HTTP_Server_CLI.service', "[Unit]\nDescription=legacy\n");
               [$legacyRemove, $legacyRemoveOutput] = $probe(['unstartup', $project]);
               $legacyKept = is_file($scratch . 'bootgly-Demo-HTTP_Server_CLI.service');
               unlink($scratch . 'bootgly-Demo-HTTP_Server_CLI.service');

               yield assert(
                  assertion: $foreignStatus === true && str_contains($foreignStatusOutput, 'Other/Project')
                     && str_contains($foreignStatusOutput, 'no service is installed') === false
                     && $foreignRemove === false && str_contains($foreignRemoveOutput, 'left alone') && $kept === true
                     && $maskedStatus === true && str_contains($maskedStatusOutput, 'masked')
                     && $maskedStart === false && str_contains($maskedStartOutput, 'not this project') && $link === true
                     && $legacyRemove === false && str_contains($legacyRemoveOutput, 'no Bootgly stamp') && $legacyKept === true,
                  description: 'status and unstartup name a foreign unit and leave it (not a success); a masked unit is named and startup refuses it; an unstamped unit is named, left alone and not a success — got: ' . $foreignRemoveOutput . $maskedStartOutput . $legacyRemoveOutput
               );

               // # A registered project whose directory is gone is still managed by name
               $Registry = new ReflectionProperty(Projects::class, 'registry');
               $memo = $Registry->getValue();
               $Registry->setValue(null, [...Projects::read(), 'Ghost/Project' => ['interfaces' => ['WPI']]]);
               try {
                  [$ghostResult, $ghostOutput] = $probe(['status', 'Ghost/Project']);
               }
               finally {
                  $Registry->setValue(null, $memo);
               }

               yield assert(
                  assertion: $ghostResult === true && str_contains($ghostOutput, 'directory is gone')
                     && str_contains($ghostOutput, 'no service is installed'),
                  description: 'a registered project whose directory is gone is managed by name, with its own Note'
               );
            }
            finally {
               Service::$directory = $directory;
               @unlink($scratch . 'bootgly-Demo-HTTP_Server_CLI.service');
               @unlink($staged);
               @rmdir($scratch);
            }

            // # status and unstartup answer honestly when nothing is installed
            [$statusResult, $statusOutput] = $probe(['status', $project]);
            [$removeResult, $removeOutput] = $probe(['unstartup', $project]);

            yield assert(
               assertion: $installed === true
                  || ($statusResult === true && str_contains($statusOutput, 'no service is installed')
                     && $removeResult === true && str_contains($removeOutput, 'no service is installed')),
               description: $installed === true
                  ? 'skipped: the demo unit is installed on this machine'
                  : 'status and unstartup report that no service is installed'
            );

            // # A unit outlives its project: a path-safe name that is no longer
            //   registered is still managed by name; an unsafe one is refused
            [$orphanResult, $orphanOutput] = $probe(['status', 'NoSuchProject']);
            [$unsafeResult, $unsafeOutput] = $probe(['unstartup', '../etc']);

            yield assert(
               assertion: $orphanResult === true && str_contains($orphanOutput, 'is not registered')
                  && str_contains($orphanOutput, 'no service is installed')
                  && $unsafeResult === false && str_contains($unsafeOutput, 'Invalid project path'),
               description: 'status manages an unregistered name by path; an unsafe path is refused'
            );
         }
         else {
            // ! The command is printed shell-ready: its project path quoted
            $quoted = escapeshellarg($project);

            yield assert(
               assertion: $result === false && str_contains($output, 'only systemd is supported')
                  && str_contains($output, "project {$quoted} start -f") && is_file($staged) === false,
               description: 'an unsupported platform is named, with the command a service must run — got: ' . $output
            );

            yield assert(
               assertion: $probe(['status', $project])[0] === false && $probe(['unstartup', $project])[0] === false,
               description: 'status and unstartup refuse on the same platform gate'
            );
         }
      }
      finally {
         if ($sudo !== false) {
            putenv("SUDO_USER={$sudo}");
         }
         putenv($inherited !== false ? "BOOTGLY_STORAGE_DIR={$inherited}" : 'BOOTGLY_STORAGE_DIR');
         $removeTree($workBase);
      }
   },
   // ! Root takes the install branch for real — never from a test suite
   skip: posix_geteuid() === 0
);
