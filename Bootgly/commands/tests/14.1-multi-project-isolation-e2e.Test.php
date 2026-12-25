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


use const BOOTGLY_ROOT_BASE;
use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use function array_diff;
use function array_key_exists;
use function array_map;
use function array_values;
use function assert;
use function chmod;
use function clearstatcache;
use function count;
use function decoct;
use function end;
use function escapeshellarg;
use function exec;
use function explode;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function glob;
use function hrtime;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function lstat;
use function mkdir;
use function mktime;
use function posix_geteuid;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function realpath;
use function rmdir;
use function scandir;
use function shell_exec;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function stream_get_contents;
use function stream_set_blocking;
use function trim;
use function umask;
use function unlink;
use function usleep;
use Closure;
use InvalidArgumentException;

use Bootgly\ACI\Process\Service;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;


return new Test(
   description: 'End-to-end two-project kit isolation: schedule, queues, sessions, JWT, ACL pids/cache/uploads, fail-loud worker, FIFO, state concurrency/recovery, systemd units, Decimal/literal match, and RateLimit',
   skip: function_exists('proc_open') === false,
   test: function () {
      $base = (string) realpath(Temporaries::reserve('multi-project-e2e'));
      $kit = "{$base}/kit";
      $storage = "{$kit}/storage";
      $alphaStorage = "{$kit}/projects/Alpha/storage";
      $betaStorage = "{$kit}/projects/Beta/storage";
      $aclKit = "{$base}/acl-kit";
      $aclStorage = "{$aclKit}/storage";
      $outDir = "{$kit}/out";
      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : -1;
      $fallbackDirs = [];

      $purge = static function (string $path) use (&$purge): void {
         if ($path === '') {
            return;
         }
         if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
         }
         if (is_dir($path) === false) {
            return;
         }
         @chmod($path, 0700);
         foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
            /** @var Closure(string): void $purge */
            $purge($path . DIRECTORY_SEPARATOR . $entry);
         }
         @rmdir($path);
      };

      // ! Build a real two-project kit (`Alpha` and `Beta`)
      mkdir($storage, 0700, true);
      mkdir($outDir, 0755, true);
      mkdir("{$kit}/projects/Alpha/configs/database", 0755, true);
      mkdir("{$kit}/projects/Alpha/configs/cache", 0755, true);
      mkdir("{$kit}/projects/Beta/configs/kv", 0755, true);

      file_put_contents("{$kit}/projects/Bootgly.projects.php", <<<'PHP'
<?php
return [
   'Alpha' => ['interfaces' => ['WPI']],
   'Beta'  => ['interfaces' => ['WPI']],
];
PHP);

      foreach (['Alpha', 'Beta'] as $projectName) {
         file_put_contents("{$kit}/projects/{$projectName}/{$projectName}.Project.php", <<<PHP
<?php
use Bootgly\\API\\Projects\\Project;

return new Project(
   boot: static function (): void {
      echo 'BOOT_ENTRY_RAN:{$projectName};';
   },
   exportable: false,
   name: '{$projectName}'
);
PHP);
      }

      // ! Both projects define the SAME schedule job id (`cleanup`) with ->lock()
      file_put_contents("{$kit}/projects/Alpha/schedule.php", <<<PHP
<?php
use Bootgly\\ABI\\Context;
use Bootgly\\ACI\\Schedule;
use Bootgly\\ACI\\Schedule\\Catchups;

return static function (Schedule \$Schedule): void {
   \$Schedule->add('cleanup', static function (): void {
      \$marker = '{$outDir}/alpha-locked';
      \$peer = '{$outDir}/beta-ran';
      file_put_contents(\$marker, Context::\$project);
      \$deadline = hrtime(true) + 4_000_000_000;
      while (is_file(\$peer) === false && hrtime(true) < \$deadline) {
         usleep(10_000);
      }
      \$folder = defined('BOOTGLY_PROJECT') ? BOOTGLY_PROJECT->folder : 'none';
      file_put_contents('{$outDir}/schedule-alpha.log', "{\$folder}|" . Context::\$project . '|' . (is_file(\$peer) ? 'concurrent' : 'timeout'));
   })->repeat('* * * * *')->lock()->recover(Catchups::Once);
};
PHP);

      file_put_contents("{$kit}/projects/Beta/schedule.php", <<<PHP
<?php
use Bootgly\\ABI\\Context;
use Bootgly\\ACI\\Schedule;
use Bootgly\\ACI\\Schedule\\Catchups;

return static function (Schedule \$Schedule): void {
   \$Schedule->add('cleanup', static function (): void {
      \$folder = defined('BOOTGLY_PROJECT') ? BOOTGLY_PROJECT->folder : 'none';
      file_put_contents('{$outDir}/schedule-beta.log', "{\$folder}|" . Context::\$project);
      file_put_contents('{$outDir}/beta-ran', Context::\$project);
   })->repeat('* * * * *')->lock()->recover(Catchups::Once);
};
PHP);

      // ! Both projects define queues.php with NO explicit path (proving default per-project
      //   projects/<Name>/storage/queues isolation) and distinct handlers on queue `default`
      file_put_contents("{$kit}/projects/Alpha/queues.php", <<<PHP
<?php
use Bootgly\\ABI\\Context;
use Bootgly\\ACI\\Queues\\Handler;
use Bootgly\\ACI\\Queues\\Job;

if (class_exists('E2EAlphaDefaultHandler', false) === false) {
   final class E2EAlphaDefaultHandler implements Handler
   {
      public function handle (Job \$Job): void
      {
         \$folder = defined('BOOTGLY_PROJECT') ? BOOTGLY_PROJECT->folder : 'none';
         \$tag = (string) (\$Job->payload['tag'] ?? '');
         file_put_contents('{$outDir}/queue-alpha.log', "{\$folder}|" . Context::\$project . "|{\$tag}\\n", FILE_APPEND | LOCK_EX);
      }
   }
}

return [
   'driver' => 'file',
];
PHP);

      file_put_contents("{$kit}/projects/Beta/queues.php", <<<PHP
<?php
use Bootgly\\ABI\\Context;
use Bootgly\\ACI\\Queues\\Handler;
use Bootgly\\ACI\\Queues\\Job;

if (class_exists('E2EBetaDefaultHandler', false) === false) {
   final class E2EBetaDefaultHandler implements Handler
   {
      public function handle (Job \$Job): void
      {
         \$folder = defined('BOOTGLY_PROJECT') ? BOOTGLY_PROJECT->folder : 'none';
         \$tag = (string) (\$Job->payload['tag'] ?? '');
         file_put_contents('{$outDir}/queue-beta.log', "{\$folder}|" . Context::\$project . "|{\$tag}\\n", FILE_APPEND | LOCK_EX);
      }
   }
}

return [
   'driver' => 'file',
];
PHP);

      $bootstrap = <<<'PHP'
