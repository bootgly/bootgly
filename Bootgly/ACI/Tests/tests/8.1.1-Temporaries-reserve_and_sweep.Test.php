<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'It should reserve owned test temporaries and sweep only orphaned or aged entries',
   test: new Assertions(Case: function (): Generator {
      // @ reserve() — owned, self-describing, fresh (the one real-root touch)
      $reserved = Temporaries::reserve('sweep-probe');
      // ! The owned root is per effective user
      $own = Temporaries::ROOT . '-' . posix_geteuid();

      yield new Assertion(
         description: 'reserve() creates a directory under the owned root, tagged with the caller PID',
      )
         ->expect(
            is_dir($reserved)
            && str_contains($reserved, "/{$own}/")
            && str_starts_with(basename($reserved), getmypid() . '-sweep-probe-')
         )
         ->to->be(true)
         ->assert();

      // @ The root is never group/world-writable: made 0755 under umask 0002; found
      //   group-writable, it is left as it is (it may have been moved in) and the
      //   process reserves beside it — in a process of its own with a fresh temp directory
      $system = "{$reserved}/system";
      mkdir($system, 0o700);
      $script = 'umask(0002); spl_autoload_register(static function (string $class): void { $file = $GLOBALS["argv"][1]'
         . ' . str_replace("\\\\", "/", $class) . ".php"; if (is_file($file)) { require $file; } });'
         . ' Bootgly\\ACI\\Tests\\Temporaries::reserve("made"); $root = sys_get_temp_dir() . "/" . Bootgly\\ACI\\Tests\\Temporaries::ROOT . "-" . posix_geteuid();'
         . ' $made = fileperms($root) & 0777; chmod($root, 0775); clearstatcache();'
         . ' $found = dirname(Bootgly\\ACI\\Tests\\Temporaries::reserve("found")); clearstatcache();'
         . ' echo decoct($made), " ", decoct(fileperms($root) & 0777), " ", decoct(fileperms($found) & 0777), " ", $found === $root ? "root" : "beside";';
      $modes = trim((string) shell_exec(
         escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg("sys_temp_dir={$system}") . ' -r ' . escapeshellarg($script)
         . ' ' . escapeshellarg(BOOTGLY_ROOT_DIR) . ' 2>&1'
      ));
      foreach ((array) glob("{$system}/{$own}*") as $made) {
         foreach ((array) glob("{$made}/*") as $entry) {
            @rmdir((string) $entry);
         }
         @rmdir((string) $made);
      }
      @rmdir($system);

      yield new Assertion(
         description: "reserve() makes its root 0755 under umask 0002, and goes beside one found group-writable — leaving it so ({$modes})",
      )
         ->expect($modes)
         ->to->be('755 775 755 beside')
         ->assert();

      // @ A root that is not a plain directory of this user — a link, a file,
      //   another account's directory — is refused by reserve() and never
      //   walked by sweep(), and sweep() reaps only this user's own entries;
      //   each in a process of its own with a fresh temp dir
      $probe = "{$reserved}/planted.php";
      file_put_contents($probe, <<<'PHP'
      <?php
      [, $root, $mode] = $argv;
      spl_autoload_register(static function (string $class) use ($root): void {
         $file = $root . str_replace('\\', '/', $class) . '.php';
         if (is_file($file)) { require $file; }
      });
      $temp = sys_get_temp_dir();
      try {
         // ! The canonical owned root of this user (ext-posix, or the script's owner)
         $owned = "{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT . '-'
            . (function_exists('posix_geteuid') ? posix_geteuid() : getmyuid());
         $elsewhere = "{$temp}/elsewhere";
         mkdir("{$elsewhere}/999999999-orphan-dead", 0o700, true);
         $orphan = "{$elsewhere}/999999999-orphan-dead";
         $watched = $elsewhere;
         if ($mode === 'link') {
            symlink($elsewhere, $owned);
            // ! A link shaped like a root a process made beside its own: never walked either
            symlink($elsewhere, "{$owned}-999999999-" . str_repeat('ab', 8));
         }
         else if ($mode === 'file') {
            touch($owned);
            chmod($owned, 0o666);
            $watched = $owned;
         }
         else if ($mode === 'reap') {
            // ! Aged legacy entries of ours: one holding a read-only directory and a link out to
            //   a directory with a file, one others can write (it may have been moved here), one
            //   holding many entries; and many fresh legacy names at the top level
            $aged = time() - Bootgly\ACI\Tests\Temporaries::LEGACY_TTL - 60;
            $orphan = "{$elsewhere}/precious";
            touch($orphan);
            // ! The link's target in a mode purge() never sets, so a followed chmod shows
            chmod($elsewhere, 0o755);
            mkdir("{$temp}/bootgly-test-gone/inner", 0o700, true);
            touch("{$temp}/bootgly-test-gone/inner/data");
            chmod("{$temp}/bootgly-test-gone/inner", 0o555);
            symlink($elsewhere, "{$temp}/bootgly-test-gone/link");
            touch("{$temp}/bootgly-test-gone", $aged);
            mkdir("{$temp}/bootgly-test-loose", 0o700);
            touch("{$temp}/bootgly-test-loose/data");
            chmod("{$temp}/bootgly-test-loose", 0o777);
            touch("{$temp}/bootgly-test-loose", $aged);
            mkdir("{$temp}/bootgly-test-world", 0o700);
            chmod("{$temp}/bootgly-test-world", 0o757);
            touch("{$temp}/bootgly-test-world", $aged);
            // ! Many names at every level a sweep streams: the temp dir, an entry, the owned
            //   root (entries of a dead PID); and in the owned root a live PID's entry past
            //   OWNED_TTL beside the live, fresh reservation made below
            mkdir("{$temp}/bootgly-test-big", 0o700);
            mkdir($owned, 0o755);
            $pad = str_repeat('x', 200);
            for ($i = 0; $i < 20_000; $i++) {
               touch("{$temp}/bootgly-test-{$pad}{$i}");
               touch("{$temp}/bootgly-test-big/{$pad}{$i}");
               touch("{$owned}/999999999-{$pad}{$i}");
            }
            touch("{$temp}/bootgly-test-big", $aged);
            // ! Roots a dead process made beside the canonical one: an empty one, and one
            //   still holding its entry; and, never reaped: one others can write (it may
            //   have been moved there), and a copy of the root under a name no process makes
            mkdir("{$owned}-999999999-deadbeefdeadbeef", 0o755);
            mkdir("{$owned}-999999999-cafecafecafecafe/999999999-left-0", 0o755, true);
            mkdir("{$owned}-999999999-0123456789abcdef/999999999-moved", 0o700, true);
            chmod("{$owned}-999999999-0123456789abcdef", 0o775);
            mkdir("{$owned}-keep/999999999-copy", 0o700, true);
            // ! The root every user shared before roots were per user, holding a dead entry
            mkdir("{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT . '/999999999-old-0', 0o755, true);
            mkdir("{$owned}/" . getmypid() . '-aged-0', 0o700);
            touch("{$owned}/" . getmypid() . '-aged-0', time() - Bootgly\ACI\Tests\Temporaries::OWNED_TTL - 60);
         }
         else if ($mode === 'starve') {
            // ! More names than one sweep examines, ahead of the owned roots in the temp dir:
            //   the dead entries of this user's root and of the old shared root are still reaped
            for ($i = 0; $i <= Bootgly\ACI\Tests\Temporaries::BUDGET; $i++) {
               touch("{$temp}/z{$i}");
            }
            mkdir("{$owned}/999999999-starved", 0o700, true);
            mkdir("{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT . '/999999999-starved', 0o700, true);
            chmod($owned, 0o755);
            chmod("{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT, 0o755);
         }
         else if ($mode === 'mine') {
            // ! In a root of ours: another uid's entry of a dead PID (a privileged writer put it
            //   there) and one of ours. Aged legacy directories of ours others may write: in
            //   this user's own group (an ACL or a shared primary group shows as such), in
            //   another group, and world-writable
            mkdir($owned, 0o755);
            $orphan = "{$owned}/999999999-theirs";
            touch($orphan);
            chown($orphan, 1234);
            mkdir("{$owned}/999999999-ours", 0o700);
            $aged = time() - Bootgly\ACI\Tests\Temporaries::LEGACY_TTL - 60;
            foreach (['private' => 0o775, 'shared' => 0o775, 'world' => 0o757] as $name => $bits) {
               mkdir("{$temp}/bootgly-qsec-{$name}/ready", 0o700, true);
               touch("{$temp}/bootgly-qsec-{$name}/ready/1.job");
               chmod("{$temp}/bootgly-qsec-{$name}", $bits);
               touch("{$temp}/bootgly-qsec-{$name}", $aged);
            }
            chgrp("{$temp}/bootgly-qsec-shared", 1234);
         }
         else if ($mode === 'blind') {
            // ! An owner that cannot be told: no ext-posix, and no file it can create
            //   — the root and the aged entry are ours, so a sweep that trusted an owner
            //   it cannot tell would reserve in that root and empty the entry
            mkdir($owned, 0o755);
            $orphan = "{$temp}/bootgly-test-blind/inner";
            mkdir($orphan, 0o700, true);
            touch("{$temp}/bootgly-test-blind", time() - Bootgly\ACI\Tests\Temporaries::LEGACY_TTL - 60);
            chmod($temp, 0o500);
         }
         else {
            mkdir($owned, 0o755);
            $orphan = "{$owned}/999999999-orphan-dead";
            mkdir($orphan, 0o700);
            chown($orphan, 1234);
            chown($owned, 1234);
            // ! Aged legacy entries: another account's directory and file, and one of ours
            //   holding a directory everyone can write with another account's directories in
            //   it — one holding a file, one empty
            $aged = time() - Bootgly\ACI\Tests\Temporaries::LEGACY_TTL - 60;
            mkdir("{$temp}/bootgly-test-foreign/data", 0o755, true);
            chown("{$temp}/bootgly-test-foreign/data", 1234);
            chown("{$temp}/bootgly-test-foreign", 1234);
            touch("{$temp}/bootgly-test-foreign", $aged);
            touch("{$temp}/bootgly-test-theirs.db", $aged);
            chown("{$temp}/bootgly-test-theirs.db", 1234);
            mkdir("{$temp}/bootgly-test-own/open/theirs", 0o700, true);
            touch("{$temp}/bootgly-test-own/open/theirs/keep");
            mkdir("{$temp}/bootgly-test-own/open/empty", 0o700);
            chmod("{$temp}/bootgly-test-own/open", 0o777);
            chown("{$temp}/bootgly-test-own/open/theirs/keep", 1234);
            chown("{$temp}/bootgly-test-own/open/theirs", 1234);
            chown("{$temp}/bootgly-test-own/open/empty", 1234);
            touch("{$temp}/bootgly-test-own", $aged);
            mkdir("{$temp}/bootgly-test-gone/inner", 0o700, true);
            touch("{$temp}/bootgly-test-gone", $aged);
            // ! The root every user shared before, now another account's: never walked
            mkdir("{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT . '/999999999-kept', 0o700, true);
            chown("{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT, 1234);
         }
         $before = fileperms($watched) & 0o777;
         try {
            $reservation = Bootgly\ACI\Tests\Temporaries::reserve('planted');
            $refused = false;
            // ! A root that is not ours: this process reserves beside it, under a name no
            //   other account can guess, and keeps reserving there
            $spare = str_starts_with($reservation, "{$owned}-" . getmypid() . '-');
            if ($spare) {
               $spare = dirname(Bootgly\ACI\Tests\Temporaries::reserve('again')) === dirname($reservation);
            }
         }
         catch (RuntimeException) {
            $refused = true;
         }
         $removed = Bootgly\ACI\Tests\Temporaries::sweep($temp);
         if ($mode === 'blind') {
            chmod($temp, 0o700);
         }
         clearstatcache();
         $survived = file_exists($orphan);
         $modes = (fileperms($watched) & 0o777) === $before;
         if (in_array($mode, ['link', 'file', 'owner'], true)) {
            $survived = $survived && $refused === false && $spare;
         }
         else if ($refused === false) {
            $survived = $survived && dirname($reservation) === $owned;
         }
         if ($mode === 'reap') {
            $survived = $survived && is_dir("{$temp}/bootgly-test-loose") && is_dir("{$temp}/bootgly-test-world")
               && file_exists("{$temp}/bootgly-test-gone") === false && file_exists("{$temp}/bootgly-test-big") === false
               && is_dir($reservation)
               && file_exists("{$owned}-999999999-deadbeefdeadbeef") === false
               && file_exists("{$owned}-999999999-cafecafecafecafe") === false
               && is_dir("{$owned}-999999999-0123456789abcdef/999999999-moved") && is_dir("{$owned}-keep/999999999-copy")
               && file_exists("{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT . '/999999999-old-0') === false;
         }
         else if ($mode === 'starve') {
            $survived = $survived && file_exists("{$owned}/999999999-starved") === false
               && file_exists("{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT . '/999999999-starved') === false;
         }
         else if ($mode === 'mine') {
            $survived = $survived && file_exists("{$owned}/999999999-ours") === false
               && is_file("{$temp}/bootgly-qsec-private/ready/1.job")
               && is_file("{$temp}/bootgly-qsec-shared/ready/1.job") && is_file("{$temp}/bootgly-qsec-world/ready/1.job");
         }
         else if ($mode === 'owner') {
            $survived = $survived && is_dir("{$temp}/bootgly-test-foreign/data") && is_file("{$temp}/bootgly-test-theirs.db")
               && is_file("{$temp}/bootgly-test-own/open/theirs/keep") && file_exists("{$temp}/bootgly-test-own/open/empty") === false
               && is_dir("{$temp}/bootgly-test-gone") === false
               && is_dir("{$temp}/" . Bootgly\ACI\Tests\Temporaries::ROOT . '/999999999-kept');
            $modes = $modes && (fileperms("{$temp}/bootgly-test-own/open") & 0o777) === 0o700;
         }
         echo json_encode([$refused, $removed, $survived, $modes]);
      }
      finally {
         // ! The caller removes the temp dir (through the same namespace): only reopen it here
         @chmod($temp, 0o700);
      }
      PHP);
      $plant = static function (string $mode, string $prefix = '', string $flags = '') use ($probe, $reserved): string {
         $temp = "{$reserved}/{$mode}";
         mkdir($temp, 0o700);
         $output = trim((string) shell_exec(
            "{$prefix}" . escapeshellarg(PHP_BINARY) . " {$flags} -d " . escapeshellarg("sys_temp_dir={$temp}")
            . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg(BOOTGLY_ROOT_DIR) . ' ' . escapeshellarg($mode) . ' 2>&1'
         ));
         // ! Through the same namespace: what it handed to a subordinate uid is removable there only
         shell_exec("{$prefix}rm -rf " . escapeshellarg($temp) . ' 2>&1');

         return $output;
      };

      foreach (['link', 'file'] as $mode) {
         $planted = $plant($mode);

         yield new Assertion(
            description: "a {$mode} planted as the root is never used nor swept, and keeps (or keeps its target's) mode — reserve() takes a root of its own beside it ({$planted})",
         )
            ->expect($planted)
            ->to->be('[false,0,true,true]')
            ->assert();
      }

      // @ This user's own legacy entries: reaped as streams under a small memory limit — a
      //   read-only directory too, a link inside removed as itself (its target and the
      //   target's mode untouched) — but not one others can write
      $planted = $plant('reap', '', '-d memory_limit=4M');

      yield new Assertion(
         description: "this user's aged entries are reaped in 4M — legacy and owned (a live PID's past OWNED_TTL, not its fresh one; in its root, a dead process's spare roots, the old shared root) — links inside them never followed, and ones others can write, or a copy of the root, left alone ({$planted})",
      )
         ->expect($planted)
         ->to->be('[false,20005,true,true]')
         ->assert();

      // @ More names in the temp dir than one sweep examines, ahead of the owned roots
      $planted = $plant('starve');

      yield new Assertion(
         description: "the owned roots are reaped by name, before a temp dir full of names spends the budget ({$planted})",
      )
         ->expect($planted)
         ->to->be('[false,2,true,true]')
         ->assert();

      // ? Another account's directories need a second uid: a user namespace
      //   mapping subordinate uids (unshare --map-auto) whose root may chown —
      //   a host can grant the namespace and deny its capabilities (Ubuntu's
      //   AppArmor `unprivileged_userns` profile). A plain namespace is tried
      //   first: where none can be made (a container's seccomp), `--map-auto`
      //   leaves its mapping helper blocked for good. The answer goes to a
      //   file, bounded: a helper left behind must not hold a pipe this run reads
      $answer = "{$reserved}/userns";
      $plain = trim((string) shell_exec('timeout -k 5 20 unshare -r id -u < /dev/null 2>/dev/null'));
      if ($plain === '0') {
         shell_exec(
            'timeout -k 5 20 unshare --map-auto -r sh -c ' . escapeshellarg('touch "$0" && chown 1234:1234 "$0" && echo 0 > "$0"')
            . ' ' . escapeshellarg($answer) . ' < /dev/null > /dev/null 2>&1'
         );
      }
      $userns = trim((string) @file_get_contents($answer));
      @unlink($answer);
      if ($userns !== '0') {
         yield new Assertion(description: 'no user namespace that maps and may chown subordinate uids: the owner legs are not measured')->skip();
      }
      else {
         $planted = $plant('owner', 'unshare --map-auto -r ');

         yield new Assertion(
            description: "another account's root (reserve() goes beside it), legacy file or directory is never touched, its empty directory inside ours is removed, a writable directory of ours ends 0700, and ours are reaped ({$planted})",
         )
            ->expect($planted)
            ->to->be('[false,1,true,true]')
            ->assert();

         // ? The same without ext-posix (a shared extension `-n` leaves out): the owner is told
         //   by a file the process creates
         $posix = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('echo (int) function_exists("posix_geteuid");')));
         if ($posix !== '0') {
            yield new Assertion(description: 'ext-posix is built into this PHP: the owner legs without it are not measured')->skip();
         }
         else {
            $planted = $plant('owner', 'unshare --map-auto -r ', '-n');

            yield new Assertion(
               description: "without ext-posix, another account's directories are still never used nor walked (the reservations reaped — TTMP-3) ({$planted})",
            )
               ->expect($planted)
               ->to->be('[false,3,true,true]')
               ->assert();
         }

         // @ In a root of ours, another uid's entry is left; an aged legacy directory of ours
         //   that others may write is left — in this user's own group too (TTMP-5 stays open)
         foreach (['', '-n'] as $flags) {
            if ($flags === '-n' && $posix !== '0') {
               yield new Assertion(description: 'ext-posix is built into this PHP: the group legs without it are not measured')->skip();

               continue;
            }
            $planted = $plant('mine', 'unshare --map-auto -r ', $flags);

            yield new Assertion(
               description: "a foreign entry in our root is left, and so is a legacy directory others may write" . ($flags === '' ? '' : ' (no ext-posix: the live reservation reaped — TTMP-3)') . " ({$planted})",
            )
               ->expect($planted)
               ->to->be($flags === '' ? '[false,1,true,true]' : '[false,2,true,true]')
               ->assert();
         }
      }

      // ? An owner that cannot be told — no ext-posix (a shared extension `-n` leaves out)
      //   and nowhere to create a file — reaps nothing and refuses the root
      $posix = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('echo (int) function_exists("posix_geteuid");')));
      if ($posix !== '0') {
         yield new Assertion(description: 'ext-posix is built into this PHP: an owner that cannot be told is not measured')->skip();
      }
      else {
         $planted = $plant('blind', '', '-n -d ' . escapeshellarg("open_basedir={$reserved}:" . BOOTGLY_ROOT_DIR));

         yield new Assertion(
            description: "with no owner to tell, sweep() empties nothing of ours and reserve() refuses our own root ({$planted})",
         )
            ->expect($planted)
            ->to->be('[true,0,true,true]')
            ->assert();
      }
      @unlink($probe);

      $invalid = false;
      try {
         Temporaries::reserve('../escape');
      }
      catch (InvalidArgumentException) {
         $invalid = true;
      }

      yield new Assertion(
         description: 'reserve() rejects names that could escape the owned root',
      )
         ->expect($invalid)
         ->to->be(true)
         ->assert();

      // ! Synthetic temp base — the reaper under test never touches the
      //   machine's real scratch space
      $base = $reserved;
      $root = "{$base}/{$own}";
      mkdir($root, 0o700);

      // ! One dead-owner entry (an implausibly-alive PID) with content...
      $orphan = "{$root}/999999999-orphan-deadbeef";
      mkdir($orphan, 0o700);
      file_put_contents("{$orphan}/residue.txt", 'x');
      // ! ...one live-owner entry (this process)...
      $live = "{$root}/" . getmypid() . '-live-cafe';
      mkdir($live, 0o700);
      // ! ...one aged legacy entry and one fresh legacy entry
      $agedLegacy = "{$base}/bootgly-cache-test-aged";
      mkdir($agedLegacy, 0o700);
      file_put_contents("{$agedLegacy}/residue.txt", 'x');
      touch($agedLegacy, time() - Temporaries::LEGACY_TTL - 3_600);
      $freshLegacy = "{$base}/bootgly-cache-test-fresh";
      mkdir($freshLegacy, 0o700);

      $removed = Temporaries::sweep($base);

      yield new Assertion(
         description: 'sweep() reaps the dead-owner entry and the aged legacy entry',
      )
         ->expect($removed === 2 && is_dir($orphan) === false && is_dir($agedLegacy) === false)
         ->to->be(true)
         ->assert();

      yield new Assertion(
         description: 'sweep() keeps the live-owner entry and the fresh legacy entry',
      )
         ->expect(is_dir($live) && is_dir($freshLegacy))
         ->to->be(true)
         ->assert();

      // @ Curated legacy list can never match live production surfaces
      //   (bootgly-queues / bootgly-storage are exact names — every listed
      //   prefix must be hyphen-terminated so `bootgly-storage-` never
      //   matches `bootgly-storage`; tls/reload prefixes must never appear)
      $curated = true;
      foreach (Temporaries::LEGACY as $prefix) {
         if (str_ends_with($prefix, '-') === false) {
            $curated = false;
         }
         if ($prefix === 'bootgly-tls-' || $prefix === 'bootgly-reload-') {
            $curated = false;
         }
         if ($prefix === 'bootgly-queues-' || $prefix === 'bootgly-queue') {
            $curated = false;
         }
      }

      yield new Assertion(
         description: 'every legacy prefix is hyphen-terminated and excludes production surfaces',
      )
         ->expect($curated)
         ->to->be(true)
         ->assert();

      // @ Cleanup — the reserved base still holds the survivors; a second
      //   process would reap it later, but leave nothing behind ourselves
      rmdir($live);
      rmdir($freshLegacy);
      rmdir($root);
      rmdir($base);

      yield new Assertion(
         description: 'the reservation is fully releasable by its owner',
      )
         ->expect(is_dir($base) === false)
         ->to->be(true)
         ->assert();
   })
);
