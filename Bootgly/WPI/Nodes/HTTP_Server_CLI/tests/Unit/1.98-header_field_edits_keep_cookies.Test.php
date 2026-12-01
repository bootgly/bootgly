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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;


/**
 * RTR-24, REQ-13: editing one field of a Request Header keeps the parsed
 * cookies in step with the `Cookie` field — and only then reparses them.
 * `remove()` drops one field (any letter case; `false` when absent) and
 * keeps the parsed cookies, and what a deferred snapshot's ledger was
 * charged for them, unless the field is `Cookie`; `append()` of `Cookie`
 * after a read makes the next read see it. Either change of the `Cookie`
 * field keeps the ledger, so the parse that follows is charged.
 */
return new Test(
   description: 'Header remove() and append() keep the parsed cookies in step with the Cookie field',
   test: new Assertions(Case: function (): Generator {
      // # remove(): one field, any case
      $Header = new Header;
      $Header->define(raw: "Host: x\r\nX-Debug: 1\r\n");
      $Header->build();
      $removed = $Header->remove('x-DEBUG');
      $again = $Header->remove('X-Debug');
      yield assert(
         assertion: $removed === true && $again === false && $Header->get('X-Debug') === null
            && $Header->get('Host') === 'x' && str_contains($Header->raw, 'X-Debug'),
         description: 'remove() drops a present field in any letter case, answers false once it is gone, and leaves the raw block as it was'
      );

      // # remove() of an unbuilt header builds it first
      $Lazy = new Header;
      $Lazy->define(raw: "Host: x\r\nX-Debug: 1\r\n");
      yield assert(
         assertion: $Lazy->remove('X-Debug') === true && $Lazy->get('Host') === 'x' && $Lazy->get('X-Debug') === null,
         description: 'remove() on a header not built yet builds it, then drops the field'
      );

      // # remove() of another field keeps the cookies — charged once
      $pairs = implode('; ', array_map(static fn (int $i): string => "k{$i}=v", range(1, 100)));
      $line = "user=alice; {$pairs}";
      $Charged = new Header;
      $Charged->adopt(['host' => 'x', 'cookie' => $line, 'mcp-session-id' => str_repeat('f', 32)]);
      $Bodies = new Bodies;
      $Bodies->hold(1000);
      $Charged->Cookies->Bodies = $Bodies;
      $count = count($Charged->Cookies->cookies[0]);
      $parsed = $Bodies->head;
      $Charged->remove('Mcp-Session-Id');
      $kept = $Charged->Cookies->get('user');
      $recount = count($Charged->Cookies->cookies[0]);
      $head = $Bodies->head;
      $ledger = $Charged->Cookies->Bodies === $Bodies;
      $Bodies->release();
      yield assert(
         assertion: $parsed > 1000 && $kept === 'alice' && $recount === $count && $head === $parsed
            && $ledger && $Charged->get('Mcp-Session-Id') === null,
         description: "removing another field keeps the parsed cookies, still on the snapshot's ledger, and their charge ({$parsed} → {$head})"
      );

      // # remove() of Cookie drops them
      $Cookied = new Header;
      $Cookied->adopt(['host' => 'x', 'cookie' => 'user=alice']);
      $before = $Cookied->Cookies->get('user');
      $Cookied->remove('Cookie');
      yield assert(
         assertion: $before === 'alice' && $Cookied->Cookies->get('user') === '' && $Cookied->Cookies->cookies === [],
         description: 'removing the Cookie field drops the parsed cookies'
      );

      // # append() of Cookie after a read
      $Appended = new Header;
      $Appended->adopt(['host' => 'x']);
      $empty = $Appended->Cookies->get('user');
      $added = $Appended->append('Cookie', 'user=alice');
      $twice = $Appended->append('cookie', 'user=bob');
      yield assert(
         assertion: $empty === '' && $added === true && $twice === false && $Appended->Cookies->get('user') === 'alice',
         description: 'a Cookie appended after a read is seen by the next read; a second one is refused'
      );

      // # A deferred snapshot's ledger survives a Cookie field change
      $Snapshot = new Header;
      $Snapshot->adopt(['host' => 'x']);
      $Ledger = new Bodies;
      $Ledger->hold(1000);
      $Snapshot->Cookies->Bodies = $Ledger;
      $none = $Snapshot->Cookies->get('user');
      $Snapshot->append('Cookie', $line);
      $kept = $Snapshot->Cookies->Bodies === $Ledger;
      $user = $Snapshot->Cookies->get('user');
      $charged = $Ledger->head;
      $Snapshot->remove('Cookie');
      $still = $Snapshot->Cookies->Bodies === $Ledger;
      $gone = $Snapshot->Cookies->get('user');
      $Ledger->release();
      yield assert(
         assertion: $none === '' && $kept && $user === 'alice' && $charged > 1000 && $still && $gone === '',
         description: "on a snapshot, a Cookie appended after a read is parsed anew and charged (1000 → {$charged}), and once removed it is gone — the ledger kept throughout"
      );
   })
);
