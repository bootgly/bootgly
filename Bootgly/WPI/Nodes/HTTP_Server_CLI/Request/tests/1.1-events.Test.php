<?php

use Bootgly\ABI\Event;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;


return new Test(
   description: 'HTTP Request events: Received/Handled dispatch as Event identities with payload',
   test: function () {
      // ! Fresh bus — the encoders emit through the shared Emitter::$Instance
      Emitter::$Instance = new Emitter();
      $Emitter = Emitter::$Instance;

      yield assert(
         assertion: RequestEvents::Received instanceof Event
            && RequestEvents::Handled instanceof Event,
         description: 'HTTP request events implement Bootgly\ABI\Event'
      );

      $events = [];
      $Emitter->listen(RequestEvents::Received, function (Emission $Emission) use (&$events) {
         $events[] = ['received', $Emission->payload];
      });
      $Emitter->listen(RequestEvents::Handled, function (Emission $Emission) use (&$events) {
         $events[] = ['handled', $Emission->payload];
      });

      // @ Mirror the encoder's emit sites (request decoded -> request handled)
      $Request  = (object) ['uri' => '/'];
      $Response = (object) ['code' => 200];
      $Emitter->emit(RequestEvents::Received, $Request);
      $Emitter->emit(RequestEvents::Handled, $Request, $Response);

      yield assert(
         assertion: $events === [
            ['received', [$Request]],
            ['handled', [$Request, $Response]],
         ],
         description: 'Each request event reaches only its listener, in order, with payload'
      );

      // ? Received and Handled keep separate registrations
      yield assert(
         assertion: $Emitter->check(RequestEvents::Received) && $Emitter->check(RequestEvents::Handled),
         description: 'Request.Received and Request.Handled are independent identities'
      );

      // # A passive listener is delivered a hand-emitted pair, but does not
      //   demand either event — the encoders read demands, never check()
      $Passive = new Emitter();
      $delivered = [];
      $Passive->listen(RequestEvents::Received, function (Emission $Emission) use (&$delivered) {
         $delivered[] = 'received';
      }, passive: true);
      $Passive->listen(RequestEvents::Handled, function (Emission $Emission) use (&$delivered) {
         $delivered[] = 'handled';
      }, passive: true);
      $Passive->emit(RequestEvents::Received, $Request);
      $Passive->emit(RequestEvents::Handled, $Request, $Response);

      yield assert(
         assertion: $delivered === ['received', 'handled']
            && $Passive->demands === []
            && $Passive->check(RequestEvents::Received)
            && $Passive->check(RequestEvents::Handled),
         description: 'Passive Received/Handled listeners receive a manual pair without demanding the events'
      );

      // ! Restore a clean bus for any later suite using the shared instance
      Emitter::$Instance = new Emitter();
   }
);
