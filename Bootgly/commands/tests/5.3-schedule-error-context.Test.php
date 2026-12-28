<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\commands;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use const SIGHUP;
use const SIGKILL;
use const SIGTERM;
use const SIGUSR2;
use function assert;
use function count;
use function explode;
use function fclose;
use function file_put_contents;
use function fread;
use function function_exists;
use function getenv;
use function hrtime;
use function is_resource;
use function mb_check_encoding;
use function mkdir;
use function posix_kill;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function realpath;
use function rtrim;
use function str_contains;
use function stream_get_contents;
use function stream_select;
use function stream_set_blocking;
use function substr_count;
use function time;
use function usleep;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'ScheduleCommand: logs exception class, file, and line on STDERR (even when message is empty) with URI redaction and control-character escaping',
   test: function () {
      $base = (string) realpath(Temporaries::reserve('schedule-error-context'));
      $kit = "{$base}/kit";
      $runner = "{$base}/run.php";

      mkdir("{$kit}/projects/App/storage", 0755, true);
      file_put_contents("{$kit}/projects/Bootgly.projects.php", "<?php\nreturn ['App' => ['interfaces' => ['CLI']]];\n");
      file_put_contents("{$kit}/projects/App/App.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(boot: static function (): void {}, exportable: false, name: 'App');
PHP);

      $scheduleFile = "{$kit}/projects/App/schedule.php";
      file_put_contents($scheduleFile, <<<'PHP'
<?php
use Bootgly\ACI\Schedule;
use Bootgly\ACI\Schedule\Frequencies;
return static function (Schedule $Schedule): void {
   $Schedule->add('minha-tarefa', static function (): void {
      throw new DomainException;
   })->repeat(Frequencies::Secondly);
   $Schedule->add('com-mensagem', static function (): void {
      throw new RuntimeException("falha https://u:msgsecret@db.internal/\x1b[31m\nlinha2");
   })->repeat(Frequencies::Secondly);
   $Schedule->add('anonima', static function (): void {
      throw new class extends DomainException {};
   })->repeat(Frequencies::Secondly);
};
PHP);

      file_put_contents($runner, <<<'PHP'
<?php
$tree = $argv[1];
$kit = $argv[2];
define('BOOTGLY_WORKING_BASE', rtrim($kit, '/'));
define('BOOTGLY_WORKING_DIR', rtrim($kit, '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($kit, '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($tree, '/') . '/autoboot.php';
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\ProjectCommand, Script: Bootgly\CLI);
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\ScheduleCommand, Script: Bootgly\CLI);
exit((new Bootgly\commands\ProjectCommand)->run(array_slice($argv, 3), []) ? 0 : 1);
PHP);

      try {
         // # 1. Live worker logs class, file, and line for message-less, messaged, and anonymous exceptions
         $env = getenv();
         unset($env['BOOTGLY_STORAGE_DIR']);
         $pipes = [];
         $Process = proc_open(
            [PHP_BINARY, $runner, BOOTGLY_ROOT_BASE, $kit, 'App', 'schedule', 'run'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $kit,
            $env
         );
         $stderr = '';
         if (is_resource($Process)) {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $deadline = time() + 5;
            while (
               time() < $deadline
               && (
                  str_contains($stderr, '[schedule.job minha-tarefa]') === false
                  || str_contains($stderr, '[schedule.job com-mensagem]') === false
                  || str_contains($stderr, '[schedule.job anonima]') === false
               )
            ) {
               $read = [$pipes[2]];
               $write = null;
               $except = null;
               if (@stream_select($read, $write, $except, 0, 200_000) > 0) {
                  $chunk = (string) stream_get_contents($pipes[2]);
                  if ($chunk !== '') {
                     $stderr .= $chunk;
                  }
               }
               else {
                  usleep(50_000);
               }
            }
            proc_terminate($Process, SIGTERM);
            usleep(100_000);
            $stderr .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($Process);
         }

         $emptyLine = '';
         $messagedLine = '';
         $anonLine = '';
         foreach (explode("\n", rtrim($stderr, "\n")) as $line) {
            if ($emptyLine === '' && str_contains($line, '[schedule.job minha-tarefa]')) {
               $emptyLine = $line;
            }
            elseif ($messagedLine === '' && str_contains($line, '[schedule.job com-mensagem]')) {
               $messagedLine = $line;
            }
            elseif ($anonLine === '' && str_contains($line, '[schedule.job anonima]')) {
               $anonLine = $line;
            }
         }

         yield assert(
            assertion: $emptyLine === "[schedule.job minha-tarefa] DomainException in {$scheduleFile}:6",
            description: "Message-less exception logs class, file, and line instead of a blank line: {$emptyLine}"
         );

         yield assert(
            assertion: str_contains($messagedLine, "[schedule.job com-mensagem] RuntimeException: ")
               && str_contains($messagedLine, 'falha https://db.internal/\u001b[31m\nlinha2')
               && str_contains($messagedLine, " in {$scheduleFile}:9")
               && str_contains($messagedLine, 'msgsecret') === false
               && str_contains($messagedLine, "\x1b") === false,
            description: "Messaged exception logs class, redacted/escaped message, file, and line on one line: {$messagedLine}"
         );

         yield assert(
            assertion: str_contains($anonLine, '[schedule.job anonima] DomainException@anonymous')
               && str_contains($anonLine, '\u0000')
               && str_contains($anonLine, "\0") === false
               && str_contains($anonLine, " in {$scheduleFile}:12"),
            description: "Anonymous exception class escapes NUL bytes and logs file and line: {$anonLine}"
         );

         // # 2. Empty and whitespace-only exceptions during boot log class on STDOUT and class/file/line on STDERR
         $bootScript = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';
exit((new Bootgly\commands\ScheduleCommand())->run(['run']) ? 0 : 1);
PHP;
         foreach ([
            'empty' => "<?php\nthrow new DomainException;\n",
            'spaces' => "<?php\nthrow new DomainException('   ');\n",
         ] as $variant => $code) {
            $bootDir = "{$base}/boot-{$variant}";
            mkdir("{$bootDir}/storage", 0755, true);
            $bootFile = "{$bootDir}/schedule.php";
            file_put_contents($bootFile, $code);
            $bPipes = [];
            $BootProc = proc_open(
               [PHP_BINARY, '-r', $bootScript, $bootDir, BOOTGLY_ROOT_BASE],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $bPipes,
               $bootDir
            );
            $bootOut = '';
            $bootErr = '';
            $bootExit = 0;
            if (is_resource($BootProc)) {
               $bootOut = (string) stream_get_contents($bPipes[1]);
               $bootErr = (string) stream_get_contents($bPipes[2]);
               fclose($bPipes[1]);
               fclose($bPipes[2]);
               $bootExit = proc_close($BootProc);
            }
            $bootPlain = (string) preg_replace('/\e\[[0-9;]*m/', '', $bootOut);

            yield assert(
               assertion: $bootExit !== 0
                  && str_contains($bootPlain, 'Failed to load schedule: DomainException')
                  && str_contains($bootErr, "[schedule.boot] DomainException in {$bootFile}:2")
                  && str_contains($bootErr, 'DomainException:  ') === false,
               description: "Boot failure ({$variant}) prints class on STDOUT and collapsed class/file/line on STDERR: out={$bootPlain} err={$bootErr}"
            );
         }

         // # 3. report() redacts URI secrets on class/message/file, scrubs invalid UTF-8, escapes controls, and collapses spaces-only messages
         $redactScript = <<<'PHP'
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';

final class MemUriStream
{
   public mixed $context = null;
   private string $body = '';
   private int $pos = 0;

   public function stream_open (string $path, string $mode, int $options, null|string &$openedPath): bool
   {
      $this->body = "<?php\nreturn new class extends DomainException {};\n";
      $this->pos = 0;
      $openedPath = $path;

      return true;
   }

   public function stream_read (int $count): string
   {
      $chunk = substr($this->body, $this->pos, $count);
      $this->pos += strlen($chunk);

      return $chunk;
   }

   public function stream_eof (): bool
   {
      return $this->pos >= strlen($this->body);
   }

   public function stream_set_option (int $option, int $arg1, null|int $arg2): bool
   {
      return false;
   }

   /** @return array<int|string,int> */
   public function stream_stat (): array
   {
      return [];
   }

   /** @return array<int|string,int> */
   public function url_stat (string $path, int $flags): array
   {
      return [];
   }
}

stream_wrapper_register('memuri', MemUriStream::class);
$Command = new Bootgly\commands\ScheduleCommand();
$Report = new ReflectionMethod($Command, 'report');

// 3a. Invalid UTF-8 + URI credentials + controls in message and file
$Exception = new DomainException("bad \xFF\xFE https://u:bodysecret@svc.test/\r\nline2");
$File = new ReflectionProperty(Exception::class, 'file');
$File->setValue($Exception, "https://u:pathsecret@host.test/app\x1b[31m\xFF\xFE\nsched.php");
$Line = new ReflectionProperty(Exception::class, 'line');
$Line->setValue($Exception, 77);
$Report->invoke($Command, 'schedule.job probe', $Exception);

// 3b. Anonymous class defined via a URI-credential stream wrapper (pins URI::redact on $Throwable::class)
$Anon = require 'memuri://u:clssecret@host.test/anon.php';
$Report->invoke($Command, 'schedule.job cls', $Anon);

// 3c. Spaces-only message collapses to `Class in file:line` without blank padding
$Spaces = new DomainException('   ');
$File->setValue($Spaces, '/tmp/spaces.php');
$Line->setValue($Spaces, 42);
$Report->invoke($Command, 'schedule.job spaces', $Spaces);
PHP;
         $rPipes = [];
         $RedactProc = proc_open(
            [PHP_BINARY, '-r', $redactScript, BOOTGLY_ROOT_BASE],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $rPipes,
            $base
         );
         $redactErr = '';
         if (is_resource($RedactProc)) {
            $redactErr = (string) stream_get_contents($rPipes[2]);
            fclose($rPipes[1]);
            fclose($rPipes[2]);
            proc_close($RedactProc);
         }
         $redactLines = explode("\n", rtrim($redactErr, "\n"));

         yield assert(
            assertion: count($redactLines) === 3
               && mb_check_encoding($redactLines[0], 'UTF-8') === true
               && str_contains($redactLines[0], "\xFF") === false
               && str_contains($redactLines[0], "\xFE") === false
               && str_contains($redactLines[0], '[schedule.job probe] DomainException: bad ?? https://svc.test/\r\nline2 in https://host.test/app\u001b[31m??\nsched.php:77')
               && str_contains($redactLines[0], 'bodysecret') === false
               && str_contains($redactLines[0], 'pathsecret') === false
               && preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $redactLines[0]) === 0,
            description: "report() scrubs invalid UTF-8, redacts URI secrets, and escapes controls in message and file: {$redactErr}"
         );

         yield assert(
            assertion: mb_check_encoding($redactLines[1], 'UTF-8') === true
               && str_contains($redactLines[1], '[schedule.job cls] DomainException@anonymous')
               && str_contains($redactLines[1], 'memuri://host.test/anon.php')
               && str_contains($redactLines[1], 'clssecret') === false
               && str_contains($redactLines[1], "\0") === false
               && $redactLines[2] === '[schedule.job spaces] DomainException in /tmp/spaces.php:42',
            description: "report() redacts URI secrets embedded in anonymous class names and collapses spaces-only messages: {$redactErr}"
         );

         // # 4. Live SIGHUP/SIGUSR2 reload throwing empty and spaces-only exceptions falls back to class on STDOUT and logs [schedule.reload]
         if (function_exists('posix_kill')) {
            $reloadDir = "{$base}/reload-empty";
            mkdir("{$reloadDir}/storage", 0755, true);
            $reloadFile = "{$reloadDir}/schedule.php";
            file_put_contents($reloadFile, "<?php\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {};\n");
            $reloadHarness = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';

$Clock = new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_780_000_020);
$Loop = new Bootgly\ACI\Events\Watcher($Clock);
$Command = new Bootgly\commands\ScheduleCommand();
$Load = new ReflectionMethod($Command, 'load');
$Work = new ReflectionMethod($Command, 'work');
$file = BOOTGLY_WORKING_DIR . 'schedule.php';
$Schedule = $Load->invoke($Command, $file);
exit($Work->invoke($Command, $Schedule, $file, $Loop) ? 0 : 1);
PHP;
            $rlPipes = [];
            $ReloadProc = proc_open(
               [PHP_BINARY, '-r', $reloadHarness, $reloadDir, BOOTGLY_ROOT_BASE],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $rlPipes,
               $reloadDir
            );
            $rlOut = '';
            $rlErr = '';
            $rlExit = -1;
            $readUntilCount = static function (string &$out, string &$err, array $pipes, string $needle, int $expected, float $timeoutSec = 4.0): bool {
               $deadline = hrtime(true) + (int) ($timeoutSec * 1_000_000_000);
               while (hrtime(true) < $deadline) {
                  $out .= (string) fread($pipes[1], 4096);
                  $err .= (string) fread($pipes[2], 4096);
                  if (substr_count($out, $needle) >= $expected) {
                     return true;
                  }
                  usleep(10_000);
               }

               return false;
            };

            if (is_resource($ReloadProc)) {
               stream_set_blocking($rlPipes[1], false);
               stream_set_blocking($rlPipes[2], false);
               $rlPid = (int) proc_get_status($ReloadProc)['pid'];
               $started = $readUntilCount($rlOut, $rlErr, $rlPipes, 'Schedule worker started.', 1);

               if ($started) {
                  file_put_contents($reloadFile, "<?php\nthrow new DomainException;\n");
                  posix_kill($rlPid, SIGHUP);
                  $readUntilCount($rlOut, $rlErr, $rlPipes, 'Schedule reload failed:', 1);

                  file_put_contents($reloadFile, "<?php\nthrow new DomainException('   ');\n");
                  posix_kill($rlPid, SIGUSR2);
                  $readUntilCount($rlOut, $rlErr, $rlPipes, 'Schedule reload failed:', 2);

                  posix_kill($rlPid, SIGTERM);
                  stream_set_blocking($rlPipes[1], true);
                  stream_set_blocking($rlPipes[2], true);
                  $rlOut .= (string) stream_get_contents($rlPipes[1]);
                  $rlErr .= (string) stream_get_contents($rlPipes[2]);
               }
               else {
                  @posix_kill($rlPid, SIGKILL);
               }
               fclose($rlPipes[1]);
               fclose($rlPipes[2]);
               $rlExit = proc_close($ReloadProc);
            }
            $rlPlain = (string) preg_replace('/\e\[[0-9;]*m/', '', $rlOut);

            yield assert(
               assertion: $rlExit === 0
                  && substr_count($rlPlain, 'Schedule reload failed: DomainException (keeping previous schedule)') === 2
                  && substr_count($rlErr, "[schedule.reload] DomainException in {$reloadFile}:2") === 2
                  && str_contains($rlErr, 'DomainException:  ') === false,
               description: "Live SIGHUP/SIGUSR2 reload with empty/spaces exception prints class on STDOUT and logs [schedule.reload] on STDERR: out={$rlPlain} err={$rlErr}"
            );
         }

         // # 5. Outer work() catch throwing empty and spaces-only exceptions prints class on STDOUT and logs [schedule.worker]
         $workerScript = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';

$message = $argv[3];
$Clock = new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_780_000_020);
$Loop = new class ($Clock, $message) extends Bootgly\ACI\Events\Watcher {
   private string $throwMessage;

   public function __construct (Bootgly\ABI\Clock $Clock, string $throwMessage)
   {
      parent::__construct($Clock);
      $this->throwMessage = $throwMessage;
   }

   public function loop (): void
   {
      throw new DomainException($this->throwMessage);
   }
};
$Command = new Bootgly\commands\ScheduleCommand();
$Work = new ReflectionMethod($Command, 'work');
exit($Work->invoke($Command, new Bootgly\ACI\Schedule(), BOOTGLY_WORKING_DIR . 'schedule.php', $Loop) ? 0 : 1);
PHP;
         $workDir = "{$base}/worker-catch";
         mkdir("{$workDir}/storage", 0755, true);
         foreach (['empty' => '', 'spaces' => '   '] as $variant => $msg) {
            $wPipes = [];
            $WorkProc = proc_open(
               [PHP_BINARY, '-r', $workerScript, $workDir, BOOTGLY_ROOT_BASE, $msg],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $wPipes,
               $workDir
            );
            $wOut = '';
            $wErr = '';
            $wExit = 0;
            if (is_resource($WorkProc)) {
               $wOut = (string) stream_get_contents($wPipes[1]);
               $wErr = (string) stream_get_contents($wPipes[2]);
               fclose($wPipes[1]);
               fclose($wPipes[2]);
               $wExit = proc_close($WorkProc);
            }
            $wPlain = (string) preg_replace('/\e\[[0-9;]*m/', '', $wOut);

            yield assert(
               assertion: $wExit !== 0
                  && str_contains($wPlain, 'Schedule worker failed: DomainException')
                  && str_contains($wErr, '[schedule.worker] DomainException in ')
                  && str_contains($wErr, 'DomainException:  ') === false,
               description: "Outer work() catch ({$variant}) prints class on STDOUT and logs [schedule.worker] on STDERR: out={$wPlain} err={$wErr}"
            );
         }
      }
      finally {
         remove_recursively($base);
      }
   }
);
