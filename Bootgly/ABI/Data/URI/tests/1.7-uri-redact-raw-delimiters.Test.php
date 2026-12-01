<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\URI\Tests;


use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use function assert;
use function hrtime;
use function ini_get;
use function ini_set;
use function json_encode;
use function sprintf;
use function str_contains;
use function str_repeat;
use function strlen;

use Bootgly\ABI\Data\URI;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * `URI::redact()` drops a userinfo whose password holds a raw `/`, `?` or
 * `#` — its `@` lies past the first `/` — when what is left of the authority
 * cannot be `host[:port]`: up to the last `@` before a white space, a quote
 * or the next `://`. A `host[:port]` keeps every `@` past its first `/`, and
 * the pass stays linear and PCRE-free.
 */

return new Test(
   description: 'URI::redact() drops a password with a raw `/`, `?` or `#`, and keeps a host[:port] URL as is',
   test: function () {
      // ! A mismatch as the failure message shows it
      $Show = static fn (string $value): string => (string) json_encode(
         $value,
         JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
      );
      $Compare = static function (array $rows) use ($Show): string {
         $mismatches = '';
         foreach ($rows as $input => $expected) {
            $input = (string) $input;
            $redacted = URI::redact($input);
            if ($redacted !== $expected) {
               $mismatches .= sprintf(' | %s → %s (expected %s)', $Show($input), $Show($redacted), $Show($expected));
            }
         }

         return $mismatches;
      };

      // # A raw `/`, `?` or `#` in the password
      $mismatches = $Compare([
         'https://user:SYNTH/PW@host.invalid/x' => 'https://host.invalid/x',
         'redis://:SYNTH/PW/x@cache.invalid:6379/0' => 'redis://cache.invalid:6379/0',
         'failed to dial https://deploy:SYNTH/TOK@git.invalid/repo.git (bad port)'
            => 'failed to dial https://git.invalid/repo.git (bad port)',
         'https://user:SYNTH?PW/x@host.invalid/x' => 'https://host.invalid/x',
         'https://user:SYNTH#PW/x@host.invalid/x' => 'https://host.invalid/x',
         'https://user:/SYNTHPW@host.invalid/x' => 'https://host.invalid/x',
         'https://user:SYNTH/P/W@host.invalid/x' => 'https://host.invalid/x',
         // ! Digits that are no port: letters after them, more than 5 of them, or no host before them
         'https://user:12SYNTH/PW@host.invalid/x' => 'https://host.invalid/x',
         'https://user:1234567/SYNTHPW@host.invalid/x' => 'https://host.invalid/x',
         'redis://:6379/SYNTHPW@cache.invalid/0' => 'redis://cache.invalid/0',
         // ! A raw `@` before the `:` — what follows it is no host either
         'https://us@er:SYNTH/PW@host.invalid/x' => 'https://host.invalid/x',
      ]);
      yield assert(
         assertion: $mismatches === '',
         description: "A password with a raw `/`, `?` or `#` goes whole, up to the `@` past the `/`{$mismatches}"
      );

      // # Where the URL ends: a quote, a white space, the next `://`
      $mismatches = $Compare([
         "fatal: unable to access 'https://user:SYNTH/PW@host.invalid/o/r/': URL rejected"
            => "fatal: unable to access 'https://host.invalid/o/r/': URL rejected",
         '"https://user:SYNTH/PW@host.invalid/x" and "ops@example.invalid"'
            => '"https://host.invalid/x" and "ops@example.invalid"',
         '`https://user:SYNTH/PW@host.invalid/x`' => '`https://host.invalid/x`',
         "https://user:SYNTH/PW@a.invalid/x\nhttps://user:SYNTH/PW@b.invalid/y"
            => "https://a.invalid/x\nhttps://b.invalid/y",
         'https://user:SYNTH/PW@host.invalid/https://SYNTHTOK@x.invalid/'
            => 'https://host.invalid/https://x.invalid/',
         // ! The `@` of another word is never taken
         'see https://docs.invalid:port/x, then mail ops@example.invalid'
            => 'see https://docs.invalid:port/x, then mail ops@example.invalid',
      ]);
      yield assert(
         assertion: $mismatches === '',
         description: "The userinfo stops at the last `@` before a quote, a white space or the next `://`{$mismatches}"
      );

      // # A `host[:port]` keeps every `@` past its first `/`
      $mismatches = $Compare([
         'https://host.invalid:8443/o/r@v1' => 'https://host.invalid:8443/o/r@v1',
         'https://host.invalid:8443/a/b?u=x@y' => 'https://host.invalid:8443/a/b?u=x@y',
         'https://host.invalid?next=/a@b' => 'https://host.invalid?next=/a@b',
         'https://host.invalid:8443?next=/a@b' => 'https://host.invalid:8443?next=/a@b',
         'https://host.invalid#top/a@b' => 'https://host.invalid#top/a@b',
         'https://host.invalid?a:b/c@d' => 'https://host.invalid?a:b/c@d',
         'https://[::1]:8443/a@b' => 'https://[::1]:8443/a@b',
         'https://[2001:db8::1]/a@b' => 'https://[2001:db8::1]/a@b',
         'http://127.0.0.1:8080/users/@me' => 'http://127.0.0.1:8080/users/@me',
         'GET https://api.invalid:443/v1/users/someone@example.invalid 200'
            => 'GET https://api.invalid:443/v1/users/someone@example.invalid 200',
         'https://h1.invalid/a https://h2.invalid:80/b@c' => 'https://h1.invalid/a https://h2.invalid:80/b@c',
         // ! ...and only its own userinfo goes
         'https://user:SYNTHPW@host.invalid:8443/a@b' => 'https://host.invalid:8443/a@b',
         'https://user:SYNTHPW@[::1]:8443/a@b' => 'https://[::1]:8443/a@b',
      ]);
      yield assert(
         assertion: $mismatches === '',
         description: "A `host[:port]` URL keeps every `@` of its path, query and fragment{$mismatches}"
      );

      // # The safe side: an empty port, or one of more than 5 digits, is no port
      $mismatches = $Compare([
         'https://host.invalid:/a@b' => 'https://b',
         'https://host.invalid:123456/a@b' => 'https://b',
      ]);
      yield assert(
         assertion: $mismatches === '',
         description: "Past the `/`, the `@` goes too when the port is empty or longer than 5 digits{$mismatches}"
      );

      // # No PCRE: a starved regex engine changes nothing
      $JIT = ini_get('pcre.jit');
      $limit = ini_get('pcre.backtrack_limit');
      $set = ini_set('pcre.jit', '0') !== false && ini_set('pcre.backtrack_limit', '100') !== false;
      try {
         $redacted = URI::redact(str_repeat('x', 4096) . ' https://user:SYNTH/PW@host.invalid/x');
      }
      finally {
         ini_set('pcre.jit', (string) $JIT);
         ini_set('pcre.backtrack_limit', (string) $limit);
      }
      yield assert(
         assertion: $set === true
            && str_contains($redacted, 'SYNTH') === false
            && $redacted === str_repeat('x', 4096) . ' https://host.invalid/x',
         description: 'With pcre.jit off and a backtrack limit of 100, a password with a raw `/` still goes'
      );

      // # Linear: a hostile 64 KiB text costs milliseconds
      $texts = [
         '9362 openings that search on and find no `@`' => [str_repeat('x://:a/', 9362) . ' @', null],
         '10922 openings with no `:`' => [str_repeat('x://a/', 10922) . '@', null],
         '6553 words that search on' => [str_repeat('x://u:p/a ', 6553) . '@', null],
         'one search over 64 KiB' => ['https://:a/' . str_repeat('b/', 32768) . '@h', 'https://h'],
         'an authority of 65536 `:`' => ['https://' . str_repeat(':', 65536) . '/@h', 'https://h'],
      ];
      foreach ($texts as $shape => [$text, $expected]) {
         $started = hrtime(true);
         $redacted = URI::redact($text);
         $elapsed = (hrtime(true) - $started) / 1e6;

         yield assert(
            assertion: $redacted === ($expected ?? $text) && $elapsed < 250,
            description: sprintf('%s (%d bytes) redacted in %.1f ms', $shape, strlen($text), $elapsed)
         );
      }
   }
);
