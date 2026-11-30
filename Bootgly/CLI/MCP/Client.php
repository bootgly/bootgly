<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP;


use const JSON_UNESCAPED_SLASHES;
use const PHP_OS_FAMILY;
use const POSIX_RLIMIT_INFINITY;
use const POSIX_RLIMIT_NOFILE;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function count;
use function ctype_digit;
use function error_clear_last;
use function error_get_last;
use function explode;
use function fclose;
use function feof;
use function file_get_contents;
use function fread;
use function function_exists;
use function fwrite;
use function getenv;
use function hash_hmac;
use function hrtime;
use function in_array;
use function intdiv;
use function is_array;
use function is_dir;
use function is_executable;
use function is_file;
use function is_int;
use function is_resource;
use function is_string;
use function json_encode;
use function min;
use function octdec;
use function posix_getrlimit;
use function posix_setrlimit;
use function posix_strerror;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function restore_error_handler;
use function rtrim;
use function scandir;
use function serialize;
use function set_error_handler;
use function str_contains;
use function str_ends_with;
use function stream_select;
use function stream_set_blocking;
use function strlen;
use function strpos;
use function substr;
use function usleep;
use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\Reply;
use Bootgly\API\RPC\MCP_Client\Transport;


/**
 * The stdio transport of the MCP client: it launches the MCP server as a
 * child process and speaks newline-delimited JSON-RPC on its stdin and stdout.
 *
 * ```php
 * $Client = new MCP_Client(new CLI\MCP\Client(['npx', '-y', 'some-mcp-server']), name: 'App', version: '1.0.0');
 * ```
 *
 * - The command is an argv list, run without a shell, in `directory`.
 * - The child's environment is an allowlist of the parent's
 *   (`Client::ENVIRONMENT`: `PATH`, `HOME`, `USER`, `LOGNAME`, `SHELL`, `TERM`,
 *   `LANG`, `TMPDIR`) plus the `environment` given — credentials go there, as
 *   the spec wants for stdio. `inherit: true` passes the whole environment.
 *   The parent's other descriptors (its sockets, its files) never reach the
 *   child: each one it would inherit is set to `/dev/null` there (read from
 *   `/proc/self/fd` on Linux, `/dev/fd` elsewhere; inherited where neither
 *   lists them). The start takes one more descriptor for each one mapped: the
 *   soft open-files limit is raised by exactly that much for it (within the
 *   hard limit) and restored in the parent — the child keeps the raised one.
 *   Where that cannot make room (the soft limit equals the hard one, the hard
 *   one caps the raise, or ext-posix is missing), they are closed in the child
 *   instead: a shell (`/bin/sh`, else `/bin/bash --posix`) closes them and
 *   `exec`s the command, found on the parent's `PATH`, which keeps the process
 *   id. The shell's options (`SHELLOPTS`, `BASHOPTS`) are kept from it, it
 *   adds `PWD` and `SHLVL`, and a program it cannot run fails the message as
 *   an exit of the server.
 * - One `stream_select` loop under the deadline writes stdin without blocking
 *   and reads stdout and stderr apart: stderr goes to `Sink` (else it is
 *   read and dropped), so it never fills its pipe and stalls the child —
 *   what a child that exited left in it too. A
 *   signal that cuts the wait short is waited through; any other failure to
 *   wait (pipes numbered past `FD_SETSIZE`) fails the call (`Transport`).
 * - Lines that are not the awaited answer: notifications are skipped; in the
 *   session era a server `ping` is answered `{}` and any other server request
 *   Method not found; in the stateless era a server request is a violation,
 *   skipped and reported. Answers to earlier requests (late, after a timeout)
 *   are dropped.
 * - The child is started on the first message. An unexpected exit fails the
 *   message in flight and the next message starts a new child; a child that
 *   exited while idle is started again for the next message (in the legacy
 *   era after a new `initialize`).
 * - `close()` and destruction close stdin, wait, then `SIGTERM`, then
 *   `SIGKILL` — the direct child only: grandchildren a wrapper starts (`npx`,
 *   `uvx`, a shell script) are not reaped.
 *
 * It blocks the caller: use it in commands and jobs, never in request
 * handlers. POSIX only (`stream_select` on process pipes does not work on
 * Windows).
 */
