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


use function count;
use function explode;
use function file_get_contents;
use function php_ini_loaded_file;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;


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
    * the command line. Where the command line cannot be read (no `/proc`, or an
    * `open_basedir` that leaves it out), nothing is known and the list is empty.
    *
    * A relative `-c` becomes the `php.ini` PHP loaded from it: it counts from
    * the directory PHP was launched in, which the process may have left.
    *
    * @return array<int,string>
    */
   public static function inspect (): array
   {
      $line = @file_get_contents('/proc/self/cmdline');

      // ?:
      if ($line === false || $line === '') {
         return [];
      }

      $options = self::parse(explode("\0", rtrim($line, "\0")));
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
}
