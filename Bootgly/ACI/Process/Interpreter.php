<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Process;


use const PHP_BINARY;
use const PREG_SPLIT_DELIM_CAPTURE;
use function basename;
use function count;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function function_exists;
use function get_defined_constants;
use function getcwd;
use function getmypid;
use function implode;
use function in_array;
use function ini_get;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function ltrim;
use function php_ini_loaded_file;
use function php_ini_scanned_files;
use function preg_match;
use function preg_split;
use function proc_close;
use function proc_open;
use function realpath;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use Throwable;


/**
 * The PHP interpreter of this process, as its command line started it.
 *
 * The CLI takes `-d`, `-n` and `-c` before `$_SERVER['argv']` exists, so a
 * process that runs itself again from `argv` alone starts another runtime than
 * the one its caller asked for.
 */
class Interpreter
{
   /** Short options that take a value: attached, or the next argument. */
   private const string VALUED = 'dc';
   /** Short options without a value that change the runtime. */
   private const string FLAGS = 'nCe';
   /** Short options without a value that change nothing here. */
   private const string INERT = 'qH';


   /**
    * Get the interpreter options this process was started with, ready to stand
    * between the binary and the script of another start. Settings that came
    * from `php.ini` are not among them.
    *
    * Call it before the process title is first set: the title is written over
    * the command line. Where `/proc/self/cmdline` cannot be read (no `/proc`,
    * or an `open_basedir` that leaves it out), `ps -ww -o args= -p <PID>` is
    * asked once and taken only when no option holds a space; otherwise nothing
    * is known and the list is empty.
    *
    * A relative `-c` becomes the `php.ini` PHP loaded from it: it counts from
    * the directory PHP was launched in, which the process may have left.
    *
    * @return array<int,string>
    */
   public static function inspect (): array
   {
      $line = @file_get_contents('/proc/self/cmdline');

      if ($line !== false && $line !== '') {
         $arguments = explode("\0", rtrim($line, "\0"));
      }
      else {
         $arguments = self::query();
      }

      // ?:
      if ($arguments === []) {
         return [];
      }

      $options = self::parse($arguments);
      $ini = php_ini_loaded_file();

      // ?: No `php.ini`: a relative `-c` has nothing to name
      if ($ini === false) {
         return $options;
      }

      // @@
      $count = count($options);
      for ($i = 0; $i < $count; $i++) {
         $option = $options[$i];

         // # The value apart
         if ($option === '-d' || $option === '--define') {
            $i++;
         }
         else if ($option === '-c' || $option === '--php-ini') {
            $i++;
            if (str_starts_with($options[$i], '/') === false) {
               $options[$i] = $ini;
            }
         }
         // # The value attached
         else if (preg_match('#^(?:-c=?+|--php-ini=)(?!/)#', $option) === 1) {
            $options[$i] = "-c{$ini}";
         }
      }

      // :
      return $options;
   }

   /**
    * Pick the options that change the runtime out of a PHP command line.
    *
    * Everything between the binary and the script is an interpreter option. An
    * option that is not modeled (`-r`, `-f`, `-a`, `--`) is left out — never
    * guessed at — and never a reason to stop looking for the ones that are.
    *
    * @param array<int,string> $arguments The whole command line, the binary first.
    *
    * @return array<int,string>
    */
   public static function parse (array $arguments): array
   {
      $options = [];
      $count = count($arguments);

      // @@
      for ($i = 1; $i < $count; $i++) {
         $argument = $arguments[$i];

         // ? The script — the options end here
         if ($argument === '' || $argument[0] !== '-') {
            break;
         }

         // ? A long name: `--define k=v`, `--define=k=v`, `--no-php-ini`
         if (str_starts_with($argument, '--')) {
            if ($argument === '--define' || $argument === '--php-ini') {
               if (isSet($arguments[$i + 1])) {
                  $options[] = $argument;
                  $options[] = $arguments[++$i];
               }
            }
            else if (
               str_starts_with($argument, '--define=')
               || str_starts_with($argument, '--php-ini=')
               || $argument === '--no-php-ini'
               || $argument === '--no-chdir'
               || $argument === '--profile-info'
            ) {
               $options[] = $argument;
            }
            continue;
         }

         // @@ Short ones, clustered or not: `-n`, `-d k=v`, `-dk=v`, `-nd k=v`
         $length = strlen($argument);
         for ($at = 1; $at < $length; $at++) {
            $letter = $argument[$at];

            // ? Its value ends the cluster
            if (str_contains(self::VALUED, $letter)) {
               $value = substr($argument, $at + 1);
               if ($value !== '') {
                  $options[] = "-{$letter}{$value}";
               }
               else if (isSet($arguments[$i + 1])) {
                  $options[] = "-{$letter}";
                  $options[] = $arguments[++$i];
               }
               break;
            }
            if (str_contains(self::FLAGS, $letter)) {
               $options[] = "-{$letter}";
            }
            // ? Not modeled: what follows may be its value
            else if (str_contains(self::INERT, $letter) === false) {
               break;
            }
         }
      }

      // :
      return $options;
   }