final class Client extends Transport
{
   use Redactable;


   /** The parent's variables the child gets by default. */
   public const array ENVIRONMENT = ['PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'TERM', 'LANG', 'TMPDIR'];
   /** Seconds the child gets to exit after its stdin closes, then again after `SIGTERM`. */
   public const int GRACE = 1;
   /**
    * The launcher of a start the parent has no descriptors to map: the shell
    * closes the `$1` inherited descriptors that follow and `exec`s the rest
    * (the command), keeping the process id.
    */
   private const string LAUNCHER = 'i=$1; shift; while :; do case $i in 0) break;; esac; eval "exec $1>&-"; shift; i=$((i-1)); done; exec -- "$@"';

   // * Config
   /**
    * The command: an argv list, run without a shell.
    *
    * @var list<string>
    */
   public private(set) array $command;
   /** The child's working directory; null: the parent's. */
   public private(set) null|string $directory;
   /** Whether the child gets the parent's whole environment instead of the allowlist. */
   public private(set) bool $inherit;
   /** Seconds one request waits for its answer. */
   public private(set) int|float $timeout;
   /** The longest line read from the child, in bytes (newline excluded). */
   public private(set) int $line;

   // * Data
   /**
    * The variables given to the child, over the allowlist (they carry credentials).
    *
    * @var array<string,string>
    */
   #[Secret]
   private array $environment;
   /** `fn (string $chunk): void` — the child's stderr, as it arrives. */
   private null|Closure $Sink;
   /** `fn (Failure $Failure): void` — told of what the transport skips (violations, malformed lines). */
   private null|Closure $Reporter;

   // * Metadata
   /** The per-process key of the peer digest. */
   private static string $key = '';
   /**
    * The shell that runs the launcher (it closes descriptors past 9); probed
    * once per process: `[]` when none does, null until probed.
    *
    * @var null|list<string>
    */
   private static null|array $shell = null;
   /** The child's process id; `0` while none runs. */
   public private(set) int $pid = 0;
   /** @var null|resource */
   private $process = null;
   /** @var null|resource */
   private $input = null;
   /** @var null|resource */
   private $output = null;
   /** @var null|resource */
   private $error = null;
   /** The bytes read from stdout that do not form a whole line yet. */
   private string $buffer = '';
   /** The bytes still to write to stdin (the rest of a message, answers to the server). */
   private string $queue = '';
   /** Whether the rest of an overlong line is being dropped. */
   private bool $overflow = false;


   /**
    * @param array<mixed> $command The argv list (no shell): strings only.
    * @param null|string $directory The working directory (null: the parent's).
    * @param array<string,string> $environment Variables for the child, over the allowlist.
    * @param bool $inherit Pass the parent's whole environment instead of the allowlist.
    * @param int|float $timeout Seconds one request waits for its answer.
    * @param int $line The longest line read, in bytes (the Bootgly server's bound by default).
    * @param null|Closure $Sink `fn (string $chunk): void` — the child's stderr (else dropped).
    * @param null|Closure $Reporter `fn (Failure $Failure): void` — what the transport skips.
    *
    * @throws InvalidArgumentException An empty command or a non-positive timeout or line bound.
    * @throws RuntimeException On Windows.
    */
   public function __construct (
      array $command,
      null|string $directory = null,
      #[SensitiveParameter] array $environment = [],
      bool $inherit = false,
      int|float $timeout = 30,
      int $line = 4_194_304,
      null|Closure $Sink = null,
      null|Closure $Reporter = null
   )
   {
      // ?
      if (PHP_OS_FAMILY === 'Windows') {
         throw new RuntimeException('MCP stdio client: POSIX only (stream_select cannot wait on process pipes on Windows).');
      }
      if ($command === [] || array_is_list($command) === false) {
         throw new InvalidArgumentException('MCP stdio client: the command must be a non-empty argv list.');
      }
      $argv = [];
      foreach ($command as $argument) {
         if (is_string($argument) === false) {
            throw new InvalidArgumentException('MCP stdio client: every argument must be a string.');
         }
         $argv[] = $argument;
      }
      if ($timeout <= 0 || $line < 1) {
         throw new InvalidArgumentException('MCP stdio client: the timeout and the line bound must be positive.');
      }

      // * Config
      $this->command = $argv;
      $this->directory = $directory;
      $this->inherit = $inherit;
      $this->timeout = $timeout;
      $this->line = $line;

      // * Data
      $this->environment = $environment;
      $this->Sink = $Sink;
      $this->Reporter = $Reporter;

      // * Metadata
      // ! The era cache key: the command, the directory and the environment
      //   (a variable may switch the server's era), keyed per process so the
      //   digest of a credential cannot be checked against guesses
      self::$key = self::$key === '' ? random_bytes(32) : self::$key;
      $this->peer = 'stdio:' . hash_hmac('sha256', serialize([$argv, $directory, $environment, $inherit]), self::$key);
   }

   public function __destruct ()
   {
      $this->close();
   }

   /**
    * Release a child that exited while idle: the next message starts another
    * (and, in the legacy era, the client opens a new session first).
    */
   public function prepare (): void
   {
      // ?
      if ($this->process === null || $this->check()) {
         return;
      }

      // @
      $this->discard();
   }

   /**
    * Write one message to the child and, for a request, read until the
    * answer with its id arrives.
    *
    * @throws Failure `Transport` (the child cannot start or exited), `Timeout`
    *         (past the deadline) or `Protocol` (an answer line past the bound).
    */
   public function send (Exchange $Exchange): Reply
   {
      // ? A child that exited between `prepare()` and this message: this one fails, the next starts another
      if ($this->process !== null && $this->check() === false) {
         $this->discard();

         throw new Failure(Kinds::Transport, 'MCP stdio client: the server process exited.');
      }
      // !
      if ($this->process === null) {
         $this->launch();
      }
      $deadline = hrtime(true) + (int) ($this->timeout * 1_000_000_000);
      if ($Exchange->deadline !== null) {
         $deadline = min($deadline, $Exchange->deadline);
      }
      $stateless = in_array($Exchange->revision, MCP::STATELESS, true);
      $this->queue .= "{$Exchange->message}\n";
      // ! How many queued bytes end the message: the notification is sent once they are written
      $end = strlen($this->queue);

      // @@
      while (true) {
         // @@ The whole lines read so far
         while (($line = $this->next()) !== null) {
            $Reply = $this->handle($line, $Exchange, $stateless);
            if ($Reply !== null) {
               return $Reply;
            }
         }
         // ?: A notification is done once written
         if ($Exchange->id === null && $end <= 0) {
            return new Reply;
         }

         // ?
         $remaining = $deadline - hrtime(true);
         if ($remaining <= 0) {
            throw new Failure(Kinds::Timeout, 'MCP stdio client: no answer before the deadline.');
         }

         // ! Wait for the pipes
         $Readable = [];
         if ($this->output !== null) {
            $Readable[] = $this->output;
         }
         if ($this->error !== null) {
            $Readable[] = $this->error;
         }
         $Writable = $this->queue !== '' && $this->input !== null ? [$this->input] : [];
         $Except = null;
         // ! The wait's own warning, first: an application error handler or
         //   a signal handler run right after it never hides or replaces it
         $reason = '';
         set_error_handler(function (int $level, string $message) use (&$reason): bool {
            if ($reason === '') {
               $reason = $message;
            }

            return true;
         });
         try {
            $ready = stream_select($Readable, $Writable, $Except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1000));
         }
         finally {
            restore_error_handler();
         }
         if ($ready === false) {
            // ? A signal cut the wait short (EINTR): wait again
            if (str_contains($reason, 'Unable to select [4]')) {
               continue;
            }

            // ? Anything else never heals by waiting again (a pipe numbered
            //   past `FD_SETSIZE` when the parent holds that many descriptors)
            $this->discard();
            $reason = preg_replace('/\s+/', ' ', $reason) ?? '';
            $reason = $reason === '' ? '.' : ": {$reason}";

            throw new Failure(Kinds::Transport, "MCP stdio client: could not wait on the server process{$reason}");
         }

         // @ Write what stdin takes now
         if ($Writable !== [] && $this->input !== null) {
            $written = @fwrite($this->input, $this->queue);
            if ($written === false) {
               $this->discard();

               throw new Failure(Kinds::Transport, 'MCP stdio client: the server process closed its input.');
            }
            $this->queue = (string) substr($this->queue, $written);
            $end -= $written;
         }

         // @@ Read what stdout and stderr hold, apart
         foreach ($Readable as $Pipe) {
            $chunk = fread($Pipe, 65_536);
            $chunk = $chunk === false ? '' : $chunk;

            if ($Pipe === $this->error) {
               if ($chunk !== '') {
                  $this->drain($chunk);
               }
               else if (feof($Pipe)) {
                  fclose($Pipe);
                  $this->error = null;
               }

               continue;
            }

            // ? stdout ended: the child is gone
            if ($chunk === '' && feof($Pipe)) {
               $this->discard();

               throw new Failure(Kinds::Transport, 'MCP stdio client: the server process exited.');
            }
            $this->buffer .= $chunk;
            // ? A line past the bound: drop it, fail the request
            if (strpos($this->buffer, "\n") === false && strlen($this->buffer) > $this->line) {
               $this->buffer = '';
               $this->overflow = true;

               throw new Failure(Kinds::Protocol, "MCP stdio client: the server wrote a line longer than {$this->line} bytes.");
            }
         }
      }
   }

