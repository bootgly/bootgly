<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Templates;


use const BOOTGLY_VERSION;
use const E_WARNING;
use const EXTR_SKIP;
use function array_key_exists;
use function class_exists;
use function clearstatcache;
use function count;
use function dirname;
use function extract;
use function fclose;
use function filemtime;
use function fopen;
use function fstat;
use function func_get_arg;
use function function_exists;
use function ini_get;
use function is_array;
use function is_dir;
use function is_int;
use function is_string;
use function lstat;
use function mkdir;
use function ob_end_clean;
use function ob_get_clean;
use function ob_get_level;
use function ob_start;
use function opcache_invalidate;
use function opcache_is_script_cached;
use function posix_geteuid;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function preg_replace_callback_array;
use function readlink;
use function restore_error_handler;
use function scandir;
use function set_error_handler;
use function sha1;
use function stat;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function time;
use function touch;
use function umask;
use function unlink;
use Closure;
use Throwable;

use Bootgly\ABI\Code\__String\Path;
use Bootgly\ABI\IO\FS\File;
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ABI\Templates;
use Bootgly\ABI\Templates\Template\Exceptions\TemplateException;


class Template implements Templates
{
   public const string EXTENSION = '.template.php';

   // * Config
   /**
    * Base directory used to resolve named templates (@extends, @include, @component).
    */
   public static string $path = '';
   /**
    * Default layout applied to a top-level render whose template declares no
    * `@extends`: its loose output becomes the layout's `content` section.
    * Empty disables it. An explicit `@extends` in the template always wins.
    */
   public static string $layout = '';

   // * Data
   public static Directives $Directives;
   public readonly string|File $raw;

   // * Metadata
   private static bool $preloaded = false;
   /** @var null|Closure():void */
   private static null|Closure $Runner = null;
   /**
    * File-template cache keys memoized by `<compiler>\0<file>`.
    * @var array<string,string>
    */
   private static array $keys = [];
   private null|string $file;
   // Cache
   /**
    * Identity of the compiler that turns a template into PHP: the framework version
    * and this pipeline's own mtime. Resolved once per process and combined with the
    * live directive fingerprint to key every compiled cache.
    */
   private static string $compiler;
   private string $cache;
   /**
    * Compiled cache file => source template file (null = inline template).
    * @var array<string,null|string>
    */
   private static array $sources = [];
   /**
    * Template cache directories already trusted, as `<euid>:<directory>`.
    * @var array<string,true>
    */
   private static array $directories = [];
   // Pipeline
   // 1
   /**
    * Verbatim regions extracted before, and restored after, the directive pass.
    * @var array<int,string>
    */
   private array $verbatims = [];
   // 1.1
   private string $precompiled;
   // 1.2
   private string $compiled;
   // 1.3
   private string $postcompiled;
   // 2
   public protected(set) string $output;


   public function __construct (string|File $raw)
   {
      // Used to preload Iterators once per worker
      if (self::$preloaded === false) {
         class_exists(Iterators::class);
         self::$preloaded = true;
      }

      // * Config
      // ...

      // * Data
      self::$Directives ??= new Directives;
      $this->raw = $raw;

      // * Metadata
      $this->file = ($raw instanceof File)
         ? ($raw->file ?: null)
         : null;
      // Cache
      // ...
      // Pipeline
      $this->output = '';
   }

