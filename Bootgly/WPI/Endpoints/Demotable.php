<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Endpoints;


use const BOOTGLY_STORAGE_DIR;
use const DIRECTORY_SEPARATOR;
use function array_pop;
use function array_slice;
use function basename;
use function chdir;
use function chmod;
use function class_exists;
use function clearstatcache;
use function closedir;
use function decoct;
use function dirname;
use function explode;
use function file_get_contents;
use function function_exists;
use function getcwd;
use function hexdec;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_link;
use function is_string;
use function is_writable;
use function lchgrp;
use function lchown;
use function lstat;
use function mkdir;
use function opendir;
use function posix_geteuid;
use function posix_getgrgid;
use function posix_getgrnam;
use function posix_getpwnam;
use function posix_getuid;
use function preg_match;
use function readdir;
use function realpath;
use function register_shutdown_function;
use function rmdir;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function substr;
use function trim;
use function umask;

use Bootgly\ABI\Context;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Levels;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Formatters\Line;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Logs\Handlers\File as FileHandler;
use Bootgly\ACI\Logs\Handlers\Memory as MemoryHandler;
use Bootgly\ACI\Logs\Handlers\Syslog as SyslogHandler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\API\Endpoints\Server\Modes;


/**
 * Privilege handoff for a server launched as root with a runtime `user`.
 *
 * Whatever a root process must never do on behalf of the identity it will
 * become lives here. The global log sinks — the project's own, or the Daemon
 * fallback installed when none is configured — are HELD in memory while root
 * runs and installed by settle() only after the privileges are dropped, by the
 * master and by each worker, with the held records replayed through them. The
 * storage directory those sinks default to is prepared and handed over by
 * inode, never through a link, and root never names a file inside it.
 *
 * The Daemon fallback stands in only for sinks nobody configured: one a
 * platform shell registers after configure() — the Web App pushes its own
 * File sink at the fallback's very path — takes its place, notice included,
 * so no record is ever persisted twice (see retire()).
 *
 * The using class carries `$Mode`, `$user`, `$group`, `$Logger` and `$Process`,
 * and calls store() as soon as its transport is configured (the runtime `user`
 * is known from then on) and at the top of start(), inherit() right after it
 * detaches, and settle() right after `posix_setuid()`.
 */
trait Demotable
{
   // * Metadata
   // # Sinks a root launch withholds until settle() — see store()
   /** The global sinks to install once privileges are dropped. */
   private null|Handlers $Sinks = null;
   /** The notice naming where the fallback sink writes — the first record the master persists. */
   private null|string $notice = null;
   /** The fallback File sink store() installed for a Daemon with no sinks configured — see retire(). */
   private null|FileHandler $Fallback = null;
   /** What the launch found wrong with the storage (`storage/logs` alone when root demotes) — said even when the fallback yields. */
   private null|string $issue = null;
   /** Whether store() already decided — it runs once, as soon as the transport is configured. */
   private bool $stored = false;
   /**
    * The ancestors already warned about in this launch, as `<directory>:<ancestor>` => whether the remedy named covers what is below it too (a `chown -R`) — said once per directory and ancestor.
    * @var array<string,bool>
    */
   private array $ancestors = [];


   /**
    * Install the global log sinks — now, or after the privileges are dropped.
    *
    * With no sinks configured, a Daemon has no terminal and every server
    * record would be silently dropped at the Logger entry guard: one File sink
    * (JSON lines, default rotation) at `storage/logs/{channel}.log` is the
    * fallback, and a notice naming it is the first record start() persists —
    * written by start()'s own call, before its first record, or by the
    * master of a root launch right after it demotes, before it replays what it
    * held. A project that configured `Logger::$Sinks` keeps them, and the
    * fallback stands in only until start(): a sink registered in between — the
    * Web App's own File sink, at that very path — takes its place, notice
    * included (see retire()). A storage the launch refuses is said in that
    * notice, with its remedy, or in its place when no log file can be made
    * there. Either way, on a root launch with a runtime
    * `user` NO root process ever holds a file sink: the file root would
    * create — through whatever the runtime identity left at that pathname
    * since the last boot handed it the directory — is exactly the write a
    * compromised worker wants root to make, and any check on the pathname
    * before that write is a window. Until
    * settle() the records are held in memory; root only prepares the
    * DIRECTORY, verified to be a real one, and hands that over. Only the
    * File sink re-opens its file on every write, as whoever writes: a
    * handler that captured a descriptor while root ran (a Stream opened in
    * `boot()`) is withheld and installed like any other, but keeps writing
    * through root's descriptor.
    *
    * @param bool $starting Whether start() is the caller: the fallback is then
    *                       confirmed, and a launch that keeps its identity says
    *                       the notice. A later configure() never says it.
    */
   protected function store (bool $starting = false): void
   {
      // ? Decided at configure(); at every later call the fallback yields to
      //   sinks registered since, and at start() a launch that keeps its
      //   identity says the notice — before start()'s first record, once the
      //   fallback is confirmed
      if ($this->stored) {
         $this->retire();
         if ($starting && $this->Sinks === null && $this->notice !== null) {
            $this->Logger->log(notice: $this->notice);
            $this->notice = null;
         }

         return;
      }
      $this->stored = true;

      $Sinks = Logger::$Sinks;
      $notice = null;

      // ! Daemon fallback — one JSON file per channel under the storage dir
      if ($Sinks === null && $this->Mode === Modes::Daemon) {
         $path = Context::locate('logs/{channel}.log');
         $this->Fallback = new FileHandler($path);
         $Sinks = new Handlers;
         $Sinks->push($this->Fallback);
         $notice = "No global log sinks configured — Daemon logs will persist to $path@.;";
      }
      // ? Nothing to install
      if ($Sinks === null) {
         // ? A storage this identity refuses: said here, on the launch, or
         //   nowhere. A root launch that will demote checks in settle() once
         //   running as the runtime identity
         if (
            (posix_getuid() !== 0 || $this->user === null)
            && Context::prepare(create: false) === false
         ) {
            $reason = Context::$reason;
            $this->issue = "{$this->prefix()} is refused, and no session or upload is kept there: {$reason}@.;";
            $this->notice = $this->issue;
            if ($starting) {
               $this->Logger->log(notice: $this->notice);
               $this->notice = null;
            }
         }

         return;
      }
      // ? Not root, or root that stays root: the identity that installs the
      //   sinks is the one that keeps writing through them — the notice waits
      //   for start(), where the fallback is confirmed or yields
      if (posix_getuid() !== 0 || $this->user === null) {
         // ? A storage this identity refuses: said here, on the launch, or
         //   nowhere. It takes the log files with it when `logs/` has yet to be
         //   made, and always from root, whose sink walks the path on every
         //   write: the notice would promise files that are never written
         if (Context::prepare(create: false) === false) {
            $reason = Context::$reason;
            $logged = posix_getuid() !== 0 && is_dir(Context::locate('logs'));
            $lost = $logged
               ? 'no session or upload is kept there'
               : 'nothing is kept there — sessions, uploads, logs';
            $this->issue = "{$this->prefix()} is refused, and {$lost}: {$reason}@.;";
            $notice = $logged && $notice !== null ? "{$notice} — {$this->issue}" : $this->issue;
         }
         Logger::$Sinks = $Sinks;
         $this->notice = $notice;

         return;
      }

      // ? Another server in this process already holds — known by the hold's
      //   IDENTITY, never by class (a project may push a Memory handler of its
      //   own): share what it withheld, so whichever server settles first
      //   installs the real sinks, and never nest a hold
      $Hold = MemoryHandler::hold();
      if ($Hold !== null && in_array($Hold, $Sinks->Handlers, true)) {
         $this->Sinks = new Handlers;
         foreach ($Hold->Withheld as $Handler) {
            $this->Sinks->push($Handler);
         }

         return;
      }

      // ! A root launch demotes later: hold the records until then
      $this->Sinks = $Sinks;
      $Hold = new MemoryHandler;
      MemoryHandler::hold($Hold, $Sinks->Handlers);
      Logger::$Sinks = new Handlers;
      Logger::$Sinks->push($Hold);
      // ! The rescue below may run demoted with the hold still in place — a
      //   server that held nothing settled instead — and nothing may be
      //   loaded anew then: the system logger and its formatter are loaded now
      class_exists(SyslogHandler::class);
      class_exists(Line::class);
      class_exists(Display::class);

      // ! Should this process end before settle() — a demotion that fails, a
      //   bind refused — the hold must not die with it: the system logger,
      //   which needs no file, gets the notice and the records. The launcher
      //   still displays its own; only a detached process is otherwise mute.
      register_shutdown_function(function (): void {
         if ($this->Sinks === null || Display::$segments !== Display::NONE) {
            return;
         }
         // ? Another server settled: every held record reached the real
         //   sinks — only this server's notice is pending, and it goes where
         //   the records went (nothing is loaded anew after the drop: the
         //   framework tree may not be readable by the runtime identity)
         $Hold = MemoryHandler::hold();
         if ($Hold === null) {
            if ($this->notice !== null && $this->Process->level === 'master') {
               $this->Logger->log(notice: $this->notice);
            }

            return;
         }
         // @ Still held: no server settled this hold — the notice and the
         //   records go to the system logger, loaded while root ran
         $Syslog = new SyslogHandler;
         if ($this->notice !== null) {
            $Syslog->handle(new Record(Levels::Notice, $this->Logger->channel, $this->notice));
         }
         $Hold->replay($Syslog);
      });

      // @ Prepare storage/logs and hand it over — by inode, never through a link
      $userInfo = posix_getpwnam($this->user);
      if ($userInfo === false) {
         if ($notice !== null) {
            $this->Logger->log(notice: $notice);
         }

         return; // demote() reports the unknown user and exits
      }
      $UID = (int) $userInfo['uid'];
      $GID = (int) $userInfo['gid'];
      if ($this->group !== null) {
         $groupInfo = posix_getgrnam($this->group);
         if ($groupInfo !== false) {
            $GID = (int) $groupInfo['gid'];
         }
      }
      // ! The file sink now knows whom a privileged write must guard against —
      //   `root` as the runtime identity names nobody to exempt
      if ($UID !== 0) {
         FileHandler::guard($UID);
      }

      // ! The sinks still install at settle() whatever is found — the runtime
      //   identity may be able to write there on its own
      $issue = null;
      $pinned = null;
      $localCause = null;
      if (Context::$project !== '' && Context::$root !== '') {
         [$localCause, $pinned] = $this->confirm($this->base(), $UID);
         if ($localCause !== null) {
            $issue = "{$this->prefix()}logs could not be created safely ({$localCause}).";
         }
      }
      if ($issue === null) {
         $issue = $this->decide('logs', 0o775, $UID, $GID, $pinned);
      }
      if ($issue !== null) {
         $issue = "{$issue}@.;";
      }
      // ? Said even when the project brought its own sinks — it is the one
      //   signal the operator gets when those sinks cannot write there
      //   (and in the notice's place when a refused storage has no `logs/`
      //   yet: the runtime identity will not make one there either)
      if ($issue !== null) {
         $logged = $localCause === null || is_dir(Context::locate('logs'));
         $notice = $logged && $notice !== null ? "$notice — $issue" : $issue;
      }

      // ! The notice waits for settle(): the daemon master is itself forked
      //   from the launcher that runs store(), and a fork never carries its
      //   parent's hold — so the master writes it, first, as the runtime identity
      $this->issue = $issue;
      $this->notice = $notice;
   }

