<?php

use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Selector\Probe classifies regular/char streams, surfaces closed/plain streams safely, and attributes native frames',
   test: function () {
      // @ classify(): regular file, /dev/null, php://temp => true; directory, socket, closed => false
      $file = tmpfile();
      $null = fopen('/dev/null', 'r');
      $temp = fopen('php://temp', 'r+');
      $dir = opendir(__DIR__);
      $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
      $closed = fopen('/dev/null', 'r');
      if (is_resource($closed)) {
         fclose($closed);
      }

      try {
         yield assert(
            assertion: is_resource($file) && Probe::classify($file) === true,
            description: 'Probe::classify() returns true for a regular file'
         );
         yield assert(
            assertion: is_resource($null) && Probe::classify($null) === true,
            description: 'Probe::classify() returns true for /dev/null (S_IFCHR)'
         );
         yield assert(
            assertion: is_resource($temp) && Probe::classify($temp) === true,
            description: 'Probe::classify() returns true for php://temp'
         );
         yield assert(
            assertion: is_resource($dir) && Probe::classify($dir) === false,
            description: 'Probe::classify() returns false for a directory handle'
         );
         yield assert(
            assertion: is_array($pair) && Probe::classify($pair[0]) === false,
            description: 'Probe::classify() returns false for a Unix socket'
         );
         yield assert(
            assertion: Probe::classify($closed) === false,
            description: 'Probe::classify() returns false for a closed resource'
         );

         // @ surface(): handles single resource, list of resources, empty list, and closed stream safely
         $error = null;
         try {
            Probe::surface([]);
            if (is_array($pair)) {
               Probe::surface($pair[0]);
               Probe::surface([$pair[0], $closed]);
            }
            Probe::surface($closed);
         }
         catch (Throwable $Throwable) {
            $error = $Throwable->getMessage();
         }

         yield assert(
            assertion: $error === null,
            description: "Probe::surface() absorbs closed-stream chains without throwing — observed: {$error}"
         );

         // @ surface(): forwards unrelated warnings to previous error handler and restores handler cleanly
         $forwarded = [];
         set_error_handler(static function (int $level, string $message) use (&$forwarded): bool {
            $forwarded[] = [$level, $message];

            return true;
         });
         try {
            $customScheme = 'probeerr' . getmypid();
            $WarnWrapper = new class {
               /** @var null|resource */
               public static mixed $Inner = null;
               public static bool $emitted = false;
               /** @var null|resource */
               public mixed $context = null;
               public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
               /** @return false|resource */
               public function stream_cast (int $castAs): mixed
               {
                  if (self::$emitted === false) {
                     self::$emitted = true;
                     trigger_error('custom-surface-warning', E_USER_WARNING);
                  }

                  return self::$Inner ?? false;
               }
            };
            $WarnWrapper::$Inner = is_array($pair) ? $pair[0] : null;
            $WarnWrapper::$emitted = false;
            stream_wrapper_register($customScheme, $WarnWrapper::class);
            $warnStream = fopen("{$customScheme}://x", 'r');
            try {
               if (is_resource($warnStream)) {
                  Probe::surface($warnStream);
               }
            }
            finally {
               $WarnWrapper::$Inner = null;
               if (is_resource($warnStream)) {
                  fclose($warnStream);
               }
               @stream_wrapper_unregister($customScheme);
            }
            trigger_error('after-surface-restore', E_USER_WARNING);
         }
         finally {
            restore_error_handler();
         }

         yield assert(
            assertion: count($forwarded) === 2
               && $forwarded[0][1] === 'custom-surface-warning'
               && $forwarded[1][1] === 'after-surface-restore',
            description: 'Probe::surface() forwards unrelated warnings to the previous handler and restores it — observed: '
               . json_encode($forwarded)
         );

         // @ attribute(): distinguishes native frame ownership (positive direct, positive chained, negative foreign)
         $Foreign = new RuntimeException('signal');
         $directNative = false;
         try {
            $bad = [$closed];
            $w = null;
            $e = null;
            @stream_select($bad, $w, $e, 0, 0);
         }
         catch (TypeError | ValueError $Native) {
            $directNative = Probe::attribute($Native, __FILE__, 'stream_select', chained: true);
         }
         $directSingle = false;
         try {
            intdiv(1, 0);
         }
         catch (DivisionByZeroError $Div) {
            $directSingle = Probe::attribute($Div, __FILE__, 'intdiv');
         }

         yield assert(
            assertion: $directSingle === true
               && $directNative === true
               && Probe::attribute($Foreign, __FILE__, 'stream_select') === false
               && Probe::attribute($Foreign, __FILE__, 'stream_select', chained: true) === false,
            description: 'Probe::attribute() accepts matching direct and chained native frames and rejects foreign Throwables — observed: '
               . json_encode([$directSingle, $directNative])
         );
      }
      finally {
         if (is_resource($file)) {
            fclose($file);
         }
         if (is_resource($null)) {
            fclose($null);
         }
         if (is_resource($temp)) {
            fclose($temp);
         }
         if (is_resource($dir)) {
            closedir($dir);
         }
         if (is_array($pair)) {
            fclose($pair[0]);
            fclose($pair[1]);
         }
      }
   }
);
