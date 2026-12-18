<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Logs\Backlog;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Backlog and LogsCommand discover storage/projects/<scope>/logs and pids while rejecting symlinks at every level',
   test: function () {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $suffix = bin2hex(random_bytes(3));
      $logsDir = "{$storage}/logs";
      $projectSub = "LogSub_{$suffix}";
      $projectScope = "LogProj~{$suffix}";
      $symLogsScope = "SymLogs~{$suffix}";
      $outsideDir = "{$storage}/backlog-outside-{$suffix}";
      $lab = (string) realpath(Temporaries::reserve('logs'));
      chmod($lab, 0o700);

      $purge = static function (string $path) use (&$purge): void {
         if (is_link($path)) {
            @unlink($path);

            return;
         }
         if (is_dir($path)) {
            foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
               $purge("{$path}/{$entry}");
            }
            @rmdir($path);

            return;
         }
         @unlink($path);
      };

      try {
         @mkdir("{$logsDir}/{$projectSub}/deep", 0o755, true);
         @mkdir("{$storage}/projects/{$projectScope}/logs", 0o755, true);
         @mkdir("{$storage}/projects/{$symLogsScope}", 0o755, true);
         @mkdir("{$outsideDir}/logs", 0o755, true);

         $topFile = "{$logsDir}/Top_{$suffix}.log";
         $subFile = "{$logsDir}/{$projectSub}/Web.log";
         $subArchive = "{$logsDir}/{$projectSub}/Web.log.1";
         $deepFile = "{$logsDir}/{$projectSub}/deep/Hidden.log";
         $projFile = "{$storage}/projects/{$projectScope}/logs/Server.log";
         $projArchive = "{$storage}/projects/{$projectScope}/logs/Server.log.2";
         $outsideFile = "{$outsideDir}/Secret.log";
         $outsideProjFile = "{$outsideDir}/logs/Secret.log";

         file_put_contents($topFile, "{\"timestamp\":100.0,\"level\":\"info\",\"channel\":\"Top\",\"message\":\"top-msg-{$suffix}\",\"project\":\"framework\"}\n");
         file_put_contents($subArchive, "{\"timestamp\":90.0,\"level\":\"info\",\"channel\":\"Web\",\"message\":\"sub-rot-{$suffix}\",\"project\":\"SubProj\"}\n");
         file_put_contents($subFile, "{\"timestamp\":110.0,\"level\":\"info\",\"channel\":\"Web\",\"message\":\"sub-msg-{$suffix}\",\"project\":\"SubProj\"}\n");
         file_put_contents($deepFile, "{\"timestamp\":115.0,\"level\":\"info\",\"channel\":\"Deep\",\"message\":\"deep-msg-{$suffix}\",\"project\":\"SubProj\"}\n");
         file_put_contents($projArchive, "{\"timestamp\":95.0,\"level\":\"info\",\"channel\":\"Server\",\"message\":\"proj-rot-{$suffix}\",\"project\":\"{$projectScope}\"}\n");
         file_put_contents($projFile, "{\"timestamp\":120.0,\"level\":\"info\",\"channel\":\"Server\",\"message\":\"proj-msg-{$suffix}\",\"project\":\"{$projectScope}\"}\n");
         file_put_contents($outsideFile, "{\"timestamp\":125.0,\"level\":\"info\",\"channel\":\"Leak\",\"message\":\"leak-msg-{$suffix}\",\"project\":\"leak\"}\n");
         file_put_contents($outsideProjFile, "{\"timestamp\":126.0,\"level\":\"info\",\"channel\":\"Leak\",\"message\":\"leak-proj-dir-{$suffix}\",\"project\":\"leak\"}\n");

         // ! Symlink traps: file link, subdir link, rotation link, project dir link (with real logs/Secret.log), and per-project logs dir link
         $symFile = "{$logsDir}/Sym_{$suffix}.log";
         $symSubDir = "{$logsDir}/SymSub_{$suffix}";
         $symRot = "{$topFile}.1";
         $symProjDir = "{$storage}/projects/SymProj_{$suffix}";
         $symProjLogsDir = "{$storage}/projects/{$symLogsScope}/logs";
         symlink($outsideFile, $symFile);
         symlink($outsideDir, $symSubDir);
         symlink($outsideFile, $symRot);
         symlink($outsideDir, $symProjDir);
         symlink($outsideDir, $symProjLogsDir);

         // # 1. scan() finds top-level, depth-1 subdir, and storage/projects/<scope>/logs (+ rotations)
         $Backlog = new Backlog("{$logsDir}/");
         $scanned = $Backlog->scan();

         yield assert(
            assertion: in_array($topFile, $scanned, true)
               && in_array($subArchive, $scanned, true)
               && in_array($subFile, $scanned, true)
               && in_array($projArchive, $scanned, true)
               && in_array($projFile, $scanned, true)
               && in_array($deepFile, $scanned, true) === false
               && in_array($symFile, $scanned, true) === false
               && in_array("{$symSubDir}/Secret.log", $scanned, true) === false
               && in_array($symRot, $scanned, true) === false
               && in_array("{$symProjDir}/logs/Secret.log", $scanned, true) === false
               && in_array("{$symProjLogsDir}/Secret.log", $scanned, true) === false
               && in_array($outsideFile, $scanned, true) === false
               && in_array($outsideProjFile, $scanned, true) === false,
            description: 'Backlog::scan() discovers top-level, depth-1 subdirs and storage/projects/*/logs (+ rotations), skips depth-2 and all symlinks (including project dir and per-project logs links)'
         );

         // # 2. read() merges records ascending across all discovered locations
         $Records = iterator_to_array($Backlog->read());
         $messages = [];
         foreach ($Records as $Record) {
            if (str_contains($Record->message, $suffix)) {
               $messages[] = $Record->message;
            }
         }
         yield assert(
            assertion: $messages === [
               "sub-rot-{$suffix}",
               "proj-rot-{$suffix}",
               "top-msg-{$suffix}",
               "sub-msg-{$suffix}",
               "proj-msg-{$suffix}",
            ],
            description: 'Backlog::read() merges records across legacy, subdir and per-project logs in ascending timestamp order without reading symlinked targets'
         );

         // # 3. following() picks up live appends and new files in subdirs and storage/projects/<scope>/logs
         $Following = $Backlog->following();
         $initial = $Following->current();
         $newProjFile = "{$storage}/projects/{$projectScope}/logs/Worker.log";
         file_put_contents($subFile, "{\"timestamp\":130.0,\"level\":\"info\",\"channel\":\"Web\",\"message\":\"live-sub-{$suffix}\",\"project\":\"SubProj\"}\n", FILE_APPEND);
         file_put_contents($newProjFile, "{\"timestamp\":131.0,\"level\":\"info\",\"channel\":\"Worker\",\"message\":\"live-proj-{$suffix}\",\"project\":\"{$projectScope}\"}\n");
         file_put_contents($outsideFile, "{\"timestamp\":132.0,\"level\":\"info\",\"channel\":\"Leak\",\"message\":\"live-leak-{$suffix}\",\"project\":\"leak\"}\n", FILE_APPEND);
         file_put_contents($outsideProjFile, "{\"timestamp\":133.0,\"level\":\"info\",\"channel\":\"Leak\",\"message\":\"live-leak-proj-{$suffix}\",\"project\":\"leak\"}\n", FILE_APPEND);
         $Following->next();
         $chunk = (string) $Following->current();

         yield assert(
            assertion: $initial === ''
               && str_contains($chunk, "live-sub-{$suffix}")
               && str_contains($chunk, "live-proj-{$suffix}")
               && str_contains($chunk, "live-leak-{$suffix}") === false
               && str_contains($chunk, "live-leak-proj-{$suffix}") === false,
            description: 'Backlog::following() streams new appends from subdirs and per-project logs while ignoring all symlink traps'
         );

         // # 4. Explicit directories parameter works independently of BOOTGLY_STORAGE_DIR
         $custom = new Backlog($outsideDir, directories: ["{$storage}/projects/{$projectScope}/logs"]);
         $customFiles = array_map('basename', $custom->scan());
         yield assert(
            assertion: in_array('Secret.log', $customFiles, true)
               && in_array('Server.log', $customFiles, true),
            description: 'Backlog explicit directories parameter scans additional directories alongside primary'
         );

         // # 5. Isolated storage root: symlinked storage/projects trap + LogsCommand (--project & attach())
         $runIsolated = static function (string $storageDir, string $body) use ($lab): array {
            $id = bin2hex(random_bytes(3));
            $script = "{$lab}/iso-{$id}.php";
            $err = "{$lab}/iso-{$id}.err";
            file_put_contents(
               $script,
               "<?php\nrequire " . var_export(BOOTGLY_ROOT_DIR . 'autoboot.php', true) . ";\n{$body}\n"
            );
            $command = 'BOOTGLY_STORAGE_DIR=' . escapeshellarg($storageDir)
               . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
               . ' 2>' . escapeshellarg($err);
            $stdout = (string) shell_exec($command);
            $stderr = is_file($err) ? (string) file_get_contents($err) : '';
            @unlink($script);
            @unlink($err);
            $decoded = json_decode(trim($stdout), true);

            return [is_array($decoded) ? $decoded : ['stdout' => $stdout], $stderr];
         };

         // ## 5a. storage/projects -> outside symlink trap is never followed
         $symRootStorage = "{$lab}/sym-root";
         $symRootOutside = "{$lab}/sym-outside";
         mkdir("{$symRootStorage}/logs", 0o700, true);
         mkdir("{$symRootOutside}/TrapProj/logs", 0o700, true);
         file_put_contents(
            "{$symRootOutside}/TrapProj/logs/Trapped.log",
            "{\"timestamp\":200.0,\"level\":\"info\",\"channel\":\"Trap\",\"message\":\"trapped-root-link\",\"project\":\"TrapProj\"}\n"
         );
         symlink($symRootOutside, "{$symRootStorage}/projects");

         [$symData, $symStderr] = $runIsolated($symRootStorage, <<<'CODE'
use Bootgly\ACI\Logs\Backlog;

$Backlog = new Backlog(BOOTGLY_STORAGE_DIR . 'logs/');
$scanned = $Backlog->scan();
$records = iterator_to_array($Backlog->read());

echo json_encode([
   'scanned' => $scanned,
   'count' => count($records),
]);
CODE);

         yield assert(
            assertion: $symStderr === ''
               && ($symData['scanned'] ?? null) === []
               && ($symData['count'] ?? null) === 0,
            description: 'Backlog refuses a symlinked storage/projects directory and never discovers logs behind it (' . var_export([$symData, $symStderr], true) . ')'
         );

         // ## 5b. LogsCommand --project filtering and attach() per-project States::resolve()
         $cmdStorage = "{$lab}/s";
         mkdir("{$cmdStorage}/logs", 0o700, true);
         mkdir("{$cmdStorage}/projects/A~B/logs", 0o700, true);
         mkdir("{$cmdStorage}/projects/Other~App/logs", 0o700, true);

         file_put_contents(
            "{$cmdStorage}/logs/Core.log",
            "{\"timestamp\":100.0,\"level\":\"info\",\"channel\":\"Core\",\"message\":\"core-line\",\"project\":\"framework\"}\n"
         );
         file_put_contents(
            "{$cmdStorage}/projects/A~B/logs/Server.log",
            "{\"timestamp\":110.0,\"level\":\"info\",\"channel\":\"Server\",\"message\":\"ab-project-line\",\"project\":\"A/B\",\"instance\":\"7201\"}\n"
         );
         file_put_contents(
            "{$cmdStorage}/projects/Other~App/logs/Server.log",
            "{\"timestamp\":120.0,\"level\":\"info\",\"channel\":\"Server\",\"message\":\"other-project-line\",\"project\":\"Other/App\",\"instance\":\"7202\"}\n"
         );

         [$cmdData, $cmdStderr] = $runIsolated($cmdStorage, <<<'CODE'
use const Bootgly\CLI;
use Bootgly\ABI\Context;
use Bootgly\ACI\Process\State;
use Bootgly\ACI\Process\States;
use Bootgly\CLI\Terminal\Output;
use Bootgly\commands\LogsCommand;

$Command = new LogsCommand;

// 1. LogsCommand::run() with --project=A/B discovers storage/projects/A~B/logs/Server.log
$Host = new Output('php://memory');
$Terminal = CLI->Terminal;
$Restore = $Terminal->Output;
$Terminal->Output = $Host;
try {
   $ok = $Command->run([], ['json' => true, 'project' => 'A/B']);
}
finally {
   $Terminal->Output = $Restore;
}
rewind($Host->stream);
$filteredOutput = (string) stream_get_contents($Host->stream);

// 2. Live authenticated per-project State under storage/projects/A~B/pids/ + tap socket
Context::bind('A~B');
$State = new State('A~B', '7201');
$held = $State->lock(LOCK_EX | LOCK_NB);
$State->save([
   'master' => posix_getpid(),
   'workers' => [],
   'started' => time(),
   'type' => 'WPI',
   'host' => '127.0.0.1',
   'port' => 7201,
]);
Context::reset();

$Resolved = States::resolve('A~B', '7201');
$expectedTap = rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects/A~B/pids/A~B.7201.logs.sock';

$Server = @stream_socket_server("unix://{$State->tapFile}");
$serverBound = is_resource($Server);
$Attach = new ReflectionMethod(LogsCommand::class, 'attach');

$Host2 = new Output('php://memory');
$Terminal->Output = $Host2;
try {
   [$liveSockets, $liveNotes, $liveRefused] = $Attach->invoke($Command, ['project' => 'A/B']);
   $attachedCount = count($liveSockets);
   foreach ($liveSockets as $Socket) {
      @fclose($Socket);
   }
   if ($serverBound) {
      @fclose($Server);
   }
   @unlink($State->tapFile);

   [$deadSockets, $deadNotes, $deadRefused] = $Attach->invoke($Command, ['project' => 'A/B', 'instance' => '7201']);
}
finally {
   $Terminal->Output = $Restore;
   $State->clean();
}

echo json_encode([
   'ok' => $ok,
   'filteredOutput' => $filteredOutput,
   'held' => $held,
   'resolvedTap' => $Resolved?->tapFile,
   'expectedTap' => $expectedTap,
   'serverBound' => $serverBound,
   'attachedCount' => $attachedCount,
   'liveNotes' => $liveNotes,
   'liveRefused' => $liveRefused,
   'deadSocketsCount' => count($deadSockets),
   'deadNotes' => $deadNotes,
   'deadRefused' => $deadRefused,
]);
CODE);

         yield assert(
            assertion: $cmdStderr === ''
               && ($cmdData['ok'] ?? null) === true
               && str_contains((string) ($cmdData['filteredOutput'] ?? ''), 'ab-project-line')
               && str_contains((string) ($cmdData['filteredOutput'] ?? ''), 'core-line') === false
               && str_contains((string) ($cmdData['filteredOutput'] ?? ''), 'other-project-line') === false,
            description: 'LogsCommand --project discovers storage/projects/<scope>/logs/*.log and filters out framework and sibling projects (' . var_export([$cmdData, $cmdStderr], true) . ')'
         );

         yield assert(
            assertion: ($cmdData['held'] ?? null) === true
               && ($cmdData['resolvedTap'] ?? null) === ($cmdData['expectedTap'] ?? '')
               && ($cmdData['serverBound'] ?? null) === true
               && ($cmdData['liveRefused'] ?? null) === false
               && ($cmdData['attachedCount'] ?? null) === 1
               && ($cmdData['liveNotes'] ?? null) === []
               && ($cmdData['deadRefused'] ?? null) === false
               && ($cmdData['deadSocketsCount'] ?? null) === 0
               && str_contains((string) ($cmdData['deadNotes'][0] ?? ''), 'following files only'),
            description: 'LogsCommand::attach() resolves per-project storage/projects/<scope>/pids/ via States::resolve() and attaches to the live tap socket (' . var_export([$cmdData, $cmdStderr], true) . ')'
         );
      }
      finally {
         @unlink("{$logsDir}/Top_{$suffix}.log");
         @unlink("{$logsDir}/Top_{$suffix}.log.1");
         @unlink("{$logsDir}/Sym_{$suffix}.log");
         @unlink("{$logsDir}/SymSub_{$suffix}");
         @unlink("{$storage}/projects/SymProj_{$suffix}");
         @unlink("{$storage}/projects/{$symLogsScope}/logs");
         $purge("{$logsDir}/{$projectSub}");
         $purge("{$storage}/projects/{$projectScope}");
         $purge("{$storage}/projects/{$symLogsScope}");
         $purge($outsideDir);
         $purge($lab);
      }
   }
);