putenv('COLUMNS=200');
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[3], '/') . '/autoboot.php';
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\QueueCommand, Script: Bootgly\CLI);
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\ScheduleCommand, Script: Bootgly\CLI);
$Project = new Bootgly\commands\ProjectCommand;
PHP;

      /**
       * Spawn an isolated PHP child booted against the scratch kit and storage root.
       *
       * @param list<string> $extraArgs
       * @return array{0:int,1:string,2:string}
       */
      $runChild = static function (string $storageDir, string $code, array $extraArgs = [], null|string $kitDir = null) use ($kit, $bootstrap): array {
         $activeKit = $kitDir ?? $kit;
         $pipes = [];
         $Process = proc_open(
            array_values([PHP_BINARY, '-d', 'opcache.jit=0', '-r', "{$bootstrap}\n{$code}", $activeKit, $storageDir, BOOTGLY_ROOT_BASE, ...$extraArgs]),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $activeKit
         );
         if (is_resource($Process) === false) {
            return [-1, '', 'proc_open failed'];
         }
         $stdout = (string) stream_get_contents($pipes[1]);
         $stderr = (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $exit = proc_close($Process);

         return [$exit, $stdout, $stderr];
      };

      try {
         // # Criterion 1 — Concurrent same-named schedule (`cleanup` + lock) and same-named queue (`default`)
         $tsAlpha = mktime(12, 0, 0, 6, 15, 2026);
         $tsBeta = mktime(12, 5, 0, 6, 15, 2026);

         $schedRunner = <<<'PHP'
$name = $argv[4];
$ts = (int) $argv[5];
$File = BOOTGLY_WORKING_DIR . "projects/{$name}/{$name}.Project.php";
$Proj = require $File;
$Proj->mount();
$Schedule = new Bootgly\ACI\Schedule();
$Register = require BOOTGLY_WORKING_DIR . "projects/{$name}/schedule.php";
$Register($Schedule);
$Schedule->tick($ts);
PHP;

         $pipesA = [];
         $ProcessA = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', "{$bootstrap}\n{$schedRunner}", $kit, $storage, BOOTGLY_ROOT_BASE, 'Alpha', (string) $tsAlpha],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipesA,
            $kit
         );
         $deadline = hrtime(true) + 4_000_000_000;
         while (is_file("{$outDir}/alpha-locked") === false && hrtime(true) < $deadline) {
            usleep(10_000);
         }

         // @ While Alpha is actively holding its `cleanup` lock, Beta runs its own locked `cleanup`
         [$schedExitB, , $schedErrB] = $runChild($storage, $schedRunner, ['Beta', (string) $tsBeta]);

         $schedExitA = -1;
         $schedErrA = '';
         if (is_resource($ProcessA)) {
            stream_get_contents($pipesA[1]);
            $schedErrA = (string) stream_get_contents($pipesA[2]);
            fclose($pipesA[1]);
            fclose($pipesA[2]);
            $schedExitA = proc_close($ProcessA);
         }

         $alphaStatePath = "{$alphaStorage}/schedule/state.json";
         $betaStatePath = "{$betaStorage}/schedule/state.json";
         $alphaState = json_decode((string) @file_get_contents($alphaStatePath), true);
         $betaState = json_decode((string) @file_get_contents($betaStatePath), true);

         yield assert(
            assertion: $schedExitA === 0
               && $schedExitB === 0
               && is_file("{$alphaStorage}/schedule/cleanup.lock") === true
               && is_file("{$betaStorage}/schedule/cleanup.lock") === true
               && is_file("{$storage}/schedule/state.json") === false
               && is_dir("{$storage}/projects") === false
               && is_array($alphaState) && ($alphaState['cleanup'] ?? null) === $tsAlpha
               && is_array($betaState) && ($betaState['cleanup'] ?? null) === $tsBeta
               && @file_get_contents("{$outDir}/schedule-alpha.log") === 'Alpha|Alpha|concurrent'
               && @file_get_contents("{$outDir}/schedule-beta.log") === 'Beta|Beta',
            description: "Criterion 1a: Alpha and Beta run locked `cleanup` schedules concurrently in isolated projects/<Name>/storage/schedule/ ignoring BOOTGLY_STORAGE_DIR (errA={$schedErrA}, errB={$schedErrB})"
         );

         // @ Seed one job on queue `default` in Alpha and one in Beta (default Config -> projects/<Name>/storage/queues)
         $seedQueue = <<<'PHP'
$name = $argv[4];
$handler = $argv[5];
$tag = $argv[6];
$Proj = require BOOTGLY_WORKING_DIR . "projects/{$name}/{$name}.Project.php";
$Proj->mount();
require_once BOOTGLY_WORKING_DIR . "projects/{$name}/queues.php";
$Queues = new Bootgly\ACI\Queues();
$Queues->fetch('default')->enqueue(new Bootgly\ACI\Queues\Job($handler, ['tag' => $tag]));
echo $Queues->Config->path;
PHP;
         [$seedExitA, $queuePathA] = $runChild($storage, $seedQueue, ['Alpha', 'E2EAlphaDefaultHandler', 'from-alpha']);
         [$seedExitB, $queuePathB] = $runChild($storage, $seedQueue, ['Beta', 'E2EBetaDefaultHandler', 'from-beta']);

         $alphaReadyBefore = glob("{$alphaStorage}/queues/default/ready/*.job") ?: [];
         $betaReadyBefore = glob("{$betaStorage}/queues/default/ready/*.job") ?: [];

         // @ Drain Alpha and Beta `default` queues concurrently via ProjectCommand
         $drainCode = "exit(\$Project->run([\$argv[4], 'queue', 'run', 'default'], ['workers' => '1', 'stop-when-empty' => true, 'sleep' => '0.02']) ? 0 : 1);";
         $qPipesA = [];
         $qPipesB = [];
         $QProcessA = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', "{$bootstrap}\n{$drainCode}", $kit, $storage, BOOTGLY_ROOT_BASE, 'Alpha'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $qPipesA,
            $kit
         );
         $QProcessB = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', "{$bootstrap}\n{$drainCode}", $kit, $storage, BOOTGLY_ROOT_BASE, 'Beta'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $qPipesB,
            $kit
         );
         $qExitA = -1;
         $qExitB = -1;
         $qOutA = '';
         $qOutB = '';
         if (is_resource($QProcessA)) {
            $qOutA = (string) stream_get_contents($qPipesA[1]);
            stream_get_contents($qPipesA[2]);
            fclose($qPipesA[1]);
            fclose($qPipesA[2]);
            $qExitA = proc_close($QProcessA);
         }
         if (is_resource($QProcessB)) {
            $qOutB = (string) stream_get_contents($qPipesB[1]);
            stream_get_contents($qPipesB[2]);
            fclose($qPipesB[1]);
            fclose($qPipesB[2]);
            $qExitB = proc_close($QProcessB);
         }

         yield assert(
            assertion: $seedExitA === 0 && $seedExitB === 0
               && $queuePathA === "{$alphaStorage}/queues"
               && $queuePathB === "{$betaStorage}/queues"
               && count($alphaReadyBefore) === 1
               && count($betaReadyBefore) === 1
               && is_dir("{$storage}/queues") === false
               && is_dir("{$storage}/projects") === false
               && $qExitA === 0 && $qExitB === 0
               && str_contains($qOutA . $qOutB, 'BOOT_ENTRY_RAN') === false
               && trim((string) @file_get_contents("{$outDir}/queue-alpha.log")) === 'Alpha|Alpha|from-alpha'
               && trim((string) @file_get_contents("{$outDir}/queue-beta.log")) === 'Beta|Beta|from-beta',
            description: 'Criterion 1b: Alpha and Beta drain same-named queue `default` concurrently with distinct handlers under isolated projects/<Name>/storage/queues/'
         );

         // # Criterion 2 — Session (File, Cache, PHPSID_<hash8> cookie), Router\MCP, and JWT\Vault isolation between Alpha and Beta
         $c2AlphaCode = <<<'PHP'
use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\API\RPC;
use Bootgly\API\Security\JWT;
use Bootgly\API\Security\JWT\Failures;
use Bootgly\API\Security\JWT\Tokens;
use Bootgly\API\Security\JWT\Usage;
use Bootgly\API\Security\JWT\Vault;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache as CacheSession;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File as FileSession;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();

$sessionsDir = Context::locate('sessions');
$cookieName = Session::resolve();
$expectedCookie = 'PHPSID_' . substr(hash('sha256', Context::identify()), 0, 8);
$FileA = new FileSession();
$fileSid = bin2hex(random_bytes(16));
$filePayload = serialize(['project' => 'Alpha', 'user' => 1]);
$fileOk = $FileA->write($fileSid, $filePayload) && $FileA->read($fileSid) === $filePayload;
$fileSecretHash = hash('sha256', (string) @file_get_contents("{$sessionsDir}/.secret"));

$hasOpenssl = function_exists('openssl_encrypt');
$cacheSid = '';
$cacheOk = true;
$cacheKeyHash = '';
if ($hasOpenssl) {
   $CacheA = new CacheSession();
   $cacheSid = bin2hex(random_bytes(16));
   $cachePayload = serialize(['project' => 'Alpha', 'handler' => 'cache']);
   $cacheOk = $CacheA->write($cacheSid, $cachePayload) && $CacheA->read($cacheSid) === $cachePayload;
   $cacheKeyHash = hash('sha256', (string) @file_get_contents("{$sessionsDir}/.cache.key"));
}

$hasSysv = extension_loaded('shmop') === true && extension_loaded('sysvsem') === true;
$mcpPrefix = '';
$mcpSegment = 0;
$mcpStampsSegment = 0;
if ($hasSysv) {
   $MCPCore = new RPC\MCP(
      name: 'AlphaMCP',
      version: '1.0.0',
      Lister: static fn (mixed $context): array => [],
      Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
   );
   $MCP = new MCP($MCPCore);
   $MCPCache = (new ReflectionProperty(MCP::class, 'Cache'))->getValue($MCP);
   $MCPStamps = (new ReflectionProperty(MCP::class, 'Stamps'))->getValue($MCP);
   try {
      if ($MCPCache instanceof Cache) {
         $mcpPrefix = $MCPCache->Driver->Config->prefix;
         $mcpSegment = $MCPCache->Driver->Config->segment;
      }
      if ($MCPStamps instanceof Cache) {
         $mcpStampsSegment = $MCPStamps->Driver->Config->segment;
      }
   }
   finally {
      if ($MCPCache instanceof Cache && $MCPCache->Driver instanceof Shared) {
         $MCPCache->Driver->destroy();
      }
      if ($MCPStamps instanceof Cache && $MCPStamps->Driver instanceof Shared) {
         $MCPStamps->Driver->destroy();
      }
   }
}

$VaultA = new Vault();
$VaultA->write('revoked:1', 'alpha-record', 120);
$TokensA = new Tokens($VaultA);
$IssuedA = $TokensA->mint('user-alpha', 120);
$UsageA = new Usage($VaultA, true);
$signingSecret = str_repeat('k', 32);
$JWTA = new JWT($signingSecret);
$JWTA->track($UsageA);
$replayToken = $JWTA->sign(['sub' => 'user-alpha', 'jti' => 'shared-jti', 'exp' => time() + 120]);
$firstA = $JWTA->inspect($replayToken);
$secondA = $JWTA->inspect($replayToken);
$UsageA->block('blocked-jti', 120);
$vaultSecretHash = hash('sha256', (string) @file_get_contents("{$VaultA->path}{$VaultA->prefix}.secret"));

echo json_encode([
   'sessionsDir' => $sessionsDir,
   'cookieName' => $cookieName,
   'expectedCookie' => $expectedCookie,
   'fileSid' => $fileSid,
   'fileOk' => $fileOk,
   'fileSecretHash' => $fileSecretHash,
   'hasOpenssl' => $hasOpenssl,
   'cacheSid' => $cacheSid,
   'cacheOk' => $cacheOk,
   'cacheKeyHash' => $cacheKeyHash,
   'hasSysv' => $hasSysv,
   'mcpPrefix' => $mcpPrefix,
   'mcpSegment' => $mcpSegment,
   'mcpStampsSegment' => $mcpStampsSegment,
   'refresh' => $IssuedA->refresh,
   'replayToken' => $replayToken,
   'firstValid' => $firstA->valid,
   'replayBlocked' => $secondA->valid === false && $secondA->failure === Failures::Replay,
   'vaultPath' => $VaultA->path,
   'vaultPrefix' => $VaultA->prefix,
   'vaultSecretHash' => $vaultSecretHash,
]);
PHP;
         [$c2ExitA, $c2OutA, $c2ErrA] = $runChild($storage, $c2AlphaCode);
         $c2Alpha = json_decode($c2OutA, true);
         $c2AlphaValid = $c2ExitA === 0 && is_array($c2Alpha);

         $c2BetaCode = <<<'PHP'
use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\API\RPC;
use Bootgly\API\Security\JWT;
use Bootgly\API\Security\JWT\Tokens;
use Bootgly\API\Security\JWT\Usage;
use Bootgly\API\Security\JWT\Vault;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache as CacheSession;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File as FileSession;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;

$alpha = json_decode($argv[4], true);
$Proj = require BOOTGLY_WORKING_DIR . 'projects/Beta/Beta.Project.php';
$Proj->mount();

