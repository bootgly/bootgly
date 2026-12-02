<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * DEC-11: a root launch with a runtime `user` hands the multipart upload
 * directory (`BOOTGLY_UPLOADS_DIR`, `storage/temp/files/downloaded`) to the
 * runtime identity before the fork, or refuses to start — the demoted workers
 * once created it themselves on the first upload, under a root-owned
 * `storage/`, and every file part failed with `UPLOAD_ERR_CANT_WRITE`.
 *
 *   P0) `HTTP_Server_CLI::DIRECTORIES` declares it, owner-only, at the very
 *       path the decoder writes (no root needed);
 *   U1) fresh: the absent `temp/` and `temp/files/` are made root's 0755, the
 *       upload directory the runtime identity's 0700 — and a process demoted
 *       to that identity creates an upload file there exactly as the decoder
 *       does (`x+b`);
 *   U2) under umask 077 the ancestors it makes are still traversable;
 *   U3) a root-owned upload directory under traversable ancestors: refused by
 *       the directory's own decision, naming the chown, and left root's;
 *   U4) a root ancestor the runtime identity cannot enter (0700, what root
 *       workers leave): refused, naming the chmod, nothing made below it;
 *   U5) a link at `temp/`: refused, nothing made through it;
 *   U6) `temp/` already the runtime identity's: accepted, root makes nothing
 *       below it, says no false ancestor warning, and the demoted process
 *       creates the rest and writes there;
 *   U7) below a runtime-owned `temp/`, a root-owned `temp/files/`: refused;
 *   U8) a group-writable root `temp/`: said in a warning — the server still
 *       starts — and nothing made below it;
 *   U9) a `temp/` of another user's (a host account's bind mount): said in a
 *       warning naming the chown, nothing made below it;
 *   U10) below a runtime-owned `temp/files/`, a link the runtime identity
 *        planted at `downloaded` (the H2 swap): accepted — its own business —
 *        and neither followed nor touched;
 *   U11) what a run with root workers leaves (`temp/`, `temp/files/` and the
 *        directory, all root 0700): one refusal whose remedy, run as printed,
 *        lets the next launch start;
 *   U12) a launcher whose working directory is gone: prepared, and back at `/`;
 *   U13) a root `temp/` of the runtime identity's group, 0750: entered;
 *   U14) another account's tree down to an open (0775) upload directory:
 *        said once, in a warning naming the chown — never refused for a
 *        directory the runtime identity does not own;
 *   U15) a group-writable root `temp/` over a world-writable root directory:
 *        said in a warning naming `chmod go-w`, never a `chown -R`;
 *   U16) a shared (1777) root `temp/` whose upload directory was given to the
 *        runtime identity by hand: nothing said, nothing refused, written;
 *   U17) below a runtime-owned `temp/`, a root-owned file at `temp/files`:
 *        refused;
 *   U18) below a runtime-owned `temp/`, a link it planted at `temp/files`
 *        towards a root-only directory: nothing past the link looked at;
 *   U19) a root `temp/` of the runtime identity's group, 0705 (group bits
 *        deny, other bits allow): refused, as the kernel would deny it;
 *   U20) a root `temp/` of a supplementary group the runtime identity is a
 *        member of, 0750: entered (needs a mount namespace for its own
 *        `/etc/group`; said as skipped without one);
 *   U21) a shared root `temp/` over a root-only `temp/files/`, the upload
 *        directory given by hand: still said — the workers cannot reach it;
 *   U22) a shared root `temp/` over another account's `temp/files/`: both
 *        said, the one remedy not covering the other;
 *   U23) a shared root `temp/` over a file of the runtime identity's at
 *        `downloaded`: said, never taken for a directory given by hand;
 *   U24) another account's `temp/` over an open root `temp/files/`: both
 *        said — the `chown -R` named changes no mode;
 *   U25–U26) a shared root `temp/` over a `temp/files/` of the runtime
 *        identity's without its owner-execute bit, or over a link at
 *        `temp/files`: said, neither taken as reachable;
 *   S1) start() over a root-owned upload directory exits 1 before any fork
 *       and says "Server not started", naming it.
 *
 * The legs run as UID 0 — this case re-runs itself inside an unprivileged user
 * namespace (`unshare --user` + `newuidmap`), as the TCP node's
 * `1.19-root-launch-storage-signals` does, with the storage redirected to a
 * fixture (and, where a mount namespace is available, a group file of its
 * own). Without one the case is skipped and says so;
 * `BOOTGLY_REQUIRE_ROOT_LEGS=1` turns an unavailable sandbox into a failure.
 */
$root = posix_getuid() === 0;
$leg = $root && getenv('BOOTGLY_ROOT_LEG') === '1';
$capable = $root
   || (
      function_exists('proc_open')
      && trim((string) shell_exec('command -v unshare 2>/dev/null')) !== ''
      && trim((string) shell_exec('command -v newuidmap 2>/dev/null')) !== ''
      && (int) trim((string) shell_exec('grep -c "^$(id -un):" /etc/subuid 2>/dev/null')) > 0
      && trim((string) shell_exec('unshare --user --map-root-user true >/dev/null 2>&1 && echo yes')) === 'yes'
   );