   /**
    * Prepare the storage directories the demoted workers write, before any of
    * them is forked — or refuse the launch.
    *
    * A worker runs as the runtime identity from its first request on, and
    * what it writes under the storage root — the session key and records —
    * must be that identity's before it needs them. On a root launch with a
    * runtime `user`, each directory goes through the same decision as
    * `storage/logs`: one this launch creates is handed over by inode, and one
    * the runtime identity already owns is used as is. Anything else is never
    * given away, and the workers could only answer errors from it, so the
    * launch is refused instead, naming the directory and the remedy: a
    * directory of unknown provenance root did not create, an inode of another
    * kind, a link (a worker's directory is the runtime identity's own, never
    * a target someone else chose), or one opener than the mode its workers
    * require. An ancestor the session store's own path checks refuse is said
    * in a warning, not refused: the server still starts.
    *
    * @param array<string,int> $directories Directory name under the storage root (`{uid}` is the runtime uid) => the mode it is created with.
    * @param bool $strict Whether a directory that cannot be prepared refuses the launch; otherwise it is said in a warning (caches fall back to a private temporary directory; other directories stay unwritable).
    *
    * @return null|string Why the launch must be refused, or `null` to go on.
    */
   protected function provision (array $directories, bool $strict = true): null|string
   {
      // ? Not root, or root that stays root: whoever runs keeps writing
      if ($directories === [] || posix_getuid() !== 0 || $this->user === null) {
         return null;
      }

      // !
      $userInfo = posix_getpwnam($this->user);
      if ($userInfo === false) {
         return null; // demote() reports the unknown user and exits
      }
      $UID = (int) $userInfo['uid'];
      $GID = (int) $userInfo['gid'];
      if ($this->group !== null) {
         $groupInfo = posix_getgrnam($this->group);
         if ($groupInfo !== false) {
            $GID = (int) $groupInfo['gid'];
         }
      }

      $local = Context::$project !== '' && Context::$root !== '';
      $base = $this->base();
      $prefix = $this->prefix();
      $localCause = null;
      $pinned = null;
      if ($local === true) {
         [$localCause, $pinned] = $this->confirm($base, $UID);
      }

      // @@
      foreach ($directories as $name => $mode) {
         // ! A per-identity directory names the runtime uid (`cache-{uid}`)
         $name = str_replace('{uid}', (string) $UID, $name);
         $sessions = $name === 'sessions';
         $cache = str_starts_with($name, 'cache');
         $name = $this->qualify($name);
         $path = $local ? Context::locate($name) : BOOTGLY_STORAGE_DIR . $name;
         // ! As it goes into a command to paste
         $target = Context::quote($path);

         $refusal = null;
         if ($localCause !== null) {
            $refusal = "{$prefix}{$name} could not be created safely ({$localCause}).";
         }
         if ($refusal === null) {
            $issue = $this->decide($name, $mode, $UID, $GID, $pinned);
            if ($issue !== null) {
               $entry = @lstat($path);
               // ? A link: a worker's directory is never a target somebody chose
               if (is_array($entry) && ((int) $entry['mode'] & 0170000) === 0120000) {
                  $refusal = "{$prefix}{$name} is a link: it must be a plain directory of {$this->user}'s, and root follows no link to make it one. Replace the link with that directory before starting.";
               }
               else {
                  // ? A directory of somebody else's: the one case a chown fixes
                  //   (never for an ancestor's issue: its own remedy says it all)
                  $foreign = is_array($entry)
                     && ((int) $entry['mode'] & 0170000) === 0040000
                     && (int) $entry['uid'] !== $UID
                     && str_starts_with($issue, "{$prefix}{$name} ");
                  $refusal = $foreign
                     ? "{$issue} The workers run as {$this->user} and write there: `chown -R {$this->user}: {$target}` before starting."
                     : $issue;
               }
            }
            else {
               // ? The runtime identity's, but opener than its workers require: the
               //   session handler refuses a group/world-writable key directory
               //   (a directory of its own only: what a runtime identity keeps
               //   below an ancestor of its own — a link included — is left to
               //   it, and what lies below an ancestor root makes nothing under
               //   was already said in a warning)
               $entry = @lstat($path);
               $open = is_array($entry)
                  && ((int) $entry['mode'] & 0170000) === 0040000
                  && (int) $entry['uid'] === $UID
                  ? (int) $entry['mode'] & 0o022 & ~$mode
                  : 0;
               if ($open !== 0) {
                  $found = decoct((int) $entry['mode'] & 0o777);
                  $wanted = decoct($mode);
                  $refusal = "{$prefix}{$name} is group/world-writable ({$found}): its workers require {$wanted}. Run `chmod {$wanted} {$target}` as {$this->user} — it owns it — before starting.";
               }
            }
         }
         if ($refusal !== null) {
            // ?: A directory the workers cannot do without
            if ($strict) {
               return $refusal;
            }
            // ? One they can: caches fall back to a private temporary
            //   directory; other directories simply stay unwritable
            $fallback = $cache
               ? 'Until then the workers keep it in a private temporary directory.'
               : "Until then the workers cannot write to {$prefix}{$name}.";
            $this->Logger->log(warning: "@\;{$refusal} {$fallback}@\;");

            continue;
         }

         // ? An ancestor the session store's own checks refuse: said, not
         //   refused (a host-owned bind mount is the documented container
         //   layout), since what lives under it may still work
         //   — a cache tree follows a link it can trust (Config::locate()
         //   resolves the storage root), the session store never does
         //   — and only once it exists: below an ancestor of the runtime
         //   identity's, the workers make the rest of a nested one themselves
         $found = @lstat($path) === false
            ? null
            : $this->inspect($path, $UID, links: $sessions === false);
         // ? Said already: this very ancestor, or an owner below one whose
         //   remedy covers it (the nested walk's `chown -R` of another
         //   account's tree — which changes owners, never a mode)
         $said = $found === null;
         $ancestor = $found[0] ?? '';
         $owner = ($found[1] ?? '') === 'owner';
         foreach ($said ? [] : $this->ancestors as $key => $tree) {
            if ($key === "{$name}:{$ancestor}" || ($tree && $owner && str_starts_with("{$name}:{$ancestor}", "{$key}/"))) {
               $said = true;
               break;
            }
         }
         if ($found !== null && $said === false) {
            $reason = $found[1];
            $this->ancestors["{$name}:{$ancestor}"] = false;
            $target = Context::quote($ancestor);
            $fails = match (true) {
               $sessions => 'the session store refuses such a path, so every session access will fail',
               $cache => "the workers' caches cannot be kept there and move to a private temporary directory",
               // ! Nothing else re-checks its path: whoever can replace the
               //   ancestor chooses where the workers write
               default => 'whoever can replace it chooses where the workers write',
            };
            $cause = match ($reason) {
               'link' => "is a symbolic link — {$fails}: point the storage directory at the real path",
               'kind' => "is not a directory — {$fails}",
               'owner' => "is owned by neither root nor {$this->user} — {$fails}. Give it to root: `chown root: {$target}`",
               'group' => "is group-writable without the sticky bit — {$fails}. `chmod +t {$target}` (1775) or `chmod g-w {$target}`",
               'world' => "is world-writable — {$fails}. `chmod o-w {$target}`",
               default => "is group/world-writable without the sticky bit — {$fails}. `chmod go-w {$target}`",
            };
            $this->Logger->log(
               warning: "@\;{$prefix}{$name}: its ancestor {$ancestor} {$cause}.@\;"
            );
         }
      }

      // :
      return null;
   }