$sessionsDir = Context::locate('sessions');
$cookieName = Session::resolve();
$expectedCookie = 'PHPSID_' . substr(hash('sha256', Context::identify()), 0, 8);
$FileB = new FileSession();
$fileSid = (string) $alpha['fileSid'];
$crossFileRead = $FileB->read($fileSid);
Handler::$instance = $FileB;
$SessionB = new Session($fileSid);
$sessionLoaded = $SessionB->loaded;

// @ Per-project PHPSID_<hash8> cookie isolation on Request->Session lookup
$betaSid = bin2hex(random_bytes(16));
$FileB->write($betaSid, serialize(['project' => 'Beta', 'user' => 2]));
$buildRequest = static function (string $cookieHeader): Request {
   $Request = new Request();
   $Request->Header->append('Cookie', $cookieHeader);

   return $Request;
};
$betaCookieSession = $buildRequest("{$cookieName}={$betaSid}")->Session;
$betaCookieLoaded = $betaCookieSession instanceof Session && $betaCookieSession->loaded === true && $betaCookieSession->id === $betaSid;
$crossCookieSession = $buildRequest(((string) $alpha['cookieName']) . "={$betaSid}")->Session;
$crossCookieRejected = $crossCookieSession instanceof Session && $crossCookieSession->loaded === false;
$bareCookieSession = $buildRequest("PHPSID={$betaSid}")->Session;
$bareCookieRejected = $bareCookieSession instanceof Session && $bareCookieSession->loaded === false;

// @ Copy Alpha's raw encrypted/MACed session file into Beta's dir — distinct HMAC secret must reject it
@copy($alpha['sessionsDir'] . "/session_{$fileSid}", "{$sessionsDir}/session_{$fileSid}");
@chmod("{$sessionsDir}/session_{$fileSid}", 0600);
$forgedFileRead = $FileB->read($fileSid);
$fileSecretHash = hash('sha256', (string) @file_get_contents("{$sessionsDir}/.secret"));

$crossCacheRead = false;
$cacheKeyHash = '';
if (($alpha['hasOpenssl'] ?? false) === true) {
   $CacheB = new CacheSession();
   $crossCacheRead = $CacheB->read((string) $alpha['cacheSid']);
   $cacheKeyHash = hash('sha256', (string) @file_get_contents("{$sessionsDir}/.cache.key"));
}

$mcpPrefix = '';
$mcpSegment = 0;
$mcpStampsSegment = 0;
if (($alpha['hasSysv'] ?? false) === true) {
   $MCPCore = new RPC\MCP(
      name: 'BetaMCP',
      version: '1.0.0',
      Lister: static fn (mixed $context): array => [],
      Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
   );
   $MCP = new MCP($MCPCore);
   $MCPCache = (new ReflectionProperty(MCP::class, 'Cache'))->getValue($MCP);
   $MCPStamps = (new ReflectionProperty(MCP::class, 'Stamps'))->getValue($MCP);
   try {
      if ($MCPCache instanceof Cache) {
         $mcpPrefix = $MCPCache->Driver->Config->prefix;
         $mcpSegment = $MCPCache->Driver->Config->segment;
      }
      if ($MCPStamps instanceof Cache) {
         $mcpStampsSegment = $MCPStamps->Driver->Config->segment;
      }
   }
   finally {
      if ($MCPCache instanceof Cache && $MCPCache->Driver instanceof Shared) {
         $MCPCache->Driver->destroy();
      }
      if ($MCPStamps instanceof Cache && $MCPStamps->Driver instanceof Shared) {
         $MCPStamps->Driver->destroy();
      }
   }
}

$VaultB = new Vault();
$crossVaultRead = $VaultB->read('revoked:1');
$TokensB = new Tokens($VaultB);
$crossRefresh = $TokensB->check((string) $alpha['refresh']);
$UsageB = new Usage($VaultB, true);
$signingSecret = str_repeat('k', 32);
$JWTB = new JWT($signingSecret);
$JWTB->track($UsageB);
$replayInB = $JWTB->inspect((string) $alpha['replayToken']);
$blockedToken = $JWTB->sign(['sub' => 'user-beta', 'jti' => 'blocked-jti', 'exp' => time() + 120]);
$blockedInB = $JWTB->inspect($blockedToken);
$vaultSecretHash = hash('sha256', (string) @file_get_contents("{$VaultB->path}{$VaultB->prefix}.secret"));

echo json_encode([
   'sessionsDir' => $sessionsDir,
   'cookieName' => $cookieName,
   'expectedCookie' => $expectedCookie,
   'betaCookieLoaded' => $betaCookieLoaded,
   'crossCookieRejected' => $crossCookieRejected,
   'bareCookieRejected' => $bareCookieRejected,
   'crossFileRead' => $crossFileRead,
   'sessionLoaded' => $sessionLoaded,
   'forgedFileRead' => $forgedFileRead,
   'fileSecretHash' => $fileSecretHash,
   'crossCacheRead' => $crossCacheRead,
   'cacheKeyHash' => $cacheKeyHash,
   'mcpPrefix' => $mcpPrefix,
   'mcpSegment' => $mcpSegment,
   'mcpStampsSegment' => $mcpStampsSegment,
   'crossVaultRead' => $crossVaultRead,
   'crossRefresh' => $crossRefresh,
   'replayValidInB' => $replayInB->valid,
   'blockedValidInB' => $blockedInB->valid,
   'vaultPath' => $VaultB->path,
   'vaultPrefix' => $VaultB->prefix,
   'vaultSecretHash' => $vaultSecretHash,
]);
PHP;
         [$c2ExitB, $c2OutB, $c2ErrB] = $runChild($storage, $c2BetaCode, [(string) json_encode($c2Alpha)]);
         $c2Beta = json_decode($c2OutB, true);

         yield assert(
            assertion: $c2AlphaValid === true
               && $c2ExitB === 0 && is_array($c2Beta)
               && ($c2Alpha['sessionsDir'] ?? '') === "{$alphaStorage}/sessions"
               && ($c2Beta['sessionsDir'] ?? '') === "{$betaStorage}/sessions"
               && ($c2Alpha['cookieName'] ?? '') === ($c2Alpha['expectedCookie'] ?? '')
               && ($c2Beta['cookieName'] ?? '') === ($c2Beta['expectedCookie'] ?? '')
               && ($c2Alpha['cookieName'] ?? '') !== ($c2Beta['cookieName'] ?? '')
               && ($c2Beta['betaCookieLoaded'] ?? false) === true
               && ($c2Beta['crossCookieRejected'] ?? false) === true
               && ($c2Beta['bareCookieRejected'] ?? false) === true
               && ($c2Alpha['fileOk'] ?? false) === true
               && ($c2Alpha['cacheOk'] ?? false) === true
               && ($c2Alpha['firstValid'] ?? false) === true
               && ($c2Alpha['replayBlocked'] ?? false) === true
               && ($c2Beta['crossFileRead'] ?? true) === false
               && ($c2Beta['sessionLoaded'] ?? true) === false
               && ($c2Beta['forgedFileRead'] ?? true) === false
               && ($c2Beta['crossCacheRead'] ?? true) === false
               && ($c2Alpha['sessionsDir'] ?? '') !== ($c2Beta['sessionsDir'] ?? '')
               && ($c2Alpha['fileSecretHash'] ?? '') !== ($c2Beta['fileSecretHash'] ?? '')
               && (($c2Alpha['hasOpenssl'] ?? false) === false || ($c2Alpha['cacheKeyHash'] ?? '') !== ($c2Beta['cacheKeyHash'] ?? ''))
               && (($c2Alpha['hasSysv'] ?? false) === false || (
                  ($c2Alpha['mcpPrefix'] ?? '') === 'Alpha:mcp:'
                  && ($c2Beta['mcpPrefix'] ?? '') === 'Beta:mcp:'
                  && ($c2Alpha['mcpSegment'] ?? 0) > 0
                  && ($c2Beta['mcpSegment'] ?? 0) > 0
                  && $c2Alpha['mcpSegment'] !== $c2Beta['mcpSegment']
                  && ($c2Alpha['mcpStampsSegment'] ?? 0) > 0
                  && ($c2Beta['mcpStampsSegment'] ?? 0) > 0
                  && $c2Alpha['mcpStampsSegment'] !== $c2Beta['mcpStampsSegment']
               ))
               && array_key_exists('crossVaultRead', $c2Beta) && $c2Beta['crossVaultRead'] === null
               && ($c2Beta['crossRefresh'] ?? true) === false
               && ($c2Beta['replayValidInB'] ?? false) === true
               && ($c2Beta['blockedValidInB'] ?? false) === true
               && str_starts_with((string) ($c2Alpha['vaultPath'] ?? ''), "{$alphaStorage}/")
               && str_starts_with((string) ($c2Beta['vaultPath'] ?? ''), "{$betaStorage}/")
               && ($c2Alpha['vaultPath'] ?? '') !== ($c2Beta['vaultPath'] ?? '')
               && ($c2Alpha['vaultPrefix'] ?? '') === 'Alpha:jwt_'
               && ($c2Beta['vaultPrefix'] ?? '') === 'Beta:jwt_'
               && ($c2Alpha['vaultSecretHash'] ?? '') !== ($c2Beta['vaultSecretHash'] ?? ''),
            description: "Criterion 2: Session (File, Cache, PHPSID_<hash8> cookie), Router\\MCP and JWT\\Vault isolate directories, prefixes, SysV segments, HMAC keys, records and revocations across Alpha and Beta (exitA={$c2ExitA}, exitB={$c2ExitB}, outA={$c2OutA}, outB={$c2OutB}, errA={$c2ErrA}, errB={$c2ErrB})"
         );

         // # Criterion 3 — Project-local storage (0700 non-root / 0755 root fresh, sticky 1775 ancestor),
         //   global storage/pids/ across Process\State + States, real Linux setfacl -d default ACL (0600 files),
         //   non-sticky 0775 ancestor refusal with chmod +t (1775) guidance, & Downloads::sweep isolation
         $freshAlphaStorageStat = @lstat($alphaStorage);
         $freshAlphaStorageMode = is_array($freshAlphaStorageStat) ? ((int) $freshAlphaStorageStat['mode'] & 07777) : -1;
         $expectedFreshStorageMode = $EUID === 0 ? 0755 : 0700;

         mkdir($aclStorage, 0755, true);
         chmod($aclStorage, 01775);
         foreach (['Alpha', 'Beta'] as $projectName) {
            mkdir("{$aclKit}/projects/{$projectName}", 0755, true);
            file_put_contents("{$aclKit}/projects/{$projectName}/{$projectName}.Project.php", <<<PHP
<?php
use Bootgly\\API\\Projects\\Project;

return new Project(
   boot: static function (): void {},
   exportable: false,
   name: '{$projectName}'
);
PHP);
         }
         chmod("{$aclKit}/projects/Alpha", 01775);

         $holderCode = <<<'PHP'
