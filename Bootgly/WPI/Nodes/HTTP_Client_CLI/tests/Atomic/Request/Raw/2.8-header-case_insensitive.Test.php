<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\tests\Atomic;


use function assert;
use function count;
use function ob_get_clean;
use function ob_start;
use function str_contains;
use function strtolower;
use function substr_count;
use function var_dump;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Raw\Header;


return new Test(
   description: 'Request\Raw\Header keys fields case-insensitively across set, get, append and remove and rejects trailing LF / CTLs (HCLI-15)',
   test: function () {
      $Header = new Header;
      $Header->set('Content-Type', 'text/plain');
      $Header->set('content-type', 'application/json');
      $Header->append('ACCEPT', 'text/html');
      $Header->append('accept', 'application/json');

      $raw = $Header->build();
      $ctCount = substr_count(strtolower($raw), 'content-type:');

      yield assert(
         assertion: $ctCount === 1
            && $Header->get('CONTENT-TYPE') === 'application/json'
            && $Header->get('Accept') === 'text/html, application/json',
         description: 'set(), get() and append() match header names case-insensitively without duplicates'
      );

      // @ Direct `$fields` mutation with a different case is still swept by `set()`
      $Header->fields['Content-Type'] = 'stale/type';
      $Header->set('CONTENT-TYPE', 'text/html');
      yield assert(
         assertion: substr_count(strtolower($Header->build()), 'content-type:') === 1
            && $Header->get('content-type') === 'text/html',
         description: 'set() sweeps differently-cased direct writes to $fields even when canonical key exists'
      );

      $Header->fields['content-type'] = 'orphan/direct';
      $Header->remove('CONTENT-TYPE');
      yield assert(
         assertion: $Header->get('content-type') === null
            && $Header->get('Content-Type') === null
            && isSet($Header->fields['content-type']) === false,
         description: 'remove() deletes fields regardless of spelling case including direct $fields writes'
      );

      // @ Request with mixed-case Content-type / lowercase content-length never emits duplicates
      $Request = new Request;
      $Request('POST', '/items', ['content-length' => '999', 'Content-type' => 'application/octet-stream'], 'hello');
      $reqRaw = $Request->Header->build();
      yield assert(
         assertion: substr_count(strtolower($reqRaw), 'content-length:') === 1
            && substr_count(strtolower($reqRaw), 'content-type:') === 1
            && $Request->Header->get('Content-Length') === '5'
            && $Request->Header->get('Content-Type') === 'application/octet-stream',
         description: 'Request never emits duplicate Content-Length or Content-Type alongside differently-cased caller headers'
      );

      // @ Validation rejects trailing LF in header names (PCRE \z) and C0/NUL CTLs in values
      $badName = false;
      try {
         $Header->set("X-Foo\n", 'bar');
      }
      catch (InvalidArgumentException) {
         $badName = true;
      }
      $badVal = false;
      try {
         $Header->set('X-Foo', "a\x00b");
      }
      catch (InvalidArgumentException) {
         $badVal = true;
      }
      yield assert(
         assertion: $badName && $badVal,
         description: 'Header::validate() rejects trailing LF in field names and NUL/C0 controls in field values'
      );

      // @ R2-F2: Same-count direct `$fields` mutations (replace, duplicate, array overwrite, restore-equal-count)
      //   reconcile cleanly across get(), set(), append(), remove() and build(), while var_dump() still redacts secrets
      $H1 = new Header;
      $H1->set('X-Old', '1');
      unset($H1->fields['X-Old']);
      $H1->fields['content-length'] = '999';
      $h1Before = $H1->get('Content-Length');
      $H1->set('Content-Length', '5');
      $h1ClCount = substr_count(strtolower($H1->build()), 'content-length:');
      $H1->remove('Content-Length');

      $H2 = new Header;
      $H2->set('Content-Type', 'text/plain');
      $H2->set('X-Temp', '1');
      unset($H2->fields['X-Temp']);
      $H2->fields['content-type'] = 'stale/type';
      $H2->set('CONTENT-TYPE', 'text/html');
      $h2CtCount = substr_count(strtolower($H2->build()), 'content-type:');
      $H2->remove('CONTENT-TYPE');

      $H3 = new Header;
      $H3->set('Host', 'a.com');
      $H3->set('User-Agent', 'x');
      $H3->fields = ['content-length' => '999', 'host' => 'b.com'];
      $h3Got = $H3->get('Content-Length');
      $H3->set('Content-Length', '5');
      $h3ClCount = substr_count(strtolower($H3->build()), 'content-length:');

      $H4 = new Header;
      $H4->fields['content-type'] = 'a';
      $H4->set('X-Other', '1');
      unset($H4->fields['X-Other']);
      $h4Got = $H4->get('Content-Type');
      $H4->append('Content-Type', 'b');
      $h4Count = count($H4->fields);

      // Held reference mutated after a clean read still reconciles cleanly via CoW $snapshot
      $ref = &$H4->fields;
      $H4->get('Content-Type');
      $ref['x-held'] = 'ok';
      unset($ref);
      $h4Held = $H4->get('X-HELD');

      $HSec = new Header;
      $HSec->set('Authorization', 'Bearer R2_SECRET_TOKEN');
      $HSec->set('Accept', 'application/json');
      ob_start();
      var_dump($HSec);
      $secDump = (string) ob_get_clean();

      yield assert(
         assertion: $h1Before === '999'
            && $h1ClCount === 1
            && $H1->get('content-length') === null
            && $H1->fields === []
            && $h2CtCount === 1
            && $H2->fields === []
            && $h3Got === '999'
            && $h3ClCount === 1
            && $h4Got === 'a'
            && $h4Count === 1
            && $h4Held === 'ok'
            && str_contains($secDump, 'R2_SECRET_TOKEN') === false
            && str_contains($secDump, 'application/json'),
         description: 'R2-F2: same-count direct $fields mutations (including held references) reconcile cleanly and var_dump() redacts secret headers on $fields and $snapshot'
      );
   }
);
