<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP;


use const PHP_ZTS;
use const PREG_OFFSET_CAPTURE;
use const SORT_STRING;
use function array_key_exists;
use function array_key_first;
use function array_pop;
use function array_slice;
use function base64_decode;
use function base64_encode;
use function chdir;
use function chr;
use function clearstatcache;
use function closedir;
use function count;
use function ctype_digit;
use function explode;
use function fclose;
use function fopen;
use function fstat;
use function getcwd;
use function hash_final;
use function hash_init;
use function hash_update_stream;
use function hexdec;
use function implode;
use function in_array;
use function is_dir;
use function is_string;
use function ksort;
use function lstat;
use function max;
use function opendir;
use function preg_match;
use function preg_match_all;
use function rawurlencode;
use function readdir;
use function realpath;
use function rtrim;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function stream_get_contents;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function strtolower;
use function strtr;
use function substr;
use function time;
use function trim;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

use Bootgly\ACI\Events\Abandonment;
use Bootgly\API\RPC\JSON;
use Bootgly\API\RPC\JSON\Fault;


/**
 * The Agent Skills extension (`io.modelcontextprotocol/skills`, stateless
 * revision only), served from one root directory: each `<root>/<name>/`
 * holding a `SKILL.md` is one skill, published with its frontmatter and the
 * manifest of its files (`uri`, `digest: "sha256:<hex>"`, `size`).
 *
 * Methods: `skills/list` (paged), `skills/get` (`{uri}` of a `SKILL.md`) and,
 * with `directoryRead` on, `resources/directory/read`; the files are read
 * through `resources/read` under `skill://`.
 *
 * - The `Authorizer` (`fn (string $name, mixed $context): bool`) runs first
 *   on every path: a skill it denies is answered exactly as one that does
 *   not exist (`-32602`, "No skill is served at <uri>"), never walked nor
 *   hashed.
 * - A skill is walked with `lstat`, anchored to the directories it enters:
 *   each one is entered (`chdir()`) and read only while the working
 *   directory is the very directory its `lstat` found (same device and
 *   inode), and its entries are `lstat`ed by name from inside it — so every
 *   file the walk records is an entry of one of the skill's own directories,
 *   never one a path led to through a link or a stale entry of PHP's
 *   realpath cache. Symbolic links, dot entries and anything but regular
 *   files and directories are left out; at most 512 entries and 8 levels,
 *   16 MiB in all. A skill past a limit, with a malformed frontmatter, a
 *   directory swapped while it was walked or a file that cannot be read is
 *   left out — and reported once per path and modification time to the
 *   `Reporter` (`fn (Throwable $Throwable, array $request, mixed $context): void`).
 * - The walk changes the worker's working directory and comes back to it
 *   before it returns — by its name, and only to the very directory it left
 *   (the device and inode of its relative `lstat`); no Authorizer or
 *   Reporter runs in between. A working directory this worker cannot read,
 *   or enter again by its name (removed, closed to its user — itself or a
 *   directory above it —, outside `open_basedir`), does not stop the walk:
 *   the worker is left at `/` — or, where `open_basedir` keeps it out of
 *   `/`, at the skills root — and relative paths resolve from there on,
 *   reported once to the `Reporter` (launched from a directory its workers
 *   can enter, a server keeps its working directory). One whose name leads
 *   to another directory when it is entered again (renamed meanwhile), or
 *   that is removed while a skill is walked, fails the call and leaves the
 *   worker there too — never inside a skill, never wherever the name led
 *   (`RuntimeException`, an "Internal error" answer). A thread-safe (ZTS)
 *   build, where PHP resolves relative paths itself, is refused at
 *   construction.
 * - A `skill://` URI is looked up exactly in the URIs the walk built (each
 *   path segment percent-encoded), and the file served is the file walked:
 *   the handle `fopen()` returns must have its device and inode, whatever
 *   path resolution PHP made (a link raced in, a stale realpath-cache
 *   entry). Just before it is opened, its path must still `lstat` as that
 *   regular file and resolve to itself (`realpath()`).
 * - Digests are computed streaming and cached per worker by device, inode,
 *   size and times (one full page of files at most) — only for a file left
 *   untouched for 2 seconds.
 * - The frontmatter is read as a YAML subset: `key: value` scalars (plain,
 *   quoted, or `|`/`>` blocks) and one level of nested mapping
 *   (`metadata`); every value is a string, so a plain value YAML would read
 *   as another type (`yes`, `null`, `1.0`, a date…) must be quoted — and,
 *   to stay on the safe side of every YAML version, so must any plain value
 *   that starts with a digit (`'1st-class'`). Keys start with a letter or
 *   `_` and are no YAML word; only the whole lines within the first 64 KiB
 *   of a SKILL.md are read.
 * - `skills/list` counts and names in its cursor only the skills this call
 *   may see: a page never hints at a skill the Authorizer hides. One call
 *   walks at most 100 skills (listed or left out), so a page may be short
 *   and still carry a cursor; the Authorizer is asked once per skill
 *   directory examined, so it must stay cheap.
 */