$name = $argv[4];
$port = (int) $argv[5];
$Proj = require BOOTGLY_WORKING_DIR . "projects/{$name}/{$name}.Project.php";
$Proj->mount();
$State = new Bootgly\ACI\Process\State($name, (string) $port);
$locked = $State->lock(LOCK_EX | LOCK_NB);
$State->save([
   'master' => posix_getpid(),
   'workers' => [],
   'started' => time(),
   'type' => 'WPI',
   'host' => '127.0.0.1',
   'port' => $port,
]);
echo ($locked ? 'READY:' : 'FAIL:') . posix_getpid() . ':' . $State->pidFile . "\n";
flush();
fgets(STDIN);
$State->clean();
PHP;

         $hPipesA = [];
         $hPipesB = [];
         $HolderA = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', "{$bootstrap}\n{$holderCode}", $aclKit, $aclStorage, BOOTGLY_ROOT_BASE, 'Alpha', '8801'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $hPipesA,
            $aclKit
         );
         $HolderB = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', "{$bootstrap}\n{$holderCode}", $aclKit, $aclStorage, BOOTGLY_ROOT_BASE, 'Beta', '8802'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $hPipesB,
            $aclKit
         );

         $readLine = static function (mixed $stream): string {
            if (is_resource($stream) === false) {
               return '';
            }
            stream_set_blocking($stream, false);
            $buf = '';
            $limit = hrtime(true) + 4_000_000_000;
            while (hrtime(true) < $limit) {
               $chunk = (string) fread($stream, 4096);
               if ($chunk !== '') {
                  $buf .= $chunk;
                  if (str_contains($buf, "\n")) {
                     break;
                  }
               }
               usleep(10_000);
            }

            return trim($buf);
         };

         try {
            $readyA = $readLine($hPipesA[1] ?? null);
            $readyB = $readLine($hPipesB[1] ?? null);

            $scanCode = <<<'PHP'
use Bootgly\ACI\Process\States;

echo json_encode([
   'scanA' => States::scan('Alpha'),
   'scanB' => States::scan('Beta'),
   'locateA' => States::locate('Alpha', '8801'),
   'locateB' => States::locate('Beta', '8802'),
   'list' => States::list(),
]);
PHP;
            [$scanExit, $scanOut, $scanErr] = $runChild($aclStorage, $scanCode, [], $aclKit);
            $scanned = json_decode($scanOut, true);
         }
         finally {
            foreach ([[$HolderA, $hPipesA], [$HolderB, $hPipesB]] as [$Proc, $Pipes]) {
               if (isset($Pipes[0]) && is_resource($Pipes[0])) {
                  fclose($Pipes[0]);
               }
               if (is_resource($Proc)) {
                  $limit = hrtime(true) + 2_000_000_000;
                  while (proc_get_status($Proc)['running'] === true && hrtime(true) < $limit) {
                     usleep(10_000);
                  }
                  if (proc_get_status($Proc)['running'] === true) {
                     proc_terminate($Proc);
                  }
                  if (isset($Pipes[1]) && is_resource($Pipes[1])) {
                     fclose($Pipes[1]);
                  }
                  if (isset($Pipes[2]) && is_resource($Pipes[2])) {
                     fclose($Pipes[2]);
                  }
                  proc_close($Proc);
               }
            }
         }

         clearstatcache(true, "{$aclKit}/projects/Alpha");
         $aclAlphaParentStat = @lstat("{$aclKit}/projects/Alpha");
         $aclAlphaParentMode = is_array($aclAlphaParentStat) ? ((int) $aclAlphaParentStat['mode'] & 07777) : -1;

         $stickySessionCode = <<<'PHP'
use Bootgly\ABI\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache as CacheSession;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File as FileSession;

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();
$File = new FileSession();
$fSid = bin2hex(random_bytes(16));
$fileOk = $File->write($fSid, 'sticky-file') && $File->read($fSid) === 'sticky-file';
$cacheOk = true;
if (function_exists('openssl_encrypt')) {
   $Cache = new CacheSession();
   $cSid = bin2hex(random_bytes(16));
   $cacheOk = $Cache->write($cSid, 'sticky-cache') && $Cache->read($cSid) === 'sticky-cache';
}
echo json_encode(['sessionsDir' => Context::locate('sessions'), 'fileOk' => $fileOk, 'cacheOk' => $cacheOk]);
PHP;
         [$stickySessExit, $stickySessOut, $stickySessErr] = $runChild($aclStorage, $stickySessionCode, [], $aclKit);
         $stickySess = json_decode($stickySessOut, true);

         $pidA = (int) (explode(':', $readyA)[1] ?? 0);
         $pidB = (int) (explode(':', $readyB)[1] ?? 0);
         $pidFileA = explode(':', $readyA, 3)[2] ?? '';
         $pidFileB = explode(':', $readyB, 3)[2] ?? '';
         $scanA = is_array($scanned) && is_array($scanned['scanA'] ?? null) ? $scanned['scanA'] : [];
         $scanB = is_array($scanned) && is_array($scanned['scanB'] ?? null) ? $scanned['scanB'] : [];
         $entryA = is_array($scanA['8801'] ?? null) ? $scanA['8801'] : [];
         $entryB = is_array($scanB['8802'] ?? null) ? $scanB['8802'] : [];
         $locateA = is_array($scanned) && is_array($scanned['locateA'] ?? null) ? $scanned['locateA'] : [];
         $locateB = is_array($scanned) && is_array($scanned['locateB'] ?? null) ? $scanned['locateB'] : [];
         $listedStates = is_array($scanned) && is_array($scanned['list'] ?? null) ? $scanned['list'] : [];

         yield assert(
            assertion: $freshAlphaStorageMode === $expectedFreshStorageMode
               && is_dir("{$storage}/projects") === false
               && is_dir("{$aclStorage}/projects") === false
               && $aclAlphaParentMode === 01775
               && str_starts_with($readyA, 'READY:')
               && str_starts_with($readyB, 'READY:')
               && str_starts_with($pidFileA, "{$aclStorage}/pids/")
               && str_starts_with($pidFileB, "{$aclStorage}/pids/")
               && $scanExit === 0 && is_array($scanned)
               && ($entryA['master'] ?? null) === $pidA
               && ($entryB['master'] ?? null) === $pidB
               && ($locateA['port'] ?? null) === 8801
               && ($locateB['port'] ?? null) === 8802
               && in_array($pidFileA, $listedStates, true)
               && in_array($pidFileB, $listedStates, true)
               && $stickySessExit === 0 && is_array($stickySess)
               && ($stickySess['sessionsDir'] ?? '') === "{$aclKit}/projects/Alpha/storage/sessions"
               && ($stickySess['fileOk'] ?? false) === true
               && ($stickySess['cacheOk'] ?? false) === true,
            description: 'Criterion 3a: fresh kit creates projects/Alpha/storage as ' . decoct($expectedFreshStorageMode)
               . ' (no storage/projects/), global storage/pids/ works under sticky 1775 across Process\\State and States::scan(), and sticky 1775 project ancestor passes Session\\Handlers\\{File,Cache} (fresh='
               . decoct($freshAlphaStorageMode) . ', aclParent=' . decoct($aclAlphaParentMode) . ", readyA={$readyA}, readyB={$readyB}, scanErr={$scanErr}, sessOut={$stickySessOut}, sessErr={$stickySessErr})"
         );

         // @ 3a-ACL. Real Linux setfacl -d default-ACL check (cleanly gated when setfacl or FS ACLs are unavailable)
         $defaultAclKit = "{$base}/default-acl-kit";
         $defaultAclAlpha = "{$defaultAclKit}/projects/Alpha";
         $defaultAclStorage = "{$defaultAclAlpha}/storage";
         mkdir($defaultAclStorage, 0700, true);
         mkdir("{$defaultAclKit}/storage", 0700, true);
         file_put_contents("{$defaultAclAlpha}/Alpha.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;

return new Project(
   boot: static function (): void {},
   exportable: false,
   name: 'Alpha'
);
PHP);
         $aclReady = false;
         $aclSkipReason = 'setfacl command is unavailable';
         $aclCanaryMode = -1;
         if (trim((string) shell_exec('command -v setfacl 2>/dev/null')) !== '') {
            $aclOut = [];
            $aclRc = 1;
            @exec('setfacl -d -m u::rwX,g::rwX,o::rX ' . escapeshellarg($defaultAclStorage) . ' 2>/dev/null', $aclOut, $aclRc);
            if ($aclRc !== 0) {
               $aclSkipReason = "setfacl -d failed with exit code {$aclRc}";
            }
            else {
               // @ Canary proves the filesystem actually honors the default ACL by overriding umask(0077)
               $canaryPath = "{$defaultAclStorage}/.acl-canary";
               $previousMask = umask(0077);
               try {
                  $canaryWritten = @file_put_contents($canaryPath, 'canary') !== false;
                  clearstatcache(true, $canaryPath);
                  $canaryStat = @lstat($canaryPath);
                  $aclCanaryMode = $canaryWritten && is_array($canaryStat)
                     ? ((int) $canaryStat['mode'] & 0777)
                     : -1;
               }
               finally {
                  umask($previousMask);
                  @unlink($canaryPath);
               }

               if ($aclCanaryMode >= 0 && ($aclCanaryMode & 0077) !== 0) {
                  $aclReady = true;
               }
               else {
                  $aclSkipReason = 'filesystem did not override umask(0077) under setfacl -d (canary=' . ($aclCanaryMode >= 0 ? decoct($aclCanaryMode) : 'missing') . ')';
               }
            }
         }
         if ($aclReady === true) {
            $defaultAclCode = <<<'PHP'
use Bootgly\ABI\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache as CacheSession;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File as FileSession;

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();
$sessionsDir = Context::locate('sessions');
$modeOf = static function (string $path): int {
   clearstatcache(true, $path);
   $stat = @lstat($path);

   return is_array($stat) ? ((int) $stat['mode'] & 0777) : -1;
};

$File = new FileSession();
$fSid = bin2hex(random_bytes(16));
$fileOk = $File->write($fSid, 'acl-file') && $File->read($fSid) === 'acl-file';
$fileSecretMode = $modeOf("{$sessionsDir}/.secret");
$fileMode = $modeOf("{$sessionsDir}/session_{$fSid}");

$hasOpenssl = function_exists('openssl_encrypt');
$cacheOk = true;
$cacheKeyMode = 0600;
if ($hasOpenssl) {
   $Cache = new CacheSession();
   $cSid = bin2hex(random_bytes(16));
   $cacheOk = $Cache->write($cSid, 'acl-cache') && $Cache->read($cSid) === 'acl-cache';
   $cacheKeyMode = $modeOf("{$sessionsDir}/.cache.key");
}

$counter = Context::locate('srv.lock.downloads');
$counterOk = Downloads::init(path: $counter);
$counterMode = $modeOf($counter);
Downloads::destroy();

echo json_encode([
   'fileOk' => $fileOk,
   'fileSecretMode' => $fileSecretMode,
   'fileMode' => $fileMode,
   'cacheOk' => $cacheOk,
   'cacheKeyMode' => $cacheKeyMode,
   'counterOk' => $counterOk,
   'counterMode' => $counterMode,
]);
PHP;
            [$defAclExit, $defAclOut, $defAclErr] = $runChild("{$defaultAclKit}/storage", $defaultAclCode, [], $defaultAclKit);
            $defAcl = json_decode($defAclOut, true);
            yield assert(
               assertion: $defAclExit === 0 && is_array($defAcl)
                  && ($defAcl['fileOk'] ?? false) === true
                  && ($defAcl['fileSecretMode'] ?? -1) === 0600
                  && ($defAcl['fileMode'] ?? -1) === 0600
                  && ($defAcl['cacheOk'] ?? false) === true
                  && ($defAcl['cacheKeyMode'] ?? -1) === 0600
                  && ($defAcl['counterOk'] ?? false) === true
                  && ($defAcl['counterMode'] ?? -1) === 0600,
               description: 'Criterion 3a (ACL): real setfacl -d default ACL (canary=' . decoct($aclCanaryMode) . ") overrides umask(0077) yet File/Cache sessions and Downloads counter clamp files to 0600 (out={$defAclOut}, err={$defAclErr})"
            );
         }
         else {
            yield (new Assertion(
               description: "Criterion 3a (ACL): skipped — {$aclSkipReason}"
            ))->skip();
         }

         // @ 3b. Non-sticky 0775 storage is refused by State::protect(), and non-sticky 0775 project ancestor
         //   is refused by Context::prepare() and causes Cache\Config::locate() to fall back with chmod +t (1775) guidance
         $nsKit = "{$base}/nonsticky-kit";
         $nonStickyStorage = "{$nsKit}/storage";
         mkdir($nonStickyStorage, 0755, true);
         chmod($nonStickyStorage, 0775);
         mkdir("{$nsKit}/projects/Alpha", 0755, true);
         file_put_contents("{$nsKit}/projects/Alpha/Alpha.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;

return new Project(
   boot: static function (): void {},
   exportable: false,
   name: 'Alpha'
);
PHP);
         chmod("{$nsKit}/projects/Alpha", 0775);

         $nonStickyStateCode = <<<'PHP'
