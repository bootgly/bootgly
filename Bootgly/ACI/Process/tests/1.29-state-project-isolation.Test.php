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
use Bootgly\ABI\Resources\Storage;
use Bootgly\ACI\Process\State;
use Bootgly\ACI\Process\States;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'mounted projects isolate pids/, States discovers across projects + legacy, and ACL group-writable kit storage is accepted',
   skip: function_exists('shell_exec') === false,
   test: function () {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $PID = posix_getpid();
      $suffix = bin2hex(random_bytes(3));
      $slugA = "ProcIsoA~{$suffix}";
      $slugB = "ProcIsoB~{$suffix}";
      $legacyId = "ProcIsoLegacy~{$suffix}";

      $purge = static function (string $path) use (&$purge): void {
         if (is_link($path)) {
            @unlink($path);
            return;
         }
         if (is_dir($path)) {
            @chmod($path, 0755);
            foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
               $purge("{$path}/{$entry}");
            }
            @rmdir($path);
            return;
         }
         @unlink($path);
      };

      $StateA = null;
      $StateB = null;
      $Legacy = null;

      try {
         // # 1. Two mounted projects get isolated pids/ subtrees
         Context::bind($slugA);
         $StateA = new State($slugA, '8101');
         $heldA = $StateA->lock(LOCK_EX | LOCK_NB);
         $StateA->save([
            'master' => $PID, 'workers' => [], 'started' => time(),
            'type' => 'WPI', 'host' => '127.0.0.1', 'port' => 8101,
         ]);

         Context::bind($slugB);
         $StateB = new State($slugB, '8102');
         $heldB = $StateB->lock(LOCK_EX | LOCK_NB);
         $StateB->save([
            'master' => $PID, 'workers' => [], 'started' => time(),
            'type' => 'WPI', 'host' => '127.0.0.1', 'port' => 8102,
         ]);

         Context::reset();
         $Legacy = new State($legacyId, '8103');
         $heldLegacy = $Legacy->lock(LOCK_EX | LOCK_NB);
         $Legacy->save([
            'master' => $PID, 'workers' => [], 'started' => time(),
            'type' => 'WPI', 'host' => '127.0.0.1', 'port' => 8103,
         ]);

         yield assert(
            assertion: $heldA && $heldB && $heldLegacy
               && $StateA->pidFile === "{$storage}/projects/{$slugA}/pids/{$slugA}.8101.json"
               && $StateB->pidFile === "{$storage}/projects/{$slugB}/pids/{$slugB}.8102.json"
               && $Legacy->pidFile === "{$storage}/pids/{$legacyId}.8103.json",
            description: 'mounted projects store state under storage/projects/<scope>/pids/ while unmounted stays in storage/pids/'
         );

         // # 2. Unmounted global discovery (States::scan/locate/authenticate/resolve/list) finds all three
         $scanA = States::scan($slugA);
         $scanB = States::scan($slugB);
         $scanLegacy = States::scan($legacyId);
         $listedAll = States::list();
         $listedA = States::list($slugA);

         yield assert(
            assertion: array_map('strval', array_keys($scanA)) === ['8101']
               && array_map('strval', array_keys($scanB)) === ['8102']
               && array_map('strval', array_keys($scanLegacy)) === ['8103']
               && (States::locate($slugA, '8101')['port'] ?? null) === 8101
               && (States::locate($slugB, '8102')['port'] ?? null) === 8102
               && (States::locate($legacyId, '8103')['port'] ?? null) === 8103
               && States::authenticate($slugA, '8101', $PID) === true
               && States::authenticate($slugB, '8102', $PID) === true
               && States::resolve($slugA, '8101')?->tapFile === $StateA->tapFile
               && States::resolve($slugB, '8102')?->tapFile === $StateB->tapFile
               && in_array($StateA->pidFile, $listedAll, true)
               && in_array($StateB->pidFile, $listedAll, true)
               && in_array($Legacy->pidFile, $listedAll, true)
               && $listedA === [$StateA->pidFile],
            description: 'States discovers, authenticates, resolves and lists (kit-wide and id-filtered) per-project and legacy instances from an unmounted process'
         );

         // # 3. Discovery over a non-existent project creates NO directories on disk
         $ghost = "ProcIsoGhost~{$suffix}";
         $ghostScan = States::scan($ghost);
         $ghostLocate = States::locate($ghost, '9999');
         $ghostResolve = States::resolve($ghost, '9999');
         yield assert(
            assertion: $ghostScan === [] && $ghostLocate === null && $ghostResolve === null
               && is_dir("{$storage}/projects/{$ghost}") === false,
            description: 'States discovery never creates directories for absent projects'
         );

         // # 4. Local::prepare() under umask(0002) keeps storage/projects/<scope> non-group-writable
         $storageSlug = "ProcIsoStore~{$suffix}";
         $savedUmask = umask(0002);
         try {
            Context::bind($storageSlug);
            $Disk = new Storage();
            $stream = fopen('php://memory', 'r+b');
            assert($stream !== false);
            fwrite($stream, 'payload');
            rewind($stream);
            $Disk->write('nested/file.txt', $stream);
            fclose($stream);

            $projectStat = @lstat("{$storage}/projects/{$storageSlug}");
            $StateAfterStorage = new State($storageSlug, '8104');
         }
         finally {
            umask($savedUmask);
            Context::reset();
         }
         yield assert(
            assertion: is_array($projectStat)
               && (((int) $projectStat['mode'] & 0022) === 0)
               && $StateAfterStorage->pidFile === "{$storage}/projects/{$storageSlug}/pids/{$storageSlug}.8104.json",
            description: 'Local::prepare() under umask(0002) leaves storage/projects/<scope> non-group-writable so State accepts it (mode='
               . (is_array($projectStat) ? decoct((int) $projectStat['mode'] & 0777) : 'none') . ')'
         );
         $purge("{$storage}/projects/{$storageSlug}");

         // # 5. Sticky-bit ACL policy: sticky 1775 kit storage passes State & Session\Handlers\File,
         //   while non-sticky 0775 is refused; discover:true never mutates directory mode/ownership
         $root = BOOTGLY_ROOT_BASE;
         $base = Temporaries::reserve('state-acl-policy');
         $child = "{$base}/child.php";
         @mkdir($base, 0755, true);
         chmod($base, 0755);
         file_put_contents($child, <<<'PHP'
         <?php
         define('BOOTGLY_STORAGE_DIR', rtrim($_SERVER['argv'][2], '/') . '/');
         require $_SERVER['argv'][3] . '/autoboot.php';
         $slug = $_SERVER['argv'][4];
         $mode = $_SERVER['argv'][5] ?? 'state';
         if ($slug !== '' && $mode !== 'discover' && $mode !== 'foreign-discover' && $mode !== 'foreign-ancestor-sweep') {
            Bootgly\ABI\Context::bind($slug);
         }
         try {
            if ($mode === 'discover') {
               new Bootgly\ACI\Process\State($slug, '1', project: $slug);
               echo 'OK';
            }
            elseif ($mode === 'reclaim') {
               $cwdBefore = getcwd();
               new Bootgly\ACI\Process\State($slug, '1');
               $cwdAfter = getcwd();
               echo $cwdBefore === $cwdAfter ? 'OK' : 'CWD_CHANGED';
            }
            elseif ($mode === 'swap-link') {
               $State = new Bootgly\ACI\Process\State($slug, '1');
               $State->lock(LOCK_EX | LOCK_NB);
               $State->save([
                  'master' => posix_getpid(), 'workers' => [], 'started' => time(),
                  'type' => 'CLI',
               ]);
               $State->lock(LOCK_UN);

               $storageDir = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $pids = "{$storageDir}/projects/{$slug}/pids";
               $backup = "{$storageDir}/projects/{$slug}/pids.orig";
               $victim = dirname($storageDir) . '/swap-victim';
               @mkdir($victim, 0755, true);
               file_put_contents("{$victim}/{$slug}.1.json", 'victim-secret');
               file_put_contents("{$victim}/{$slug}.1.command", 'victim-cmd');

               Bootgly\ABI\Context::reset();
               $ResolvedA = Bootgly\ACI\Process\States::resolve($slug, '1');
               rename($pids, $backup);
               symlink($victim, $pids);
               $lockRefused = $ResolvedA !== null && $ResolvedA->lock(LOCK_EX | LOCK_NB) === false;
               $saveRefused = false;
               if ($ResolvedA !== null) {
                  try {
                     $ResolvedA->save(['master' => 1]);
                  }
                  catch (RuntimeException) {
                     $saveRefused = true;
                  }
               }
               $victimLockAbsent = file_exists("{$victim}/{$slug}.1.lock") === false;
               $victimIntactA = file_get_contents("{$victim}/{$slug}.1.json") === 'victim-secret';

               unlink($pids);
               rename($backup, $pids);

               $ResolvedB = Bootgly\ACI\Process\States::resolve($slug, '1');
               $acquired = $ResolvedB !== null && $ResolvedB->lock(LOCK_EX | LOCK_NB);
               rename($pids, $backup);
               symlink($victim, $pids);
               $hardlinked = link("{$backup}/{$slug}.1.lock", "{$victim}/{$slug}.1.lock");
               $cleanRefused = $ResolvedB !== null && $ResolvedB->clean() === false;
               $ResolvedB?->lock(LOCK_UN);
               @unlink("{$victim}/{$slug}.1.lock");
               $victimIntactB = file_get_contents("{$victim}/{$slug}.1.json") === 'victim-secret'
                  && file_get_contents("{$victim}/{$slug}.1.command") === 'victim-cmd';

               unlink($pids);
               rename($backup, $pids);

               // Swap project ancestor to a symlink pointing at a victim project with a real owned pids/
               // and a stale backdated sibling: sweep(0) must return 0 and preserve both sibling files
               $projectDir = "{$storageDir}/projects/{$slug}";
               $projectBackup = "{$storageDir}/projects/{$slug}.orig";
               $victimProject = dirname($storageDir) . '/swap-victim-proj';
               @mkdir("{$victimProject}/pids", 0755, true);
               chmod("{$victimProject}/pids", 0755);
               file_put_contents("{$victimProject}/pids/{$slug}.2.json", 'victim-sibling');
               touch("{$victimProject}/pids/{$slug}.2.lock");
               chmod("{$victimProject}/pids/{$slug}.2.lock", 0600);
               touch("{$victimProject}/pids/{$slug}.2.lock", time() - 600);
               touch("{$victimProject}/pids/{$slug}.2.json", time() - 600);

               rename($projectDir, $projectBackup);
               symlink($victimProject, $projectDir);
               $sweepSymDirectZero = $State->sweep(0) === 0;
               $sweepSymResolvedZero = $ResolvedB !== null && $ResolvedB->sweep(0) === 0;
               $victimSiblingIntact = is_file("{$victimProject}/pids/{$slug}.2.lock")
                  && is_file("{$victimProject}/pids/{$slug}.2.json")
                  && file_get_contents("{$victimProject}/pids/{$slug}.2.json") === 'victim-sibling';

               unlink($projectDir);
               rename($projectBackup, $projectDir);

               echo json_encode([
                  'lockRefused' => $lockRefused,
                  'saveRefused' => $saveRefused,
                  'victimLockAbsent' => $victimLockAbsent,
                  'victimIntactA' => $victimIntactA,
                  'acquired' => $acquired,
                  'hardlinked' => $hardlinked,
                  'cleanRefused' => $cleanRefused,
                  'victimIntactB' => $victimIntactB,
                  'sweepSymDirectZero' => $sweepSymDirectZero,
                  'sweepSymResolvedZero' => $sweepSymResolvedZero,
                  'victimSiblingIntact' => $victimSiblingIntact,
               ]);
            }
            elseif ($mode === 'foreign-ancestor-sweep') {
               $Resolved = Bootgly\ACI\Process\States::resolve($slug, '1');
               $swept = $Resolved !== null ? $Resolved->sweep(0) : -1;
               $pids = rtrim(BOOTGLY_STORAGE_DIR, '/') . "/projects/{$slug}/pids";
               echo json_encode([
                  'resolved' => $Resolved !== null,
                  'swept' => $swept,
                  'siblingLockIntact' => is_file("{$pids}/{$slug}.2.lock"),
                  'siblingJsonIntact' => is_file("{$pids}/{$slug}.2.json")
                     && file_get_contents("{$pids}/{$slug}.2.json") === '{"master":88888,"workers":[],"started":1,"type":"CLI"}',
               ]);
            }
            elseif ($mode === 'foreign-discover') {
               $Resolved = Bootgly\ACI\Process\States::resolve($slug, '1');
               $readData = $Resolved?->read();
               $lockRefused = $Resolved !== null && $Resolved->lock(LOCK_EX | LOCK_NB) === false;
               $saveRefused = false;
               if ($Resolved !== null) {
                  try {
                     $Resolved->save(['master' => 1]);
                  }
                  catch (RuntimeException) {
                     $saveRefused = true;
                  }
               }
               $ownRefused = $Resolved !== null && $Resolved->own(0, 0) === false;
               $sweepZero = $Resolved !== null && $Resolved->sweep(0) === 0;
               echo json_encode([
                  'resolved' => $Resolved !== null,
                  'readOk' => is_array($readData) && ($readData['type'] ?? null) === 'CLI',
                  'lockRefused' => $lockRefused,
                  'saveRefused' => $saveRefused,
                  'ownRefused' => $ownRefused,
                  'sweepZero' => $sweepZero,
               ]);
            }
            elseif ($mode === 'session') {
               $File = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File();
               $sid = bin2hex(random_bytes(16));
               echo ($File->write($sid, 'ok') && $File->read($sid) === 'ok') ? 'OK' : 'FAIL';
            }
            else {
               new Bootgly\ACI\Process\State($slug !== '' ? $slug : 'AclTest', '1');
               echo 'OK';
            }
         }
         catch (RuntimeException $Exception) {
            echo $Exception->getMessage();
         }
         PHP);

         $probe = static function (string $dir, string $slug, string $mode = 'state') use ($root, $child): string {
            $command = escapeshellarg(PHP_BINARY)
               . ' -d opcache.jit=0 -r ' . escapeshellarg('require $_SERVER["argv"][1];')
               . ' ' . escapeshellarg($child)
               . ' ' . escapeshellarg($dir)
               . ' ' . escapeshellarg($root)
               . ' ' . escapeshellarg($slug)
               . ' ' . escapeshellarg($mode)
               . ' 2>&1';

            return trim((string) shell_exec($command));
         };

         try {
            // @ 5a0. Truly fresh kit where BOOTGLY_STORAGE_DIR does not exist yet
            mkdir("{$base}/fresh-kit", 0755, true);
            $freshStorage = "{$base}/fresh-kit/storage";
            $freshMountedResult = $probe($freshStorage, 'FreshApp');
            $freshStorageStat = @lstat($freshStorage);
            $freshProjectsStat = @lstat("{$freshStorage}/projects");
            $freshProjectStat = @lstat("{$freshStorage}/projects/FreshApp");
            $freshPidsStat = @lstat("{$freshStorage}/projects/FreshApp/pids");
            $expectedFreshProjectMode = posix_geteuid() === 0 ? 0755 : 0700;

            mkdir("{$base}/fresh-unmounted", 0755, true);
            $freshUnmountedStorage = "{$base}/fresh-unmounted/storage";
            $freshUnmountedResult = $probe($freshUnmountedStorage, '');
            $freshUnmountedStorageStat = @lstat($freshUnmountedStorage);
            $freshUnmountedPidsStat = @lstat("{$freshUnmountedStorage}/pids");

            yield assert(
               assertion: $freshMountedResult === 'OK'
                  && is_array($freshStorageStat) && (((int) $freshStorageStat['mode'] & 07777) === 0755)
                  && is_array($freshProjectsStat) && (((int) $freshProjectsStat['mode'] & 07777) === 0755)
                  && is_array($freshProjectStat) && (((int) $freshProjectStat['mode'] & 07777) === $expectedFreshProjectMode)
                  && is_array($freshPidsStat) && (((int) $freshPidsStat['mode'] & 07777) === 0755)
                  && $freshUnmountedResult === 'OK'
                  && is_array($freshUnmountedStorageStat) && (((int) $freshUnmountedStorageStat['mode'] & 07777) === 0755)
                  && is_array($freshUnmountedPidsStat) && (((int) $freshUnmountedPidsStat['mode'] & 07777) === 0755),
               description: "fresh kit without pre-created storage/ succeeds for mounted and unmounted State with safe modes (mounted={$freshMountedResult}, unmounted={$freshUnmountedResult})"
            );

            // @ 5a. Sticky 1775 kit storage: creates storage/projects as 1775,
            //   passes State::protect() AND Session\Handlers\File; unmounted still refuses 1775
            mkdir("{$base}/acl", 0755, true);
            chmod("{$base}/acl", 01775);
            $mountedResult = $probe("{$base}/acl", 'AclApp');
            $sessionResult = $probe("{$base}/acl", 'AclApp', 'session');
            $unmountedResult = $probe("{$base}/acl", '');
            $aclProjectsStat = @lstat("{$base}/acl/projects");
            $aclProjectStat = @lstat("{$base}/acl/projects/AclApp");
            $aclPidsStat = @lstat("{$base}/acl/projects/AclApp/pids");

            yield assert(
               assertion: $mountedResult === 'OK'
                  && $sessionResult === 'OK'
                  && is_array($aclProjectsStat) && (((int) $aclProjectsStat['mode'] & 07777) === 01775)
                  && is_array($aclProjectStat) && (((int) $aclProjectStat['mode'] & 0022) === 0)
                  && is_array($aclPidsStat) && (((int) $aclPidsStat['mode'] & 0022) === 0)
                  && str_contains($unmountedResult, 'group/world-writable (01775)'),
               description: "mounted State and Session\\Handlers\\File accept sticky 1775 kit storage (creating storage/projects as 1775 and keeping project dir/pids closed), while unmounted refuses 1775 (mounted={$mountedResult}, session={$sessionResult}, unmounted={$unmountedResult})"
            );

            // @ 5a2. Non-sticky 0775 kit storage/ and storage/projects/ are both refused
            mkdir("{$base}/nonsticky", 0755, true);
            chmod("{$base}/nonsticky", 0775);
            $nonStickyStorageResult = $probe("{$base}/nonsticky", 'NonStickyApp');
            mkdir("{$base}/nonsticky-proj/projects", 0755, true);
            chmod("{$base}/nonsticky-proj/projects", 0775);
            $nonStickyProjectsResult = $probe("{$base}/nonsticky-proj", 'NonStickyApp');

            yield assert(
               assertion: str_contains($nonStickyStorageResult, "group/world-writable without sticky bit (0775): {$base}/nonsticky")
                  && is_dir("{$base}/nonsticky/projects") === false
                  && str_contains($nonStickyProjectsResult, "group/world-writable without sticky bit (0775): {$base}/nonsticky-proj/projects"),
               description: "mounted State refuses non-sticky 0775 storage/ and storage/projects/ without creating subdirs (storage={$nonStickyStorageResult}, projects={$nonStickyProjectsResult})"
            );

            // @ 5b. Symlinked kit storage/ is still refused when mounted
            mkdir("{$base}/real", 0755);
            symlink("{$base}/real", "{$base}/symstorage");
            $symResult = $probe("{$base}/symstorage", 'SymApp');
            yield assert(
               assertion: str_contains($symResult, "symbolic link: {$base}/symstorage"),
               description: "mounted State still refuses symlinked kit storage ({$symResult})"
            );

            // @ 5c. Symlinked project root is refused when mounted
            mkdir("{$base}/symproj/projects", 0755, true);
            symlink("{$base}/real", "{$base}/symproj/projects/BadApp");
            $symProjResult = $probe("{$base}/symproj", 'BadApp');
            yield assert(
               assertion: str_contains($symProjResult, "symbolic link: {$base}/symproj/projects/BadApp"),
               description: "mounted State refuses symlinked project root ({$symProjResult})"
            );

            // @ 5d. World-writable kit storage/ and storage/projects/ (both 0777 and sticky 01777) are refused even when mounted
            mkdir("{$base}/world/projects", 0755, true);
            chmod("{$base}/world", 0777);
            $worldResult = $probe("{$base}/world", 'WorldApp');

            mkdir("{$base}/world-sticky", 0755, true);
            chmod("{$base}/world-sticky", 01777);
            $worldStickyStorage = $probe("{$base}/world-sticky", 'WorldStickyApp');

            mkdir("{$base}/world-sticky-proj/projects", 0755, true);
            chmod("{$base}/world-sticky-proj/projects", 01777);
            $worldStickyProjects = $probe("{$base}/world-sticky-proj", 'WorldStickyApp');

            yield assert(
               assertion: str_contains($worldResult, "world-writable (0777): {$base}/world")
                  && str_contains($worldStickyStorage, "world-writable (01777): {$base}/world-sticky")
                  && is_dir("{$base}/world-sticky/projects") === false
                  && str_contains($worldStickyProjects, "world-writable (01777): {$base}/world-sticky-proj/projects")
                  && is_dir("{$base}/world-sticky-proj/projects/WorldStickyApp") === false,
               description: "mounted State refuses world-writable storage/ and storage/projects/ even when sticky (0777={$worldResult}, 01777-storage={$worldStickyStorage}, 01777-projects={$worldStickyProjects})"
            );

            // @ 5e. Group-writable project root (0775) is refused when mounted
            mkdir("{$base}/badproj/projects/OpenApp/pids", 0755, true);
            chmod("{$base}/badproj", 01775);
            chmod("{$base}/badproj/projects", 01775);
            chmod("{$base}/badproj/projects/OpenApp", 0775);
            $openProjResult = $probe("{$base}/badproj", 'OpenApp');
            yield assert(
               assertion: str_contains($openProjResult, "group/world-writable (0775): {$base}/badproj/projects/OpenApp"),
               description: "mounted State refuses group-writable project root ({$openProjResult})"
            );

            // @ 5f. Group-writable project pids/ (0775) is refused for non-root
            if (posix_geteuid() !== 0) {
               mkdir("{$base}/badpids/projects/App/pids", 0755, true);
               chmod("{$base}/badpids/projects/App", 0700);
               chmod("{$base}/badpids/projects/App/pids", 0775);
               $openPidsResult = $probe("{$base}/badpids", 'App');
               yield assert(
                  assertion: str_contains($openPidsResult, "group/world-writable (0775): {$base}/badpids/projects/App/pids"),
                  description: "mounted State refuses group-writable project pids/ ({$openPidsResult})"
               );
            }

            // @ 5g. discover:true mode never mutates pids/ mode or ownership (even as UID 0)
            mkdir("{$base}/disc/projects/DiscApp/pids", 0755, true);
            chmod("{$base}/disc/projects/DiscApp", 0755);
            chmod("{$base}/disc/projects/DiscApp/pids", 0775);
            $discResult = $probe("{$base}/disc", 'DiscApp', 'discover');
            $discStat = @lstat("{$base}/disc/projects/DiscApp/pids");
            $discMode = is_array($discStat) ? ((int) $discStat['mode'] & 07777) : -1;

            $rootDiscoverUnmutated = true;
            $rootDiscoverDetail = 'unshare-skipped';
            $canUnshare = trim((string) shell_exec('unshare --user --map-root-user true >/dev/null 2>&1 && echo yes')) === 'yes';
            if ($canUnshare) {
               $rootCmd = 'unshare --user --map-root-user '
                  . escapeshellarg(PHP_BINARY)
                  . ' -d opcache.jit=0 -r ' . escapeshellarg('require $_SERVER["argv"][1];')
                  . ' ' . escapeshellarg($child)
                  . ' ' . escapeshellarg("{$base}/disc")
                  . ' ' . escapeshellarg($root)
                  . ' ' . escapeshellarg('DiscApp')
                  . ' ' . escapeshellarg('discover')
                  . ' 2>&1';
               $rootDiscOut = trim((string) shell_exec($rootCmd));
               clearstatcache(true, "{$base}/disc/projects/DiscApp/pids");
               $afterRootStat = @lstat("{$base}/disc/projects/DiscApp/pids");
               $afterRootMode = is_array($afterRootStat) ? ((int) $afterRootStat['mode'] & 07777) : -1;
               $rootDiscoverUnmutated = str_contains($rootDiscOut, 'group/world-writable (0775)')
                  && $afterRootMode === 0775;
               $rootDiscoverDetail = "out={$rootDiscOut}, mode=" . decoct($afterRootMode);
            }

            yield assert(
               assertion: str_contains($discResult, 'group/world-writable (0775)')
                  && $discMode === 0775
                  && $rootDiscoverUnmutated === true,
               description: "State in discover:true mode never mutates pids/ mode or ownership (result={$discResult}, mode=" . decoct($discMode) . ", root={$rootDiscoverDetail})"
            );

            // @ 5g2. discover:false under UID 0 DOES reclaim 0775 pids/ back to 0755 without changing getcwd()
            if ($canUnshare || posix_geteuid() === 0) {
               mkdir("{$base}/reclaim/projects/ReclaimApp/pids", 0755, true);
               chmod("{$base}/reclaim/projects/ReclaimApp", 0755);
               chmod("{$base}/reclaim/projects/ReclaimApp/pids", 0775);
               $reclaimPrefix = posix_geteuid() === 0 ? '' : 'unshare --user --map-root-user ';
               $reclaimCmd = $reclaimPrefix
                  . escapeshellarg(PHP_BINARY)
                  . ' -d opcache.jit=0 -r ' . escapeshellarg('require $_SERVER["argv"][1];')
                  . ' ' . escapeshellarg($child)
                  . ' ' . escapeshellarg("{$base}/reclaim")
                  . ' ' . escapeshellarg($root)
                  . ' ' . escapeshellarg('ReclaimApp')
                  . ' ' . escapeshellarg('reclaim')
                  . ' 2>&1';
               $reclaimOut = trim((string) shell_exec($reclaimCmd));
               clearstatcache(true, "{$base}/reclaim/projects/ReclaimApp/pids");
               $reclaimStat = @lstat("{$base}/reclaim/projects/ReclaimApp/pids");
               $reclaimMode = is_array($reclaimStat) ? ((int) $reclaimStat['mode'] & 07777) : -1;

               yield assert(
                  assertion: $reclaimOut === 'OK' && $reclaimMode === 0755,
                  description: "discover:false under UID 0 reclaims 0775 pids/ back to 0755 without changing getcwd() (out={$reclaimOut}, mode=" . decoct($reclaimMode) . ')'
               );
            }

            // @ 5h. Discovery-mode States::resolve() refuses lock()/save()/clean()/sweep() after pids/ or project ancestor is swapped to a symlink
            mkdir("{$base}/swap/storage", 0755, true);
            $swapOut = $probe("{$base}/swap/storage", 'SwapApp', 'swap-link');
            $swapData = json_decode($swapOut, true);
            yield assert(
               assertion: is_array($swapData)
                  && ($swapData['lockRefused'] ?? false) === true
                  && ($swapData['saveRefused'] ?? false) === true
                  && ($swapData['victimLockAbsent'] ?? false) === true
                  && ($swapData['victimIntactA'] ?? false) === true
                  && ($swapData['acquired'] ?? false) === true
                  && ($swapData['hardlinked'] ?? false) === true
                  && ($swapData['cleanRefused'] ?? false) === true
                  && ($swapData['victimIntactB'] ?? false) === true
                  && ($swapData['sweepSymDirectZero'] ?? false) === true
                  && ($swapData['sweepSymResolvedZero'] ?? false) === true
                  && ($swapData['victimSiblingIntact'] ?? false) === true,
               description: "State refuses lock()/save()/clean()/sweep() when pids/ or project ancestor is swapped to a symlink without touching victim files ({$swapOut})"
            );

            // @ 5i. Foreign-owned project/ancestors refuse discovery-mode mutation and mounted owner validation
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
                  usleep(10000);
               }
               while (microtime(true) < $deadline);
               proc_terminate($Process, 9);
               proc_close($Process);
               return false;
            };

            $nsPrefix = null;
            $chownProbe = "{$base}/chown-probe";
            mkdir($chownProbe, 0755);
            if (posix_geteuid() === 0 && $probeNs(['sh', '-c', 'chown 1 "$0" && chown 0 "$0"', $chownProbe])) {
               $nsPrefix = [];
            }
            elseif (
               posix_geteuid() !== 0
               && $canUnshare
               && $probeNs(['unshare', '--user', '--map-root-user', '--map-auto', 'sh', '-c', 'chown 1 "$0" && chown 0 "$0"', $chownProbe])
            ) {
               $nsPrefix = ['unshare', '--user', '--map-root-user', '--map-auto'];
            }
            @rmdir($chownProbe);

            if ($nsPrefix !== null) {
               $foreignStorage = "{$base}/foreign";
               $foreignProject = "{$foreignStorage}/projects/ForeignApp";
               mkdir("{$foreignProject}/pids", 0755, true);
               chmod($foreignStorage, 0755);
               chmod("{$foreignStorage}/projects", 0755);
               chmod($foreignProject, 0755);
               chmod("{$foreignProject}/pids", 0755);
               file_put_contents("{$foreignProject}/pids/ForeignApp.1.json", '{"master":99999,"workers":[],"started":1,"type":"CLI"}');
               touch("{$foreignProject}/pids/ForeignApp.1.lock");
               chmod("{$foreignProject}/pids/ForeignApp.1.lock", 0600);

               $runChowned = static function (string $target, string $slug, string $mode) use ($nsPrefix, $child, $foreignStorage, $root): string {
                  $Process = proc_open(
                     [
                        ...$nsPrefix,
                        'sh', '-c',
                        'chown -R 1 "$0" || exit 99; "$@"; status=$?; chown -R 0 "$0"; exit $status',
                        $target,
                        PHP_BINARY, '-d', 'opcache.jit=0', '-r', 'require $_SERVER["argv"][1];',
                        $child, $foreignStorage, $root, $slug, $mode,
                     ],
                     [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $pipes
                  );
                  if (is_resource($Process) === false) {
                     return '';
                  }
                  $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
                  fclose($pipes[1]);
                  fclose($pipes[2]);
                  proc_close($Process);
                  return trim($out);
               };

               $foreignDiscOut = $runChowned($foreignProject, 'ForeignApp', 'foreign-discover');
               $foreignDisc = json_decode($foreignDiscOut, true);
               $foreignProjectsOut = $runChowned("{$foreignStorage}/projects", 'ForeignApp', 'state');

               // UID-0-owned pids/ with stale sibling under a UID-1-owned storage/projects ancestor:
               // discovery-mode sweep(0) must return 0 and preserve both sibling files
               $ancestorSweepStorage = "{$base}/foreign-ancestor-sweep";
               $ancestorSweepPids = "{$ancestorSweepStorage}/projects/SweepApp/pids";
               mkdir($ancestorSweepPids, 0755, true);
               chmod($ancestorSweepStorage, 0755);
               chmod("{$ancestorSweepStorage}/projects", 0755);
               chmod("{$ancestorSweepStorage}/projects/SweepApp", 0755);
               chmod($ancestorSweepPids, 0755);
               file_put_contents("{$ancestorSweepPids}/SweepApp.1.json", '{"master":99999,"workers":[],"started":1,"type":"CLI"}');
               touch("{$ancestorSweepPids}/SweepApp.1.lock");
               chmod("{$ancestorSweepPids}/SweepApp.1.lock", 0600);
               file_put_contents("{$ancestorSweepPids}/SweepApp.2.json", '{"master":88888,"workers":[],"started":1,"type":"CLI"}');
               touch("{$ancestorSweepPids}/SweepApp.2.lock");
               chmod("{$ancestorSweepPids}/SweepApp.2.lock", 0600);
               touch("{$ancestorSweepPids}/SweepApp.2.lock", time() - 600);
               touch("{$ancestorSweepPids}/SweepApp.2.json", time() - 600);

               $ancestorSweepOut = '';
               $Process = proc_open(
                  [
                     ...$nsPrefix,
                     'sh', '-c',
                     'chown 1 "$0" || exit 99; "$@"; status=$?; chown 0 "$0"; exit $status',
                     "{$ancestorSweepStorage}/projects",
                     PHP_BINARY, '-d', 'opcache.jit=0', '-r', 'require $_SERVER["argv"][1];',
                     $child, $ancestorSweepStorage, $root, 'SweepApp', 'foreign-ancestor-sweep',
                  ],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                  $ancestorPipes
               );
               if (is_resource($Process)) {
                  $ancestorSweepOut = trim((string) stream_get_contents($ancestorPipes[1]) . (string) stream_get_contents($ancestorPipes[2]));
                  fclose($ancestorPipes[1]);
                  fclose($ancestorPipes[2]);
                  proc_close($Process);
               }
               $ancestorSweep = json_decode($ancestorSweepOut, true);

               yield assert(
                  assertion: is_array($foreignDisc)
                     && ($foreignDisc['resolved'] ?? false) === true
                     && ($foreignDisc['readOk'] ?? false) === true
                     && ($foreignDisc['lockRefused'] ?? false) === true
                     && ($foreignDisc['saveRefused'] ?? false) === true
                     && ($foreignDisc['ownRefused'] ?? false) === true
                     && ($foreignDisc['sweepZero'] ?? false) === true
                     && str_contains($foreignProjectsOut, "owner 1 is not root: {$foreignStorage}/projects")
                     && is_array($ancestorSweep)
                     && ($ancestorSweep['resolved'] ?? false) === true
                     && ($ancestorSweep['swept'] ?? -1) === 0
                     && ($ancestorSweep['siblingLockIntact'] ?? false) === true
                     && ($ancestorSweep['siblingJsonIntact'] ?? false) === true,
                  description: "discovery-mode State reads foreign-owned project without mutating it, refuses sweep() under a foreign-owned storage/projects/ ancestor, and mounted State rejects foreign-owned storage/projects/ (disc={$foreignDiscOut}, projects={$foreignProjectsOut}, ancestorSweep={$ancestorSweepOut})"
               );
            }
         }
         finally {
            $purge($base);
         }
      }
      finally {
         Context::reset();
         $StateA?->clean();
         $StateB?->clean();
         $Legacy?->clean();
         $purge("{$storage}/projects/{$slugA}");
         $purge("{$storage}/projects/{$slugB}");
         @unlink("{$storage}/pids/{$legacyId}.8103.json");
         @unlink("{$storage}/pids/{$legacyId}.8103.command");
         @unlink("{$storage}/pids/{$legacyId}.8103.lock");
      }
   }
);
