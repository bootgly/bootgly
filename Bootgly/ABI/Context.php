<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI;


use const BOOTGLY_STORAGE_DIR;
use const BOOTGLY_UPLOADS_DIR;
use const BOOTGLY_WORKING_DIR;
use const DIRECTORY_SEPARATOR;
use function addcslashes;
use function array_pop;
use function array_reverse;
use function chdir;
use function chmod;
use function clearstatcache;
use function count;
use function decoct;
use function defined;
use function dirname;
use function explode;
use function file_get_contents;
use function function_exists;
use function getcwd;
use function getenv;
use function hexdec;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_link;
use function is_string;
use function is_writable;
use function lstat;
use function ltrim;
use function mkdir;
use function posix_geteuid;
use function preg_match;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use function umask;
use InvalidArgumentException;


/**
 * Process-scoped project context for lower layers (`ABI` through `WPI`).
 *
 * Stamped once per process by `API\Projects\Project::mount()` via `bind()` so
 * lower layers can isolate per-project runtime state (storage, cache, uploads,
 * sessions, queues, schedule, SysV IPC and HMAC contexts) without ever
 * importing `API\Projects` or reading `BOOTGLY_PROJECT`.
 */
class Context
{
   // * Config
   /**
    * Whether an explicit `BOOTGLY_STORAGE_DIR` environment variable matching
    * the booted storage root overrides a project-local `$root` passed to
    * `bind()`.
    */
   public static bool $override = true;

   // * Metadata
   /**
    * Encoded active project slug (e.g. `Demo~HTTP_Server_CLI`), or `''` when
    * no project is mounted in this process.
    */
   public private(set) static string $project = '';
   /**
    * Normalized absolute project-local storage root (with trailing `/`), or `''`
    * when unmounted or using kit-level storage fallback.
    */
   public private(set) static string $root = '';
   /**
    * Human-readable reason explaining the most recent `prepare()` refusal, or
    * `''` when `prepare()` succeeded or returned `null`.
    */
   public private(set) static string $reason = '';
   /**
    * Initial working directory captured on first relative `BOOTGLY_STORAGE_DIR`
    * resolution so subsequent `chdir()` calls cannot drift the kit storage anchor.
    */
   private static null|string $anchor = null;


   /**
    * Bind the active project slug (and optional project-local storage root)
    * for this process (`''` clears both).
    *
    * Accepts the injective slug alphabet emitted by `Projects::encode()`
    * (ASCII unreserved characters `[A-Za-z0-9._~-]` plus valid `%XX` escapes)
    * and rejects dot-only names, path separators, colons, globs, whitespace
    * and control bytes. When `$root` is supplied it must be a non-empty
    * absolute POSIX path without NUL/control bytes, not `/`, and without `..`
    * traversal segments; it is stored normalized with a trailing `/`, unless
    * `BOOTGLY_STORAGE_DIR` was explicitly set in the process environment to
    * the active storage root (in which case mounted projects honor
    * `<BOOTGLY_STORAGE_DIR>/projects/<slug>/`).
    *
    * @throws InvalidArgumentException When `$project` or `$root` is invalid.
    */
   public static function bind (string $project, string $root = ''): void
   {
      // ! Anchor relative storage on first Context entry
      self::anchor();

      // ?: Empty string resets the context
      if ($project === '') {
         if ($root !== '') {
            $escaped = addcslashes($root, "\0..\37\177");
            throw new InvalidArgumentException("Project storage root requires a non-empty project slug: `{$escaped}`.");
         }
         self::$project = '';
         self::$root = '';

         return;
      }

      // ? Enforce a single safe path segment (no traversal, separators, globs,
      //   colons, whitespace, control bytes or malformed percent escapes)
      if (
         strlen($project) > 255
         || preg_match('/^(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2})+$/D', $project) !== 1
         || preg_match('/^\.+$/D', $project) === 1
      ) {
         $escaped = addcslashes($project, "\0..\37\177");
         throw new InvalidArgumentException("Invalid project context slug: `{$escaped}`.");
      }

      // ? Validate optional project-local storage root before mutating static state
      $normalizedRoot = '';
      if ($root !== '') {
         if (
            str_starts_with($root, '/') === false
            || preg_match('/[\x00-\x1f\x7f]/', $root) === 1
            || in_array('..', explode('/', $root), true) === true
         ) {
            $escaped = addcslashes($root, "\0..\37\177");
            throw new InvalidArgumentException("Invalid project storage root: `{$escaped}`.");
         }
         [$normalized] = self::normalize($root);
         if ($normalized === '' || $normalized === '/') {
            $escaped = addcslashes($root, "\0..\37\177");
            throw new InvalidArgumentException("Invalid project storage root: `{$escaped}`.");
         }
         $normalizedRoot = "{$normalized}/";

         // ?: When BOOTGLY_STORAGE_DIR came from the process environment, honor
         //    it for mounted projects too (`<BOOTGLY_STORAGE_DIR>/projects/<slug>/`)
         $envStorage = getenv('BOOTGLY_STORAGE_DIR');
         $trimmedEnv = is_string($envStorage) === true ? rtrim($envStorage, '/') : '';
         if (
            self::$override === true
            && defined('BOOTGLY_STORAGE_DIR') === true
            && $trimmedEnv !== ''
            && $trimmedEnv === rtrim(BOOTGLY_STORAGE_DIR, '/')
         ) {
            $normalizedRoot = '';
         }
      }

      // @
      self::$project = $project;
      self::$root = $normalizedRoot;
   }

