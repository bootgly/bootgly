<?php

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\Live;


use const PHP_INT_MAX;
use function array_column;
use function array_map;
use function array_values;
use function assert;
use function bin2hex;
use function count;
use function in_array;
use function json_encode;
use function random_bytes;
use Closure;
use Generator;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Joins;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Locks;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Waits;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;


/**
 * The same builder chains on one live engine: the rows are the same on every
 * one of them, or the dialect refuses the call.
 *
 * Its tables are temporary, so that runs on one database do not meet: the
 * facade needs a pool of one connection.
 *
 * @param SQL $Database
 * @param array<int,Capabilities> $Lacks What the engine does not have, as the caller knows it.
 * @param null|SQL $Rival A second session, where the engine locks rows.
 */
return static function (SQL $Database, array $Lacks, null|SQL $Rival = null): Generator {
   $can = static fn (Capabilities $Capability): bool => in_array($Capability, $Lacks, true) === false;
   $run = static function (string|Builder|Query $query) use ($Database): array {
      $Operation = $Database->await($Database->query($query));

      return array_map(array_values(...), $Operation->Result->rows ?? []);
   };
   $refuse = static function (Closure $Call): bool {
      try {
         $Call();
      }
      catch (InvalidArgumentException) {
         return true;
      }

      return false;
   };
   $users = 'v160_builder_users';
   $posts = 'v160_builder_posts';
   $flags = 'v160_builder_flags';
   $Users = new Identifier($users);
   $Posts = new Identifier($posts);
   $Flags = new Identifier($flags);
   $Id = new Identifier('id');
   $Dept = new Identifier('dept');
   $from = static fn (): Builder => $Database->table($Users);
   $Dialect = $Database->Dialect;
   $jobs = 'v160_builder_jobs_' . bin2hex(random_bytes(6));

   try {
      $run("CREATE TEMPORARY TABLE {$users} (id INTEGER PRIMARY KEY, name VARCHAR(40) UNIQUE, dept VARCHAR(20), hits INTEGER DEFAULT 0)");
      $run("CREATE TEMPORARY TABLE {$posts} (id INTEGER PRIMARY KEY, owner INTEGER, status VARCHAR(20), title VARCHAR(40))");
      $run("CREATE TEMPORARY TABLE {$flags} (user_id INTEGER PRIMARY KEY, kind VARCHAR(20), dept VARCHAR(20))");
      $run($from()->insert()
         ->set($Id, 1, 2, 3, 4)
         ->set(new Identifier('name'), 'Ada', 'Bob', 'Cy', 'Di')
         ->set($Dept, 'ops', 'ops', 'dev', null)
         ->set(new Identifier('hits'), 5, 6, 7, 8));
      $run($Database->table($Posts)->insert()
         ->set($Id, 10, 11, 12, 13)
         ->set(new Identifier('owner'), 1, 1, 2, 99)
         ->set(new Identifier('status'), 'live', 'draft', 'live', 'live')
         ->set(new Identifier('title'), 'a', 'b', 'c', 'd'));
      $run($Database->table($Flags)->insert()
         ->set(new Identifier('user_id'), 1, 2)
         ->set(new Identifier('kind'), 'vip', 'none')
         ->set($Dept, 'dev', null));

      // # Bound expressions
      $Team = new Expression('COALESCE(dept, ?)', ['none']);
      $rows = $run($from()
         ->select($Team)
         ->alias($Team, new Identifier('team'))
         ->count(new Identifier('members'))
         ->group($Team)
         ->having(new Expression('COUNT(*) >= ?', [1]))
         ->order(Orders::Asc, $Team));

      yield assert(
         assertion: $rows === [['dev', 1], ['none', 1], ['ops', 2]],
         description: 'A bound expression selects, groups, filters groups and orders: ' . json_encode($rows)
      );

      // # HAVING on a selected expression
      $Count = new Expression('COUNT(id)');
      $Upper = new Expression('UPPER(dept)');
      $Label = new Identifier('label');
      $rows = $run($from()
         ->select($Dept, $Count)
         ->alias($Count, new Identifier('total'))
         ->group($Dept)
         ->having($Count, Operators::Greater, 1));

      yield assert(assertion: $rows === [['ops', 2]], description: 'HAVING filters an aliased aggregate: ' . json_encode($rows));

      foreach ([[$Upper, 'OPS'], [$Team, 'ops']] as [$Expression, $value]) {
         $rows = $run($from()
            ->select($Expression)
            ->alias($Expression, $Label)
            ->count(new Identifier('members'))
            ->group($Expression)
            ->having($Expression, Operators::Equal, $value));

         yield assert(assertion: $rows === [[$value, 2]], description: 'HAVING filters an aliased expression: ' . json_encode($rows));
      }

      if ($can(Capabilities::Alias)) {
         $Distance = new Expression('ABS(hits - 5)');
         $rows = $run($from()
            ->select($Id, $Distance)
            ->alias($Distance, $Label)
            ->having($Distance, Operators::Less, 2)
            ->order(Orders::Asc, $Id));

         yield assert(assertion: $rows === [[1, 0], [2, 1]], description: 'HAVING filters rows of no group: ' . json_encode($rows));
      }

      $rows = $run($from()
         ->select($Id)
         ->order(Orders::Desc, new Expression('NULLIF(dept, ?)', ['ops']), Nulls::Last)
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[3], [1], [2], [4]],
         description: 'A bound expression orders with its nulls placed: ' . json_encode($rows)
      );

      $rows = $run($Database->table($from()->select($Id)->filter($Id, Operators::Greater, 2), new Identifier('s'))
         ->select($Id, new Expression('id + ?', [100]))
         ->filter($Id, Operators::Less, 4));

      yield assert(
         assertion: $rows === [[3, 103]],
         description: 'Values stay in the order of the text around a derived table: ' . json_encode($rows)
      );

      // # Conditions
      $rows = $run($from()
         ->select($Id)
         ->filter($Id, Operators::Greater, 1)
         ->filter(new Expression('dept = ? OR dept = ?', ['ops', 'dev']))
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[2], [3]],
         description: 'A whole condition is isolated from its neighbours: ' . json_encode($rows)
      );

      $rows = $run($from()->select($Id)->filter(
         new Expression("EXISTS (SELECT 1 FROM {$posts} p WHERE p.owner = {$users}.id AND p.status = ?)", ['draft'])
      ));

      yield assert(assertion: $rows === [[1]], description: 'EXISTS filters as a whole condition');

      $rows = $run($from()
         ->select($Id)
         ->filter($Id, Operators::NotIn, [1, 2])
         ->filter($Id, Operators::NotBetween, [4, 9]));

      yield assert(assertion: $rows === [[3]], description: 'NOT IN and NOT BETWEEN leave the same rows');

      // # Joins
      $On = static function (Builder $On) use ($users, $posts): void {
         $On
            ->filter(new Identifier("{$posts}.owner"), Operators::Equal, new Identifier("{$users}.id"))
            ->filter(new Identifier("{$posts}.status"), Operators::Equal, 'live');
      };
      $Key = new Identifier("{$users}.id");
      $rows = $run($from()
         ->select($Key, new Identifier("{$posts}.title"))
         ->join($Posts, $On, Join: Joins::Left)
         ->filter($Key, Operators::Less, 4)
         ->order(Orders::Asc, $Key));

      yield assert(
         assertion: $rows === [[1, 'a'], [2, 'c'], [3, null]],
         description: 'A join on two conditions keeps the rows of the left table: ' . json_encode($rows)
      );

      $Full = static fn (): Builder => $from()->select($Key)->join($Posts, $On, Join: Joins::Full);

      yield assert(
         assertion: $can(Capabilities::FullJoin)
            ? count($run($Full())) === 6
            : $refuse($Full),
         description: 'FULL JOIN keeps the rows of both tables or is refused'
      );

      // # Locks
      foreach (Locks::cases() as $Lock) {
         foreach ([null, ...Waits::cases()] as $Wait) {
            $Locked = static fn (): Builder => $from()
               ->alias($Users, new Identifier('u'))
               ->select($Key)
               ->filter($Key, Operators::Equal, 1)
               ->lock($Lock, $Wait, [$Users]);
            $supported = $can(Capabilities::Lock)
               && ($Lock === Locks::Share || $Lock === Locks::Update || $can(Capabilities::KeyLock));

            yield assert(
               assertion: $supported ? $run($Locked()) === [[1]] : $refuse($Locked),
               description: "{$Lock->value} OF answers the row or is refused"
            );
         }
      }

      // # Pages
      $Query = $from()->select($Id)->order(Orders::Asc, $Id)->limit(2, 0)->compile();
      $pages = [];

      foreach ([[2, 0], [2, 2], [1, 3], [3, 1], [0, 0]] as [$count, $offset]) {
         $pages[] = array_column($run($Query->slice($count, $offset)), 0);
      }

      yield assert(
         assertion: $pages === [[1, 2], [3, 4], [4], [2, 3, 4], []],
         description: 'One compiled query serves every page: ' . json_encode($pages)
      );

      yield assert(
         assertion: $run($from()->select($Id)->order(Orders::Asc, $Id)->skip(2)) === [[3], [4]]
            && $run($from()->select($Id)->order(Orders::Asc, $Id)->skip(1)->limit(2)) === [[2], [3]]
            && $run($from()->select($Id)->order(Orders::Asc, $Id)->limit(PHP_INT_MAX, 3)) === [[4]],
         description: 'An offset alone reads every row after it, and limit() keeps the one skip() set'
      );

      // # Mutations that would drop a clause
      $Purge = $from()
         ->join($Posts, new Identifier("{$posts}.owner"), Operators::Equal, $Key)
         ->filter($Key, Operators::Greater, 0)
         ->delete();

      yield assert(
         assertion: $refuse(static fn () => $run($Purge)) && count($run("SELECT id FROM {$users}")) === 4,
         description: 'A delete() that carries a join throws and removes nothing'
      );

      // # Upserts
      $targets = $can(Capabilities::Target) ? [$Id] : null;
      $excluded = $Dialect instanceof MySQL ? 'VALUES(hits)' : 'EXCLUDED.hits';
      $run($from()->insert()
         ->set($Id, 1)
         ->set(new Identifier('name'), 'Ada')
         ->set($Dept, 'new')
         ->set(new Identifier('hits'), 100)
         ->reconcile([$Dept, 'hits' => new Expression("{$users}.hits + {$excluded} + ?", [1])], $targets));
      $run($from()->insert()
         ->set($Id, 3)
         ->set(new Identifier('name'), 'never')
         ->set($Dept, 'never')
         ->reconcile([]));
      $rows = $run($from()->select($Id, new Identifier('name'), $Dept, new Identifier('hits'))->filter($Id, Operators::In, [1, 3])->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1, 'Ada', 'new', 106], [3, 'Cy', 'dev', 7]],
         description: 'An upsert updates the chosen columns only, or nothing: ' . json_encode($rows)
      );

      // @@ More than the five executions PostgreSQL plans one by one.
      if ($can(Capabilities::Target)) {
         $Title = new Identifier('title');
         $Owner = new Identifier('owner');
         $run("CREATE UNIQUE INDEX v160_builder_live ON {$posts} (title) WHERE status = 'live'");

         for ($owner = 1; $owner <= 8; $owner++) {
            $run($Database->table($Posts)->insert()
               ->set($Id, 100 + $owner)
               ->set($Owner, $owner)
               ->set(new Identifier('status'), 'live')
               ->set($Title, 'a')
               ->reconcile([$Owner], [$Title], new Expression("status = 'live'")));
         }

         $rows = $run($Database->table($Posts)->select($Id, $Owner)->filter($Title, Operators::Equal, 'a'));

         yield assert(
            assertion: $rows === [[10, 8]],
            description: 'A partial unique index answers every execution: ' . json_encode($rows)
         );

         // @ Restore row 10 so every engine shares identical fixture state below.
         $run($Database->table($Posts)->update()->set($Owner, 1)->filter($Id, Operators::Equal, 10));
      }

      // # EXISTS / NOT EXISTS (top-level and inside nest())
      $HasDraft = $Database->table($Posts)
         ->select(new Expression('1'))
         ->filter(new Identifier("{$posts}.owner"), Operators::Equal, new Expression("{$users}.id"))
         ->filter(new Identifier("{$posts}.status"), Operators::Equal, 'draft');
      $HasLive = $Database->table($Posts)
         ->select(new Expression('1'))
         ->filter(new Identifier("{$posts}.owner"), Operators::Equal, new Expression("{$users}.id"))
         ->filter(new Identifier("{$posts}.status"), Operators::Equal, 'live');
      $rows = $run($from()
         ->select($Id)
         ->exist($HasDraft)
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1]],
         description: 'exist() matches correlated rows on every engine: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->exist($HasLive, not: true)
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[3], [4]],
         description: 'exist(not: true) matches rows without correlated matches: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->nest(static function (Builder $Group) use ($HasDraft, $Dept): void {
            $Group
               ->filter($Dept, Operators::Equal, 'dev')
               ->or
               ->exist($HasDraft);
         })
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1], [3]],
         description: 'nest() with OR exist() works across every engine: ' . json_encode($rows)
      );

      // @ exist() inside join() ON closure (`M13`)
      $IsVip = $Database->table($Flags)
         ->select(new Expression('1'))
         ->filter(new Identifier("{$flags}.user_id"), Operators::Equal, new Expression("{$users}.id"))
         ->filter(new Identifier("{$flags}.kind"), Operators::Equal, 'vip');
      $rows = $run($from()
         ->select($Key, new Identifier("{$posts}.title"))
         ->join($Posts, static function (Builder $On) use ($users, $posts, $IsVip): void {
            $On
               ->filter(new Identifier("{$posts}.owner"), Operators::Equal, new Identifier("{$users}.id"))
               ->filter(new Identifier("{$posts}.status"), Operators::Equal, 'live')
               ->exist($IsVip);
         }, Join: Joins::Left)
         ->order(Orders::Asc, $Key));

      yield assert(
         assertion: $rows === [[1, 'a'], [2, null], [3, null], [4, null]],
         description: 'exist() inside join() ON closure filters joined rows on every engine: ' . json_encode($rows)
      );

      // # IS [NOT] DISTINCT FROM (null, scalar, scalar subquery, JOIN ON)
      $rows = $run($from()
         ->select($Id)
         ->filter($Dept, Operators::Distinct, null)
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1], [2], [3]],
         description: 'Operators::Distinct against null matches non-null rows: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->filter($Dept, Operators::NotDistinct, null)
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[4]],
         description: 'Operators::NotDistinct against null matches null rows: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->filter($Dept, Operators::Distinct, 'ops')
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1], [3], [4]],
         description: 'Operators::Distinct against scalar includes null rows: ' . json_encode($rows)
      );

      $MaxPostOwner = $Database->table($Posts)
         ->select(new Expression('MAX(owner)'))
         ->filter(new Identifier('status'), Operators::Equal, 'draft');
      $rows = $run($from()
         ->select($Id)
         ->filter($Id, Operators::Distinct, $MaxPostOwner)
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[2], [3], [4]],
         description: 'Operators::Distinct against a scalar subquery works on every engine: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->filter($Id, Operators::NotDistinct, $MaxPostOwner)
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1]],
         description: 'Operators::NotDistinct against a scalar subquery works on every engine: ' . json_encode($rows)
      );

      // @ JOIN ON with Operators::NotDistinct (closure) and Operators::Distinct (2-column shorthand) (`L2-7`)
      $rowsNotDistinct = $run($from()
         ->select($Key, new Identifier("{$flags}.kind"))
         ->join($Flags, static function (Builder $On) use ($users, $flags): void {
            $On->filter(new Identifier("{$flags}.dept"), Operators::NotDistinct, new Identifier("{$users}.dept"));
         })
         ->order(Orders::Asc, $Key));
      $rowsDistinct = $run($from()
         ->select($Key, new Identifier("{$flags}.kind"))
         ->join($Flags, new Identifier("{$flags}.dept"), Operators::Distinct, new Identifier("{$users}.dept"))
         ->filter($Key, Operators::Equal, 4)
         ->order(Orders::Asc, new Identifier("{$flags}.kind")));

      yield assert(
         assertion: $rowsNotDistinct === [[3, 'vip'], [4, 'none']]
            && $rowsDistinct === [[4, 'vip']],
         description: 'Operators::NotDistinct and Distinct match NULL-safely inside JOIN ON across every engine: '
            . json_encode([$rowsNotDistinct, $rowsDistinct])
      );

      // # DISTINCT ON (PostgreSQL) or refused (MySQL, SQLite)
      $DistinctOn = static fn (): Builder => $from()
         ->distinct($Dept)
         ->select($Dept, $Id)
         ->filter($Dept, Operators::IsNotNull)
         ->order(Orders::Asc, $Dept)
         ->order(Orders::Desc, $Id);

      yield assert(
         assertion: $can(Capabilities::DistinctOn)
            ? $run($DistinctOn()) === [['dev', 3], ['new', 1], ['ops', 2]]
            : $refuse($DistinctOn),
         description: 'DISTINCT ON returns one row per group on PostgreSQL or is refused'
      );

      // # project() scalar subquery in SELECT projection
      $LiveCount = $Database->table($Posts)
         ->count()
         ->filter(new Identifier('owner'), Operators::Equal, new Expression("{$users}.id"))
         ->filter(new Identifier('status'), Operators::Equal, 'live');
      $rows = $run($from()
         ->select($Id)
         ->project($LiveCount, new Identifier('live_posts'))
         ->filter($Id, Operators::LessOrEqual, 3)
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1, 1], [2, 1], [3, 0]],
         description: 'project() embeds a correlated scalar subquery with rebased parameters: ' . json_encode($rows)
      );

      // # reconcile() Condition: (PostgreSQL, SQLite) and Constraint: (PostgreSQL)
      $Conditional = static fn (int $hits, int $floor): Builder => $from()
         ->insert()
         ->set($Id, 2)
         ->set(new Identifier('name'), 'Bob')
         ->set($Dept, 'ops')
         ->set(new Identifier('hits'), $hits)
         ->reconcile(
            [new Identifier('hits')],
            [$Id],
            Condition: new Expression("{$users}.hits < ?", [$floor])
         );

      if ($can(Capabilities::ConflictCondition)) {
         $run($Conditional(50, 5));
         $before = $run($from()->select(new Identifier('hits'))->filter($Id, Operators::Equal, 2));
         $run($Conditional(50, 10));
         $after = $run($from()->select(new Identifier('hits'))->filter($Id, Operators::Equal, 2));

         yield assert(
            assertion: $before === [[6]] && $after === [[50]],
            description: 'reconcile(Condition:) skips update when condition is false and updates when true: ' . json_encode([$before, $after])
         );
      }
      else {
         yield assert(
            assertion: $refuse(static fn () => $Conditional(50, 10)),
            description: 'reconcile(Condition:) is refused on dialects without DO UPDATE WHERE'
         );
      }

      $ByConstraint = static fn (): Builder => $from()
         ->insert()
         ->set($Id, 99)
         ->set(new Identifier('name'), 'Ada')
         ->set($Dept, 'ignored')
         ->set(new Identifier('hits'), 0)
         ->reconcile([], Constraint: new Identifier("{$users}_name_key"));

      if ($can(Capabilities::ConflictConstraint)) {
         $run($ByConstraint());
         $after = $run($from()->select($Dept)->filter($Id, Operators::Equal, 1));

         yield assert(
            assertion: $after === [['new']],
            description: 'reconcile(Constraint:) DO NOTHING leaves conflicting row intact'
         );
      }
      else {
         yield assert(
            assertion: $refuse($ByConstraint),
            description: 'reconcile(Constraint:) is refused on dialects without ON CONFLICT ON CONSTRAINT'
         );
      }

      // # Operators::Any / Operators::NotAny (non-empty, empty, NULL rows, Expression LHS)
      $rows = $run($from()
         ->select($Id)
         ->filter($Dept, Operators::Any, ['dev', 'new'])
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1], [3]],
         description: 'Operators::Any matches listed values on every engine: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->filter($Dept, Operators::Any, [])
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [],
         description: 'Operators::Any with an empty list matches zero rows on every engine: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->filter($Dept, Operators::NotAny, ['ops', 'new'])
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[3]],
         description: 'Operators::NotAny excludes listed values and NULL rows on every engine: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->filter($Dept, Operators::NotAny, [])
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1], [2], [3], [4]],
         description: 'Operators::NotAny with an empty list keeps every row including NULLs on every engine: ' . json_encode($rows)
      );

      $rows = $run($from()
         ->select($Id)
         ->filter(new Expression('LOWER(name)'), Operators::Any, ['ada', 'cy'])
         ->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[1], [3]],
         description: 'Operators::Any works with an Expression on the left side: ' . json_encode($rows)
      );

      // # Rows another session holds
      if ($Rival !== null) {
         $run("CREATE TABLE {$jobs} (id INTEGER PRIMARY KEY)");
         $run($Database->table(new Identifier($jobs))->insert()->set($Id, 1, 2, 3));
         $claim = static fn (Waits $Wait): Builder => $Database->table(new Identifier($jobs))
            ->select($Id)
            ->order(Orders::Asc, $Id)
            ->limit(1)
            ->lock(Locks::Update, $Wait);
         $Holder = $Database->begin();
         $Claimant = $Rival->begin();

         try {
            $Database->await($Holder->Operation);
            $Rival->await($Claimant->Operation);
            $held = $Database->await($Holder->query($claim(Waits::Skip)))->Result->rows ?? [];
            $skipped = $Rival->await($Claimant->query($claim(Waits::Skip)))->Result->rows ?? [];
            $refused = '';

            try {
               $Rival->await($Claimant->query($claim(Waits::Never)));
            }
            catch (RuntimeException $Exception) {
               $refused = $Exception->getMessage();
            }
         }
         finally {
            $Database->await($Holder->rollback());
            $Rival->await($Claimant->rollback());
         }

         yield assert(
            assertion: $held === [['id' => 1]] && $skipped === [['id' => 2]] && $refused !== '',
            description: 'A held row is skipped, or refused at once: ' . json_encode([$held, $skipped, $refused])
         );
      }
   }
   finally {
      if ($Rival !== null) {
         $run("DROP TABLE IF EXISTS {$jobs}");
      }
   }
};
