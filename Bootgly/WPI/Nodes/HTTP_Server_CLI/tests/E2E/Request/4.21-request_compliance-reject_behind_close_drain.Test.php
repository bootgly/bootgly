<?php

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


// Regression (TCP-70): a request the server rejects (400, no Host) while a
// response larger than the socket buffer is still queued on the same
// connection. The rejection waits behind the owed bytes, then lingers once
// they drain; the worker survives and answers the next request. (The
// production path where that drain completes an earlier `Connection: close`
// is pinned by TCP_Server_CLI `1.41-reject-after-close-drain`: the test
// encoder never closes an exchange.) A blocking request on a second
// connection holds the worker while the client drains its socket.

$read = static function ($Socket, float $seconds): string {
   stream_set_timeout($Socket, (int) $seconds, (int) (($seconds - (int) $seconds) * 1_000_000));
   $data = '';
   while (! feof($Socket)) {
      $chunk = @fread($Socket, 1 << 20);
      if ($chunk === false || ($chunk === '' && stream_get_meta_data($Socket)['timed_out'])) {
         break;
      }
      $data .= $chunk;
   }

   return $data;
};
$pid = static function (string $hostPort, int $testIndex) use ($read): string {
   $Socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, timeout: 5);
   if ($Socket === false) {
      return "<connect: {$errstr}>";
   }
   @fwrite($Socket, "GET /tcp70-pid HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nConnection: close\r\n\r\n");
   $response = $read($Socket, 3.0);
   @fclose($Socket);

   return explode("\r\n\r\n", $response, 2)[1] ?? '<no body>';
};
$probe = [];

return new Test(
   description: 'It should survive a rejection queued behind owed output',

   request: function (string $hostPort, int $testIndex = 0) use ($read, $pid, &$probe): string {
      $probe = ['before' => $pid($hostPort, $testIndex)];

      // @ A close-delimited response bigger than the socket buffer: its tail stays queued
      $Big = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, timeout: 5);
      $Slow = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, timeout: 5);
      if ($Big === false || $Slow === false) {
         $probe['error'] = "connect: {$errstr}";
         return "GET /tcp70-pid HTTP/1.1\r\nHost: localhost\r\n\r\n";
      }
      @fwrite($Big, "GET /tcp70-big HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nConnection: close\r\n\r\n");
      usleep(400_000);

      // @ Block the worker, drain the socket meanwhile, then send what it rejects
      @fwrite($Slow, "GET /tcp70-slow HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nConnection: close\r\n\r\n");
      usleep(200_000);
      $received = strlen($read($Big, 0.3));
      @fwrite($Big, "GET / HTTP/1.1\r\n\r\n");

      $probe['slow'] = str_contains($read($Slow, 5.0), 'slow-ok');
      $received += strlen($read($Big, 3.0));
      $probe['big'] = $received > 4_000_000;
      @fclose($Big);
      @fclose($Slow);

      return "GET /tcp70-pid HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: function (Request $Request, Response $Response): Response {
      return match ($Request->URI) {
         '/tcp70-big' => $Response(body: str_repeat('x', 4_000_000)),
         '/tcp70-slow' => (static function () use ($Response): Response {
            usleep(1_500_000);
            return $Response(body: 'slow-ok');
         })(),
         default => $Response(body: (string) getmypid()),
      };
   },

   test: function ($response) use (&$probe) {
      if (isset($probe['error'])) return 'Probe did not run: ' . json_encode($probe);
      if (($probe['slow'] ?? false) !== true || ($probe['big'] ?? false) !== true) {
         return 'The probe exchanges did not complete: ' . json_encode($probe);
      }
      $after = explode("\r\n\r\n", $response, 2)[1] ?? '';
      if (! ctype_digit($probe['before']) || $after !== $probe['before']) {
         return "The worker died: PID {$probe['before']} before, {$after} after";
      }

      return true;
   }
);