   /**
    * Stop the child: close its stdin, wait, `SIGTERM`, wait, `SIGKILL`. Safe
    * to call twice; the next message starts a new child.
    */
   public function close (): void
   {
      // ?
      if ($this->process === null) {
         return;
      }

      // @ Ask: end of input
      if ($this->input !== null) {
         @fclose($this->input);
         $this->input = null;
      }
      // @ Wait, then insist
      if ($this->wait(self::GRACE) === false && $this->process !== null) {
         @proc_terminate($this->process, 15);
         if ($this->wait(self::GRACE) === false && $this->process !== null) {
            @proc_terminate($this->process, 9);
            $this->wait(self::GRACE);
         }
      }

      // @
      $this->discard();
   }

   /**
    * Start the child.
    *
    * @throws Failure `Transport` when it cannot start.
    */
   private function launch (): void
   {
      // ! The environment: the allowlist (or all of it) under the caller's variables
      $parent = getenv();
      $environment = $this->environment + ($this->inherit ? $parent : array_intersect_key($parent, array_flip(self::ENVIRONMENT)));

      // ! The pipes — and every other descriptor the child would inherit (the
      //   parent's sockets and files are not close-on-exec) set to /dev/null
      //   in the child: `proc_open` closes nothing else
      $standard = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
      $descriptors = $standard;
      $inherited = [];
      foreach (self::enumerate() as $descriptor) {
         $descriptors[$descriptor] = ['null'];
         $inherited[] = "{$descriptor}";
      }

      // ! Room for the start: `proc_open` opens one more descriptor in the
      //   parent for each one mapped (and two per pipe) until the child runs —
      //   the soft open-files limit is raised by exactly that for the moment,
      //   within the hard limit, and restored right after (no margin: the
      //   pipes kept must stay under the restored limit, where `select()`
      //   can watch them)
      $mapped = count($descriptors) - 3;
      $soft = 0;
      $hard = 0;
      $raised = false;
      $capped = false;
      $limits = $mapped > 0 && function_exists('posix_setrlimit') ? posix_getrlimit() : false;
      if (is_array($limits) && is_int($limits['soft openfiles'] ?? null)) {
         $soft = $limits['soft openfiles'];
         $limit = $limits['hard openfiles'] ?? null;
         $hard = is_int($limit) ? $limit : POSIX_RLIMIT_INFINITY;
         $room = $soft + $mapped;
         $capped = is_int($limit) && $limit < $room;
         $room = $capped ? $limit : $room;
         $raised = $room > $soft && posix_setrlimit(POSIX_RLIMIT_NOFILE, $room, $hard);
      }

      // @
      $Pipes = [];
      error_clear_last();
      try {
         $process = @proc_open(
            $this->command,
            $descriptors,
            $Pipes,
            $this->directory,
            $environment
         );
      }
      finally {
         if ($raised) {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
         }
      }
      // ! PHP's reason (a missing program or directory, a descriptor limit…),
      //   in the English of the C locale or in the one set (`EMFILE`: 24) —
      //   at its end, as the system-wide `ENFILE` text extends it
      $reason = is_resource($process) ? '' : (error_get_last()['message'] ?? '');
      $translated = function_exists('posix_strerror') ? posix_strerror(24) : '';
      $exhausted = static fn (string $reason): bool => str_ends_with(rtrim($reason, '.'), 'Too many open files')
         || ($translated !== '' && str_ends_with(rtrim($reason, '.'), $translated));
      // ? Out of descriptors for the mapping (no raise made room): the
      //   inherited ones are closed in the child instead, by a shell that
      //   `exec`s the command — only the pipes are opened here. The program is
      //   found on the parent's `PATH`, as a direct start finds it; the
      //   shell's own options (`SHELLOPTS`, `BASHOPTS`) stay out
      $shell = $mapped > 0 && $exhausted($reason) ? self::probe() : [];
      if ($shell !== []) {
         $command = $this->command;
         $command[0] = self::locate($command[0]);
         $launcher = $environment;
         unset($launcher['SHELLOPTS'], $launcher['BASHOPTS']);

         $Pipes = [];
         error_clear_last();
         $process = @proc_open(
            [...$shell, '-c', self::LAUNCHER, 'sh', (string) $mapped, ...$inherited, ...$command],
            $standard,
            $Pipes,
            $this->directory,
            $launcher
         );
         $reason = is_resource($process) ? '' : (error_get_last()['message'] ?? '');
      }
      if (is_resource($process) === false) {
         $reason = $reason === '' ? '.' : ": {$reason}";
         // ? Out of descriptors even so: with the launcher, no room was left
         //   for the pipes; without it (no shell closes descriptors past 9),
         //   each one mapped takes one more in the parent for the start
         if ($shell !== [] && $exhausted($reason)) {
            $reason .= ' (no room is left for its pipes — raise the open-files limit).';
         }
         else if ($mapped > 0 && $exhausted($reason)) {
            // ! "hard" only when the hard limit capped the raise and the
            //   soft one had room for the pipes (3 × 2) before it
            $scope = $raised && $capped && $soft - $mapped - 3 >= 6 ? 'hard ' : '';
            $reason .= " (starting it maps {$mapped} inherited descriptors to /dev/null, each taking one more for the start — raise the {$scope}open-files limit).";
         }

         throw new Failure(Kinds::Transport, "MCP stdio client: the server process could not start{$reason}");
      }

      // !
      foreach ($Pipes as $Pipe) {
         stream_set_blocking($Pipe, false);
      }
      $this->process = $process;
      $this->input = $Pipes[0];
      $this->output = $Pipes[1];
      $this->error = $Pipes[2];
      $this->pid = (int) proc_get_status($process)['pid'];
      $this->buffer = '';
      $this->queue = '';
      $this->overflow = false;
   }

