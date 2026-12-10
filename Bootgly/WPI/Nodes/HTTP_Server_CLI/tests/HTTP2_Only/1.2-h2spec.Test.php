<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'It should pass 146/146 of h2spec RFC 9113 + RFC 7541 in h2c-only mode (external tool)',
   test: new Assertions(Case: function (): Generator {
      // ? Locate the h2spec binary (PATH or ~/.local/bin) — skip when absent.
      $binary = trim((string) shell_exec('command -v h2spec 2>/dev/null'));
      if ($binary === '') {
         $home = (string) getenv('HOME');
         if ($home !== '' && file_exists("$home/.local/bin/h2spec")) {
            $binary = "$home/.local/bin/h2spec";
         }
      }
      if ($binary === '' || file_exists($binary) === false) {
         yield new Assertion(
            description: 'h2spec not installed — h2c-only conformance spec skipped',
         )
            ->expect(true)
            ->to->be(true)
            ->assert();
         return;
      }

      // @ Run the full suite (generic + http2 + hpack) against the live
      //   h2c-only server on 127.0.0.1:8109.
      $output = (string) shell_exec(
         escapeshellarg($binary) . ' -h 127.0.0.1 -p 8109 --timeout 3 2>&1'
      );

      $matched = preg_match(
         '/(\d+) tests, (\d+) passed, (\d+) skipped, (\d+) failed/',
         $output,
         $m
      );
      yield new Assertion(
         description: 'h2spec produced a summary line',
      )
         ->expect($matched === 1)
         ->to->be(true)
         ->assert();

      $total = (int) ($m[1] ?? 0);
      $passed = (int) ($m[2] ?? 0);
      $failed = (int) ($m[4] ?? 0);

      if ($matched !== 1 || $passed < 146 || $failed > 0) {
         fwrite(STDERR, "\n[h2spec h2c-only diagnostic]\n{$output}\n");
      }

      yield new Assertion(
         description: "h2spec h2c-only: all tests passed ({$passed}/{$total})",
      )
         ->expect($passed >= 146 && $passed === $total)
         ->to->be(true)
         ->assert();

      yield new Assertion(
         description: "h2spec h2c-only: 0 failed (got {$failed})",
      )
         ->expect($failed)
         ->to->be(0)
         ->assert();
   })
);
