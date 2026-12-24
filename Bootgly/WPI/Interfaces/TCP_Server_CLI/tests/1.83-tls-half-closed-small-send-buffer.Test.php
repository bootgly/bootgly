<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Connections\tests\Handmade;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Io\Poll\Context;


require_once BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Connections/tests/Handmade.php';


/**
 * A client may end its half of the connection and then read the whole answer.
 * With a send buffer smaller than a TLS record, PHP gives `0` for the part of a
 * record that left, several times in a row, while the client takes the bytes at
 * once and the socket has room again. Before PHP 8.6 such a session looks like
 * one that a fatal alert ended, and the answer was cut.
 */
return new Test(
   description: 'TLS: a client that ended its half gets the whole answer through a small send buffer',
   skip: extension_loaded('openssl') === false || extension_loaded('sockets') === false,
   test: new Assertions(Case: function (): Generator {
      // ! The state of the server this case replaces
      $Event = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $Handler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $context = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $Statics = [];
      foreach (['Decoder', 'Decoders', 'Encoder', 'maxConnections', 'headroom', 'maxConnectionsPerIP', 'recycling'] as $static) {
         $Statics[$static] = TCP_Server_CLI::${$static};
      }
      $connections = Connections::$Connections;
      $segments = Display::$segments;
      $Listener = null;
      $child = 0;
      $received = [];
      $size = 2_000_000;

      try {
         Display::show(Display::NONE);
         Timer::del();
         TCP_Server_CLI::$context = ['ssl' => [
            'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
            'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
            'verify_peer' => false,
         ]];
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = null;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$recycling = false;
         Connections::$Connections = [];
         SAPI::$Handler = static fn (string $input): string => str_repeat('x', $size);

         $Server = new TCP_Server_CLI(Mode: Modes::Test);
         $Collection = new Connections($Server);
         $Loop = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
            ? new Poll($Collection)
            : new Select($Collection);
         TCP_Server_CLI::$Event = $Loop;
         $Listener = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(TCP_Server_CLI::$context));
         stream_set_blocking($Listener, false);
         $address = 'tcp://' . stream_socket_get_name($Listener, false);
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);

         // ! The client: it asks, ends its half and takes the sealed bytes as they come
         [$Ours, $Theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
         $child = pcntl_fork();
         if ($child === 0) {
            try {
               while (fread($Theirs, 1) === '.') {
                  $Client = stream_socket_client($address, context: stream_context_create(['ssl' => [
                     'verify_peer' => false,
                     'verify_peer_name' => false,
                     'allow_self_signed' => true,
                  ]]));
                  stream_socket_enable_crypto($Client, true, STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
                  fwrite($Client, 'all of it');
                  stream_socket_shutdown($Client, STREAM_SHUT_WR);
                  $count = 0;
                  while (($bytes = (string) @stream_socket_recvfrom($Client, 262_144)) !== '') {
                     $count += strlen($bytes);
                  }
                  fclose($Client);
                  fwrite($Theirs, pack('J', $count));
               }
            }
            finally {
               posix_kill(getmypid(), SIGKILL);
            }
         }
         stream_set_blocking($Ours, false);

         for ($download = 0; $download < 5; $download++) {
            fwrite($Ours, '.');
            $answer = '';
            $deadline = hrtime(true) + 5_000_000_000;
            $before = Connections::$Connections;
            do {
               $Collection->connect();
               $new = array_diff_key(Connections::$Connections, $before);
            }
            while ($new === [] && hrtime(true) < $deadline);
            foreach ($new as $Connection) {
               Handmade::shrink($Connection->Socket);
            }
            while (strlen($answer) < 8 && hrtime(true) < $deadline) {
               $Loop->loop = true;
               $Loop->defer((int) hrtime(true) + 5_000_000, static function () use ($Loop): void {
                  $Loop->loop = false;
               });
               $Loop->loop();
               $answer .= (string) fread($Ours, 8);
            }
            // ? The bytes on the wire: a cut answer is short of the data alone
            $received[] = strlen($answer) === 8 && unpack('J', $answer)[1] > $size;
         }
         $Loop->destroy();
      }
      finally {
         if ($child > 0) {
            posix_kill($child, SIGKILL);
            pcntl_waitpid($child, $status);
         }
         foreach (Connections::$Connections as $Connection) {
            @$Connection->close();
         }
         is_resource($Listener) && fclose($Listener);
         Timer::del();
         Connections::$Connections = $connections;
         foreach ($Statics as $static => $value) {
            TCP_Server_CLI::${$static} = $value;
         }
         if ($context !== null) {
            TCP_Server_CLI::$context = $context;
         }
         if ($Event !== null) {
            TCP_Server_CLI::$Event = $Event;
         }
         if ($Handler !== null) {
            SAPI::$Handler = $Handler;
         }
         Display::show($segments);
      }

      yield new Assertion(description: 'every answer arrives whole')
         ->expect($received, Op::Identical, [true, true, true, true, true])
         ->assert();
   })
);