   /**
    * Verify a project-local storage root (and every ancestor up to `/`) before
    * `provision()` calls `decide()`: reject symlinks anywhere in the chain,
    * create a missing root only through `Context::prepare()`, and require an
    * existing root to be a plain directory owned by root or the runtime
    * identity without group/world write bits (`0022`) under trusted ancestors
    * without world-write (except sticky `/tmp`, `/var/tmp`, `/dev/shm`) or
    * non-sticky group-write.
    *
    * @param string $base Project-local storage root path (`Context::$root`).
    * @param int $UID Runtime user ID allowed to own an existing local root or ancestor.
    *
    * @return array{0:null|string,1:null|array{dev:int,ino:int,uid:int}} Refusal cause (or `null` when safe) and the verified `(dev, ino, uid)` of `$localBase`.
    */
   private function confirm (string $base, int $UID): array
   {
      $localBase = rtrim($base, DIRECTORY_SEPARATOR);
      if ($localBase === '') {
         return ['project storage root cannot be /', null];
      }

      // @ Single upward walk: refresh per-cursor stat cache, reject symlinks,
      //   and (when `$localBase` already exists) verify kind, owner and modes
      clearstatcache(true, DIRECTORY_SEPARATOR);
      $rootState = @lstat(DIRECTORY_SEPARATOR);
      $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;
      $localMissing = false;
      $localState = null;
      $sawRuntimeOwner = false;
      /** @var array<int,array{0:string,1:int}> $unverifiedRoot */
      $unverifiedRoot = [];
      // ! Every folder others may write to: named together, so one correction is enough
      $loose = [];
      $cursor = $localBase;
      while (true) {
         clearstatcache(true, $cursor);
         $state = @lstat($cursor);
         $isLocal = $cursor === $localBase;
         $label = $isLocal ? 'directory' : 'ancestor';
         if (is_array($state) && ((int) $state['mode'] & 0170000) === 0120000) {
            return [implode('; ', [...$loose, "{$label} {$cursor} is a symbolic link"]), null];
         }
         if ($isLocal === true) {
            if (is_array($state) === false) {
               $localMissing = true;
            }
            else {
               $localState = $state;
            }
         }
         if ($localMissing === false) {
            if (is_array($state) === false) {
               return [implode('; ', [...$loose, "{$label} {$cursor} could not be inspected"]), null];
            }
            $mode = (int) $state['mode'];
            $type = $mode & 0170000;
            if ($type !== 0040000) {
               return [implode('; ', [...$loose, "{$label} {$cursor} is not a directory"]), null];
            }
            $owner = (int) $state['uid'];
            if (in_array($owner, [0, $rootUID, $UID], true) === false) {
               $loose[] = "{$label} {$cursor} is owned by uid {$owner} (expected root or {$this->user})";
            }
            if ($UID !== 0 && $owner === $UID) {
               $sawRuntimeOwner = true;
            }
            $world = ($mode & 0o002) !== 0;
            $group = ($mode & 0o020) !== 0;
            $sticky = ($mode & 0o1000) !== 0;
            $isStickyTemp = $isLocal === false
               && $sticky
               && in_array($cursor, ['/tmp', '/var/tmp', '/dev/shm'], true);
            if (
               $isLocal
                  ? $world || $group
                  : ($world && $isStickyTemp === false) || ($group && $sticky === false)
            ) {
               $loose[] = Context::describe($label, $cursor, $mode, stickyGroup: $isLocal === false);
            }
            if (
               $rootUID !== 0
               && $owner === $rootUID
               && $owner !== $UID
               && $cursor !== DIRECTORY_SEPARATOR
               && $isStickyTemp === false
            ) {
               $unverifiedRoot[] = [$cursor, $mode];
            }
         }

         if ($cursor === DIRECTORY_SEPARATOR) {
            break;
         }
         $parent = dirname($cursor);
         if ($parent === $cursor) {
            break;
         }
         $cursor = $parent;
      }

      // ?:
      if ($loose !== []) {
         return [implode('; ', $loose), null];
      }

      // ?: Absent local root — create and validate through Context::prepare()
      if ($localMissing === true) {
         if (Context::prepare($base) !== true) {
            return [
               Context::$reason !== ''
                  ? Context::$reason
                  : "project storage root {$localBase} could not be prepared safely",
               null,
            ];
         }
         clearstatcache(true, $localBase);
         $localState = @lstat($localBase);
         if (
            is_link($localBase) === true
            || is_array($localState) === false
            || ((int) $localState['mode'] & 0170000) !== 0040000
         ) {
            return ["project storage root {$localBase} could not be inspected", null];
         }

         return [
            null,
            [
               'dev' => (int) $localState['dev'],
               'ino' => (int) $localState['ino'],
               'uid' => (int) $localState['uid'],
            ],
         ];
      }

      // ?: Non-zero rootUID on existing non-sticky entries: verify it is truly
      //    unmapped host-root (delegate to Context::prepare() when no entry is
      //    owned by the runtime UID; otherwise verify each entry directly)
      if ($unverifiedRoot !== []) {
         if ($sawRuntimeOwner === false) {
            if (Context::prepare($base, create: false) !== true) {
               return [
                  Context::$reason !== ''
                     ? Context::$reason
                     : "project storage root {$localBase} could not be prepared safely",
                  null,
               ];
            }
         }
         else {
            foreach ($unverifiedRoot as [$path, $mode]) {
               if ($this->trust($path, $mode, $rootUID) === false) {
                  $label = $path === $localBase ? 'directory' : 'ancestor';

                  return ["{$label} {$path} is owned by uid {$rootUID} (expected root or {$this->user})", null];
               }
            }
         }
         clearstatcache(true, $localBase);
         $refreshed = @lstat($localBase);
         if (
            is_link($localBase) === true
            || is_array($refreshed) === false
            || is_array($localState) === false
            || ((int) $refreshed['mode'] & 0170000) !== 0040000
            || ((int) $refreshed['mode'] & 0o022) !== 0
            || (int) $refreshed['uid'] !== (int) $localState['uid']
            || (int) $refreshed['dev'] !== (int) $localState['dev']
            || (int) $refreshed['ino'] !== (int) $localState['ino']
         ) {
            return ["project storage root {$localBase} changed during verification", null];
         }
         $localState = $refreshed;
      }

      if (is_array($localState) === false) {
         return ["project storage root {$localBase} could not be inspected", null];
      }

      // :
      return [
         null,
         [
            'dev' => (int) $localState['dev'],
            'ino' => (int) $localState['ino'],
            'uid' => (int) $localState['uid'],
         ],
      ];
   }

