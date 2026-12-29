<?php


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Connection\ConnectionStates;
use Bootgly\ADI\Databases\SQL\Config;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Decoder;


return new Test(
   description: 'MySQL: prepared OK/ERR semantics keep the session usable',
   test: function () {
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);

      $Config = new Config(['driver' => 'mysql', 'secure' => ['mode' => 'disable']]);
      $Connection = new Connection($Config);
      $Connection->attach($client);
      $MySQL = new MySQL($Config, $Connection);
      // ! The session behaves as authenticated for this attached-socket test
      $MySQL->Authentication->authenticated = true;

      $eof = "\xFE" . pack('v', 0) . pack('v', 0);

      // # ERR at prepare — syntax error fails the operation
      $Broken = $MySQL->query('UPDATE broken SET = ?', [1]);
      $MySQL->advance($Broken);
      fread($server, 8192);

      fwrite($server, $MySQL->Encoder->frame("\xFF" . pack('v', 1064) . '#42000' . 'syntax error near =', 1));
      $MySQL->advance($Broken);

      yield assert(
         assertion: $Broken->finished
            && $Broken->error === '1064: syntax error near ='
            && $Broken->code === '1064'
            && $MySQL->statements === []
            && $MySQL->check() === false,
         description: 'A prepare error fails the operation with its errno and without caching metadata'
      );

      yield assert(
         assertion: $Connection->state === ConnectionStates::Ready,
         description: 'The session stays Ready after a command error'
      );

      // # The connection keeps serving commands after the failure
      $Update = $MySQL->query('UPDATE tasks SET done = ? WHERE id = ?', [true, 4]);
      $MySQL->advance($Update);
      fread($server, 8192);

      $definition = "\x03def\x02db\x05table\x05table\x01p\x01p"
         . "\x0C" . pack('v', 45) . pack('V', 255) . chr(Decoder::TYPE_LONGLONG) . pack('v', 0) . "\x00\x00\x00";
      $prepared = "\x00" . pack('V', 5) . pack('v', 0) . pack('v', 2) . "\x00" . pack('v', 0);
      fwrite($server, $MySQL->Encoder->frame($prepared, 1));
      fwrite($server, $MySQL->Encoder->frame($definition, 2));
      fwrite($server, $MySQL->Encoder->frame($definition, 3));
      fwrite($server, $MySQL->Encoder->frame($eof, 4));
      $MySQL->advance($Update);
      fread($server, 8192);

      // @ OK — 5 affected rows, last insert id 2
      fwrite($server, $MySQL->Encoder->frame("\x00\x05\x02" . pack('v', 0) . pack('v', 0), 1));
      $MySQL->advance($Update);

      yield assert(
         assertion: $Update->finished && $Update->error === null
            && $Update->Result?->status === 'UPDATE 5'
            && $Update->Result->affected === 5
            && $Update->Result->inserted === 2,
         description: 'Prepared OK packets resolve with affected rows and Result->inserted'
      );

      // # ERR mid-result fails but the next command still runs
      $Select = $MySQL->query('SELECT slow FROM things WHERE id = ?', [1]);
      $MySQL->advance($Select);
      fread($server, 8192);

      $prepared = "\x00" . pack('V', 6) . pack('v', 1) . pack('v', 1) . "\x00" . pack('v', 0);
      fwrite($server, $MySQL->Encoder->frame($prepared, 1));
      fwrite($server, $MySQL->Encoder->frame($definition, 2));
      fwrite($server, $MySQL->Encoder->frame($eof, 3));
      fwrite($server, $MySQL->Encoder->frame($definition, 4));
      fwrite($server, $MySQL->Encoder->frame($eof, 5));
      $MySQL->advance($Select);
      fread($server, 8192);

      fwrite($server, $MySQL->Encoder->frame("\x01", 1));
      fwrite($server, $MySQL->Encoder->frame($definition, 2));
      fwrite($server, $MySQL->Encoder->frame($eof, 3));
      fwrite($server, $MySQL->Encoder->frame("\xFF" . pack('v', 1317) . '#70100' . 'Query execution was interrupted', 4));
      $MySQL->advance($Select);

      yield assert(
         assertion: $Select->finished
            && $Select->error === '1317: Query execution was interrupted'
            && $Select->code === '1317'
            && $MySQL->check() === false,
         description: 'Errors inside a result set fail the operation and free the queue'
      );

      fclose($server);
      $Connection->disconnect();

      // # ERR 1158 (MySQL::ENDINGS — broken socket / TLS close_notify) drops connection & quarantines
      [$c1158, $s1158] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($c1158, false);
      stream_set_blocking($s1158, false);

      $Conn1158 = new Connection($Config);
      $Conn1158->attach($c1158);
      $MySQL1158 = new MySQL($Config, $Conn1158);
      $MySQL1158->Authentication->authenticated = true;

      $Op1158 = $MySQL1158->query('SELECT 1');
      $MySQL1158->advance($Op1158);
      fread($s1158, 8192);
      fwrite($s1158, $MySQL1158->Encoder->frame("\xFF" . pack('v', 1158) . '#08S01' . 'Got an error reading communication packets', 1));
      $MySQL1158->advance($Op1158);

      yield assert(
         assertion: $Op1158->finished
            && $Op1158->code === '1158'
            && $Op1158->quarantine === true
            && $Conn1158->connected === false,
         description: 'ERR 1158 (Got an error reading communication packets) disconnects the broken session and sets quarantine'
      );

      fclose($s1158);
   }
);