   private function precompile (string $raw, bool $minify = true, bool $unindent = false): bool
   {
      $precompiled = $raw;

      try {
         // @ Extract verbatim regions — restored untouched after the directive pass
         $this->verbatims = [];
         $verbatims = &$this->verbatims;
         $store = static function (string $content) use (&$verbatims): string {
            $index = count($verbatims);
            $verbatims[] = $content;

            // NUL-delimited placeholder: unmatchable by any directive pattern
            return "\0BOOTGLY:V{$index}\0";
         };
         // Escaped tokens (@@!: / @@!;) emit their literal form
         $precompiled = (string) preg_replace_callback(
            '/@(@!:|@!;)/',
            static fn (array $matches): string => $store($matches[1]),
            $precompiled
         );
         // Verbatim blocks (@!: ... @!;) pass through untouched
         $precompiled = (string) preg_replace_callback(
            '/@!:(.*?)@!;/s',
            static fn (array $matches): string => $store($matches[1]),
            $precompiled
         );

         $directives = self::$Directives->tokens;

         if ($minify) {
            $minified = preg_replace(
               "/(?<!\S)(@[$directives].*[:;])\s+/m",
               '$1',
               $precompiled
            );
            $precompiled = (string) $minified;
         }

         if ($unindent) {
            $unindented = preg_replace(
               "/^[\t ]+(@[$directives].*[:;])/m",
               '$1',
               $precompiled
            );
            $precompiled = (string) $unindented;
         }
      }
      catch (Throwable) {
         $precompiled = '';
      }

      $this->precompiled = $precompiled;

      return true;
   }
   private function compile (): bool
   {
      $Directives  = &self::$Directives;
      $precompiled = &$this->precompiled;

      if ($precompiled === '') {
         return false;
      }

      try {
         $compiled = preg_replace_callback_array(
            pattern: $Directives->directives,
            subject: $precompiled,
         );
      }
      catch (Throwable) {
         return false;
      }

      if (!is_string($compiled)) {
         return false;
      }

      $this->compiled = $compiled;

      return true;
   }
   private function postcompile (): bool
   {
      $compiled = &$this->compiled;

      $body = $compiled;

      try {
         // @ Strip unused foreach Iterators boilerplate before merging adjacent
         //   PHP blocks so every opener still starts with `<?php `. All-or-nothing:
         //   if any `Iterators::queue(` survives, keep `$body` unchanged so
         //   `queue()` and `dequeue()` can never go out of balance.
         if (
            str_contains($body, '\Bootgly\ABI\Templates\Iterators::queue(')
            && str_contains($this->precompiled, '$@') === false
            && str_contains($this->precompiled, '$_') === false
            && str_contains($body, '$_->') === false
            && str_contains($this->precompiled, 'Iterators') === false
            && str_contains($this->precompiled, '@:') === false
            && str_contains($this->precompiled, '@include') === false
            && str_contains($this->precompiled, '@component') === false
         ) {
            $elided = preg_replace(
               '/(?<=<\?php )\$_ = \\\\Bootgly\\\\ABI\\\\Templates\\\\Iterators::queue(?<paren>\((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|(?P>paren))*+\)); (?=foreach \()/s',
               '',
               $body
            );
            if (is_string($elided) && str_contains($elided, '\Bootgly\ABI\Templates\Iterators::queue(') === false) {
               $body = str_replace(
                  ['$_?->next(); ', '$_ = \Bootgly\ABI\Templates\Iterators::dequeue(); '],
                  ['', ''],
                  $elided
               );
            }
         }

         // Merge adjacent PHP blocks keeping every captured newline:
         // compiled line N must stay equal to template line N (error mapping)
         $postcompiled = preg_replace_callback(
            '/\?>(\n+)<\?php /m',
            static fn (array $matches): string => $matches[1],
            $body
         );

         // @ Restore verbatim regions as literal text
         //   The captured bytes go back verbatim EXCEPT PHP open tags: every
         //   `<?` (covering `<?php`, `<?=`, `<?`, `<?xml`) is neutralized so a
         //   verbatim block renders as text instead of executing — raw PHP
         //   stays the job of `@:` … `@;`. Only the two-byte `<?` is rewritten,
         //   so all other bytes (and every newline) keep their position and
         //   template<->compiled line parity holds for error mapping.
         if (is_string($postcompiled) && $this->verbatims !== []) {
            $verbatims = $this->verbatims;

            $postcompiled = preg_replace_callback(
               '/\x00BOOTGLY:V(\d+)\x00/',
               static function (array $matches) use ($verbatims): string {
                  $content = $verbatims[(int) $matches[1]] ?? '';

                  // Neutralize PHP open tags without adding/removing newlines
                  return str_replace('<?', "<?php echo '<?'; ?>", $content);
               },
               $postcompiled
            );
         }
      }
      catch (Throwable) {
         return false;
      }

      if (!is_string($postcompiled)) {
         return false;
      }

      $this->postcompiled = $postcompiled;

      return true;
   }

