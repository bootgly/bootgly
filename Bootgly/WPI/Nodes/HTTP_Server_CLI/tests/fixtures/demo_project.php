<?php
/*
 * The project of the suites whose cases write in it: a copy of the Demo project,
 * so the tracked one stays as it is, for a killed run and for whoever reads the
 * checkout meanwhile.
 *
 * Returns the `Project` of the copy, which goes away with the process that made it.
 */

use function Bootgly\ABI\copy_recursively;
use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Temporaries;


// ! The path that `realpath()` gives, as the checks of the server compare it
$root = (string) realpath(Temporaries::reserve('demo-project'));
$source = BOOTGLY_ROOT_DIR . 'projects/Demo/HTTP_Server_CLI';
foreach (array_diff((array) scandir($source), ['.', '..', 'storage']) as $entry) {
   is_dir("{$source}/{$entry}")
      ? copy_recursively("{$source}/{$entry}", "{$root}/{$entry}")
      : copy("{$source}/{$entry}", "{$root}/{$entry}");
}

// ? A fork of this process ends without taking the copy away from it
$owner = getmypid();
register_shutdown_function(static function () use ($owner, $root): void {
   if (getmypid() === $owner) {
      remove_recursively($root);
   }
});

$Project = require "{$root}/HTTP_Server_CLI.Project.php";
// ! Derived from where the file is: the state files and the commands know the project by this name
$Project->folder = 'Demo/HTTP_Server_CLI';

// :
return $Project;