   /**
    * Clear the active project context back to the unmounted (kit) scope.
    */
   public static function reset (): void
   {
      self::$project = '';
      self::$root = '';
      self::$reason = '';
   }

   /**
    * Anchor and return the initial working directory when `BOOTGLY_STORAGE_DIR`
    * is configured as a non-empty relative path, so subsequent `chdir()` calls
    * cannot drift relative storage resolution across subsystems.
    *
    * Returns `null` when `BOOTGLY_STORAGE_DIR` is undefined, empty, absolute,
    * or when `getcwd()` cannot be determined.
    */
   public static function anchor (): null|string
   {
      // ?
      if (defined('BOOTGLY_STORAGE_DIR') === false) {
         return null;
      }
      $rawStorage = DIRECTORY_SEPARATOR !== '/'
         ? str_replace(DIRECTORY_SEPARATOR, '/', BOOTGLY_STORAGE_DIR)
         : BOOTGLY_STORAGE_DIR;
      if (str_starts_with($rawStorage, '/') === true || rtrim($rawStorage, '/') === '') {
         return null;
      }

      // !
      if (self::$anchor === null) {
         $cwd = getcwd();
         if (is_string($cwd) === false) {
            return null;
         }
         self::$anchor = $cwd;
      }

      // :
      return self::$anchor;
   }

   /**
    * Resolve a storage path scoped to the active project when mounted, or to
    * the kit storage root (`BOOTGLY_STORAGE_DIR`) when unmounted.
    *
    * Returns `''` when `BOOTGLY_STORAGE_DIR` is not defined.
    */
   public static function locate (string $subpath = ''): string
   {
      $subpath = ltrim($subpath, '/');

      // ?: Mounted project with an explicit project-local storage root always wins
      if (self::$project !== '' && self::$root !== '') {
         return $subpath === '' ? self::$root : self::$root . $subpath;
      }

      // ?
      if (defined('BOOTGLY_STORAGE_DIR') === false) {
         return '';
      }
      self::anchor();

      // !
      $storage = BOOTGLY_STORAGE_DIR === '/'
         ? '/'
         : rtrim(BOOTGLY_STORAGE_DIR, '/') . '/';
      $project = self::$project;
      $root = $project !== ''
         ? "{$storage}projects/{$project}/"
         : $storage;

      // :
      return $subpath === '' ? $root : "{$root}{$subpath}";
   }

   /**
    * Resolve the active upload staging directory.
    *
    * Mounted projects get `storage/projects/<scope>/temp/files/downloaded/`;
    * unmounted processes preserve `BOOTGLY_UPLOADS_DIR` when defined, falling
    * back to `locate('temp/files/downloaded/')`.
    */
   public static function upload (): string
   {
      // ?: Mounted project — isolated upload subtree
      if (self::$project !== '') {
         return self::locate('temp/files/downloaded/');
      }

      // ?: Unmounted — preserve BOOTGLY_UPLOADS_DIR when defined
      if (defined('BOOTGLY_UPLOADS_DIR') === true) {
         return BOOTGLY_UPLOADS_DIR;
      }

      // :
      return self::locate('temp/files/downloaded/');
   }

   /**
    * Qualify a cache, queue or key prefix with the active project namespace.
    *
    * Idempotent: a prefix that already starts with `<project>:` is returned
    * unchanged. When unmounted, `$prefix` is returned as-is.
    */
   public static function qualify (string $prefix = ''): string
   {
      // ?
      $project = self::$project;
      if ($project === '') {
         return $prefix;
      }

      // ?: Already qualified for the active project
      $namespace = "{$project}:";
      if (str_starts_with($prefix, $namespace) === true) {
         return $prefix;
      }

      // :
      return "{$namespace}{$prefix}";
   }