   private function cache (): void
   {
      // !
      $file = $this->file;

      // # Key: file templates by path (edits overwrite); inline templates by content.
      // Salted with the identity of the COMPILER, not just of the framework: the
      // version alone only moves at release, so every directive edit inside a
      // version — and every runtime Directives::extend() — would otherwise keep
      // serving output compiled by a compiler that is no longer installed.
      if (isSet(self::$compiler) === false) {
         self::$compiler = sha1(BOOTGLY_VERSION . filemtime(__FILE__));
      }
      // The directive fingerprint is read per call: extend() can change it mid-process
      $compiler = self::$compiler . (string) self::$Directives->fingerprint;

      $key = ($file !== null)
         ? (self::$keys["{$compiler}\0{$file}"] ??= sha1($compiler . $file))
         : sha1($compiler . $this->raw);
      // ! This process's own cache tree: root never shares one with the demoted
      //   workers of a root launch (it would `include` what they wrote) — and
      //   its `templates/` held to the same rule as the tree, proven once per
      //   process and user: inside a tree only root or this user can change,
      //   nobody else can replace it afterwards
      // Read per call: a worker forked by a root master demotes after it
      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : -1;
      $directory = Config::locate() . '/templates';
      if ($EUID !== -1 && isSet(self::$directories["{$EUID}:{$directory}"]) === false) {
         $directory = $this->prove($EUID, $directory);
      }
      $cache = $this->cache = "{$directory}/{$key}.php";

      // ! Long-lived CLI workers keep `$_SERVER['REQUEST_TIME']` frozen at boot,
      //   so a compiled file whose mtime is `>= REQUEST_TIME - file_update_protection`
      //   is permanently refused by OPcache (and therefore never JIT-compiled).
      //   When the source template is strictly older than that cutoff, stamping
      //   the cache mtime at `$safeMtime` lets OPcache cache + JIT it while
      //   preserving live-edit invalidation (`filemtime($file) < $state['mtime']`).
      $protection = (int) ini_get('opcache.file_update_protection');
      $requestTime = isSet($_SERVER['REQUEST_TIME']) && is_int($_SERVER['REQUEST_TIME'])
         ? $_SERVER['REQUEST_TIME']
         : time();
      $safeMtime = $protection > 0 ? $requestTime - $protection - 1 : 0;

      // ? Warm cache — only a compiled file this process can trust: a regular
      //   file of its own that nobody else may write (its directory is already
      //   one only this process can change — see Config::locate()); anything
      //   else is compiled again over it
      // Long-running workers: bypass the PHP stat cache to see external edits
      $sourceMtime = false;
      if ($file !== null) {
         clearstatcache(filename: $file);
         $sourceMtime = @filemtime($file);
      }
      $state = @lstat($cache);
      if (
         is_array($state)
         && ((int) $state['mode'] & 0170000) === 0100000
         && ($EUID === -1 || (
            ((int) $state['mode'] & 0022) === 0
            && (int) $state['uid'] === $EUID
         ))
         && ($file === null || ($sourceMtime !== false && $sourceMtime < (int) $state['mtime']))
      ) {
         if (
            $safeMtime > 0
            && (int) $state['mtime'] > $safeMtime
            && ($file === null || $sourceMtime < $safeMtime)
            && function_exists('opcache_is_script_cached')
            && opcache_is_script_cached($cache) === false
         ) {
            $this->stamp($cache, $state, $safeMtime);
         }

         self::$sources[$cache] ??= $file;

         return;
      }

      // # Contents
      $raw = $this->raw;
      if ($raw instanceof File) {
         $contents = $raw->contents;

         // ? Unreadable source template
         if ($contents === false) {
            throw new TemplateException(
               "Unreadable template source file `{$file}`.",
               $file
            );
         }

         $raw = $contents;
      }

      // @ Compile (an empty template compiles to an empty cache)
      $postcompiled = '';
      if ($raw !== '') {
         $this->precompile($raw, minify: false, unindent: true);

         $compiled = $this->compile();
         if ($compiled === false) {
            throw new TemplateException(
               'Template compilation failed.',
               $file
            );
         }

         $this->postcompile();

         $postcompiled = $this->postcompiled;
      }
      // Debug trailer (trailer only — a header would break template<->compiled line parity)
      if ($file !== null) {
         $postcompiled .= "<?php /* FILE: {$file} */ ?>";
      }

      // @ Write atomically (`File->replace()`: temp file + rename), never leaving
      //   partial caches behind — owner-only (0600) before its first byte whatever
      //   the umask or a default ACL, or the warm path above would never trust it again
      $mask = umask(0077);
      try {
         // ? Gone since it was proven (a cache cleared by hand): proven again —
         //   and, when its tree went with it, relocated — never recreated blindly
         if ($EUID !== -1 && is_dir($directory) === false) {
            unset(self::$directories["{$EUID}:{$directory}"]);
            $directory = $this->prove($EUID, $directory);
            $cache = $this->cache = "{$directory}/{$key}.php";
         }
         else if ($EUID === -1 && is_dir($directory) === false) {
            @mkdir($directory, 0700, true);
         }
         $touchMtime = ($safeMtime > 0 && ($file === null || ($sourceMtime !== false && $sourceMtime < $safeMtime)))
            ? $safeMtime
            : null;
         $Cache = new File($cache);
         $Cache->convert = false;
         $written = $Cache->replace($postcompiled, 0600, mtime: $touchMtime);
      }
      finally {
         umask($mask);
      }
      if ($written === false) {
         throw new TemplateException(
            "Unwritable template cache file `{$cache}`.",
            $file
         );
      }

      if (function_exists('opcache_invalidate')) {
         opcache_invalidate($cache, true);
      }

      self::$sources[$cache] = $file;
   }

