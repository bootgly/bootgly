<?php

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\JoinsLocks;


use function assert;
use function str_contains;
use function str_ends_with;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Joins;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Locks;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Waits;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;


enum Tables: string
{
   case Column = 'posts.id';
   case Posts = 'posts';
   case Users = 'users';
}


return new Test(
   description: 'Database: SQL builder joins on a group of conditions and locks rows by dialect',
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

      $from = static fn (object $Dialect = new PostgreSQL): Builder => new Builder($Dialect)->table(Tables::Users);

      // # ON groups
      $Query = $from()
         ->alias(Tables::Posts, new Identifier('p'))
         ->select(new Expression('?', [0]))
         ->join(Tables::Posts, static function (Builder $On): void {
            $On
               ->filter(new Identifier('posts.owner'), Operators::Equal, new Identifier('users.id'))
               ->filter(new Identifier('posts.status'), Operators::Equal, 'live')
               ->nest(static fn (Builder $Group) => $Group
                  ->match(new Identifier('posts.title'), 'a', Matches::StartsWith)
                  ->or
                  ->filter(Tables::Column, Operators::In, [1, new Identifier('users.id')]));
         }, Join: Joins::Left)
         ->filter(new Identifier('users.id'), Operators::Greater, 9)
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT $1 FROM "users" LEFT JOIN "posts" AS "p" ON "p"."owner" = "users"."id"'
            . ' AND "p"."status" = $2 AND ("p"."title" LIKE $3 ESCAPE \'!\' OR "p"."id" IN ($4, "users"."id"))'
            . ' WHERE "users"."id" > $5'
            && $Query->parameters === [0, 'live', 'a%', 1, 9],
         description: 'An ON group reads identifiers and enums as columns and binds the rest, in text order'
      );

      $Query = $from()
         ->alias(Tables::Users, new Identifier('u'))
         ->join(Tables::Posts, static function (Builder $On): void {
            $On
               ->filter(new Identifier('posts.owner'), Operators::Equal, new Identifier('users.id'))
               ->filter(new Identifier('users.post'), Operators::Equal, Tables::Column)
               ->filter(new Identifier('posts.n'), Operators::Between, [new Identifier('users.a'), new Identifier('users.b')])
               ->filter(new Identifier('posts.n'), Operators::NotBetween, [7, Tables::Column]);
         })
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT * FROM "users" AS "u" JOIN "posts" ON "posts"."owner" = "u"."id"'
            . ' AND "u"."post" = "posts"."id" AND "posts"."n" BETWEEN "u"."a" AND "u"."b"'
            . ' AND "posts"."n" NOT BETWEEN $1 AND "posts"."id"'
            && $Query->parameters === [7],
         description: 'A column on the right side takes the alias of its table, and an enum is one, in a range too'
      );

      $Id = new Identifier('id');
      $Bound = new Expression('(?, ?)', [1, 2]);
      $Query = $from()->join(Tables::Posts, $Id, Operators::In, $Bound)->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT * FROM "users" JOIN "posts" ON "id" IN ($1, $2)' && $Query->parameters === [1, 2],
         description: 'In against an expression stays a valid comparison'
      );

      yield assert(
         assertion: $from()->join(Tables::Posts, $Id, Operators::NotIn, $Bound)->compile()->SQL
               === 'SELECT * FROM "users" JOIN "posts" ON "id" NOT IN ($1, $2)'
            && $from()->join(Tables::Posts, $Id, Operators::Between, new Expression('? AND ?', [1, 2]))->compile()->SQL
               === 'SELECT * FROM "users" JOIN "posts" ON "id" BETWEEN $1 AND $2'
            && $from()->join(Tables::Posts, $Id, Operators::NotBetween, new Expression('1 AND 2'))->compile()->SQL
               === 'SELECT * FROM "users" JOIN "posts" ON "id" NOT BETWEEN 1 AND 2',
         description: 'So do NotIn and the ranges'
      );

      foreach (Operators::cases() as $Operator) {
         $comparing = match ($Operator) {
            Operators::Distinct, Operators::Equal, Operators::Unequal, Operators::Greater,
            Operators::GreaterOrEqual, Operators::Less, Operators::LessOrEqual,
            Operators::NotDistinct => true,
            default => false,
         };

         yield assert(
            assertion: ($refuse(static fn () => $from()->join(Tables::Posts, $Id, $Operator, $Id)) === '') === $comparing,
            description: "join() of two columns with {$Operator->name}"
         );
      }

      $On = static fn (Builder $On) => $On->filter($Id, Operators::Equal, 1);

      yield assert(
         assertion: $refuse(static fn () => $from()->join(Tables::Posts, $Id)) !== ''
            && $refuse(static fn () => $from()->join(Tables::Posts, $Id, Operators::Equal)) !== ''
            && $refuse(static fn () => $from()->join(Tables::Posts, $On, Operators::Equal, $Id)) !== ''
            && $refuse(static fn () => $from()->join(Tables::Posts, $On, Operators::Equal)) !== ''
            && $refuse(static fn () => $from()->join(Tables::Posts, $On, Right: $Id)) !== ''
            && $refuse(static fn () => $from()->join(Tables::Posts, static function (): void {})) !== ''
            && $refuse(static fn () => $from()->join(Tables::Posts, static fn (Builder $On) => $On->filter($Id, Operators::Equal, 1)->limit(1))) !== ''
            && $refuse(static fn () => $from(new MySQL)->join(Tables::Posts, $On, Join: Joins::Full)) === 'SQL dialect does not support FULL JOIN.'
            && $refuse(static fn () => $from()->join(Tables::Posts, $On, Join: Joins::Full)->compile(new MySQL)) !== ''
            && $refuse(static fn () => $from(new SQLite)->join(Tables::Posts, $On, Join: Joins::Full)) === '',
         description: 'An incomplete join, an empty or a wrong group and a FULL JOIN on MySQL are refused'
      );

      // # Locks
      $lock = static fn (object $Dialect, Locks $Lock, null|Waits $Wait = null, array $Tables = []): string => $from($Dialect)
         ->alias(Tables::Users, new Identifier('u'))
         ->lock($Lock, $Wait, $Tables)
         ->compile()->SQL;

      yield assert(
         assertion: str_ends_with($lock(new PostgreSQL, Locks::Update), ' FOR UPDATE')
            && str_ends_with($lock(new PostgreSQL, Locks::NoKeyUpdate, Waits::Skip), ' FOR NO KEY UPDATE SKIP LOCKED')
            && str_ends_with($lock(new PostgreSQL, Locks::KeyShare, Waits::Never), ' FOR KEY SHARE NOWAIT')
            && str_ends_with(
               $lock(new PostgreSQL, Locks::Share, Waits::Skip, [Tables::Users, new Identifier('app.posts')]),
               ' FOR SHARE OF "u", "posts" SKIP LOCKED'
            )
            && str_ends_with($lock(new PostgreSQL, Locks::Update, null, [new Expression('app.posts')]), ' FOR UPDATE OF app.posts')
            && str_ends_with($lock(new MySQL, Locks::Update, Waits::Skip, [Tables::Users]), ' FOR UPDATE OF `u` SKIP LOCKED'),
         description: 'Strengths, modifiers and OF compile, with the alias or the bare name of each table'
      );

      yield assert(
         assertion: str_contains($refuse(static fn () => $lock(new MySQL, Locks::NoKeyUpdate)), 'FOR NO KEY UPDATE')
            && str_contains($refuse(static fn () => $lock(new MySQL, Locks::KeyShare)), 'FOR KEY SHARE')
            && $refuse(static fn () => $lock(new SQLite, Locks::Update)) === 'SQL dialect does not support row locks.'
            && $refuse(static fn () => $from()->lock(Locks::Update)->compile(new SQLite)) !== '',
         description: 'A lock the dialect lacks is refused by name, at the call and in a replay'
      );

      yield assert(
         assertion: $from()
            ->alias(Tables::Users, new Identifier('u'))
            ->lock(Locks::Update, Waits::Skip, [Tables::Users])
            ->compile(new MySQL)->SQL === 'SELECT * FROM `users` AS `u` FOR UPDATE OF `u` SKIP LOCKED',
         description: 'A replay into another dialect keeps what to wait for and the tables'
      );

      $capabilities = [
         //                     PostgreSQL, MySQL, SQLite
         'Alias' =>            [false,      true,  false],
         'ConflictCondition' => [true,      false, true],
         'ConflictConstraint' => [true,     false, false],
         'DistinctOn' =>       [true,       false, false],
         'FullJoin' =>         [true,       false, true],
         'KeyLock' =>          [true,       false, false],
         'Lock' =>             [true,       true,  false],
         'Output' =>           [true,       false, false],
         'Target' =>           [true,       false, true],
         'Untargeted' =>       [false,      true,  true],
         'Upsert' =>           [true,       true,  true],
      ];

      foreach (Capabilities::cases() as $Capability) {
         yield assert(
            assertion: [
               new PostgreSQL()->check($Capability),
               new MySQL()->check($Capability),
               new SQLite()->check($Capability),
            ] === $capabilities[$Capability->name],
            description: "The dialects that have {$Capability->name}"
         );
      }
   }
);
