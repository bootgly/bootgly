<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections\tests\Handmade;
use Bootgly\WPI\Connections\TLS;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Events;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Packages;


require_once BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Connections/tests/Handmade.php';


/**
 * A send buffer smaller than a TLS record, and a server that reads at once: PHP
 * gives `0` for the part of a record that left, several times in a row, while
 * the socket has room again. Before PHP 8.6 nothing but their number tells such
 * a session from one that waits for the server, and whose write is given up
 * until the server sends something. No number is a proof, and a server that waits
 * for the rest of the upload sends nothing: the upload goes on by itself, also
 * when the guess was wrong.
 */
return new Test(
   description: 'It should not take an upload through a small send buffer for a session that waits for the server',
   skip: extension_loaded('openssl') === false || extension_loaded('sockets') === false,
   test: new Assertions(Case: function (): Generator {
      $options = ['ssl' => [
         'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
         'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
         'verify_peer' => false,
         'verify_peer_name' => false,
         'allow_self_signed' => true,
      ]];
      $Listener = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create($options));
      $child = pcntl_fork();
      if ($child === 0) {
         try {
            while ($Accepted = @stream_socket_accept($Listener, 10)) {
               @stream_socket_enable_crypto($Accepted, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
               while (@feof($Accepted) === false) {
                  @fread($Accepted, 65_536);
               }
            }
         }
         finally {
            posix_kill(getmypid(), SIGKILL);
         }
      }

      $left = [];
      try {
         for ($upload = 0; $upload < 5; $upload++) {
            $Socket = stream_socket_client('tcp://' . stream_socket_get_name($Listener, false), context: stream_context_create($options));
            Handmade::shrink($Socket);
            // ! The last two begin with the wrong guess, which PHP 8.6 never makes. Over TLS 1.2,
            //   as the session tickets of TLS 1.3 would end that wait
            $guessed = $upload > 2;
            stream_socket_enable_crypto($Socket, true, $guessed ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT : STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            stream_set_blocking($Socket, false);
            $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
            $Loop = $Client->Event;
            $Client->on(Events::DataWrite, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Connection = new Connection($Socket, false, $Client);
            $Connection->encrypted = true;
            $Connection->output = str_repeat('x', 2_000_000);
            $Loop->add($Socket, $Loop::EVENT_READ, $Connection);
            $Loop->add($Socket, $Loop::EVENT_WRITE, $Connection);
            if ($guessed && function_exists('stream_socket_get_crypto_status') === false) {
               Closure::bind(function () use ($Socket): void {
                  $this->TLS = new TLS;
                  $this->cross($Socket, TLS::READ);
               }, $Connection, Packages::class)();
            }
            $Loop->defer((int) hrtime(true) + 3_000_000_000, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            $left[] = strlen($Connection->output);
            $Connection->close();
            $Loop->destroy();
         }
      }
      finally {
         posix_kill($child, SIGKILL);
         pcntl_waitpid($child, $status);
         fclose($Listener);
      }

      yield new Assertion(description: 'every upload leaves whole')
         ->expect($left, Op::Identical, [0, 0, 0, 0, 0])
         ->assert();
   })
);