$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();
try {
   new Bootgly\ACI\Process\State('Alpha', '8809');
   echo 'OK';
}
catch (RuntimeException $Exception) {
   echo $Exception->getMessage();
}
PHP;
         [$nsExit, $nsOut] = $runChild($nonStickyStorage, $nonStickyStateCode, [], $nsKit);

         $nonStickyPrepareCode = <<<'PHP'
use Bootgly\ABI\Context;

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();
$ok = Context::prepare();
echo json_encode(['ok' => $ok, 'reason' => Context::$reason]);
PHP;
         [$nsPrepExit, $nsPrepOut] = $runChild($nonStickyStorage, $nonStickyPrepareCode, [], $nsKit);
         $nsPrep = json_decode($nsPrepOut, true);

         $cacheFallbackCode = <<<'PHP'
$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();
echo Bootgly\ABI\Resources\Cache\Config::locate();
PHP;
         [$cacheExit, $cacheLocated, $cacheStderr] = $runChild($nonStickyStorage, $cacheFallbackCode, [], $nsKit);
         $cacheLocated = trim($cacheLocated);
         if ($cacheLocated !== '' && str_starts_with($cacheLocated, "{$base}/") === false) {
            $fallbackDirs[] = $cacheLocated;
         }

         yield assert(
            assertion: $nsExit === 0
               && str_contains($nsOut, 'group-writable without sticky bit (0775')
               && str_contains($nsOut, 'chmod +t')
               && $nsPrepExit === 0 && is_array($nsPrep)
               && ($nsPrep['ok'] ?? true) === false
               && str_contains((string) ($nsPrep['reason'] ?? ''), 'chmod +t')
               && str_contains((string) ($nsPrep['reason'] ?? ''), '1775')
               && $cacheExit === 0
               && ($EUID < 0 || str_contains($cacheLocated, "/bootgly-{$EUID}/"))
               && str_starts_with($cacheLocated, $nsKit) === false
               && str_contains($cacheStderr, 'Cache\\Config::locate() fell back to temporary directory')
               && str_contains($cacheStderr, 'chmod +t')
               && str_contains($cacheStderr, '1775'),
            description: "Criterion 3b: non-sticky 0775 storage is refused by State::protect() and non-sticky 0775 project ancestor fails Context::prepare() and Cache\\Config::locate() with chmod +t (1775) guidance (state={$nsOut}, prep={$nsPrepOut}, located={$cacheLocated}, stderr={$cacheStderr})"
         );

         // @ 3c. Downloads::sweep(0) in Beta preserves live upload files in Alpha
         $uploadSeedCode = <<<'PHP'
use Bootgly\ABI\Context;

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();
$dir = Context::upload();
@mkdir($dir, 0700, true);
file_put_contents("{$dir}alpha-live.upload", str_repeat('A', 1024));
echo $dir;
PHP;
         $uploadSweepCode = <<<'PHP'
use Bootgly\ABI\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Beta/Beta.Project.php';
$Proj->mount();
$dir = Context::upload();
@mkdir($dir, 0700, true);
file_put_contents("{$dir}beta-orphan.upload", str_repeat('B', 512));
Downloads::sweep(0);
echo $dir;
PHP;
         [$upExitA, $uploadsA] = $runChild($storage, $uploadSeedCode);
         [$upExitB, $uploadsB] = $runChild($storage, $uploadSweepCode);

         yield assert(
            assertion: $upExitA === 0 && $upExitB === 0
               && str_ends_with($uploadsA, 'projects/Alpha/storage/temp/files/downloaded/')
               && str_ends_with($uploadsB, 'projects/Beta/storage/temp/files/downloaded/')
               && is_file("{$uploadsB}beta-orphan.upload") === false
               && is_file("{$uploadsA}alpha-live.upload") === true
               && file_get_contents("{$uploadsA}alpha-live.upload") === str_repeat('A', 1024),
            description: 'Criterion 3c: Downloads::sweep(0) in Beta clears Beta orphans while preserving live uploads in Alpha'
         );

         // # Criterion 4 — Fail-loud Worker & File queue operations (corrupt quarantine, bury failure, complete failure)
         $c4Code = <<<'PHP'
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\Worker;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;

final class E2ENoopHandler implements Handler
{
   public function handle (Job $Job): void {}
}
final class E2EThrowHandler implements Handler
{
   public function handle (Job $Job): void
   {
      throw new RuntimeException('handler boom');
   }
}
final class E2EReapReservedHandler implements Handler
{
   public function handle (Job $Job): void
   {
      $dir = (string) ($Job->payload['reservedDir'] ?? '');
      foreach (glob("{$dir}/*.job") ?: [] as $file) {
         @unlink($file);
      }
   }
}

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();
$Clock = new Clock(1_700_000_000);
$Queues = new Queues(['clock' => $Clock, 'attempts' => 1]);
$basePath = $Queues->Config->path;

// 4a. Corrupt .job quarantine in reserve()
$CorruptQ = $Queues->fetch('e2e-corrupt');
$GoodJob = new Job(E2ENoopHandler::class, ['ok' => 1]);
$CorruptQ->enqueue($GoodJob);
file_put_contents("{$basePath}/e2e-corrupt/ready/00000000001-broken.job", 'O:22:"Bootgly\\ACI\\Queues\\Job":corrupt');
$corruptMsg = '';
try {
   $CorruptQ->reserve();
}
catch (RuntimeException $Exception) {
   $corruptMsg = $Exception->getMessage();
}
$NextGood = $CorruptQ->reserve();

$processed = [];
$failed = [];
$Emitter = Emitter::$Instance;
$onProcessed = static function (Emission $E) use (&$processed): void { $processed[] = $E->payload; };
$onFailed = static function (Emission $E) use (&$failed): void { $failed[] = $E->payload; };
$Emitter->listen(Events::Processed, $onProcessed);
$Emitter->listen(Events::Failed, $onFailed);

// 4b. Read-only failed/ bury() returning false emits Failed(false) with cause and lets the worker continue (non-root)
$nonRoot = function_exists('posix_geteuid') === false || posix_geteuid() !== 0;
$buryOk = true;
if ($nonRoot) {
   $processed = [];
   $failed = [];
   $BuryQ = $Queues->fetch('e2e-bury');
   $BuryWorker = new Worker($BuryQ, $Queues->Config);
   $BuryQ->enqueue(new Job(E2EThrowHandler::class));
   $failedDir = "{$basePath}/e2e-bury/failed";
   @mkdir($failedDir, 0755, true);
   chmod($failedDir, 0555);
   $buryErr = null;
   try {
      $BuryWorker->tick();
   }
   catch (RuntimeException $Exception) {
      $buryErr = $Exception;
   }
   finally {
      chmod($failedDir, 0755);
   }
   $buryCause = $failed[0][1] ?? null;
   $buryOk = $buryErr === null
      && $buryCause instanceof RuntimeException
      && str_contains($buryCause->getMessage(), 'Failed to bury job')
      && $buryCause->getPrevious() instanceof Throwable
      && count($processed) === 0
      && count($failed) === 1
      && ($failed[0][2] ?? null) === false;
}