   /**
    * Update a warm cache file's mtime without ever creating a new file if the
    * cache entry was unlinked in the race window after `lstat()`.
    *
    * @param array<int|string,int> $state
    */
   private function stamp (string $cache, array $state, int $mtime): void
   {
      // ! `'rb'` opens an existing file only (O_RDONLY, never O_CREAT)
      $Handle = @fopen($cache, 'rb');
      if ($Handle === false) {
         return;
      }
      try {
         $opened = @fstat($Handle);
         if (
            $opened === false
            || $opened['dev'] !== $state['dev']
            || $opened['ino'] !== $state['ino']
         ) {
            return;
         }

         $descriptors = @scandir('/proc/self/fd');
         if ($descriptors !== false) {
            foreach ($descriptors as $descriptor) {
               $entry = "/proc/self/fd/{$descriptor}";
               if (@readlink($entry) !== $cache) {
                  continue;
               }
               clearstatcache(true, $entry);
               $fdState = @stat($entry);
               if ($fdState !== false && $fdState['dev'] === $opened['dev'] && $fdState['ino'] === $opened['ino']) {
                  @touch($entry, $mtime);

                  return;
               }
            }

            return;
         }
      }
      finally {
         fclose($Handle);
      }

      // ? Fallback without `/proc/self/fd`: verify inode/size after touch so a
      //   race-created empty file is immediately unlinked and never trusted
      $mask = umask(0077);
      try {
         @touch($cache, $mtime);
      }
      finally {
         umask($mask);
      }
      clearstatcache(filename: $cache);
      $after = @lstat($cache);
      if (
         is_array($after)
         && $after['ino'] !== $state['ino']
         && $after['size'] === 0
      ) {
         @unlink($cache);
      }
   }