   /**
    * Verify that an existing non-sticky directory carrying a non-zero root UID
    * inside a user namespace is truly unmapped host-root rather than a mapped
    * user (matching `Context::trust()`).
    */
   private function trust (string $cursor, int $cursorMode, int $rootUID): bool
   {
      $uidMap = @file_get_contents('/proc/self/uid_map');
      if (is_string($uidMap) === false || trim($uidMap) === '') {
         return false;
      }

      $mapped = false;
      foreach (explode("\n", $uidMap) as $line) {
         $line = trim($line);
         if ($line === '') {
            continue;
         }
         if (preg_match('/^(\d+)\s+(\d+)\s+(\d+)$/', $line, $parts) !== 1) {
            return false;
         }
         $inside = (int) $parts[1];
         $length = (int) $parts[3];
         if ($length > 0 && $rootUID >= $inside && ($rootUID - $inside) < $length) {
            $mapped = true;

            break;
         }
      }
      if ($mapped === false) {
         return true;
      }

      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      if ($EUID !== 0) {
         return false;
      }
      $status = @file_get_contents('/proc/self/status');
      if (
         is_string($status) === false
         || preg_match('/^CapEff:\s*([0-9a-fA-F]+)$/m', $status, $cap) !== 1
      ) {
         return false;
      }
      if (((int) hexdec(substr($cap[1], -1)) & 0x2) === 0) {
         return false;
      }
      if (($cursorMode & 0o002) !== 0) {
         return false;
      }
      clearstatcache(true, $cursor);

      return is_writable($cursor) === false;
   }

   /**
    * Find the first ancestor of a worker directory that another identity
    * could replace — the rule the session store applies to its own path
    * (`Session\Handlers\Cache::secure()`): a plain directory owned by root
    * (uid 0, or the owner of `/`) or by the runtime identity, and not
    * group/world-writable unless it carries the sticky bit.
    *
    * @param string $path The worker directory.
    * @param int $UID The runtime identity.
    * @param bool $links Whether a link of root's or the runtime identity's is walked through — and then where it leads — (the cache trees: their storage root is resolved) instead of refused (the session store).
    *
    * @return null|array{0:string,1:string} The offending ancestor and why (`link`, `kind`, `owner`, `group`, `world` or `mode`), or `null` when every one is safe.
    */
   private function inspect (string $path, int $UID, bool $links = false): null|array
   {
      // ! Root is uid 0 — and whoever owns `/` (a user namespace shows the
      //   host's root as an overflow uid there)
      $rootState = @lstat(DIRECTORY_SEPARATOR);
      $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;

      // @@
      $ancestor = dirname(rtrim($path, DIRECTORY_SEPARATOR));
      while (true) {
         $state = @lstat($ancestor);
         $type = is_array($state) ? (int) $state['mode'] & 0170000 : 0;
         $mode = is_array($state) ? (int) $state['mode'] : 0;
         // ?:
         if ($type === 0120000 && $links === false) {
            return [$ancestor, 'link'];
         }
         if (is_array($state) === false || ($type !== 0040000 && $type !== 0120000)) {
            return [$ancestor, 'kind'];
         }
         if (in_array((int) $state['uid'], [0, $rootUID, $UID], true) === false) {
            return [$ancestor, 'owner'];
         }
         if ($type === 0040000 && ($mode & 0o022) !== 0 && ($mode & 0o1000) === 0) {
            $kind = match (true) {
               ($mode & 0o002) !== 0 && ($mode & 0o020) !== 0 => 'mode',
               ($mode & 0o002) !== 0 => 'world',
               default => 'group',
            };

            return [$ancestor, $kind];
         }

         $parent = dirname($ancestor);
         if ($parent === $ancestor) {
            break;
         }
         $ancestor = $parent;
      }

      // ?: A link walked through: where it leads is held to the same rule —
      //    the chain Config::locate() resolves and then trusts
      $written = dirname(rtrim($path, DIRECTORY_SEPARATOR));
      $resolved = $links ? realpath($written) : false;
      if ($resolved !== false && $resolved !== $written) {
         return $this->inspect($resolved . DIRECTORY_SEPARATOR . basename($path), $UID);
      }

      // :
      return null;
   }

   /**
    * Resolve the active storage root directory (`Context::$root` when a
    * project-local root is bound, otherwise `BOOTGLY_STORAGE_DIR`).
    */
   private function base (): string
   {
      return Context::$project !== '' && Context::$root !== ''
         ? Context::$root
         : BOOTGLY_STORAGE_DIR;
   }

   /**
    * Resolve the display prefix for storage diagnostics and refusals.
    */
   private function prefix (): string
   {
      return Context::$project !== '' && Context::$root !== ''
         ? Context::$root
         : 'storage/';
   }