   /**
    * Ensure intermediate `storage/`, `storage/projects` and
    * `storage/projects/<scope>` directories exist with safe multi-user
    * permissions before a subsystem creates its own leaf directory (which
    * often runs under `umask(0077)` and would otherwise create shared
    * containers as `0700`).
    *
    * Returns `null` when `$path` does not target a project-scoped directory
    * under `BOOTGLY_STORAGE_DIR/projects/` (or when `$path === ''` and no
    * project is bound), `true` when every project ancestor exists and passes
    * symlink, ownership and permission checks, and `false` when a
    * project-scoped path fails validation or creation (callers MUST fail
    * closed when `false` is returned).
    *
    * When kit `storage/` is sticky group-writable (`1775`, e.g. under a shared
    * POSIX group ACL), `storage/projects` inherits sticky group-write (`1775`)
    * without clamping the ACL mask; otherwise it is created `0755`. The
    * project's own root (`storage/projects/<scope>`) is created `0755` for
    * root and `0700` for non-root, never granting group-write. Symlinks and
    * world-writable (`0002`) storage ancestors are always rejected, and every
    * existing or created ancestor must be owned by root (or by the effective
    * user on a non-root launch).
    *
    * @param string $path Target path inside `storage/projects/<scope>/...`, or `''` for the active project.
    * @param bool $create When `false`, validates existing ancestors without calling `mkdir()` (returning `true` when an ancestor simply does not exist yet).
    *
    * @return null|bool `null` when outside project scope, `true` when safe (and prepared if `$create`), `false` when refused.
    */
   public static function prepare (string $path = '', bool $create = true): null|bool
   {
      // ! Reset diagnostic reason on every entry
      self::$reason = '';

      // ?: Mounted project-local storage root (independent of BOOTGLY_STORAGE_DIR)
      if (self::$root !== '') {
         $localRoot = rtrim(self::$root, '/');
         $targetsLocal = $path === '';
         if ($targetsLocal === false) {
            $candidate = $path;
            if (str_starts_with($candidate, '/') === false) {
               $currentCwd = getcwd();
               if (is_string($currentCwd) === false) {
                  self::$reason = 'could not determine current working directory';

                  return false;
               }
               $candidate = rtrim($currentCwd, '/') . "/{$candidate}";
            }
            [$target, $traversed, $touchedLocal] = self::normalize($candidate, $localRoot, "{$localRoot}/");
            if ($traversed === true && $touchedLocal === true) {
               self::$reason = "path traversal touches project storage {$localRoot}";

               return false;
            }
            $targetsLocal = $target === $localRoot || str_starts_with("{$target}/", "{$localRoot}/") === true;
         }
         if ($targetsLocal === true) {
            return self::ensure($localRoot, $create);
         }
      }

      // ?
      if (defined('BOOTGLY_STORAGE_DIR') === false) {
         return null;
      }

      // ! Reject empty or non-leading parent traversal in BOOTGLY_STORAGE_DIR before normalization
      $rawStorage = DIRECTORY_SEPARATOR !== '/'
         ? str_replace(DIRECTORY_SEPARATOR, '/', BOOTGLY_STORAGE_DIR)
         : BOOTGLY_STORAGE_DIR;
      $absoluteStorage = str_starts_with($rawStorage, '/');
      $rawPrefix = rtrim($rawStorage, '/');
      if ($rawPrefix === '' && $absoluteStorage === false) {
         return null;
      }
      // ! Capture the shared process-wide relative anchor before early validation returns
      $anchor = $absoluteStorage === false ? self::anchor() : null;
      $seenNonDot = false;
      foreach (explode('/', $rawStorage) as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            if ($absoluteStorage === true || $seenNonDot === true) {
               self::$reason = "BOOTGLY_STORAGE_DIR contains unsafe parent traversal: {$rawStorage}";

               return false;
            }

            continue;
         }
         $seenNonDot = true;
      }

      // ! Resolve relative BOOTGLY_STORAGE_DIR lexically against the anchored initial cwd
      $relativePrefixes = [];
      if ($absoluteStorage === false) {
         if ($anchor === null) {
            self::$reason = 'could not determine working directory anchor for relative BOOTGLY_STORAGE_DIR';

            return false;
         }
         $relativePrefixes[] = $rawPrefix;
         [$lexicalStorage] = self::normalize($rawStorage);
         if ($lexicalStorage !== '' && $lexicalStorage !== $rawPrefix) {
            $relativePrefixes[] = $lexicalStorage;
         }
         $anchorBase = rtrim($anchor, '/');
         $rawStorage = "{$anchorBase}/{$rawStorage}";
      }

      [$storage] = self::normalize($rawStorage);
      if ($storage === '') {
         return null;
      }
      $storagePrefix = $storage === '/'
         ? '/'
         : "{$storage}/";
      $projects = $storage === '/'
         ? '/projects'
         : "{$storage}/projects";

      // ? Resolve which scope under storage/projects/ is being prepared
      if ($path === '') {
         $scope = self::$project;
         if ($scope === '') {
            return null;
         }
      }
      else {
         if (str_starts_with($path, '/') === false) {
            $currentCwd = getcwd();
            if (is_string($currentCwd) === false) {
               self::$reason = 'could not determine current working directory';

               return false;
            }
            $rewritten = false;
            if ($relativePrefixes !== [] && $currentCwd === $anchor) {
               $strippedPath = $path;
               while (str_starts_with($strippedPath, './') === true) {
                  $strippedPath = substr($strippedPath, 2);
               }
               $pathCandidates = $strippedPath !== '' && $strippedPath !== $path
                  ? [$path, $strippedPath]
                  : [$path];
               foreach ($pathCandidates as $candidatePath) {
                  foreach ($relativePrefixes as $prefix) {
                     if ($candidatePath === $prefix || str_starts_with($candidatePath, "{$prefix}/") === true) {
                        $tail = substr($candidatePath, strlen($prefix));
                        $path = $tail === ''
                           ? $storage
                           : ($storage === '/' ? $tail : "{$storage}{$tail}");
                        $rewritten = true;

                        break 2;
                     }
                  }
               }
            }
            if ($rewritten === false) {
               $cwdBase = rtrim($currentCwd, '/');
               $path = "{$cwdBase}/{$path}";
            }
         }

         [$target, $traversed, $touchedStorage] = self::normalize($path, $storage, $storagePrefix);

         // ? Reject any lexical `..` traversal touching kit storage at any step
         if ($traversed === true && $touchedStorage === true) {
            self::$reason = "path traversal touches storage root {$storage}";

            return false;
         }

         if ($target === $projects) {
            $scope = '';
         }
         elseif (str_starts_with("{$target}/", "{$projects}/") === true) {
            $scope = explode('/', substr($target, strlen($projects) + 1), 2)[0];
            if (
               $scope === ''
               || strlen($scope) > 255
               || preg_match('/^(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2})+$/D', $scope) !== 1
               || preg_match('/^\.+$/D', $scope) === 1
            ) {
               self::$reason = "invalid project storage scope: {$scope}";

               return false;
            }
         }
         else {
            return null;
         }
      }

