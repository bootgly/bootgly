<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\ArrayAny;


use function assert;
use function fclose;
use function fopen;
use InvalidArgumentException;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Joins;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;


return new Test(
   description: 'Database: SQL builder compiles Operators::Any and Operators::NotAny across dialects and guards invalid inputs',
   test: function () {
      $refuse = static function (callable $Call): string {
         try {
            $Call();
         }
         catch (InvalidArgumentException $Exception) {
            return $Exception->getMessage();
         }

         return '';
      };

      $from = static fn (object $Dialect = new PostgreSQL): Builder => new Builder($Dialect)->table(new Identifier('items'));
      $Id = new Identifier('id');
      $Tag = new Identifier('tag');
      $Codegen = new Expression("inputs->>'codegen'");
      $TrimHash = new Expression('trim(render_hash)');

      // # Non-empty Any & NotAny across PostgreSQL, MySQL, SQLite (including sparse keys & Expression LHS)
      $Chain = $from()
         ->select($Id)
         ->filter($Id, Operators::Any, [2 => 10, 5 => 20, 9 => 30])
         ->filter($Tag, Operators::NotAny, ['draft', 'archived'])
         ->filter($Codegen, Operators::Any, ['php', 'rust'])
         ->filter($TrimHash, Operators::NotAny, ['abc']);

      $Pg = $Chain->compile();
      $My = $Chain->compile(new MySQL);
      $Sq = $Chain->compile(new SQLite);

      yield assert(
         assertion: $Pg->SQL === 'SELECT "id" FROM "items"'
               . ' WHERE "id" = ANY($1)'
               . ' AND NOT ("tag" = ANY($2))'
               . ' AND inputs->>\'codegen\' = ANY($3)'
               . ' AND NOT (trim(render_hash) = ANY($4))'
            && $Pg->parameters === [[10, 20, 30], ['draft', 'archived'], ['php', 'rust'], ['abc']],
         description: 'PostgreSQL binds each Any/NotAny list as one normalized array parameter'
      );

      yield assert(
         assertion: $My->SQL === 'SELECT `id` FROM `items`'
               . ' WHERE `id` IN (?, ?, ?)'
               . ' AND `tag` NOT IN (?, ?)'
               . ' AND inputs->>\'codegen\' IN (?, ?)'
               . ' AND trim(render_hash) NOT IN (?)'
            && $My->parameters === [10, 20, 30, 'draft', 'archived', 'php', 'rust', 'abc']
            && $Sq->SQL === 'SELECT "id" FROM "items"'
               . ' WHERE "id" IN (?1, ?2, ?3)'
               . ' AND "tag" NOT IN (?4, ?5)'
               . ' AND inputs->>\'codegen\' IN (?6, ?7)'
               . ' AND trim(render_hash) NOT IN (?8)'
            && $Sq->parameters === [10, 20, 30, 'draft', 'archived', 'php', 'rust', 'abc'],
         description: 'MySQL and SQLite expand non-empty Any/NotAny to IN / NOT IN with positional parameters'
      );

      // # Empty array [] — single {} parameter on PostgreSQL, constant 1 = 0 / 1 = 1 with zero params on MySQL & SQLite
      $EmptyChain = $from()
         ->select($Id)
         ->filter($Id, Operators::Any, [])
         ->filter($Tag, Operators::NotAny, []);

      $PgEmpty = $EmptyChain->compile();
      $MyEmpty = $EmptyChain->compile(new MySQL);
      $SqEmpty = $EmptyChain->compile(new SQLite);

      yield assert(
         assertion: $PgEmpty->SQL === 'SELECT "id" FROM "items" WHERE "id" = ANY($1) AND NOT ("tag" = ANY($2))'
            && $PgEmpty->parameters === [[], []]
            && $MyEmpty->SQL === 'SELECT `id` FROM `items` WHERE 1 = 0 AND 1 = 1'
            && $MyEmpty->parameters === []
            && $SqEmpty->SQL === 'SELECT "id" FROM "items" WHERE 1 = 0 AND 1 = 1'
            && $SqEmpty->parameters === [],
         description: 'Empty array binds [] on PostgreSQL and folds to 1 = 0 / 1 = 1 with zero parameters on MySQL and SQLite'
      );

      // # Bound Expression on LHS — must bind before RHS when emitted, and leak ZERO orphan params when folded to 1 = 0 / 1 = 1!
      $BoundLhs = new Expression('COALESCE(tag, ?)', ['default']);
      $BoundNonEmpty = $from()->select($Id)->filter($BoundLhs, Operators::Any, ['a', 'b']);
      $BoundEmpty = $from()->select($Id)->filter($BoundLhs, Operators::Any, [])->filter($Id, Operators::Equal, 9);
      $BoundNotEmpty = $from()->select($Id)->filter($BoundLhs, Operators::NotAny, [])->filter($Id, Operators::Equal, 9);

      yield assert(
         assertion: $BoundNonEmpty->compile()->SQL === 'SELECT "id" FROM "items" WHERE COALESCE(tag, $1) = ANY($2)'
            && $BoundNonEmpty->compile()->parameters === ['default', ['a', 'b']]
            && $BoundNonEmpty->compile(new MySQL)->SQL === 'SELECT `id` FROM `items` WHERE COALESCE(tag, ?) IN (?, ?)'
            && $BoundNonEmpty->compile(new MySQL)->parameters === ['default', 'a', 'b']
            && $BoundEmpty->compile()->SQL === 'SELECT "id" FROM "items" WHERE COALESCE(tag, $1) = ANY($2) AND "id" = $3'
            && $BoundEmpty->compile()->parameters === ['default', [], 9]
            && $BoundEmpty->compile(new MySQL)->SQL === 'SELECT `id` FROM `items` WHERE 1 = 0 AND `id` = ?'
            && $BoundEmpty->compile(new MySQL)->parameters === [9]
            && $BoundEmpty->compile(new SQLite)->SQL === 'SELECT "id" FROM "items" WHERE 1 = 0 AND "id" = ?1'
            && $BoundEmpty->compile(new SQLite)->parameters === [9]
            && $BoundNotEmpty->compile(new MySQL)->SQL === 'SELECT `id` FROM `items` WHERE 1 = 1 AND `id` = ?'
            && $BoundNotEmpty->compile(new MySQL)->parameters === [9]
            && $BoundNotEmpty->compile(new SQLite)->SQL === 'SELECT "id" FROM "items" WHERE 1 = 1 AND "id" = ?1'
            && $BoundNotEmpty->compile(new SQLite)->parameters === [9],
         description: 'Bound Expression LHS binds in order and never leaks orphan parameters when MySQL/SQLite fold empty list'
      );

      // @ Malformed bound LHS Expression still fails closed when MySQL/SQLite fold [] to 1 = 0 / 1 = 1 (`R1-04`)
      $TooFewValues = new Expression('COALESCE(tag, ?, ?)', ['one']);
      $TooManyValues = new Expression('COALESCE(tag, ?)', ['one', 'two']);
      $NumberedMark = new Expression('COALESCE(tag, ?1)', ['one']);
      $LiteralMark = new Expression('tag ?? ?', ['one']);
      $UnboundMark = new Expression("data ? 'key'");

      foreach ([Operators::Any, Operators::NotAny] as $Op) {
         foreach ([new PostgreSQL, new MySQL, new SQLite] as $Dialect) {
            yield assert(
               assertion: $refuse(static fn () => $from($Dialect)->filter($TooFewValues, $Op, [])->compile())
                     === 'SQL expression marks 2 value(s) with ?, 1 given.'
                  && $refuse(static fn () => $from($Dialect)->filter($TooManyValues, $Op, [])->compile())
                     === 'SQL expression marks 1 value(s) with ?, 2 given.'
                  && $refuse(static fn () => $from($Dialect)->filter($NumberedMark, $Op, [])->compile())
                     === 'SQL expression marks have no number: write ? instead of ?1.',
               description: "Malformed bound LHS Expression fails closed for {$Op->name} [] on " . $Dialect::class
            );
         }

         yield assert(
            assertion: $refuse(static fn () => $from(new MySQL)->filter($LiteralMark, $Op, [])->compile())
                  === 'SQL dialect reads every bare ? as a placeholder: ?? cannot write one.'
               && $refuse(static fn () => $from(new SQLite)->filter($LiteralMark, $Op, [])->compile())
                  === 'SQL dialect reads every bare ? as a placeholder: ?? cannot write one.'
               && $from(new PostgreSQL)->filter($LiteralMark, $Op, [])->compile()->parameters === ['one', []]
               && $from(new MySQL)->filter($UnboundMark, $Op, [])->compile()->parameters === []
               && $from(new SQLite)->filter($UnboundMark, $Op, [])->compile()->parameters === [],
            description: "Folded {$Op->name} [] enforces ?? dialect rules on bound LHS while leaving unbound Expression untouched"
         );
      }

      // # Inside nest(), having() (including aliased expression on MySQL) and join() ON closure
      $LowerTag = new Expression('LOWER(tag)');
      $Composed = $from()
         ->select($LowerTag)
         ->alias($LowerTag, new Identifier('lt'))
         ->join(new Identifier('refs'), static function (Builder $On): void {
            $On
               ->filter(new Identifier('refs.item_id'), Operators::Equal, new Identifier('items.id'))
               ->filter(new Identifier('refs.kind'), Operators::Any, ['a', 'b']);
         }, Join: Joins::Left)
         ->nest(static function (Builder $Group) use ($Tag): void {
            $Group
               ->filter($Tag, Operators::Any, ['x'])
               ->or
               ->filter($Tag, Operators::NotAny, ['y']);
         })
         ->group($LowerTag)
         ->having($LowerTag, Operators::Any, ['alpha']);

      yield assert(
         assertion: $Composed->compile()->SQL === 'SELECT LOWER(tag) AS "lt" FROM "items"'
               . ' LEFT JOIN "refs" ON "refs"."item_id" = "items"."id" AND "refs"."kind" = ANY($1)'
               . ' WHERE ("tag" = ANY($2) OR NOT ("tag" = ANY($3)))'
               . ' GROUP BY "lt" HAVING LOWER(tag) = ANY($4)'
            && $Composed->compile()->parameters === [['a', 'b'], ['x'], ['y'], ['alpha']]
            && $Composed->compile(new MySQL)->SQL === 'SELECT LOWER(tag) AS `lt` FROM `items`'
               . ' LEFT JOIN `refs` ON `refs`.`item_id` = `items`.`id` AND `refs`.`kind` IN (?, ?)'
               . ' WHERE (`tag` IN (?) OR `tag` NOT IN (?))'
               . ' GROUP BY `lt` HAVING `lt` IN (?)'
            && $Composed->compile(new MySQL)->parameters === ['a', 'b', 'x', 'y', 'alpha'],
         description: 'Any and NotAny compose inside JOIN ON closures, nest() and HAVING (honouring MySQL alias)'
      );

      // # Falsy values in NotAny & null in Any are accepted
      yield assert(
         assertion: $from()->filter($Tag, Operators::NotAny, [0, '', false, 0.0])->compile()->parameters === [[0, '', false, 0.0]]
            && $from()->filter($Tag, Operators::Any, ['a', null])->compile()->parameters === [['a', null]],
         description: 'NotAny admits falsy non-null values and Any admits null elements'
      );

      // # Fail-closed validation
      $open = fopen('php://memory', 'r+');
      $closed = fopen('php://memory', 'r+');
      if ($closed !== false) {
         fclose($closed);
      }
      $Sub = $from()->select($Id);
      $Compiled = $Sub->compile();

      try {
         foreach ([Operators::Any, Operators::NotAny] as $Op) {
            yield assert(
               assertion: $refuse(static fn () => $from()->filter($Id, $Op, null)) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, 42)) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, 'a')) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, $Sub)) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, $Compiled)) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, new Expression('ARRAY[1]'))) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, [[1]])) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, [new stdClass])) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, [$Sub])) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, [$Compiled])) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, [new Expression('1')])) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, [new Identifier('a')])) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, [$open])) !== ''
                  && $refuse(static fn () => $from()->filter($Id, $Op, [$closed])) !== ''
                  && $refuse(static fn () => $from()->join(new Identifier('refs'), $Id, $Op, $Id)) !== '',
               description: "Operators::{$Op->name} refuses non-arrays, nested arrays, objects, resources and 2-column join()"
            );
         }

         yield assert(
            assertion: $refuse(static fn () => $from()->filter($Tag, Operators::NotAny, [null])) !== ''
               && $refuse(static fn () => $from()->filter($Tag, Operators::NotAny, ['a', null])) !== ''
               && $refuse(static fn () => $from()->filter($Tag, Operators::NotAny, [2 => 'a', 7 => null])) !== '',
            description: 'Operators::NotAny refuses null elements at any position'
         );
      }
      finally {
         if ($open !== false) {
            fclose($open);
         }
      }
   }
);
