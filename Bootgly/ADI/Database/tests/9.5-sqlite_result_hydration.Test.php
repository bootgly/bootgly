<?php


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;


return new Test(
   description: 'SQLite: mutations report affected rows and generated row ids',
   skip: extension_loaded('sqlite3') === false,
   test: function () {
      $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:']);

      $Database->query('CREATE TABLE tasks (id INTEGER PRIMARY KEY, title TEXT, done INTEGER DEFAULT 0)');

      $First = $Database->query("INSERT INTO tasks (title) VALUES ('write driver')");

      yield assert(
         assertion: $First->Result?->inserted === 1 && $First->Result->affected === 1,
         description: 'INSERT exposes the generated row id through Result->inserted'
      );

      $Second = $Database->query("INSERT INTO tasks (title) VALUES ('write tests')");

      yield assert(
         assertion: $Second->Result?->inserted === 2,
         description: 'Result->inserted tracks the last generated row id'
      );

      // ? RETURNING is blocked — the sqlite3 extension steps the statement
      //   twice (internal step + reset before the fetch), duplicating writes.
      $Returned = $Database->query("INSERT INTO tasks (title) VALUES ('ship v0.22') RETURNING id, title");

      yield assert(
         assertion: $Returned->finished
            && $Returned->error === 'SQLite RETURNING is not supported: the sqlite3 extension executes the statement twice, duplicating the write. Read generated ids from Result->inserted.',
         description: 'INSERT ... RETURNING fails fast instead of duplicating the write'
      );

      $Literal = $Database->query("INSERT INTO tasks (title) VALUES ('RETURNING soon')");

      yield assert(
         assertion: $Literal->error === null && $Literal->Result?->inserted === 3,
         description: 'RETURNING inside string literals is not blocked'
      );

      // ? Oversized (>125 KB) string literals must neither bypass RETURNING detection via PCRE backtrack exhaustion nor trigger false positives (D33 STOR-M4)
      $padding = str_repeat('a', 150_000);
      $BigReturned = $Database->query("INSERT INTO tasks (title) VALUES ('{$padding}') RETURNING id");

      yield assert(
         assertion: $BigReturned->finished
            && $BigReturned->error === 'SQLite RETURNING is not supported: the sqlite3 extension executes the statement twice, duplicating the write. Read generated ids from Result->inserted.',
         description: 'Oversized string literal (>125 KB) followed by RETURNING is still blocked without duplicating writes'
      );

      $BigLiteral = $Database->query("INSERT INTO tasks (title) VALUES ('{$padding} RETURNING safe')");

      yield assert(
         assertion: $BigLiteral->error === null && $BigLiteral->Result?->inserted === 4,
         description: 'Oversized string literal (>125 KB) containing RETURNING text is not falsely blocked'
      );

      // ? Oversized (>1 MB) block comment without RETURNING must not falsely trigger PCRE backtrack fail-closed (SC-2)
      $bigComment = str_repeat('c', 1_100_000);
      $BigCommentQuery = $Database->query("SELECT 1 AS ok /* {$bigComment} */");

      yield assert(
         assertion: $BigCommentQuery->error === null && ($BigCommentQuery->Result?->rows[0]['ok'] ?? null) === 1,
         description: 'Benign >1 MB /* ... */ block comment without RETURNING succeeds under possessive regex'
      );

      // ? Unclosed EOF block comment containing RETURNING stays valid SQLite without false refusal (R2-4/R3-4)
      $UnclosedComment = $Database->query('SELECT 1 AS ok /* RETURNING');
      yield assert(
         assertion: $UnclosedComment->error === null && ($UnclosedComment->Result?->rows[0]['ok'] ?? null) === 1,
         description: 'Unclosed EOF block comment mentioning RETURNING succeeds without false refusal'
      );

      // ? Comment-separated RETURNING/**/id and backtick-quoted identifiers (SC-7)
      $CommentGlued = $Database->query("INSERT INTO tasks (title) VALUES ('glued') RETURNING/**/id");
      $BacktickTable = $Database->query('CREATE TABLE bt (`RETURNING` INT, `a\'b` INT)');
      $BacktickSafe = $Database->query('INSERT INTO bt (`RETURNING`, `a\'b`) VALUES (1, 2)');
      $BacktickReturning = $Database->query("INSERT INTO bt (`a'b`) VALUES (3) RETURNING `a'b` -- '");

      yield assert(
         assertion: $CommentGlued->finished
            && $CommentGlued->error !== null
            && str_starts_with($CommentGlued->error, 'SQLite RETURNING is not supported')
            && $BacktickTable->error === null
            && $BacktickSafe->error === null
            && $BacktickReturning->finished
            && $BacktickReturning->error !== null
            && str_starts_with($BacktickReturning->error, 'SQLite RETURNING is not supported'),
         description: 'Comment-glued RETURNING/**/id and backtick-masked RETURNING are blocked while backtick `RETURNING` identifiers succeed'
      );

      // ? Fail-closed null guard: when PCRE backtrack limit is exhausted, query fails closed instead of executing (M10c)
      $oldBacktrack = ini_get('pcre.backtrack_limit');
      ini_set('pcre.backtrack_limit', '1');
      try {
         $FailClosed = $Database->query("INSERT INTO tasks (title) VALUES ('ab') RETURNING id");
      }
      finally {
         if ($oldBacktrack !== false) {
            ini_set('pcre.backtrack_limit', $oldBacktrack);
         }
      }

      yield assert(
         assertion: $FailClosed->finished
            && $FailClosed->error !== null
            && str_starts_with($FailClosed->error, 'SQLite RETURNING is not supported'),
         description: 'PCRE limit exhaustion fails closed on RETURNING guard without executing writes'
      );

      $Update = $Database->query('UPDATE tasks SET done = 1');

      yield assert(
         assertion: $Update->Result?->affected === 4
            && $Update->Result->status === 'UPDATE 4'
            && $Update->Result->inserted === 0,
         description: 'UPDATE reports affected rows and no generated id'
      );

      $Delete = $Database->query('DELETE FROM tasks WHERE done = 1');

      yield assert(
         assertion: $Delete->Result?->affected === 4 && $Delete->Result->status === 'DELETE 4',
         description: 'DELETE reports affected rows in the status tag'
      );
   }
);
