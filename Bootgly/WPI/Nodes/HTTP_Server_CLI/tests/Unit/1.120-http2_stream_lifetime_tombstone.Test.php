<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Lifetime;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;


/**
 * An HTTP/2 stream nobody attached to closes without an `Ownership`
 * tombstone, and every late owner is still notified exactly once.
 *
 * `Stream` states its own closure (`Lifetime::$closed`, set before
 * `Ownership::close()`), so `close()` writes no registry entry for a stream
 * with none — the common one, once per response — and `attach()` takes the
 * tombstone from the flag when an owner arrives after the close. Legs, on
 * real streams:
 *
 * - (a) structural: a stream closed with no owner leaves no `Ownership::$Scopes`
 *   entry; its `closed` flag reads true; `Stream` is a final `Lifetime` whose
 *   `closed` only the stream writes (`private(set)`);
 * - (b) a late attach notifies once, and repeated attaches stay at 1;
 * - (c) a detach and a re-attach of that owner stay at 1;
 * - (d) an owner that re-attaches itself from `disconnect()` stays at 1;
 * - (e) leg H — the stream's primary `Owner` (an SSE resource's place)
 *   attaches another owner from `disconnect()` while a never-attached stream
 *   closes: the other owner is notified once;
 * - (f) leg J — object-id reuse: a new open stream that takes the id of a
 *   freed closed one is not notified on attach, reports pending work, and is
 *   notified once at its own close;
 * - (g) an owner that attached and detached before the close keeps the
 *   tombstone (the guard is strictly "no entry"): a late owner is notified
 *   once and `check()` reports false;
 * - (h) scopes that are not a `Lifetime` but carry a public `closed` true (a
 *   decoy a duck-typed guard would misread): one closed with no entry keeps
 *   its tombstone and a late owner on it is notified once; one never closed
 *   keeps its owner live until `Ownership::close()`, then notifies it once;
 * - (i) `Ownership::close()` on a stream whose flag is still false (the
 *   guard trusts the flag, not the type) writes the tombstone: a late owner
 *   is notified once.
 *
 * (b)–(i) hold on the parent too (where every closed stream had a
 * tombstone); (a) is what the change adds.
 */