      // ! Trust policy for directory owners at kit and project levels
      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      $rootState = self::inspect('/');
      $rootUID = $rootState !== null ? (int) $rootState['uid'] : 0;
      $storageOwners = $EUID === 0
         ? [0]
         : ($EUID > 0 ? [0, $EUID] : []);

      // @ Ensure kit storage root exists on fresh kits without following symlinks
      if (is_link($storage) === true) {
         self::$reason = "directory {$storage} is a symbolic link";

         return false;
      }
      $storageState = self::inspect($storage);
      if ($storageState === null) {
         $missing = [];
         $cursor = $storage;
         $cursorState = null;
         while ($cursor !== '/') {
            if (is_link($cursor) === true) {
               self::$reason = "ancestor {$cursor} is a symbolic link";

               return false;
            }
            $cursorState = self::inspect($cursor);
            if ($cursorState !== null) {
               break;
            }
            $missing[] = $cursor;
            $parent = dirname($cursor);
            if ($parent === $cursor) {
               break;
            }
            $cursor = $parent;
         }
         if ($cursor === '/') {
            $cursorState = $rootState;
         }

         if (
            $cursorState === null
            || is_link($cursor) === true
            || ((int) $cursorState['mode'] & 0170000) !== 0040000
         ) {
            self::$reason = is_link($cursor) === true
               ? "ancestor {$cursor} is a symbolic link"
               : "ancestor {$cursor} is not an accessible directory";

            return false;
         }
         $cursorMode = (int) $cursorState['mode'];
         $cursorUID = (int) $cursorState['uid'];
         if (
            $EUID >= 0
            && in_array($cursorUID, $storageOwners, true) === false
            && (
               $rootUID === 0
               || $cursorUID !== $rootUID
               || self::trust($cursor, $cursorMode, $rootUID, $EUID) === false
            )
         ) {
            self::$reason = "ancestor {$cursor} is owned by uid {$cursorUID} (expected root or uid {$EUID})";

            return false;
         }
         if ($EUID === 0) {
            if (
               ($cursorMode & 0002) !== 0
               || (($cursorMode & 0020) !== 0 && ($cursorMode & 01000) === 0)
            ) {
               self::$reason = self::describe('ancestor', $cursor, $cursorMode);

               return false;
            }
         }
         elseif (($cursorMode & 0002) !== 0 && ($cursorMode & 01000) === 0) {
            self::$reason = self::describe('ancestor', $cursor, $cursorMode);

            return false;
         }

         if ($create === false) {
            return true;
         }

         $previousMask = umask(0022);
         try {
            foreach (array_reverse($missing) as $directory) {
               if (is_link($directory) === true) {
                  self::$reason = "ancestor {$directory} is a symbolic link";

                  return false;
               }
               @mkdir($directory, 0755);
               clearstatcache(true, $directory);
               if (is_link($directory) === true) {
                  self::$reason = "ancestor {$directory} is a symbolic link";

                  return false;
               }
               $createdState = self::inspect($directory);
               if (
                  $createdState === null
                  || ((int) $createdState['mode'] & 0170000) !== 0040000
               ) {
                  self::$reason = "directory {$directory} could not be created or is not a directory";

                  return false;
               }
               $createdMode = (int) $createdState['mode'];
               if ($EUID >= 0 && in_array((int) $createdState['uid'], $storageOwners, true) === false) {
                  self::$reason = "directory {$directory} is owned by uid {$createdState['uid']} (expected root or uid {$EUID})";

                  return false;
               }
               if (
                  ($createdMode & 0002) !== 0
                  || (($createdMode & 0020) !== 0 && ($createdMode & 01000) === 0)
               ) {
                  self::$reason = self::describe('directory', $directory, $createdMode);

                  return false;
               }
            }
         }
         finally {
            umask($previousMask);
         }

         clearstatcache(true, $storage);
         if (is_link($storage) === true) {
            self::$reason = "directory {$storage} is a symbolic link";

            return false;
         }
         $storageState = self::inspect($storage);
      }