   /**
    * The parent's descriptors above 2 a child would inherit: on Linux the
    * open ones without close-on-exec (`/proc/self/fdinfo`), elsewhere every
    * open one (`/dev/fd`); none when neither can be read.
    *
    * @return array<int,int>
    */
   private static function enumerate (): array
   {
      // !
      $linux = is_dir('/proc/self/fdinfo');
      $Entries = @scandir($linux ? '/proc/self/fd' : '/dev/fd');
      // ?
      if ($Entries === false) {
         return [];
      }

      // @@
      $descriptors = [];
      foreach ($Entries as $entry) {
         if (ctype_digit($entry) === false || (int) $entry < 3) {
            continue;
         }
         // ? On Linux, only one still open and without close-on-exec (`O_CLOEXEC`)
         if ($linux) {
            $info = @file_get_contents("/proc/self/fdinfo/{$entry}");
            if (
               $info === false
               || preg_match('/^flags:\s*([0-7]+)$/m', $info, $match) !== 1
               || (octdec($match[1]) & 0o2000000) !== 0
            ) {
               continue;
            }
         }
         $descriptors[] = (int) $entry;
      }

      // :
      return $descriptors;
   }

   /**
    * The shell that can run the launcher: `/bin/sh`, else `/bin/bash` (in
    * POSIX mode, so `BASH_ENV` is not read) — the first that closes a
    * descriptor past 9 (dash takes `10` for a command); `[]` when none can.
    * A shell found is kept for the process; none, once every shell ran.
    *
    * @return list<string>
    */
   private static function probe (): array
   {
      // ? Probed once per process
      if (self::$shell !== null) {
         return self::$shell;
      }

      // ! Settled only by shells that ran: one that could not be spawned
      //   (missing, or a passing limit) is tried again on the next start
      $settled = true;

      // @@ Nothing opened here or there: stderr closed, no command to find,
      //    fd 10 closed twice (the second time, one that is not open)
      foreach ([['/bin/sh'], ['/bin/bash', '--posix']] as $shell) {
         $Pipes = [];
         $process = @proc_open([...$shell, '-c', 'exec 2>&-; exec 10<&-; exec 10<&-', 'sh'], [], $Pipes, null, ['PATH' => '/nonexistent']);
         if (is_resource($process) === false) {
            $settled = false;

            continue;
         }
         if (proc_close($process) === 0) {
            self::$shell = $shell;

            return $shell;
         }
      }
      if ($settled) {
         self::$shell = [];
      }

      // :
      return [];
   }