   /**
    * Scope a relative storage directory name to the active project subtree
    * (`projects/<scope>/<name>`) when using kit-level storage, or keep it
    * as-is when unmounted or backed by a project-local `Context::$root`.
    */
   private function qualify (string $name): string
   {
      $project = Context::$project;
      if ($project === '' || Context::$root !== '') {
         return $name;
      }
      $prefix = "projects/{$project}/";

      return str_starts_with($name, $prefix) ? $name : "{$prefix}{$name}";
   }

   /**
    * Decide one directory under the storage root for the runtime identity —
    * create it when absent and hand over what this launch created, by inode.
    *
    * A nested name (`temp/files/downloaded`) is reached through its ancestors
    * first, by inode (see reach()): the ones absent are made root's and
    * traversable, and the directory itself is then decided from inside its
    * parent — a directory nobody but root may write.
    *
    * @param string $name The directory under the storage root.
    * @param int $mode The mode it is created with when absent.
    * @param int $UID The runtime identity.
    * @param int $GID Its group.
    * @param null|array{dev:int,ino:int,uid:int} $pinned Verified device/inode/owner of a project-local storage root (`Context::$root`).
    *
    * @return null|string What keeps the directory from being the runtime identity's, or `null` when it is.
    */
   private function decide (string $name, int $mode, int $UID, int $GID, null|array $pinned = null): null|string
   {
      $name = $this->qualify($name);
      $base = $this->base();
      $directory = $base . $name;

      // ? A nested directory: decided from inside its parent, entered by inode
      $parents = explode('/', $name);
      $leaf = array_pop($parents);
      if ($pinned === null && Context::$project !== '' && Context::$root !== '') {
         [$localCause, $pinned] = $this->confirm($base, $UID);
         if ($localCause !== null || $pinned === null) {
            $prefix = $this->prefix();
            $reason = $localCause ?? "project storage root could not be verified";

            return "{$prefix}{$name} could not be created safely ({$reason}).";
         }
      }
      if ($parents === []) {
         if ($pinned === null) {
            return $this->assign($directory, $name, $mode, $UID, $GID);
         }
         // ! A launcher whose working directory is gone comes back to `/`
         $previous = getcwd();
         $localBase = rtrim($base, DIRECTORY_SEPARATOR);
         $prefix = $this->prefix();
         if (@chdir($base) === false) {
            return "{$prefix}{$name} could not be created: is the storage directory there?";
         }
         try {
            clearstatcache(true);
            $here = @lstat('.');
            if (
               is_link($localBase) === true
               || is_array($here) === false
               || ((int) $here['mode'] & 0170000) !== 0040000
               || ((int) $here['mode'] & 0o022) !== 0
               || (int) $here['uid'] !== $pinned['uid']
               || (int) $here['dev'] !== $pinned['dev']
               || (int) $here['ino'] !== $pinned['ino']
            ) {
               return "{$prefix}{$name} was not handed to {$this->user}: project storage root {$localBase} changed during provisioning.";
            }
            if ($UID !== 0 && (int) $here['uid'] === $UID) {
               clearstatcache(true, $leaf);
               $existing = @lstat($leaf);
               if (is_array($existing) === false) {
                  return "{$prefix}{$name} could not be created safely: project storage root {$localBase} is owned by {$this->user}; create {$prefix}{$name} as {$this->user} before starting.";
               }
               $existingKind = (int) $existing['mode'] & 0170000;
               if ($existingKind === 0120000) {
                  return "{$prefix}{$name} is a link and was left as found: its target must be writable by {$this->user}.";
               }
               if ($existingKind !== 0040000) {
                  return "{$prefix}{$name} was not handed to {$this->user}: not a plain directory.";
               }
               if ((int) $existing['uid'] !== $UID) {
                  return "{$prefix}{$name} is not {$this->user}'s and was left as found: make it {$this->user}'s yourself.";
               }

               return null;
            }

            // :
            return $this->assign($leaf, $name, $mode, $UID, $GID);
         }
         finally {
            // ! Back where the launcher was — by name, the only way there is
            if ($previous === false || @chdir($previous) === false) {
               @chdir('/');
            }
         }
      }
      // ! A launcher whose working directory is gone comes back to `/`
      $previous = getcwd();
      try {
         $reached = $this->reach($parents, $leaf, $UID, $GID, $pinned);

         // :
         return $reached === true
            ? $this->assign($leaf, $name, $mode, $UID, $GID)
            : $reached;
      }
      finally {
         // ! Back where the launcher was — by name, the only way there is
         if ($previous === false || @chdir($previous) === false) {
            @chdir('/');
         }
      }
   }

