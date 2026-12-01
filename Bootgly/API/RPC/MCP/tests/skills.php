<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

/**
 * The Skills specs' fixture helpers: `write` lays files under a root
 * (`['skill/SKILL.md' => '…']`), `remove` deletes a tree without following a
 * link, `call` answers one stateless request on a server and decodes it.
 *
 * For the races: `swap` replaces a directory by a link to a target (the
 * directory kept beside it, as `<directory>.real`) and `restore` puts it back
 * — each in a child `php -n`, since an in-process `rename()` would clear this
 * process's realpath cache, which the races rely on; `hook` runs an operation
 * with a `file://` wrapper that does every call on the real filesystem and
 * calls `$Hook(string $event, string $path)` around them: `lstat` before an
 * `lstat`, `lstatted` after it, `fopen` before an `fopen` — `$path` absolute,
 * a relative one (`.`, `./entry`) resolved against the working directory;
 * `run` runs any other code in such a child (`$argv[1]`… its arguments) and
 * returns its output.
 */

use Bootgly\API\RPC\MCP;


return (static function (): array {
   // ! The file:// wrapper of `hook`
   $Filesystem = new class {
      public mixed $context = null;
      public static null|Closure $Hook = null;
      private mixed $handle = null;

      private static function delegate (Closure $Operation): mixed
      {
         stream_wrapper_restore('file');
         try {
            return $Operation();
         }
         finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', static::class);
         }
      }
      private static function locate (string $path): string
      {
         if ($path === '.') {
            return (string) getcwd();
         }
         if (str_starts_with($path, './')) {
            $cwd = (string) getcwd();
            $entry = substr($path, 2);

            return "{$cwd}/{$entry}";
         }

         return $path;
      }
      public function url_stat (string $path, int $flags): array|false
      {
         $Hook = self::$Hook;
         $link = ($flags & STREAM_URL_STAT_LINK) !== 0;
         $absolute = self::locate($path);
         if ($Hook !== null && $link) {
            $Hook('lstat', $absolute);
         }
         $Stat = self::delegate(static fn (): array|false => $link ? @lstat($path) : @stat($path));
         if ($Hook !== null && $link) {
            $Hook('lstatted', $absolute);
         }

         return $Stat;
      }
      public function dir_opendir (string $path, int $options): bool
      {
         $this->handle = self::delegate(static fn (): mixed => @opendir($path));

         return $this->handle !== false;
      }
      public function dir_readdir (): string|false
      {
         return readdir($this->handle);
      }
      public function dir_rewinddir (): bool
      {
         rewinddir($this->handle);

         return true;
      }
      public function dir_closedir (): bool
      {
         closedir($this->handle);

         return true;
      }
      public function stream_open (string $path, string $mode, int $options, null|string &$opened): bool
      {
         $Hook = self::$Hook;
         if ($Hook !== null) {
            $Hook('fopen', self::locate($path));
         }
         $this->handle = self::delegate(static fn (): mixed => @fopen($path, $mode));

         return $this->handle !== false;
      }
      public function stream_read (int $count): string|false
      {
         return fread($this->handle, $count);
      }
      public function stream_eof (): bool
      {
         return feof($this->handle);
      }
      public function stream_stat (): array|false
      {
         return fstat($this->handle);
      }
      public function stream_seek (int $offset, int $whence): bool
      {
         return fseek($this->handle, $offset, $whence) === 0;
      }
      public function stream_tell (): int|false
      {
         return ftell($this->handle);
      }
      public function stream_set_option (int $option, int $first, null|int $second): bool
      {
         return false;
      }
      public function stream_close (): void
      {
         fclose($this->handle);
      }
   };
   // ! A child `php -n -r`: its output
   $Shell = static function (string $code, string ...$arguments): string {
      $Process = proc_open(
         [PHP_BINARY, '-n', '-r', $code, '--', ...$arguments],
         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
         $pipes
      );
      if ($Process === false) {
         return 'unspawned';
      }
      fclose($pipes[0]);
      $output = (string) stream_get_contents($pipes[1]);
      fclose($pipes[1]);
      proc_close($Process);

      return $output;
   };

   // :
   return [
      'write' => static function (string $root, array $files): void {
         foreach ($files as $relative => $contents) {
            $path = "{$root}/{$relative}";
            $directory = dirname($path);
            if (is_dir($directory) === false) {
               mkdir($directory, 0o755, true);
            }
            file_put_contents($path, $contents);
         }
      },
      'remove' => static function (string $root): void {
         $Remove = static function (string $path) use (&$Remove): void {
            // ? A link, a file, a FIFO: anything but a directory
            if (is_link($path) || (file_exists($path) && is_dir($path) === false)) {
               unlink($path);

               return;
            }
            if (is_dir($path) === false) {
               return;
            }
            foreach (scandir($path) ?: [] as $entry) {
               if ($entry !== '.' && $entry !== '..') {
                  $Remove("{$path}/{$entry}");
               }
            }
            rmdir($path);
         };
         $Remove($root);
      },
      'call' => static function (MCP $Server, string $method, array $params = [], mixed $context = null): string {
         $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass
         ];

         return (string) $Server->handle(
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_UNESCAPED_SLASHES),
            $context
         );
      },
      'swap' => static function (string $directory, string $target) use ($Shell): string {
         return $Shell('is_link($argv[1]) === false && rename($argv[1], "{$argv[1]}.real") && symlink($argv[2], $argv[1]) && print "swapped";', $directory, $target);
      },
      'restore' => static function (string $directory) use ($Shell): string {
         return $Shell('is_link($argv[1]) && unlink($argv[1]) && rename("{$argv[1]}.real", $argv[1]) && print "restored";', $directory);
      },
      'run' => $Shell,
      'hook' => static function (Closure $Hook, Closure $Operation) use ($Filesystem): mixed {
         $Filesystem::$Hook = $Hook;
         stream_wrapper_unregister('file');
         stream_wrapper_register('file', $Filesystem::class);
         try {
            return $Operation();
         }
         finally {
            stream_wrapper_restore('file');
            $Filesystem::$Hook = null;
         }
      }
   ];
})();