// 4c. Missing reserved file complete() returning false (lost lease) emits Failed(false) and lets the worker continue (zero Processed)
$processed = [];
$failed = [];
$CompleteQ = $Queues->fetch('e2e-complete');
$CompleteWorker = new Worker($CompleteQ, $Queues->Config);
$CompleteQ->enqueue(new Job(E2EReapReservedHandler::class, [
   'reservedDir' => "{$basePath}/e2e-complete/reserved",
]));
$completeErr = null;
try {
   $CompleteWorker->tick();
}
catch (RuntimeException $Exception) {
   $completeErr = $Exception;
}
$completeCause = $failed[0][1] ?? null;
$completeOk = $completeErr === null
   && $completeCause instanceof RuntimeException
   && str_contains($completeCause->getMessage(), 'Failed to acknowledge completed job')
   && count($processed) === 0
   && count($failed) === 1
   && ($failed[0][2] ?? null) === false;

echo json_encode([
   'corruptThrew' => str_contains($corruptMsg, 'Corrupt job file'),
   'quarantined' => is_file("{$basePath}/e2e-corrupt/failed/corrupt-00000000001-broken.job"),
   'nextGood' => $NextGood instanceof Job && $NextGood->id === $GoodJob->id,
   'buryOk' => $buryOk,
   'completeOk' => $completeOk,
]);
PHP;
         [$c4Exit, $c4Out, $c4Err] = $runChild($storage, $c4Code);
         $c4 = json_decode($c4Out, true);

         yield assert(
            assertion: $c4Exit === 0 && is_array($c4)
               && ($c4['corruptThrew'] ?? false) === true
               && ($c4['quarantined'] ?? false) === true
               && ($c4['nextGood'] ?? false) === true
               && ($c4['buryOk'] ?? false) === true
               && ($c4['completeOk'] ?? false) === true,
            description: "Criterion 4: corrupt .job quarantine throws, while bury() and complete() returning false emit Failed and let the worker continue with zero silent drops (out={$c4Out}, err={$c4Err})"
         );

         // # Criterion 5 — 1,000 same-second FIFO jobs in Alpha
         $c5Code = <<<'PHP'
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;

final class E2EFifoHandler implements Handler
{
   public function handle (Job $Job): void {}
}

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();
$Queues = new Queues(['clock' => new Clock(1_700_000_000)]);
$Queue = $Queues->fetch('e2e-fifo');

$expected = range(0, 999);
foreach ($expected as $seq) {
   $Queue->enqueue(new Job(E2EFifoHandler::class, ['seq' => $seq]));
}

$observed = [];
while (($Reserved = $Queue->reserve()) !== null) {
   $observed[] = $Reserved->payload['seq'];
   $Queue->complete($Reserved);
}

echo json_encode([
   'path' => $Queues->Config->path,
   'count' => count($observed),
   'fifo' => $observed === $expected,
   'remaining' => $Queue->count(),
]);
PHP;
         [$c5Exit, $c5Out, $c5Err] = $runChild($storage, $c5Code);
         $c5 = json_decode($c5Out, true);

         yield assert(
            assertion: $c5Exit === 0 && is_array($c5)
               && ($c5['path'] ?? '') === "{$alphaStorage}/queues"
               && ($c5['count'] ?? 0) === 1000
               && ($c5['fifo'] ?? false) === true
               && ($c5['remaining'] ?? -1) === 0,
            description: "Criterion 5: 1,000 jobs enqueued in the same second in Alpha dequeue strictly in FIFO order 0..999 (out={$c5Out}, err={$c5Err})"
         );

         // # Criterion 6 — Schedule\State survives two concurrent forked writers AND recovers from corrupt state.json via state.json.bak
         $c6ForkCode = <<<'PHP'
use Bootgly\ACI\Schedule\State;

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Alpha/Alpha.Project.php';
$Proj->mount();

$canFork = function_exists('pcntl_fork') && function_exists('pcntl_waitpid');
if ($canFork) {
   $pids = [];
   foreach (['forkA', 'forkB'] as $prefix) {
      $pid = pcntl_fork();
      if ($pid === 0) {
         $State = new State();
         for ($i = 0; $i < 15; $i++) {
            $State->update("{$prefix}_{$i}", 20000 + $i);
         }
         exit(0);
      }
      if ($pid > 0) {
         $pids[] = $pid;
      }
   }
   $allZero = count($pids) === 2;
   foreach ($pids as $pid) {
      $status = 0;
      pcntl_waitpid($pid, $status);
      if (pcntl_wifexited($status) === false || pcntl_wexitstatus($status) !== 0) {
         $allZero = false;
      }
   }
}
else {
   $StateA = new State();
   $StateB = new State();
   for ($i = 0; $i < 15; $i++) {
      $StateA->update("forkA_{$i}", 20000 + $i);
      $StateB->update("forkB_{$i}", 20000 + $i);
   }
   $allZero = true;
}

$Verified = new State();
$present = true;
for ($i = 0; $i < 15; $i++) {
   if ($Verified->fetch("forkA_{$i}") !== 20000 + $i || $Verified->fetch("forkB_{$i}") !== 20000 + $i) {
      $present = false;
      break;
   }
}
$decoded = json_decode((string) file_get_contents($Verified->file), true);

echo json_encode([
   'forked' => $canFork,
   'allZero' => $allZero,
   'present' => $present,
   'validJson' => is_array($decoded),
]);
PHP;
         [$c6ForkExit, $c6ForkOut, $c6ForkErr] = $runChild($storage, $c6ForkCode);
         $c6Fork = json_decode($c6ForkOut, true);

         $past = mktime(3, 0, 0, 6, 1, 2026);
         $now = mktime(10, 0, 0, 6, 11, 2026);
         $c6SeedBackupCode = <<<'PHP'
$Proj = require BOOTGLY_WORKING_DIR . 'projects/Beta/Beta.Project.php';
$Proj->mount();
$State = new Bootgly\ACI\Schedule\State();
$State->update('daily_sync', (int) $argv[4]);
file_put_contents($State->file, '{corrupt-e2e-truncated');
echo $State->file;
PHP;
         [$c6SeedExit, $betaCorruptStateFile] = $runChild($storage, $c6SeedBackupCode, [(string) $past]);

         $c6RecoverCode = <<<'PHP'
use Bootgly\ACI\Schedule;
use Bootgly\ACI\Schedule\Catchups;
use Bootgly\ACI\Schedule\Frequencies;
use Bootgly\ACI\Schedule\State;

$Proj = require BOOTGLY_WORKING_DIR . 'projects/Beta/Beta.Project.php';
$Proj->mount();
$now = (int) $argv[4];
$ran = 0;
$Schedule = new Schedule();
$Schedule->add('daily_sync', static function () use (&$ran): void {
   $ran++;
})->repeat(Frequencies::Daily, at: '03:00')->recover(Catchups::Once);
$Schedule->recover($now);
$Healed = new State();

echo json_encode([
   'ran' => $ran,
   'healed' => $Healed->fetch('daily_sync'),
   'corruptSaved' => @file_get_contents("{$Healed->file}.corrupt"),
]);
PHP;
         [$c6RecExit, $c6RecOut, $c6RecErr] = $runChild($storage, $c6RecoverCode, [(string) $now]);
         $c6Rec = json_decode($c6RecOut, true);

         yield assert(
            assertion: $c6ForkExit === 0 && is_array($c6Fork)
               && ($c6Fork['allZero'] ?? false) === true
               && ($c6Fork['present'] ?? false) === true
               && ($c6Fork['validJson'] ?? false) === true
               && $c6SeedExit === 0 && $betaCorruptStateFile === $betaStatePath
               && $c6RecExit === 0 && is_array($c6Rec)
               && ($c6Rec['ran'] ?? 0) === 1
               && ($c6Rec['healed'] ?? 0) === $now
               && ($c6Rec['corruptSaved'] ?? '') === '{corrupt-e2e-truncated'
               && str_contains($c6RecErr, 'detected corrupt state file')
               && str_contains($c6RecErr, 'recovered from backup'),
            description: "Criterion 6: Schedule\\State survives concurrent forked writers and recovers from corrupt state.json via state.json.bak without wiping Catchups::Once (forkErr={$c6ForkErr}, recErr={$c6RecErr})"
         );

         // # Criterion 7 — ProjectCommand systemd unit generation
         $c7Code = <<<'PHP'
$Compose = new ReflectionMethod(Bootgly\commands\ProjectCommand::class, 'compose');
$AlphaServices = $Compose->invoke($Project, 'Alpha', BOOTGLY_WORKING_DIR . 'projects/Alpha/', 'deploy', false);
$BetaServices = $Compose->invoke($Project, 'Beta', BOOTGLY_WORKING_DIR . 'projects/Beta/', 'deploy', false);

$pack = static fn (array $List): array => array_map(
   static fn (Bootgly\ACI\Process\Service $S): array => [
      'unit' => $S->unit,
      'after' => $S->after,
      'rendered' => $S->render(),
   ],
   $List
);