   /**
    * Enter, by inode, the ancestors of a nested directory under the storage
    * root — making the absent ones — and stay inside its parent.
    *
    * Root makes a name only inside a directory nobody else may write (the
    * storage root aside: the deployment's, as for every directory decide()
    * makes): each ancestor is entered with `chdir()` and proven to be the
    * inode just examined, so a name swapped in between leads nowhere. One the
    * runtime identity already owns ends the walk: root makes nothing below it
    * — the workers make the rest themselves — and only checks, without
    * writing, that what exists further down is that identity's too.
    *
    * @param array<int,string> $parents The ancestors under the storage root, outermost first.
    * @param string $leaf The directory itself.
    * @param int $UID The runtime identity.
    * @param int $GID Its group.
    * @param null|array{dev:int,ino:int,uid:int} $pinned Verified device/inode/owner of a project-local storage root (`Context::$root`).
    *
    * @return true|null|string `true` once inside the parent; `null` when the runtime identity owns an ancestor (nothing for root to do); otherwise why the directory cannot be the runtime identity's.
    */
   private function reach (array $parents, string $leaf, int $UID, int $GID, null|array $pinned = null): true|null|string
   {
      $local = Context::$project !== '' && Context::$root !== '';
      $base = $this->base();
      $prefix = $this->prefix();
      $name = implode('/', [...$parents, $leaf]);
      if (@chdir($base) === false) {
         return "{$prefix}{$name} could not be created: is the storage directory there?";
      }
      clearstatcache(true);
      $storageEntry = @lstat('.');
      if ($pinned !== null) {
         $localBase = rtrim($base, DIRECTORY_SEPARATOR);
         if (
            is_link($localBase) === true
            || is_array($storageEntry) === false
            || ((int) $storageEntry['mode'] & 0170000) !== 0040000
            || ((int) $storageEntry['mode'] & 0o022) !== 0
            || (int) $storageEntry['uid'] !== $pinned['uid']
            || (int) $storageEntry['dev'] !== $pinned['dev']
            || (int) $storageEntry['ino'] !== $pinned['ino']
         ) {
            return "{$prefix}{$name} was not handed to {$this->user}: project storage root {$localBase} changed during provisioning.";
         }
         if ($UID !== 0 && (int) $storageEntry['uid'] === $UID) {
            $below = '';
            foreach ([...$parents, $leaf] as $next) {
               $below = $below === '' ? $next : "{$below}/{$next}";
               clearstatcache(true, $below);
               $found = @lstat($below);
               if ($found === false) {
                  return "{$prefix}{$name} could not be created safely: project storage root {$localBase} is owned by {$this->user}; create {$prefix}{$name} as {$this->user} before starting.";
               }
               $foundKind = (int) $found['mode'] & 0170000;
               if ($foundKind === 0120000) {
                  return "{$prefix}{$below} is a link and was left as found: its target must be writable by {$this->user}.";
               }
               if ($foundKind !== 0040000) {
                  return "{$prefix}{$below} was not handed to {$this->user}: not a plain directory.";
               }
               if ((int) $found['uid'] !== $UID) {
                  return "{$prefix}{$below} is not {$this->user}'s and was left as found: make it {$this->user}'s yourself.";
               }
            }

            return null;
         }
      }
      $storagePerms = is_array($storageEntry) ? ((int) $storageEntry['mode'] & 0o7777) : 0;
      $stickyStorage = ($storagePerms & 0o020) !== 0
         && ($storagePerms & 0o1000) !== 0
         && ($storagePerms & 0o002) === 0;
      // ! Whether the runtime identity may enter a directory it does not own:
      //   as the kernel decides — group-execute when it is in the directory's
      //   group (its own, or one it is a member of), other-execute otherwise
      $member = [];
      $traversable = function (array $entry) use ($GID, &$member): bool {
         $group = (int) $entry['gid'];
         if ($group !== $GID && isSet($member[$group]) === false) {
            $info = posix_getgrgid($group);
            $member[$group] = is_array($info) && in_array($this->user, $info['members'], true);
         }
         $bit = $group === $GID || $member[$group] ? 0o010 : 0o001;

         return ((int) $entry['mode'] & $bit) !== 0;
      };

      // @@
      $walked = '';
      foreach ($parents as $index => $segment) {
         $walked = $walked === '' ? $segment : "{$walked}/{$segment}";
         $path = $base . $walked;

         $entry = @lstat($segment);
         $created = false;
         $stickyProjectContainer = $local === false && $walked === 'projects' && $stickyStorage === true;
         $createdMode = $stickyProjectContainer === true ? 0o1775 : 0o755;
         if ($entry === false) {
            // ! Root's, traversable atomically even under umask(0077): made
            //   only where nobody else may write; `storage/projects` inherits
            //   sticky group-write (`01775`) on shared-group kits
            $previousMask = umask($stickyProjectContainer === true ? 0o002 : 0o022);
            try {
               $created = @mkdir($segment, $createdMode);
            }
            finally {
               umask($previousMask);
            }
            // @phpstan-ignore function.impossibleType (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
            $entry = @lstat($segment);
         }
         if ($entry === false) {
            return "{$prefix}{$walked} could not be created: {$prefix}{$name} is made below it.";
         }
         $kind = (int) $entry['mode'] & 0170000;
         $permissions = (int) $entry['mode'] & 0o7777;
         if ($kind === 0120000) {
            return "{$prefix}{$walked} is a link: {$prefix}{$name} is reached only through plain directories, and root follows no link to make it. Replace the link with a directory before starting.";
         }
         if ($kind !== 0040000) {
            return "{$prefix}{$walked} is not a plain directory: {$prefix}{$name} is made below it.";
         }

         // ?: The runtime identity's from here: root makes nothing below it,
         //    and what that identity keeps there — a link it planted included —
         //    is its own business, written with its own authority. Only an
         //    entry of somebody else's, which its workers could not use, is
         //    refused — checked by name, without a write: the workers make
         //    the rest
         if ($created === false && (int) $entry['uid'] === $UID) {
            $below = $walked;
            foreach ([...array_slice($parents, $index + 1), $leaf] as $next) {
               $below = "{$below}/{$next}";
               $found = @lstat($base . $below);
               if ($found === false) {
                  break;
               }
               if ((int) $found['uid'] !== $UID) {
                  return "{$prefix}{$below} is not {$this->user}'s and was left as found: make it {$this->user}'s yourself.";
               }
               // ? A link or a file of its own: nothing below it is looked at
               //   (a name past a link would be resolved through it)
               if (((int) $found['mode'] & 0170000) !== 0040000) {
                  break;
               }
            }

            return null;
         }
         // ?: Another identity's, or open to others — a host account's
         //    bind-mounted tree, typically: a name made below it could be
         //    swapped for a link before it is handed over, so root makes
         //    nothing there. A root-owned sticky group-writable (non-world-
         //    writable) `storage/projects` container is safe to descend into
         //    because the sticky bit prevents non-owners from replacing root's
         //    entries. Said, not refused: everything else still works
         $stickyProjects = $local === false
            && $walked === 'projects'
            && (int) $entry['uid'] === 0
            && ($permissions & 0o002) === 0
            && ($permissions & 0o1000) !== 0;
         if ($created === false && $stickyProjects === false && ((int) $entry['uid'] !== 0 || ($permissions & 0o022) !== 0)) {
            // ? The directory already the runtime identity's — a plain one,
            //   given by hand — and every directory on the way there one its
            //   workers can enter (plain directories, looked at by name,
            //   outermost first):
            //   nothing for root to make, nothing to say here
            $target = @lstat($base . $name);
            if (
               is_array($target)
               && (int) $target['uid'] === $UID
               && ((int) $target['mode'] & 0170000) === 0040000
            ) {
               $reachable = true;
               $step = $walked;
               foreach ([null, ...array_slice($parents, $index + 1)] as $next) {
                  $step = $next === null ? $step : "{$step}/{$next}";
                  $state = @lstat($base . $step);
                  if (
                     $state === false
                     || ((int) $state['mode'] & 0170000) !== 0040000
                     || ((int) $state['uid'] === $UID ? ((int) $state['mode'] & 0o100) === 0 : $traversable($state) === false)
                  ) {
                     $reachable = false;
                     break;
                  }
               }
               if ($reachable) {
                  return null;
               }
            }
            $projectRootSegment = $local === false && $index === 1 && ($parents[0] ?? null) === 'projects';
            $owned = (int) $entry['uid'] !== 0 && ($local || ($walked !== 'projects' && $projectRootSegment === false));
            if (isSet($this->ancestors["{$name}:{$path}"]) === false) {
               $this->ancestors["{$name}:{$path}"] = $owned;
               $found = decoct($permissions);
               $target = Context::quote($path);
               // ! Another account's tree is given away; a shared directory of
               //   root's, the shared multi-project `storage/projects`
               //   container, or a project root `storage/projects/<scope>` is
               //   never handed recursively to one runtime user
               if ($local === false && $walked === 'projects') {
                  $projectRoot = isSet($parents[1])
                     ? $base . "projects/{$parents[1]}"
                     : null;
                  $keepRoot = $projectRoot !== null
                     ? ", keeping `{$projectRoot}` root-owned (`0755`),"
                     : '';
                  $remedy = (int) $entry['uid'] !== 0
                     ? "it belongs to root with traversable permissions (`chown root: {$target}` and `chmod 755 {$target}`, or `chmod 1775 {$target}` for shared-group kits) and{$keepRoot} only {$prefix}{$name} is made {$this->user}'s"
                     : "it is closed to others (`chmod 755 {$target}`, or `chmod 1775 {$target}` for shared-group kits) and{$keepRoot} only {$prefix}{$name} is made {$this->user}'s by hand";
               }
               elseif ($projectRootSegment) {
                  $remedy = (int) $entry['uid'] !== 0
                     ? "it belongs to root with traversable permissions (`chown root: {$target}` and `chmod 755 {$target}`) and only {$prefix}{$name} is made {$this->user}'s"
                     : "it is closed to others (`chmod 755 {$target}`) and only {$prefix}{$name} is made {$this->user}'s by hand";
               }
               else {
                  $remedy = $owned
                     ? "it is {$this->user}'s: `chown -R {$this->user}: {$target}`"
                     : "it is closed to others (`chmod go-w {$target}`) or {$prefix}{$name} is made {$this->user}'s by hand, with every directory above it one {$this->user} can enter";
               }
               $this->Logger->log(
                  warning: "@\;{$prefix}{$walked} ({$found}) is neither root's and closed to others nor {$this->user}'s: root makes nothing below it, so the workers cannot write {$prefix}{$name} until {$remedy}.@\;"
               );
            }

            return null;
         }
         // ? Root's, but the runtime identity could never reach what is below:
         //   every such ancestor, and the directory itself when it is not the
         //   runtime identity's, in one remedy
         if ($created === false && $traversable($entry) === false) {
            $closed = [Context::quote($path)];
            $below = $walked;
            foreach (array_slice($parents, $index + 1) as $next) {
               $below = "{$below}/{$next}";
               $deeper = @lstat($base . $below);
               if ($deeper === false || ((int) $deeper['mode'] & 0170000) !== 0040000) {
                  break;
               }
               if ((int) $deeper['uid'] === 0 && $traversable($deeper) === false) {
                  $closed[] = Context::quote($base . $below);
               }
            }
            $chmod = implode(' ', $closed);
            $own = '';
            $target = $base . implode('/', $parents) . "/{$leaf}";
            $found = @lstat($target);
            if (is_array($found) && (int) $found['uid'] !== $UID) {
               $own = " and `chown -R {$this->user}: " . Context::quote($target) . '`';
            }
            $modes = decoct($permissions);

            return "{$prefix}{$walked} ({$modes}) cannot be entered by {$this->user}, who writes into {$prefix}{$name}: `chmod 755 {$chmod}`{$own} before starting.";
         }

         // @ Entered by inode — never a name that came to resolve elsewhere
         if (@chdir($segment) === false) {
            return "{$prefix}{$name} was not handed to {$this->user}: {$prefix}{$walked} could not be entered as decided.";
         }
         clearstatcache(true);
         $here = @lstat('.');
         if (is_array($here) === false || $here['dev'] !== $entry['dev'] || $here['ino'] !== $entry['ino']) {
            return "{$prefix}{$name} was not handed to {$this->user}: {$prefix}{$walked} could not be entered as decided.";
         }
         if ($created) {
            // ! Already born root-owned with the exact target mode (ignoring
            //   kernel-inherited S_ISGID 0o2000 while still checking rwx,
            //   sticky 0o1000 and S_ISUID 0o4000): no widening is needed, so a
            //   concurrent cold boot populating a sibling project under it
            //   never trips a post-mkdir emptiness check.
            if (
               (int) $here['uid'] !== 0
               || ((int) $here['mode'] & 0o5777) !== $createdMode
            ) {
               // ? Widening or fixing mode (e.g. Linux mkdir stripping 01000
               //   on sticky `storage/projects`): still root's and empty, or
               //   the name was swapped for a directory of somebody's choosing
               //   before it was read — the rule cede() applies to what it
               //   hands over
               $listing = (int) $here['uid'] === 0 ? @opendir('.') : false;
               $empty = $listing !== false;
               while ($listing !== false && ($entryName = readdir($listing)) !== false) {
                  if ($entryName !== '.' && $entryName !== '..') {
                     $empty = false;

                     break;
                  }
               }
               if ($listing !== false) {
                  closedir($listing);
               }
               if ($empty === false) {
                  return "{$prefix}{$name} was not handed to {$this->user}: {$prefix}{$walked} could not be entered as decided.";
               }
               // ! Traversable whatever the umask — by inode (preserving sticky
               //   group-write for `storage/projects` on shared-group kits and
               //   any kernel-inherited setgid bit)
               if (@chmod('.', (((int) $here['mode']) & 0o2000) | $createdMode) === false) {
                  return "{$prefix}{$walked} could not be made traversable for {$this->user}: {$prefix}{$name} is made below it.";
               }
            }
         }
      }

      // :
      return true;
   }

