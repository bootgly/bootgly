<?php

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Ports: a port for a server is outside the ephemeral range, free on every address and given once',
   skip: function_exists('socket_create') === false,
   test: new Assertions(Case: function (): Generator {
      // ! The range the kernel takes ports from for whoever asks for none in particular
      $setting = (string) @file_get_contents('/proc/sys/net/ipv4/ip_local_port_range');
      [$low, $high] = preg_match('/^(\d+)\s+(\d+)/', $setting, $matches) === 1
         ? [(int) $matches[1], (int) $matches[2]]
         : [32_768, 60_999];
      $range = Ports::$range;

      try {
         foreach (['tcp', 'udp'] as $transport) {
            $ports = [];
            for ($index = 0; $index < 50; $index++) {
               $ports[] = Ports::reserve($transport);
            }
            $ephemeral = array_filter($ports, static fn (int $port): bool => $port >= $low && $port <= $high);

            // ? Where that range is nearly everything, there is no port outside it
            if ($low < 2_048 && $high > 64_511) {
               $ephemeral = [];
            }

            yield (new Assertion(description: "{$transport}: 50 ports, all different, none in the ephemeral range"))
               ->expect([count(array_unique($ports)), array_values($ephemeral)])
               ->to->be([50, []])
               ->assert();
         }

         $Delimit = new ReflectionMethod(Ports::class, 'delimit');
         yield (new Assertion(description: 'the ports next to an ephemeral range: below it, above it, or in it when there is no room'))
            ->expect(array_map(static fn (array $limits): mixed => $Delimit->invoke(null, ...$limits), [
               [32_768, 60_999], [2_048, 65_535], [2_047, 64_511], [1_024, 60_999], [1_024, 64_512], [1_024, 65_535],
            ]))
            ->to->be([
               [20_000, 32_767], [1_024, 2_047], [64_512, 65_535], [61_000, 65_535], [20_000, 32_000], [20_000, 32_000],
            ])
            ->assert();

         // @@ Only two ports to choose from, the first one held: on every address, on one
         //    of them, and for UDP by a socket that lets others share it
         $holders = [
            'tcp, every address' => ['tcp', 'tcp://0.0.0.0', null],
            'tcp, one address' => ['tcp', 'tcp://127.0.0.1', null],
            'udp, every address' => ['udp', 'udp://0.0.0.0', STREAM_SERVER_BIND],
            'udp, one address' => ['udp', 'udp://127.0.0.1', STREAM_SERVER_BIND],
         ];
         $IPv6 = @stream_socket_server('tcp://[::1]:0');
         if ($IPv6 !== false) {
            fclose($IPv6);
            $holders['tcp, one IPv6 address'] = ['tcp', 'tcp://[::1]', null];
            $holders['udp, one IPv6 address'] = ['udp', 'udp://[::1]', STREAM_SERVER_BIND];
         }
         foreach ($holders as $name => [$transport, $URI, $flags]) {
            Ports::$range = null;
            do {
               $held = Ports::reserve($transport);
               Ports::$range = [$held, $held + 1];
               $Next = @stream_socket_server("tcp://0.0.0.0:" . ($held + 1));
            } while ($Next === false);
            fclose($Next);

            // ! As another process, which gave none yet: each choice starts anew
            $Holder = $flags === null
               ? stream_socket_server("{$URI}:{$held}")
               : stream_socket_server("{$URI}:{$held}", $code, $message, $flags);
            $chosen = [];
            for ($index = 0; $index < 12; $index++) {
               new ReflectionProperty(Ports::class, 'reserved')->setValue(null, []);
               $chosen[] = Ports::reserve($transport);
            }
            fclose($Holder);

            yield (new Assertion(description: "{$name}: a port that is taken is never given"))
               ->expect(array_values(array_unique($chosen)))
               ->to->be([$held + 1])
               ->assert();
         }

         // @ Nothing left
         new ReflectionProperty(Ports::class, 'reserved')->setValue(null, []);
         Ports::$range = null;
         $only = Ports::reserve();
         Ports::$range = [$only, $only];
         $refused = '';
         try {
            Ports::reserve();
         }
         catch (RuntimeException $Exception) {
            $refused = $Exception->getMessage();
         }
         yield (new Assertion(description: 'with no port left it says so'))
            ->expect($refused)
            ->to->be("No free tcp port was found from {$only} to {$only}.")
            ->assert();

         $refused = '';
         try {
            Ports::reserve('unix');
         }
         catch (InvalidArgumentException $Exception) {
            $refused = $Exception->getMessage();
         }
         yield (new Assertion(description: 'a transport without ports is refused'))
            ->expect($refused)
            ->to->be('A port is of `tcp` or `udp`, not of `unix`.')
            ->assert();
      }
      finally {
         Ports::$range = $range;
      }

      // @ A server that starts: its port is open twice for an instant before it serves it
      if (function_exists('pcntl_fork') === false) {
         return;
      }
      $port = Ports::reserve();
      yield (new Assertion(description: 'await(): nobody serves the port'))
         ->expect(Ports::await($port, 0.1))
         ->to->be(false)
         ->assert();

      $directory = Temporaries::reserve('ports-await');
      $PID = pcntl_fork();
      if ($PID === 0) {
         for ($look = 0; $look < 2; $look++) {
            $Look = stream_socket_server("tcp://127.0.0.1:{$port}");
            // ! Somebody connects at that instant: closed with no answer
            $Read = [$Look];
            $Write = $Except = null;
            stream_select($Read, $Write, $Except, 10);
            touch("{$directory}/look-{$look}");
            fclose($Look);
         }
         touch("{$directory}/serves");
         $Server = stream_socket_server("tcp://127.0.0.1:{$port}");
         $Client = stream_socket_accept($Server, 10);
         sleep(10);
         posix_kill((int) getmypid(), SIGKILL);
      }
      $served = Ports::await($port, 10.0);
      $seen = array_map(basename(...), (array) glob("{$directory}/*"));
      posix_kill($PID, SIGKILL);
      pcntl_waitpid($PID, $status);
      remove_recursively($directory);

      yield (new Assertion(description: 'await(): a connection that is closed at once is not a server'))
         ->expect([$served, $seen])
         ->to->be([true, ['look-0', 'look-1', 'serves']])
         ->assert();
   })
);