   /**
    * The file a program name runs, found on the parent's `PATH` as
    * `posix_spawnp()` finds it; the name itself when it holds a `/` or no
    * executable file matches.
    */
   private static function locate (string $program): string
   {
      // ? A path already
      if ($program === '' || str_contains($program, '/')) {
         return $program;
      }

      // @@
      $path = getenv('PATH');
      foreach (explode(':', is_string($path) ? $path : '/bin:/usr/bin') as $directory) {
         $file = $directory === '' ? $program : "{$directory}/{$program}";
         if (@is_file($file) && @is_executable($file)) {
            return $directory === '' ? "./{$program}" : $file;
         }
      }

      // :
      return $program;
   }

   /**
    * Whether the child still runs.
    */
   private function check (): bool
   {
      // :
      return $this->process !== null && proc_get_status($this->process)['running'];
   }

   /**
    * Wait up to `$seconds` for the child to exit, draining its output meanwhile.
    *
    * @phpstan-impure
    */
   private function wait (int $seconds): bool
   {
      // !
      $deadline = hrtime(true) + $seconds * 1_000_000_000;

      // @@
      while ($this->check()) {
         if (hrtime(true) >= $deadline) {
            return false;
         }
         foreach ([$this->output, $this->error] as $Pipe) {
            if ($Pipe !== null) {
               $chunk = @fread($Pipe, 65_536);
               if ($Pipe === $this->error && is_string($chunk) && $chunk !== '') {
                  $this->drain($chunk);
               }
            }
         }
         usleep(5_000);
      }

      // :
      return true;
   }