   /**
    * Decide one directory — the storage root's, or inside the parent reach()
    * entered — for the runtime identity.
    *
    * @param string $directory The directory: an absolute path, or relative to the current working directory.
    * @param string $name The directory under the storage root, as said in a refusal.
    * @param int $mode The mode it is created with when absent.
    * @param int $UID The runtime identity.
    * @param int $GID Its group.
    *
    * @return null|string What keeps the directory from being the runtime identity's, or `null` when it is.
    */
   private function assign (string $directory, string $name, int $mode, int $UID, int $GID): null|string
   {
      $prefix = $this->prefix();
      // ! Inside the parent reach() entered: its inode, so a failed handover
      //   removes only from there (cede() comes back to it by name)
      $parent = $directory[0] === '/' ? null : @lstat('.');
      $entry = @lstat($directory);
      $created = false;
      if ($entry === false) {
         // ! Only the one directory — an ancestor root created would stay
         //   root's, unreported, and the storage root is the deployment's
         $created = @mkdir($directory, $mode);
         // @phpstan-ignore function.impossibleType (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
         $entry = @lstat($directory);
      }

      if ($entry === false) {
         // ?: Nothing there and nothing could be made there — the storage
         //    root itself is missing
         return "{$prefix}{$name} could not be created: is the storage directory there?";
      }
      if (((int) $entry['mode'] & 0170000) === 0120000) {
         // ?: A link where the directory should be: root follows nothing and
         //    hands nothing over — whoever created the link chose where the
         //    runtime identity writes, and its target must already be writable
         //    by that identity. A link to a directory of root's would otherwise
         //    let the runtime identity pick which directory of root's changes
         //    hands, through any component it controls along the way.
         return "{$prefix}{$name} is a link and was left as found: its target must be writable by {$this->user}.";
      }
      if (((int) $entry['mode'] & 0170000) !== 0040000) {
         // ?: An inode of another kind where the directory should be: root
         //    touches nothing under it
         return "{$prefix}{$name} was not handed to {$this->user}: not a plain directory.";
      }
      if ($created === false) {
         // ?: Already the runtime identity's: used as is — never chowned again
         //    (a root that may not chown it, an NFS root_squash, keeps working)
         if ((int) $entry['uid'] === $UID) {
            return null;
         }

         // ?: A directory this launch did not create and that is not the
         //    runtime identity's — root's from before, or anybody else's: of
         //    unknown provenance. The runtime identity may own the name it
         //    sits under and can rename any tree onto it, so it is left as found
         return "{$prefix}{$name} is not {$this->user}'s and was left as found: make it {$this->user}'s yourself.";
      }
      if ($this->cede($directory, (int) $entry['dev'], (int) $entry['ino'], $UID, $GID, $created) === false) {
         // ?: The name came to resolve elsewhere between the decision and the
         //    handover: nothing changed hands. What this launch created goes
         //    again — removed
         //    only while empty — so the next launch never blames the operator
         //    for a root-owned directory the framework made, and only from
         //    the parent it was made in
         clearstatcache(true);
         $here = $parent === null ? null : @lstat('.');
         if (
            $parent === null
            || (is_array($parent) && is_array($here) && $here['dev'] === $parent['dev'] && $here['ino'] === $parent['ino'])
         ) {
            @rmdir($directory);
         }

         return "{$prefix}{$name} was not handed to {$this->user}: it could not be entered as decided.";
      }

      // :
      return null;
   }

