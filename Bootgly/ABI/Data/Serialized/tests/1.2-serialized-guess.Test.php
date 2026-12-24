<?php


use Bootgly\ABI\Data\Serialized;
use Bootgly\ACI\Tests\Suite\Test;


enum SerializedGuess_1_2: string
{
   case One = 'one';
}


return new Test(
   description: 'Serialized: guess() lists every class of a kind the bytes name, and maybe more',
   test: function () {
      $long = str_repeat('E:', 20);
      $O = Serialized::OBJECTS;
      $E = Serialized::ENUMS;
      $cases = [
         'nothing of the kind' => [serialize(['a' => 1]), $E, []],
         'no bytes' => ['', $E, []],
         'text that is no token' => [serialize('SOME: text, E:1 and E:x:"'), $E, []],
         'text that reads like one' => [serialize('x;E:3:"Foo:Bar";'), $E, ['Foo']],
         'text full of the letters' => [serialize($long), $E, []],
         'an enum alone' => [serialize(SerializedGuess_1_2::One), $E, ['SerializedGuess_1_2']],
         'enums inside an array' => [
            serialize([SerializedGuess_1_2::One, 'k' => [SerializedGuess_1_2::One]]),
            $E,
            // ! The second one is a reference to the first
            ['SerializedGuess_1_2']
         ],
         'two, beside text with `C:`' => [
            'a:2:{i:0;E:5:"Aa:Bb";s:1:"k";a:1:{i:0;E:3:"C:D";}}', $E, ['Aa', 'C']
         ],
         'a digit is missing' => ['i:1;E::"A:b";', $E, []],
         'the quote is missing' => ['i:1;E:3:A:b";', $E, []],
         'the type alone' => ['E', $E, ['']],
         'no case after the class' => ['E:3:"Abc";', $E, ['Abc']],
         'an object alone' => ['O:3:"Foo":0:{}', $O, ['Foo']],
         'objects inside an array' => ['a:2:{i:0;O:3:"Foo":0:{}i:1;O:3:"Bar":0:{}}', $O, ['Foo', 'Bar']],
         'objects are not enums' => ['a:2:{i:0;O:3:"Foo":0:{}i:1;E:3:"A:b";}', $E, ['A']],
         'a Serializable object is one' => ['i:1;C:3:"Foo":2:{ab}', $O, ['Foo']],
         'an enum in a Serializable body' => ['C:1:"X":9:{E:3:"A:b"}', $E, ['A']],
         'one inside what looks like another, there' => ['i:1;C:1:"X":19:{E:1:"E:5:"Bad:A";}', $E, ['E', 'Bad']],
         'an object there' => ['C:1:"X":14:{O:3:"Dog":0:{}}', $O, ['X', 'Dog']],
      ];
      // ! With a PCRE that compiles its patterns, and with one that does not
      $Compiled = new ReflectionProperty(Serialized::class, 'compiled');
      $before = $Compiled->getValue();
      try {
         foreach ([true, false] as $compiled) {
            $Compiled->setValue(null, $compiled);
            $wrong = [];
            foreach ($cases as $case => [$bytes, $kind, $expected]) {
               $answer = Serialized::guess($bytes, $kind);
               if ($answer !== $expected) {
                  $wrong[$case] = $answer;
               }
            }
            $name = $compiled ? 'compiled' : 'interpreted';
            yield assert(
               assertion: $wrong === [],
               description: "The {$name} patterns list what may be a name: " . json_encode($wrong)
            );
         }
         yield assert(
            assertion: Serialized::guess('i:1;C:1:"X":9:{E:3:"A:b"}', $E, false) === [],
            description: 'A caller that saw no `C:` spares the question'
         );

         // # Never less than what the exact reader finds
         mt_srand(20261224);
         $missed = [];
         $found = 0;
         $pieces = [
            SerializedGuess_1_2::One, 1, 1.5, null, true, '', 'E:3:"A:b";', ';E:3:"A:b";', '}E:9:"', 'E:', 'C:1:"',
            "\n;{}", new stdClass, ';O:3:"Foo":0:{}',
         ];
         for ($round = 0; $round < 3_000; $round++) {
            $Compiled->setValue(null, $round % 2 === 0);
            $value = [];
            for ($count = mt_rand(1, 6); $count > 0; $count--) {
               $piece = $pieces[mt_rand(0, count($pieces) - 1)];
               $value[mt_rand(0, 1) ? $count : "E:{$count};"] = mt_rand(0, 2) ? $piece : [$piece, $value];
            }
            $bytes = serialize($value);
            $exact = Serialized::enumerate($bytes) ?? [[], []];
            foreach ([$O, $E] as $kind) {
               $guess = Serialized::guess($bytes, $kind);
               $found += count($exact[$kind]);
               if ($guess === null || array_diff($exact[$kind], $guess) !== []) {
                  $missed[] = $bytes;
               }
            }
         }
      }
      finally {
         $Compiled->setValue(null, $before);
      }
      yield assert(
         assertion: $missed === [] && $found > 1_000,
         description: "3,000 random values: none of their {$found} names is missing: " . json_encode(array_slice($missed, 0, 2))
      );

      // # What it rests on: a class is looked up for a value alone, and a value
      //   starts at the first byte or right after a `;`
      $seen = [];
      $record = static function (string $name) use (&$seen): void {
         $seen[] = $name;
      };
      $resolved = [];
      spl_autoload_register($record);
      try {
         foreach (['E:5:"%s:A";', 'O:3:"%s":0:{}', 'C:3:"%s":0:{}'] as $token) {
            $token = sprintf($token, 'Kls');
            foreach ([
               'a value' => "a:1:{i:0;{$token}}",
               'a key' => "a:1:{{$token}i:1;}",
               'a key after an array' => "a:2:{i:0;a:0:{}{$token}i:1;}",
               'a key after an object' => "a:2:{i:0;O:8:\"stdClass\":0:{}{$token}i:1;}",
               'a property' => "O:8:\"stdClass\":1:{{$token}i:1;}",
               'a property after an array' => "O:8:\"stdClass\":2:{s:1:\"a\";a:0:{}{$token}i:1;}",
               'a key of what an object keeps' => "O:11:\"ArrayObject\":4:{{$token}i:0;i:1;a:0:{}i:2;a:0:{}i:3;N;}",
               'what follows an array' => "a:0:{}{$token}",
            ] as $place => $bytes) {
               $seen = [];
               try {
                  @unserialize($bytes);
               }
               catch (Throwable) {
                  // Refused
               }
               $seen === [] || $resolved[$place][] = $token[0];
            }
         }
      }
      finally {
         spl_autoload_unregister($record);
      }
      yield assert(
         assertion: $resolved === ['a value' => ['E', 'O', 'C']],
         description: 'unserialize() looks up no class where a key goes: ' . json_encode($resolved)
      );
   }
);