echo json_encode([
   'alpha' => $pack($AlphaServices),
   'beta' => $pack($BetaServices),
]);
PHP;
         [$c7Exit, $c7Out, $c7Err] = $runChild($storage, $c7Code);
         $c7 = json_decode($c7Out, true);
         $alphaUnits = is_array($c7) && is_array($c7['alpha'] ?? null) ? $c7['alpha'] : [];
         $betaUnits = is_array($c7) && is_array($c7['beta'] ?? null) ? $c7['beta'] : [];

         $BackoffService = new Service(
            name: 'bootgly-Alpha',
            project: 'Alpha',
            kit: $kit,
            description: 'Bootgly project Alpha',
            command: [PHP_BINARY, "{$kit}/bootgly", 'project', 'Alpha', 'start', '-f'],
            user: 'deploy',
            backoff: true
         );
         $backoffRendered = $BackoffService->render();

         $allAlphaResilient = count($alphaUnits) === 3;
         foreach ($alphaUnits as $unit) {
            $rendered = is_array($unit) && is_string($unit['rendered'] ?? null) ? $unit['rendered'] : '';
            if (
               str_contains($rendered, "StartLimitIntervalSec=0\n") === false
               || str_contains($rendered, 'StartLimitBurst=') === true
               || str_contains($rendered, "Restart=always\n") === false
               || str_contains($rendered, "RestartSec=5\n") === false
            ) {
               $allAlphaResilient = false;
               break;
            }
         }
         $alphaServer = is_array($alphaUnits[0] ?? null) ? $alphaUnits[0] : [];
         $alphaSchedule = is_array($alphaUnits[1] ?? null) ? $alphaUnits[1] : [];
         $alphaQueue = is_array($alphaUnits[2] ?? null) ? $alphaUnits[2] : [];
         $betaQueue = is_array($betaUnits[2] ?? null) ? $betaUnits[2] : [];
         $alphaServerRendered = is_string($alphaServer['rendered'] ?? null) ? $alphaServer['rendered'] : '';
         $alphaScheduleRendered = is_string($alphaSchedule['rendered'] ?? null) ? $alphaSchedule['rendered'] : '';
         $alphaQueueRendered = is_string($alphaQueue['rendered'] ?? null) ? $alphaQueue['rendered'] : '';
         $betaQueueRendered = is_string($betaQueue['rendered'] ?? null) ? $betaQueue['rendered'] : '';

         // @ Non-root systemd staging lands under projects/<Name>/storage/systemd/ (not kit storage/systemd/)
         $stagingChecked = true;
         $stagingOk = true;
         $stagingDebug = '';
         if ($EUID !== 0 && trim((string) shell_exec('command -v systemctl 2>/dev/null')) !== '') {
            $stageCode = <<<'PHP'
ob_start();
$ok = $Project->run(['Alpha', 'startup'], []);
$out = (string) ob_get_clean();
echo json_encode(['ok' => $ok, 'out' => $out]);
PHP;
            [$stageExit, $stageOut, $stageErr] = $runChild($storage, $stageCode);
            $stagedUnitPath = "{$alphaStorage}/systemd/bootgly-Alpha.service";
            $stagedUnit = is_file($stagedUnitPath) ? (string) file_get_contents($stagedUnitPath) : '';
            $stagingOk = $stageExit === 0
               && is_file($stagedUnitPath) === true
               && is_dir("{$storage}/systemd") === false
               && str_contains($stagedUnit, "Restart=always\n")
               && str_contains($stagedUnit, "project Alpha start -f --wait=auto\n");
            $stagingDebug = "stageExit={$stageExit}, stageOut={$stageOut}, stageErr={$stageErr}, staged={$stagedUnitPath}";
         }
         else {
            $stagingChecked = false;
         }

         yield assert(
            assertion: $c7Exit === 0
               && $allAlphaResilient === true
               && ($alphaServer['unit'] ?? '') === 'bootgly-Alpha.service'
               && str_contains($alphaServerRendered, "project Alpha start -f --wait=auto\n")
               && ($alphaSchedule['unit'] ?? '') === 'bootgly-Alpha.schedule.service'
               && str_contains($alphaScheduleRendered, "ExecReload=/bin/kill -USR2 \$MAINPID\n")
               && str_contains($alphaScheduleRendered, "project Alpha schedule run --wait=auto\n")
               && ($alphaQueue['unit'] ?? '') === 'bootgly-Alpha.queue.service'
               && str_contains($alphaQueueRendered, "project Alpha queue run --wait=auto\n")
               && str_contains($alphaQueueRendered, 'ExecReload=') === false
               && ($alphaServer['after'] ?? []) === [
                  'postgresql.service', 'mysql.service', 'mysqld.service', 'mariadb.service',
                  'redis.service', 'redis-server.service', 'valkey.service',
               ]
               && count($betaUnits) === 3
               && ($betaQueue['unit'] ?? '') === 'bootgly-Beta.queue.service'
               && str_contains($betaQueueRendered, "Restart=always\n")
               && str_contains($betaQueueRendered, "project Beta queue run --wait=auto\n")
               && ($betaQueue['after'] ?? []) === ['redis.service', 'redis-server.service', 'valkey.service']
               && str_contains($backoffRendered, "RestartSteps=5\n")
               && str_contains($backoffRendered, "RestartMaxDelaySec=60\n")
               && ($stagingChecked === false || $stagingOk === true),
            description: "Criterion 7: ProjectCommand renders StartLimitIntervalSec=0, Restart=always, RestartSec=5, --wait=auto, backoff, schedule ExecReload, Redis/Valkey After=, queue service units, and stages under projects/<Name>/storage/systemd/ (err={$c7Err}, {$stagingDebug})"
         );

         // # Criterion 8 — Types::Decimal requires ->size() on MySQL/PostgreSQL/SQLite; live SQLite exact-decimal TEXT round-trip & literal match()
         $MySQL = (new SQL(['driver' => 'mysql']))->structure();
         $PostgreSQL = (new SQL(['driver' => 'pgsql']))->structure();
         $SQLiteSchema = (new SQL(['driver' => 'sqlite']))->structure();

         $captureInvalid = static function (callable $call): null|string {
            try {
               $call();

               return null;
            }
            catch (InvalidArgumentException $Exception) {
               return $Exception->getMessage();
            }
         };

         $mysqlCreateErr = $captureInvalid(static function () use ($MySQL): void {
            $MySQL->create('invoices', static function (Blueprint $Table): void {
               $Table->add('total', Types::Decimal);
            });
         });
         $mysqlAlterErr = $captureInvalid(static function () use ($MySQL): void {
            $MySQL->alter('invoices', static function (Blueprint $Table): void {
               $Table->add('tax', Types::Decimal);
            });
         });
         $pgCreateErr = $captureInvalid(static function () use ($PostgreSQL): void {
            $PostgreSQL->create('invoices', static function (Blueprint $Table): void {
               $Table->add('total', Types::Decimal);
            });
         });
         $pgAlterErr = $captureInvalid(static function () use ($PostgreSQL): void {
            $PostgreSQL->alter('invoices', static function (Blueprint $Table): void {
               $Table->change('total', Types::Decimal);
            });
         });
         $sqliteCreateErr = $captureInvalid(static function () use ($SQLiteSchema): void {
            $SQLiteSchema->create('invoices', static function (Blueprint $Table): void {
               $Table->add('total', Types::Decimal);
            });
         });
         $sqliteAlterErr = $captureInvalid(static function () use ($SQLiteSchema): void {
            $SQLiteSchema->alter('invoices', static function (Blueprint $Table): void {
               $Table->add('tax', Types::Decimal);
            });
         });

         $mysqlSized = $MySQL->create('invoices', static function (Blueprint $Table): void {
            $Table->add('total', Types::Decimal)->size(15, 2);
         });
         $pgSized = $PostgreSQL->create('invoices', static function (Blueprint $Table): void {
            $Table->add('total', Types::Decimal)->size(15, 2);
         });
         $sqliteSized = $SQLiteSchema->create('invoices', static function (Blueprint $Table): void {
            $Table->add('total', Types::Decimal)->size(15, 2);
         });

         $sqliteLiteralOk = true;
         $sqliteDecimalOk = true;
         $sqliteDebug = '';
         if (extension_loaded('sqlite3') === true) {
            $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
            $Database->await($Database->query('PRAGMA case_sensitive_like = ON'));
            $Database->await($Database->query('CREATE TABLE records (id INTEGER PRIMARY KEY, label TEXT NOT NULL)'));

            $Insert = $Database->table(new Identifier('records'))
               ->insert()
               ->set(
                  new Identifier('label'),
                  '50% discount',
                  '500 discount',
                  '50 dollars',
                  'first_last',
                  'firstXlast',
                  'a\\b',
                  'ab',
                  'aZb',
                  'bang!100',
                  'bang100',
                  'HELLO%World_1!'
               );
            $Database->await($Database->query($Insert));

            $search = static function (string $needle, Matches $Match = Matches::Contains) use ($Database): array {
               $Query = $Database->table(new Identifier('records'))
                  ->select(new Identifier('label'))
                  ->match(new Identifier('label'), $needle, $Match);
               $Compiled = $Query->compile();
               $Operation = $Database->query($Compiled);
               $Database->await($Operation);
               $rows = array_map(
                  static fn (array $row): string => is_string($row['label'] ?? null) ? $row['label'] : '',
                  $Operation->rows
               );
               sort($rows);

               return [$rows, $Compiled->SQL];
            };

            [$pct, $pctSQL] = $search('50%');
            [$under] = $search('first_last');
            [$slash] = $search('a\\b');
            [$bang] = $search('bang!100');
            [$ci, $ciSQL] = $search('hello%world_1!', Matches::ContainsInsensitive);
            $sqliteLiteralOk = $pct === ['50% discount']
               && str_contains($pctSQL, "ESCAPE '!'")
               && $under === ['first_last']
               && $slash === ['a\\b']
               && $bang === ['bang!100']
               && $ci === ['HELLO%World_1!']
               && str_contains($ciSQL, 'LOWER(')
               && str_contains($ciSQL, "ESCAPE '!'");

            // @ Exact-decimal TEXT round-trip on live SQLite
            $Schema = $Database->structure();
            $CreateInvoices = $Schema->create('invoices', static function (Blueprint $Table): void {
               $Table->add('id', Types::Integer)->constrain(Keys::Primary)->generate();
               $Table->add('total', Types::Decimal)->size(19, 2);
            });
            $Database->await($Database->query($CreateInvoices));
            $expectedDecimals = ['19.90', '0.10', '12345678901234567.89'];
            $InsertInvoices = $Database->table(new Identifier('invoices'))
               ->insert()
               ->set(new Identifier('total'), ...$expectedDecimals);
            $Database->await($Database->query($InsertInvoices));
            $SelectInvoices = $Database->table(new Identifier('invoices'))
               ->select(new Identifier('total'), new Expression('typeof("total") AS "storage"'))
               ->order(Orders::Asc, new Identifier('id'));
            $InvoicesOp = $Database->query($SelectInvoices);
            $Database->await($InvoicesOp);
            $totals = array_map(static fn (array $row): mixed => $row['total'], $InvoicesOp->rows);
            $storages = array_map(static fn (array $row): mixed => $row['storage'], $InvoicesOp->rows);
            $sqliteDecimalOk = $totals === $expectedDecimals && $storages === ['text', 'text', 'text'];

            $sqliteDebug = (string) json_encode([
               'pct' => $pct,
               'pctSQL' => $pctSQL,
               'under' => $under,
               'slash' => $slash,
               'bang' => $bang,
               'ci' => $ci,
               'ciSQL' => $ciSQL,
               'totals' => $totals,
               'storages' => $storages,
            ]);
         }

         yield assert(
            assertion: $mysqlCreateErr === 'Types::Decimal column "total" requires ->size(precision, scale).'
               && $mysqlAlterErr === 'Types::Decimal column "tax" requires ->size(precision, scale).'
               && $pgCreateErr === 'Types::Decimal column "total" requires ->size(precision, scale).'
               && $pgAlterErr === 'Types::Decimal column "total" requires ->size(precision, scale).'
               && $sqliteCreateErr === 'Types::Decimal column "total" requires ->size(precision, scale).'
               && $sqliteAlterErr === 'Types::Decimal column "tax" requires ->size(precision, scale).'
               && str_contains($mysqlSized->SQL, 'DECIMAL(15, 2)')
               && str_contains($pgSized->SQL, 'NUMERIC(15, 2)')
               && str_contains($sqliteSized->SQL, '"total" TEXT')
               && $sqliteLiteralOk === true
               && $sqliteDecimalOk === true,
            description: "Criterion 8: bare Types::Decimal names the column and throws on MySQL, PostgreSQL and SQLite; live SQLite round-trips exact decimal TEXT values and literal Matches::Contains/ContainsInsensitive use ESCAPE '!' under PRAGMA case_sensitive_like = ON ({$sqliteDebug})"
         );

         // # Criterion 9 — RateLimit default `shared` store isolates Alpha & Beta with identical scope,
         //   pins EUID in Shared::derive(), and fails fast via probe() and missing extensions
         if (extension_loaded('shmop') === true && extension_loaded('sysvsem') === true) {
            $mockFile = BOOTGLY_ROOT_BASE . '/Bootgly/WPI/Nodes/HTTP_Server_CLI/Router/Middlewares/tests/0.mock.php';
            $c9Code = <<<'PHP'
use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit\Algorithms;

$CreateMocks = require $argv[4];
$Passthrough = static fn (object $Request, object $Response): object => $Response;
$ReadCache = static function (RateLimit $Limit): Cache {
   $Property = new ReflectionProperty(RateLimit::class, 'Cache');
   $Value = $Property->getValue($Limit);

   return $Value instanceof Cache ? $Value : throw new RuntimeException('Missing Cache');
};
$DeriveKey = static fn (Shared $Driver): int => (fn (): int => $this->derive())->call($Driver);
$Send = static function (RateLimit $Limit, string $peer) use ($CreateMocks, $Passthrough): int {
   [$Request, $Response] = $CreateMocks(requestProps: ['peer' => $peer]);

   return $Limit->process($Request, $Response, $Passthrough)->code;
};

$Clock = new Clock(30_000);
$DriverA = null;
$DriverB = null;
try {
   Context::bind('Alpha');
   $LimitA = new RateLimit(limit: 2, window: 60, algorithm: Algorithms::Fixed, clock: $Clock, scope: 'auth-login');
   $CacheA = $ReadCache($LimitA);
   $DriverA = $CacheA->Driver;
   $keyA = $DriverA instanceof Shared ? $DeriveKey($DriverA) : 0;
   $rawExpectedA = crc32(
      "bootgly.shared\0" . Context::identify() . "\0" . posix_geteuid() . "\0"
      . (new ReflectionClass(Shared::class))->getFileName() . "\0" . Segment::FORMAT
   ) & 0x7fffffff;
   $expectedKeyA = $rawExpectedA > 0 ? $rawExpectedA : 1;

   Context::bind('Beta');
   $LimitB = new RateLimit(limit: 2, window: 60, algorithm: Algorithms::Fixed, clock: $Clock, scope: 'auth-login');
   $CacheB = $ReadCache($LimitB);
   $DriverB = $CacheB->Driver;
   $keyB = $DriverB instanceof Shared ? $DeriveKey($DriverB) : 0;

   $codesA = [
      $Send($LimitA, '198.51.100.77'),
      $Send($LimitA, '198.51.100.77'),
      $Send($LimitA, '198.51.100.77'),
   ];
   $codesB = [
      $Send($LimitB, '198.51.100.77'),
      $Send($LimitB, '198.51.100.77'),
      $Send($LimitB, '198.51.100.77'),
   ];

   $hasProcSysvipc = is_file('/proc/sysvipc/shm') === true && is_file('/proc/sysvipc/sem') === true;
   $probeFailedFast = false;
   $probeMessage = '';
   if ($hasProcSysvipc) {
      $badKey = random_int(0x20000000, 0x6fffffff);
      while ($badKey === $keyA || $badKey === $keyB) {
         $badKey = random_int(0x20000000, 0x6fffffff);
      }
      $BadSHM = shmop_open($badKey, 'c', 0666, 262_144);
      $BadSEM = sem_get($badKey, 1, 0600, true);
      try {
         $BadLimit = new RateLimit(
            limit: 5,
            window: 60,
            Cache: new Cache([
               'driver' => 'shared',
               'segment' => $badKey,
               'size' => 262_144,
               'permissions' => 0600,
            ]),
            scope: 'auth-login'
         );
         $BadLimit->probe();
      }
      catch (RuntimeException $Exception) {
         $probeMessage = $Exception->getMessage();
         $probeFailedFast = str_contains($probeMessage, 'SysV shm')
            && str_contains($probeMessage, 'unexpected owner or permissions');
      }
      finally {
         if ($BadSHM !== false) {
            shmop_delete($BadSHM);
         }
         if ($BadSEM !== false) {
            sem_remove($BadSEM);
         }
      }
   }

   echo json_encode([
      'prefixA' => $CacheA->Config->prefix,
      'prefixB' => $CacheB->Config->prefix,
      'keyA' => $keyA,
      'expectedKeyA' => $expectedKeyA,
      'keyB' => $keyB,
      'codesA' => $codesA,
      'codesB' => $codesB,
      'hasProcSysvipc' => $hasProcSysvipc,
      'probeFailedFast' => $probeFailedFast,
      'probeMessage' => $probeMessage,
   ]);
}
finally {
   Context::reset();
   if ($DriverA instanceof Shared) {
      $DriverA->destroy();
   }
   if ($DriverB instanceof Shared) {
      $DriverB->destroy();
   }
}
PHP;
            [$c9Exit, $c9Out, $c9Err] = $runChild($storage, $c9Code, [$mockFile]);
            $c9 = json_decode($c9Out, true);

            // ! No answer is a failure: a fatal error prints none
            $missingExtOk = function_exists('shell_exec') === false;
            $missingExtOut = 'skipped';
            if (function_exists('shell_exec')) {
               $noExtScript = 'spl_autoload_register(static function (string $c) use ($argv): void {'
                  . ' $f = rtrim($argv[1], "/") . "/" . str_replace("\\\\", "/", $c) . ".php";'
                  . ' if (is_file($f)) { require $f; }'
                  . '});'
                  . '$loaded = extension_loaded("shmop");'
                  . '$err = "";'
                  . 'try { new Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit(limit: 5, window: 60, scope: "auth-login"); }'
                  . 'catch (RuntimeException $E) { $err = $E->getMessage(); }'
                  . 'echo "\n", json_encode(["loaded" => $loaded, "error" => $err]);';
               // ! What a host that comes from 1.5 has: the SysV ones, and no ext-shmop
               $missingExtOut = trim((string) shell_exec(
                  'PHP_INI_SCAN_DIR= ' . escapeshellarg(PHP_BINARY)
                  . ' -n -d extension=sysvsem -d extension=sysvshm -d display_startup_errors=0 -r ' . escapeshellarg($noExtScript)
                  . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
                  . ' 2>&1'
               ));
               $lines = explode("\n", $missingExtOut);
               $noExt = json_decode((string) end($lines), true);
               // ? Built into this PHP, ext-shmop cannot be taken away
               $missingExtOk = is_array($noExt) && (
                  $noExt['loaded'] === true
                  || (
                     str_contains((string) $noExt['error'], 'ext-shmop')
                     && str_contains((string) $noExt['error'], 'ext-sysvsem')
                  )
               );
            }

            yield assert(
               assertion: $c9Exit === 0 && is_array($c9)
                  && ($c9['prefixA'] ?? '') === 'Alpha:ratelimit:'
                  && ($c9['prefixB'] ?? '') === 'Beta:ratelimit:'
                  && ($c9['keyA'] ?? 0) > 0
                  && ($c9['keyA'] ?? 0) === ($c9['expectedKeyA'] ?? -1)
                  && ($c9['keyB'] ?? 0) > 0
                  && $c9['keyA'] !== $c9['keyB']
                  && ($c9['codesA'] ?? []) === [200, 200, 429]
                  && ($c9['codesB'] ?? []) === [200, 200, 429]
                  && (($c9['hasProcSysvipc'] ?? false) === false || ($c9['probeFailedFast'] ?? false) === true)
                  && $missingExtOk === true,
               description: "Criterion 9: RateLimit default shared store isolates Alpha & Beta under identical scope 'auth-login', binds EUID in Shared::derive(), and fails fast via eager probe() and missing extensions (out={$c9Out}, err={$c9Err}, noExt={$missingExtOut})"
            );
         }
      }
      finally {
         foreach ($fallbackDirs as $dir) {
            $purge($dir);
         }
         $purge($base);
      }
   }
);
