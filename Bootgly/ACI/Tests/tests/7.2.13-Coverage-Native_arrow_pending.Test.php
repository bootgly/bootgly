<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Coverage\Drivers\Native;
use Bootgly\ACI\Tests\Coverage\Drivers\Native\Compiler;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Coverage/Native: an arrow function leaves no block kind pending',
   test: new Assertions(Case: function (): Generator
   {
      /**
       * Reports the ParseError of a source, or '' when it parses.
       *
       * `token_get_all()` alone is a lexer and accepts a hit marker in places
       * PHP will not, so the real parser is what decides here.
       */
      $parsing = static function (string $source): string {
         try {
            token_get_all($source, TOKEN_PARSE);

            return '';
         }
         catch (ParseError $Error) {
            return $Error->getMessage();
         }
      };

      $compile = static function (string $source): string {
         $lines = [];

         return Compiler::compile($source, '/probe.php', $lines);
      };

      // @@ The shape from `CLI/Terminal/Input/Lines.php`: a hook whose getter
      //    carries an arrow function, followed by a second hook. `fn` owns no
      //    `{`, so the pending BODY it used to arm was consumed by the NEXT
      //    hook list, which became an injectable body.
      $shape = <<<'PHP'
      <?php
      class Probe
      {
         public array $Lines = [];

         public array $lines {
            get => array_map(static fn (object $Line): string => $Line->value, $this->Lines);
         }
         public string $value {
            get => implode("\n", $this->lines);
         }
      }
      PHP;

      yield new Assertion(
         description: 'A hook list after an arrow function still compiles to parseable PHP'
      )
         ->assert(
            actual: $parsing($compile($shape)),
            expected: ''
         );

      // @@ Controls — everything the pending flag exists to do must keep working
      $body = <<<'PHP'
      <?php
      class Probe
      {
         public function run (): int
         {
            $value = 1;

            return $value;
         }
      }
      PHP;
      $compiled = $compile($body);

      yield new Assertion(
         description: 'A method body is still instrumented'
      )
         ->assert(
            actual: substr_count($compiled, 'Coverage::hit') >= 2,
            expected: true
         );

      $hook = <<<'PHP'
      <?php
      class Probe
      {
         public int $count {
            get => 1;
         }
      }
      PHP;
      $compiled = $compile($hook);

      yield new Assertion(
         description: 'A hook list is never anchored before `get`'
      )
         ->assert(
            actual: str_contains($compiled, "Coverage::hit('/probe.php',5); get"),
            expected: false
         );

      $hookBody = <<<'PHP'
      <?php
      class Probe
      {
         public int $count {
            get {
               $value = 1;

               return $value;
            }
         }
      }
      PHP;
      $compiled = $compile($hookBody);

      yield new Assertion(
         description: 'A hook with a real body is still instrumented inside it'
      )
         ->assert(
            actual: substr_count($compiled, 'Coverage::hit') >= 2,
            expected: true
         );

      $arrowMatch = <<<'PHP'
      <?php
      class Probe
      {
         public function run (): callable
         {
            return static fn (int $x): string => match ($x) { 1 => 'a', default => 'b' };
         }
         public int $count {
            get => 1;
         }
      }
      PHP;

      yield new Assertion(
         description: 'A `match` inside an arrow function still owns its own brace'
      )
         ->assert(
            actual: $parsing($compile($arrowMatch)),
            expected: ''
         );

      // @@ Group `use` statements (class, function, const, mixed) and consecutive
      //    trait adaptation blocks must never be instrumented, while closures
      //    using `use ($x)` (including after `{}` defaults), `::class`/`::match`/
      //    `::function` accessors, `T_CLOSE_TAG`, and statements after plain
      //    `use` keep being instrumented accurately.
      $groupUse = <<<'PHP'
      <?php
      namespace Probe;

      use Demo\Net\{Aliased, Endpoint as GroupedEP};
      use function Demo\Net\{first, second};
      use const Demo\Net\{ONE, TWO};
      use Demo\Mixed\{Alpha, function beta, const GAMMA};
      use Demo\Plain;

      class Sample
      {
         use TraitA { foo as bar; }
         use TraitB { baz as qux; }

         public function run (int $x): int
         {
            if ($x === Sample::class) {
               $y = 1;
            }
            $fn = static function () use ($x): int {
               return $x + 1;
            };

            return $fn();
         }
      }
      PHP;
      $groupLines = [];
      $compiledGroupUse = Compiler::compile($groupUse, '/probe.php', $groupLines);

      yield new Assertion(
         description: 'Group `use` (class/function/const/mixed) and consecutive trait adaptations compile to parseable PHP'
      )
         ->assert(
            actual: $parsing($compiledGroupUse),
            expected: ''
         );
      yield new Assertion(
         description: 'Exact executable lines for `if (... === Sample::class)` and closure `use ($x)` body are preserved'
      )
         ->assert(
            actual: array_keys($groupLines),
            expected: [17, 18, 20, 21, 24]
         );

      // @@ Plain `use` followed immediately by an executable block statement, and
      //    keyword-named static accessors (`::match`, `::function`) inside conditions.
      $afterPlainUse = <<<'PHP'
      <?php
      use Demo\Plain;
      if ($x) {
         $y = 1;
      }
      if (Foo::match($x)) {
         $y = 2;
      }
      if (Foo::function($x)) {
         $y = 3;
      }
      PHP;
      $afterPlainLines = [];
      $compiledAfterPlain = Compiler::compile($afterPlainUse, '/probe.php', $afterPlainLines);

      yield new Assertion(
         description: 'Statements after plain `use` and `::match`/`::function` conditions keep full body coverage'
      )
         ->assert(
            actual: [$parsing($compiledAfterPlain), array_keys($afterPlainLines)],
            expected: ['', [3, 4, 6, 7, 9, 10]]
         );

      // @@ Closure with `{}` inside default parameters (`new class {}` and PHP 8.5
      //    `static function () {}`) followed by `use ($x)` must keep closure body coverage.
      $closureDefault = <<<'PHP'
      <?php
      $fn1 = function (object $o = new class {}) use ($x): int {
         $y = $x + 1;
         return $y;
      };
      $fn2 = function (callable $c = static function (): int { return 1; }) use ($x): int {
         $z = $x + 2;
         return $z;
      };
      PHP;
      $closureDefaultLines = [];
      $compiledClosureDefault = Compiler::compile($closureDefault, '/probe.php', $closureDefaultLines);

      yield new Assertion(
         description: 'Closures with `{}` default parameters followed by `use ($x)` retain full body instrumentation'
      )
         ->assert(
            actual: [$parsing($compiledClosureDefault), array_keys($closureDefaultLines)],
            expected: ['', [2, 3, 4, 6, 7, 8]]
         );

      // @@ Implicit statement termination at `T_CLOSE_TAG` clears pending `use`
      //    skip state without injecting into `T_OPEN_TAG_WITH_ECHO`.
      $closeTagUse = <<<'PHP'
      <?php use Foo\Bar ?>
      <?php function f(): int {
         $y = 1;
         return $y;
      } ?>
      <?= $y ?>
      <?php use Foo\{A, B} ?>
      <?php use Bar\{X, Y};
      $top = 1;
      PHP;
      $closeTagLines = [];
      $compiledCloseTag = Compiler::compile($closeTagUse, '/probe.php', $closeTagLines);

      yield new Assertion(
         description: '`?>` clears pending `use` state while `<?=` stays uninstrumented and consecutive `?>` group uses parse'
      )
         ->assert(
            actual: [$parsing($compiledCloseTag), array_keys($closeTagLines)],
            expected: ['', [3, 4, 9]]
         );

      // @@ Consecutive trait adaptations in MODE_PARITY must not treat `default`
      //    inside the second trait block as a switch/label statement, and a
      //    following executable method must not flush a stale `$pendingLabel`.
      $traitParity = <<<'PHP'
      <?php
      class TraitProbe
      {
         use TraitA { foo as bar; }
         use TraitB { default as def; }
         public function run (): int
         {
            return 1;
         }
      }
      PHP;
      $traitLines = [];
      $traitSpans = [];
      $traitLabels = [];
      $traitDecls = [];
      $compiledTraitParity = Compiler::compile(
         $traitParity,
         '/probe.php',
         $traitLines,
         Native::MODE_PARITY,
         $traitSpans,
         $traitLabels,
         $traitDecls
      );

      yield new Assertion(
         description: 'Consecutive trait adaptation blocks stay inside SKIP in MODE_PARITY with zero spurious labels'
      )
         ->assert(
            actual: [$parsing($compiledTraitParity), array_keys($traitLines), $traitLabels],
            expected: ['', [8], []]
         );

      // @@ `Foo::function` inside an attribute before a property hook must not
      //    arm `$pending = BODY` (kills M3), and `)` must clear `$atStatementStart`
      //    for arrow functions and braceless control flow after `{}` defaults (kills M7).
      $attrAndParen = <<<'PHP'
      <?php
      class AttrHookProbe
      {
         #[Attr(Foo::function)]
         public int $p {
            get => 1;
         }
      }
      $fn = fn (object $o = new class {}) => 1;
      if (! new class {}) $a = 1; else $a = 2;
      PHP;
      $attrAndParenLines = [];
      $compiledAttrAndParen = Compiler::compile($attrAndParen, '/probe.php', $attrAndParenLines);

      yield new Assertion(
         description: '`::function` in attributes before hooks and `)` after `{}` defaults compile to valid PHP'
      )
         ->assert(
            actual: [$parsing($compiledAttrAndParen), array_keys($attrAndParenLines)],
            expected: ['', [9, 10]]
         );

      // @@ Alternative-syntax closers (`endswitch`, `endif`, `endforeach`) after
      //    `T_CLOSE_TAG` must never receive hit markers (CFX-06), while multi-line
      //    statements terminated by `T_CLOSE_TAG` seal their MODE_PARITY spans (M9).
      $altSyntax = <<<'PHP'
      <?php switch ($x): ?>
      <?php endswitch; ?>
      <?php if ($a): ?>
         <?php $b = 1
            + 2 ?>
      <?php else: ?>
         <?php $b = 3; ?>
      <?php endif; ?>
      <?php foreach ($xs as $v): ?>
         <?php $c = $v; ?>
      <?php endforeach; ?>
      PHP;
      $altLines = [];
      $altSpans = [];
      $altLabels = [];
      $altDecls = [];
      $compiledAlt = Compiler::compile(
         $altSyntax,
         '/probe.php',
         $altLines,
         Native::MODE_PARITY,
         $altSpans,
         $altLabels,
         $altDecls
      );

      yield new Assertion(
         description: 'Alternative-syntax closers after `T_CLOSE_TAG` parse cleanly without spurious hits and seal multi-line spans'
      )
         ->assert(
            actual: [
               $parsing($compiledAlt),
               array_keys($altLines),
               array_keys($altSpans[4] ?? []),
            ],
            expected: ['', [1, 3, 4, 5, 7, 9, 10], [4, 5]]
         );

      // ---

      // @@ The structural guard. Instrumenting the whole framework and parsing
      //    the result costs ~2 s, which is what makes it worth shipping: TCOV-1
      //    and TCOV-2 together broke 13 files under the native driver while the
      //    coverage suite stayed green, because its only validity check ran a
      //    lexer. This is the check that could not have missed them.
      $root = BOOTGLY_ROOT_DIR . 'Bootgly';
      $Files = new RecursiveIteratorIterator(
         new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
      );

      $checked = 0;
      $skipped = [];
      $broken = [];

      foreach ($Files as $File) {
         /** @var SplFileInfo $File */
         if ($File->isFile() === false || $File->getExtension() !== 'php') {
            continue;
         }

         $path = $File->getPathname();
         $source = (string) file_get_contents($path);
         $relative = substr($path, strlen($root) + 1);

         // ? A file that does not parse BEFORE instrumentation proves nothing
         //   about the compiler — the tree ships deliberately malformed
         //   fixtures. Counted, never silently dropped.
         if ($parsing($source) !== '') {
            $skipped[] = $relative;
            continue;
         }

         $checked++;

         foreach ([Native::MODE_STRICT, Native::MODE_PARITY] as $mode) {
            $lines = [];
            $reason = $parsing(Compiler::compile($source, $path, $lines, $mode));

            if ($reason !== '') {
               $broken[] = "{$relative} [{$mode}]: {$reason}";
            }
         }
      }

      yield new Assertion(
         description: 'Every framework file still parses after instrumentation, got: '
            . json_encode(array_slice($broken, 0, 5))
      )
         ->assert(
            actual: $broken,
            expected: []
         );
      yield new Assertion(
         description: 'The guard actually covered the tree, checked: ' . $checked
      )
         ->assert(
            actual: $checked > 2000,
            expected: true
         );
      yield new Assertion(
         description: 'Only the known malformed fixtures were skipped, got: '
            . json_encode($skipped)
      )
         ->assert(
            actual: count($skipped) <= 1,
            expected: true
         );
   })
);
