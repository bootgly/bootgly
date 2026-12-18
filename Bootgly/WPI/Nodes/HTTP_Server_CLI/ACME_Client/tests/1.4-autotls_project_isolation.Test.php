<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Context;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Account;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;


return new Test(
   description: 'AutoTLS defaults its storage and challenge paths to the mounted project subtree and seals ACME temp files to 0600 under default ACLs',
   test: function () {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/') . '/';

      try {
         // # Unmounted: preserves kit-level security/tls/
         Context::reset();
         $Unmounted = new AutoTLS(
            domains: ['example.com'],
            email: 'ops@example.com'
         );
         yield assert(
            assertion: $Unmounted->path === "{$storage}security/tls/"
               && $Unmounted->challenges === "{$storage}security/tls/challenges/",
            description: "unmounted AutoTLS keeps kit-level security/tls/ ({$Unmounted->path})"
         );

         // # Mounted projects get isolated security/tls/ subtrees
         Context::bind('TlsApp~One');
         $ProjectA = new AutoTLS(
            domains: ['one.example.com'],
            email: 'ops@example.com'
         );

         Context::bind('TlsApp~Two');
         $ProjectB = new AutoTLS(
            domains: ['two.example.com'],
            email: 'ops@example.com'
         );

         yield assert(
            assertion: $ProjectA->path === "{$storage}projects/TlsApp~One/security/tls/"
               && $ProjectA->challenges === "{$storage}projects/TlsApp~One/security/tls/challenges/"
               && $ProjectB->path === "{$storage}projects/TlsApp~Two/security/tls/"
               && $ProjectB->challenges === "{$storage}projects/TlsApp~Two/security/tls/challenges/",
            description: "mounted projects receive isolated AutoTLS paths ({$ProjectA->path} vs {$ProjectB->path})"
         );

         // # Explicit path override still wins while mounted
         $Explicit = new AutoTLS(
            domains: ['custom.example.com'],
            email: 'ops@example.com',
            path: '/tmp/bootgly-custom-tls',
            challenges: '/tmp/bootgly-shared-challenges'
         );
         yield assert(
            assertion: $Explicit->path === '/tmp/bootgly-custom-tls/'
               && $Explicit->challenges === '/tmp/bootgly-shared-challenges/',
            description: 'explicit path and challenges overrides remain respected while mounted'
         );

         // # Real setfacl -d check for Account and Challenges sealing temp files to 0600
         $lab = (string) realpath(Temporaries::reserve('acme-acl-seal'));
         $accountDir = "{$lab}/account";
         $challengeDir = "{$lab}/challenges";
         mkdir($accountDir, 0o700, true);
         mkdir($challengeDir, 0o700, true);
         $aclReady = false;
         if (function_exists('shell_exec') && trim((string) shell_exec('command -v setfacl 2>/dev/null')) !== '') {
            $outA = [];
            $rcA = 1;
            $outC = [];
            $rcC = 1;
            @exec('setfacl -d -m u::rwX,g::rwX,o::rX ' . escapeshellarg($accountDir) . ' 2>/dev/null', $outA, $rcA);
            @exec('setfacl -d -m u::rwX,g::rwX,o::rX ' . escapeshellarg($challengeDir) . ' 2>/dev/null', $outC, $rcC);
            if ($rcA === 0 && $rcC === 0) {
               $canaryMode = static function (string $dir): int {
                  $canaryPath = "{$dir}/.acl-canary";
                  $previousMask = umask(0o077);
                  try {
                     $canary = @fopen($canaryPath, 'x+b');
                     if (is_resource($canary)) {
                        fclose($canary);
                     }
                  }
                  finally {
                     umask($previousMask);
                  }
                  clearstatcache(true, $canaryPath);
                  $stat = @lstat($canaryPath);
                  @unlink($canaryPath);

                  return is_array($stat) ? ((int) $stat['mode'] & 0o777) : 0;
               };
               $aclReady = ($canaryMode($accountDir) & 0o077) !== 0
                  && ($canaryMode($challengeDir) & 0o077) !== 0;
            }
         }
         $purge = static function (string $path) use (&$purge): void {
            if (is_link($path)) {
               @unlink($path);

               return;
            }
            if (is_dir($path)) {
               foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
                  $purge("{$path}/{$entry}");
               }
               @rmdir($path);

               return;
            }
            @unlink($path);
         };
         try {
            if ($aclReady === true) {
               $Account = new Account($accountDir);
               $key = $Account->Key;
               $Account->save('https://acme.example/acct/1');
               clearstatcache(true, "{$accountDir}/key.pem");
               clearstatcache(true, "{$accountDir}/url");
               $keyStat = @lstat("{$accountDir}/key.pem");
               $urlStat = @lstat("{$accountDir}/url");

               $saved = Challenges::save('token_acl_123', 'token_acl_123.thumb', $challengeDir);
               clearstatcache(true, "{$challengeDir}/token_acl_123");
               $chalStat = @lstat("{$challengeDir}/token_acl_123");

               $keyMode = is_array($keyStat) ? ((int) $keyStat['mode'] & 0o777) : -1;
               $urlMode = is_array($urlStat) ? ((int) $urlStat['mode'] & 0o777) : -1;
               $chalMode = is_array($chalStat) ? ((int) $chalStat['mode'] & 0o777) : -1;

               yield assert(
                  assertion: $key->algorithm === 'RS256'
                     && $saved === true
                     && $keyMode === 0o600
                     && $urlMode === 0o600
                     && $chalMode === 0o600,
                  description: "Account and Challenges seal newly created temp files to 0600 under real setfacl -d default ACL (key=" . decoct($keyMode) . ', url=' . decoct($urlMode) . ', challenge=' . decoct($chalMode) . ')'
               );
            }
            else {
               yield (new Assertion(
                  description: 'Default ACL seal leg: setfacl unavailable or filesystem refused/ignored default ACLs'
               ))->skip();
            }

            // # Foreign-owned leaf directories (both outside and inside project scope) are refused
            $probeNs = static function (array $command): bool {
               if (function_exists('proc_open') === false) {
                  return false;
               }
               $Process = @proc_open(
                  $command,
                  [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                  $pipes
               );
               if (is_resource($Process) === false) {
                  return false;
               }
               $deadline = microtime(true) + 5;
               do {
                  $status = proc_get_status($Process);
                  if ($status['running'] === false) {
                     proc_close($Process);

                     return $status['exitcode'] === 0;
                  }
                  usleep(10_000);
               }
               while (microtime(true) < $deadline);
               proc_terminate($Process, 9);
               proc_close($Process);

               return false;
            };

            $nsPrefix = null;
            if (function_exists('exec')) {
               $chownProbe = "{$lab}/chown-probe";
               mkdir($chownProbe, 0o755);
               if (
                  function_exists('posix_geteuid')
                  && posix_geteuid() === 0
                  && $probeNs(['sh', '-c', 'chown 1:1 "$0" && chown 0:0 "$0"', $chownProbe])
               ) {
                  $nsPrefix = '';
               }
               elseif (
                  $probeNs(['unshare', '--user', '--map-root-user', 'true'])
                  && $probeNs(['unshare', '--user', '--map-root-user', '--map-auto', 'sh', '-c', 'chown 1:1 "$0" && chown 0:0 "$0"', $chownProbe])
               ) {
                  $nsPrefix = 'unshare --user --map-root-user --map-auto ';
               }
               @rmdir($chownProbe);
            }
            if ($nsPrefix !== null) {
               $foreignBase = "{$lab}/foreign-leaf";
               $foreignStorage = "{$foreignBase}/storage";
               mkdir($foreignStorage, 0o755, true);
               chmod($lab, 0o755);
               chmod($foreignBase, 0o755);

               $scriptFile = "{$foreignBase}/check.php";
               $childCode = "<?php\n"
                  . "define('BOOTGLY_STORAGE_BASE', " . var_export($foreignStorage, true) . ");\n"
                  . "define('BOOTGLY_STORAGE_DIR', " . var_export("{$foreignStorage}/", true) . ");\n"
                  . "require " . var_export(BOOTGLY_ROOT_DIR . 'autoboot.php', true) . ";\n"
                  . <<<'PHP'
                  use Bootgly\ABI\Context;
                  use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Account;
                  use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;

                  $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
                  $base = dirname($storage);
                  $userInfo = posix_getpwnam('daemon') ?: posix_getpwnam('bin');
                  $foreignUID = is_array($userInfo) ? (int) $userInfo['uid'] : 2;
                  $foreignGID = is_array($userInfo) ? (int) $userInfo['gid'] : 2;

                  $outsideAccount = "{$base}/outside-account";
                  $outsideChallenges = "{$base}/outside-challenges";
                  $projectAccount = "{$storage}/projects/IsoApp/security/tls/account";
                  $projectChallenges = "{$storage}/projects/IsoApp/security/tls/challenges";

                  $dirs = [$outsideAccount, $outsideChallenges, $projectAccount, $projectChallenges];
                  $savedMask = umask(0o022);
                  try {
                     foreach ($dirs as $dir) {
                        mkdir($dir, 0o755, true);
                        chmod($dir, 0o755);
                        chown($dir, $foreignUID);
                        chgrp($dir, $foreignGID);
                     }
                  }
                  finally {
                     umask($savedMask);
                  }

                  $inspectDir = static function (string $dir): array {
                     clearstatcache(true, $dir);
                     $stat = @lstat($dir);
                     $entries = @scandir($dir);

                     return [
                        'mode' => is_array($stat) ? ((int) $stat['mode'] & 0o777) : -1,
                        'uid' => is_array($stat) ? (int) $stat['uid'] : -1,
                        'entries' => is_array($entries) ? array_values(array_diff($entries, ['.', '..'])) : null,
                     ];
                  };

                  try {
                     Context::bind('IsoApp');

                     $checkAccount = static function (string $dir) use ($inspectDir): array {
                        $prepared = Context::prepare($dir);
                        $Account = new Account($dir);
                        $saveThrew = false;
                        try {
                           $Account->save('https://acme.example/acct/foreign');
                        }
                        catch (RuntimeException) {
                           $saveThrew = true;
                        }
                        $keyThrew = false;
                        try {
                           $ignored = $Account->Key;
                           unset($ignored);
                        }
                        catch (RuntimeException) {
                           $keyThrew = true;
                        }
                        $after = $inspectDir($dir);

                        return [
                           'prepared' => $prepared,
                           'saveThrew' => $saveThrew,
                           'keyThrew' => $keyThrew,
                           'urlNull' => $Account->URL === null,
                           'mode' => $after['mode'],
                           'entries' => $after['entries'],
                        ];
                     };

                     $checkChallenges = static function (string $dir) use ($inspectDir): array {
                        $prepared = Context::prepare($dir);
                        $saved = Challenges::save('token_foreign_1', 'token_foreign_1.thumb', $dir);
                        $after = $inspectDir($dir);

                        return [
                           'prepared' => $prepared,
                           'saved' => $saved,
                           'mode' => $after['mode'],
                           'entries' => $after['entries'],
                        ];
                     };

                     echo json_encode([
                        'euid' => posix_geteuid(),
                        'foreignUID' => $foreignUID,
                        'outsideAccount' => $checkAccount($outsideAccount),
                        'projectAccount' => $checkAccount($projectAccount),
                        'outsideChallenges' => $checkChallenges($outsideChallenges),
                        'projectChallenges' => $checkChallenges($projectChallenges),
                     ]);
                  }
                  finally {
                     foreach ($dirs as $dir) {
                        @chown($dir, 0);
                        @chgrp($dir, 0);
                     }
                  }
                  PHP;
               file_put_contents($scriptFile, $childCode);
               $lines = [];
               $rc = 1;
               exec(
                  $nsPrefix
                     . escapeshellarg(PHP_BINARY)
                     . ' -d opcache.jit=0 '
                     . escapeshellarg($scriptFile)
                     . ' 2>&1',
                  $lines,
                  $rc
               );
               $raw = trim(implode("\n", $lines));
               @unlink($scriptFile);
               $data = json_decode($raw, true);

               yield assert(
                  assertion: $rc === 0
                     && is_array($data)
                     && ($data['euid'] ?? -1) === 0
                     && ($data['foreignUID'] ?? 0) > 0
                     && array_key_exists('prepared', $data['outsideAccount'] ?? [])
                     && $data['outsideAccount']['prepared'] === null
                     && ($data['outsideAccount']['saveThrew'] ?? false) === true
                     && ($data['outsideAccount']['keyThrew'] ?? false) === true
                     && ($data['outsideAccount']['urlNull'] ?? false) === true
                     && ($data['outsideAccount']['mode'] ?? -1) === 0o755
                     && ($data['outsideAccount']['entries'] ?? null) === []
                     && ($data['projectAccount']['prepared'] ?? null) === true
                     && ($data['projectAccount']['saveThrew'] ?? false) === true
                     && ($data['projectAccount']['keyThrew'] ?? false) === true
                     && ($data['projectAccount']['urlNull'] ?? false) === true
                     && ($data['projectAccount']['mode'] ?? -1) === 0o755
                     && ($data['projectAccount']['entries'] ?? null) === []
                     && array_key_exists('prepared', $data['outsideChallenges'] ?? [])
                     && $data['outsideChallenges']['prepared'] === null
                     && ($data['outsideChallenges']['saved'] ?? true) === false
                     && ($data['outsideChallenges']['mode'] ?? -1) === 0o755
                     && ($data['outsideChallenges']['entries'] ?? null) === []
                     && ($data['projectChallenges']['prepared'] ?? null) === true
                     && ($data['projectChallenges']['saved'] ?? true) === false
                     && ($data['projectChallenges']['mode'] ?? -1) === 0o755
                     && ($data['projectChallenges']['entries'] ?? null) === [],
                  description: "Account and Challenges::save() refuse foreign-owned leaf directories both outside (Context::prepare() === null) and inside (Context::prepare() === true) project scope without writing or chmodding ({$raw})"
               );
            }
            else {
               yield (new Assertion(
                  description: 'Foreign-owned leaf directory leg: unshare --user --map-root-user --map-auto with CAP_CHOWN unavailable'
               ))->skip();
            }
            // # Symlink swap in a child process (stale parent stat cache) + trailing-slash path rejection
            $swapAccountDir = "{$lab}/swap-account";
            $swapAccountBackup = "{$lab}/swap-account.orig";
            $swapAccountOutside = "{$lab}/swap-account-outside";
            $swapChalDir = "{$lab}/swap-challenges";
            $swapChalBackup = "{$lab}/swap-challenges.orig";
            $swapChalOutside = "{$lab}/swap-challenges-outside";
            mkdir($swapAccountDir, 0o700, true);
            mkdir($swapAccountOutside, 0o700, true);
            mkdir($swapChalDir, 0o700, true);
            mkdir($swapChalOutside, 0o700, true);

            $swapInChild = static function (string $dir, string $backup, string $outside): bool {
               $script = 'exit(rename($argv[1], $argv[2]) && symlink($argv[3], $argv[1]) ? 0 : 1);';
               $Process = proc_open(
                  [PHP_BINARY, '-r', $script, $dir, $backup, $outside],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                  $pipes
               );

               return is_resource($Process) && proc_close($Process) === 0;
            };

            $SwapAccount = new Account($swapAccountDir);
            $SwapAccount->save('https://acme.example/acct/before-swap');
            $Contain = new ReflectionMethod(Account::class, 'contain');
            $warmLink = is_link($swapAccountDir);
            $accountSwapped = $swapInChild($swapAccountDir, $swapAccountBackup, $swapAccountOutside);
            $containedAfterSwap = $Contain->invoke($SwapAccount, "{$swapAccountDir}/url");
            $swapSaveThrew = false;
            try {
               $SwapAccount->save('https://acme.example/acct/after-swap');
            }
            catch (RuntimeException) {
               $swapSaveThrew = true;
            }
            $swapSlashSaveThrew = false;
            try {
               (new Account("{$swapAccountDir}/"))->save('https://acme.example/acct/after-swap-slash');
            }
            catch (RuntimeException) {
               $swapSlashSaveThrew = true;
            }
            $swapAccountEntries = array_values(array_diff((array) @scandir($swapAccountOutside), ['.', '..']));

            $Validate = new ReflectionMethod(Challenges::class, 'validate');
            $chalBeforeSwap = Challenges::save('token_swap_1', 'token_swap_1.thumb', "{$swapChalDir}/");
            $warmChalLink = is_link($swapChalDir);
            $chalSwapped = $swapInChild($swapChalDir, $swapChalBackup, $swapChalOutside);
            $validateAfterSwap = $Validate->invoke(null, "{$swapChalDir}/");
            $chalAfterSwap = Challenges::save('token_swap_2', 'token_swap_2.thumb', "{$swapChalDir}/");
            $swapChalEntries = array_values(array_diff((array) @scandir($swapChalOutside), ['.', '..']));

            yield assert(
               assertion: $warmLink === false
                  && $accountSwapped === true
                  && $containedAfterSwap === false
                  && $swapSaveThrew === true
                  && $swapSlashSaveThrew === true
                  && $swapAccountEntries === []
                  && $chalBeforeSwap === true
                  && $warmChalLink === false
                  && $chalSwapped === true
                  && $validateAfterSwap === false
                  && $chalAfterSwap === false
                  && $swapChalEntries === [],
               description: 'Account::contain() and Challenges::validate() detect child-process symlink swaps despite a stale parent stat cache before the post-mkdir leaf recheck, and Account::save()/Challenges::save() reject trailing-slash symlink paths while valid trailing-slash Challenges::save() succeeds'
            );
         }
         finally {
            $purge($lab);
         }
      }
      finally {
         Context::reset();
      }
   }
);
