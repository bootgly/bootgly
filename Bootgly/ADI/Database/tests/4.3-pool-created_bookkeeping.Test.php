<?php

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Databases\SQL\Operation;


return new Test(
   description: 'Database: Pool created counter tracks owned connections only once',
   test: function () {
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);

      $Database = new SQL([
         'pool' => [
            'min' => 0,
            'max' => 2,
         ],
      ]);
      $Database->Connection->attach($client);
      $Operation = $Database->query('SELECT 1 AS value');

      yield assert(
         assertion: $Database->Pool->created === 1 && count($Database->Pool->busy) === 1,
         description: 'Pool counts one owned busy connection'
      );

      $Stray = new Connection($Database->Config);
      $StrayOperation = new Operation($Stray, 'SELECT 2 AS value');
      // ! One this pool served, on a connection it no longer counts
      $StrayOperation->Pool = $Database->Pool;
      $StrayOperation->Protocol = $Operation->Protocol;
      $StrayOperation->fail('stray');
      $Database->Pool->release($StrayOperation);

      yield assert(
         assertion: $Database->Pool->created === 1 && count($Database->Pool->busy) === 1,
         description: 'Releasing an untracked connection does not decrement created count'
      );

      // ! A connection another pool holds: this one refuses the pin, and never closes it
      [$other, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $Stray->attach($other);
      $Pinned = new Operation($Stray, 'SELECT 3 AS value');
      $Database->Pool->assign($Pinned);

      yield assert(
         assertion: $Pinned->error === 'Database operation lost the connection it was pinned to.'
            && is_resource($Stray->socket)
            && $Database->Pool->created === 1,
         description: 'A refused pin leaves the connection of another pool open'
      );
      $Stray->disconnect();
      fclose($far);

      $Operation->fail('boom');
      $Database->Connection->disconnect();
      $Database->Pool->release($Operation);

      yield assert(
         assertion: $Database->Pool->created === 0 && $Database->Pool->idle === [] && $Database->Pool->busy === [],
         description: 'Closed failed owned connection is removed from bookkeeping exactly once'
      );

      $Database->Pool->release($Operation);

      yield assert(
         assertion: $Database->Pool->created === 0,
         description: 'Repeated release of the same failed connection does not underflow created count'
      );

      fclose($server);
   }
);