   /**
    * Prove this user's template cache directory — created owner-only when
    * missing, and relocated once when its cache tree is no longer one this
    * user can trust (gone and not recreatable, or opened since it was located).
    *
    * @throws TemplateException When no trusted directory is left.
    */
   private function prove (int $EUID, string $directory): string
   {
      // ? Refused: the tree above it is held to the same rule (recreated
      //   owner-only when it went away) — and located again, once, when it
      //   cannot be trusted any more; a tree still trusted keeps the verdict
      $trusted = Config::trust($directory, $EUID);
      if ($trusted === false) {
         if (Config::trust(dirname($directory), $EUID) === false) {
            Config::forget();
            $directory = Config::locate() . '/templates';
         }
         $trusted = Config::trust($directory, $EUID);
      }

      // ?
      if ($trusted === false) {
         $state = @lstat($directory);
         throw new TemplateException(
            is_array($state)
               ? "Untrusted template cache directory `{$directory}`: it must be a plain directory of uid {$EUID} that nobody else can write."
               : "Unwritable template cache directory `{$directory}`.",
            $this->file
         );
      }
      self::$directories["{$EUID}:{$directory}"] = true;

      // :
      return $directory;
   }

   /**
    * Resolve a template name to its file inside Template::$path.
    *
    * @throws TemplateException When the path is unset, the name is invalid or the file is missing.
    */
   public static function resolve (string $name): File
   {
      // ? No base path configured
      if (self::$path === '') {
         throw new TemplateException(
            "Unresolvable template `{$name}`: no Template::\$path configured."
         );
      }
      // ? Names are author-controlled, but still jailed (mirrors the F-12 view guard)
      if (
         $name === ''
         || str_contains($name, "\0")
         || $name[0] === '/'
         || preg_match('#^[\w/-]+$#', $name) !== 1
      ) {
         throw new TemplateException("Invalid template name `{$name}`.");
      }

      // !
      $name = Path::normalize($name);
      $path = self::$path;

      $File = new File("{$path}{$name}" . self::EXTENSION, base: $path);

      // ? Missing template file
      if ($File->exists === false) {
         throw new TemplateException("Template `{$name}` not found in `{$path}`.");
      }

      // :
      return $File;
   }
   /**
    * Render another template inline (@include), sharing the current frame.
    *
    * @param array<string,mixed> $variables
    */
   public static function include (string $name, array $variables = []): string
   {
      return new Template(self::resolve($name))->execute($variables);
   }
   /**
    * Compose the current component frame (@component; closer): render the
    * component template against its captured slots, then close the frame.
    */
   public static function compose (): string
   {
      // !
      [$component, $variables] = Sections::seal();

      // ? Orphan closer (no component frame open)
      if ($component === null) {
         return '';
      }

      // @
      try {
         // : The component template reads its slots from the still-open frame
         return new Template(self::resolve($component))->execute($variables);
      }
      finally {
         Sections::close();
      }
   }

   /**
    * Render the template, composing its inheritance chain (@extends).
    *
    * @param array<string,mixed> $parameters
    *
    * @throws TemplateException With file/line pointing at the template source.
    *
    * @return string
    */
   public function render (array $parameters = []): string
   {
      // !
      $level = ob_get_level();
      $depth = Sections::open();

      // @
      try {
         $output = $this->execute($parameters);

         // @@ Compose the inheritance chain (same frame, same parameters)
         $extend = Sections::pull();

         // ? Default layout — a top-level template with no explicit @extends is
         //   wrapped in the configured layout, its loose output becoming the
         //   `content` section (fill() is set-if-absent, so an explicit
         //   `@section content` still wins). Injected once, before the loop, so
         //   the layout itself is never re-wrapped.
         if ($extend === null && self::$layout !== '') {
            Sections::fill('content', $output);
            $extend = [self::$layout, null, null];
         }

         $chain = [];
         while ($extend !== null) {
            [$parent, $origin, $line] = $extend;
            // The @extends source location (origin = compiled cache path)
            $template = ($origin !== null)
               ? (self::$sources[$origin] ?? null)
               : null;

            try {
               $File = self::resolve($parent);
            }
            catch (TemplateException $Exception) {
               // ?: Re-locate the failure at the @extends directive line
               $location = ($template === null && $line !== null)
                  ? " at line {$line}"
                  : '';
               throw new TemplateException(
                  "{$Exception->getMessage()}{$location}",
                  $template,
                  $line,
                  $Exception
               );
            }

            // ? Cycle / runaway chain guard
            if (isSet($chain[$File->file]) || count($chain) >= 32) {
               throw new TemplateException(
                  "Template inheritance cycle detected at `{$parent}`.",
                  $template,
                  $line
               );
            }
            $chain[$File->file] = true;

            // The parent replaces the child loose output
            $output = new Template($File)->execute($parameters);

            // Re-pull for the next level (the parent may itself @extends)
            $extend = Sections::pull();
         }

         // :
         return $this->output = $output;
      }
      catch (Throwable $Throwable) {
         Iterators::reset();

         // ?: Already located at a template source line
         if ($Throwable instanceof TemplateException && $Throwable->located) {
            throw $Throwable;
         }

         // Map the compiled cache location back to the template source
         [$template, $line] = $this->locate($Throwable);

         // ?: Engine-level failure with no compiled frame to map — rethrow as is
         if (
            $Throwable instanceof TemplateException
            && $template === null && $line === null
         ) {
            throw $Throwable;
         }

         // :
         $location = ($line !== null) ? " at line {$line}" : '';
         throw new TemplateException(
            "Template error{$location}: {$Throwable->getMessage()}",
            $template,
            $line,
            $Throwable
         );
      }
      finally {
         // Close this render's frame (plus any frame leaked by failures)...
         while (Sections::$depth >= $depth && Sections::$depth > 0) {
            Sections::close();
         }
         // ...and drain any output buffer left open by failures
         while (ob_get_level() > $level) {
            @ob_end_clean();
         }
      }
   }