   /**
    * Let the fallback yield to the sinks registered since store() decided.
    *
    * store() decides at configure(), and a platform shell registers its own
    * sinks after that — the Web App pushes a File sink at the fallback's very
    * path between configure() and start(). Those are the configuration
    * store() could not see: the fallback and its notice give way to whatever
    * was pushed beside it — beside the hold, on a root launch, where the
    * newcomers are withheld in the fallback's place, never live as root.
    * Called by store() at start(), before its first record, and by settle(),
    * before the withheld sinks are installed. A project that configured its
    * own sinks has no fallback, and keeps them all. `Logger::$Sinks` is
    * replaced, never mutated: read the static, do not cache the collection.
    */
   private function retire (): void
   {
      // ? No fallback in place
      if ($this->Fallback === null) {
         return;
      }
      // ? Nothing registered beside the fallback — or beside the hold
      $Hold = MemoryHandler::hold();
      $Installed = [];
      foreach (Logger::$Sinks->Handlers ?? [] as $Handler) {
         if ($Handler !== $this->Fallback && $Handler !== $Hold) {
            $Installed[] = $Handler;
         }
      }
      if ($Installed === []) {
         return;
      }

      // @ The fallback and its notice give way — what the launch found wrong
      //   with the storage is still said
      $this->Fallback = null;
      $this->notice = $this->issue;
      $Sinks = new Handlers;
      foreach ($Installed as $Handler) {
         $Sinks->push($Handler);
      }
      // ? Installed at configure(): the newcomers are the live sinks now
      if ($this->Sinks === null) {
         Logger::$Sinks = $Sinks;

         return;
      }
      // @ Withheld from root: the newcomers take the fallback's place in the
      //   hold — withheld like it, never live as root — and only the hold stays
      $this->Sinks = $Sinks;
      if ($Hold !== null) {
         MemoryHandler::hold($Hold, $Sinks->Handlers);
         Logger::$Sinks = new Handlers;
         Logger::$Sinks->push($Hold);
      }
   }

   /**
    * Keep the hold a detached master inherited from its launcher.
    *
    * A fork starts with an empty hold — a worker must never replay what the
    * master will — but the daemon master is itself forked from the launcher
    * that ran store(), and nobody else will persist what the launcher held
    * (`Starting Server…`): called right after detach(), before any record.
    */
   protected function inherit (): void
   {
      // ! The hold only — by identity: a Memory handler of the project's own
      //   in the sinks starts empty in the master like in any other fork
      MemoryHandler::hold()?->adopt();
   }

   /**
    * Install the sinks store() withheld — now, as the runtime identity.
    *
    * Called right after `posix_setuid()` by every process that demotes: the
    * master and each worker install their own, since the static never crosses
    * a fork after this point, write the fallback notice (the master only) and
    * replay what THIS process held while it still ran as root — a forked
    * worker holds nothing of its parent's. The file is therefore created by
    * the owner that keeps it, and never chown()ed.
    */
   protected function settle (): void
   {
      // ! The fallback yields to whatever was registered beside the hold since —
      //   retire() may replace the withheld set, so it is read after
      $this->retire();
      $Sinks = $this->Sinks;
      if ($Sinks === null) {
         // ? Foreground root launch that demoted with no global sinks:
         //   store() deferred the storage check until running as the runtime identity
         if (
            $this->issue === null
            && $this->Process->level === 'master'
            && Context::prepare(create: false) === false
         ) {
            $reason = Context::$reason;
            $this->issue = "{$this->prefix()} is refused, and no session or upload is kept there: {$reason}@.;";
            $this->Logger->log(notice: $this->issue);
         }

         return;
      }

      // ! Whatever was pushed beside the hold since store() rides along —
      //   the hold itself, known by identity, does not
      $Hold = MemoryHandler::hold();
      foreach (Logger::$Sinks->Handlers ?? [] as $Handler) {
         if ($Handler !== $Hold && in_array($Handler, $Sinks->Handlers, true) === false) {
            $Sinks->push($Handler);
         }
      }
      Logger::$Sinks = $Sinks;
      $this->Sinks = null;

      // @ The fallback notice: the master's first record, before anything it held
      if ($this->notice !== null && $this->Process->level === 'master') {
         $this->Logger->log(notice: $this->notice);
      }
      $this->notice = null;

      // @ The hold, if this process still carries one, is replayed and released
      if ($Hold !== null) {
         $Hold->replay(...$Sinks->Handlers);
         MemoryHandler::release();
      }
   }

   /**
    * Hand the directory root decided on to the runtime identity — as the
    * inode it decided on, never as a name.
    *
    * The name `storage/logs` lives in a directory the runtime identity may
    * own (the kit lays `storage/` down as the deploy user), so a pathname is
    * theirs to swap at any moment — and a rename inside the same parent
    * needs no permission on what is renamed, so any tree of root's can be
    * put under that name — even between the `mkdir` and the `lstat` that
    * decides. Root therefore gives away only what it created in this very
    * launch: it enters the directory once, proves `.` is the inode it decided
    * on and, when it just created it, that `.` is still the EMPTY directory
    * `mkdir` returned — a tree swapped in under the name is never empty —
    * then hands `.` over. Nothing under it is walked or touched.
    *
    * @param string $directory The pathname to enter.
    * @param int $dev The device of the inode the caller decided on.
    * @param int $ino Its inode number.
    * @param int $UID
    * @param int $GID
    * @param bool $fresh Whether this launch created the directory — it must then still be empty.
    *
    * @return bool Whether the directory changed hands.
    */
   private function cede (string $directory, int $dev, int $ino, int $UID, int $GID, bool $fresh): bool
   {
      // ! A launcher whose working directory is gone comes back to `/`
      $previous = getcwd();
      if (@chdir($directory) === false) {
         return false;
      }
      try {
         // ? The inode entered must be the one decided on — never a name
         //   that came to resolve elsewhere in between
         clearstatcache(true);
         $here = @lstat('.');
         if (is_array($here) === false || (int) $here['dev'] !== $dev || (int) $here['ino'] !== $ino) {
            return false;
         }
         // ? Created by this launch: still empty, or the name was swapped
         //   for a tree of somebody's choosing before the decision was read.
         //   Read entry by entry — a swapped-in tree may be huge — and stop
         //   at the first one beyond `.` and `..`
         if ($fresh) {
            $listing = @opendir('.');
            if ($listing === false) {
               return false;
            }
            $empty = true;
            while (($name = readdir($listing)) !== false) {
               if ($name !== '.' && $name !== '..') {
                  $empty = false;

                  break;
               }
            }
            closedir($listing);
            if ($empty === false) {
               return false;
            }
         }

         // :
         return $this->hand('.', $UID, $GID, 0040000);
      }
      finally {
         // ! Back where the launcher was — by name, the only way there is —
         //   and never left inside what was just given away
         if ($previous === false || @chdir($previous) === false) {
            @chdir('/');
         }
      }
   }

   /**
    * Hand one inode root created — or already owns — to the runtime identity.
    *
    * `lstat` first, and the inode must be of the expected kind: `chown()`
    * FOLLOWS a symbolic link, so a link the runtime identity left at that
    * pathname would hand it the target instead. `lchown()`/`lchgrp()` act on
    * the link itself, and the closing `lstat` proves the same inode came out
    * the other side, owned by whom it should be.
    *
    * @param string $path
    * @param int $UID
    * @param int $GID
    * @param int $kind The `S_IFMT` bits the inode must carry — `0040000` a directory, `0140000` a socket.
    *
    * @return bool
    */
   protected function hand (string $path, int $UID, int $GID, int $kind): bool
   {
      $before = @lstat($path);
      if (is_array($before) === false || ((int) $before['mode'] & 0170000) !== $kind) {
         return false;
      }
      if (@lchown($path, $UID) === false || @lchgrp($path, $GID) === false) {
         return false;
      }
      $after = @lstat($path);

      // :
      // @phpstan-ignore function.alreadyNarrowedType (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
      return is_array($after)
         && $after['dev'] === $before['dev']
         && $after['ino'] === $before['ino']
         && ((int) $after['mode'] & 0170000) === $kind
         && (int) $after['uid'] === $UID
         && (int) $after['gid'] === $GID;
   }
}