final class Skills extends Extension
{
   /** The capability key. */
   private const string KEY = 'io.modelcontextprotocol/skills';
   /** The URI scheme of the skill resources. */
   private const string SCHEME = 'skill://';
   /** The most skills (or directory entries) one page carries. */
   private const int PAGE = 50;
   /** The most skills one `skills/list` call walks — listed or left out. */
   private const int ATTEMPTS = self::PAGE * 2;
   /** The most directory entries one skill may hold. */
   private const int ENTRIES = 512;
   /** The most bytes one skill may hold, its files summed. */
   private const int BYTES = 16_777_216;
   /** The deepest a skill's directories may nest. */
   private const int DEPTH = 8;
   /** The most digests a worker keeps: every file of one full page. */
   private const int DIGESTS = self::PAGE * self::ENTRIES;
   /** The most bytes of a SKILL.md read for its frontmatter. */
   private const int FRONTMATTER = 65_536;
   /** The most reported defects a worker remembers. */
   private const int REPORTS = 1024;
   /**
    * The media types by file extension; any other is
    * `application/octet-stream`.
    *
    * @var array<string,string>
    */
   private const array TYPES = [
      'md' => 'text/markdown',
      'markdown' => 'text/markdown',
      'txt' => 'text/plain',
      'csv' => 'text/csv',
      'html' => 'text/html',
      'htm' => 'text/html',
      'css' => 'text/css',
      'js' => 'text/javascript',
      'mjs' => 'text/javascript',
      'ts' => 'text/plain',
      'py' => 'text/x-python',
      'sh' => 'application/x-sh',
      'php' => 'text/x-php',
      'json' => 'application/json',
      'yaml' => 'application/yaml',
      'yml' => 'application/yaml',
      'xml' => 'application/xml',
      'toml' => 'application/toml',
      'svg' => 'image/svg+xml',
      'png' => 'image/png',
      'jpg' => 'image/jpeg',
      'jpeg' => 'image/jpeg',
      'gif' => 'image/gif',
      'webp' => 'image/webp',
      'pdf' => 'application/pdf',
      'zip' => 'application/zip'
   ];
   /**
    * Plain YAML values a YAML 1.1 or 1.2 core-schema parser reads as a
    * boolean or a null.
    *
    * @var array<int,string>
    */
   private const array WORDS = [
      'y', 'Y', 'yes', 'Yes', 'YES', 'n', 'N', 'no', 'No', 'NO',
      'true', 'True', 'TRUE', 'false', 'False', 'FALSE',
      'on', 'On', 'ON', 'off', 'Off', 'OFF',
      'null', 'Null', 'NULL', '~', '=', '<<'
   ];
   /**
    * The YAML double-quoted escapes of one character (`0` an int key).
    *
    * @var array<int|string,string>
    */
   private const array ESCAPES = [
      '0' => "\0", 'a' => "\x07", 'b' => "\x08", 't' => "\t", "\t" => "\t", 'n' => "\n", 'v' => "\x0B",
      'f' => "\x0C", 'r' => "\r", 'e' => "\x1B", ' ' => ' ', '"' => '"', '/' => '/', '\\' => '\\',
      'N' => "\u{85}", '_' => "\u{A0}", 'L' => "\u{2028}", 'P' => "\u{2029}"
   ];

   // * Config
   /** The root directory: one subdirectory per skill. */
   public private(set) string $root;
   /** Whether `resources/directory/read` is served (the `directoryRead` setting). */
   public private(set) bool $directoryRead;

   // * Data
   private null|Closure $Authorizer;
   private null|Closure $Reporter;

   // * Metadata
   /**
    * The digests computed, by device, inode, size and times (oldest first).
    *
    * @var array<string,string>
    */
   private array $digests = [];
   /**
    * The defects reported, by path and modification time (oldest first).
    *
    * @var array<string,true>
    */
   private array $reports = [];
   /** How many files this instance has hashed. */
   private int $hashes = 0;
   /** Whether PHP resolves relative paths itself: a thread-safe (ZTS) build. */
   private static bool $threaded = (bool) PHP_ZTS;


   /**
    * @param string $root The directory holding one subdirectory per skill.
    * @param bool $directoryRead Serve `resources/directory/read` (advertised as `directoryRead`).
    * @param int $TTL `ttlMs` of every answer, in milliseconds.
    * @param string $scope `cacheScope` of every answer: `private` or `public`.
    * @param null|Closure $Authorizer `fn (string $name, mixed $context): bool` — whether this call may see the skill.
    * @param null|Closure $Reporter `fn (Throwable $Throwable, array $request, mixed $context): void` — skills left out, and a working directory the walks cannot come back to.
    *
    * @throws InvalidArgumentException A root that is not a directory, an
    *         `Authorizer` with the `public` scope, a negative `$TTL` or a
    *         `$scope` other than `private` or `public`.
    * @throws RuntimeException A thread-safe (ZTS) PHP build: it resolves
    *         relative paths itself, so no walk could be anchored.
    */
   public function __construct (
      string $root,
      bool $directoryRead = false,
      int $TTL = 0,
      string $scope = 'private',
      null|Closure $Authorizer = null,
      null|Closure $Reporter = null
   )
   {
      // ? A thread-safe build keeps a working directory per thread and
      //   resolves every relative path itself, from its string: a walk could
      //   never read a directory from inside it
      if (self::$threaded) {
         throw new RuntimeException('MCP Skills: this PHP build is thread-safe (ZTS), which resolves relative paths itself — skills are walked anchored to their directories only on a non-thread-safe (NTS) build.');
      }
      // ? Answers scoped per caller are never shared across them
      if ($Authorizer !== null && $scope === 'public') {
         throw new InvalidArgumentException("MCP Skills: an Authorizer scopes the answers per caller, so the cache scope cannot be 'public'.");
      }
      // ?
      $real = realpath($root);
      if ($real === false || is_dir($real) === false) {
         throw new InvalidArgumentException("MCP Skills: the root '{$root}' is not a directory.");
      }

      // * Config
      $this->root = $real;
      $this->directoryRead = $directoryRead;

      // * Data
      $this->Authorizer = $Authorizer;
      $this->Reporter = $Reporter;

      // !
      $Methods = [
         'skills/list' => fn (array $params, mixed $context): array => $this->list($params, $context),
         'skills/get' => fn (array $params, mixed $context): array => $this->get($params, $context)
      ];
      if ($directoryRead) {
         $Methods['resources/directory/read'] = fn (array $params, mixed $context): array => $this->browse($params, $context);
      }

      parent::__construct(
         key: self::KEY,
         settings: ['directoryRead' => $directoryRead],
         Methods: $Methods,
         prefixes: [self::SCHEME],
         Reader: fn (string $URI, mixed $context): array => $this->read($URI, $context),
         TTL: $TTL,
         scope: $scope
      );
   }

   /**
    * The unknown-skill answer — for a skill denied too, so both read alike.
    */
   private static function refuse (string $URI): Fault
   {
      return new Fault(JSON::INVALID_PARAMS, "No skill is served at {$URI}");
   }