   /**
    * Execute one compiled template (no frame, no inheritance composition).
    *
    * @param array<string,mixed> $parameters
    */
   private function execute (array $parameters): string
   {
      $this->cache();

      if (ob_start() === false) {
         throw new TemplateException(
            'Unable to start template output buffering.',
            $this->file
         );
      }

      // ! Security: the compiled cache path and the parameter bag are read via
      //   func_get_arg(), never as named variables, so no engine internal
      //   (e.g. $__file__, $parameters) leaks into the template scope. The
      //   include target is func_get_arg(0) — a user `__file__` key cannot
      //   redirect it into arbitrary file inclusion. The cached static runner
      //   closure has no `$this` and keeps the two arguments explicit.
      // ! A parameter the caller did not pass renders as an empty string —
      //   that is this engine's contract, and every `@> $var;` echo relies on
      //   it. Under the framework error handler the warning PHP raises for it
      //   would become a throw and abort the whole render, so it is answered
      //   here. ONLY it: every other diagnostic is delegated to the handler
      //   that was already installed, so nothing else goes quiet.
      $Previous = set_error_handler(
         static function (
            int $severity,
            string $message,
            string $file = '',
            int $line = 0
         ) use (&$Previous): bool {
            if ($severity === E_WARNING && str_starts_with($message, 'Undefined variable')) {
               return true;
            }

            /** @var null|callable $Previous */
            return $Previous !== null
               && (bool) ($Previous)($severity, $message, $file, $line);
         }
      );

      $Runner = self::$Runner ??= static function (): void { // @phpstan-ignore arguments.count
         /** @var array<string,mixed> $__data__ */
         $__data__ = func_get_arg(1);
         extract($__data__, EXTR_SKIP);
         unset($__data__);

         include func_get_arg(0); // @phpstan-ignore argument.type
      };

      try {
         $Runner($this->cache, $parameters); // @phpstan-ignore arguments.count
      }
      finally {
         restore_error_handler();
      }

      // :
      return (string) ob_get_clean();
   }

   /**
    * Locate the template source of a Throwable raised inside a compiled cache.
    *
    * @return array{null|string,null|int}
    */
   private function locate (Throwable $Throwable): array
   {
      // ? The Throwable was raised directly in a compiled cache file
      $file = $Throwable->getFile();
      if (array_key_exists($file, self::$sources)) {
         return [self::$sources[$file], $Throwable->getLine()];
      }

      // @ Walk the trace for the nearest compiled cache frame
      foreach ($Throwable->getTrace() as $frame) {
         $file = $frame['file'] ?? '';

         if (array_key_exists($file, self::$sources)) {
            return [self::$sources[$file], $frame['line'] ?? null];
         }
      }

      // : No compiled frame found (engine-internal failure)
      return [null, null];
   }
}
