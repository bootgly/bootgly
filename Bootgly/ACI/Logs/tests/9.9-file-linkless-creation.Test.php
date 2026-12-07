<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Levels;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handlers\File;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


// ! The in-place creation runs where `link()` cannot: a tmpfs with its inodes
//   spent — the temporary takes the last one, so both links fail and the
//   writer falls back to `fopen()`'s `x`. Mounting one needs a user and a
//   mount namespace whose capabilities survive into the child (`--keep-caps`);
//   root takes the privileged path, which never creates in place. Where it
//   cannot run, the case is skipped and says why on stderr. A directory owned
//   by another identity needs a second user mapped from the writer's
//   subordinate range: without one, that leg alone is not measured.
$probe = function (array $command): bool {
   if (function_exists('proc_open') === false) {
      return false;
   }
   $Process = @proc_open(
      $command,
      [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
      $pipes
   );
   if (is_resource($Process) === false) {
      return false;
   }
   $deadline = microtime(true) + 10;
   do {
      $status = proc_get_status($Process);
      if ($status['running'] === false) {
         proc_close($Process);

         return $status['exitcode'] === 0;
      }
      usleep(10000);
   }
   while (microtime(true) < $deadline);
   proc_terminate($Process, 9);
   proc_close($Process);

   return false;
};
$namespace = ['unshare', '--user', '--map-current-user', '--mount', '--keep-caps'];
$mount = 'mount -t tmpfs -o nr_inodes=4,size=1m tmpfs "$0"';
$reason = null;
$foreign = null;
if (function_exists('proc_open') === false || function_exists('posix_geteuid') === false) {
   $reason = 'proc_open() or posix_geteuid() is not available';
}
else if (posix_geteuid() === 0) {
   $reason = 'root takes the privileged path, which never creates a log in place';
}
else {
   $given = Temporaries::reserve('logs-linkless-probe');
   if ($probe([...$namespace, 'sh', '-c', $mount, $given]) === false) {
      $reason = 'a user and mount namespace that may mount a tmpfs cannot be created here';
   }
   else {
      // ! Another identity: the next uid, mapped from the writer's subordinate range
      $user = (string) (posix_getpwuid(posix_geteuid())['name'] ?? '');
      foreach (@file('/etc/subuid', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
         $fields = explode(':', $line);
         if (count($fields) === 3 && ($fields[0] === $user || $fields[0] === (string) posix_geteuid())) {
            $other = posix_geteuid() + 1;
            $mapped = [...$namespace, '--map-users', "{$other}:{$fields[1]}:1"];
            if ($probe([...$mapped, 'sh', '-c', $mount, $given])) {
               $namespace = $mapped;
               $foreign = $other;
            }
            break;
         }
      }
   }
   @rmdir($given);
}
if ($reason !== null) {
   fwrite(STDERR, "9.9-file-linkless-creation: skipped — {$reason}.\n");
}

/**
 * Where `link()` cannot work, a File sink creates a missing log in place only in a directory nobody else can write.
 *
 * The in-place creation uses `fopen()`'s `x`, which follows a dangling link:
 * whoever else can write the log directory could plant one at that instant —
 * or, where hard links work, move the creator's temporary away and back
 * across both its `link()`s to send it there. So the writer creates in place
 * only in a directory it owns that its group and others cannot write, and
 * refuses anywhere else. A normal filesystem never reaches that path: a
 * shared directory still gets its log through `link()`.
 */
return new Test(
   description: 'File handler creates a log in place, where hard links fail, only in a directory nobody else can write',
   skip: $reason !== null,
   test: function () use ($namespace, $mount, $foreign) {
      $base = (string) realpath(Temporaries::reserve('logs-linkless'));
      $mounted = "{$base}/mnt";
      $child = "{$base}/child.php";
      mkdir($mounted);

      // ! The child logs on the mounted tmpfs, one directory mode a leg, and
      //   reports whether `link()` works there and what each leg left
      file_put_contents($child, <<<'PHP'
      <?php
      // ! The classes only — no boot: the framework's storage is never touched
      $root = $_SERVER['argv'][2];
      spl_autoload_register(static function (string $class) use ($root): void {
         $file = "$root/" . str_replace('\\', '/', $class) . '.php';
         if (is_file($file)) {
            require $file;
         }
      });
      use Bootgly\ACI\Logs\Data\Levels;
      use Bootgly\ACI\Logs\Data\Record;
      use Bootgly\ACI\Logs\Handlers\File;
      File::mute();
      $mounted = $_SERVER['argv'][3];
      $other = $_SERVER['argv'][4];
      $report = ['foreign' => null];
      // ? Proof the fallback is reached: in a directory, as in every leg, a
      //   link of a file must fail — on tmpfs a link spends an inode too
      mkdir("$mounted/probe");
      $made = fopen("$mounted/probe/file", 'x');
      $report['linkable'] = $made !== false && @link("$mounted/probe/file", "$mounted/probe/second");
      if ($made !== false) {
         fclose($made);
      }
      @unlink("$mounted/probe/second");
      @unlink("$mounted/probe/file");
      @rmdir("$mounted/probe");
      // ! Each write bit alone: the group's (0775), then others' without the group's (0757)
      foreach (['private' => 0755, 'group' => 0775, 'world' => 0757] as $leg => $mode) {
         $logs = "$mounted/$leg";
         mkdir($logs);
         chmod($logs, $mode);
         $handled = (new File("$logs/app.log"))->handle(new Record(Levels::Info, 'linkless', "leg-$leg"));
         clearstatcache();
         $report[$leg] = ['handled' => $handled, 'created' => is_file("$logs/app.log") || is_link("$logs/app.log")];
         // ! Free the inode for the next leg
         @unlink("$logs/app.log");
         @rmdir($logs);
      }
      // @ A directory another identity owns, that neither its group nor others
      //   can write — the writer still creates in it through CAP_DAC_OVERRIDE:
      //   its owner may make it writable, or plant a link, at any time
      if ($other !== '') {
         $logs = "$mounted/foreign";
         mkdir($logs);
         chown($logs, (int) $other);
         chmod($logs, 0755);
         clearstatcache();
         $owned = fileowner($logs) === (int) $other;
         $handled = (new File("$logs/app.log"))->handle(new Record(Levels::Info, 'linkless', 'leg-foreign'));
         clearstatcache();
         $report['foreign'] = ['owned' => $owned, 'handled' => $handled, 'created' => is_file("$logs/app.log") || is_link("$logs/app.log")];
         @unlink("$logs/app.log");
         @rmdir($logs);
      }
      echo json_encode($report);
      PHP);

      $output = '';
      $errors = '';
      $control = false;
      $controlled = false;
      try {
         $Process = proc_open(
            [
               ...$namespace,
               'sh', '-c', "{$mount} && exec \"\$@\"", $mounted,
               PHP_BINARY,
               '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.jit=0',
               '-r', 'require $_SERVER["argv"][1];',
               $child, BOOTGLY_ROOT_BASE, $mounted, (string) $foreign
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
         );
         if (is_resource($Process)) {
            $output = (string) stream_get_contents($pipes[1]);
            $errors = trim((string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($Process);
         }

         // @ Control: on this filesystem `link()` works, and a directory its
         //   group can write still gets its log
         $shared = "{$base}/shared";
         mkdir($shared);
         chmod($shared, 0775);
         $control = (new File("{$shared}/app.log"))->handle(new Record(Levels::Info, 'linkless', 'control'));
         clearstatcache();
         $controlled = is_file("{$shared}/app.log") && filesize("{$shared}/app.log") > 0;
      }
      finally {
         @unlink("{$base}/shared/app.log");
         @rmdir("{$base}/shared");
         @unlink($child);
         @rmdir($mounted);
         @rmdir($base);
      }

      /** @var array{linkable?: bool, private?: array{handled: bool, created: bool}, group?: array{handled: bool, created: bool}, world?: array{handled: bool, created: bool}, foreign?: array{owned: bool, handled: bool, created: bool}|null}|null $report */
      $report = json_decode($output, true);
      $shown = $output !== '' ? $output : "no report; stderr: {$errors}";

      yield assert(
         assertion: is_array($report) && ($report['linkable'] ?? true) === false
            && ($report['private']['handled'] ?? false) === true && ($report['private']['created'] ?? false) === true,
         description: "on the mounted tmpfs `link()` fails, and a private directory (0755, the writer's) still gets its log created in place ({$shown})"
      );
      yield assert(
         assertion: is_array($report) && ($report['group']['handled'] ?? true) === false && ($report['group']['created'] ?? true) === false,
         description: "a directory its group can write (0775) is refused: no log created in place ({$shown})"
      );
      yield assert(
         assertion: is_array($report) && ($report['world']['handled'] ?? true) === false && ($report['world']['created'] ?? true) === false,
         description: "a directory others can write, but not its group (0757), is refused: no log created in place ({$shown})"
      );
      if ($foreign === null) {
         fwrite(STDERR, "9.9-file-linkless-creation: the foreign-owner leg is not measured — no subordinate uid can be mapped here.\n");
      }
      yield assert(
         assertion: $foreign === null || (is_array($report) && ($report['foreign']['owned'] ?? false) === true
            && ($report['foreign']['handled'] ?? true) === false && ($report['foreign']['created'] ?? true) === false),
         description: "a directory another identity owns (0755) is refused: no log created in place ({$shown})"
      );
      yield assert(
         assertion: $control === true && $controlled,
         description: 'where `link()` works, a directory its group can write (0775) still gets its log'
      );
   }
);
