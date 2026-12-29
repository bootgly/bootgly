<?php

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\Conditions;


use function array_diff;
use function array_intersect;
use function array_keys;
use function assert;
use function json_encode;
use function str_contains;
use function str_ends_with;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Aggregates;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Locks;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;


return new Test(
   description: 'Database: SQL builder takes whole conditions, negated lists and refuses what it would drop',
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

      $from = static fn (): Builder => new Builder()->table(new Identifier('t'));
      $Id = new Identifier('id');
      $Dept = new Identifier('dept');

      // # Whole conditions
      $Query = $from()
         ->select($Dept)
         ->filter($Id, Operators::Greater, 1)
         ->or
         ->filter(new Expression('a = ? OR b = ?', [2, 3]))
         ->nest(static fn (Builder $Group) => $Group->filter(new Expression('EXISTS (SELECT 1)'))->or->filter(new Expression('c = ?', [4])))
         ->group($Dept)
         ->having(new Expression('COUNT(*) > ?', [5]))
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT "dept" FROM "t" WHERE "id" > $1 OR (a = $2 OR b = $3)'
            . ' AND ((EXISTS (SELECT 1)) OR (c = $4)) GROUP BY "dept" HAVING (COUNT(*) > $5)'
            && $Query->parameters === [1, 2, 3, 4, 5],
         description: 'An expression alone is a condition of its own in filter(), a group and having()'
      );

      yield assert(
         assertion: $refuse(static fn () => $from()->filter($Id)) !== ''
            && $refuse(static fn () => $from()->having($Id)) !== ''
            && $refuse(static fn () => $from()->filter(new Expression('a = 1'), null, 5)) !== '',
         description: 'Any other column still needs an operator, and a whole condition takes no value'
      );

      // # Negated lists
      foreach ([[0, 1], ['', 'a'], [false, 0.0]] as $values) {
         yield assert(
            assertion: $from()->filter($Id, Operators::NotIn, $values)->compile()->parameters === $values,
            description: 'A list of zero, an empty text or false holds no null: ' . json_encode($values)
         );
      }

      $Query = $from()
         ->filter($Id, Operators::NotIn, [1, 2])
         ->filter($Id, Operators::NotBetween, [3, 4])
         ->filter($Id, Operators::NotIn, $from()->select($Id)->filter($Id, Operators::Equal, 5))
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT * FROM "t" WHERE "id" NOT IN ($1, $2) AND "id" NOT BETWEEN $3 AND $4'
            . ' AND "id" NOT IN (SELECT "id" FROM "t" WHERE "id" = $5)'
            && $Query->parameters === [1, 2, 3, 4, 5],
         description: 'NotIn and NotBetween compile like their positive forms'
      );

      yield assert(
         assertion: $refuse(static fn () => $from()->filter($Id, Operators::NotIn, [1, null])) !== ''
            && $refuse(static fn () => $from()->filter($Id, Operators::NotIn, [])) !== ''
            && $refuse(static fn () => $from()->filter($Id, Operators::NotBetween, [1])) !== ''
            && $refuse(static fn () => $from()->filter($Id, Operators::In, [1, null])) === '',
         description: 'A null in a NOT IN list, an empty list and an incomplete range are refused'
      );

      // # A subquery where it does not fit
      $Sub = $from()->select($Id);
      $Compiled = $Sub->compile();

      foreach ([$Sub, $Compiled] as $Subquery) {
         yield assert(
            assertion: $refuse(static fn () => $from()->filter($Id, Operators::Equal, $Subquery)) !== ''
               && $refuse(static fn () => $from()->having($Id, Operators::Greater, $Subquery)) !== ''
               && $refuse(static fn () => $from()->filter($Id, Operators::In, [1, $Subquery])) !== ''
               && $refuse(static fn () => $from()->filter($Id, Operators::Between, [$Subquery, 1])) !== ''
               && $refuse(static fn () => $from()->insert()->set($Id, $Subquery)) !== '',
            description: 'A subquery is refused at the call by every operator but In and NotIn'
         );
      }

      yield assert(
         assertion: $refuse(static fn () => $from()->select($Id, $Compiled)) !== ''
            && $refuse(static fn () => $from()->group($Compiled)) !== ''
            && $refuse(static fn () => $from()->order(Orders::Asc, $Compiled)) !== ''
            && $refuse(static fn () => $from()->join($Compiled, $Id, Operators::Equal, $Id)) !== ''
            && $refuse(static fn () => $from()->upsert($Compiled)) !== '',
         description: 'A compiled query is refused as an identifier'
      );

      yield assert(
         assertion: new Builder(new MySQL)->table(new Identifier('t'))->filter($Id, Operators::In, $Sub)->compile()->SQL
            === 'SELECT * FROM `t` WHERE `id` IN (SELECT `id` FROM `t`)',
         description: 'A subquery built for another dialect is written in the one of the statement'
      );

      // # Aliases
      $Count = new Expression('COUNT(id)');
      $Query = $from()
         ->select($Dept, $Count)
         ->alias($Count, new Identifier('total'))
         ->alias($Dept, new Identifier('team'))
         ->alias($Id, new Identifier('unselected'))
         ->group($Dept, $Id)
         ->having($Count, Operators::Greater, 1)
         ->order(Orders::Asc, $Id)
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT "dept" AS "team", COUNT(id) AS "total" FROM "t" GROUP BY "team", "id"'
            . ' HAVING COUNT(id) > $1 ORDER BY "id" ASC',
         description: 'HAVING reads the aggregate, and an alias nobody selected names nothing'
      );

      // @ MySQL sees a computed column in HAVING by its alias alone.
      $Plain = new Expression('UPPER(dept)');
      $Bound = new Expression('COALESCE(dept, ?)', ['none']);
      $Free = new Expression('MAX(id)');
      $Having = $from()
         ->select($Plain, $Bound)
         ->alias($Plain, new Identifier('a'))
         ->alias($Bound, new Identifier('b'))
         ->alias($Free, new Identifier('c'))
         ->group($Plain, $Bound)
         ->having($Plain, Operators::Equal, 'X')
         ->having($Bound, Operators::Equal, 'Y')
         ->having($Free, Operators::Greater, 1);

      yield assert(
         assertion: $Having->compile(new MySQL)->SQL === 'SELECT UPPER(dept) AS `a`, COALESCE(dept, ?) AS `b` FROM `t` GROUP BY `a`, `b`'
               . ' HAVING `a` = ? AND `b` = ? AND MAX(id) > ?'
            && $Having->compile(new MySQL)->parameters === ['none', 'X', 'Y', 1]
            && $Having->compile()->SQL === 'SELECT UPPER(dept) AS "a", COALESCE(dept, $1) AS "b" FROM "t" GROUP BY "a", "b"'
               . ' HAVING UPPER(dept) = $2 AND COALESCE(dept, $1) = $3 AND MAX(id) > $4'
            && $Having->compile(new SQLite)->SQL === 'SELECT UPPER(dept) AS "a", COALESCE(dept, ?1) AS "b" FROM "t" GROUP BY "a", "b"'
               . ' HAVING UPPER(dept) = ?2 AND COALESCE(dept, ?1) = ?3 AND MAX(id) > ?4',
         description: 'HAVING names a selected expression by alias on MySQL and repeats it on the others'
      );

      // # Dropped calls are refused
      $Name = new Identifier('n');
      $calls = [
         'aggregate' => [Aggregates::Sum, $Id],
         'alias' => [$Id, $Name],
         'count' => [],
         'define' => [$Name, $Compiled],
         'delete' => [],
         'distinct' => [],
         'group' => [$Id],
         'having' => [$Id, Operators::Greater, 1],
         'insert' => [],
         'join' => [$Name, $Id, Operators::Equal, $Id],
         'limit' => [1],
         'lock' => [Locks::Update],
         'order' => [Orders::Asc, $Id],
         'output' => [$Id],
         'project' => [$Compiled, $Name],
         'reconcile' => [[]],
         'select' => [$Id],
         'set' => [$Id, 1],
         'skip' => [1],
         'table' => [$Name],
         'update' => [],
         'upsert' => [$Id],
      ];
      $fluent = [];

      foreach (new ReflectionClass(Builder::class)->getMethods(ReflectionMethod::IS_PUBLIC) as $Method) {
         if ((string) $Method->getReturnType() === 'static') {
            $fluent[] = $Method->name;
         }
      }

      yield assert(
         assertion: array_diff($fluent, array_keys($calls)) === array_intersect($fluent, ['exist', 'filter', 'match', 'nest']),
         description: 'Every fluent method but the filters is refused in a group: ' . json_encode($fluent)
      );

      foreach ($calls as $method => $arguments) {
         $message = $refuse(static fn () => $from()->nest(
            static fn (Builder $Group) => $Group->filter($Id, Operators::Equal, 1)->$method(...$arguments)
         ));

         yield assert(
            assertion: str_ends_with($message, ", not {$method}()."),
            description: "A group refuses {$method}() by name"
         );
      }

      foreach (['update', 'delete'] as $verb) {
         foreach (['join', 'having', 'order', 'limit', 'skip', 'group', 'lock'] as $method) {
            $arguments = match ($method) {
               'join' => [new Identifier('u'), $Id, Operators::Equal, $Id],
               'having' => [$Id, Operators::Greater, 1],
               'order' => [Orders::Asc, $Id],
               'limit', 'skip' => [1],
               'lock' => [Locks::Update],
               default => [$Id],
            };
            $message = $refuse(static fn () => $from()
               ->set($Id, 1)
               ->filter($Id, Operators::Equal, 1)
               ->$method(...$arguments)
               ->$verb()
               ->compile());

            yield assert(
               assertion: str_contains($message, "{$method}()"),
               description: "{$verb}() refuses {$method}() by name"
            );
         }
      }

      // # The compile caches
      foreach ([null, new MySQL] as $Dialect) {
         $Scope = $from()->select($Id)->filter($Id, Operators::Greater, 1);
         $Outers = [
            $from()->filter($Id, Operators::In, $Scope),
            $from()->nest(static fn (Builder $Group) => $Group->filter($Id, Operators::NotIn, $Scope)),
            new Builder()->table($Scope, new Identifier('s')),
            new Builder()->define(new Identifier('c'), $Scope)->table(new Identifier('c')),
         ];

         foreach ($Outers as $Outer) {
            $Outer->compile($Dialect);
         }

         $Scope->filter($Dept, Operators::Equal, 'x');

         foreach ($Outers as $Outer) {
            yield assert(
               assertion: $Outer->compile($Dialect)->parameters === [1, 'x'],
               description: 'A subquery refined after the first compilation reaches the next one'
            );
         }
      }
   }
);
