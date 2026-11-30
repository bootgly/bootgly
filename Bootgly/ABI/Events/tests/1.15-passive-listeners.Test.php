<?php

use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ABI\Events\tests\Events;
use Bootgly\ACI\Tests\Suite\Test;

require_once __DIR__ . '/Events.php';


return new Test(
   description: 'Emitter: a passive listener is delivered to like any other but never puts its event in demands',
   test: function () {
      $alpha = spl_object_id(Events::Alpha);
      $beta = spl_object_id(Events::Beta);

      // # A passive listener alone
      $Emitter = new Emitter();

      $ran = [];
      $Passive = function (Emission $Emission) use (&$ran) {
         $ran[] = ['passive', $Emission->payload];
      };
      $Emitter->listen(Events::Alpha, $Passive, passive: true);

      yield assert(
         assertion: $Emitter->check(Events::Alpha) === true
            && isSet($Emitter->Listeners[$alpha]) === true
            && isSet($Emitter->demands[$alpha]) === false
            && $Emitter->demands === [],
         description: 'A passive listener makes its event observed (check(), Listeners) but not demanded'
      );

      $Emission = $Emitter->emit(Events::Alpha, 'payload');

      yield assert(
         assertion: $Emission instanceof Emission && $ran === [['passive', ['payload']]],
         description: 'emit() delivers to a passive listener with its payload'
      );

      // # A demanding listener beside it
      $ran = [];
      $Demanding = function () use (&$ran) {
         $ran[] = 'demanding';
      };
      $Emitter->listen(Events::Alpha, $Demanding, priority: -1);

      yield assert(
         assertion: isSet($Emitter->demands[$alpha]) === true
            && isSet($Emitter->demands[$beta]) === false,
         description: 'A listener registered without passive puts its event, and only its event, in demands'
      );

      $Emitter->emit(Events::Alpha, 'x');

      yield assert(
         assertion: $ran === [['passive', ['x']], 'demanding'],
         description: 'Passive and demanding listeners share one dispatch order: priority, then registration'
      );

      $Emitter->forget(Events::Alpha, $Demanding);

      yield assert(
         assertion: isSet($Emitter->demands[$alpha]) === false
            && $Emitter->check(Events::Alpha) === true
            && isSet($Emitter->Listeners[$alpha]) === true,
         description: 'Forgetting the last demanding listener takes the event out of demands and keeps it observed'
      );

      $ran = [];
      $Emitter->emit(Events::Alpha);

      yield assert(
         assertion: $ran === [['passive', []]],
         description: 'The passive listener is still delivered to'
      );

      $Emitter->forget(Events::Alpha, $Passive);

      yield assert(
         assertion: $Emitter->check(Events::Alpha) === false
            && $Emitter->Listeners === []
            && $Emitter->demands === [],
         description: 'Forgetting the passive one too leaves the event neither observed nor demanded'
      );

      // # Two demanding listeners: forgetting one keeps the demand
      $Emitter = new Emitter();

      $First = fn () => null;
      $Second = fn () => null;
      $Emitter->listen(Events::Alpha, $First);
      $Emitter->listen(Events::Alpha, $Second);
      $Emitter->listen(Events::Alpha, $Passive, passive: true);
      $Emitter->forget(Events::Alpha, $First);

      yield assert(
         assertion: isSet($Emitter->demands[$alpha]) === true,
         description: 'An event that keeps a demanding listener stays demanded'
      );

      // # The same closure registered passive and demanding
      $Emitter = new Emitter();

      $Both = fn () => null;
      $Emitter->listen(Events::Alpha, $Both, passive: true);
      $Emitter->listen(Events::Alpha, $Both);
      $Emitter->forget(Events::Alpha, $Both);

      yield assert(
         assertion: $Emitter->Listeners === [] && $Emitter->demands === [],
         description: 'forget() removes both registrations of a listener, passive or not'
      );

      // # One-shot delivery
      $Emitter = new Emitter();

      $inside = null;
      $Emitter->listen(Events::Alpha, $Passive, passive: true);
      $Emitter->listen(Events::Alpha, function () use ($Emitter, $alpha, &$inside) {
         $inside = [isSet($Emitter->demands[$alpha]), $Emitter->check(Events::Alpha)];
      }, priority: 10, once: true);

      yield assert(
         assertion: isSet($Emitter->demands[$alpha]) === true,
         description: 'A demanding one-shot listener puts its event in demands'
      );

      $Emitter->emit(Events::Alpha);

      yield assert(
         assertion: $inside === [false, true]
            && isSet($Emitter->demands[$alpha]) === false
            && $Emitter->check(Events::Alpha) === true,
         description: 'Delivering the last demanding one-shot listener takes the event out of demands before it runs; the passive one keeps it observed'
      );

      $Emitter = new Emitter();

      $Emitter->listen(Events::Alpha, fn () => null);
      $Emitter->listen(Events::Alpha, fn () => null, priority: 10, once: true, passive: true);
      $Emitter->emit(Events::Alpha);

      yield assert(
         assertion: isSet($Emitter->demands[$alpha]) === true
            && count($Emitter->Listeners[$alpha]->entries) === 1,
         description: 'Delivering a passive one-shot listener leaves the demand of a demanding one'
      );

      $Emitter = new Emitter();

      $persistent = 0;
      $Emitter->listen(Events::Alpha, function () use (&$persistent) {
         $persistent++;
      });
      $Emitter->listen(Events::Alpha, fn () => null, priority: 10, once: true);
      $Emitter->emit(Events::Alpha);

      yield assert(
         assertion: isSet($Emitter->demands[$alpha]) === true
            && $persistent === 1
            && count($Emitter->Listeners[$alpha]->entries) === 1,
         description: 'Delivering a demanding one-shot listener leaves the demand of a persistent demanding one'
      );

      $Emitter = new Emitter();

      $Persistent = fn () => null;
      $Emitter->listen(Events::Alpha, $Passive, passive: true);
      $Emitter->listen(Events::Alpha, $Persistent);
      $Emitter->listen(Events::Alpha, fn () => null, once: true);
      $Emitter->forget(Events::Alpha, $Persistent);

      yield assert(
         assertion: isSet($Emitter->demands[$alpha]) === true
            && count($Emitter->Listeners[$alpha]->entries) === 2,
         description: 'Forgetting a persistent demanding listener keeps the demand of a pending demanding one-shot one'
      );

      $Emitter->emit(Events::Alpha);

      yield assert(
         assertion: isSet($Emitter->demands[$alpha]) === false
            && $Emitter->check(Events::Alpha) === true,
         description: 'Delivering that one-shot listener then takes the event out of demands; the passive one keeps it observed'
      );

      $Emitter = new Emitter();

      $Emitter->listen(Events::Alpha, fn () => null, once: true, passive: true);
      $Emitter->emit(Events::Alpha);

      yield assert(
         assertion: $Emitter->Listeners === [] && $Emitter->demands === [],
         description: 'Delivering the only, passive, one-shot listener empties both maps'
      );

      // # Propagation and registration in flight
      $Emitter = new Emitter();

      $ran = [];
      $Emitter->listen(Events::Alpha, function (Emission $Emission) use ($Emitter, $alpha, &$ran) {
         $ran[] = 'passive';
         $Emitter->listen(Events::Alpha, fn () => null);
         $ran[] = isSet($Emitter->demands[$alpha]);
         $Emission->stop();
      }, priority: 10, passive: true);
      $Emitter->listen(Events::Alpha, function () use (&$ran) {
         $ran[] = 'below';
      }, passive: true);

      $Emission = $Emitter->emit(Events::Alpha);

      yield assert(
         assertion: $ran === ['passive', true]
            && $Emission instanceof Emission && $Emission->stopped === true,
         description: 'A passive listener can stop propagation; a demanding listen() inside it puts the event in demands at once'
      );
   }
);