      // ? Validate kit storage root — plain dir, trusted owner, never world-writable or non-sticky group-writable
      if (
         $storageState === null
         || ((int) $storageState['mode'] & 0170000) !== 0040000
      ) {
         self::$reason = "directory {$storage} could not be created or is not a directory";

         return false;
      }
      $storageMode = (int) $storageState['mode'];
      if ($EUID >= 0 && in_array((int) $storageState['uid'], $storageOwners, true) === false) {
         self::$reason = "directory {$storage} is owned by uid {$storageState['uid']} (expected root or uid {$EUID})";

         return false;
      }
      if (
         ($storageMode & 0002) !== 0
         || (($storageMode & 0020) !== 0 && ($storageMode & 01000) === 0)
      ) {
         self::$reason = self::describe('ancestor', $storage, $storageMode);

         return false;
      }

      $stickyGroup = ($storageMode & 0020) !== 0 && ($storageMode & 01000) !== 0;

      // @ Ensure shared `storage/projects` exists with traversable permissions
      if (is_link($projects) === true) {
         self::$reason = "directory {$projects} is a symbolic link";

         return false;
      }
      if (self::inspect($projects) === null) {
         if ($create === false) {
            return true;
         }

         $mask = $stickyGroup === true ? 0002 : 0022;
         $mode = $stickyGroup === true ? 01775 : 0755;
         $previousMask = umask($mask);
         $created = false;
         try {
            $created = @mkdir($projects, $mode);
         }
         finally {
            umask($previousMask);
         }

         // ! Linux mkdir(2) may strip the sticky bit; apply 01775 by inode via chdir
         if ($created === true && $stickyGroup === true) {
            clearstatcache(true, $projects);
            $createdState = self::inspect($projects);
            if (
               $createdState !== null
               && ((int) $createdState['mode'] & 0170000) === 0040000
               && ((int) $createdState['mode'] & 01000) === 0
               && ($EUID < 0 || (int) $createdState['uid'] === $EUID)
            ) {
               $cwd = getcwd();
               if (@chdir($projects) === true) {
                  try {
                     clearstatcache(true);
                     $here = self::inspect('.');
                     if (
                        $here !== null
                        && $here['dev'] === $createdState['dev']
                        && $here['ino'] === $createdState['ino']
                        && ($EUID < 0 || (int) $here['uid'] === $EUID)
                     ) {
                        @chmod('.', (((int) $here['mode']) & 02000) | 01775);
                     }
                  }
                  finally {
                     if (is_string($cwd) === false || @chdir($cwd) === false) {
                        @chdir('/');
                     }
                  }
               }
            }
         }
      }

      // ? Always validate `storage/projects` (whether created or pre-existing)
      clearstatcache(true, $projects);
      if (is_link($projects) === true) {
         self::$reason = "directory {$projects} is a symbolic link";

         return false;
      }
      $projectsState = self::inspect($projects);
      if (
         $projectsState === null
         || ((int) $projectsState['mode'] & 0170000) !== 0040000
      ) {
         self::$reason = "directory {$projects} could not be created or is not a directory";

         return false;
      }
      $projectsMode = (int) $projectsState['mode'];
      if ($EUID >= 0 && in_array((int) $projectsState['uid'], $storageOwners, true) === false) {
         self::$reason = "directory {$projects} is owned by uid {$projectsState['uid']} (expected root or uid {$EUID})";

         return false;
      }
      if (
         ($projectsMode & 0002) !== 0
         || (($projectsMode & 0020) !== 0 && ($projectsMode & 01000) === 0)
      ) {
         self::$reason = self::describe('ancestor', $projects, $projectsMode);

         return false;
      }

      // ?: Caller asked only for storage/projects
      if ($scope === '') {
         return true;
      }

      // @ Ensure `storage/projects/<scope>` exists without group/world write bits
      $projectDir = "{$projects}/{$scope}";
      if (is_link($projectDir) === true) {
         self::$reason = "directory {$projectDir} is a symbolic link";

         return false;
      }
      if (self::inspect($projectDir) === null) {
         if ($create === false) {
            return true;
         }

         $projectMode = $EUID === 0 ? 0755 : 0700;
         $projectMask = $EUID === 0 ? 0022 : 0077;
         $previousMask = umask($projectMask);
         try {
            @mkdir($projectDir, $projectMode);
         }
         finally {
            umask($previousMask);
         }
      }

      // ? Always validate `storage/projects/<scope>` (whether created or pre-existing)
      clearstatcache(true, $projectDir);
      if (is_link($projectDir) === true) {
         self::$reason = "directory {$projectDir} is a symbolic link";

         return false;
      }
      $projectState = self::inspect($projectDir);
      if (
         $projectState === null
         || ((int) $projectState['mode'] & 0170000) !== 0040000
      ) {
         self::$reason = "directory {$projectDir} could not be created or is not a directory";

         return false;
      }
      $projectMode = (int) $projectState['mode'];
      if ($EUID >= 0 && in_array((int) $projectState['uid'], $storageOwners, true) === false) {
         self::$reason = "directory {$projectDir} is owned by uid {$projectState['uid']} (expected root or uid {$EUID})";

         return false;
      }
      if (($projectMode & 0022) !== 0) {
         self::$reason = self::describe('directory', $projectDir, $projectMode, stickyGroup: false);

         return false;
      }

