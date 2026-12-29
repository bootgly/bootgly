<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * The children this node forks beside its workers — the HTTP-01 helper
 * (`guard()`) and the certifier (`certify()`) of Auto-TLS, and the startup
 * sweep of a root launch (`purge()`) — begin as copies of the application that
 * called `start()`, standing on its frames. A failure in one of them is
 * reported and ends it there: the application's `catch`, its `finally`, the
 * code after the call and its shutdown functions never run in it, and the
 * master never takes a failed sweep for a done one. A child that ends in order
 * keeps its exit code and what is logged.
 *
 * A PHP process of its own plays the application: each case forks one child
 * and writes down how far into the application that child got. No case waits
 * for a delay: how a child ended is read from the SIGCHLD it leaves pending,
 * and the late helper holds until the master, which gives it no time at all,
 * has closed the pair and told it to stop. Only a root launch forks the sweep:
 * that process answers `posix_getuid()` itself, and tells `purge()` alone that
 * it is root, so its child has no privilege to drop.
 */
return new Test(
   description: 'HTTP server: a failure in the forked Auto-TLS helper, certifier or startup sweep is reported and never runs the application',
   skip: function_exists('pcntl_fork') === false
      || function_exists('pcntl_sigtimedwait') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false
      || is_readable('/proc/self/stat') === false
      || posix_geteuid() === 0,
   test: new Assertions(Case: function (): Generator {
      $script = <<<'PHP'
         use Bootgly\ACI\Logs\Data\Display;
         use Bootgly\ACI\Logs\Handlers;
         use Bootgly\ACI\Logs\Handlers\File;
         use Bootgly\ACI\Logs\Logger;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Endpoints\Servers\Reporter;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\CertificateSnapshot;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Census;

         // ! PHP's own is disabled in this process: `purge()`, and nothing else,
         //   is told that it runs as root
         function posix_getuid (): int
         {
            $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '';

            return $caller === 'purge' ? 0 : posix_geteuid();
         }

         [, $autoboot, $storage] = $argv;
         define('BOOTGLY_STORAGE_BASE', $storage);
         require $autoboot;

         // ! How far into the application a child of the server gets
         $application = getmypid();
         $trace = "{$storage}/trace";
         $Mark = static function (string $place) use ($application, $trace): void {
            if (getmypid() !== $application) {
               file_put_contents($trace, "{$place}\n", FILE_APPEND);
            }
         };
         register_shutdown_function($Mark, 'shutdown function');

         // ! What the server logs, with its `exceptions` channel
         $log = "{$storage}/server.log";
         Display::show(Display::NONE);
         Logger::$Sinks = new Handlers;
         Logger::$Sinks->push(new File($log));
         Reporter::register();

         // ! The certificate authority and the store answer what each case sets
         class Lab extends AutoTLS
         {
            public Closure $Renewal;
            public null|Closure $Reading = null;

            public function renew (): bool
            {
               return ($this->Renewal)();
            }

            public function snapshot (null|string $generation = null, bool $allowBootstrap = true): null|CertificateSnapshot
            {
               return $this->Reading === null
                  ? parent::snapshot($generation, $allowBootstrap)
                  : ($this->Reading)();
            }
         }
         // ! An inherited stream every child closes on its way: closing it fails
         //   there or, at `trap://late`, holds the child until the SIGTERM the
         //   master sends to a helper it gave up on
         class Trap
         {
            public mixed $context;
            private bool $late;

            public function stream_open (string $path): bool
            {
               $this->late = $path === 'trap://late';

               return true;
            }

            public function stream_close (): void
            {
               // ? The application's own copy
               if (getmypid() === $GLOBALS['application']) {
                  return;
               }
               if ($this->late) {
                  pcntl_sigtimedwait([SIGTERM], $info, 30);

                  return;
               }

               throw new RuntimeException('the child failed');
            }
         }
         stream_wrapper_register('trap', Trap::class);

         $AutoTLS = new Lab(
            domains: ['localhost'],
            email: 'children@bootgly.test',
            directory: 'https://127.0.0.1:9/directory',
            path: "{$storage}/autotls/",
            port: 18080,
            options: ['verify_peer' => false],
            allowPrivate: true
         );
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new HTTP_Server_CLI\Configs(
            host: '127.0.0.1',
            port: 18443,
            workers: 1,
            AutoTLS: $AutoTLS
         ));
         // ! It stands in for an issued certificate
         $Bootstrap = $AutoTLS->snapshot();

         $Node = new ReflectionClass(HTTP_Server_CLI::class);
         $Node->getProperty('Gate')->setValue($Server, stream_socket_server('tcp://127.0.0.1:0'));
         $Timeout = $Node->getProperty('helperAckTimeout');
         $Interface = new ReflectionClass(TCP_Server_CLI::class);
         $Ready = $Interface->getProperty('daemonReady');
         $Listeners = $Interface->getProperty('Listeners');
         $Fork = static fn (string $method): mixed => $Node->getMethod($method)->invoke($Server);
         // ! Without a `user` to demote to, no sweep is forked
         $Sweep = static function () use ($Server, $Interface, $Fork): void {
            $Interface->getProperty('user')->setValue($Server, 'nobody');
            $Fork('purge');
         };

         $Cases = [
            // # HTTP-01 helper
            'helper: drains' => static function () use ($Server, $Fork): void {
               $Fork('guard');
               posix_kill($Server->helper, SIGQUIT);
            },
            'helper: too late' => static function () use ($Server, $Timeout, $Ready, $Fork): void {
               $Timeout->setValue(null, 0.0);
               $Ready->setValue($Server, fopen('trap://late', 'r'));
               $Fork('guard');
            },
            'helper: fails' => static function () use ($Server, $Ready, $Fork): void {
               $Ready->setValue($Server, fopen('trap://', 'r'));
               $Fork('guard');
            },
            // # Certifier
            'certifier: nothing due' => static function () use ($Fork): void {
               $Fork('certify');
            },
            'certifier: publishes' => static function () use ($AutoTLS, $Bootstrap, $Fork): void {
               $AutoTLS->Renewal = static fn (): bool => true;
               $AutoTLS->Reading = static fn (): CertificateSnapshot => $Bootstrap;
               $Fork('certify');
            },
            'certifier: nothing to publish' => static function () use ($AutoTLS, $Fork): void {
               $AutoTLS->Renewal = static fn (): bool => true;
               $AutoTLS->Reading = static fn (): null => null;
               $Fork('certify');
            },
            'certifier: refused' => static function () use ($AutoTLS, $Fork): void {
               $AutoTLS->Renewal = static fn (): bool => throw new RuntimeException('the authority refused');
               $Fork('certify');
            },
            'certifier: fails before it renews' => static function () use ($Server, $Listeners, $Fork): void {
               $Listeners->setValue($Server, [fopen('trap://', 'r')]);
               $Fork('certify');
            },
            'certifier: fails to publish' => static function () use ($AutoTLS, $Fork): void {
               $AutoTLS->Renewal = static fn (): bool => true;
               $AutoTLS->Reading = static fn (): never => throw new RuntimeException('the child failed');
               $Fork('certify');
            },
            // # Startup sweep
            'sweep: completes' => $Sweep,
            'sweep: fails' => static function () use ($Server, $Listeners, $Sweep): void {
               $Listeners->setValue($Server, [fopen('trap://', 'r')]);
               $Sweep();
            },
            // ! The master has the child's `OK` by then: only how it ended tells
            'sweep: fails after its checks' => static function () use ($storage, $Sweep): void {
               HTTP_Server_CLI::$Census = new class ("{$storage}/census") extends Census {
                  public function clear (): void
                  {
                     throw new RuntimeException('the child failed');
                  }
               };
               $Sweep();
            }
         ];

         // ! Left pending, SIGCHLD tells how a child ended whoever reaps it
         pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD, SIGTERM, SIGURG]);

         $results = [];
         foreach ($Cases as $case => $Run) {
            $Timeout->setValue(null, 30.0);
            $Ready->setValue($Server, null);
            $Listeners->setValue($Server, []);
            $AutoTLS->Renewal = static fn (): bool => false;
            $AutoTLS->Reading = null;
            HTTP_Server_CLI::$Census = null;
            @unlink($trace);
            @unlink($log);

            // @ As an application around its `start()`
            $threw = null;
            try {
               $Run();
            }
            catch (Throwable $Throwable) {
               $threw = $Throwable->getMessage();
               $Mark('catch');
            }
            finally {
               $Mark('finally');
            }
            $Mark('code after');
            // ? A child that got this far must not run the other cases
            if (getmypid() !== $application) {
               exit(0);
            }

            $ended = 'never';
            if (pcntl_sigtimedwait([SIGCHLD], $info, 30) === SIGCHLD) {
               $ended = $info['code'] === CLD_EXITED ? "exit {$info['status']}" : "killed {$info['status']}";
            }
            pcntl_waitpid(-1, $status, WNOHANG);
            $logged = [];
            foreach (is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [] as $line) {
               $record = json_decode($line, true);
               $origin = $record['context']['origin'] ?? null;
               $message = trim($record['message']);
               $logged[] = $origin === null ? $message : "{$origin}: {$message}";
            }

            $results[$case] = [
               'threw' => $threw,
               'ended' => $ended,
               'reached' => is_file($trace) ? file($trace, FILE_IGNORE_NEW_LINES) : [],
               'logged' => $logged,
               'woken' => pcntl_sigtimedwait([SIGURG], $info, 0, 1_000_000) === SIGURG
            ];
         }

         $JSON = json_encode($results, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
         echo "CHILDREN {$JSON}\n";
         PHP;

      $storage = Temporaries::reserve('autotls-children');
      try {
         // @ Run the application, its errors on its output; 120 s at most, then killed
         $root = BOOTGLY_ROOT_DIR;
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'disable_functions=posix_getuid', '-r', $script, '--', "{$root}autoboot.php", $storage],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $Pipes,
            BOOTGLY_ROOT_BASE
         );
         $output = '';
         $exit = null;
         if (is_resource($Process)) {
            stream_set_blocking($Pipes[1], false);
            $deadline = hrtime(true) + 120_000_000_000;
            // @@ Drain the pipe until it exits
            do {
               $output .= (string) stream_get_contents($Pipes[1]);
               $status = proc_get_status($Process);
               if ($status['running'] === false) {
                  break;
               }
               usleep(10_000);
            }
            while (hrtime(true) < $deadline);
            if ($status['running']) {
               proc_terminate($Process, SIGKILL);
            }
            $output .= (string) stream_get_contents($Pipes[1]);
            fclose($Pipes[1]);
            $exit = proc_close($Process);
         }
      }
      finally {
         // @ Links are removed, never followed
         $Remove = static function (string $path) use (&$Remove): void {
            if (is_link($path) || is_dir($path) === false) {
               @unlink($path);

               return;
            }
            foreach (scandir($path) ?: [] as $entry) {
               if ($entry !== '.' && $entry !== '..') {
                  $Remove("{$path}/{$entry}");
               }
            }
            @rmdir($path);
         };
         $Remove($storage);
      }

      $results = preg_match('/^CHILDREN (.+)$/m', $output, $matches) === 1
         ? json_decode($matches[1], true)
         : null;
      // ! Its first lines, without the terminal colors of the error page
      $said = substr(trim((string) preg_replace('/\e\[[0-9;]*m/', '', $output)), 0, 400);
      yield assert(
         assertion: $exit === 0 && is_array($results),
         description: "the application ran every case (exit {$exit}: {$said})"
      );

      $refusal = 'Auto-TLS: HTTP-01 helper did not acknowledge readiness.';
      $undone = 'Startup upload orphan cleanup was not completed by the demoted child.';
      $killedKill = 'killed ' . SIGKILL;
      $killedUsr1 = 'killed ' . SIGUSR1;
      $cases = [
         'helper: drains' => ['exit 0', [], false],
         // ! The master alone reports it: a late helper is no exception
         'helper: too late' => [$killedKill, [$refusal], false],
         'helper: fails' => [$killedKill, ['autotls.helper: the child failed', $refusal], false],
         'certifier: nothing due' => ['exit 0', [], false],
         'certifier: publishes' => ['exit 0', [], true],
         'certifier: nothing to publish' => [
            'exit 1',
            ['Auto-TLS: certificate installed but its generation request could not be published — the manifest watch will recover.'],
            false
         ],
         'certifier: refused' => [$killedUsr1, ['Auto-TLS: issuance failed — the authority refused'], false],
         'certifier: fails before it renews' => [$killedUsr1, ['autotls.certifier: the child failed'], false],
         'certifier: fails to publish' => [$killedUsr1, ['autotls.certifier: the child failed'], false],
         'sweep: completes' => ['exit 0', [], false],
         'sweep: fails' => [$killedKill, ['uploads.purge: the child failed', $undone], false],
         'sweep: fails after its checks' => [$killedKill, ['uploads.purge: the child failed', $undone], false],
      ];
      foreach ($cases as $case => [$ended, $logged, $woken]) {
         $result = $results[$case] ?? null;
         // ? The `exit()` of an orderly end still runs the shutdown functions
         //   of the application: not what this spec is about
         if (str_starts_with($ended, 'killed') === false && is_array($result)) {
            $result['reached'] = array_values(array_diff($result['reached'], ['shutdown function']));
         }

         $observed = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
         yield assert(
            assertion: $result === [
               'threw' => null,
               'ended' => $ended,
               'reached' => [],
               'logged' => $logged,
               'woken' => $woken
            ],
            description: "{$case} — the child stays out of the application (observed: {$observed})"
         );
      }
   }),
);