return new Test(
   description: 'HTTP/2 Stream: no Ownership tombstone while nobody attached, late owners still notified once',
   test: new Assertions(Case: function (): Generator {
      $Scopes = new ReflectionProperty(Ownership::class, 'Scopes');
      $registry = $Scopes->getValue();

      // ! A teardown owner that counts its notifications. It can attach
      //   another owner, and itself again, from disconnect() — bounded, so a
      //   registry that notifies twice reports a count instead of recursing.
      $Owner = static fn (): object => new class implements Disconnecting {
         public int $calls = 0;
         public null|object $Scope = null;
         public null|Disconnecting $Other = null;
         public bool $again = false;

         public function disconnect (): void
         {
            $this->calls++;
            if ($this->calls > 3 || $this->Scope === null) {
               return;
            }

            if ($this->Other !== null) {
               Ownership::attach($this->Scope, $this->Other);
            }
            if ($this->again) {
               Ownership::attach($this->Scope, $this);
            }
         }
      };
      $Entry = static function (object $Scope) use ($Scopes): null|array {
         $Map = $Scopes->getValue();

         return $Map === null ? null : ($Map[$Scope] ?? null);
      };
      $Bodies = new Bodies(1024, 1024);

      try {
         $Scopes->setValue(null, null);

         // @@ (a) A stream closed with no owner leaves no registry entry
         $StreamA = new Stream(1, 65_535, 65_535, $Bodies);
         $StreamA->close();
         $Map = $Scopes->getValue();
         $entries = $Map === null ? 0 : count($Map);
         $Closed = new ReflectionProperty(Stream::class, 'closed');
         $flag = $Closed->getValue($StreamA);
         // ! The flag is the tombstone: only a final stream writes it
         $sealed = $StreamA instanceof Lifetime
            && (new ReflectionClass(Stream::class))->isFinal()
            && $Closed->isPrivateSet();

         yield assert(
            assertion: $Entry($StreamA) === null && $entries === 0 && $flag === true && $sealed,
            description: 'a stream closed with no owner leaves no Ownership entry and reads closed — entries: '
               . "$entries, closed: " . var_export($flag, true) . ', sealed: ' . var_export($sealed, true)
         );

         // @@ (b) A late attach notifies once; repeated attaches stay at 1
         $Late = $Owner();
         Ownership::attach($StreamA, $Late);
         $first = $Late->calls;
         Ownership::attach($StreamA, $Late);
         Ownership::attach($StreamA, $Late);

         yield assert(
            assertion: $first === 1 && $Late->calls === 1
               && Ownership::check($StreamA) === false,
            description: 'a late owner on a closed stream is notified once, however often it re-attaches — observed: '
               . "$first then {$Late->calls}"
         );

         // @@ (c) Detach and re-attach stay at 1
         Ownership::detach($StreamA, $Late);
         Ownership::attach($StreamA, $Late);

         yield assert(
            assertion: $Late->calls === 1,
            description: 'a late owner detached and re-attached is still notified once — observed: '
               . $Late->calls
         );

         // @@ (d) An owner re-attaching itself from disconnect() stays at 1
         $StreamD = new Stream(3, 65_535, 65_535, $Bodies);
         $StreamD->close();
         $Reentrant = $Owner();
         $Reentrant->Scope = $StreamD;
         $Reentrant->again = true;
         Ownership::attach($StreamD, $Reentrant);

         yield assert(
            assertion: $Reentrant->calls === 1,
            description: 'a late owner that re-attaches itself from disconnect() is notified once — observed: '
               . $Reentrant->calls
         );

         // @@ (e) Leg H: the primary Owner attaches another owner while a
         //    never-attached stream closes
         $StreamH = new Stream(5, 65_535, 65_535, $Bodies);
         $Other = $Owner();
         $Other->Scope = $StreamH;
         $Other->again = true;
         $Primary = $Owner();
         $Primary->Scope = $StreamH;
         $Primary->Other = $Other;
         $StreamH->Owner = $Primary;
         $StreamH->close();

         yield assert(
            assertion: $Primary->calls === 1 && $Other->calls === 1,
            description: 'an owner attached by the primary owner during close is notified once — primary/other: '
               . "{$Primary->calls}/{$Other->calls}"
         );

         // @@ (f) Leg J: object-id reuse after a closed stream is freed
         $StreamJ = new Stream(7, 65_535, 65_535, $Bodies);
         $StreamJ->close();
         $Gone = $Owner();
         Ownership::attach($StreamJ, $Gone);
         $id = spl_object_id($StreamJ);
         unset($StreamJ);
         $Reused = new Stream(9, 65_535, 65_535, $Bodies);
         $reused = spl_object_id($Reused) === $id;
         $Next = $Owner();
         Ownership::attach($Reused, $Next);
         $open = [$Next->calls, Ownership::check($Reused)];
         $Reused->close();

         yield assert(
            assertion: $reused && $Gone->calls === 1
               && $open === [0, true] && $Next->calls === 1,
            description: 'a new open stream on a reused object id is not notified on attach, and once at its close — reused: '
               . var_export($reused, true) . ', open: ' . json_encode($open)
               . ", closed: {$Next->calls}"
         );

         // @@ (g) Attach, detach, close, late attach: the tombstone stays
         $StreamG = new Stream(11, 65_535, 65_535, $Bodies);
         $Done = $Owner();
         Ownership::attach($StreamG, $Done);
         Ownership::detach($StreamG, $Done);
         $StreamG->close();
         $Tomb = $Entry($StreamG);
         $LateG = $Owner();
         Ownership::attach($StreamG, $LateG);

         yield assert(
            assertion: ($Tomb['closed'] ?? null) === true
               && $Done->calls === 0 && $LateG->calls === 1
               && Ownership::check($StreamG) === false,
            description: 'a stream whose owner detached keeps its tombstone; a late owner is notified once — tombstone: '
               . var_export($Tomb['closed'] ?? null, true)
               . ", detached/late: {$Done->calls}/{$LateG->calls}"
         );

         // @@ (h) Scopes that are not a Lifetime but carry a public `closed`
         //    true — a decoy a duck-typed guard would misread
         $Decoy = static fn (): object => new class {
            public bool $closed = true;
         };
         // # Closed with no entry: it keeps its tombstone
         $Shut = $Decoy();
         Ownership::close($Shut);
         $Kept = $Entry($Shut);
         $LateC = $Owner();
         Ownership::attach($Shut, $LateC);
         // # Never closed: its owner stays live until Ownership closes it
         $Live = $Decoy();
         $Held = $Owner();
         Ownership::attach($Live, $Held);
         $open = [$Held->calls, Ownership::check($Live)];
         Ownership::close($Live);

         yield assert(
            assertion: ($Kept['closed'] ?? null) === true && $LateC->calls === 1
               && $open === [0, true] && $Held->calls === 1,
            description: 'a scope that is not a Lifetime keeps its tombstone, and its own `closed` never closes it — tombstone: '
               . var_export($Kept['closed'] ?? null, true) . ", late: {$LateC->calls}, open: "
               . json_encode($open) . ", closed: {$Held->calls}"
         );

         // @@ (i) Ownership closed on a stream whose flag is still false: the
         //    guard trusts the flag, not the type — the tombstone is written
         $StreamI = new Stream(13, 65_535, 65_535, $Bodies);
         Ownership::close($StreamI);
         $Written = $Entry($StreamI);
         $LateI = $Owner();
         Ownership::attach($StreamI, $LateI);

         yield assert(
            assertion: ($Written['closed'] ?? null) === true && $LateI->calls === 1,
            description: 'Ownership closed on a stream that is still open writes the tombstone; a late owner is notified once — tombstone: '
               . var_export($Written['closed'] ?? null, true) . ", late: {$LateI->calls}"
         );
      }
      finally {
         $Scopes->setValue(null, $registry);
      }
   }),
);