   /**
    * Fall back to `ps -ww -o args= -p <PID>` when `/proc/self/cmdline` cannot
    * be read (no `/proc`, or an `open_basedir` that hides it).
    *
    * Uses only trusted absolute `ps` paths with a scrubbed environment (safe
    * before privilege drop) and cross-verifies recovered options against the
    * running interpreter's live INI state so space-joined `ps` lines cannot
    * smuggle flags (`-n`, `-c`, `-d`).
    *
    * @return array<int,string>
    */
   private static function query (): array
   {
      if (function_exists('proc_open') === false || function_exists('getmypid') === false) {
         return [];
      }

      $pid = getmypid();
      $argv = $_SERVER['argv'] ?? null;
      if ($pid === false || is_array($argv) === false || $argv === []) {
         return [];
      }

      // ! Trusted absolute paths and scrubbed environment: `inspect()` runs
      //   before `demote()`, so an inherited `PATH` must never choose `ps`.
      //   Pipes only: `/dev/null` fails under an `open_basedir` hiding `/dev`.
      $output = '';
      $env = ['LC_ALL' => 'C', 'PATH' => '/usr/bin:/bin'];
      foreach (['/bin/ps', '/usr/bin/ps'] as $ps) {
         $Pipes = [];
         try {
            $Process = @proc_open(
               [$ps, '-ww', '-o', 'args=', '-p', (string) $pid],
               [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $Pipes,
               null,
               $env
            );
         }
         catch (Throwable) {
            continue;
         }

         if (is_resource($Process) === false) {
            continue;
         }

         $candidate = '';
         $status = -1;
         try {
            if (isSet($Pipes[0]) && is_resource($Pipes[0])) {
               @fclose($Pipes[0]);
            }
            if (isSet($Pipes[1]) && is_resource($Pipes[1])) {
               $candidate = (string) @stream_get_contents($Pipes[1]);
               @fclose($Pipes[1]);
            }
            if (isSet($Pipes[2]) && is_resource($Pipes[2])) {
               @fclose($Pipes[2]);
            }
            $status = @proc_close($Process);
         }
         catch (Throwable) {
            continue;
         }

         if ($status === 0 && $candidate !== '') {
            $output = $candidate;
            break;
         }
      }

      if ($output === '') {
         return [];
      }

      $arguments = self::recover($output, $argv);
      if ($arguments === [] || self::verify(self::parse($arguments)) === false) {
         return [];
      }

      // :
      return $arguments;
   }

   /**
    * Cross-verify recovered CLI options from space-joined `ps` output against
    * the running PHP interpreter's live INI state so space-containing option
    * values or symlink paths cannot smuggle flags across `reload()`.
    *
    * @param array<int,string> $options Parsed options from `parse()`.
    */
   private static function verify (array $options): bool
   {
      $noIni = false;
      /** @var array<int,string> $iniPaths */
      $iniPaths = [];
      /** @var array<int,string> $defines */
      $defines = [];

      $count = count($options);
      for ($i = 0; $i < $count; $i++) {
         $option = $options[$i];
         if ($option === '-n' || $option === '--no-php-ini') {
            $noIni = true;
         }
         else if ($option === '-c' || $option === '--php-ini') {
            if (isSet($options[$i + 1]) === false) {
               return false;
            }
            $iniPaths[] = $options[++$i];
         }
         else if (str_starts_with($option, '--php-ini=')) {
            $iniPaths[] = substr($option, 10);
         }
         else if (str_starts_with($option, '-c')) {
            $iniPaths[] = ltrim(substr($option, 2), '=');
         }
         else if ($option === '-d' || $option === '--define') {
            if (isSet($options[$i + 1]) === false) {
               return false;
            }
            $defines[] = $options[++$i];
         }
         else if (str_starts_with($option, '--define=')) {
            $defines[] = substr($option, 9);
         }
         else if (str_starts_with($option, '-d')) {
            $defines[] = substr($option, 2);
         }
      }

      $loaded = php_ini_loaded_file();
      $scanned = php_ini_scanned_files();

      // ? `-n` is impossible when PHP loaded scanned INIs (even alongside `-c`,
      //   since `-n -c <file>` disables `PHP_INI_SCAN_DIR`), or when `-n` stands
      //   without `-c` while PHP loaded a primary `php.ini`
      if (
         $noIni
         && (
            ($iniPaths === [] && $loaded !== false)
            || ($scanned !== false && $scanned !== '')
         )
      ) {
         return false;
      }

      // ? `-c` / `--php-ini` requires a primary `php.ini` to have been loaded,
      //   must contain no spaces, never look like a flag, and agree with
      //   `php_ini_loaded_file()` (resolving symlinks and relative `.`)
      if ($iniPaths !== []) {
         if ($loaded === false || str_contains($loaded, ' ')) {
            return false;
         }
         $dir = dirname($loaded);
         foreach ($iniPaths as $path) {
            if ($path === '' || $path[0] === '-' || str_contains($path, ' ')) {
               return false;
            }
            $trimmed = rtrim($path, '/');
            $matches = $path === $loaded || $trimmed === $dir;
            if ($matches === false) {
               $resolved = @realpath($path);
               if (is_string($resolved)) {
                  $matches = $resolved === $loaded || $resolved === $dir;
               }
               else if (str_starts_with($path, '/') === false) {
                  $cwd = @getcwd();
                  if (is_string($cwd)) {
                     $cwdReal = @realpath($cwd);
                     if ($trimmed === '.') {
                        $matches = $cwd === $dir || $cwdReal === $dir;
                     }
                     else {
                        $relative = str_starts_with($trimmed, './') ? substr($trimmed, 2) : $trimmed;
                        if (
                           $relative !== ''
                           && str_starts_with($relative, '/') === false
                           && in_array('..', explode('/', $relative), true) === false
                        ) {
                           $matches = "{$cwd}/{$relative}" === $loaded
                              || "{$cwd}/{$relative}" === $dir
                              || (
                                 is_string($cwdReal)
                                 && ("{$cwdReal}/{$relative}" === $loaded || "{$cwdReal}/{$relative}" === $dir)
                              );
                        }
                     }
                  }
               }
            }
            if ($matches === false) {
               return false;
            }
         }
      }

      // ? Every `-d` / `--define` directive must appear at most once (so a later
      //   override cannot mask an earlier space-split `-d`), exist in the running
      //   interpreter, have no spaces in its live value, and match `ini_get()`
      /** @var array<string,array{0:string,1:string}> $final */
      $final = [];
      foreach ($defines as $entry) {
         $eq = strpos($entry, '=');
         if ($eq === false) {
            $key = $entry;
            $value = '1';
         }
         else {
            $key = substr($entry, 0, $eq);
            $value = substr($entry, $eq + 1);
         }

         if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $key) !== 1) {
            return false;
         }
         if (isSet($final[$key])) {
            return false;
         }
         if (
            $value !== ''
            && $value[0] === '-'
            && preg_match('/^-[0-9]+(?:\.[0-9]+)?$/D', $value) !== 1
         ) {
            return false;
         }

         $actual = ini_get($key);
         if ($actual === false || str_contains($actual, ' ')) {
            return false;
         }
         $final[$key] = [$value, $actual];
      }

