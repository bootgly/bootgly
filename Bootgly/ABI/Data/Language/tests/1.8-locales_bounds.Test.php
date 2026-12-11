<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Language\Tests;


use function array_fill;
use function count;
use function hrtime;
use function implode;
use function memory_get_usage;
use function str_repeat;
use Generator;

use Bootgly\ABI\Data\Language\Locales;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * H-LANG-1 — `Locales::normalize()` and `Locales::chain()` must bound subtag
 * depth and byte length so a 16 KiB `a-a-...-a` tag cannot trigger O(k²)
 * memory allocation (~74 MiB) or CPU burn (~39 ms), while valid multi-subtag
 * BCP 47 tags up to 16 subtags remain accepted.
 */
return new Test(
   description: 'H-LANG-1: Locales::normalize() and Locales::chain() bound subtag depth and reject quadratic bombs',
   test: new Assertions(Case: function (): Generator {
      // @ Boundary: 16 subtags accepted; 17 subtags rejected in both normalize() and chain()
      $exact16 = implode('-', array_fill(0, 16, 'ab'));
      $over17 = implode('-', array_fill(0, 17, 'a'));
      $norm16 = Locales::normalize($exact16);
      $chain16 = Locales::chain($norm16);

      yield new Assertion(description: '16-subtag BCP 47 tag should normalize and chain to 16 entries')
         ->expect($norm16 !== '' && count($chain16) === 16 && $chain16[15] === 'ab')
         ->to->be(true)
         ->assert();

      yield new Assertion(description: '17-subtag tag (even short bytes) should normalize to empty')
         ->expect(Locales::normalize($over17))
         ->to->be('')
         ->assert();

      yield new Assertion(description: '17-subtag tag passed directly to chain() should return empty')
         ->expect(Locales::chain($over17))
         ->to->be([])
         ->assert();

      yield new Assertion(description: '144-byte single-subtag tag passed directly to chain() should return empty')
         ->expect(Locales::chain(str_repeat('a', 144)))
         ->to->be([])
         ->assert();

      // @ Realistic extended BCP 47 tag with script, region, variant and extension
      yield new Assertion(description: 'Extended BCP 47 tag should remain valid')
         ->expect(Locales::normalize('de-latn-de-1996-x-private'))
         ->to->be('de-Latn-DE-1996-x-private')
         ->assert();

      // @ Adversarial 8,000-subtag 16 KiB bomb: must reject in O(1) time and heap
      //   Warm up autoload / regex paths before timing to avoid cold-start jitter.
      Locales::normalize('en-US');
      Locales::chain('en-US');
      $bomb = str_repeat('a-', 7999) . 'a';
      $memBefore = memory_get_usage();
      $t0 = hrtime(true);
      $bombNorm = Locales::normalize($bomb);
      $bombChain = Locales::chain($bomb);
      $bombChoose = Locales::choose([$bomb, 'pt-BR'], ['en', 'pt-BR']);
      $elapsedMS = (hrtime(true) - $t0) / 1_000_000;
      $memDelta = memory_get_usage() - $memBefore;

      yield new Assertion(description: '8,000-subtag bomb should be rejected by normalize() and chain(), falling through in choose()')
         ->expect($bombNorm === '' && $bombChain === [] && $bombChoose === 'pt-BR')
         ->to->be(true)
         ->assert();

      yield new Assertion(description: '8,000-subtag bomb should finish in < 20 ms with < 1 MiB heap delta')
         ->expect($elapsedMS < 20.0 && $memDelta < 1_048_576)
         ->to->be(true)
         ->assert();

      // @ POSIX suffix after oversized prefix should also fail closed
      yield new Assertion(description: 'Oversized prefix with POSIX codeset suffix should normalize to empty')
         ->expect(Locales::normalize(str_repeat('a-', 100) . 'a.UTF-8'))
         ->to->be('')
         ->assert();
   })
);