return new Test(
   description: 'DEC-11: a root launch hands the upload directory to the runtime identity, through ancestors root made and entered by inode, or refuses to start',
   skip: $capable === false && getenv('BOOTGLY_REQUIRE_ROOT_LEGS') !== '1',
   test: function () use ($leg) {
      // @ P0) The declaration — at the decoder's own path
      $directories = new ReflectionClassConstant(HTTP_Server_CLI::class, 'DIRECTORIES')->getValue();
      yield assert(
         assertion: ($directories['temp/files/downloaded'] ?? null) === 0o700
            && BOOTGLY_STORAGE_DIR . 'temp/files/downloaded/' === BOOTGLY_UPLOADS_DIR,
         description: 'HTTP_Server_CLI::DIRECTORIES declares the upload directory owner-only, at BOOTGLY_UPLOADS_DIR ('
            . var_export($directories, true) . ')'
      );

      // ? The legs themselves — only with the storage redirected to a fixture
      if ($leg) {
         // ! The legs make and chown under the storage root: never anywhere but
         //   the fixture the outer run handed over. A runner that lost the
         //   prepend (a re-exec dropping `-d`) fails here, touching nothing
         $fixture = (string) getenv('BOOTGLY_ROOT_LEG_STORAGE');
         if ($fixture === '' || BOOTGLY_STORAGE_DIR !== "{$fixture}/") {
            yield assert(
               assertion: false,
               description: 'the root legs run only on the fixture storage (fixture=' . var_export($fixture, true)
                  . ', storage=' . BOOTGLY_STORAGE_DIR . ')'
            );

            return;
         }
         $entry = posix_getpwnam('daemon');
         $runtime = is_array($entry) ? (int) $entry['uid'] : 1;
         $group = is_array($entry) ? (int) $entry['gid'] : 1;
         $stranger = $runtime + 1;
         $temp = BOOTGLY_STORAGE_DIR . 'temp';
         $files = "{$temp}/files";
         $uploads = rtrim(BOOTGLY_UPLOADS_DIR, '/');
         $aside = BOOTGLY_STORAGE_DIR . 'root-leg';
         $trace = "{$aside}/probe.log";
         $marker = dirname(rtrim(BOOTGLY_STORAGE_DIR, '/')) . '/legs.json';
         $legs = [];

         $purge = static function (string $path) use (&$purge): void {
            if (is_dir($path) && is_link($path) === false) {
               foreach (array_diff((array) @scandir($path), ['.', '..']) as $child) {
                  $purge("{$path}/{$child}");
               }
               @rmdir($path);

               return;
            }
            @unlink($path);
         };
         $reset = static function () use ($purge, $temp, $aside, $trace, $runtime): void {
            $purge($temp);
            $purge(BOOTGLY_STORAGE_DIR . 'sessions');
            $purge(BOOTGLY_STORAGE_DIR . "cache-{$runtime}");
            $purge($aside);
            @mkdir(BOOTGLY_STORAGE_DIR . 'pids', 0o755, true);
            @mkdir($aside, 0o755, true);
            // ! The trace must stay writable after a probe demotes
            @file_put_contents($trace, '');
            @chmod($trace, 0o666);
         };
         $owner = static function (string $path): int {
            $inode = @lstat($path);

            return is_array($inode) ? (int) $inode['uid'] : -1;
         };
         $mode = static function (string $path): int {
            $inode = @lstat($path);

            return is_array($inode) ? (int) $inode['mode'] & 0o777 : -1;
         };
         $examine = static function (): null|string {
            $Server = new HTTP_Server_CLI(Modes::Test);
            $Server->configure(new Configs(host: '127.0.0.1', port: 65003, workers: 1, user: 'daemon'));

            return (fn (): null|string => $this->provision(static::DIRECTORIES))->call($Server);
         };
         // ! What the decoder does on a file part, as the runtime identity
         $upload = static function () use ($runtime, $group): int {
            $pid = pcntl_fork();
            if ($pid === 0) {
               if (
                  posix_setgid($group) === false
                  || posix_initgroups('daemon', $group) === false
                  || posix_setuid($runtime) === false
               ) {
                  exit(5);
               }
               if (is_dir(BOOTGLY_UPLOADS_DIR) === false && @mkdir(BOOTGLY_UPLOADS_DIR, 0o700, true) === false) {
                  exit(6);
               }
               $handle = @fopen(BOOTGLY_UPLOADS_DIR . bin2hex(random_bytes(16)), 'x+b');
               if ($handle === false) {
                  exit(7);
               }
               fwrite($handle, 'payload');
               fclose($handle);
               exit(0);
            }
            $status = 0;
            pcntl_waitpid($pid, $status);

            return $pid > 0 && pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
         };
         $relay = static fn (): string => ', said: ' . trim((string) @file_get_contents($trace));
         // ! Every record of a probe, straight to the trace
         $tap = static function () use ($trace): void {
            Logger::$Tap = new class ($trace) extends Handler {
               private string $trace;

               public function __construct (string $trace)
               {
                  parent::__construct();

                  $this->trace = $trace;
               }

               protected function write (string $formatted, Record $Record): bool
               {
                  return @file_put_contents($this->trace, "{$Record->message}\n", FILE_APPEND) !== false;
               }
            };
         };
         $warned = static function () use ($tap, $examine): null|string {
            $tap();
            try {
               return $examine();
            }
            finally {
               Logger::$Tap = null;
            }
         };

         try {
            // @ U1) Fresh: ancestors root's 0755, the directory the runtime identity's 0700
            $reset();
            $refusal = $examine();
            $wrote = $upload();
            $legs['U1'] = $refusal === null
               && $owner($temp) === 0 && $mode($temp) === 0o755
               && $owner($files) === 0 && $mode($files) === 0o755
               && $owner($uploads) === $runtime && $mode($uploads) === 0o700
               && $wrote === 0;

            yield assert(
               assertion: $legs['U1'],
               description: 'absent temp/ and temp/files/ are made root\'s 0755, the upload directory is handed to the runtime '
                  . 'identity 0700, and a demoted process writes an upload there (refusal=' . var_export($refusal, true)
                  . ', modes=' . decoct($mode($temp)) . '/' . decoct($mode($files)) . '/' . decoct($mode($uploads))
                  . ", owner={$owner($uploads)}, upload exit={$wrote})"
            );

            // @ U2) A restrictive umask: the ancestors made are still traversable
            $reset();
            $mask = umask(0o077);
            try {
               $refusal = $examine();
            }
            finally {
               umask($mask);
            }
            $wrote = $upload();
            $legs['U2'] = $refusal === null && $mode($temp) === 0o755 && $mode($files) === 0o755 && $wrote === 0;

            yield assert(
               assertion: $legs['U2'],
               description: 'under umask 077 the ancestors made are still 0755 and the demoted process writes an upload '
                  . '(refusal=' . var_export($refusal, true) . ', modes=' . decoct($mode($temp)) . '/' . decoct($mode($files))
                  . ", upload exit={$wrote})"
            );

            // @ U3) A root-owned upload directory: refused, left root's
            $reset();
            mkdir($uploads, 0o700, true);
            chmod($temp, 0o755);
            chmod($files, 0o755);
            $refusal = $examine();
            $legs['U3'] = $refusal !== null
               && str_starts_with($refusal, "storage/temp/files/downloaded is not daemon's and was left as found")
               && str_contains($refusal, "`chown -R daemon: {$uploads}`")
               && $owner($uploads) === 0;

            yield assert(
               assertion: $legs['U3'],
               description: 'a root-owned upload directory is never given away: the launch is refused naming the chown '
                  . '(refusal=' . var_export($refusal, true) . ')'
            );

            // @ U4) A root ancestor the runtime identity cannot enter
            $reset();
            mkdir($files, 0o700, true);
            chmod($temp, 0o755);
            $refusal = $examine();
            $legs['U4'] = $refusal !== null
               && str_contains($refusal, 'storage/temp/files (700) cannot be entered by daemon')
               && str_contains($refusal, "`chmod 755 {$files}`")
               && file_exists($uploads) === false;

            yield assert(
               assertion: $legs['U4'],
               description: 'a root 0700 temp/files/ is refused naming the chmod, and nothing is made below it '
                  . '(refusal=' . var_export($refusal, true) . ')'
            );

            // @ U5) A link at temp/: refused, nothing made through it
            $reset();
            mkdir("{$aside}/target", 0o755);
            symlink("{$aside}/target", $temp);
            $refusal = $examine();
            $legs['U5'] = $refusal !== null
               && str_contains($refusal, 'storage/temp is a link')
               && array_diff((array) scandir("{$aside}/target"), ['.', '..']) === []
               && is_link($temp);

            yield assert(
               assertion: $legs['U5'],
               description: 'a link at temp/ is refused and nothing is made through it (refusal=' . var_export($refusal, true) . ')'
            );
            unlink($temp);

            // @ U6) temp/ already the runtime identity's: root makes nothing below it
            $reset();
            mkdir($temp, 0o755);
            lchown($temp, $runtime);
            lchgrp($temp, $group);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $made = file_exists($files);
            $wrote = $upload();
            $legs['U6'] = $refusal === null
               && $made === false
               && str_contains($said, 'storage/temp/files/downloaded') === false
               && $wrote === 0
               && $owner($files) === $runtime && $owner($uploads) === $runtime;

            yield assert(
               assertion: $legs['U6'],
               description: 'below a runtime-owned temp/ root makes nothing and says no ancestor warning; the demoted process '
                  . 'makes the rest and writes an upload (refusal=' . var_export($refusal, true) . ', made by root='
                  . var_export($made, true) . ", upload exit={$wrote}" . $relay() . ')'
            );

            // @ U7) Below a runtime-owned temp/, a root-owned temp/files/: refused
            $reset();
            mkdir($files, 0o755, true);
            lchown($temp, $runtime);
            $refusal = $examine();
            $legs['U7'] = $refusal !== null
               && str_contains($refusal, "storage/temp/files is not daemon's")
               && file_exists($uploads) === false;

            yield assert(
               assertion: $legs['U7'],
               description: 'a root-owned temp/files/ below a runtime-owned temp/ is refused (refusal=' . var_export($refusal, true) . ')'
            );

            // @ U8) A group-writable root temp/: refused, nothing made below it
            $reset();
            mkdir($temp, 0o775);
            chmod($temp, 0o775);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $legs['U8'] = $refusal === null
               && str_contains($said, 'storage/temp (775) is neither root\'s and closed to others nor daemon\'s: root makes nothing below it')
               && file_exists($files) === false;

            yield assert(
               assertion: $legs['U8'],
               description: 'a group-writable root temp/ is said in a warning, the launch goes on and nothing is made below it '
                  . '(refusal=' . var_export($refusal, true) . $relay() . ')'
            );

            // @ U9) A temp/ of another user's: refused, nothing made below it
            $reset();
            mkdir($temp, 0o755);
            lchown($temp, $stranger);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $legs['U9'] = $refusal === null
               && str_contains($said, 'storage/temp (755) is neither root\'s and closed to others nor daemon\'s')
               && str_contains($said, "`chown -R daemon: {$temp}`")
               && file_exists($files) === false;

            yield assert(
               assertion: $legs['U9'],
               description: "a temp/ of another user's is said in a warning naming the chown, the launch goes on and nothing is "
                  . 'made below it (refusal=' . var_export($refusal, true) . $relay() . ')'
            );

            // @ U10) The runtime identity's own link below its own temp/files/: left to it
            $reset();
            mkdir($files, 0o755, true);
            mkdir("{$aside}/target", 0o700);
            lchown($files, $runtime);
            symlink("{$aside}/target", $uploads);
            lchown($uploads, $runtime);
            $refusal = $examine();
            $target = @lstat("{$aside}/target");
            $legs['U10'] = $refusal === null
               && is_link($uploads)
               && $owner($uploads) === $runtime
               && is_array($target) && (int) $target['uid'] === 0 && ((int) $target['mode'] & 0o777) === 0o700
               && array_diff((array) scandir("{$aside}/target"), ['.', '..']) === [];

            yield assert(
               assertion: $legs['U10'],
               description: 'a link the runtime identity planted at downloaded below its own temp/files/ is accepted, never '
                  . 'followed nor handed over (refusal=' . var_export($refusal, true) . ')'
            );
            unlink($uploads);

            // @ U11) What root workers leave: one refusal, one remedy that works
            $reset();
            mkdir($uploads, 0o700, true);
            $refusal = (string) $examine();
            $remedy = "`chmod 755 {$temp} {$files}` and `chown -R daemon: {$uploads}`";
            $applied = str_contains($refusal, $remedy)
               && chmod($temp, 0o755) && chmod($files, 0o755)
               && lchown($uploads, $runtime) && lchgrp($uploads, $group);
            $again = $examine();
            $legs['U11'] = str_starts_with($refusal, 'storage/temp (700) cannot be entered by daemon')
               && substr_count($refusal, 'chown') === 1
               && $applied
               && $again === null
               && $upload() === 0;

            yield assert(
               assertion: $legs['U11'],
               description: 'the tree a root-worker run leaves is refused once, with one remedy that, run as printed, lets the next '
                  . 'launch start (refusal=' . var_export($refusal, true) . ', again=' . var_export($again, true) . ')'
            );

            // @ U12) A launcher whose working directory is gone
            $reset();
            $launcher = getcwd();
            mkdir("{$aside}/gone", 0o755);
            chdir("{$aside}/gone");
            rmdir("{$aside}/gone");
            $refusal = $examine();
            $back = getcwd();
            chdir((string) $launcher);
            $legs['U12'] = $refusal === null && $back === '/' && $owner($uploads) === $runtime;

            yield assert(
               assertion: $legs['U12'],
               description: 'a launcher whose working directory is gone is prepared all the same, and comes back to / '
                  . '(refusal=' . var_export($refusal, true) . ', cwd=' . var_export($back, true) . ')'
            );

            // @ U13) A root temp/ of the runtime identity's group, 0750: entered
            $reset();
            mkdir($temp, 0o750);
            chmod($temp, 0o750);
            lchgrp($temp, $group);
            $refusal = $examine();
            $legs['U13'] = $refusal === null && $owner($uploads) === $runtime && $upload() === 0;

            yield assert(
               assertion: $legs['U13'],
               description: 'a root temp/ of the runtime identity\'s group (0750) is entered and the upload directory handed '
                  . 'over (refusal=' . var_export($refusal, true) . ')'
            );

            // @ U14) Another account's tree down to an open upload directory: said once, not refused
            $reset();
            mkdir($uploads, 0o775, true);
            chmod($files, 0o775);
            chmod($uploads, 0o775);
            foreach ([$temp, $files, $uploads] as $path) {
               lchown($path, $stranger);
            }
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $legs['U14'] = $refusal === null
               && substr_count($said, 'is neither root\'s and closed to others') === 1
               && str_contains($said, "`chown -R daemon: {$temp}`")
               && str_contains($said, 'Give it to root') === false
               && $owner($uploads) === $stranger;

            yield assert(
               assertion: $legs['U14'],
               description: "another account's tree down to an open upload directory is said once, naming the chown, and never "
                  . 'refused (refusal=' . var_export($refusal, true) . $relay() . ')'
            );

            // @ U15) A group-writable root temp/ over a world-writable root directory: chmod, never chown
            $reset();
            mkdir($uploads, 0o777, true);
            chmod($temp, 0o775);
            chmod($uploads, 0o777);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $legs['U15'] = $refusal === null
               && str_contains($said, "`chmod go-w {$temp}`")
               && str_contains($said, 'chown') === false
               && $owner($uploads) === 0;

            yield assert(
               assertion: $legs['U15'],
               description: 'an open root temp/ over an open root upload directory is said with `chmod go-w`, never a chown, and '
                  . 'never refused (refusal=' . var_export($refusal, true) . $relay() . ')'
            );

            // @ U16) A shared root temp/ whose upload directory was given by hand: silent, written
            $reset();
            mkdir($uploads, 0o700, true);
            chmod($temp, 0o1777);
            chmod($files, 0o755);
            lchown($uploads, $runtime);
            lchgrp($uploads, $group);
            $refusal = $warned();
            $said = trim((string) @file_get_contents($trace));
            $wrote = $upload();
            $legs['U16'] = $refusal === null && $said === '' && $wrote === 0;

            yield assert(
               assertion: $legs['U16'],
               description: 'a shared (1777) root temp/ whose upload directory is already the runtime identity\'s is neither said '
                  . 'nor refused, and written (refusal=' . var_export($refusal, true) . ", upload exit={$wrote}" . $relay() . ')'
            );

            // @ U17) Below a runtime-owned temp/, a root-owned file at temp/files: refused
            $reset();
            mkdir($temp, 0o755);
            lchown($temp, $runtime);
            file_put_contents($files, '');
            $refusal = $examine();
            $legs['U17'] = $refusal !== null && str_contains($refusal, "storage/temp/files is not daemon's");

            yield assert(
               assertion: $legs['U17'],
               description: 'a root-owned file at temp/files below a runtime-owned temp/ is refused (refusal='
                  . var_export($refusal, true) . ')'
            );

            // @ U18) Below a runtime-owned temp/, its own link at temp/files: nothing past it looked at
            $reset();
            mkdir($temp, 0o755);
            lchown($temp, $runtime);
            mkdir("{$aside}/closed/downloaded", 0o700, true);
            chmod("{$aside}/closed", 0o700);
            symlink("{$aside}/closed", $files);
            lchown($files, $runtime);
            $refusal = $examine();
            $legs['U18'] = $refusal === null && $owner("{$aside}/closed/downloaded") === 0;
            unlink($files);

            yield assert(
               assertion: $legs['U18'],
               description: 'a link the runtime identity planted at temp/files is not looked past — no refusal, and no chown named '
                  . 'through it (refusal=' . var_export($refusal, true) . ')'
            );

            // @ U19) A root temp/ of the runtime identity's group, 0705: the group bits decide
            $reset();
            mkdir($temp, 0o705);
            chmod($temp, 0o705);
            lchgrp($temp, $group);
            $refusal = $examine();
            $legs['U19'] = $refusal !== null
               && str_starts_with($refusal, 'storage/temp (705) cannot be entered by daemon')
               && file_exists($files) === false;

            yield assert(
               assertion: $legs['U19'],
               description: 'a root temp/ of the runtime identity\'s group at 0705 is refused — the kernel reads the group bits '
                  . 'for a member (refusal=' . var_export($refusal, true) . ')'
            );

            // @ U20) A root temp/ of a supplementary group of the runtime identity's, 0750: entered
            $supplementary = (int) getenv('BOOTGLY_ROOT_LEG_GROUP');
            $info = $supplementary > 0 ? posix_getgrgid($supplementary) : false;
            if (is_array($info) && in_array('daemon', $info['members'], true)) {
               $reset();
               mkdir($temp, 0o750);
               chmod($temp, 0o750);
               lchgrp($temp, $supplementary);
               $refusal = $examine();
               $wrote = $upload();
               $legs['U20'] = $refusal === null && $owner($uploads) === $runtime && $wrote === 0;

               yield assert(
                  assertion: $legs['U20'],
                  description: 'a root temp/ of a supplementary group of the runtime identity\'s (0750) is entered, and written '
                     . '(refusal=' . var_export($refusal, true) . ", upload exit={$wrote})"
               );
            }
            else {
               // ! No group file of its own (no mount namespace): said by the outer run
               $legs['U20'] = 'skipped';
            }

            // @ U21) A shared root temp/, a root-only temp/files/, an upload directory given by hand: said
            $reset();
            mkdir($uploads, 0o700, true);
            chmod($temp, 0o1777);
            chmod($files, 0o700);
            lchown($uploads, $runtime);
            lchgrp($uploads, $group);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $wrote = $upload();
            $legs['U21'] = $refusal === null
               && str_contains($said, 'storage/temp (1777) is neither root\'s and closed to others nor daemon\'s')
               && $wrote !== 0;

            yield assert(
               assertion: $legs['U21'],
               description: 'an upload directory given by hand that the workers cannot reach (a root-only temp/files/ on the way) '
                  . 'is still said (refusal=' . var_export($refusal, true) . ", upload exit={$wrote}" . $relay() . ')'
            );

            // @ U22) A shared root temp/ over another account's temp/files/: both said
            $reset();
            mkdir($uploads, 0o755, true);
            chmod($temp, 0o1777);
            lchown($files, $stranger);
            lchown($uploads, $stranger);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $legs['U22'] = $refusal === null
               && str_contains($said, 'storage/temp (1777) is neither root\'s and closed to others nor daemon\'s')
               && str_contains($said, "its ancestor {$files} is owned by neither root nor daemon");

            yield assert(
               assertion: $legs['U22'],
               description: 'a shared root temp/ over another account\'s temp/files/ says both — the chmod of the one does not '
                  . 'cover the other (refusal=' . var_export($refusal, true) . $relay() . ')'
            );

            // @ U23) A shared root temp/ over a file of the runtime identity's at downloaded: said
            $reset();
            mkdir($files, 0o755, true);
            chmod($temp, 0o1777);
            file_put_contents($uploads, '');
            lchown($uploads, $runtime);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $legs['U23'] = $refusal === null
               && str_contains($said, 'storage/temp (1777) is neither root\'s and closed to others nor daemon\'s');

            yield assert(
               assertion: $legs['U23'],
               description: 'a file of the runtime identity\'s at downloaded, below a shared root temp/, is said — never taken '
                  . 'for the directory given by hand (refusal=' . var_export($refusal, true) . $relay() . ')'
            );

            // @ U24) Another account's temp/ over an open root temp/files/: the chown does not cover the mode
            $reset();
            mkdir($uploads, 0o755, true);
            chmod($files, 0o777);
            lchown($temp, $stranger);
            lchown($uploads, $stranger);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $legs['U24'] = $refusal === null
               && str_contains($said, "`chown -R daemon: {$temp}`")
               && str_contains($said, "its ancestor {$files} is group/world-writable without the sticky bit");

            yield assert(
               assertion: $legs['U24'],
               description: 'below another account\'s temp/, an open root temp/files/ is said too — the chown -R named for temp/ '
                  . 'changes no mode (refusal=' . var_export($refusal, true) . $relay() . ')'
            );

            // @ U25) A shared root temp/ over a temp/files/ of the runtime identity's it cannot enter (0670): said
            $reset();
            mkdir($uploads, 0o700, true);
            chmod($temp, 0o1777);
            lchown($uploads, $runtime);
            lchgrp($uploads, $group);
            lchown($files, $runtime);
            lchgrp($files, $group);
            chmod($files, 0o670);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            $wrote = $upload();
            $legs['U25'] = $refusal === null
               && str_contains($said, 'storage/temp (1777) is neither root\'s and closed to others nor daemon\'s')
               && $wrote !== 0;

            yield assert(
               assertion: $legs['U25'],
               description: 'a temp/files/ of the runtime identity\'s without its owner-execute bit (0670, group daemon) is not '
                  . 'taken as reachable (refusal=' . var_export($refusal, true) . ", upload exit={$wrote}" . $relay() . ')'
            );

            // @ U26) A shared root temp/ over a link at temp/files: said
            $reset();
            mkdir($temp, 0o1777);
            chmod($temp, 0o1777);
            mkdir("{$aside}/real/downloaded", 0o700, true);
            lchown("{$aside}/real/downloaded", $runtime);
            symlink("{$aside}/real", $files);
            $refusal = $warned();
            $said = (string) @file_get_contents($trace);
            unlink($files);
            $legs['U26'] = $refusal === null
               && str_contains($said, 'storage/temp (1777) is neither root\'s and closed to others nor daemon\'s');

            yield assert(
               assertion: $legs['U26'],
               description: 'a link at temp/files on the way to an upload directory given by hand is not taken as reachable '
                  . '(refusal=' . var_export($refusal, true) . $relay() . ')'
            );

            // @ S1) start() over a root-owned upload directory: exits 1 before any fork
            $reset();
            mkdir($uploads, 0o700, true);
            chmod($temp, 0o755);
            chmod($files, 0o755);
            $pid = pcntl_fork();
            if ($pid === 0) {
               Display::$segments = Display::NONE;
               // ! Every record, straight to the trace — no file sink policy in the way
               $tap();
               $Server = new HTTP_Server_CLI(Modes::Test);
               $Server->configure(new Configs(host: '127.0.0.1', port: 65003, workers: 1, user: 'daemon'));
               $Server->on(
                  Events::RequestReceived,
                  static fn (Request $Request, Response $Response, Router $Router): Response => $Response
               );
               $Server->start();
               exit(0);
            }
            $status = 0;
            pcntl_waitpid($pid, $status);
            $exit = $pid > 0 && pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            $said = (string) @file_get_contents($trace);
            $legs['S1'] = $exit === 1
               && str_contains($said, "Server not started: storage/temp/files/downloaded is not daemon's and was left as found")
               && str_contains($said, 'Forking') === false;

            yield assert(
               assertion: $legs['S1'],
               description: "start() over a root-owned upload directory exits 1 before forking any worker and says why (exit={$exit}"
                  . $relay() . ')'
            );
         }
         finally {
            @file_put_contents($marker, json_encode($legs));
            if (is_link($temp)) {
               @unlink($temp);
            }
            $purge($temp);
            $purge($aside);
         }

         return;
      }

      // ? Outside: re-run this very case as UID 0 — inside a user namespace
      //   unless already root — with the storage redirected to a fixture, and
      //   relay its verdict
      $base = Temporaries::reserve('http-root-upload-storage');
      $storage = "{$base}/storage";
      $prepend = "{$base}/prepend.php";
      $runner = "{$base}/run.sh";
      $marker = "{$base}/legs.json";
      $Process = null;
      $pipes = [];
      $output = '';
      $verdict = null;
      $legs = null;

      try {
         mkdir($storage, 0o755, true);
         // ! The runtime identity the probes demote to must reach the fixture
         chmod($base, 0o711);
         file_put_contents($prepend, "<?php\ndefine('BOOTGLY_STORAGE_BASE', '{$storage}');\ndefine('BOOTGLY_STORAGE_DIR', '{$storage}/');\n");
         // ! A group the runtime identity is a supplementary member of, in a
         //   group file of the namespace's own (U20): the host's, plus one line
         $supplementary = 4242;
         while (posix_getgrgid($supplementary) !== false) {
            $supplementary++;
         }
         file_put_contents("{$base}/group", rtrim((string) file_get_contents('/etc/group'), "\n") . "\nbootgly-leg:x:{$supplementary}:daemon\n");
         chmod("{$base}/group", 0o644);

         // ! This case's own coordinates in the runner (1-based), read from
         //   the Suites and the Suite themselves — in a process of their own,
         //   so building them again does not touch this run's counters
         $coordinates = trim((string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
               'require ' . var_export(BOOTGLY_ROOT_DIR . 'autoboot.php', true) . ';'
               . '$Suites = include ' . var_export(BOOTGLY_ROOT_DIR . 'tests/autoboot.php', true) . ';'
               . '$Suite = include ' . var_export(__DIR__ . '/autoboot.php', true) . ';'
               . 'echo (int) array_search("Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/Unit/", $Suites->directories, true) + 1, " ",'
               . ' (int) array_search("1.100-root_launch_upload_storage", $Suite->tests, true) + 1;'
            ) . ' 2>/dev/null'
         ));
         [$suite, $case] = array_map('intval', explode(' ', "{$coordinates} 0 0"));

         $inner = "{$base}/inner.sh";
         file_put_contents($inner, "#!/bin/bash\ncd '{$base}'\n"
            // ! Only inside a mount namespace of its own — the runner says so,
            //   and it is not the one the runner started in: never over the
            //   host's /etc/group
            . "if [ \"\${BOOTGLY_ROOT_LEG_MOUNTS:-}\" = 1 ] && [ -n \"\${BOOTGLY_ROOT_LEG_HOST_MOUNTS:-}\" ] && [ \"\$(readlink /proc/self/ns/mnt)\" != \"\$BOOTGLY_ROOT_LEG_HOST_MOUNTS\" ] && mount --bind '{$base}/group' /etc/group 2>/dev/null; then export BOOTGLY_ROOT_LEG_GROUP={$supplementary}; fi\n"
            . "env AI_AGENT=1 BOOTGLY_ROOT_LEG=1 BOOTGLY_ROOT_LEG_STORAGE='{$storage}' " . PHP_BINARY
            // ! Assertions on up front: the runner would otherwise re-exec itself
            //   with its own `-d` flags only, dropping the prepend
            . " -d zend.assertions=1 -d bootgly.assertions=1 -d opcache.jit=0 -d auto_prepend_file='{$prepend}' '" . BOOTGLY_ROOT_DIR . "bootgly' test {$suite} {$case}\n"
            . "s=\$?\nrm -rf '{$storage}'\nexit \$s\n");
         chmod($inner, 0o700);
         $script = <<<RUNNER
         #!/bin/bash
         set -u
         # ! Never inherited: only this runner says a mount namespace was made
         unset BOOTGLY_ROOT_LEG_MOUNTS
         export BOOTGLY_ROOT_LEG_HOST_MOUNTS="\$(readlink /proc/self/ns/mnt)"
         cd '{$base}'
         if [ "\$(id -u)" = "0" ]; then
            unshare --mount true 2>/dev/null && BOOTGLY_ROOT_LEG_MOUNTS=1 exec unshare --mount --propagation private bash '{$inner}'
            exec bash '{$inner}'
         fi
         command -v unshare   >/dev/null 2>&1 || { echo "no-unshare";   exit 3; }
         command -v newuidmap >/dev/null 2>&1 || { echo "no-newuidmap"; exit 3; }
         SUB_UID=\$(grep "^\$(id -un):" /etc/subuid | head -1 | cut -d: -f2)
         SUB_UID_N=\$(grep "^\$(id -un):" /etc/subuid | head -1 | cut -d: -f3)
         SUB_GID=\$(grep "^\$(id -un):" /etc/subgid | head -1 | cut -d: -f2)
         SUB_GID_N=\$(grep "^\$(id -un):" /etc/subgid | head -1 | cut -d: -f3)
         [ -n "\$SUB_UID" ] && [ -n "\$SUB_GID" ] || { echo "no-subuid"; exit 3; }
         FIFO='{$base}/.gate'; mkfifo "\$FIFO" || { echo "no-fifo"; exit 3; }
         # ! A mount namespace too where user namespaces may have one (U20);
         #   without it, U20 alone says it was skipped
         if unshare --user --mount true 2>/dev/null; then
            BOOTGLY_ROOT_LEG_MOUNTS=1 unshare --user --mount bash -c "read gate < '\$FIFO'; exec bash '{$inner}'" &
         else
            unshare --user bash -c "read gate < '\$FIFO'; exec bash '{$inner}'" &
         fi
         NSPID=\$!
         for _ in \$(seq 1 100); do [ -e "/proc/\$NSPID/uid_map" ] && break; sleep 0.05; done
         newuidmap "\$NSPID" 0 "\$(id -u)" 1 1 "\$SUB_UID" "\$SUB_UID_N" || { echo "map-uid-failed"; kill \$NSPID 2>/dev/null; exit 3; }
         newgidmap "\$NSPID" 0 "\$(id -g)" 1 1 "\$SUB_GID" "\$SUB_GID_N" || { echo "map-gid-failed"; kill \$NSPID 2>/dev/null; exit 3; }
         echo gate > "\$FIFO"
         wait \$NSPID
         exit \$?
         RUNNER;
         file_put_contents($runner, $script);
         chmod($runner, 0o700);

         $Process = proc_open(
            ['/bin/bash', $runner],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $base
         );
         $status = [];
         if (is_resource($Process)) {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $deadline = microtime(true) + 120.0;
            do {
               foreach ([1, 2] as $index) {
                  $chunk = stream_get_contents($pipes[$index]);
                  if ($chunk !== false) {
                     $output .= $chunk;
                  }
               }
               $status = proc_get_status($Process);
               if (($status['running'] ?? false) === false) {
                  break;
               }
               usleep(50000);
            }
            while (microtime(true) < $deadline);
            if (($status['running'] ?? false) === true) {
               proc_terminate($Process);
               usleep(200000);
            }
            foreach ([1, 2] as $index) {
               $chunk = stream_get_contents($pipes[$index]);
               if ($chunk !== false) {
                  $output .= $chunk;
               }
               fclose($pipes[$index]);
            }
            proc_close($Process);
            $Process = null;
         }

         // ! The inner runner's JSON is its last line; the legs marker pins WHICH case ran
         foreach (array_reverse(explode("\n", $output)) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] === '{') {
               $verdict = json_decode($line, true);
               break;
            }
         }
         $legs = is_file($marker) ? json_decode((string) file_get_contents($marker), true) : null;
      }
      finally {
         if (is_resource($Process)) {
            proc_terminate($Process);
            proc_close($Process);
         }
         // ? Everything the namespace left behind is owned by this user again
         $purge = static function (string $path) use (&$purge): void {
            if (is_dir($path) && is_link($path) === false) {
               foreach (array_diff((array) @scandir($path), ['.', '..']) as $child) {
                  $purge("{$path}/{$child}");
               }
               @rmdir($path);

               return;
            }
            @unlink($path);
         };
         $purge($base);
      }

      // ? The sandbox proved unavailable at run time: the host's capability,
      //   not this contract — said, and a failure only where a lane insists
      $first = trim((string) (explode("\n", trim($output))[0] ?? ''));
      $unavailable = ['no-unshare', 'no-newuidmap', 'no-subuid', 'no-fifo', 'map-uid-failed', 'map-gid-failed'];
      if ($verdict === null && in_array($first, $unavailable, true)) {
         yield assert(
            assertion: getenv('BOOTGLY_REQUIRE_ROOT_LEGS') !== '1',
            description: "root legs NOT run — the user namespace sandbox is unavailable on this host ({$first})"
               . (getenv('BOOTGLY_REQUIRE_ROOT_LEGS') === '1' ? ' — and BOOTGLY_REQUIRE_ROOT_LEGS=1 demands them' : '')
         );

         return;
      }

      $cases = is_array($verdict) ? ($verdict['cases'] ?? []) : [];
      $failures = is_array($verdict) ? array_map(
         static fn (array $failure): string => (string) ($failure['message'] ?? ''),
         $verdict['failures'] ?? []
      ) : [];
      $expected = [
         'U1', 'U2', 'U3', 'U4', 'U5', 'U6', 'U7', 'U8', 'U9', 'U10',
         'U11', 'U12', 'U13', 'U14', 'U15', 'U16', 'U17', 'U18', 'U19', 'U20', 'U21', 'U22',
         'U23', 'U24', 'U25', 'U26', 'S1',
      ];
      $ran = is_array($legs) ? array_keys($legs) : [];
      // ! U20 needs a group file of its own: skipped only where no lane insists
      $skipped = is_array($legs) && ($legs['U20'] ?? null) === 'skipped';
      $required = getenv('BOOTGLY_REQUIRE_ROOT_LEGS') === '1';

      yield assert(
         assertion: $suite > 0 && $case > 0
            && is_array($verdict)
            && ($verdict['result'] ?? null) === 'passed'
            && ($cases['passed'] ?? 0) === 1
            && ($cases['skipped'] ?? 0) === 0
            && is_array($legs)
            && array_values(array_intersect($expected, $ran)) === $expected
            && array_filter($legs, static fn (mixed $passed, string $leg): bool => $passed !== true
               && ($leg !== 'U20' || $passed !== 'skipped' || $required), ARRAY_FILTER_USE_BOTH) === [],
         description: "every root leg passes as UID 0 (suite {$suite}, case {$case}; legs run: " . implode(',', $ran) . ')'
            . ($skipped ? ' — U20 skipped: no mount namespace for a group file of its own' : '')
            . (is_array($verdict)
               ? ' (result=' . ($verdict['result'] ?? '?') . ', failures: ' . implode(' | ', $failures) . ')'
               : " (no verdict; runner said: {$first})")
            . (is_array($verdict) && ($verdict['result'] ?? null) === 'passed' ? '' : ' output tail: ' . substr(trim($output), -900))
      );
   }
);
