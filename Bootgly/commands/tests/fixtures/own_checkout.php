<?php
/*
 * A framework checkout of its own, for the cases that write projects, the project
 * registry or a platform folder in the checkout they run in: the command reads
 * where these are from constants, so the whole case runs again there, in another
 * process.
 *
 * Returns a closure: `(string $file) => null|Generator`, with the file of the
 * case. It answers `null` in the process that is already there, and elsewhere what
 * the case has to yield instead of its own assertions: that it passed there.
 *
 * What the case may change is a copy (`projects/`, the entry files), without what
 * the projects stored when they ran here. What it only reads is a link to the
 * checkout that runs it.
 */

use function Bootgly\ABI\copy_recursively;
use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Environment\Agent;


return static function (string $file): null|Generator {
   // ?: Already there
   if (getenv('BOOTGLY_TEST_OWN_CHECKOUT') === BOOTGLY_ROOT_BASE) {
      return null;
   }

   return (static function () use ($file): Generator {
      if (function_exists('proc_open') === false) {
         yield (new Assertion(description: 'needs a checkout of its own: proc_open is unavailable'))->skip();

         return;
      }

      // ! The indexes of the case, by name
      $list = static function (string $registry): array {
         preg_match_all("/^\s+'([^']+)',/m", (string) file_get_contents($registry), $matches);

         return $matches[1];
      };
      $suite = array_search('Bootgly/commands/', $list(BOOTGLY_ROOT_DIR . 'tests/autoboot.php'), true);
      $case = array_search(basename($file, '.Test.php'), $list(dirname($file) . '/autoboot.php'), true);
      if ($suite === false || $case === false) {
         throw new RuntimeException("The case is in no suite of this checkout: {$file}");
      }

      $directory = (string) realpath(Temporaries::reserve('own-checkout'));
      // ? A server that root starts goes on as another user, who has to load the classes of this copy
      if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
         chmod($directory, 0o711);
      }
      try {
         foreach (['bootgly', 'autoboot.php', 'Bootgly.php'] as $entry) {
            copy(BOOTGLY_ROOT_DIR . $entry, "{$directory}/{$entry}");
         }
         foreach (['Bootgly', 'scripts', 'tests', 'vendor'] as $entry) {
            if (is_dir(BOOTGLY_ROOT_DIR . $entry)) {
               symlink(BOOTGLY_ROOT_DIR . $entry, "{$directory}/{$entry}");
            }
         }
         mkdir("{$directory}/storage", 0o700);
         // ! A used project has logs of any size in its `storage`
         $copy = static function (string $source, string $target) use (&$copy): void {
            if (is_link($source) || is_dir($source) === false) {
               copy_recursively($source, $target);

               return;
            }
            mkdir($target);
            foreach (array_diff((array) scandir($source), ['.', '..', 'storage']) as $entry) {
               $copy("{$source}/{$entry}", "{$target}/{$entry}");
            }
         };
         mkdir("{$directory}/projects");
         foreach (['Bootgly.projects.php', 'Benchmark', 'Demo'] as $entry) {
            $copy(BOOTGLY_ROOT_DIR . "projects/{$entry}", "{$directory}/projects/{$entry}");
         }

         // ! What the runner itself reads from the environment is not for this one
         $environment = getenv();
         foreach (array_keys($environment) as $variable) {
            if (
               in_array($variable, array_merge(...array_values(Agent::MARKERS)), true)
               || (str_starts_with($variable, 'BOOTGLY_') && $variable !== 'BOOTGLY_TEST_DEPTH')
            ) {
               unset($environment[$variable]);
            }
         }
         $environment['AI_AGENT'] = '1';
         $environment['BOOTGLY_STORAGE_DIR'] = "{$directory}/storage";
         $environment['BOOTGLY_TEST_OWN_CHECKOUT'] = $directory;

         // ! Files, not pipes: nothing the case starts can keep one open
         $outputs = ["{$directory}/stdout", "{$directory}/stderr"];
         $Process = proc_open(
            [
               PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'display_errors=stderr',
               "{$directory}/bootgly", 'test', (string) ($suite + 1), (string) ($case + 1),
            ],
            [['file', '/dev/null', 'r'], ['file', $outputs[0], 'w'], ['file', $outputs[1], 'w']],
            $pipes,
            $directory,
            $environment
         );
         $code = is_resource($Process) ? proc_close($Process) : -1;
         [$stdout, $stderr] = array_map(static fn (string $output): string => (string) @file_get_contents($output), $outputs);
         $document = json_decode($stdout, true);
         $failure = $document['failures'][0]['message'] ?? substr($stdout . $stderr, -600);

         yield assert(
            assertion: $code === 0 && ($document['cases']['passed'] ?? 0) === 1,
            description: "in a checkout of its own: {$failure}"
         );
      }
      finally {
         remove_recursively($directory);
      }
   })();
};
