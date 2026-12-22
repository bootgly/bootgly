<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Process\State;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Endpoints\Server\Status;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;


/**
 * Auto-TLS master state republishes (`HTTP_Server_CLI::ready()` after
 * replacing an inherited helper, and `HTTP_Server_CLI::supervise()` on the
 * 15-second watchdog tick) route through `TCP_Server_CLI::publish()` behind
 * `State::check()`: a refused state save never throws out of the master,
 * marks `$stale`, and is retried by `heed()` without resurrecting a tombstone.
 */
return new Test(
   description: 'Auto-TLS: ready() and supervise() outlive refused process-state saves and retry through heed()',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('posix_geteuid') === false
      || posix_geteuid() === 0,
   test: new Assertions(Case: function (): Generator {
      // ! Save static and global WPI state mutated by HTTP_Server_CLI construction/configure
      $savedDisplay = Display::$segments;
      $savedApplication = TCP_Server_CLI::$Application;
      $savedContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $savedDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $savedProtocols = TCP_Server_CLI::$Protocols;
      $savedListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $savedMaxRequests = TCP_Server_CLI::$maxRequests;
      $savedJitter = TCP_Server_CLI::$jitter;
      $savedMaxMemory = TCP_Server_CLI::$maxMemory;
      $savedCollectors = TCP_Server_CLI::$collectors;
      $savedHTTPProtocols = HTTP_Server_CLI::$protocols;
      $savedModes = HTTP_Server_CLI::$modes;
      $savedHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $savedHealth = HTTP_Server_CLI::$health;
      $savedMetrics = HTTP_Server_CLI::$metrics;
      $OldAccess = HTTP_Server_CLI::$Access;
      $OldCensus = HTTP_Server_CLI::$Census;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $WPI = WPI;
      $OldWPIServer = isSet($WPI->Server) ? $WPI->Server : null;
      $OldWPIRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldWPIResponse = isSet($WPI->Response) ? $WPI->Response : null;
      $OldWPIRouter = isSet($WPI->Router) ? $WPI->Router : null;

      $root = null;
      $pids = null;
      /** @var array<int,AutoTLS> $AutoTLSInstances */
      $AutoTLSInstances = [];
      /** @var array<int,HTTP_Server_CLI> $Servers */
      $Servers = [];

      try {
         Display::show(Display::NONE);

         $reserved = Temporaries::reserve('autotls-state-refusal');
         $root = realpath($reserved) ?: $reserved;
         $pids = "{$root}/pids";
         mkdir($pids, 0755, true);

         $ReservePair = static function (): array {
            $First = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
            $Second = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
            try {
               $firstName = is_resource($First) ? (string) stream_socket_get_name($First, false) : '';
               $secondName = is_resource($Second) ? (string) stream_socket_get_name($Second, false) : '';
            }
            finally {
               if (is_resource($Second)) {
                  fclose($Second);
               }
               if (is_resource($First)) {
                  fclose($First);
               }
            }

            return [
               (int) substr($firstName, (int) strrpos($firstName, ':') + 1),
               (int) substr($secondName, (int) strrpos($secondName, ':') + 1),
            ];
         };

         $StateRef = new ReflectionClass(State::class)->getProperty('pidsDir');
         $HttpRef = new ReflectionClass(HTTP_Server_CLI::class);
         $TcpRef = new ReflectionClass(TCP_Server_CLI::class);

         $Build = static function (string $label) use ($root, $pids, $ReservePair, $StateRef, $TcpRef, &$AutoTLSInstances, &$Servers): array {
            [$validationPort, $serverPort] = $ReservePair();
            $AutoTLS = new AutoTLS(
               domains: ['localhost'],
               email: 'srv11@bootgly.com',
               path: "{$root}/tls-{$label}",
               port: $validationPort,
               options: ['verify_peer' => false]
            );
            $AutoTLSInstances[] = $AutoTLS;

            $Server = new HTTP_Server_CLI(Modes::Test);
            $Servers[] = $Server;

            $Server->configure(new HTTP_Server_CLI\Configs(
               host: '127.0.0.1',
               port: $serverPort,
               workers: 1,
               AutoTLS: $AutoTLS,
            ));

            $State = $Server->Process->State;
            $State->pidFile = "{$pids}/{$label}.json";
            $State->pidLockFile = "{$pids}/{$label}.lock";
            $State->commandFile = "{$pids}/{$label}.command";
            $StateRef->setValue($State, "{$pids}/");
            $State->lock(LOCK_EX | LOCK_NB);
            $State->save(['master' => getmypid(), 'workers' => [], 'status' => 'Running']);

            $TcpRef->getProperty('Status')->setValue($Server, Status::Running);

            return [$Server, $AutoTLS];
         };

         $KillChild = static function (int $PID): void {
            if ($PID > 0) {
               @posix_kill($PID, SIGKILL);
               pcntl_waitpid($PID, $status);
            }
         };

         // # 1. supervise() watchdog republish under state refusal + heed() retry + tombstone guard
         [$ServerA, $AutoTLSA] = $Build('supervise');
         $GateA = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $helperA = pcntl_fork();
         if ($helperA === 0) {
            usleep(10_000_000);
            posix_kill(getmypid(), SIGKILL);
         }

         $superviseThrew = false;
         $superviseStale = false;
         $superviseCleared = false;
         $superviseSavedStatus = null;
         $superviseSavedHelper = 0;
         $tombstoneAfterSupervise = false;
         $tombstoneAfterHeed = false;
         try {
            $HttpRef->getProperty('Gate')->setValue($ServerA, $GateA);
            $HttpRef->getProperty('helper')->setValue($ServerA, $helperA);
            $HttpRef->getProperty('helperReady')->setValue($ServerA, true);
            $HttpRef->getProperty('helperInherited')->setValue($ServerA, false);
            $HttpRef->getProperty('watched')->setValue($ServerA, 0);
            $HttpRef->getProperty('checked')->setValue($ServerA, time() + 3600);
            $SnapshotA = $AutoTLSA->snapshot();
            $HttpRef->getProperty('appliedGeneration')->setValue($ServerA, $SnapshotA?->generation ?? '');

            chmod($ServerA->Process->State->pidFile, 0444);
            chmod($pids, 0555);
            try {
               $HttpRef->getMethod('supervise')->invoke($ServerA);
            }
            catch (Throwable) {
               $superviseThrew = true;
            }
            $superviseStale = $TcpRef->getProperty('stale')->getValue($ServerA) === true;

            // @ Restore permissions and let heed() retry the stale save
            chmod($pids, 0755);
            chmod($ServerA->Process->State->pidFile, 0644);
            $TcpRef->getMethod('heed')->invoke($ServerA);
            $superviseCleared = $TcpRef->getProperty('stale')->getValue($ServerA) === false;
            $DataA = $ServerA->Process->State->read();
            $superviseSavedStatus = is_array($DataA) ? ($DataA['status'] ?? null) : null;
            $AutoTLSDataA = is_array($DataA) && is_array($DataA['AutoTLS'] ?? null) ? $DataA['AutoTLS'] : [];
            $superviseSavedHelper = (int) ($AutoTLSDataA['helper'] ?? 0);

            // @ Tombstone guard: after clean(), neither supervise() nor heed() may resurrect the state
            $ServerA->Process->State->clean();
            $HttpRef->getProperty('watched')->setValue($ServerA, 0);
            $HttpRef->getMethod('supervise')->invoke($ServerA);
            $tombstoneAfterSupervise = $ServerA->Process->State->read() === null;

            $TcpRef->getProperty('stale')->setValue($ServerA, true);
            $TcpRef->getMethod('heed')->invoke($ServerA);
            $tombstoneAfterHeed = $ServerA->Process->State->read() === null;
         }
         finally {
            @chmod($pids, 0755);
            @chmod($ServerA->Process->State->pidFile, 0644);
            $KillChild($helperA);
            if (is_resource($GateA)) {
               fclose($GateA);
            }
            $ServerA->Process->State->clean();
         }

         yield new Assertion(description: 'supervise() survives a refused state save, marks stale, retries in heed(), and respects tombstones')
            ->expect(
               [
                  'threw' => $superviseThrew,
                  'stale_after_refusal' => $superviseStale,
                  'cleared_after_heed' => $superviseCleared,
                  'saved_status' => $superviseSavedStatus,
                  'saved_helper_matches' => $helperA > 0 && $superviseSavedHelper === $helperA,
                  'tombstone_after_supervise' => $tombstoneAfterSupervise,
                  'tombstone_after_heed' => $tombstoneAfterHeed,
               ],
               Op::Identical,
               [
                  'threw' => false,
                  'stale_after_refusal' => true,
                  'cleared_after_heed' => true,
                  'saved_status' => 'Running',
                  'saved_helper_matches' => true,
                  'tombstone_after_supervise' => true,
                  'tombstone_after_heed' => true,
               ],
            )
            ->assert();

         // # 2. ready() startup-barrier republish under state refusal + heed() retry
         [$ServerB] = $Build('ready');
         $GateB = stream_socket_server('tcp://127.0.0.1:0', $code, $message);

         $readyThrew = false;
         $readyResult = false;
         $readyStale = false;
         $readyCleared = false;
         $readyHelper = 0;
         $savedHelper = 0;
         // ! This leg is about the save. A helper that acknowledges late is stopped, by design, and leaves
         //   nothing to persist: how soon the scheduler starts it must not decide the leg
         $AckTimeout = $HttpRef->getProperty('helperAckTimeout');
         $ackTimeout = $AckTimeout->getValue();
         $AckTimeout->setValue(null, 30.0);
         try {
            $HttpRef->getProperty('Gate')->setValue($ServerB, $GateB);
            $HttpRef->getProperty('helperInherited')->setValue($ServerB, true);
            $HttpRef->getProperty('helper')->setValue($ServerB, 0);
            $HttpRef->getProperty('checked')->setValue($ServerB, time() + 3600);

            chmod($ServerB->Process->State->pidFile, 0444);
            chmod($pids, 0555);
            try {
               $readyResult = (bool) $HttpRef->getMethod('ready')->invoke($ServerB);
            }
            catch (Throwable) {
               $readyThrew = true;
            }
            $readyHelper = (int) $HttpRef->getProperty('helper')->getValue($ServerB);
            $readyStale = $TcpRef->getProperty('stale')->getValue($ServerB) === true;

            // @ Restore permissions and let heed() persist the replacement helper
            chmod($pids, 0755);
            chmod($ServerB->Process->State->pidFile, 0644);
            $TcpRef->getMethod('heed')->invoke($ServerB);
            $readyCleared = $TcpRef->getProperty('stale')->getValue($ServerB) === false;
            $DataB = $ServerB->Process->State->read();
            $AutoTLSData = is_array($DataB) && is_array($DataB['AutoTLS'] ?? null) ? $DataB['AutoTLS'] : [];
            $savedHelper = (int) ($AutoTLSData['helper'] ?? 0);
         }
         finally {
            $AckTimeout->setValue(null, $ackTimeout);
            @chmod($pids, 0755);
            @chmod($ServerB->Process->State->pidFile, 0644);
            $KillChild($readyHelper);
            if (is_resource($GateB)) {
               fclose($GateB);
            }
            $ServerB->Process->State->clean();
         }

         yield new Assertion(description: 'ready() survives a refused state save after helper handoff and heed() persists the new helper')
            ->expect(
               [
                  'threw' => $readyThrew,
                  'ready' => $readyResult,
                  'helper_forked' => $readyHelper > 0,
                  'stale_after_refusal' => $readyStale,
                  'cleared_after_heed' => $readyCleared,
                  'saved_helper_matches' => $readyHelper > 0 && $savedHelper === $readyHelper,
               ],
               Op::Identical,
               [
                  'threw' => false,
                  'ready' => true,
                  'helper_forked' => true,
                  'stale_after_refusal' => true,
                  'cleared_after_heed' => true,
                  'saved_helper_matches' => true,
               ],
            )
            ->assert();
      }
      finally {
         // @ Clean any server states and retire AutoTLS rendezvous leases BEFORE removing $root
         if ($pids !== null && is_dir($pids)) {
            @chmod($pids, 0755);
         }
         foreach ($Servers as $Server) {
            @chmod($Server->Process->State->pidFile, 0644);
            $Server->Process->State->clean();
         }
         foreach ($AutoTLSInstances as $AutoTLS) {
            $AutoTLS->retire();
         }
         Challenges::configure(null);

         // @ Restore static and global WPI state (break WPI & aliases first)
         unset($WPI->Request, $WPI->Response, $WPI->Router);

         Display::$segments = $savedDisplay;
         TCP_Server_CLI::$Application = $savedApplication;
         TCP_Server_CLI::$context = $savedContext ?? [];
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $savedDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$Protocols = $savedProtocols;
         TCP_Server_CLI::$ListenerProtocols = $savedListenerProtocols;
         TCP_Server_CLI::$maxRequests = $savedMaxRequests;
         TCP_Server_CLI::$jitter = $savedJitter;
         TCP_Server_CLI::$maxMemory = $savedMaxMemory;
         TCP_Server_CLI::$collectors = $savedCollectors;
         HTTP_Server_CLI::$protocols = $savedHTTPProtocols;
         HTTP_Server_CLI::$modes = $savedModes;
         HTTP_Server_CLI::$enableHTTP2 = $savedHTTP2;
         HTTP_Server_CLI::$health = $savedHealth;
         HTTP_Server_CLI::$metrics = $savedMetrics;
         HTTP_Server_CLI::$Access = $OldAccess;
         HTTP_Server_CLI::$Census = $OldCensus;
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($OldWPIRequest !== null) {
            $WPI->Request = $OldWPIRequest;
         }
         if ($OldWPIResponse !== null) {
            $WPI->Response = $OldWPIResponse;
         }
         if ($OldWPIRouter !== null) {
            $WPI->Router = $OldWPIRouter;
         }
         if ($OldWPIServer !== null) {
            $WPI->Server = $OldWPIServer;
         }
         else {
            unset($WPI->Server);
         }

         // @ Remove the reserved temporary tree — links are removed, never followed
         if ($root !== null) {
            $Remove = static function (string $path) use (&$Remove): void {
               if (is_link($path) || is_dir($path) === false) {
                  @unlink($path);

                  return;
               }
               @chmod($path, 0700);
               foreach (scandir($path) ?: [] as $entry) {
                  if ($entry !== '.' && $entry !== '..') {
                     $Remove("{$path}/{$entry}");
                  }
               }
               @rmdir($path);
            };
            $Remove($root);
         }
      }
   }),
);
