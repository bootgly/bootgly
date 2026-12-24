<?php


use Bootgly\ABI\Data\Serialized;
use Bootgly\ACI\Tests\Suite\Test;


enum SerializedSuit_1_1: string
{
   case Hearts = 'E:3:"fake"';
}


return new Test(
   description: 'Serialized: enumerate() names every class of a payload without decoding it',
   test: function () {
      $enum = 'E:16:"App\Suits:Hearts";';
      $class = SerializedSuit_1_1::class;
      $list = static fn (string $bytes, int $kind = Serialized::ENUMS): null|array
         => Serialized::enumerate($bytes)[$kind] ?? null;

      // # What it finds
      yield assert(
         assertion: $list(serialize(SerializedSuit_1_1::Hearts)) === [$class]
            && $list(serialize(['a' => 1, 'b' => [2.5, null, true, SerializedSuit_1_1::Hearts]])) === [$class],
         description: 'It names an enum at the top and inside a graph'
      );
      $Bag = new stdClass;
      $Bag->suit = SerializedSuit_1_1::Hearts;
      $Bag->self = $Bag;
      yield assert(
         assertion: $list(serialize($Bag)) === [$class],
         description: 'It names an enum held by an object that refers to itself'
      );
      yield assert(
         assertion: $list("a:2:{i:0;{$enum}i:1;E:9:\"Other:One\";}") === ['App\Suits', 'Other'],
         description: 'It names every enum, in order'
      );

      // # What it does not take for one
      $texts = [
         ':E:3:"abc";',
         $enum,
         "\";{$enum}",
         'x";' . $enum . 's:1:"',
      ];
      foreach ($texts as $text) {
         yield assert(
            assertion: $list(serialize([$text => $text, 'n' => -1])) === [],
            description: "Text that looks like an enum names none: {$text}"
         );
      }
      yield assert(
         assertion: $list(serialize([1, 'two', 3.0E+25, INF, -INF, NAN, null, false])) === [],
         description: 'Every kind of value that names nothing is stepped over'
      );

      // # Objects
      $object = 'O:7:"App\Cat":1:{s:1:"a";i:1;}';
      yield assert(
         assertion: Serialized::enumerate("a:3:{i:0;{$object}i:1;O:3:\"Dog\":1:{s:1:\"b\";{$object}}i:2;{$enum}}")
            === [['App\Cat', 'Dog', 'App\Cat'], ['App\Suits']],
         description: 'It names every object, however deep, apart from the enums'
      );
      yield assert(
         assertion: $list(serialize(['text' => "x;{$object}"]), Serialized::OBJECTS) === []
            && $list(serialize($Bag), Serialized::OBJECTS) === ['stdClass'],
         description: 'Text that looks like an object names none'
      );

      // # What it cannot place is null, never an empty list
      $malformed = [
         'a length that hides an enum' => "s:99999:\";{$enum}\";",
         'a length past the integer range' => "s:99999999999999999999:\";{$enum}\";",
         'a length with no number' => "s::\";{$enum}\";",
         'a string that does not close' => "a:2:{i:0;s:1:\"abc\";i:1;{$enum}}",
         'an escaped string' => "a:2:{i:0;S:3:\"a\\62c\";i:1;{$enum}}",
         'an escaped string that holds a token' => "a:2:{i:0;S:12:\"\\41\\41\\41\\41\";i:1;{$enum}}",
         'an unknown token' => "o:1:;{$enum}",
         'a token that never closes' => "a:1:;{$enum}",
         'a type alone' => 'a:1:{i:0;s',
         'a type and a colon' => 'a:1:{i:0;E:',
         'a length below zero' => "s:-9:\";{$enum}\";",
         // ! It would lead back to the very same token, for ever
         'a length that leads back' => 's:-8:"";',
         'an object that never opens' => 'O:3:"Foo":1:',
         'a body whose brace follows the name' => "C:3:\"Foo{{$enum}}",
         'a body whose brace follows the quote' => "C:3:\"Foo\"{{$enum}}",
         'a body with no length' => "C:3:\"Foo\":{{$enum}}",
         'an enum cut in the middle' => 'E:16:"App\Suits',
         'a Serializable body cut short' => "C:3:\"Foo\":999:{{$enum}}",
      ];
      foreach ($malformed as $case => $bytes) {
         yield assert(
            assertion: Serialized::enumerate($bytes) === null,
            description: "It answers null for {$case}"
         );
      }
      yield assert(
         assertion: Serialized::enumerate('a:2:{i:0;C:3:"Foo":4:{body}i:1;' . $enum . '}') === [['Foo'], ['App\Suits']]
            && Serialized::enumerate('C:3:"Foo":8:{NOTE: hi}') === [['Foo'], []],
         description: 'It steps over a Serializable body that names nothing'
      );
      // ! PHP takes any number of zeros before the length: the body is still one
      $zeros = str_repeat('0', 25);
      yield assert(
         assertion: Serialized::enumerate("C:3:\"Foo\":{$zeros}19:{s:11:\"|E:3:\"A:B\";\";}") === [['Foo'], ['A']]
            && Serialized::enumerate('C:3:"Foo":27:{see O:3:"Dog" and E:3:"Cat"}') === [['Foo'], []],
         description: 'The length of a body may start with zeros, and a name in it ends in a colon'
      );
      // ! The body is read by its class: a name may start anywhere in it, also
      //   inside what looks like another one
      $body = "x{$enum}E:1:\"E:5:\"Bad:A\";O:3:\"Dog\":0:{}";
      yield assert(
         assertion: Serialized::enumerate('C:3:"Foo":' . strlen($body) . ":{{$body}}")
            === [['Foo', 'Dog'], ['App\Suits', 'E', 'Bad']],
         description: 'It names whatever may be a class in a Serializable body'
      );

      // # However many bodies, each costs the same
      $spent = [];
      foreach (['O:1:"A":0:{}', 'C:1:"A":8:{E:1:"B:}'] as $token) {
         $bytes = 'a:20000:{' . str_repeat("i:0;{$token}", 20_000) . '}';
         $best = INF;
         // ! The best of some: another process may take the CPU meanwhile
         for ($run = 0; $run < 5; $run++) {
            $start = hrtime(true);
            $names = Serialized::enumerate($bytes);
            $best = min($best, hrtime(true) - $start);
         }
         $spent[] = [count($names[Serialized::OBJECTS] ?? []), count($names[Serialized::ENUMS] ?? []), $best];
      }
      yield assert(
         assertion: array_slice($spent[0], 0, 2) === [20_000, 0] && array_slice($spent[1], 0, 2) === [20_000, 20_000]
            && $spent[1][2] < $spent[0][2] * 25,
         description: '20,000 Serializable bodies are read in a few times what as many objects take: ' . json_encode($spent)
      );

      // # However the tokens are damaged, twice the bytes take twice the time
      $tokens = [];
      foreach (['C:1:"A":0:{}', 'O:1:"A":0:{}', 'E:3:"A:b";', 's:1:"a";'] as $token) {
         for ($at = 0; $at < strlen($token); $at++) {
            foreach (['', ':', '"', '{'] as $byte) {
               // ! Some bytes out: a brace may come right after the name
               for ($taken = 0; $taken < 5; $taken++) {
                  $damaged = substr_replace($token, $byte, $at, $taken);
                  $tokens[$damaged] = $damaged;
               }
            }
         }
      }
      $spend = static function (string $token, float $most): float {
         $bytes = str_repeat($token, intdiv(262_144, strlen($token)));
         $best = INF;
         // ! As above, and once is enough for one that is fast
         for ($run = 0; $run < 5 && $best >= $most; $run++) {
            $start = hrtime(true);
            Serialized::enumerate($bytes);
            $best = min($best, hrtime(true) - $start);
         }

         return $best;
      };
      $most = $spend('O:1:"A":0:{}', 0.0) * 15;
      $slow = array_filter($tokens, static fn (string $token): bool => $spend($token, $most) >= $most);
      yield assert(
         assertion: count($tokens) > 500 && $slow === [],
         description: count($tokens) . ' damaged tokens, repeated over 256 KB, are read in a few times what an object takes: '
            . json_encode(array_values($slow))
      );

      // # A few tokens
      $long = str_repeat('E:', 5_000);
      $texts = serialize(['a' => 1, 'b' => 2, 'body' => $long, 'after' => ['x', 'y', SerializedSuit_1_1::Hearts]]);
      yield assert(
         assertion: Serialized::enumerate($texts, 7) === [[], [$class]]
            && Serialized::enumerate($texts, 6) === null
            && Serialized::enumerate(serialize([$long, ...range(1, 30)]), 10) === null
            && Serialized::enumerate(serialize([$long, ...range(1, 10)]), 10) === [[], []],
         description: 'With a limit it answers when that many tokens lead past half of the bytes, and few follow'
      );

      // # No limit of PCRE can stop it, however long the value is
      $limit = (string) ini_get('pcre.backtrack_limit');
      ini_set('pcre.backtrack_limit', '10');
      try {
         $long = serialize(['note' => 'NOTE: ;E:1:"', 'list' => range(1, 300_000), 'suit' => SerializedSuit_1_1::Hearts]);
         $listed = $list($long);
      }
      finally {
         ini_set('pcre.backtrack_limit', $limit);
      }
      yield assert(
         assertion: $listed === [$class],
         description: '300,000 integers beside a text that looks like an enum are read to the end'
      );

      // # Never less than what unserialize() would resolve
      mt_srand(20261224);
      $seen = [];
      $record = static function (string $name) use (&$seen): void {
         $seen[] = $name;
      };
      $missed = [];
      $resolved = 0;
      $sources = [
         "a:3:{i:0;s:5:\"E:3:\\\"\";i:1;{$enum}s:1:\"k\";d:0.5;}",
         "O:8:\"stdClass\":2:{s:1:\"a\";{$enum}s:1:\"b\";a:1:{i:0;{$object}}}",
         serialize(['k' => 'value', 'n' => [1, 2.5, null]]) . $enum,
      ];
      spl_autoload_register($record);
      try {
         for ($round = 0; $round < 6000; $round++) {
            $bytes = $sources[$round % 3];
            for ($damage = mt_rand(0, 3); $damage > 0; $damage--) {
               $at = mt_rand(0, strlen($bytes) - 1);
               $noise = '0123456789:;"{}aosEOCSidbNrR+-';
               $bytes = match (mt_rand(0, 2)) {
                  0 => substr_replace($bytes, $noise[mt_rand(0, strlen($noise) - 1)], $at, 1),
                  1 => substr_replace($bytes, '', $at, 1),
                  default => substr_replace($bytes, $noise[mt_rand(0, strlen($noise) - 1)], $at, 0)
               };
            }

            $seen = [];
            try {
               @unserialize($bytes);
            }
            catch (Throwable) {
               // What a damaged object asks for
            }
            $listed = Serialized::enumerate($bytes);
            $guessed = [
               Serialized::guess($bytes, Serialized::OBJECTS), Serialized::guess($bytes, Serialized::ENUMS)
            ];
            $resolved += $seen === [] ? 0 : 1;
            foreach ([$listed, $guessed] as $names) {
               if (
                  $names !== null && $names[0] !== null && $names[1] !== null
                  && array_diff($seen, $names[0], $names[1]) !== []
               ) {
                  $missed[] = $bytes;
               }
            }
         }
      }
      finally {
         spl_autoload_unregister($record);
      }
      yield assert(
         assertion: $missed === [] && $resolved > 500,
         description: "Over 6000 damaged payloads neither reader missed a name unserialize() resolved ({$resolved} did): "
            . json_encode(array_slice($missed, 0, 3))
      );
   }
);
