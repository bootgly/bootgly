<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP\Client;


use const PHP_BINARY;
use function array_intersect;
use function assert;
use function count;
use function ctype_digit;
use function dirname;
use function function_exists;
use function is_array;
use function is_dir;
use function is_string;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_open;
use function str_contains;
use function stream_get_contents;
use function trim;

use Bootgly\ACI\Tests\Suite\Test;


/**
 * An open-files limit whose soft value equals the hard one (as `ulimit -n`
 * sets it): no raise can make room for the descriptor mapping, so the
 * inherited descriptors are closed in the child by a launcher shell that
 * `exec`s the command. The server starts as the process spawned, none of the
 * parent's descriptors reach it and the limit stays; with no room left for its
 * pipes the start fails at once, naming the limit.
 *
 * Driven in a child PHP process (`tight.php`): lowering the hard limit cannot
 * be undone.
 */
return new Test(
   description: 'CLI\MCP\Client: a soft = hard open-files limit closes the inherited descriptors in the child',
   skip: function_exists('posix_setrlimit') === false || is_dir('/proc/self/fd') === false,
   test: function () {
      // !
      $run = static function (int $free, string $locale = '', array $settings = [], string $mode = ''): mixed {
         $Pipes = [];
         $process = proc_open(
            [PHP_BINARY, ...$settings, '-r', 'require $_SERVER["argv"][1] ?? "";', __DIR__ . '/tight.php', (string) $free, $locale, $mode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes
         );
         if ($process === false) {
            return null;
         }
         $output = (string) stream_get_contents($Pipes[1]);
         stream_get_contents($Pipes[2]);
         proc_close($process);

         return json_decode(trim($output), associative: true);
      };

      // @ Room for the pipes, none for the mapping
      $Run = $run(20);
      $failure = is_array($Run) ? ($Run['failure'][1] ?? null) : null;
      yield assert(
         assertion: is_array($Run)
            && is_string($Run['pid'] ?? null) && ctype_digit($Run['pid'])
            && (int) $Run['pid'] === ($Run['spawned'] ?? 0)
            && $failure === null,
         description: 'the server starts as the process spawned (the launcher execs it) ('
            . json_encode([$Run['pid'] ?? null, $Run['spawned'] ?? null, $failure]) . ')'
      );
      yield assert(
         assertion: is_array($Run) && is_array($Run['held'] ?? null) && is_array($Run['mine'] ?? null)
            && count($Run['mine']) === 2
            && array_intersect($Run['mine'], $Run['held']) === []
            && ($Run['soft'] ?? null) === ($Run['limit'] ?? 0),
         description: "the parent's listening socket and open file never reach it, and the limit stays ("
            . json_encode([$Run['mine'] ?? null, $Run['held'] ?? null, $Run['soft'] ?? null]) . ')'
      );
      yield assert(
         assertion: is_array($Run) && is_string($Run['named'] ?? null) && ctype_digit($Run['named']),
         description: "a program named without a path is found on the parent's PATH, not the child's ("
            . json_encode($Run['named'] ?? null) . ')'
      );
      yield assert(
         assertion: is_array($Run) && is_string($Run['optioned'] ?? null) && ctype_digit($Run['optioned']),
         description: 'shell options given for the server (SHELLOPTS=noexec) do not stop the launcher ('
            . json_encode($Run['optioned'] ?? null) . ')'
      );
      yield assert(
         assertion: is_array($Run) && is_string($Run['functioned'] ?? null) && ctype_digit($Run['functioned']),
         description: 'shell functions given for the server (BASH_FUNC_test%%) do not stop the launcher ('
            . json_encode($Run['functioned'] ?? null) . ')'
      );
      yield assert(
         assertion: is_array($Run) && ($Run['kept'] ?? null) === 'given',
         description: "a variable named like one of the launcher's own reaches the server as given ("
            . json_encode($Run['kept'] ?? null) . ')'
      );
      yield assert(
         assertion: is_array($Run) && ($Run['relative'] ?? null) === 'system',
         description: "a relative PATH entry is read from the child's directory, as posix_spawnp reads it ("
            . json_encode($Run['relative'] ?? null) . ')'
      );
      yield assert(
         assertion: is_array($Run) && is_array($Run['missing'] ?? null)
            && str_contains((string) $Run['missing'][0], 'Failure')
            && str_contains((string) $Run['missing'][1], 'the server process exited'),
         description: 'a program that does not exist fails the call as the server exiting (' . json_encode($Run['missing'] ?? null) . ')'
      );

      // @ The error in another language (`strerror` follows the locale set), with no
      //   `posix_strerror()` to tell the client how this one words it
      $Run = $run(20, 'pt_BR.UTF-8,de_DE.UTF-8,fr_FR.UTF-8,es_ES.UTF-8,it_IT.UTF-8,de_DE,fr_FR', ['-d', 'disable_functions=posix_strerror']);
      $locale = is_array($Run) ? ($Run['locale'] ?? '') : '';
      yield assert(
         assertion: is_array($Run) && ($locale === ''
            || (is_string($Run['pid'] ?? null) && ctype_digit($Run['pid']))),
         description: "under a translated locale, without posix_strerror, the start still finds room (locale: "
            . ($locale === '' ? 'none installed — not exercised' : $locale) . ', '
            . json_encode([$Run['pid'] ?? null, $Run['failure'] ?? null]) . ')'
      );

      // @ Under `open_basedir`: no warning escapes as another exception
      $Run = $run(20, '', ['-d', 'open_basedir=' . dirname(__DIR__, 5) . ':/proc:/dev'], 'confined');
      yield assert(
         assertion: is_array($Run) && is_string($Run['pid'] ?? null) && ctype_digit($Run['pid']),
         description: 'under open_basedir the server starts ('
            . json_encode([$Run['pid'] ?? null, $Run['failure'] ?? null]) . ')'
      );

      // @ Under an `open_basedir` that hides `/proc` and `/dev`: the descriptors cannot be listed,
      //   so the launcher closes them in the child all the same
      $Run = $run(20, '', ['-d', 'open_basedir=' . dirname(__DIR__, 5)], 'blind');
      yield assert(
         assertion: is_array($Run)
            && is_string($Run['pid'] ?? null) && ctype_digit($Run['pid'])
            && is_array($Run['held'] ?? null) && is_array($Run['mine'] ?? null)
            && count($Run['mine']) === 2
            && array_intersect($Run['mine'], $Run['held']) === [],
         description: "where the descriptors cannot be listed, the parent's still never reach the server ("
            . json_encode([$Run['pid'] ?? null, $Run['failure'] ?? null, $Run['mine'] ?? null, $Run['held'] ?? null]) . ')'
      );

      // @ No room for the pipes either
      $Run = $run(3);
      $failure = is_array($Run) ? (string) ($Run['failure'][1] ?? '') : '';
      yield assert(
         assertion: str_contains($failure, 'could not start')
            && str_contains($failure, 'no room is left for its pipes')
            && str_contains($failure, 'raise the open-files limit'),
         description: "with no room left for its pipes, the start fails at once, naming the limit ({$failure})"
      );
   }
);
