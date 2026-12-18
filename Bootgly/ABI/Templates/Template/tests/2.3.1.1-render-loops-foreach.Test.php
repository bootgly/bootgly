<?php

use Bootgly\ABI\Templates\Iterators;
use Bootgly\ABI\Templates\Template;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use function Bootgly\ABI\remove_recursively;


return new Test(
   description: 'It should render loops: foreach',
   test: function () {
      // @ Valid
      $Template = new Template(
         <<<'TEMPLATE'
         @foreach ($items as $index => $item):
            @>. $index;
         @foreach;
         TEMPLATE
      );
      $Template->render([
         'items' => ['a', 'b', 'c']
      ]);
      yield assert(
         assertion: $Template->output === <<<OUTPUT
         0
         1
         2\n
         OUTPUT,
         description: "Template: output does not match: \n`" . $Template->output . '`'
      );

      // @ Adjacent PHP directive before `@foreach` and nested `@foreach` must keep
      //   Iterators balanced (`$depth === 0`) across repeated renders
      $Adjacent = new Template(
         <<<'TEMPLATE'
         @if ($items):
         @foreach ($items as $item):
         @>. $item;
         @foreach;
         @if;
         TEMPLATE
      );
      $Adjacent->render(['items' => ['a', 'b']]);
      $Adjacent->render(['items' => ['a', 'b']]);
      yield assert(
         assertion: $Adjacent->output === "a\nb\n" && Iterators::$depth === 0,
         description: "Adjacent @if + @foreach leaked Iterators (depth=" . Iterators::$depth . "): \n`" . $Adjacent->output . '`'
      );

      $Nested = new Template(
         <<<'TEMPLATE'
         @foreach ($rows as $row):
         @foreach ($row as $cell):
         @> $cell;
         @foreach;
         @foreach;
         TEMPLATE
      );
      $Nested->render(['rows' => [['x', 'y'], ['z']]]);
      $Nested->render(['rows' => [['x', 'y'], ['z']]]);
      yield assert(
         assertion: $Nested->output === 'xyz' && Iterators::$depth === 0,
         description: "Nested @foreach leaked Iterators (depth=" . Iterators::$depth . "): \n`" . $Nested->output . '`'
      );

      // @ Quoted `); foreach (` inside iterable expression must still compile and balance
      $Quoted = new Template(
         <<<'TEMPLATE'
         @foreach ($map['a); foreach ('] as $item):
         @> $item;
         @foreach;
         TEMPLATE
      );
      $Quoted->render(['map' => ['a); foreach (' => ['1', '2']]]);
      yield assert(
         assertion: $Quoted->output === '12' && Iterators::$depth === 0,
         description: "Quoted iterable expression broke @foreach elision (depth=" . Iterators::$depth . "): \n`" . $Quoted->output . '`'
      );

      // @ Outer `@foreach` without `$@` that `@include`s a partial reading `$@->depth`
      //   must preserve Iterators so the partial sees depth 2
      $root = Temporaries::reserve('template-foreach-include');
      $savedPath = Template::$path;
      Template::$path = "{$root}/";
      try {
         file_put_contents(
            "{$root}/partial.template.php",
            "@foreach (\$inner as \$v):@> \$@->depth;@foreach;"
         );
         $Outer = new Template(
            <<<'TEMPLATE'
            @foreach ($outer as $row):
            @include partial;
            @foreach;
            TEMPLATE
         );
         $Outer->render(['outer' => [1], 'inner' => ['a']]);
         yield assert(
            assertion: trim($Outer->output) === '2' && Iterators::$depth === 0,
            description: "Included partial saw wrong \$@->depth (got `{$Outer->output}`, depth=" . Iterators::$depth . ')'
         );
      }
      finally {
         Template::$path = $savedPath;
         remove_recursively($root);
      }

      // @ Neutral
      // Escaped
      // ...

      // @ Invalid
      // ...
   }
);