   /**
    * Let go of the child and its pipes; a legacy session ends with it.
    */
   private function discard (): void
   {
      // @ What the child left in stderr (its last words, a fatal trace)
      //   still reaches the Sink — bounded: a grandchild may hold the pipe
      //   and keep writing
      $Error = $this->error;
      if ($Error !== null && $this->process !== null) {
         for ($read = 0; $read < 1_048_576; $read += strlen($chunk)) {
            $chunk = @fread($Error, 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $this->drain($chunk);
            // ? The Sink let go of the child itself (a `close()` from it)
            if ($this->error !== $Error) {
               return;
            }
         }
      }
      foreach ([$this->input, $this->output, $this->error] as $Pipe) {
         if ($Pipe !== null) {
            @fclose($Pipe);
         }
      }
      if ($this->process !== null) {
         if ($this->check()) {
            @proc_terminate($this->process, 9);
         }
         @proc_close($this->process);
      }

      $this->process = null;
      $this->input = null;
      $this->output = null;
      $this->error = null;
      $this->pid = 0;
      $this->buffer = '';
      $this->queue = '';
      $this->overflow = false;
      $this->generation++;
   }

   /**
    * The next whole line read from stdout (its line break removed), the rest
    * of an overlong line skipped; null when none is whole yet.
    */
   private function next (): null|string
   {
      // @@
      while (true) {
         $position = strpos($this->buffer, "\n");
         if ($position === false) {
            if ($this->overflow) {
               $this->buffer = '';
            }

            return null;
         }

         $line = substr($this->buffer, 0, $position);
         $this->buffer = (string) substr($this->buffer, $position + 1);
         if ($this->overflow) {
            $this->overflow = false;

            continue;
         }

         // :
         return substr($line, -1) === "\r" ? substr($line, 0, -1) : $line;
      }
   }

   /**
    * Read one line: the awaited answer (returned), or something answered,
    * skipped or dropped (null).
    */
   private function handle (string $line, Exchange $Exchange, bool $stateless): null|Reply
   {
      // ?
      if ($line === '') {
         return null;
      }
      // !
      try {
         $message = self::decode($line);
      }
      catch (JsonException) {
         $this->report(new Failure(Kinds::Protocol, 'MCP stdio client: the server wrote a line that is not JSON: skipped.'));

         return null;
      }
      // ?
      if (is_array($message) === false) {
         return null;
      }

      // ? A server request
      if (isset($message['method']) && array_key_exists('id', $message)) {
         if ($stateless) {
            $this->report(new Failure(Kinds::Protocol, 'MCP stdio client: the server sent a request in the stateless era: skipped.'));

            return null;
         }

         $id = $message['id'];
         if (is_int($id) || is_string($id)) {
            $answer = $message['method'] === 'ping'
               ? ['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass]
               : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']];
            $this->queue .= json_encode($answer, JSON_UNESCAPED_SLASHES) . "\n";
         }

         return null;
      }
      // ? A notification
      if (isset($message['method'])) {
         return null;
      }

      // ?: The awaited answer
      if (
         $Exchange->id !== null
         && ($message['id'] ?? null) === $Exchange->id
         && (array_key_exists('result', $message) || array_key_exists('error', $message))
      ) {
         return new Reply(message: $line);
      }

      // : An answer to another request (late): dropped
      return null;
   }

   /**
    * Hand stderr to the Sink, when there is one.
    */
   private function drain (string $chunk): void
   {
      // ?
      if ($this->Sink === null) {
         return;
      }

      // @
      try {
         ($this->Sink)($chunk);
      }
      catch (Throwable) {
         // ! Dropped: the conversation goes on
      }
   }

   /**
    * Hand a failure to the Reporter, when there is one.
    */
   private function report (Failure $Failure): void
   {
      // ?
      if ($this->Reporter === null) {
         return;
      }

      // @
      try {
         ($this->Reporter)($Failure);
      }
      catch (Throwable) {
         // ! Dropped
      }
   }
}