      foreach ($final as $key => [$value, $actual]) {
         if ($actual === $value) {
            continue;
         }
         $lower = strtolower($value);
         if ($actual === '1' && in_array($lower, ['on', 'true', 'yes', '1'], true)) {
            continue;
         }
         if ($actual === '' && in_array($lower, ['off', 'false', 'no', 'none'], true)) {
            continue;
         }
         if ($key === 'error_reporting') {
            $evaluated = self::evaluate($value);
            if ($evaluated !== null && (string) $evaluated === $actual) {
               continue;
            }
         }

         return false;
      }

      // :
      return true;
   }

   /**
    * Evaluate a space-free `error_reporting` bitwise expression such as `E_ALL`
    * or `E_ALL&~E_DEPRECATED` using only PHP `Core` `E_*` constants, unsigned
    * decimal integers, and PHP's `zend_ini_parser.y` left-to-right precedence
    * (`%left '|' '&' '^'`), without `eval()`.
    */
   private static function evaluate (string $expression): null|int
   {
      // ? No leading `~`; only `Core` `E_*` constants, decimal ints, and `|`/`&`/`^`
      if (preg_match('/^(?:E_[A-Z_]+|[0-9]+)(?:[&|^]~?(?:E_[A-Z_]+|[0-9]+))*$/D', $expression) !== 1) {
         return null;
      }

      $core = get_defined_constants(true)['Core'] ?? [];
      $Resolve = static function (string $atom) use ($core): null|int {
         $negate = str_starts_with($atom, '~');
         $name = $negate ? substr($atom, 1) : $atom;
         if (preg_match('/^[0-9]+$/D', $name) === 1) {
            $int = (int) $name;
            if ((string) $int !== $name) {
               return null;
            }
         }
         else if (isSet($core[$name]) && is_int($core[$name])) {
            $int = $core[$name];
         }
         else {
            return null;
         }

         return $negate ? ~$int : $int;
      };

      $tokens = preg_split('/([&|^])/', $expression, -1, PREG_SPLIT_DELIM_CAPTURE);
      if ($tokens === false) {
         return null;
      }

      $result = $Resolve($tokens[0]);
      if ($result === null) {
         return null;
      }

      // @@ Equal left-to-right precedence (`%left '|' '&' '^'` in zend_ini_parser.y)
      $count = count($tokens);
      for ($i = 1; $i + 1 < $count; $i += 2) {
         $value = $Resolve($tokens[$i + 1]);
         if ($value === null) {
            return null;
         }
         $op = $tokens[$i];
         if ($op === '|') {
            $result |= $value;
         }
         else if ($op === '&') {
            $result &= $value;
         }
         else {
            $result ^= $value;
         }
      }

      // :
      return $result;
   }

   /**
    * Reconstruct the argument vector from a space-joined `ps -ww -o args=`
    * line, taking it only when `$argv` anchors the tail and every token
    * between the binary and the script is an unambiguous option (no option
    * holds a space).
    *
    * @param string $line Raw `ps -ww -o args=` output.
    * @param array<int|string,mixed> $argv `$_SERVER['argv']`.
    * @param string $binary Expected PHP binary path (`PHP_BINARY`).
    *
    * @return array<int,string>
    */
   private static function recover (string $line, array $argv, string $binary = PHP_BINARY): array
   {
      $line = trim($line);
      if ($line === '' || $argv === []) {
         return [];
      }

      /** @var array<int,string> $scriptArgs */
      $scriptArgs = [];
      foreach ($argv as $arg) {
         if (is_string($arg) === false) {
            return [];
         }
         $scriptArgs[] = $arg;
      }

      // ? Match `argv` verbatim at the end of the `ps` line so `-r` invocations
      //   or overwritten process titles are refused cleanly
      $tail = ' ' . implode(' ', $scriptArgs);
      if (str_ends_with($line, $tail) === false) {
         return [];
      }

      $prefix = substr($line, 0, strlen($line) - strlen($tail));
      if ($prefix === '' || $prefix === $binary) {
         return [];
      }

      // @ Strip the binary token from the left
      if (str_starts_with($prefix, "{$binary} ")) {
         $middle = substr($prefix, strlen($binary) + 1);
      }
      else {
         $space = strpos($prefix, ' ');
         if ($space === false) {
            return [];
         }
         // ? Reject when the stripped binary token does not match the binary's
         //   basename (or a versioned `php*` alias), preventing a symlink path
         //   with a space (e.g. `.../bin -dopen_basedir=/php`) from splitting
         //   mid-path into a fake `-d` option
         $first = substr($prefix, 0, $space);
         $base = basename($first);
         if ($base !== basename($binary) && preg_match('/^php[0-9._-]*$/i', $base) !== 1) {
            return [];
         }
         $middle = substr($prefix, $space + 1);
      }

      if ($middle === '') {
         return [];
      }

      // @@ Validate every space-separated token between binary and script:
      //    consecutive spaces, non-option words (split from a space inside an
      //    option value), or unknown options reject the whole line.
      $tokens = explode(' ', $middle);
      $count = count($tokens);
      for ($i = 0; $i < $count; $i++) {
         $token = $tokens[$i];
         if ($token === '' || $token[0] !== '-') {
            return [];
         }

         if ($token === '--') {
            if ($i !== $count - 1) {
               return [];
            }
            continue;
         }

         if (str_starts_with($token, '--')) {
            if ($token === '--define' || $token === '--php-ini') {
               if (isSet($tokens[$i + 1]) === false || $tokens[$i + 1] === '') {
                  return [];
               }
               $val = $tokens[++$i];
               if ($token === '--define') {
                  $eq = strpos($val, '=');
                  $key = $eq === false ? $val : substr($val, 0, $eq);
                  if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $key) !== 1) {
                     return [];
                  }
               }
               else if ($val[0] === '-') {
                  return [];
               }
               continue;
            }
            if (str_starts_with($token, '--define=')) {
               $val = substr($token, 9);
               $eq = strpos($val, '=');
               $key = $eq === false ? $val : substr($val, 0, $eq);
               if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $key) !== 1) {
                  return [];
               }
               continue;
            }
            if (str_starts_with($token, '--php-ini=')) {
               $val = substr($token, 10);
               if ($val === '' || $val[0] === '-') {
                  return [];
               }
               continue;
            }
            if (
               $token === '--no-php-ini'
               || $token === '--no-chdir'
               || $token === '--profile-info'
            ) {
               continue;
            }

            return [];
         }

         $length = strlen($token);
         if ($length < 2) {
            return [];
         }

         for ($at = 1; $at < $length; $at++) {
            $letter = $token[$at];
            if (str_contains(self::VALUED, $letter)) {
               if ($at + 1 < $length) {
                  $val = substr($token, $at + 1);
               }
               else {
                  if (isSet($tokens[$i + 1]) === false || $tokens[$i + 1] === '') {
                     return [];
                  }
                  $val = $tokens[++$i];
               }
               if ($letter === 'd') {
                  $eq = strpos($val, '=');
                  $key = $eq === false ? $val : substr($val, 0, $eq);
                  if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $key) !== 1) {
                     return [];
                  }
               }
               else if ($val === '' || $val[0] === '-') {
                  return [];
               }
               break;
            }
            if (str_contains(self::FLAGS, $letter) || str_contains(self::INERT, $letter)) {
               continue;
            }
            if ($letter === 'f' && $at === $length - 1 && $i === $count - 1) {
               continue;
            }

            return [];
         }
      }

      // :
      return [$binary, ...$tokens, ...$scriptArgs];
   }
}