   /**
    * Whether a name is a skill name: 1–64 of `[a-z0-9-]`, no leading,
    * trailing or double hyphen.
    */
   private static function check (string $name): bool
   {
      return strlen($name) <= 64 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $name) === 1;
   }

   /**
    * The opaque cursor after an entry name.
    */
   private static function mark (string $name): string
   {
      return rtrim(strtr(base64_encode("v1:{$name}"), '+/', '-_'), '=');
   }

   /**
    * The entry name a cursor stands after, or null for a tampered one.
    */
   private static function resolve (mixed $cursor): null|string
   {
      // ?
      if (is_string($cursor) === false || preg_match('/\A[A-Za-z0-9_-]{4,512}\z/', $cursor) !== 1) {
         return null;
      }

      // !
      $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

      // ?
      if ($decoded === false || str_starts_with($decoded, 'v1:') === false) {
         return null;
      }
      $name = substr($decoded, 3);
      if ($name === '' || str_contains($name, '/') || str_contains($name, "\0") || preg_match('//u', $name) !== 1) {
         return null;
      }

      // :
      return $name;
   }

   /**
    * The URI of a file or directory of a skill: each path segment
    * percent-encoded; the skill's own directory has no trailing slash.
    */
   private static function locate (string $name, string $relative): string
   {
      // ?: The skill's own directory
      if ($relative === '') {
         $scheme = self::SCHEME;

         return "{$scheme}{$name}";
      }

      // !
      $segments = explode('/', $relative);
      foreach ($segments as $index => $segment) {
         $segments[$index] = rawurlencode($segment);
      }
      $path = implode('/', $segments);

      // :
      $scheme = self::SCHEME;

      return "{$scheme}{$name}/{$path}";
   }

   /**
    * The media type of a file, from its extension.
    */
   private static function classify (string $relative): string
   {
      // !
      $base = substr($relative, (int) strrpos("/{$relative}", '/'));
      $dot = strrpos($base, '.');

      // :
      return $dot === false || $dot === 0
         ? 'application/octet-stream'
         : self::TYPES[strtolower(substr($base, $dot + 1))] ?? 'application/octet-stream';
   }

   /**
    * The skill name a `skill://` URI starts with (its first segment), or
    * null when it does not name one.
    */
   private static function own (string $URI): null|string
   {
      // ?
      if (str_starts_with($URI, self::SCHEME) === false) {
         return null;
      }

      // !
      $rest = substr($URI, strlen(self::SCHEME));
      $slash = strpos($rest, '/');
      $name = $slash === false ? $rest : substr($rest, 0, $slash);

      // :
      return self::check($name) ? $name : null;
   }

   /**
    * The frontmatter of a `SKILL.md`, read as the YAML subset this helper
    * serves.
    *
    * @return array<string,string|array<string,string>>
    *
    * @throws UnexpectedValueException What the subset does not read.
    */
   private static function parse (string $text): array
   {
      // ! A BOM, CRLF and CR line breaks tolerated
      if (str_starts_with($text, "\xEF\xBB\xBF")) {
         $text = substr($text, 3);
      }
      $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));

      // ? The block between two `---` lines
      if (rtrim($lines[0], " \t") !== '---') {
         throw new UnexpectedValueException('SKILL.md does not begin with a --- frontmatter line');
      }
      $end = null;
      $total = count($lines);
      for ($index = 1; $index < $total; $index++) {
         if (rtrim($lines[$index], " \t") === '---') {
            $end = $index;

            break;
         }
      }
      if ($end === null) {
         throw new UnexpectedValueException('the frontmatter is not closed by a --- line within the first 64 KiB');
      }
      $block = array_slice($lines, 1, $end - 1);
      if (preg_match('//u', implode("\n", $block)) !== 1) {
         throw new UnexpectedValueException('the frontmatter is not valid UTF-8');
      }

      // @@
      $fields = [];
      $count = count($block);
      $line = 0;
      while ($line < $count) {
         $current = $block[$line];
         // ? Blank and comment lines
         if (self::skip($current)) {
            $line++;

            continue;
         }
         if ($current[0] === ' ' || $current[0] === "\t") {
            $number = $line + 2;

            throw new UnexpectedValueException("unexpected indentation at line {$number} (a value continued on another line? quote it on one line or use | or >)");
         }

         [$key, $rest] = self::split($current);
         if (array_key_exists($key, $fields)) {
            throw new UnexpectedValueException("the key '{$key}' is given twice");
         }
         $line++;

         // ? A block scalar
         if (preg_match('/\A([|>])([+-]?)[ \t]*(?:#.*)?\z/', $rest, $Header) === 1) {
            [$fields[$key], $line] = self::fold($block, $line, $Header[1], $Header[2]);

            continue;
         }
         // ? A nested mapping
         if ($rest === '' || $rest[0] === '#') {
            [$fields[$key], $line] = self::nest($block, $line, $key);

            continue;
         }

         $fields[$key] = self::evaluate($rest, $key);
      }

      // :
      return $fields;
   }

   /**
    * Whether a frontmatter line is blank or a comment.
    */
   private static function skip (string $line): bool
   {
      // !
      $trimmed = trim($line, " \t");

      // :
      return $trimmed === '' || $trimmed[0] === '#';
   }

   /**
    * A `key: value` line split into its key and the rest (trimmed).
    *
    * @return array{0:string,1:string}
    *
    * @throws UnexpectedValueException A line that is not one.
    */
   private static function split (string $line): array
   {
      // ?
      if (preg_match('/\A([A-Za-z0-9_][A-Za-z0-9_.-]*)[ \t]*:(?:[ \t]+(.*))?\z/', $line, $Match) !== 1) {
         throw new UnexpectedValueException('only `key: value` lines are read (no sequences, flow collections or complex keys)');
      }
      // ? A key YAML reads as another type would not be a JSON object key
      if (in_array($Match[1], self::WORDS, true) || ctype_digit($Match[1][0])) {
         throw new UnexpectedValueException("the key '{$Match[1]}' is read by YAML as a boolean, null or number: keys start with a letter or _");
      }

      // :
      return [$Match[1], trim($Match[2] ?? '', " \t")];
   }

   /**
    * One level of nested mapping of scalars, under `$key`.
    *
    * @param array<int,string> $block
    *
    * @return array{0:array<string,string>,1:int} The mapping and the next line.
    *
    * @throws UnexpectedValueException
    */
   private static function nest (array $block, int $line, string $key): array
   {
      // !
      $mapping = [];
      $indent = null;
      $count = count($block);

      // @@
      while ($line < $count) {
         $current = $block[$line];
         if (self::skip($current)) {
            $line++;

            continue;
         }
         $lead = strspn($current, ' ');
         // ? Back at the top level
         if ($lead === 0 && $current[0] !== "\t") {
            break;
         }
         if ($current[$lead] === "\t" || ($indent !== null && $lead !== $indent)) {
            throw new UnexpectedValueException("the mapping '{$key}' is indented unevenly or nested deeper than one level");
         }
         $indent = $lead;

         [$inner, $rest] = self::split(substr($current, $lead));
         if ($rest === '' || $rest[0] === '#' || $rest[0] === '|' || $rest[0] === '>') {
            throw new UnexpectedValueException("the mapping '{$key}' holds only one-line values (one level deep)");
         }
         if (array_key_exists($inner, $mapping)) {
            throw new UnexpectedValueException("the key '{$key}.{$inner}' is given twice");
         }
         $mapping[$inner] = self::evaluate($rest, "{$key}.{$inner}");
         $line++;
      }

      // ? An empty value is a null
      if ($mapping === []) {
         throw new UnexpectedValueException("the key '{$key}' has no value (YAML reads it as null; quote an empty string)");
      }

      // :
      return [$mapping, $line];
   }

   /**
    * A block scalar (`|` literal, `>` folded) with its chomping indicator.
    *
    * @param array<int,string> $block
    *
    * @return array{0:string,1:int} The value and the next line.
    */
   private static function fold (array $block, int $line, string $style, string $chomping): array
   {
      // !
      $count = count($block);
      $indent = null;
      $lines = [];

      // @@ The content lines: indented more than the key
      while ($line < $count) {
         $current = $block[$line];
         if (trim($current, " \t") === '') {
            $lines[] = '';
            $line++;

            continue;
         }
         $lead = strspn($current, ' ');
         if ($indent === null) {
            if ($lead === 0) {
               break;
            }
            $indent = $lead;
         }
         if ($lead < $indent) {
            break;
         }
         $lines[] = substr($current, $indent);
         $line++;
      }
      // ! The trailing empty lines, kept apart for chomping
      $trailing = 0;
      while ($lines !== [] && $lines[count($lines) - 1] === '') {
         $trailing++;
         unset($lines[count($lines) - 1]);
      }

      // @
      if ($style === '|') {
         $body = implode("\n", $lines);
      }
      else {
         $body = '';
         $empty = 0;
         $start = true;
         $more = false;
         foreach ($lines as $content) {
            if ($content === '') {
               $empty++;

               continue;
            }
            $spaced = $content[0] === ' ' || $content[0] === "\t";
            if ($start) {
               $body .= str_repeat("\n", $empty);
            }
            else if ($spaced || $more) {
               $body .= str_repeat("\n", $empty + 1);
            }
            else {
               $body .= $empty === 0 ? ' ' : str_repeat("\n", $empty);
            }
            $body .= $content;
            $start = false;
            $more = $spaced;
            $empty = 0;
         }
      }

      // :
      $value = match ($chomping) {
         '-' => $body,
         '+' => $body . str_repeat("\n", ($body === '' ? 0 : 1) + $trailing),
         default => $body === '' ? '' : "{$body}\n"
      };

      return [$value, $line];
   }

   /**
    * A one-line scalar: single-quoted, double-quoted or plain — a plain one
    * only when every YAML parser reads it as this same string.
    *
    * @throws UnexpectedValueException
    */
   private static function evaluate (string $rest, string $key): string
   {
      // ? Single-quoted: `''` is a quote
      if ($rest[0] === "'") {
         $value = '';
         $offset = 1;
         while (true) {
            $quote = strpos($rest, "'", $offset);
            if ($quote === false) {
               throw new UnexpectedValueException("the value of '{$key}' opens a quote it does not close on the same line");
            }
            $value .= substr($rest, $offset, $quote - $offset);
            if (($rest[$quote + 1] ?? '') === "'") {
               $value .= "'";
               $offset = $quote + 2;

               continue;
            }
            $offset = $quote + 1;

            break;
         }
         self::close(substr($rest, $offset), $key);

         return $value;
      }
      // ? Double-quoted: YAML escapes
      if ($rest[0] === '"') {
         return self::unescape($rest, $key);
      }

      // ? A plain value: never an indicator first
      if (
         str_contains('[]{},&*!|>%@`\'"', $rest[0])
         || (str_contains('-?:', $rest[0]) && (strlen($rest) === 1 || $rest[1] === ' ' || $rest[1] === "\t"))
      ) {
         throw new UnexpectedValueException("the value of '{$key}' starts with a YAML indicator: quote it");
      }
      // ! A comment cut off
      if (preg_match('/[ \t]#/', $rest, $Comment, PREG_OFFSET_CAPTURE) === 1) {
         $rest = rtrim(substr($rest, 0, $Comment[0][1]), " \t");
      }
      // ? Never a mapping inside
      if (str_contains($rest, ': ') || str_contains($rest, ":\t") || str_ends_with($rest, ':')) {
         throw new UnexpectedValueException("the value of '{$key}' holds ': ': quote it");
      }
      // ? Never what a YAML parser reads as another type
      if (
         in_array($rest, self::WORDS, true)
         || preg_match('/\A[-+]?(?:\.?[0-9]|\.(?:inf|Inf|INF)\z)/', $rest) === 1
         || preg_match('/\A\.(?:nan|NaN|NAN)\z/', $rest) === 1
      ) {
         throw new UnexpectedValueException("the value of '{$key}' ('{$rest}') may be read by YAML as a boolean, null, number or date (a plain value starting with a digit included): quote it");
      }

      // :
      return $rest;
   }

   /**
    * What may follow a closing quote: blanks and a comment.
    *
    * @throws UnexpectedValueException
    */
   private static function close (string $tail, string $key): void
   {
      if (preg_match('/\A(?:[ \t]+#.*|[ \t]*)\z/', $tail) !== 1) {
         throw new UnexpectedValueException("the value of '{$key}' has text after its closing quote");
      }
   }

   /**
    * A double-quoted one-line YAML scalar, its escapes decoded.
    *
    * @throws UnexpectedValueException
    */
   private static function unescape (string $rest, string $key): string
   {
      // !
      $value = '';
      $length = strlen($rest);
      $offset = 1;

      // @@
      while ($offset < $length) {
         $character = $rest[$offset];
         if ($character === '"') {
            self::close(substr($rest, $offset + 1), $key);

            return $value;
         }
         if ($character !== '\\') {
            $value .= $character;
            $offset++;

            continue;
         }

         $escape = $rest[$offset + 1] ?? '';
         if (isset(self::ESCAPES[$escape])) {
            $value .= self::ESCAPES[$escape];
            $offset += 2;

            continue;
         }
         $digits = match ($escape) {
            'x' => 2,
            'u' => 4,
            'U' => 8,
            default => 0
         };
         $hex = substr($rest, $offset + 2, $digits);
         if ($digits === 0 || strlen($hex) !== $digits || preg_match('/\A[0-9A-Fa-f]+\z/', $hex) !== 1) {
            throw new UnexpectedValueException("the value of '{$key}' has an escape YAML does not define");
         }
         $value .= self::encode((int) hexdec($hex), $key);
         $offset += 2 + $digits;
      }

      // :
      throw new UnexpectedValueException("the value of '{$key}' opens a quote it does not close on the same line");
   }

   /**
    * A code point as UTF-8.
    *
    * @throws UnexpectedValueException A negative value, a surrogate or a value past Unicode.
    */
   private static function encode (int $code, string $key): string
   {
      // ?
      if ($code < 0 || ($code >= 0xD800 && $code <= 0xDFFF) || $code > 0x10FFFF) {
         throw new UnexpectedValueException("the value of '{$key}' escapes a code point that is not a character");
      }

      // :
      return match (true) {
         $code < 0x80 => chr($code),
         $code < 0x800 => chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F)),
         $code < 0x10000 => chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F)),
         default => chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F))
            . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F))
      };
   }

   /**
    * Whether this call may see a skill.
    */
   private function authorize (string $name, mixed $context): bool
   {
      return $this->Authorizer === null || ($this->Authorizer)($name, $context) === true;
   }

   /**
    * Tell the Reporter a skill is left out — once per path and modification
    * time; an exception the Reporter raises is dropped.
    *
    * @param array<string,mixed> $request
    */
   private function report (string $reason, string $path, int $time, array $request, mixed $context): void
   {
      // ?
      if ($this->Reporter === null) {
         return;
      }
      $key = "{$path}:{$time}";
      if (isset($this->reports[$key])) {
         return;
      }

      // !
      $this->reports[$key] = true;
      if (count($this->reports) > self::REPORTS) {
         unset($this->reports[array_key_first($this->reports)]);
      }

      // @
      try {
         ($this->Reporter)(new RuntimeException("MCP Skills: {$reason}"), $request, $context);
      }
      catch (Abandonment $Abandonment) {
         throw $Abandonment;
      }
      catch (Throwable) {
         // ! Dropped: the answer still goes out
      }
   }

   /**
    * The skill names in the root, sorted: the directories (never links)
    * named as skills are.
    *
    * @return array<int,string>
    */
   private function scan (): array
   {
      // !
      $Directory = @opendir($this->root);

      // ?
      if ($Directory === false) {
         return [];
      }

      // @@
      $names = [];
      while (($entry = readdir($Directory)) !== false) {
         if (self::check($entry) === false) {
            continue;
         }
         $Stat = @lstat("{$this->root}/{$entry}");
         if ($Stat !== false && ($Stat['mode'] & 0o170000) === 0o040000) {
            $names[] = $entry;
         }
      }
      closedir($Directory);
      sort($names, SORT_STRING);

      // :
      return $names;
   }

   /**
    * Leave for `/` — or, where `open_basedir` keeps the worker out of `/`,
    * for the skills root: outside every skill either way.
    *
    * @return null|string The directory left at; null when neither can be
    *         entered (the worker stays where it is).
    */
   private function leave (): null|string
   {
      // ?: `/`
      if (@chdir('/')) {
         return '/';
      }

      // :
      return @chdir($this->root) ? $this->root : null;
   }

   /**
    * Whether the working directory is the very directory recorded: the same
    * device and inode, read afresh by a relative `lstat` — the working
    * directory itself, whatever names it now.
    *
    * @param array<int|string,int> $Recorded
    *
    * @phpstan-impure The working directory can change between two calls.
    */
   private function recognize (array $Recorded): bool
   {
      // !
      clearstatcache();
      $Here = @lstat('.');

      // :
      return $Here !== false && $Here['dev'] === $Recorded['dev'] && $Here['ino'] === $Recorded['ino'];
   }

   /**
    * Walk a skill's directory within the entry, depth and size limits,
    * anchored to the directories it enters: each one is entered with
    * `chdir()` and read only while the working directory is the very
    * directory its `lstat` found (its parent's `lstat` of it; for the skill's
    * own, the `lstat` of it in the root) — same type, device and inode — and
    * each of its entries is `lstat`ed by name from inside it (`./<entry>`).
    * So every file recorded is an entry of one of the skill's own
    * directories, whatever its path resolves to meanwhile: a directory
    * swapped (for a link, or for another directory) between its `lstat` and
    * its entry leaves the skill out. No link is followed.
    *
    * The worker's working directory is left by its name and come back to by
    * its name — stayed in only while it is the very directory left (the
    * device and inode of its relative `lstat` before the walk); no Reporter
    * runs while it is changed. One this worker cannot read, or enter again
    * by its name (removed, closed to its user — itself or a directory above
    * it —, outside `open_basedir`), is one the walk cannot come back to: it
    * goes from, and back to, `/` — or, where `open_basedir` keeps the worker
    * out of `/`, the skills root — instead, where relative paths resolve
    * from then on, and reports it once. One whose name leads to another
    * directory when it is entered again, or that cannot be entered once the
    * skill is walked (removed meanwhile), fails the call and leaves the
    * worker at `/` (or the skills root) too: never inside the skill, never
    * wherever the name led.
    *
    * @param array<string,mixed> $request
    *
    * @return null|array{base:string,files:array<string,array<int|string,int>>,directories:array<string,true>}
    *         Null for a skill not served (reported when it is one).
    *
    * @throws RuntimeException The working directory's name leads to another
    *         directory when it is entered again (nothing walked), or the walk
    *         cannot come back to it (removed, or renamed, meanwhile) — the
    *         worker left at `/` (or the skills root); or a working directory
    *         that cannot be read or entered again has neither `/` nor the
    *         skills root to give way to (nothing walked).
    */
   private function walk (string $name, array $request, mixed $context): null|array
   {
      // !
      $base = "{$this->root}/{$name}";
      clearstatcache();
      $Stat = @lstat($base);

      // ? Not a directory: no skill
      if ($Stat === false || ($Stat['mode'] & 0o170000) !== 0o040000) {
         return null;
      }

      // ! The way back: the working directory's name, then the directory
      //   itself — a relative lstat is the working directory, whatever names
      //   it now
      $origin = getcwd();
      $Home = @lstat('.');
      $lost = null;
      // ? One this worker cannot read, or enter again by its name (removed,
      //   closed to its user, outside open_basedir), is one the walk cannot
      //   come back to: it goes from — and back to — `/` (or the skills root)
      //   instead, where relative paths resolve from then on; reported once
      //   the walk is back
      if ($origin === false || $Home === false || @chdir($origin) === false) {
         $lost = $origin === false ? '' : $origin;
         $origin = $this->leave();
         clearstatcache();
         $Home = @lstat('.');
         if ($origin === null || $Home === false) {
            throw new RuntimeException("MCP Skills: the working directory cannot be read or entered again, and neither '/' nor the skills root can be entered instead, so the skill '{$name}' is not walked.");
         }
      }
      // ? Entered again by its name: the very directory left — never the one
      //   the name leads to now (renamed meanwhile)
      else if ($this->recognize($Home) === false) {
         $left = $this->leave();
         $where = $left === null ? 'where its name led' : "at '{$left}'";

         throw new RuntimeException("MCP Skills: the working directory '{$origin}' names another directory now, so the skill '{$name}' is not walked — the worker is left {$where}.");
      }

      // !
      $files = [];
      $directories = ['' => true];
      $inodes = ['' => $Stat];
      $levels = ['' => 0];
      $pending = [''];
      $entries = 0;
      $reason = null;
      // @@ Each directory entered, then read from inside it
      try {
         while ($pending !== [] && $reason === null) {
            $relative = (string) array_pop($pending);
            $Found = $inodes[$relative];

            // ? Entered, and the very directory its lstat found — whatever the
            //   path resolved to (a link swapped in, another directory)
            clearstatcache();
            if (@chdir($relative === '' ? $base : "{$base}/{$relative}") === false) {
               $reason = 'a directory cannot be read.';

               break;
            }
            $Here = @lstat('.');
            if (
               $Here === false
               || ($Here['mode'] & 0o170000) !== 0o040000
               || $Here['dev'] !== $Found['dev']
               || $Here['ino'] !== $Found['ino']
            ) {
               $reason = 'a directory changed while it was walked.';

               break;
            }
            $Directory = @opendir('.');
            if ($Directory === false) {
               $reason = 'a directory cannot be read.';

               break;
            }
            while (($entry = readdir($Directory)) !== false) {
               if ($entry === '.' || $entry === '..') {
                  continue;
               }
               // ? The entry bound: the 513th entry stops the walk
               if (++$entries > self::ENTRIES) {
                  $reason = 'more than 512 entries.';

                  break;
               }
               // ? Dot entries and names that are not UTF-8 are not served
               if ($entry[0] === '.' || preg_match('//u', $entry) !== 1) {
                  continue;
               }

               // ! By its name, from inside the directory entered
               $Entry = @lstat("./{$entry}");
               if ($Entry === false) {
                  continue;
               }
               $child = $relative === '' ? $entry : "{$relative}/{$entry}";
               $type = $Entry['mode'] & 0o170000;
               if ($type === 0o040000) {
                  if ($levels[$relative] + 1 > self::DEPTH) {
                     $reason = 'directories nested deeper than 8 levels.';

                     break;
                  }
                  $directories[$child] = true;
                  $inodes[$child] = $Entry;
                  $levels[$child] = $levels[$relative] + 1;
                  $pending[] = $child;
               }
               else if ($type === 0o100000) {
                  $files[$child] = $Entry;
               }
            }
            closedir($Directory);
         }
      }
      finally {
         // ! Back to the very directory left, by its name, before anything
         //   else runs — never to another one the name leads to now; when it
         //   cannot be (removed or renamed meanwhile), out of the skill at least
         if (@chdir($origin) === false || $this->recognize($Home) === false) {
            $left = $this->leave();
            $where = $left === null ? 'in the last directory it entered' : "at '{$left}'";

            throw new RuntimeException("MCP Skills: the walk of the skill '{$name}' cannot come back to the working directory '{$origin}' (removed, or its name leads to another directory now) — the worker is left {$where}.");
         }
      }

      // ? A working directory lost to this worker: told once, now that the
      //   walk is back
      if ($lost !== null) {
         $named = $lost === '' ? 'the working directory' : "the working directory '{$lost}'";
         $this->report(
            "{$named} cannot be read or entered again (removed, closed to this worker's user or outside open_basedir), so the walks leave the worker at '{$origin}' — relative paths resolve from there on.",
            $lost, 0, $request, $context
         );
      }
      // ? A directory that cannot be walked
      if ($reason !== null) {
         $this->report("the skill '{$name}' is left out: {$reason}", $base, $Stat['mtime'], $request, $context);

         return null;
      }
      // ? Its SKILL.md
      if (isset($files['SKILL.md']) === false) {
         $this->report("the skill '{$name}' is left out: it has no SKILL.md file.", $base, $Stat['mtime'], $request, $context);

         return null;
      }
      // ? The size bound, from the walk's own stat
      $bytes = 0;
      foreach ($files as $Entry) {
         $bytes += $Entry['size'];
      }
      if ($bytes > self::BYTES) {
         $this->report("the skill '{$name}' is left out: more than 16 MiB.", $base, $Stat['mtime'], $request, $context);

         return null;
      }

      ksort($files, SORT_STRING);
      ksort($directories, SORT_STRING);

      // :
      return ['base' => $base, 'files' => $files, 'directories' => $directories];
   }

   /**
    * Open a walked file — only when the file opened is the regular file the
    * walk recorded: `fstat()` of the handle must give its device and inode,
    * whatever path resolution `fopen()` made (a link raced in, a stale entry
    * of PHP's realpath cache). Before the open, its path must still `lstat`
    * as that regular file and resolve to itself (`realpath()`: no link on it,
    * no realpath-cache entry leading elsewhere) — a resolution out of the
    * skill already in place is refused before anything is opened.
    *
    * @param array{base:string,files:array<string,array<int|string,int>>,directories:array<string,true>} $Skill
    *
    * @return null|array{0:resource,1:array<int|string,int>}
    */
   private function open (array $Skill, string $relative): null|array
   {
      // !
      $path = "{$Skill['base']}/{$relative}";
      $Walked = $Skill['files'][$relative] ?? null;

      // ?
      if ($Walked === null) {
         return null;
      }

      // ? Still the regular file walked, on a path that resolves to itself:
      //   never open what may block (a FIFO swapped in after the walk would
      //   hold the worker in fopen), nor what PHP resolves elsewhere
      clearstatcache();
      $Now = @lstat($path);
      if (
         $Now === false
         || ($Now['mode'] & 0o170000) !== 0o100000
         || $Now['dev'] !== $Walked['dev']
         || $Now['ino'] !== $Walked['ino']
         || realpath($path) !== $path
      ) {
         return null;
      }

      // !
      $handle = @fopen($path, 'rb');
      if ($handle === false) {
         return null;
      }
      $Opened = fstat($handle);

      // ? The file opened is the file walked — whatever fopen() resolved
      if (
         $Opened === false
         || ($Opened['mode'] & 0o170000) !== 0o100000
         || $Opened['dev'] !== $Walked['dev']
         || $Opened['ino'] !== $Walked['ino']
         || $Opened['size'] > self::BYTES
      ) {
         fclose($handle);

         return null;
      }

      // :
      return [$handle, $Opened];
   }

   /**
    * A walked file's digest and size: streamed through SHA-256, cached by
    * device, inode, size and times once the file is 2 seconds untouched.
    *
    * @param array{base:string,files:array<string,array<int|string,int>>,directories:array<string,true>} $Skill
    *
    * @return null|array{digest:string,size:int}
    */
   private function digest (array $Skill, string $relative): null|array
   {
      // !
      $Opened = $this->open($Skill, $relative);

      // ?
      if ($Opened === null) {
         return null;
      }

      // !
      [$handle, $Stat] = $Opened;
      $size = $Stat['size'];
      $key = "{$Stat['dev']}:{$Stat['ino']}:{$size}:{$Stat['mtime']}:{$Stat['ctime']}";

      // ?: Cached — moved to the newest end
      if (isset($this->digests[$key])) {
         fclose($handle);
         $digest = $this->digests[$key];
         unset($this->digests[$key]);
         $this->digests[$key] = $digest;

         return ['digest' => $digest, 'size' => $size];
      }

      // @ Streamed, never loaded whole
      $Context = hash_init('sha256');
      $hashed = $size === 0 ? 0 : hash_update_stream($Context, $handle, $size);
      fclose($handle);
      $this->hashes++;
      // ? The file shrank under the hash
      if ($hashed !== $size) {
         return null;
      }
      $hex = hash_final($Context);
      $digest = "sha256:{$hex}";

      // ! Cached only when its times can no longer hide a same-second rewrite
      if (time() - max($Stat['mtime'], $Stat['ctime']) >= 2) {
         $this->digests[$key] = $digest;
         if (count($this->digests) > self::DIGESTS) {
            unset($this->digests[array_key_first($this->digests)]);
         }
      }

      // :
      return ['digest' => $digest, 'size' => $size];
   }

   /**
    * A skill as `skills/list` and `skills/get` publish it — after the
    * Authorizer, the walk, the size bound and the frontmatter, its files
    * hashed — and its walk; null for a skill not served.
    *
    * @param array<string,mixed> $request
    *
    * @return null|array{0:array<string,mixed>,1:array{base:string,files:array<string,array<int|string,int>>,directories:array<string,true>}}
    */
   private function describe (string $name, array $request, mixed $context): null|array
   {
      // ? The Authorizer first: a skill denied is never walked
      if ($this->authorize($name, $context) === false) {
         return null;
      }

      // :
      return $this->examine($name, $request, $context);
   }

   /**
    * A skill the Authorizer allowed, as `describe()` publishes it — walked,
    * bounded, its frontmatter parsed and its files hashed; null for a skill
    * left out.
    *
    * @param array<string,mixed> $request
    *
    * @return null|array{0:array<string,mixed>,1:array{base:string,files:array<string,array<int|string,int>>,directories:array<string,true>}}
    */
   private function examine (string $name, array $request, mixed $context): null|array
   {
      // ! The walk, within its bounds
      $Skill = $this->walk($name, $request, $context);
      if ($Skill === null) {
         return null;
      }

      // ! The frontmatter
      $Opened = $this->open($Skill, 'SKILL.md');
      if ($Opened === null) {
         $this->report("the skill '{$name}' is left out: its SKILL.md cannot be read.", $Skill['base'], 0, $request, $context);

         return null;
      }
      [$handle, $Stat] = $Opened;
      // (its frontmatter only: the head of the file, never the whole body)
      $text = (string) stream_get_contents($handle, self::FRONTMATTER + 1);
      fclose($handle);
      // ? A file longer than the bound: only its whole lines within it (LF, CRLF or CR)
      if (strlen($text) > self::FRONTMATTER) {
         $head = substr($text, 0, self::FRONTMATTER);
         $cut = max(strrpos($head, "\n"), strrpos($head, "\r"));
         $text = $cut === false ? '' : substr($text, 0, $cut + 1);
      }
      try {
         $frontmatter = self::parse($text);
         $description = $frontmatter['description'] ?? null;
         if (($frontmatter['name'] ?? null) !== $name) {
            throw new UnexpectedValueException("its name must equal its directory, '{$name}'");
         }
         if (
            is_string($description) === false
            || $description === ''
            || preg_match_all('/./su', $description) > 1024
         ) {
            throw new UnexpectedValueException('its description must be 1 to 1024 characters');
         }
      }
      catch (UnexpectedValueException $Exception) {
         $this->report(
            "the skill '{$name}' is left out: SKILL.md frontmatter — {$Exception->getMessage()}.",
            "{$Skill['base']}/SKILL.md", $Stat['mtime'], $request, $context
         );

         return null;
      }

      // @@ The manifest: every file the walk kept, SKILL.md included
      $resources = [];
      $bytes = 0;
      foreach ($Skill['files'] as $relative => $Walked) {
         $Digested = $this->digest($Skill, $relative);
         if ($Digested === null) {
            $this->report(
               "the skill '{$name}' is left out: the file '{$relative}' cannot be read.",
               "{$Skill['base']}/{$relative}", $Walked['mtime'], $request, $context
            );

            return null;
         }
         $bytes += $Digested['size'];
         $resources[] = ['uri' => self::locate($name, $relative), 'digest' => $Digested['digest'], 'size' => $Digested['size']];
      }
      // ? The size bound, again on what was hashed
      if ($bytes > self::BYTES) {
         $this->report("the skill '{$name}' is left out: more than 16 MiB.", $Skill['base'], 0, $request, $context);

         return null;
      }

      // :
      return [
         ['uri' => self::locate($name, 'SKILL.md'), 'frontmatter' => $frontmatter, 'resources' => $resources],
         $Skill
      ];
   }

   /**
    * `skills/list`: a page of the skills this call may see.
    *
    * @param array<int|string,mixed> $params
    *
    * @return array<string,mixed>
    *
    * @throws Fault A cursor this server did not give.
    */
   private function list (array $params, mixed $context): array
   {
      // !
      $after = null;
      if (array_key_exists('cursor', $params) && $params['cursor'] !== null) {
         $after = self::resolve($params['cursor']);
         if ($after === null) {
            throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: cursor');
         }
      }
      $request = ['jsonrpc' => '2.0', 'method' => 'skills/list', 'params' => $params];

      // @@ One page of the skills this call may see: only a skill the
      //    Authorizer allows is walked, counted or named by the cursor, so a
      //    denied name never leaks; at most ATTEMPTS skills are walked
      $skills = [];
      $attempts = 0;
      $last = null;
      $next = null;
      foreach ($this->scan() as $name) {
         if ($after !== null && strcmp($name, $after) <= 0) {
            continue;
         }
         if ($this->authorize($name, $context) === false) {
            continue;
         }
         // ? A full page, or the walks spent: a cursor after the last skill
         //   walked, now that another one may be seen
         if (count($skills) === self::PAGE || $attempts === self::ATTEMPTS) {
            $next = self::mark((string) $last);

            break;
         }

         $attempts++;
         $last = $name;
         $Described = $this->examine($name, $request, $context);
         if ($Described !== null) {
            $skills[] = $Described[0];
         }
      }

      // :
      $result = ['resultType' => 'complete', 'skills' => $skills];
      if ($next !== null) {
         $result['nextCursor'] = $next;
      }
      $result['ttlMs'] = $this->TTL;
      $result['cacheScope'] = $this->scope;

      return $result;
   }

   /**
    * `skills/get`: one skill, by the URI of its `SKILL.md`.
    *
    * @param array<int|string,mixed> $params
    *
    * @return array<string,mixed>
    *
    * @throws Fault
    */
   private function get (array $params, mixed $context): array
   {
      // !
      $URI = $params['uri'] ?? null;

      // ?
      if (is_string($URI) === false || $URI === '') {
         throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: uri (string) is required');
      }
      $name = self::own($URI);
      if ($name === null || $URI !== self::locate($name, 'SKILL.md')) {
         throw self::refuse($URI);
      }
      $Described = $this->describe($name, ['jsonrpc' => '2.0', 'method' => 'skills/get', 'params' => $params], $context);
      if ($Described === null) {
         throw self::refuse($URI);
      }

      // :
      return ['resultType' => 'complete', 'skill' => $Described[0], 'ttlMs' => $this->TTL, 'cacheScope' => $this->scope];
   }

   /**
    * `resources/read` of a `skill://` URI: one file of a skill this call may
    * see, as text when it is UTF-8, otherwise as a base64 blob.
    *
    * @return array<int,array<string,string>>
    *
    * @throws Fault
    */
   private function read (string $URI, mixed $context): array
   {
      // !
      $name = self::own($URI);
      $Described = $name === null
         ? null
         : $this->describe($name, ['jsonrpc' => '2.0', 'method' => 'resources/read', 'params' => ['uri' => $URI]], $context);

      // ?
      if ($name === null || $Described === null) {
         throw self::refuse($URI);
      }
      // ! The file, by the exact URI the walk built
      $Skill = $Described[1];
      $relative = null;
      foreach ($Skill['files'] as $file => $Walked) {
         if (self::locate($name, $file) === $URI) {
            $relative = $file;

            break;
         }
      }
      $Opened = $relative === null ? null : $this->open($Skill, $relative);
      if ($relative === null || $Opened === null) {
         throw self::refuse($URI);
      }

      // @
      [$handle, $Stat] = $Opened;
      $bytes = (string) stream_get_contents($handle, $Stat['size']);
      fclose($handle);
      $type = self::classify($relative);

      // :
      return [
         preg_match('//u', $bytes) === 1
            ? ['uri' => $URI, 'mimeType' => $type, 'text' => $bytes]
            : ['uri' => $URI, 'mimeType' => $type, 'blob' => base64_encode($bytes)]
      ];
   }

   /**
    * `resources/directory/read`: a page of one directory of a skill this
    * call may see — not recursive, subdirectories as `inode/directory`.
    *
    * @param array<int|string,mixed> $params
    *
    * @return array<string,mixed>
    *
    * @throws Fault
    */
   private function browse (array $params, mixed $context): array
   {
      // !
      $URI = $params['uri'] ?? null;

      // ?
      if (is_string($URI) === false || $URI === '') {
         throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: uri (string) is required');
      }
      $after = null;
      if (array_key_exists('cursor', $params) && $params['cursor'] !== null) {
         $after = self::resolve($params['cursor']);
         if ($after === null) {
            throw new Fault(JSON::INVALID_PARAMS, 'Invalid params: cursor');
         }
      }
      $name = self::own($URI);
      $Described = $name === null
         ? null
         : $this->describe($name, ['jsonrpc' => '2.0', 'method' => 'resources/directory/read', 'params' => $params], $context);
      if ($name === null || $Described === null) {
         throw self::refuse($URI);
      }
      // ! The directory, by the exact URI the walk built
      $Skill = $Described[1];
      $directory = null;
      foreach ($Skill['directories'] as $relative => $true) {
         if (self::locate($name, (string) $relative) === $URI) {
            $directory = (string) $relative;

            break;
         }
      }
      if ($directory === null) {
         foreach ($Skill['files'] as $relative => $Walked) {
            if (self::locate($name, $relative) === $URI) {
               throw new Fault(JSON::INVALID_PARAMS, "{$URI} is not a directory resource");
            }
         }

         throw self::refuse($URI);
      }

      // ! Its entries, by name
      $Entries = [];
      foreach ([$Skill['directories'], $Skill['files']] as $kind => $paths) {
         foreach ($paths as $relative => $value) {
            // (a numeric name is an int key: read back as the string it is)
            $relative = (string) $relative;
            $slash = strrpos($relative, '/');
            $parent = $slash === false ? '' : substr($relative, 0, $slash);
            if ($relative === '' || $parent !== $directory) {
               continue;
            }
            $entry = $slash === false ? $relative : substr($relative, $slash + 1);
            $Entries[$entry] = [
               'uri' => self::locate($name, $relative),
               'name' => $entry,
               'mimeType' => $kind === 0 ? 'inode/directory' : self::classify($relative)
            ];
         }
      }
      ksort($Entries, SORT_STRING);

      // @@ One page
      $resources = [];
      $next = null;
      $last = null;
      foreach ($Entries as $entry => $Resource) {
         $entry = (string) $entry;
         if ($after !== null && strcmp($entry, $after) <= 0) {
            continue;
         }
         if (count($resources) === self::PAGE) {
            $next = self::mark((string) $last);

            break;
         }
         $resources[] = $Resource;
         $last = $entry;
      }

      // :
      $result = ['resultType' => 'complete', 'resources' => $resources];
      if ($next !== null) {
         $result['nextCursor'] = $next;
      }
      $result['ttlMs'] = $this->TTL;
      $result['cacheScope'] = $this->scope;

      return $result;
   }
}