      // :
      if (is_dir($projectDir) === false) {
         self::$reason = "directory {$projectDir} is not accessible";

         return false;
      }

      return true;
   }

   /**
    * Create a folder the accounts of one group may share, without opening the
    * storage it belongs to.
    *
    * The storage root — the active project's, or the kit's for a path under
    * it — and every folder above it are created `0755`: a umask of `0002` must
    * not leave them group-writable, or `prepare()` refuses them from then on.
    * What is below the root is created `0775` and follows the umask. For a path
    * outside both, only the last folder may be shared. A folder that exists
    * keeps its mode.
    *
    * The other accounts reach the folder only if they can enter the storage:
    * one that `prepare()` created first, for a server or a session of a
    * non-root account, is `0700`. Without the project mounted, its folder under
    * `storage/projects/` is not known as a storage.
    *
    * @param string $directory Path of the folder to create.
    *
    * @return bool Whether the folder exists on return.
    */
   public static function share (string $directory): bool
   {
      // ?:
      if (is_dir($directory) === true) {
         return true;
      }

      // ! The deepest folder that has to stay closed to the group
      $directory = rtrim($directory, '/');
      $closed = dirname($directory);
      foreach ([self::locate(), defined('BOOTGLY_STORAGE_DIR') === true ? BOOTGLY_STORAGE_DIR : ''] as $root) {
         $root = rtrim($root, '/');
         if ($root !== '' && str_starts_with("{$directory}/", "{$root}/") === true) {
            $closed = $root;

            break;
         }
      }

      // @
      if (is_dir($closed) === false) {
         mkdir($closed, 0755, true);
      }
      if (is_dir($directory) === false) {
         mkdir($directory, 0775, true);
      }

      // :
      return is_dir($directory);
   }

   /**
    * Validate all existing ancestors up to `/` and create/validate a
    * project-local storage root (`0755` root / `0700` non-root, never
    * group/world-writable, never a symlink).
    */
   private static function ensure (string $localRoot, bool $create): bool
   {
      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      $rootState = self::inspect('/');
      $rootUID = $rootState !== null ? (int) $rootState['uid'] : 0;
      $storageOwners = $EUID === 0
         ? [0]
         : ($EUID > 0 ? [0, $EUID] : []);

      // @ Walk from `$localRoot` upward to find missing tail and verify every existing ancestor up to `/`
      $missing = [];
      // ! Every folder of the chain somebody else may write to: named together,
      //   so one correction is enough
      $loose = [];
      $cursor = $localRoot;
      while (true) {
         if (is_link($cursor) === true) {
            $label = $cursor === $localRoot ? 'directory' : 'ancestor';
            self::$reason = implode('; ', [
               ...$loose,
               "{$label} {$cursor} is a symbolic link",
            ]);

            return false;
         }
         $state = self::inspect($cursor);
         if ($state === null) {
            if ($cursor === '/') {
               self::$reason = implode('; ', [
                  ...$loose,
                  'ancestor / could not be inspected',
               ]);

               return false;
            }
            if ($missing === [] || dirname($missing[count($missing) - 1]) === $cursor) {
               $missing[] = $cursor;
               $parent = dirname($cursor);
               if ($parent === $cursor) {
                  break;
               }
               $cursor = $parent;

               continue;
            }
            self::$reason = implode('; ', [
               ...$loose,
               "ancestor {$cursor} could not be inspected",
            ]);

            return false;
         }

         $mode = (int) $state['mode'];
         $uid = (int) $state['uid'];
         $isLocal = $cursor === $localRoot;
         $label = $isLocal ? 'directory' : 'ancestor';
         if (($mode & 0170000) !== 0040000) {
            self::$reason = implode('; ', [
               ...$loose,
               "{$label} {$cursor} is not a directory",
            ]);

            return false;
         }

         $isStickyTemp = $isLocal === false
            && ($mode & 01000) !== 0
            && in_array($cursor, ['/tmp', '/var/tmp', '/dev/shm'], true) === true;

         if (
            $EUID >= 0
            && in_array($uid, $storageOwners, true) === false
            && (
               $rootUID === 0
               || $uid !== $rootUID
               || ($isStickyTemp === false && self::trust($cursor, $mode, $rootUID, $EUID) === false)
            )
         ) {
            // ! Keep loose folders found on the way up and continue walking to `/`
            $loose[] = "{$label} {$cursor} is owned by uid {$uid} (expected root or uid {$EUID})";
         }

         if ($isLocal === true) {
            if (($mode & 0022) !== 0) {
               $loose[] = self::describe('directory', $cursor, $mode, stickyGroup: false);
            }
         }
         elseif (
            (($mode & 0002) !== 0 && $isStickyTemp === false)
            || (($mode & 0020) !== 0 && ($mode & 01000) === 0)
         ) {
            $loose[] = self::describe('ancestor', $cursor, $mode);
         }

         if ($cursor === '/') {
            break;
         }
         $parent = dirname($cursor);
         if ($parent === $cursor) {
            break;
         }
         $cursor = $parent;
      }

      // ?
      if ($loose !== []) {
         self::$reason = implode('; ', $loose);

         return false;
      }
      if ($missing === []) {
         return true;
      }
      if ($create === false) {
         return true;
      }

      // @ Create missing directories (intermediate `0755`, local root `0755` root / `0700` non-root)
      foreach (array_reverse($missing) as $directory) {
         $isLocal = $directory === $localRoot;
         $targetMode = $isLocal ? ($EUID === 0 ? 0755 : 0700) : 0755;
         $targetMask = $isLocal ? ($EUID === 0 ? 0022 : 0077) : 0022;
         $label = $isLocal ? 'directory' : 'ancestor';

         if (is_link($directory) === true) {
            self::$reason = "{$label} {$directory} is a symbolic link";

            return false;
         }
         $previousMask = umask($targetMask);
         try {
            @mkdir($directory, $targetMode);
         }
         finally {
            umask($previousMask);
         }
         clearstatcache(true, $directory);
         if (is_link($directory) === true) {
            self::$reason = "{$label} {$directory} is a symbolic link";

            return false;
         }
         $createdState = self::inspect($directory);
         if (
            $createdState === null
            || ((int) $createdState['mode'] & 0170000) !== 0040000
         ) {
            self::$reason = "{$label} {$directory} could not be created or is not a directory";

            return false;
         }
         $createdMode = (int) $createdState['mode'];
         if ($EUID >= 0 && in_array((int) $createdState['uid'], $storageOwners, true) === false) {
            self::$reason = "{$label} {$directory} is owned by uid {$createdState['uid']} (expected root or uid {$EUID})";

            return false;
         }
         if ($isLocal === true) {
            if (($createdMode & 0022) !== 0) {
               self::$reason = self::describe('directory', $directory, $createdMode, stickyGroup: false);

               return false;
            }
         }
         elseif (
            ($createdMode & 0002) !== 0
            || (($createdMode & 0020) !== 0 && ($createdMode & 01000) === 0)
         ) {
            self::$reason = self::describe('ancestor', $directory, $createdMode);

            return false;
         }
      }

      // :
      if (is_dir($localRoot) === false) {
         self::$reason = "directory {$localRoot} is not accessible";

         return false;
      }

      return true;
   }

   /**
    * Quote a path for a command printed to an operator, when it holds anything
    * a shell would split or read; a plain path is returned as it is. A
    * relative path that would be read as an option or as a home folder gets a
    * leading `./`.
    *
    * @param string $path The path the command acts on.
    */
   public static function quote (string $path): string
   {
      // !
      if (str_starts_with($path, '-') === true || str_starts_with($path, '~') === true) {
         $path = "./{$path}";
      }

      // ?:
      if (preg_match('#^[A-Za-z0-9_./%+:@,=~-]+$#D', $path) === 1) {
         return $path;
      }

      // : By hand: escapeshellarg() drops the bytes that are not UTF-8
      return "'" . str_replace("'", "'\\''", $path) . "'";
   }

   /**
    * Format an actionable permission refusal reason distinguishing
    * non-sticky group-writable ancestors from world-writable ones. Each command
    * named is enough on its own, and can be pasted into a shell.
    *
    * @param string $label What the folder is to the refusal (`directory` or `ancestor`).
    * @param string $dir The folder refused.
    * @param int $mode Its mode, as `lstat()` gives it.
    * @param bool $stickyGroup Whether the sticky bit makes group-write acceptable there (never on a project's own storage root).
    */
   public static function describe (string $label, string $dir, int $mode, bool $stickyGroup = true): string
   {
      $octal = decoct($mode & 07777);
      $world = ($mode & 0002) !== 0;
      $group = ($mode & 0020) !== 0;
      $sticky = ($mode & 01000) !== 0;
      $path = self::quote($dir);

      // :
      return match (true) {
         $world && $group && $sticky === false && $stickyGroup =>
            "{$label} {$dir} is group-writable without the sticky bit and world-writable (0{$octal}); run `chmod o-w,+t {$path}` (1775) or `chmod go-w {$path}`",
         $world && $group && $stickyGroup === false =>
            "{$label} {$dir} is group/world-writable (0{$octal}); run `chmod go-w {$path}`",
         $world =>
            "{$label} {$dir} is world-writable (0{$octal}); run `chmod o-w {$path}`",
         $group && $sticky === false && $stickyGroup =>
            "{$label} {$dir} is group-writable without the sticky bit (0{$octal}); run `chmod +t {$path}` (1775) or `chmod g-w {$path}`",
         default =>
            "{$label} {$dir} is group-writable (0{$octal}); run `chmod g-w {$path}`",
      };
   }

   /**
    * Verify that an existing ancestor strictly above a missing storage root
    * carrying the overflow/root UID (`$rootUID !== 0` inside a user namespace)
    * is truly unmapped host-root rather than a mapped user (such as `nobody`).
    */
   private static function trust (
      string $cursor,
      int $cursorMode,
      int $rootUID,
      int $EUID
   ): bool
   {
      // ? If $rootUID is not mapped in this user namespace, every inode carrying it is unmapped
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

      // ? Root UID is mapped in this user namespace — distinguish true unmapped host-root
      if ($cursor === '/') {
         return true;
      }
      if ($EUID === 0) {
         $status = @file_get_contents('/proc/self/status');
         if (
            is_string($status) === false
            || preg_match('/^CapEff:\s*([0-9a-fA-F]+)$/m', $status, $cap) !== 1
         ) {
            return false;
         }
         // ? CAP_DAC_OVERRIDE (bit 1): mapped-UID dirs report writable; unmapped non-world-writable host dirs do not
         if (((int) hexdec(substr($cap[1], -1)) & 0x2) === 0) {
            return false;
         }

         if (($cursorMode & 0002) !== 0) {
            return false;
         }
         clearstatcache(true, $cursor);

         return is_writable($cursor) === false;
      }

      // ? Non-root EUID when $rootUID is mapped: accept only sticky system temp roots
      //   whose strict ancestor chain up to `/` is non-writable root-owned
      if (
         ($cursorMode & 01000) === 0
         || ($cursorMode & 0002) === 0
         || in_array($cursor, ['/tmp', '/var/tmp', '/dev/shm'], true) === false
      ) {
         return false;
      }

      $ancestor = dirname($cursor);
      while (true) {
         if (is_link($ancestor) === true) {
            return false;
         }
         $ancestorState = self::inspect($ancestor);
         if ($ancestorState === null) {
            return false;
         }
         $ancestorMode = (int) $ancestorState['mode'];
         if (
            ($ancestorMode & 0170000) !== 0040000
            || in_array((int) $ancestorState['uid'], [0, $rootUID], true) === false
            || ($ancestorMode & 0022) !== 0
         ) {
            return false;
         }
         if ($ancestor === '/') {
            return true;
         }
         $parent = dirname($ancestor);
         if ($parent === $ancestor) {
            return false;
         }
         $ancestor = $parent;
      }
   }

   /**
    * Read link metadata without following symlinks.
    *
    * @phpstan-impure
    *
    * @return null|array<int|string,int>
    */
   private static function inspect (string $path): null|array
   {
      $state = @lstat($path);

      // :
      return is_array($state) === true ? $state : null;
   }

   /**
    * Lexically normalize a POSIX path without touching the filesystem,
    * collapsing repeated `/` and `.` segments, resolving `..`, and optionally
    * tracking whether any intermediate or final prefix touched `$storage`.
    *
    * @return array{0:string,1:bool,2:bool} `[normalizedPath, sawParentTraversal, touchedStorage]`
    */
   private static function normalize (
      string $path,
      string $storage = '',
      string $storagePrefix = ''
   ): array
   {
      if ($path === '') {
         return ['', false, false];
      }

      $absolute = str_starts_with($path, '/');
      $parts = [];
      $traversed = false;
      $touchedStorage = $storage === '/' && $absolute === true;

      $matchesStorage = static function () use (
         &$parts,
         $absolute,
         $storage,
         $storagePrefix
      ): bool {
         if ($storage === '') {
            return false;
         }
         $current = ($absolute ? '/' : '') . implode('/', $parts);
         if ($current === '') {
            $current = $absolute ? '/' : '.';
         }

         return $current === $storage
            || str_starts_with("{$current}/", $storagePrefix) === true;
      };

      foreach (explode('/', $path) as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            $traversed = true;
            if ($touchedStorage === false && $matchesStorage() === true) {
               $touchedStorage = true;
            }
            if ($parts !== [] && $parts[count($parts) - 1] !== '..') {
               array_pop($parts);
            }
            elseif ($absolute === false) {
               $parts[] = '..';
            }
            if ($touchedStorage === false && $matchesStorage() === true) {
               $touchedStorage = true;
            }

            continue;
         }
         $parts[] = $segment;
         if ($touchedStorage === false && $matchesStorage() === true) {
            $touchedStorage = true;
         }
      }

      $normalized = ($absolute ? '/' : '') . implode('/', $parts);
      if ($normalized === '') {
         $normalized = $absolute ? '/' : '.';
      }
      if ($touchedStorage === false && $matchesStorage() === true) {
         $touchedStorage = true;
      }

      // :
      return [$normalized, $traversed, $touchedStorage];
   }

   /**
    * Build a stable, collision-free scope token combining the active storage
    * root (or working directory when unbooted) and the active project slug.
    *
    * Used for SysV IPC key derivation and HMAC domain separation without
    * touching the filesystem.
    */
   public static function identify (): string
   {
      // !
      $base = match (true) {
         self::$root !== '' => rtrim(self::$root, '/'),
         defined('BOOTGLY_STORAGE_DIR') => BOOTGLY_STORAGE_DIR === '/' ? '/' : rtrim(BOOTGLY_STORAGE_DIR, '/'),
         defined('BOOTGLY_WORKING_DIR') => BOOTGLY_WORKING_DIR === '/' ? '/' : rtrim(BOOTGLY_WORKING_DIR, '/'),
         default => '',
      };
      $project = self::$project;

      // :
      return $project !== ''
         ? "{$base}\0{$project}"
         : $base;
   }
}
