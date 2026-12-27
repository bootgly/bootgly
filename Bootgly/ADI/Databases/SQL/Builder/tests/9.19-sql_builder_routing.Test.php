<?php

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\Routing;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function array_map;
use function assert;
use function crc32;
use function escapeshellarg;
use function exec;
use function implode;
use function in_array;
use function is_array;
use function json_encode;
use function lcfirst;
use function max;
use function str_repeat;
use function strlen;
use ReflectionProperty;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Locks;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Classifier;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Normalized;


return new Test(
   description: 'Database: SQL that writes, locks or has effects is classified for the primary',
   test: function () {
      $reads = [
         'SELECT 1',
         'SELECT(1)',
         ' select updated_at, created_at from users where id = $1',
         'SELECT share FROM stocks',
         'SELECT share, id FROM stocks WHERE note = $1 AND update_for = 1',
         "SELECT SUBSTRING(name FROM 1 FOR 3) FROM users",
         'SELECT "before", "update", "block", "share" FROM periods',
         'SELECT value, interval_id, clock_id FROM intervals',
         'SHOW server_version',
         'SHOW server_version;',
         'EXPLAIN SELECT 1',
         'WITH a AS (SELECT 1) SELECT * FROM a',
         'select 1',
         'explain select 1',
         'with a as (select 1) select * from a',
         "\tSELECT 1",
         "SELECT format, update FROM t WHERE SUBSTRING(name FROM 1 FOR 3) = 'x'",
         "\n\t with a as (select 1) select * from a",
         "\r\0\x0BSELECT 1",
         'SELECT is_locked, blocks FROM t WHERE at > now() - interval \'1 day\' AND flag_id = 1',
         "SELECT SUBSTRING(name FROM 1 FOR 3), updated_at, share_id FROM t",
         'SELECT 1; ',
         'SELECT 1 /* a comment */',
      ];
      $writes = [
         'SELECT id FROM t FOR UPDATE',
         "SELECT id FROM t FOR\nNO KEY UPDATE SKIP LOCKED",
         'SELECT id FROM t for/* x */share',
         'SELECT SUBSTRING(name FROM 1 FOR 3) FROM t FOR SHARE',
         'SELECT id FROM t LOCK IN SHARE MODE',
         'SELECT * INTO backup FROM users',
         'SELECT 1; DELETE FROM users',
         'SHOW x; DELETE FROM users',
         'EXPLAIN SELECT 1; DELETE FROM users',
         'SELECT id FROM t /*!50000FOR UPDATE*/',
         'SELECT id FROM t FOR /*!50000UPDATE*/',
         'SELECT 5 /*!50000INTO @x*/',
         'SELECT 5 /*M!100000INTO @x*/',
         'WITH a AS (SELECT id FROM t FOR SHARE) SELECT * FROM a',
         'WITH a AS (SELECT id FROM t FOR UPDATE) SELECT * FROM a',
         'WITH a AS (SELECT nextval($1)) SELECT * FROM a',
         'EXPLAIN ANALYZE DELETE FROM t',
         'explain analyse DELETE FROM t',
         'UPDATE t SET a = 1',
         '',
         ' ',
         'SET x = 1',
         'EXEC x',
         'SELECT before FROM t FOR SHARE',
         'SELECT id FROM updates FOR SHARE OF updates',
         'SELECT clock, updated_at FROM t LOCK IN SHARE MODE',
         'SELECT updated_at, SUBSTRING(name FROM 1 FOR 3), share_id FROM t FOR UPDATE',
      ];

      foreach (['ALTER', 'CREATE', 'DELETE', 'DROP', 'INSERT', 'MERGE', 'TRUNCATE', 'UPDATE'] as $word) {
         $writes[] = "WITH a AS ({$word} t) SELECT * FROM a";
      }

      foreach ([
         'pg_advisory_lock', 'pg_advisory_unlock', 'pg_try_advisory_xact_lock', 'pg_notify',
         'currval', 'lastval', 'nextval', 'setval',
         'GET_LOCK', 'IS_FREE_LOCK', 'IS_USED_LOCK', 'LAST_INSERT_ID', 'RELEASE_ALL_LOCKS', 'RELEASE_LOCK',
      ] as $function) {
         $writes[] = "SELECT {$function}('a')";
      }

      foreach ($reads as $SQL) {
         yield assert(assertion: Classifier::check($SQL), description: "Read: {$SQL}");
      }

      foreach ($writes as $SQL) {
         yield assert(assertion: Classifier::check($SQL) === false, description: "Primary: {$SQL}");
      }

      yield assert(
         assertion: new Normalized('SELECT 1')->reading && new Normalized('SELECT pg_advisory_lock(1)')->reading === false,
         description: 'Raw SQL is normalized with the same classifier'
      );

      // # Each text is read once, and its answer kept
      // ! Two texts of one CRC-32, one that reads and one that locks.
      $read = 'SELECT id FROM t WHERE id = 198692';
      $lock = 'SELECT id FROM t WHERE id = 37190 FOR UPDATE';
      $answers = [];

      foreach ([$read, $lock, $read, $lock, $lock, $read] as $SQL) {
         $answers[] = [Classifier::check($SQL), Classifier::affect($SQL), Classifier::change($SQL)];
      }

      $reading = [true, false, false];
      $locking = [false, true, true];

      yield assert(
         assertion: crc32($read) === crc32($lock)
            && $answers === [$reading, $locking, $reading, $locking, $locking, $reading],
         description: 'Two texts with one number keep an answer each'
      );

      // @ The one that writes first, and each question asked on its own.
      $read = 'SELECT id FROM t WHERE id = 154403';
      $lock = 'SELECT id FROM t WHERE id = 48550 FOR UPDATE';
      $answers = [];

      foreach (['change', 'check', 'affect'] as $question) {
         $answers[] = [Classifier::$question($lock), Classifier::$question($read)];
      }

      yield assert(
         assertion: crc32($read) === crc32($lock)
            && $answers === [[true, false], [false, true], [true, false]]
            && Classifier::change('DELETE FROM t WHERE id = 1')
            && Classifier::affect('DELETE FROM t WHERE id = 1') === false,
         description: 'An answer to one question is no answer to another'
      );

      // @ Several texts, each one read on its own
      $pieces = ['SUBSTRING(name FOR 3)', 'share'];
      $answers = [
         Classifier::weigh($pieces), Classifier::weigh([$pieces[0], $lock, $pieces[1]]),
         Classifier::weigh([$read]), Classifier::weigh([$lock]), Classifier::weigh([]),
         Classifier::weigh([str_repeat(' ', 5_000), 'FOR UPDATE']),
      ];
      $texts = new ReflectionProperty(Classifier::class, 'affecting')->getValue();

      yield assert(
         assertion: $answers === [false, true, false, true, false, true]
            && Classifier::affect(implode(' ', $pieces))
            && is_array($texts) && in_array(implode("\0", $pieces), $texts, true),
         description: 'Words of two texts make no lock, and the answer for the texts together is kept: ' . json_encode($answers)
      );

      // @@ More texts than the lists hold, and texts too long for them
      $wrong = [];
      $long = str_repeat(' ', 5000);

      for ($index = 0; $index < 1200; $index++) {
         foreach (["SELECT {$index}", "SELECT {$index}{$long}"] as $SQL) {
            if (
               Classifier::check($SQL) === false || Classifier::check("{$SQL} FOR SHARE")
               || Classifier::affect($SQL) || Classifier::affect("{$SQL} FOR SHARE") === false
               || Classifier::change($SQL) || Classifier::change("{$SQL} DELETE") === false
            ) {
               $wrong[] = $index;
            }
         }
      }

      $sizes = [];

      foreach (['checked', 'affecting', 'changing'] as $list) {
         $texts = new ReflectionProperty(Classifier::class, $list)->getValue();
         $sizes[] = is_array($texts) && strlen(implode('', $texts)) < 512 * 100;
      }

      yield assert(
         assertion: $wrong === [] && $sizes === [true, true, true],
         description: 'Texts that never repeat neither change an answer nor grow the lists: ' . json_encode([$wrong, $sizes])
      );

      // # A full list stays behind the new one
      $Property = static fn (string $name): ReflectionProperty => new ReflectionProperty(Classifier::class, $name);
      $filler = str_repeat('x', 3_000);

      foreach (['check' => 'Checked', 'affect' => 'Affecting', 'change' => 'Changing'] as $question => $list) {
         $most = 0;
         $lists = [];

         for ($index = 0; $index < 800; $index++) {
            Classifier::$question("SELECT {$index} {$filler}");
            $lists = [$Property(lcfirst($list))->getValue(), $Property("aged{$list}")->getValue()];
            $most = max($most, ...array_map(static fn (array $texts): int => strlen(implode('', $texts)), $lists));
         }

         yield assert(
            assertion: $most > 512 * 1_024 && $most <= 1_048_576 && $lists[0] !== [] && $lists[1] !== [],
            description: "{$question}() keeps a megabyte of long texts at most, and the list before it stays: {$most}"
         );
      }

      // ! An answer no reading gives tells where it came from
      $writing = 'SELECT id FROM kept FOR UPDATE';
      $plain = 'SELECT id FROM kept';
      $other = 'SELECT name FROM kept';
      $Property('agedChecked')->setValue(null, [crc32($writing) => $writing, ~crc32($plain) => $plain]);
      $Property('agedAffecting')->setValue(null, [
         crc32($plain) => $plain, ~crc32($writing) => $writing, ~crc32($other) => $other,
      ]);
      $Property('agedChanging')->setValue(null, [~crc32($plain) => $plain, crc32($other) => $other]);
      $answers = [
         Classifier::check($writing), Classifier::check($plain),
         Classifier::affect($plain), Classifier::affect($writing),
         Classifier::change($other), Classifier::change($plain),
      ];

      foreach (['agedChecked', 'agedAffecting', 'agedChanging'] as $list) {
         $Property($list)->setValue(null, []);
      }

      yield assert(
         assertion: $answers === [true, false, true, false, true, false]
            && Classifier::check($writing) && Classifier::check($plain) === false,
         description: 'A text of the full list keeps its answer, and moves to the new one'
      );

      foreach (['checked', 'affecting', 'changing'] as $list) {
         $Property($list)->setValue(null, []);
      }

      yield assert(
         assertion: Classifier::check($writing) === false && Classifier::check($plain),
         description: 'A text no list holds is read'
      );

      // # A text PCRE gives up on goes to the primary
      $code = <<<'PHP'
      require $argv[1];
      use Bootgly\ADI\Databases\SQL\Builder\Classifier;
      $answers = [];
      foreach (range(1, 16) as $limit) {
         ini_set('pcre.backtrack_limit', (string) $limit);
         foreach ([
            'SELECT * FROM t FOR UPDATE', 'SELECT nextval(1)', 'SELECT 1 INTO x', 'SELECT 1; DELETE',
            'WITH a AS (DELETE FROM t RETURNING *) SELECT 1', 'SELECT a FROM t LOCK IN SHARE MODE',
         ] as $SQL) {
            $answers[] = Classifier::check("{$SQL} -- {$limit}");
         }
         foreach (['', str_repeat(' ', 5_000)] as $long) {
            $answers[] = Classifier::change("SELECT {$limit} UPDATE{$long}") === false;
         }
      }
      ini_set('pcre.backtrack_limit', '1');
      Classifier::change('SELECT 1 x UPDATE');
      $answers = [array_unique($answers), preg_last_error() !== PREG_NO_ERROR];
      echo json_encode($answers);
      PHP;
      $output = [];
      exec(implode(' ', [
         escapeshellarg(PHP_BINARY), '-d pcre.jit=0 -r',
         escapeshellarg($code), escapeshellarg(BOOTGLY_ROOT_DIR . 'autoboot.php')
      ]), $output);

      yield assert(
         assertion: $output === ['[[false],true]'],
         description: 'No answer of PCRE is an effect: ' . json_encode($output)
      );

      // @ A repeated word is read once. In a process of its own: an expression
      //   compiled earlier in this one keeps its JIT, which hides the cost.
      $code = <<<'PHP'
      require $argv[1];
      $text = 'SELECT ' . str_repeat('for ', 6_000) . str_repeat('lock ', 6_000);
      $started = hrtime(true);
      $reading = Bootgly\ADI\Databases\SQL\Builder\Classifier::check($text);
      echo json_encode([$reading, hrtime(true) - $started < 1_000_000_000]);
      PHP;
      $output = [];
      exec(implode(' ', [
         escapeshellarg(PHP_BINARY), '-d pcre.jit=0 -r',
         escapeshellarg($code), escapeshellarg(BOOTGLY_ROOT_DIR . 'autoboot.php')
      ]), $output);

      yield assert(
         assertion: $output === ['[true,true]'],
         description: 'A long run of FOR and LOCK is classified in a time that follows its length: ' . json_encode($output)
      );

      // # The same statement as a builder chain
      $Id = new Identifier('id');
      $Insert = new Builder()->table(new Identifier('logs'))->insert()->set($Id, 7)->output($Id);
      $define = static fn (Builder|Query $Query): bool => new Builder()
         ->table(new Identifier('c'))
         ->define(new Identifier('c'), $Query)
         ->select($Id)
         ->compile()->reading;

      yield assert(
         assertion: $define($Insert) === false
            && $define(new Query('DELETE FROM logs RETURNING id')) === false
            && $define(new Query('SELECT 1 AS id')),
         description: 'A CTE that writes takes the statement to the primary, and one that reads does not'
      );

      // @ Writable and locking CTEs carrying Expressions stay on the primary across
      //   INSERT/UPDATE/DELETE/FOR UPDATE/FOR SHARE, nested CTEs and two-CTE chains,
      //   while read-only CTEs carrying Expressions preserve lazy $raws classification.
      $At = new Identifier('at');
      $Count = new Identifier('count');
      $Logs = new Identifier('logs');
      $C1 = new Identifier('c1');
      $C2 = new Identifier('c2');
      $InsertExpr = new Builder()->table($Logs)->insert()
         ->set($Id, new Expression('? + 1', [41]))
         ->set($At, new Expression('now()'))
         ->output($Id);
      $UpdateExpr = new Builder()->table($Logs)->update()
         ->set($Count, new Expression('count + ?', [1]))
         ->filter(new Expression('at < now()'))
         ->output($Id);
      $DeleteExpr = new Builder()->table($Logs)->delete()
         ->filter(new Expression('at < now()'))
         ->and->filter(new Expression('count < ?', [10]))
         ->output($Id);
      $LockUpdateExpr = new Builder()->table(new Identifier('jobs'))
         ->select($Id, new Expression('now()'), new Expression('id + ?', [1]))
         ->lock(Locks::Update);
      $LockShareExpr = new Builder()->table(new Identifier('jobs'))
         ->select($Id, new Expression('now()'))
         ->lock(Locks::Share);
      $ReadExprCte = new Builder()->table(new Identifier('t'))
         ->select($Id, new Expression('now()'));
      $NestedWriteCte = new Builder()->table(new Identifier('c'))
         ->define(new Identifier('c'), $InsertExpr)
         ->select($Id, new Expression('now()'));
      $CteShapes = [
         'INSERT CTE with Expression' => new Builder()->table(new Identifier('c'))->define(new Identifier('c'), $InsertExpr)->select($Id)->compile(),
         'UPDATE CTE with Expression' => new Builder()->table(new Identifier('c'))->define(new Identifier('c'), $UpdateExpr)->select($Id)->compile(),
         'DELETE CTE with Expression' => new Builder()->table(new Identifier('c'))->define(new Identifier('c'), $DeleteExpr)->select($Id)->compile(),
         'SELECT FOR UPDATE CTE with Expression' => new Builder()->table(new Identifier('c'))->define(new Identifier('c'), $LockUpdateExpr)->select($Id)->compile(),
         'SELECT FOR SHARE CTE with Expression' => new Builder()->table(new Identifier('c'))->define(new Identifier('c'), $LockShareExpr)->select($Id)->compile(),
         'nested CTE wrapping writable CTE with Expression' => new Builder()->table($C2)->define($C2, $NestedWriteCte)->select($Id, new Expression('now()'))->compile(),
         'two-CTE chain (writable + Expression then read + Expression)' => new Builder()->table($C2)->define($C1, $UpdateExpr)->define($C2, $ReadExprCte)->select($Id)->compile(),
         'two-CTE chain (read + Expression then writable + Expression)' => new Builder()->table($C2)->define($C1, $ReadExprCte)->define($C2, $DeleteExpr)->select($Id)->compile(),
         'locking CTE with Expression replayed on MySQL' => new Builder()->table(new Identifier('c'))->define(new Identifier('c'), $LockUpdateExpr)->select($Id)->compile(new MySQL),
         'sliced query from writable CTE with Expression' => new Builder()->table(new Identifier('c'))->define(new Identifier('c'), $InsertExpr)->select($Id)->limit(10)->compile()->slice(5),
         'derived table wrapping locking Builder with Expression' => new Builder()->table($LockUpdateExpr, new Identifier('s'))->select($Id)->compile(),
         'IN subquery wrapping locking Builder with Expression' => new Builder()->table(new Identifier('t'))->select($Id)->filter($Id, Operators::In, $LockUpdateExpr)->compile(),
         'HAVING IN subquery wrapping locking Builder with Expression' => new Builder()->table(new Identifier('t'))->select($Id)->group($Id)->having($Id, Operators::In, $LockShareExpr)->compile(),
         'nested group IN subquery wrapping locking Builder with Expression' => new Builder()->table(new Identifier('t'))->select($Id)->nest(static fn (Builder $G) => $G->filter($Id, Operators::In, $LockUpdateExpr))->compile(),
         'JOIN closure IN subquery wrapping locking Builder with Expression' => new Builder()->table(new Identifier('t'))->select($Id)->join(new Identifier('u'), static fn (Builder $On) => $On->filter($Id, Operators::In, $LockUpdateExpr))->compile(),
      ];
      foreach ($CteShapes as $label => $Compiled) {
         yield assert(
            assertion: $Compiled->raws === [] && $Compiled->reading === false,
            description: "Primary routing with empty raws holds for {$label}"
         );
      }

      // @ Query::__construct() adopts writing Followers before retaining $raws:
      //   benign $raws must never flip $reading back to true on lazy classify().
      $ReadWithWriteFollower = new Query(
         'SELECT 1',
         [],
         reading: true,
         raws: ['now()'],
         Followers: [new Query('INSERT INTO t VALUES (1)', [], reading: false)]
      );
      yield assert(
         assertion: $ReadWithWriteFollower->raws === [] && $ReadWithWriteFollower->reading === false,
         description: 'A read Query with benign raws and a writing Follower drops raws and stays on the primary'
      );

      $cteLazyText = "nextval('cte_lazy_routing')";
      $LazyCteQuery = new Builder()->table(new Identifier('c'))
         ->define(
            new Identifier('c'),
            new Builder()->table(new Identifier('t'))->select($Id, new Expression($cteLazyText))
         )
         ->select($Id)
         ->compile();
      $cteKnownBefore = in_array($cteLazyText, $Property('affecting')->getValue(), true);
      $cteRawsBefore = $LazyCteQuery->raws;

      yield assert(
         assertion: $cteKnownBefore === false
            && $cteRawsBefore === [$cteLazyText]
            && $LazyCteQuery->reading === false
            && $LazyCteQuery->raws === []
            && in_array($cteLazyText, $Property('affecting')->getValue(), true),
         description: 'A read-only CTE with an Expression preserves lazy $raws until $reading is asked'
      );

      $from = static fn (): Builder => new Builder()->table(new Identifier('t'))->select($Id);

      yield assert(
         assertion: $from()->filter($Id, Operators::Equal, 'for update')->compile()->reading
            && new Builder()->table($from()->lock(Locks::Update), new Identifier('s'))->compile()->reading === false
            && new Builder()->table(new Identifier('t'))->select(new Expression('pg_try_advisory_lock(?)', [1]))->compile()->reading === false,
         description: 'A locking subquery and an expression with an effect go to the primary; a bound value says nothing'
      );

      $Effect = new Expression("nextval('s')");
      $Raw = new Query('SELECT id FROM t FOR UPDATE');

      foreach ([
         'a selected expression' => $from()->select($Effect),
         'one selected beside a value' => $from()->select($Effect)->filter($Id, Operators::Equal, new Expression('now()')),
         'a filtered one' => $from()->filter($Effect, Operators::Greater, 1),
         'a value' => $from()->filter($Id, Operators::Equal, $Effect),
         'a group' => $from()->nest(static fn (Builder $Group) => $Group->filter($Effect, Operators::Greater, 1)),
         'a joined group' => $from()->join(new Identifier('u'), static fn (Builder $On) => $On->filter($Id, Operators::Equal, $Effect)),
         'a compiled query in a list' => $from()->filter($Id, Operators::In, $Raw),
         'a compiled query in a group' => $from()->nest(static fn (Builder $Group) => $Group->filter($Id, Operators::In, $Raw)),
         'a compiled query as the table' => new Builder()->table($Raw, new Identifier('s')),
         'a compiled query as a CTE' => $from()->define(new Identifier('c'), $Raw),
         'a second statement' => $from()->filter(new Expression('1 = 1); DELETE FROM t WHERE (1 = 1')),
      ] as $place => $Builder) {
         yield assert(
            assertion: $Builder->compile()->reading === false && $Builder->compile(new MySQL)->reading === false,
            description: "Text with an effect goes to the primary from {$place}"
         );
      }

      // # Read when somebody asks, and once
      $text = 'nextval(\'asked\')';
      $Asked = $from()->filter($Id, Operators::In, $from()->select(new Expression($text)))->compile();
      $known = static fn (): bool => in_array($text, $Property('affecting')->getValue(), true);
      $before = [$known(), $Asked->raws === [$text]];
      $Page = clone $Asked;

      yield assert(
         assertion: $before === [false, true]
            && $Asked->reading === false && $Asked->raws === [] && $known()
            && $Asked->reading === false
            && $Page->raws === [$text] && $Page->reading === false,
         description: 'A compilation keeps the texts of its subqueries, and the first question reads them'
      );

      $Inner = $from()->select(new Expression($text));
      $asked = $Inner->compile()->reading;

      yield assert(
         assertion: $asked === false && $from()->filter($Id, Operators::In, $Inner)->compile()->reading === false
            && new Query('SELECT 1', [], false, raws: ['now()'])->reading === false
            && new Query('SELECT 1', [], true, raws: ['now()', $text])->reading === false
            && new Query('SELECT 1', [], true, raws: ['now()'])->reading,
         description: 'The answer of a subquery already asked reaches the statement around it'
      );

      // @ Names the builder quotes are not text, and one compilation says
      //   nothing of the next.
      $Scope = $from();
      $Outer = $from()->filter($Id, Operators::In, $Scope);
      $before = $Outer->compile()->reading;
      $Scope->lock(Locks::Update);

      yield assert(
         assertion: $from()->select(new Identifier('for'), new Identifier('update'), new Expression('now()'))->compile()->reading
            && $define($from()->select(new Identifier('update'), new Expression('now()')))
            && $before
            && $Outer->compile()->reading === false,
         description: 'A name is no effect, and a subquery locked after a compilation reaches the next one'
      );

      $Moved = new Builder()->table($Raw, new Identifier('s'))->select($Id);
      $locked = $Moved->compile()->reading;

      yield assert(
         assertion: $locked === false && $Moved->table(new Identifier('t'))->compile()->reading,
         description: 'A statement that no longer holds the text with an effect is a read again'
      );

      // # At the facade, with a replica
      $offline = ['pool' => ['min' => 0, 'max' => 0]];
      $Database = new SQL([
         ...$offline,
         'routing' => ['sticky' => 0.0],
         'replicas' => [['host' => 'replica.local', ...$offline]],
      ]);

      yield assert(
         assertion: $Database->query('SELECT 1')->Pool === $Database->ReplicaPools[0]
            && $Database->query($from())->Pool === $Database->ReplicaPools[0],
         description: 'A read is sent to the replica'
      );

      foreach ([
         'SELECT pg_advisory_lock(1)',
         'SELECT id FROM jobs FOR UPDATE SKIP LOCKED',
         "SELECT nextval('jobs_id_seq')",
         $from()->define(new Identifier('c'), $Insert),
         $from()->lock(Locks::Update),
      ] as $statement) {
         yield assert(
            assertion: $Database->query($statement)->Pool === $Database->Pool,
            description: 'A statement with an effect is sent to the primary'
         );
      }

      // @ A write keeps the reads after it on the primary, in its scope alone.
      $Sticky = new SQL([
         ...$offline,
         'routing' => ['sticky' => 60.0],
         'replicas' => [['host' => 'replica.local', ...$offline]],
      ]);

      foreach (['DELETE FROM t WHERE id = 1', $Insert, new Query('SELECT 1')] as $statement) {
         [$Writer, $Reader] = [new stdClass, new stdClass];
         $before = $Sticky->query('SELECT 1', Scope: $Writer)->Pool === $Sticky->ReplicaPools[0];
         $Sticky->query($statement, Scope: $Writer);

         yield assert(
            assertion: $before
               && $Sticky->query('SELECT 1', Scope: $Writer)->Pool === $Sticky->Pool
               && $Sticky->query('SELECT 1', Scope: $Reader)->Pool === $Sticky->ReplicaPools[0],
            description: 'A read follows the write of its scope to the primary'
         );
      }
   }
);
