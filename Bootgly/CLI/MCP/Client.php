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
use const LC_MESSAGES;
use const PHP_INT_MAX;
use const PHP_OS_FAMILY;
use const POSIX_RLIMIT_INFINITY;
use const POSIX_RLIMIT_NOFILE;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function count;
use function ctype_digit;
use function defined;
use function error_clear_last;
use function error_get_last;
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
use function is_int;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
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
use function setlocale;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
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
use Bootgly\API\RPC\JSON;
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
 *   `/proc/self/fd` on Linux, `/dev/fd` elsewhere). The start takes one more
 *   descriptor for each one mapped: the soft open-files limit is raised by
 *   exactly that much for it (within the hard limit) and restored in the
 *   parent — the child keeps the raised one. Where that cannot make room (the
 *   soft limit equals the hard one, the hard one caps the raise, or ext-posix
 *   is missing — the reason is read in the `C` locale) or the descriptors
 *   cannot be listed (an `open_basedir` without `/proc` and `/dev`), they are
 *   closed in the child instead: a shell (`/bin/sh`, else `/bin/bash --posix`)
 *   closes every one above 2 it finds open and `exec`s the command, which
 *   keeps the process id; a program named without a `/` is found on the
 *   parent's `PATH`, relative entries read from `directory`, as
 *   `posix_spawnp()` finds it. The shell's options and functions
 *   (`SHELLOPTS`, `BASHOPTS`, `BASH_FUNC_*`) and its own names (`BOOTGLY_L_*`)
 *   are kept from it, it adds `PWD`
 *   and `SHLVL`, and a program it cannot run fails the message as an exit of
 *   the server. A shell that cannot list them either (no `/proc/self/fd`,
 *   no `/dev/fd`) runs nothing: the message fails as that exit, its reason
 *   in `Sink`. A host with no shell that can close descriptors above 9
 *   (`dash` alone) fails such a start at once, saying why.
 * - One `stream_select` loop under the deadline writes stdin without blocking
 *   and reads stdout and stderr apart: stderr goes to `Sink` (else it is
 *   read and dropped), so it never fills its pipe and stalls the child —
 *   what a child that exited left in it too. A
 *   signal that cuts the wait short is waited through; any other failure to
 *   wait (pipes numbered past `FD_SETSIZE`) fails the call (`Transport`).
 * - Lines that are not the awaited answer: notifications are skipped; in the
 *   session era a server `ping` is answered `{}` and any other server request
 *   Method not found (queued answers waiting to be written are bounded by
 *   `max($line, 512)` bytes — past it the child is discarded and the call
 *   fails `Protocol`); in the stateless era a server request is a violation,
 *   skipped and reported. Answers to earlier requests (late, after a timeout)
 *   are dropped.
 * - A refusal that names no request (`id: null` with Parse error or Invalid
 *   Request: a line the server could not read, one past its bound) is the
 *   awaited request's, once any of it was written (what stdout held before
 *   that is read first, bounded to one pipe buffer / in-progress line) —
 *   unless a request given up on (past its deadline) may still be refused:
 *   until it is answered, or a later request is, such a refusal is dropped
 *   (the awaited request waits for its own answer). When such a refusal
 *   arrives while only part of the request was written, the child is
 *   discarded so the unwritten tail never completes and runs the refused
 *   request.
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
   /** The most bytes every POSIX pipe takes in one write whole or not at all (`_POSIX_PIPE_BUF`). */
   private const int ATOMIC = 512;
   /**
    * The longest single wait handed to the system, in seconds (about three
    * years): the largest timeout every supported kernel accepts.
    */
   private const int HORIZON = 100_000_000;
   /**
    * The launcher of a start the parent cannot map: the shell closes every
    * descriptor above 2 it finds open (`/proc/self/fd`, else `/dev/fd`; where
    * neither lists one above 2 — even the listing's own — it exits 126 saying
    * so, before running anything; its own names are `BOOTGLY_L_*`), finds a
    * program named without a `/` on the parent's `PATH` (`$1`, walked as
    * `posix_spawnp()` walks it, from the child's directory) and `exec`s the
    * command, keeping the process id.
    */
   private const string LAUNCHER = 'BOOTGLY_L_p=$1; shift; BOOTGLY_L_s=; for BOOTGLY_L_d in /proc/self/fd /dev/fd; do for BOOTGLY_L_f in "$BOOTGLY_L_d"/*; do BOOTGLY_L_n=${BOOTGLY_L_f##*/}; case $BOOTGLY_L_n in \'\'|*[!0-9]*|0|1|2) ;; *) BOOTGLY_L_s=1; eval "exec $BOOTGLY_L_n>&-";; esac; done; case $BOOTGLY_L_s in 1) break;; esac; done; case $BOOTGLY_L_s in \'\') printf \'the open descriptors cannot be listed here (/proc/self/fd, /dev/fd)\\n\' >&2; exit 126;; esac; case $1 in */*) ;; *) set -f; BOOTGLY_L_o=$IFS; BOOTGLY_L_q=$BOOTGLY_L_p:; IFS=:; for BOOTGLY_L_d in $BOOTGLY_L_q; do IFS=$BOOTGLY_L_o; case $BOOTGLY_L_d in \'\') BOOTGLY_L_d=.;; esac; if test -f "$BOOTGLY_L_d/$1" && test -x "$BOOTGLY_L_d/$1"; then set +f; BOOTGLY_L_c=$BOOTGLY_L_d/$1; shift; exec -- "$BOOTGLY_L_c" "$@"; fi; done; IFS=$BOOTGLY_L_o; set +f; printf \'%s: not found\\n\' "$1" >&2; exit 127;; esac; exec -- "$@"';
   /** The most requests given up on whose answer is still awaited, as `$stragglers` keeps them. */
   private const int STRAGGLERS = 256;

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
   /**
    * Seconds one request waits for its answer; a span past the range of the
    * monotonic clock (`INF`, `PHP_INT_MAX`) waits without a deadline.
    */
   public private(set) int|float $timeout;
   /** The longest line read from the child, in bytes (its `\n` or `\r\n` excluded). */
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
   /** Total bytes written to the current child's stdin. */
   private int $written = 0;
   /** Upper bound on bytes of queued answers to server requests currently in `$queue`. */
   private int $answers = 0;
   /**
    * Active `send()` call depth per child generation (for re-entrant `Sink`/`Reporter` calls).
    *
    * @var array<int,int>
    */
   private array $active = [];
   /**
    * Final bytes written to a child discarded while an active `send()` call was on the stack,
    * keyed by generation and cleaned up as those calls unwind.
    *
    * @var array<int,int>
    */
   private array $discarded = [];
   /** Whether the rest of an overlong line is being dropped. */
   private bool $overflow = false;
   /**
    * The ids of the requests given up on (past their deadline, or failed on
    * a line past the bound once written) not settled yet: neither answered
    * nor followed by the answer to a later request. While one is left, a
    * refusal that names no id may be its own, so none is taken as the
    * awaited request's. At most `STRAGGLERS`, the oldest let go first.
    *
    * @var array<int,true>
    */
   private array $stragglers = [];


   /**
    * @param array<mixed> $command The argv list (no shell): strings only, the first (the program) not empty.
    * @param null|string $directory The working directory (null: the parent's).
    * @param array<mixed> $environment Variables for the child, over the allowlist: names to values, strings only.
    * @param bool $inherit Pass the parent's whole environment instead of the allowlist.
    * @param int|float $timeout Seconds one request waits for its answer (`INF`: no deadline).
    * @param int $line The longest line read, in bytes (the Bootgly server's bound by default).
    * @param null|Closure $Sink `fn (string $chunk): void` — the child's stderr (else dropped).
    * @param null|Closure $Reporter `fn (Failure $Failure): void` — what the transport skips.
    *
    * @throws InvalidArgumentException An empty command or program, an argument, directory or
    *         environment name or value holding a NUL byte, an environment name or value that is
    *         not a string, a timeout that is not a positive number or a non-positive line bound.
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
      // ? What `proc_open()` throws on — from a frame that holds the
      //   environment — or cuts short at a NUL byte: refused here, no value named
      $argv = [];
      foreach ($command as $argument) {
         if (is_string($argument) === false) {
            throw new InvalidArgumentException('MCP stdio client: every argument must be a string.');
         }
         if (str_contains($argument, "\0")) {
            throw new InvalidArgumentException('MCP stdio client: an argument holds a NUL byte.');
         }
         $argv[] = $argument;
      }
      if ($argv[0] === '') {
         throw new InvalidArgumentException('MCP stdio client: the program (the first argument) must not be empty.');
      }
      if ($directory !== null && str_contains($directory, "\0")) {
         throw new InvalidArgumentException('MCP stdio client: the directory holds a NUL byte.');
      }
      $variables = [];
      foreach ($environment as $name => $value) {
         if (is_string($name) === false || is_string($value) === false) {
            throw new InvalidArgumentException('MCP stdio client: every environment name and value must be a string.');
         }
         if (str_contains($name, "\0") || str_contains($value, "\0")) {
            throw new InvalidArgumentException('MCP stdio client: an environment name or value holds a NUL byte.');
         }
         $variables[$name] = $value;
      }
      // ? Positive (`NAN` is not); a span past the clock's range waits without a deadline
      if (($timeout > 0) === false || $line < 1) {
         throw new InvalidArgumentException('MCP stdio client: the timeout and the line bound must be positive.');
      }

      // * Config
      $this->command = $argv;
      $this->directory = $directory;
      $this->inherit = $inherit;
      $this->timeout = $timeout;
      $this->line = $line;

      // * Data
      $this->environment = $variables;
      $this->Sink = $Sink;
      $this->Reporter = $Reporter;

      // * Metadata
      // ! The era cache key: the command, the directory and the environment
      //   (a variable may switch the server's era), keyed per process so the
      //   digest of a credential cannot be checked against guesses
      self::$key = self::$key === '' ? random_bytes(32) : self::$key;
      $this->peer = 'stdio:' . hash_hmac('sha256', serialize([$argv, $directory, $variables, $inherit]), self::$key);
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
    * answer with its id arrives — or a refusal that names none and can only
    * be its own.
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
      // ! The deadline, before the start: never past the clock's last tick
      //   (a timeout beyond the int range of nanoseconds has none)
      $now = (int) hrtime(true);
      $span = $this->timeout * 1_000_000_000;
      $deadline = $span < PHP_INT_MAX - $now ? $now + (int) $span : PHP_INT_MAX;
      if ($Exchange->deadline !== null) {
         $deadline = min($deadline, $Exchange->deadline);
      }
      // !
      if ($this->process === null) {
         $this->launch();
      }
      $Process = $this->process;
      $generation = $this->generation;
      $stateless = in_array($Exchange->revision, MCP::STATELESS, true);
      $length = strlen($Exchange->message) + 1;
      $this->queue .= "{$Exchange->message}\n";
      // ! Byte offset in this child's stdin stream at which this message ends:
      //   derived from `$this->written` on each turn so a re-entrant `send()` from
      //   `Sink`/`Reporter` advances outer calls too
      $target = $this->written + strlen($this->queue);
      $end = $target - $this->written;
      // ! The bytes that make it whole, kept for one write the pipe takes at once or not at all: cut
      //   before them it never runs (cut at its line break it would: a server reads to the end of stdin)
      $tail = min($end, self::ATOMIC);
      // ! What stdout gave during this call
      $seen = 0;
      $this->active[$generation] = ($this->active[$generation] ?? 0) + 1;

      try {
         // @@
         while (true) {
            $written = $this->generation === $generation ? $this->written : ($this->discarded[$generation] ?? 0);
            $end = $target - $written;

            // @@ The whole lines read so far
            if ($this->process === $Process) {
               try {
                  while (($line = $this->next()) !== null) {
                     $end = $target - $this->written;
                     $Reply = $this->handle($line, $Exchange, $stateless, $end < $length);
                     if ($Reply !== null) {
                        // ? A refusal (or answer) arrived before all of this request was written:
                        //   cut an unwritten request from the queue, or discard the child for a
                        //   partly written one so the next message never completes and runs it
                        if ($this->process === $Process) {
                           $end = $target - $this->written;
                           if ($end >= $length) {
                              $this->queue = substr($this->queue, 0, $end - $length) . substr($this->queue, $end);
                              $this->answers = min($this->answers, strlen($this->queue));
                           }
                           else if ($end > 0) {
                              $this->discard();
                           }
                        }

                        return $Reply;
                     }
                     if ($this->process !== $Process) {
                        break;
                     }
                  }
               }
               catch (Failure $Failure) {
                  if ($this->process === $Process) {
                     $end = $target - $this->written;
                     // ? A line refused before this message was written: the server never gets it
                     if ($end >= $length) {
                        $this->queue = substr($this->queue, 0, $end - $length) . substr($this->queue, $end);
                        $this->answers = min($this->answers, strlen($this->queue));
                     }
                     // ? Partly written: only a new process keeps it from running
                     else if ($end > 0) {
                        $this->discard();
                     }
                     // ? Written whole: its answer — or a refusal naming none — may still come
                     else if ($Exchange->id !== null) {
                        $this->abandon($Exchange->id);
                     }
                  }

                  throw $Failure;
               }
            }
            $written = $this->generation === $generation ? $this->written : ($this->discarded[$generation] ?? 0);
            $end = $target - $written;
            // ?: A notification is done once written
            if ($Exchange->id === null && $end <= 0) {
               return new Reply;
            }
            // ? A Sink or Reporter closed or replaced the child during this call
            if ($this->process !== $Process) {
               throw new Failure(Kinds::Transport, 'MCP stdio client: the server process was closed.');
            }

            // ? Past the deadline: the request (written, or still queued) may still be answered — or refused naming no id
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
               if ($Exchange->id !== null) {
                  $this->abandon($Exchange->id);
               }

               throw new Failure(Kinds::Timeout, 'MCP stdio client: no answer before the deadline.');
            }
            // ! One wait lasts at most `HORIZON` seconds (a deadline further away is waited for again)
            $seconds = intdiv($remaining, 1_000_000_000);
            $microseconds = intdiv($remaining % 1_000_000_000, 1000);
            if ($seconds >= self::HORIZON) {
               $seconds = self::HORIZON;
               $microseconds = 0;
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
               $ready = stream_select($Readable, $Writable, $Except, $seconds, $microseconds);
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

            // ? What stdout holds already is read first, before the message begins and before its last bytes:
            //   a refusal there is not its own, and a line past the bound fails it before the server can run
            //   it. Bounded to what one pipe buffer holds (64 KiB) or while a single line past that is still
            //   arriving, so a server that never stops writing does not hold outbound requests back
            if (
               ($end >= $length || $end === $tail)
               && ($seen <= 65_536 || strlen($this->buffer) > 65_536)
               && in_array($this->output, $Readable, true)
            ) {
               $Writable = [];
            }

            // @ Write what stdin takes now
            if ($Writable !== [] && $this->input !== null && $Writable[0] === $this->input) {
               $written = @fwrite($this->input, $this->queue, match (true) {
                  $end - $tail > 0 => $end - $tail,
                  $end > 0 => $end,
                  default => strlen($this->queue)
               });
               if ($written === false) {
                  $exited = $this->confirm($deadline, $Exchange->id !== null);
                  if ($Exchange->id !== null && $this->buffer !== '') {
                     try {
                        while (($line = $this->next()) !== null) {
                           $Reply = $this->handle($line, $Exchange, $stateless, $end < $length);
                           if ($Reply !== null) {
                              if ($this->process === $Process) {
                                 $this->discard();
                              }

                              return $Reply;
                           }
                           if ($this->process !== $Process) {
                              throw new Failure(Kinds::Transport, 'MCP stdio client: the server process was closed.');
                           }
                        }
                     }
                     catch (Failure $Failure) {
                        if ($this->process === $Process) {
                           $this->discard();
                        }

                        throw $Failure;
                     }
                  }
                  if ($this->process === $Process) {
                     $this->discard();
                  }

                  throw new Failure(
                     Kinds::Transport,
                     $exited
                        ? 'MCP stdio client: the server process exited.'
                        : 'MCP stdio client: the server process closed its input.'
                  );
               }
               $this->queue = (string) substr($this->queue, $written);
               $this->written += $written;
               $this->answers = min($this->answers, strlen($this->queue));
               $end = $target - $this->written;
            }

            // @@ Read what stdout and stderr hold, apart
            foreach ($Readable as $Pipe) {
               if ($Pipe !== $this->output && $Pipe !== $this->error) {
                  continue;
               }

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
                  if ($this->process === $Process) {
                     $this->discard();
                  }

                  throw new Failure(Kinds::Transport, 'MCP stdio client: the server process exited.');
               }
               $this->buffer .= $chunk;
               $seen += strlen($chunk);
            }
         }
      }
      finally {
         if (--$this->active[$generation] <= 0) {
            unset($this->active[$generation], $this->discarded[$generation]);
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
      $inherited = self::enumerate();
      foreach ($inherited ?? [] as $descriptor) {
         $descriptors[$descriptor] = ['null'];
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

      // ! PHP's reasons in the C locale's English, whatever locale is set
      $messages = defined('LC_MESSAGES') ? setlocale(LC_MESSAGES, '0') : false;
      if (is_string($messages)) {
         setlocale(LC_MESSAGES, 'C');
      }
      // ! Out of descriptors (`EMFILE`), as each libc words it: glibc, musl and this one
      $Exhaustions = ['Too many open files', 'No file descriptors available'];
      if (function_exists('posix_strerror')) {
         $Exhaustions[] = posix_strerror(24);
      }
      $exhaust = static function (string $reason) use ($Exhaustions): bool {
         $reason = rtrim($reason, '.');
         foreach ($Exhaustions as $exhaustion) {
            if ($exhaustion !== '' && str_ends_with($reason, $exhaustion)) {
               return true;
            }
         }

         return false;
      };

      // @
      $Pipes = [];
      $process = false;
      $reason = '';
      $shell = [];
      try {
         // @ Mapped: the descriptors listed set to /dev/null in the child
         if ($inherited !== null) {
            error_clear_last();
            try {
               $process = @proc_open(
                  $this->command,
                  $descriptors,
                  $Pipes,
                  $this->directory,
                  $environment
               );
               // ! PHP's reason (a missing program or directory, a descriptor limit…)
               $reason = is_resource($process) ? '' : (error_get_last()['message'] ?? '');
            }
            catch (Throwable $Throwable) {
               // ? Not raised by the call (a signal handler's): the caller's
               if (self::attribute($Throwable) === false) {
                  throw $Throwable;
               }
               // ! Its reason alone: what the call raised holds the environment in its frame
               $reason = $Throwable->getMessage();
            }
            finally {
               if ($raised) {
                  posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
               }
            }
         }

         // ? Out of descriptors for the mapping (no raise made room), or the
         //   descriptors cannot be listed here: they are closed in the child
         //   instead, by a shell that lists them itself and `exec`s the
         //   command — only the pipes are opened here. The shell's own options
         //   and functions (`SHELLOPTS`, `BASHOPTS`, `BASH_FUNC_*`) and the
         //   launcher's own names (`BOOTGLY_L_*`) stay out
         $exhausted = $mapped > 0 && $exhaust($reason);
         $shell = $inherited === null || $exhausted ? self::probe() : [];
         if ($shell !== []) {
            $path = getenv('PATH');
            $launcher = [];
            foreach ($environment as $name => $value) {
               if (in_array($name, ['SHELLOPTS', 'BASHOPTS'], true) === false && str_starts_with($name, 'BASH_FUNC_') === false && str_starts_with($name, 'BOOTGLY_L_') === false) {
                  $launcher[$name] = $value;
               }
            }

            $Pipes = [];
            error_clear_last();
            try {
               $process = @proc_open(
                  [...$shell, '-c', self::LAUNCHER, 'sh', is_string($path) ? $path : '/bin:/usr/bin', ...$this->command],
                  $standard,
                  $Pipes,
                  $this->directory,
                  $launcher
               );
               $reason = is_resource($process) ? '' : (error_get_last()['message'] ?? '');
            }
            catch (Throwable $Throwable) {
               // ? Not raised by the call (a signal handler's): the caller's
               if (self::attribute($Throwable) === false) {
                  throw $Throwable;
               }
               // ! Its reason alone: what the call raised holds the environment in its frame
               $reason = $Throwable->getMessage();
            }
         }
      }
      finally {
         if (is_string($messages)) {
            setlocale(LC_MESSAGES, $messages);
         }
      }
      if (is_resource($process) === false) {
         $full = $exhaust($reason);
         $reason = $reason === '' ? '.' : ": {$reason}";
         // ? Out of descriptors even so: with the launcher, no room was left
         //   for the pipes; without it (no shell closes descriptors past 9),
         //   each one mapped takes one more in the parent for the start
         if ($inherited === null && $shell === []) {
            $reason = ': the descriptors it would inherit cannot be listed here (`/proc/self/fd`, `/dev/fd` — `open_basedir`?) and no shell can close them in the child.';
         }
         else if ($shell !== [] && $full) {
            $reason .= ' (no room is left for its pipes — raise the open-files limit).';
         }
         else if ($mapped > 0 && $full) {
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
      $this->written = 0;
      $this->answers = 0;
      $this->overflow = false;
   }

   /**
    * The parent's descriptors above 2 a child would inherit: on Linux the
    * open ones without close-on-exec (`/proc/self/fdinfo`), elsewhere every
    * open one (`/dev/fd`); null when neither can be read (no such listing,
    * or one `open_basedir` hides).
    *
    * @return null|array<int,int>
    */
   private static function enumerate (): null|array
   {
      // !
      $linux = @is_dir('/proc/self/fdinfo');
      $Entries = @scandir($linux ? '/proc/self/fd' : '/dev/fd');
      // ?
      if ($Entries === false) {
         return null;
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
      //    fd 10 closed twice (the second time, one that is not open, through
      //    `exec --` as the launcher calls it — dash rejects both)
      foreach ([['/bin/sh'], ['/bin/bash', '--posix']] as $shell) {
         $Pipes = [];
         $process = @proc_open([...$shell, '-c', 'exec 2>&-; exec 10<&-; exec -- 10<&-', 'sh'], [], $Pipes, null, ['PATH' => '/nonexistent']);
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
    * Whether `$Throwable` came out of one of this class's `proc_open()`
    * calls — raised by it (a `ValueError`), by what it called or by an error
    * handler for its warning — and not by a signal handler that ran after
    * it: that call's frame, holding the environment, is in its trace.
    */
   private static function attribute (Throwable $Throwable): bool
   {
      // @@
      foreach ($Throwable->getTrace() as $frame) {
         // ?:
         if (
            $frame['function'] === 'proc_open'
            && isset($frame['class']) === false
            && ($frame['file'] ?? '') === __FILE__
         ) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Confirm, after stdin failed with EPIPE, whether the child actually exited
    * (or closed stdout while exiting) rather than closing only stdin while alive.
    * When `$collect` is true, appends up to 1 MiB of unread stdout bytes into
    * `$this->buffer` so an already-sent Reply or `id: null` refusal is preserved.
    */
   private function confirm (int $deadline, bool $collect = false): bool
   {
      $Output = $this->output;
      $read = 0;

      // ?: Already exited / reapable — drain any unread reply bytes left in stdout first
      if ($this->check() === false) {
         if ($collect && $Output !== null) {
            while ($read < 1_048_576) {
               $chunk = @fread($Output, 65_536);
               if ($chunk === false || $chunk === '') {
                  break;
               }
               $this->buffer .= $chunk;
               $read += strlen($chunk);
            }
         }

         return true;
      }
      if ($Output === null) {
         return false;
      }

      // @ A dying child closes fd 0 (stdin) before fd 1 (stdout) and exit
      //   reapability: watch stdout briefly (wakes at once on EOF) without
      //   exceeding the call deadline.
      $now = (int) hrtime(true);
      $limit = min($deadline, $now <= PHP_INT_MAX - 50_000_000 ? $now + 50_000_000 : PHP_INT_MAX);
      $errors = 0;
      $once = true;
      while ($once || (int) hrtime(true) < $limit) {
         $once = false;
         $remaining = $limit - (int) hrtime(true);
         $seconds = $remaining > 0 ? intdiv($remaining, 1_000_000_000) : 0;
         $microseconds = $remaining > 0 ? intdiv($remaining % 1_000_000_000, 1_000) : 0;
         $Check = [$Output];
         $Write = null;
         $Except = null;
         $ready = @stream_select($Check, $Write, $Except, $seconds, $microseconds);
         if ($ready === false) {
            if ($this->check() === false) {
               break;
            }
            if (++$errors >= 3) {
               break;
            }
            usleep(1_000);

            continue;
         }
         if ($ready > 0) {
            $chunk = @fread($Output, 65_536);
            if (($chunk === false || $chunk === '') && feof($Output)) {
               return true;
            }
            if (is_string($chunk) && $chunk !== '') {
               if ($collect) {
                  $this->buffer .= $chunk;
               }
               $read += strlen($chunk);
               if ($read >= 1_048_576) {
                  break;
               }
            }
            if ($this->check() === false) {
               break;
            }

            continue;
         }

         break;
      }

      $exited = $this->check() === false;
      if ($exited && $collect) {
         while ($read < 1_048_576) {
            $chunk = @fread($Output, 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $this->buffer .= $chunk;
            $read += strlen($chunk);
         }
      }

      // :
      return $exited;
   }
   /**
    * Whether the child process is still running.
    *
    * @phpstan-impure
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
      $Process = $this->process;
      if ($Process !== null) {
         if ($this->check()) {
            @proc_terminate($Process, 9);
         }
         @proc_close($Process);
      }

      if (isset($this->active[$this->generation])) {
         $this->discarded[$this->generation] = $this->written;
      }
      $this->process = null;
      $this->input = null;
      $this->output = null;
      $this->error = null;
      $this->pid = 0;
      $this->buffer = '';
      $this->queue = '';
      $this->written = 0;
      $this->answers = 0;
      $this->overflow = false;
      // ! A new process never saw the requests given up on
      $this->stragglers = [];
      $this->generation++;
   }

   /**
    * Keep the id of a request given up on, whose answer — or refusal naming
    * no id — may still come: the oldest is let go past `STRAGGLERS` (the
    * likeliest settled already).
    */
   private function abandon (int $id): void
   {
      // ?
      if (count($this->stragglers) >= self::STRAGGLERS) {
         unset($this->stragglers[array_key_first($this->stragglers)]);
      }

      // @
      $this->stragglers[$id] = true;
   }

   /**
    * The next whole line read from stdout (its line break removed), the rest
    * of an overlong line skipped; null when none is whole yet.
    *
    * @throws Failure `Protocol` when a line runs past the `line` bound, whole
    *         or still partial; that line is dropped.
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
            // ? A partial line past the bound (a last `\r` awaits its `\n`): drop it and the rest of it, fail the request
            else if (strlen($this->buffer) > $this->line + (str_ends_with($this->buffer, "\r") ? 1 : 0)) {
               $this->buffer = '';
               $this->overflow = true;

               throw new Failure(Kinds::Protocol, "MCP stdio client: the server wrote a line longer than {$this->line} bytes.");
            }

            return null;
         }

         $line = substr($this->buffer, 0, $position);
         $this->buffer = (string) substr($this->buffer, $position + 1);
         if ($this->overflow) {
            $this->overflow = false;

            continue;
         }
         // ! The line without a `\r` before its `\n`, measured as the server measures it
         if (substr($line, -1) === "\r") {
            $line = substr($line, 0, -1);
         }
         // ? A whole line past the bound (it arrived in one read): drop it, fail the request
         if (strlen($line) > $this->line) {
            throw new Failure(Kinds::Protocol, "MCP stdio client: the server wrote a line longer than {$this->line} bytes.");
         }

         // :
         return $line;
      }
   }

   /**
    * Read one line: the awaited answer — or a refusal naming no id that can
    * only be its own — (returned), or something answered, skipped or
    * dropped (null).
    *
    * @param bool $begun Whether any of the awaited request was written.
    */
   private function handle (string $line, Exchange $Exchange, bool $stateless, bool $begun): null|Reply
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
            $reply = json_encode($answer, JSON_UNESCAPED_SLASHES) . "\n";
            $limit = max($this->line, self::ATOMIC);
            if ($this->answers + strlen($reply) > $limit) {
               $this->discard();

               throw new Failure(Kinds::Protocol, "MCP stdio client: queued answers to server requests exceeded {$limit} bytes.");
            }
            $this->queue .= $reply;
            $this->answers += strlen($reply);
         }

         return null;
      }
      // ? A notification
      if (isset($message['method'])) {
         return null;
      }
      // ? Not an answer
      if (array_key_exists('result', $message) === false && array_key_exists('error', $message) === false) {
         return null;
      }
      // !
      $id = $message['id'] ?? null;

      // ?: The awaited answer — it settles every request given up on before it
      //    (a server refuses a line it cannot read before reading the next)
      if ($Exchange->id !== null && $id === $Exchange->id) {
         $this->stragglers = [];

         return new Reply(message: $line);
      }
      // ? An answer to another request (late, after a timeout): it is settled; dropped
      if (is_int($id)) {
         unset($this->stragglers[$id]);

         return null;
      }
      // ?: A refusal that names no request (JSON-RPC's Parse error or Invalid
      //    Request: a line the server could not read) is the awaited request's
      //    — once the server was given some of it, and while no request given
      //    up on may still be refused
      $error = $message['error'] ?? null;
      if (
         $Exchange->id !== null
         && $begun
         && $this->stragglers === []
         && array_key_exists('id', $message)
         && $id === null
         && ($message['jsonrpc'] ?? null) === '2.0'
         && is_array($error)
         && in_array($error['code'] ?? null, [JSON::PARSE_ERROR, JSON::INVALID_REQUEST], true)
         && is_string($error['message'] ?? null)
      ) {
         return new Reply(message: $line);
      }

      // : Anything else: dropped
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
