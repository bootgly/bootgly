<?php

namespace Bootgly\commands;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use function array_column;
use function assert;
use function end;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function scandir;
use function str_contains;
use function stream_get_contents;
use function symlink;
use function trim;
use function unlink;
use function var_export;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * `bootgly lint check` guards and `Rules::Relaxations`:
 * - extra positional path arguments are refused by name (SYN-14 / CMD-38);
 * - narrowed partial-tree runs never false-fail on broader globs whose files
 *   sit outside the narrowed target, while still catching stale exact-file or
 *   fully covered exemptions (SYN-13);
 * - in a kit project whose `bootgly.Lint.php` lists only `projects/`, Pass 1
 *   still discovers `WS_Server_CLI\Upgrade`'s `#[Relaxation]` parameters from
 *   the running framework, fails unexempted calls, passes secure defaults and
 *   documented exemptions, catches stale exemptions, and fails loudly when no
 *   `#[Relaxation]` declarations can be found anywhere.
 */

return new Test(
   description: '`lint check`: extra positional paths refused (SYN-14/CMD-38), narrowed stale exemption scoping (SYN-13), kit-scope Rules::Relaxations and zero-declaration safeguard',
   test: function () {
      // ? proc_open unavailable — nothing to spawn
      if (function_exists('proc_open') === false) {
         yield assert(assertion: true, description: 'Skipped: proc_open is unavailable');
         return;
      }
      $autoboot = BOOTGLY_ROOT_BASE . '/autoboot.php';
      if (is_file($autoboot) === false) {
         yield assert(assertion: true, description: 'Skipped: the framework autoboot is not at the root');
         return;
      }

      $root = Temporaries::reserve('lint-relaxations-guards');
      $Remove = static function (string $path) use (&$Remove): void {
         if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
               if ($entry !== '.' && $entry !== '..') {
                  $Remove("{$path}/{$entry}");
               }
            }
            @rmdir($path);
            return;
         }
         @unlink($path);
      };

      try {
         // ! Miniature kit workspace: projects/ only (NO Bootgly/ inside projects/)
         foreach (['projects/App/routes', 'projects/App/tests/clean', 'projects/App/tests/waived'] as $dir) {
            mkdir("{$root}/{$dir}", 0o775, true);
         }
         file_put_contents(
            "{$root}/bootgly",
            "<?php\n"
               . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
               . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
               . 'require ' . var_export($autoboot, true) . ";\n"
         );
         file_put_contents("{$root}/projects/Bootgly.projects.php", "<?php\n\nreturn [];\n");

         // ! Test files for SYN-13: clean test file needs NO Sections waiver,
         //   waived test file DOES need the global `**/tests/**` Sections waiver
         file_put_contents(
            "{$root}/projects/App/tests/clean/Clean.Test.php",
            "<?php\n\nreturn true;\n"
         );
         file_put_contents(
            "{$root}/projects/App/tests/waived/Waived.Test.php",
            "<?php\n\n\$Double = new class {\n   public int \$x = 1;\n};\n"
         );

         $environment = getenv();
         $environment['AI_AGENT'] = '1';

         $Run = static function (string $cwd, array $arguments) use ($root, $environment): array {
            $process = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', "{$root}/bootgly", 'lint', ...$arguments],
               [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipes,
               $cwd,
               $environment
            );
            if (is_resource($process) === false) {
               return ['status' => -1, 'report' => null, 'output' => ''];
            }
            /** @var array<int,resource> $pipes */
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);

            $report = json_decode($output, true);

            return ['status' => $status, 'report' => is_array($report) ? $report : null, 'output' => $output];
         };

         $WriteConfig = static function (string $exemptions, string $rules = 'Rules::Sections, Rules::Relaxations') use ($root): void {
            file_put_contents(
               "{$root}/projects/bootgly.Lint.php",
               "<?php\n\nuse Bootgly\\ABI\\Syntax\\Analyzers\\Rules;\nuse Bootgly\\ABI\\Syntax\\Lint;\nuse Bootgly\\ABI\\Syntax\\Lint\\Exemption;\n\n"
                  . "return new Lint(\n"
                  . "   version: 1,\n"
                  . "   paths: ['.'],\n"
                  . "   rules: [{$rules}],\n"
                  . "   Exemptions: [\n"
                  . "      new Exemption(rule: Rules::Sections, path: 'App/tests/**', reason: 'Test doubles'),\n"
                  . "      {$exemptions}\n"
                  . "   ]\n"
                  . ");\n"
            );
         };

         // @ 1. SYN-14 & CMD-38: extra positional path arguments are refused loudly
         file_put_contents(
            "{$root}/projects/App/routes/Safe.routes.php",
            "<?php\n\nuse Bootgly\\WPI\\Nodes\\WS_Server_CLI\\Upgrade;\n\n\$Safe = new Upgrade(anonymous: false, origins: []);\n"
         );
         $WriteConfig('');
         $extraCheck = $Run("{$root}/projects/App", ['check', 'routes/Safe.routes.php', 'tests/clean']);
         $extraWrapper = $Run("{$root}/projects/App", ['nullables', 'routes/Safe.routes.php', 'tests/clean']);
         yield assert(
            assertion: $extraCheck['status'] !== 0
               && ($extraCheck['report']['result'] ?? null) === 'failed'
               && ($extraCheck['report']['files']['scanned'] ?? null) === 0
               && str_contains((string) ($extraCheck['report']['message'] ?? ''), "Unexpected extra path argument(s): 'tests/clean'")
               && $extraWrapper['status'] !== 0
               && str_contains((string) ($extraWrapper['report']['message'] ?? ''), "Unexpected extra path argument(s): 'tests/clean'"),
            description: 'Extra positional paths must fail loudly for both `check` and deprecated wrappers (SYN-14/CMD-38), got: '
               . json_encode([$extraCheck['report'], $extraWrapper['report']])
         );

         // @ 2. SYN-13: narrowed run on `tests/clean` must NOT fail on the broader `App/tests/**` exemption
         $narrowClean = $Run("{$root}/projects/App", ['check', 'tests/clean']);
         $narrowSingle = $Run("{$root}/projects/App", ['check', 'tests/clean/Clean.Test.php']);
         yield assert(
            assertion: $narrowClean['status'] === 0
               && ($narrowClean['report']['result'] ?? null) === 'passed'
               && ($narrowClean['report']['exemptions']['stale'] ?? null) === []
               && $narrowSingle['status'] === 0
               && ($narrowSingle['report']['exemptions']['stale'] ?? null) === [],
            description: 'Narrowed check over `tests/clean` or a single file must not judge broader `App/tests/**` stale (SYN-13), got: '
               . json_encode([$narrowClean['report'], $narrowSingle['report']])
         );

         // @ 2b. SYN-13 exact-file stale check: a stale exemption targeting ONLY `App/routes/Safe.routes.php` IS caught when scanning that file
         $WriteConfig("new Exemption(rule: Rules::Relaxations, path: 'App/routes/Safe.routes.php', reason: 'Stale single-file waiver', symbol: 'anonymous'),");
         $staleExact = $Run("{$root}/projects/App", ['check', 'routes/Safe.routes.php']);
         $otherSubpath = $Run("{$root}/projects/App", ['check', 'tests/clean']);
         yield assert(
            assertion: $staleExact['status'] !== 0
               && array_column((array) ($staleExact['report']['exemptions']['stale'] ?? []), 'path') === ['App/routes/Safe.routes.php']
               && $otherSubpath['status'] === 0
               && ($otherSubpath['report']['exemptions']['stale'] ?? null) === [],
            description: 'An exact-file stale exemption is reported when that file is scanned, and ignored on unrelated subpaths, got: '
               . json_encode([$staleExact['report'], $otherSubpath['report']])
         );

         // @ 2c. SYN-13 directory/wildcard cover() branch (M_CMD_04): narrowed check on `tests/clean` catches stale `App/tests/clean/**`
         $WriteConfig("new Exemption(rule: Rules::Sections, path: 'App/tests/clean/**', reason: 'Stale clean subdir glob'),");
         $staleDirGlob = $Run("{$root}/projects/App", ['check', 'tests/clean']);
         yield assert(
            assertion: $staleDirGlob['status'] !== 0
               && array_column((array) ($staleDirGlob['report']['exemptions']['stale'] ?? []), 'path') === ['App/tests/clean/**'],
            description: 'Narrowed directory check must catch a stale directory glob fully covered by that target (M_CMD_04), got: '
               . json_encode($staleDirGlob['report'])
         );

         // @ 2d. SYN-13 `$uncertain` guard (M_CMD_05): exemption on a multi-namespace file declined by Imports is never judged stale
         mkdir("{$root}/projects/App/src", 0o775, true);
         file_put_contents(
            "{$root}/projects/App/src/MultiNs.php",
            "<?php\n\nnamespace MultiA { class One {} }\nnamespace MultiB { class Two {} }\n"
         );
         $WriteConfig(
            "new Exemption(rule: Rules::Imports, path: 'App/src/MultiNs.php', reason: 'Declined multi-namespace file'),",
            'Rules::Imports, Rules::Sections, Rules::Relaxations'
         );
         $declinedFull = $Run("{$root}/projects", ['check']);
         $declinedNarrow = $Run("{$root}/projects/App", ['check', 'src/MultiNs.php']);
         @unlink("{$root}/projects/App/src/MultiNs.php");
         yield assert(
            assertion: $declinedFull['status'] === 0
               && ($declinedFull['report']['exemptions']['stale'] ?? null) === []
               && $declinedNarrow['status'] === 0
               && ($declinedNarrow['report']['exemptions']['stale'] ?? null) === [],
            description: 'An exemption on a file declined by a rule must not be judged stale (M_CMD_05), got: '
               . json_encode([$declinedFull['report'], $declinedNarrow['report']])
         );

         // @ 3. Kit-scope `Rules::Relaxations`: secure defaults pass; relaxing calls fail
         $WriteConfig('');
         $safeRun = $Run("{$root}/projects", ['check']);
         yield assert(
            assertion: $safeRun['status'] === 0 && ($safeRun['report']['result'] ?? null) === 'passed',
            description: 'Explicit secure defaults (`anonymous: false, origins: []`) must pass in a kit project, got: ' . json_encode($safeRun['report'])
         );

         // @ 4. Unexempted relaxing calls (named anonymous, named origins, positional true, dynamic var) fail
         file_put_contents(
            "{$root}/projects/App/routes/Public.routes.php",
            "<?php\n\nuse Bootgly\\WPI\\Nodes\\WS_Server_CLI\\Upgrade;\n\n"
               . "\$flag = false;\n"
               . "\$A = new Upgrade(anonymous: true);\n"
               . "\$B = new Upgrade(origins: ['*']);\n"
               . "\$C = new Upgrade(true);\n"
               . "\$D = new Upgrade(anonymous: \$flag);\n"
         );
         $failedRun = $Run("{$root}/projects", ['check']);
         $symbols = [];
         foreach ($failedRun['report']['report'] ?? [] as $entry) {
            foreach ($entry['issues'] as $issue) {
               $symbols[] = "{$issue['rule']}:{$issue['type']}:{$issue['symbol']}@{$issue['line']}";
            }
         }
         yield assert(
            assertion: $failedRun['status'] !== 0
               && $symbols === [
                  'relaxations:relaxed_default:anonymous@6',
                  'relaxations:relaxed_default:origins@7',
                  'relaxations:relaxed_default:anonymous@8',
                  'relaxations:relaxed_default:anonymous@9',
               ],
            description: 'Kit `lint check` must discover framework `Upgrade` marks and flag named, positional and dynamic relaxations, got: '
               . json_encode(['symbols' => $symbols, 'report' => $failedRun['report']])
         );

         // @ 5. Recording Exemptions with reasons makes the run pass (one exemption covers one file for that parameter)
         $WriteConfig(
            "new Exemption(rule: Rules::Relaxations, path: 'App/routes/Public.routes.php', reason: 'Public echo endpoint', symbol: 'anonymous'),\n"
            . "      new Exemption(rule: Rules::Relaxations, path: 'App/routes/Public.routes.php', reason: 'Embeddable widget', symbol: 'origins'),"
         );
         $exemptedRun = $Run("{$root}/projects", ['check']);
         yield assert(
            assertion: $exemptedRun['status'] === 0
               && ($exemptedRun['report']['result'] ?? null) === 'passed'
               && ($exemptedRun['report']['issues']['exempted'] ?? null) === 5
               && ($exemptedRun['report']['exemptions']['stale'] ?? null) === [],
            description: 'Documented Rules::Relaxations Exemptions must make the kit run pass cleanly, got: ' . json_encode($exemptedRun['report'])
         );

         // @ 5b. Pass 1 scans project-defined #[Relaxation] declarations in configured trees even on narrowed runs (M_CMD_07)
         file_put_contents(
            "{$root}/projects/App/src/ProjectClient.php",
            "<?php\n\nnamespace App\\Src;\n\nuse Bootgly\\ABI\\Syntax\\Relaxation;\n\nclass ProjectClient\n{\n"
               . "   public function __construct (\n"
               . "      #[Relaxation('disables project TLS verification')]\n"
               . "      bool \$verify = true\n"
               . "   )\n   {}\n}\n"
         );
         file_put_contents(
            "{$root}/projects/App/routes/ProjectCall.routes.php",
            "<?php\n\nuse App\\Src\\ProjectClient;\n\n\$Safe = new ProjectClient(verify: true);\n\$Bad = new ProjectClient(verify: false);\n"
         );
         $WriteConfig('');
         $projectRun = $Run("{$root}/projects/App", ['check', 'routes/ProjectCall.routes.php']);
         $projectSymbols = [];
         foreach ($projectRun['report']['report'] ?? [] as $entry) {
            foreach ($entry['issues'] as $issue) {
               $projectSymbols[] = "{$issue['rule']}:{$issue['type']}:{$issue['symbol']}@{$issue['line']}";
            }
         }
         yield assert(
            assertion: $projectRun['status'] !== 0
               && $projectSymbols === ['relaxations:relaxed_default:verify@6'],
            description: 'Narrowed check must enforce project-defined #[Relaxation] declarations discovered in Pass 1 (M_CMD_07), got: '
               . json_encode(['symbols' => $projectSymbols, 'report' => $projectRun['report']])
         );
         @unlink("{$root}/projects/App/routes/ProjectCall.routes.php");
         @unlink("{$root}/projects/App/src/ProjectClient.php");

         // @ 5c. Check-only enforcement (M_CMD_09): `--fix` with ONLY Rules::Relaxations refuses to rewrite and exits non-zero
         file_put_contents(
            "{$root}/projects/bootgly.Lint.php",
            "<?php\n\nuse Bootgly\\ABI\\Syntax\\Analyzers\\Rules;\nuse Bootgly\\ABI\\Syntax\\Lint;\n\n"
               . "return new Lint(\n   version: 1,\n   paths: ['.'],\n   rules: [Rules::Relaxations],\n   Exemptions: []\n);\n"
         );
         $beforeBytes = (string) file_get_contents("{$root}/projects/App/routes/Public.routes.php");
         $fixOnlyRelax = $Run("{$root}/projects/App", ['check', '--fix', 'routes/Public.routes.php']);
         $afterBytes = (string) file_get_contents("{$root}/projects/App/routes/Public.routes.php");
         yield assert(
            assertion: $fixOnlyRelax['status'] !== 0
               && ($fixOnlyRelax['report']['mode'] ?? null) === 'check'
               && ($fixOnlyRelax['report']['files']['fixed'] ?? null) === 0
               && $beforeBytes === $afterBytes,
            description: 'Rules::Relaxations must remain check-only: `--fix` downgrades mode to check, touches 0 bytes and exits non-zero (M_CMD_09), got: '
               . json_encode($fixOnlyRelax['report'])
         );
         $WriteConfig(
            "new Exemption(rule: Rules::Relaxations, path: 'App/routes/Public.routes.php', reason: 'Public echo endpoint', symbol: 'anonymous'),\n"
            . "      new Exemption(rule: Rules::Relaxations, path: 'App/routes/Public.routes.php', reason: 'Embeddable widget', symbol: 'origins'),"
         );

         // @ 5d. R2S-01: excluding a platform subdirectory (`Web/Web/Security/**`) in a root config (`paths: ['.']`)
         //   must NOT drop Pass 1 discovery of declarations under that excluded platform subtree
         mkdir("{$root}/Web/Web/Security", 0o775, true);
         file_put_contents(
            "{$root}/Web/Web/Security/AuthGate.php",
            "<?php\n\nnamespace Web\\Security;\n\nuse Bootgly\\ABI\\Syntax\\Relaxation;\n\nclass AuthGate\n{\n"
               . "   public function __construct (\n"
               . "      #[Relaxation('disables platform auth')]\n"
               . "      bool \$bypass = false\n"
               . "   )\n   {}\n}\n"
         );
         file_put_contents(
            "{$root}/projects/App/routes/GateCall.routes.php",
            "<?php\n\nuse Web\\Security\\AuthGate;\n\n\$Gate = new AuthGate(bypass: true);\n"
         );
         file_put_contents(
            "{$root}/bootgly.Lint.php",
            "<?php\n\nuse Bootgly\\ABI\\Syntax\\Analyzers\\Rules;\nuse Bootgly\\ABI\\Syntax\\Lint;\n\n"
               . "return new Lint(\n"
               . "   version: 1,\n"
               . "   paths: ['.'],\n"
               . "   excludes: ['Web/Web/Security/**'],\n"
               . "   rules: [Rules::Relaxations],\n"
               . "   Exemptions: []\n"
               . ");\n"
         );
         $subExclFull = $Run($root, ['check', '.']);
         $subExclNarrow = $Run($root, ['check', 'projects/App/routes/GateCall.routes.php']);
         @unlink("{$root}/bootgly.Lint.php");
         @unlink("{$root}/projects/App/routes/GateCall.routes.php");
         $Remove("{$root}/Web");
         yield assert(
            assertion: $subExclFull['status'] !== 0
               && ($subExclFull['report']['issues']['unresolved'] ?? 0) >= 1
               && $subExclNarrow['status'] !== 0
               && ($subExclNarrow['report']['issues']['unresolved'] ?? 0) === 1,
            description: 'Excluding a platform subdir (`Web/Web/Security/**`) must not skip Pass 1 discovery of platform declarations (R2S-01), got: '
               . json_encode([$subExclFull['report'], $subExclNarrow['report']])
         );

         // @ 5e. R3S-01 & R4S-01: Composer-installed layout + symlinked ancestor (`vendor/bootgly/bootgly/Bootgly`)
         $composerRoot = "{$root}/composer-app";
         $composerFramework = "{$composerRoot}/vendor/bootgly/bootgly";
         mkdir("{$composerFramework}/Bootgly/WPI/Nodes/WS_Server_CLI", 0o775, true);
         mkdir("{$composerRoot}/src", 0o775, true);
         mkdir("{$composerRoot}/scripts", 0o775, true);
         file_put_contents(
            "{$composerRoot}/scripts/autoboot.php",
            "<?php return ['scripts' => ['imported' => ['scripts/probe.php']]];\n"
         );
         file_put_contents(
            "{$composerFramework}/Bootgly/WPI/Nodes/WS_Server_CLI/Upgrade.php",
            "<?php\n\nnamespace Bootgly\\WPI\\Nodes\\WS_Server_CLI;\n\nuse Bootgly\\ABI\\Syntax\\Relaxation;\n\nclass Upgrade\n{\n"
               . "   public function __construct (\n"
               . "      #[Relaxation('allows unauthenticated WebSocket clients')]\n"
               . "      bool \$anonymous = false,\n"
               . "      #[Relaxation('accepts cross-origin WebSocket upgrades')]\n"
               . "      array \$origins = []\n"
               . "   )\n   {}\n}\n"
         );
         file_put_contents(
            "{$composerRoot}/src/WebhookClient.php",
            "<?php\n\nnamespace App;\n\nuse Bootgly\\ABI\\Syntax\\Relaxation;\n\nclass WebhookClient\n{\n"
               . "   public function __construct (\n"
               . "      #[Relaxation('skips TLS verification')]\n"
               . "      bool \$insecure = false\n"
               . "   )\n   {}\n}\n"
         );
         file_put_contents(
            "{$composerRoot}/src/Routes.php",
            "<?php\n\nuse Bootgly\\WPI\\Nodes\\WS_Server_CLI\\Upgrade;\n\n\$Upgrade = new Upgrade(anonymous: true, origins: ['*']);\n"
         );
         $composerLauncher = "{$composerRoot}/scripts/probe.php";
         file_put_contents(
            $composerLauncher,
            "<?php\n"
               . 'define(\'BOOTGLY_WORKING_BASE\', ' . var_export($composerRoot, true) . ");\n"
               . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
               . 'require ' . var_export($autoboot, true) . ";\n"
               . '$Lint = new class (' . var_export($composerFramework, true) . ") extends Bootgly\\commands\\LintCommand {\n"
               . "   public function __construct (string \$framework) { parent::__construct(); \$this->framework = \$framework; }\n"
               . "};\n"
               . "\$args = json_decode((string) getenv('PROBE_ARGS'), true);\n"
               . "exit(\$Lint->run(is_array(\$args) && \$args !== [] ? \$args : ['check'], []) ? 0 : 1);\n"
         );
         $allLink = "{$composerRoot}/all_link";
         symlink('.', $allLink);
         try {
            foreach ([
               [['.'], ['**/vendor/**']],
               [['.'], ['vendor/bootgly/bootgly/Bootgly/WPI/**']],
               [['.'], ['**/vendor/**/WPI/**']],
               [['all_link'], ['all_link/vendor/**']],
            ] as [$composerPaths, $composerExcludes]) {
               file_put_contents(
                  "{$composerRoot}/bootgly.Lint.php",
                  "<?php\n\nuse Bootgly\\ABI\\Syntax\\Analyzers\\Rules;\nuse Bootgly\\ABI\\Syntax\\Lint;\n\n"
                     . "return new Lint(\n"
                     . "   version: 1,\n"
                     . '   paths: ' . var_export($composerPaths, true) . ",\n"
                     . '   excludes: ' . var_export($composerExcludes, true) . ",\n"
                     . "   rules: [Rules::Relaxations],\n"
                     . "   Exemptions: []\n"
                     . ");\n"
               );
               foreach ([['check'], ['check', 'src/Routes.php']] as $cmdArgs) {
                  $composerProc = proc_open(
                     [PHP_BINARY, '-d', 'opcache.jit=0', $composerLauncher],
                     [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $composerPipes,
                     $composerRoot,
                     $environment + ['PROBE_ARGS' => (string) json_encode($cmdArgs)]
                  );
                  $composerStatus = -1;
                  $composerOut = '';
                  if (is_resource($composerProc)) {
                     /** @var array<int,resource> $composerPipes */
                     $composerOut = (string) stream_get_contents($composerPipes[1]);
                     fclose($composerPipes[1]);
                     fclose($composerPipes[2]);
                     $composerStatus = proc_close($composerProc);
                  }
                  $composerLines = explode("\n", trim($composerOut));
                  $composerReport = json_decode((string) end($composerLines), true);
                  yield assert(
                     assertion: $composerStatus !== 0
                        && is_array($composerReport)
                        && ($composerReport['result'] ?? null) === 'failed'
                        && ($composerReport['issues']['unresolved'] ?? 0) === 2,
                     description: 'Composer/symlink layout (' . json_encode([$composerPaths, $composerExcludes, $cmdArgs])
                        . ') must still discover framework #[Relaxation] declarations (R3S-01/R4S-01), got: ' . $composerOut
                  );
               }
            }
         }
         finally {
            @unlink($allLink);
         }

         // @ 6. Zero-declaration safeguard: broken framework path with 0 #[Relaxation] declarations refuses to pass silently
         $brokenFramework = "{$root}/broken-framework";
         mkdir("{$brokenFramework}/Bootgly", 0o775, true);
         mkdir("{$root}/scripts", 0o775, true);
         file_put_contents(
            "{$root}/scripts/autoboot.php",
            "<?php return ['scripts' => ['imported' => ['scripts/probe.php']]];\n"
         );
         $brokenLauncher = "{$root}/scripts/probe.php";
         file_put_contents(
            $brokenLauncher,
            "<?php\n"
               . 'define(\'BOOTGLY_WORKING_BASE\', ' . var_export($root, true) . ");\n"
               . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
               . 'require ' . var_export($autoboot, true) . ";\n"
               . '$Lint = new class (' . var_export($brokenFramework, true) . ") extends Bootgly\\commands\\LintCommand {\n"
               . "   public function __construct (string \$framework) { parent::__construct(); \$this->framework = \$framework; }\n"
               . "};\n"
               . "exit(\$Lint->run(['check'], []) ? 0 : 1);\n"
         );
         $process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $brokenLauncher],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            "{$root}/projects",
            $environment
         );
         $status = -1;
         $output = '';
         if (is_resource($process)) {
            /** @var array<int,resource> $pipes */
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
         }
         $lines = explode("\n", trim($output));
         $safeguard = json_decode((string) end($lines), true);
         yield assert(
            assertion: $status !== 0
               && is_array($safeguard)
               && ($safeguard['result'] ?? null) === 'failed'
               && str_contains((string) ($safeguard['message'] ?? ''), 'found no #[Relaxation] declarations'),
            description: 'Zero indexed #[Relaxation] declarations must fail loudly instead of passing in silence, got: ' . $output
         );
      }
      finally {
         $Remove($root);
      }
   }
);
