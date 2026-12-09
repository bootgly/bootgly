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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;


/**
 * A fresh `Request`, its `Header` and its `Body` start in one exact state.
 *
 * `Decoder_HTTP2::dispatch()` builds one Request per stream, so these classes
 * declare their start values instead of writing them in a constructor (a
 * write that repeats a declared default costs a typed-property store). Pinned:
 *
 * - (a) every slot the constructors used to write holds the same value: the
 *   Request's `base`, `Bodies`, `_fields`, `_files`, `hasFiles` and an arrival
 *   `time` stamped now; the Body's seven slots; the Header's `fields` (empty)
 *   and `built` (false, so a first read still builds);
 * - (b) a fresh Body equals one that `Body::reset()` scrubbed;
 * - (c) a Header no decoder defined reads as a cleared one — `raw === ''`,
 *   `length === 0` — and `Request->raw` reads without an Error; Body and
 *   Header leave no slot uninitialized but the lazily built `Cookies`.
 */
return new Test(
   description: 'A fresh Request, Header and Body hold their exact start values; a never-defined Header reads raw "" and length 0',
   test: new Assertions(Case: function (): Generator {
      // ! Private and protected slots, read without a setter or a hook
      $Read = static fn (object $Object, string $name): mixed
         => new ReflectionProperty($Object, $name)->getValue($Object);
      $Body = static fn (Body $Body): array => [
         'raw' => $Body->raw,
         'input' => $Body->input,
         'length' => $Body->length,
         'position' => $Body->position,
         'downloaded' => $Body->downloaded,
         'waiting' => $Body->waiting,
         'streaming' => $Body->streaming,
      ];
      $Uninitialized = static function (object $Object): array {
         $names = [];
         foreach (new ReflectionClass($Object)->getProperties() as $Property) {
            if ($Property->isStatic() === false && $Property->isVirtual() === false
               && $Property->isInitialized($Object) === false) {
               $names[] = $Property->name;
            }
         }

         return $names;
      };

      // # (a) The start values
      $before = time();
      $Request = new Request;
      $after = time();

      yield new Assertion(
         description: '(a) a fresh Request, Header and Body hold the values their constructors used to write'
      )
         ->expect([
            'Request' => [
               'base' => $Request->base,
               'Bodies' => $Read($Request, 'Bodies'),
               '_fields' => $Read($Request, '_fields'),
               '_files' => $Read($Request, '_files'),
               'hasFiles' => $Request->hasFiles,
               'time' => $Request->time >= $before && $Request->time <= $after,
            ],
            'Header' => [
               'fields' => $Read($Request->Header, 'fields'),
               'built' => $Read($Request->Header, 'built'),
            ],
            'Body' => $Body($Request->Body),
         ], Op::Identical, [
            'Request' => [
               'base' => '',
               'Bodies' => null,
               '_fields' => [],
               '_files' => [],
               'hasFiles' => false,
               'time' => true,
            ],
            'Header' => [
               'fields' => [],
               'built' => false,
            ],
            'Body' => [
               'raw' => '',
               'input' => null,
               'length' => null,
               'position' => null,
               'downloaded' => null,
               'waiting' => false,
               'streaming' => false,
            ],
         ])
         ->assert();

      // # (b) A fresh Body is a reset one
      $Scrubbed = new Body;
      $Scrubbed->raw = 'x=1';
      $Scrubbed->input = 'x=1';
      $Scrubbed->length = 3;
      $Scrubbed->position = 3;
      $Scrubbed->downloaded = 3;
      $Scrubbed->waiting = true;
      $Scrubbed->streaming = true;
      $Scrubbed->reset();

      yield new Assertion(
         description: '(b) a fresh Body equals one that reset() scrubbed'
      )
         ->expect($Body(new Body), Op::Identical, $Body($Scrubbed))
         ->assert();

      // # (c) A Header no decoder defined
      $reads = [];
      $Fresh = new Request;
      try {
         $reads['raw'] = $Fresh->raw;
      }
      catch (Error $Error) {
         $reads['raw'] = $Error::class;
      }
      $Header = new Header;
      $Cleared = new Header;
      $Cleared->define("host: example.com\r\n");
      $Cleared->clear();

      yield new Assertion(
         description: '(c) a never-defined Header reads raw "" and length 0, like a cleared one; Request->raw reads'
      )
         ->expect([
            'raw' => $Header->raw,
            'length' => $Header->length,
            'isset' => [isSet($Header->raw), isSet($Header->length)],
            'cleared' => [$Cleared->raw, $Cleared->length],
            'Request->Header' => [$Fresh->Header->raw, $Fresh->Header->length],
            'Request->raw' => $reads['raw'],
            'fields' => $Header->fields,
            'uninitialized' => [
               'Body' => $Uninitialized(new Body),
               'Header' => $Uninitialized($Header),
            ],
         ], Op::Identical, [
            'raw' => '',
            'length' => 0,
            'isset' => [true, true],
            'cleared' => ['', 0],
            'Request->Header' => ['', 0],
            'Request->raw' => "  \r\n\r\n",
            'fields' => [],
            'uninitialized' => [
               'Body' => [],
               'Header' => ['Cookies'],
            ],
         ])
         ->assert();
   })
);
