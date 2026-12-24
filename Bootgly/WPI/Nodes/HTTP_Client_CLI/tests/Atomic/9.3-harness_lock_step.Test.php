<?php

use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Environment\Agent;


return new Test(
   description: 'The client E2E harness honors skip: on both cursors, records a throwing request as a failed case, goes on at the next one with both cursors in step, and stops after three in a row',
   test: function () {
      // ? proc_open unavailable — nothing to spawn
      if (function_exists('proc_open') === false) {
         yield assert(assertion: true, description: 'Skipped: proc_open is unavailable');
         return;
      }
      // ? Nested probe guard — the child must never re-run this very suite
      if (getenv('BOOTGLY_TEST_CLIENT_HARNESS_PROBE') === '1') {
         yield assert(assertion: true, description: 'Skipped: nested client harness probe');
         return;
      }

      // ! Agent environment — the child prints the JSON report
      $environment = getenv();
      foreach ([...array_merge(...array_values(Agent::MARKERS)), 'AI_AGENT', 'BOOTGLY_AGENT_STDOUT_REDIRECTED', 'BOOTGLY_TTY'] as $variable) {
         unset($environment[$variable]);
      }
      $environment['BOOTGLY_TEST_CLIENT_HARNESS_PROBE'] = '1';
      $environment['AI_AGENT'] = '1';

      // ! A consumer tree (exactly how a kit boots) holding one client E2E
      //   suite driven by the real harness — HTTP_Client_CLI::test() and its
      //   forked lock-step mock: a pass, a declared skip, a pass that must get
      //   ITS response (the mock stepped over the skip too), a case that throws
      //   between its two requests, one that must get ITS response after it (the
      //   mock starts again there), a wrong answer that leaves the mock with
      //   another one to give, and one after that
      $directory = Temporaries::reserve('client-harness-lock-step');
      $entry = "{$directory}/bootgly";
      $app = "{$directory}/projects/App";
      $suite = "{$app}/Client/tests";
      $root = BOOTGLY_ROOT_DIR;
      $spec = static fn (string $body, string $request = ''): string => "<?php\n\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI;\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI\\Request\\Response;\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI\\Tests\\Suite\\Test;\n\n"
         . "return new Test(\n"
         . ($request === '' ? '' : "   skip: {$request},\n")
         . "   response: fn (): string => \"HTTP/1.1 200 OK\\r\\nContent-Length: " . strlen($body) . "\\r\\nConnection: close\\r\\n\\r\\n{$body}\",\n"
         . "   request: fn (HTTP_Client_CLI \$Client): Response => \$Client->request(method: 'GET', URI: '/{$body}'),\n"
         . "   test: fn (Response \$Response): bool|string => \$Response->Body->raw === '{$body}' ?: 'client probe expected {$body}',\n"
         . ");\n";
      $files = [
         $entry => "<?php\n"
            . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
            . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
            . "(include '{$root}autoboot.php') || exit(1);\n",
         "{$directory}/projects/Bootgly.projects.php" => "<?php\n\n"
            . "return ['App' => ['interfaces' => ['CLI']]];\n",
         "{$app}/tests/autoboot.php" => "<?php\n\n"
            . "use Bootgly\\ACI\\Tests\\Suites;\n\n"
            . "return new Suites(directories: ['Client/']);\n",
         "{$suite}/autoboot.php" => "<?php\n\n"
            . "use Bootgly\\ACI\\Tests\\Suite;\n"
            . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI;\n\n"
            . "return new Suite(\n"
            . "   autoBoot: function (Suite \$Suite): true {\n"
            . "      HTTP_Client_CLI::pretest(\$Suite, specs: __DIR__);\n"
            // ! With `0`, a free port the harness takes itself: none is probed and then released
            . "      HTTP_Client_CLI::test((int) getenv('CLIENT_PORT'));\n"
            . "      return true;\n"
            . "   },\n"
            . "   suiteName: 'Client',\n"
            . "   tests: explode(' ', (string) getenv('CLIENT_CASES'))\n"
            . ");\n",
         "{$suite}/1.1-pass.Test.php" => $spec('A'),
         "{$suite}/1.2-skip.Test.php" => $spec('S', 'true'),
         "{$suite}/1.3-after-skip.Test.php" => $spec('B'),
         "{$suite}/1.4-throw.Test.php" => $throw = "<?php\n\n"
            . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI;\n"
            . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI\\Request\\Response;\n"
            . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI\\Tests\\Suite\\Test;\n\n"
            . "\$answer = fn (): string => \"HTTP/1.1 200 OK\\r\\nContent-Length: 1\\r\\nConnection: close\\r\\n\\r\\nT\";\n\n"
            . "return new Test(\n"
            . "   response: \$answer,\n"
            . "   request: fn (): null => null,\n"
            . "   responses: [\$answer, \$answer],\n"
            . "   requests: [\n"
            . "      fn (HTTP_Client_CLI \$Client): Response => \$Client->request(method: 'GET', URI: '/T'),\n"
            . "      function (): never { throw new \\RuntimeException('client probe throw'); }\n"
            . "   ],\n"
            . "   test: fn (): bool => true,\n"
            . ");\n",
         "{$suite}/1.5-after-throw.Test.php" => $spec('U'),
         // ! Two answers to give, and one request sent: the other one hands over what it was answered
         "{$suite}/1.6-wrong.Test.php" => $wrong = "<?php\n\n"
            . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI;\n"
            . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI\\Request\\Response;\n"
            . "use Bootgly\\WPI\\Nodes\\HTTP_Client_CLI\\Tests\\Suite\\Test;\n\n"
            . "\$answer = fn (): string => \"HTTP/1.1 200 OK\\r\\nContent-Length: 1\\r\\nConnection: close\\r\\n\\r\\nW\";\n"
            . "\$Answered = null;\n\n"
            . "return new Test(\n"
            . "   response: \$answer,\n"
            . "   request: fn (): null => null,\n"
            . "   responses: [\$answer, \$answer],\n"
            . "   requests: [\n"
            . "      function (HTTP_Client_CLI \$Client) use (&\$Answered): Response { return \$Answered = \$Client->request(method: 'GET', URI: '/W'); },\n"
            . "      function () use (&\$Answered): Response { return \$Answered; }\n"
            . "   ],\n"
            . "   test: fn (Response \$Response): bool|string => \$Response->Body->raw === 'other' ?: 'client probe expected W',\n"
            . ");\n",
         "{$suite}/1.7-last.Test.php" => $spec('Z'),
         "{$suite}/2.1-throw.Test.php" => $throw,
         "{$suite}/2.2-wrong.Test.php" => $wrong,
      ];

      try {
         mkdir("{$app}/tests", 0o700, true);
         mkdir($suite, 0o700, true);
         foreach ($files as $file => $contents) {
            file_put_contents($file, $contents);
         }

         // @ Run the consumer tree as an agent
         $run = static function (string $cases, int $port = 0, string ...$options) use ($entry, $app, $environment): array {
            $Process = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $entry, 'test', ...$options],
               [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipes,
               $app,
               ['CLIENT_CASES' => $cases, 'CLIENT_PORT' => (string) $port] + $environment
            );
            $output = '';
            if (is_resource($Process)) {
               /** @var array<int,resource> $pipes */
               $output = (string) stream_get_contents($pipes[1]);
               stream_get_contents($pipes[2]);
               fclose($pipes[1]);
               fclose($pipes[2]);
               proc_close($Process);
            }

            // ! The report is the last JSON document on stdout
            $position = strrpos($output, "{\"result\"");
            $document = json_decode(trim($position === false ? $output : substr($output, $position)), true);
            $report = is_array($document) ? $document : [];
            $failures = is_array($report['failures'] ?? null) ? $report['failures'] : [];

            return [
               $report['cases'] ?? null,
               array_map(static fn (array $failure): array => [$failure['case'], $failure['file'], $failure['message']], $failures)
            ];
         };
         $all = '1.1-pass 1.2-skip 1.3-after-skip 1.4-throw 1.5-after-throw 1.6-wrong 1.7-last';
         [$cases, $failures] = $run($all);

         yield assert(
            assertion: $cases === ['total' => 7, 'failed' => 2, 'skipped' => 1, 'passed' => 4],
            description: 'Every case but the declared skip is reached: each one after a failure got its own response — ' . json_encode([$cases, $failures])
         );

         yield assert(
            assertion: count($failures) === 2
               && array_slice($failures[0], 0, 2) === [4, '1.4-throw']
               && str_contains((string) $failures[0][2], 'request: RuntimeException: client probe throw'),
            description: 'A throwing request is the failed case, with its cause'
         );

         yield assert(
            assertion: array_slice($failures[1], 0, 2) === [6, '1.6-wrong']
               && str_contains((string) $failures[1][2], 'client probe expected W'),
            description: 'The failure after the first one is reported too'
         );

         // @ Three in a row, a skipped one apart: the others are not reached, and the last failure says it
         $stop = 'The harness of the HTTP client stops here: 3 cases failed in a row. Not reached: 2.';
         foreach ([
            'by a wrong answer' => '1.1-pass 1.4-throw 2.1-throw 1.2-skip 1.6-wrong 1.5-after-throw 1.7-last',
            'by a throw' => '1.1-pass 1.4-throw 1.6-wrong 1.2-skip 2.1-throw 1.5-after-throw 1.7-last',
         ] as $how => $list) {
            [$cases, $failures] = $run($list);
            yield assert(
               assertion: $cases === ['total' => 7, 'failed' => 3, 'skipped' => 3, 'passed' => 1]
                  && str_contains((string) ($failures[1][2] ?? ''), $stop) === false
                  && str_ends_with((string) ($failures[2][2] ?? ''), $stop)
                  && str_contains((string) ($failures[2][2] ?? ''), $how === 'by a throw' ? 'client probe throw' : 'client probe expected W'),
               description: "Three failures in a row, the last {$how}, stop the harness: " . json_encode([$cases, $failures])
            );
         }

         // ? One that passes between them, and nothing left to reach
         [$cases, $failures] = $run('1.4-throw 1.6-wrong 1.1-pass 2.1-throw 2.2-wrong 1.7-last');
         yield assert(
            assertion: $cases === ['total' => 6, 'failed' => 4, 'skipped' => 0, 'passed' => 2],
            description: 'Failures that are not in a row stop nothing: ' . json_encode([$cases, $failures])
         );
         [$cases, $failures] = $run('1.1-pass 1.4-throw 1.6-wrong 2.1-throw');
         yield assert(
            assertion: $cases === ['total' => 4, 'failed' => 3, 'skipped' => 0, 'passed' => 1]
               && str_contains(json_encode($failures) ?: '', 'The harness of the HTTP client stops') === false,
            description: 'The third of three in a row stops nothing when it is the last case: ' . json_encode([$cases, $failures])
         );

         // @ Fail-fast
         $port = Ports::reserve();
         [$cases, $failures] = $run($all, $port, '--fail-fast');
         // ! Right after the process of the client ended: its mock is gone with it
         $Socket = @stream_socket_server("tcp://127.0.0.1:{$port}", $code, $message);
         yield assert(
            assertion: $Socket !== false,
            description: "The mock server of a fail-fast run holds its port no longer than the run: {$message}"
         );
         fclose($Socket);
         yield assert(
            assertion: $cases === ['total' => 7, 'failed' => 1, 'skipped' => 4, 'passed' => 2]
               && count($failures) === 1,
            description: 'A fail-fast run still stops at the first failure — ' . json_encode([$cases, $failures])
         );
      }
      finally {
         // @ Tear the tree down
         // ! One glob per depth: GLOB_BRACE is not portable (musl has none)
         $paths = [];
         foreach (['', '*/', '*/*/', '*/*/*/', '*/*/*/*/'] as $depth) {
            $paths = [...$paths, ...(glob("{$directory}/{$depth}*") ?: [])];
         }
         rsort($paths);
         foreach ($paths as $path) {
            is_dir($path) && is_link($path) === false ? @rmdir($path) : @unlink($path);
         }
         @rmdir($directory);
      }
   }
);
