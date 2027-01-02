<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

// Bootgly CI — preflight of one test-matrix cell.
//
// Every cell must run the suite on the same footing: the PHP it claims, the
// same extension baseline, php.ini at parity with setup-php's development
// profile, the Xdebug state and the APCu it declares, an unprivileged user, a reaping PID 1
// and an IPv6 loopback. A gap here would surface later as silent skips, or as
// failures blamed on the code, so the preflight fails loudly first and prints
// what the cell runs on.

// ! Baseline: what the framework and its suite call (ext-* checked by name)
$extensions = [
   'ctype', 'fileinfo', 'iconv', 'mbstring', 'openssl', 'pcntl', 'posix', 'readline',
   'session', 'shmop', 'simplexml', 'sockets', 'sqlite3', 'sysvsem', 'sysvshm', 'tokenizer', 'zlib',
];
$failures = [];
// ! Darwin has no procfs and no /etc/os-release: the same checks read `ps`
//   and `sw_vers` there. launchd is PID 1 and reaps orphans.
$darwin = PHP_OS_FAMILY === 'Darwin';

// ---

// ? PHP: the version this cell claims
$claimed = (string) getenv('BOOTGLY_CI_PHP');
$major = PHP_MAJOR_VERSION;
$minor = PHP_MINOR_VERSION;
$running = "{$major}.{$minor}";
if ($claimed !== '' && $claimed !== $running) {
   $failures[] = "the cell claims PHP {$claimed} but runs PHP {$running}";
}

// ? Extensions and build features
foreach ($extensions as $extension) {
   if (extension_loaded($extension) === false) {
      $failures[] = "ext-{$extension} is not loaded";
   }
}
if (defined('PASSWORD_ARGON2ID') === false) {
   $failures[] = 'PASSWORD_ARGON2ID is undefined (PHP built without Argon2)';
}

// ? APCu: a cell that declares it (BOOTGLY_CI_APCU=1) runs the APCu Cache
//   specs, which skip silently without ext-apcu and apc.enable_cli
$APCu = (string) getenv('BOOTGLY_CI_APCU');
if (in_array($APCu, ['', '0', '1'], true) === false) {
   $failures[] = "BOOTGLY_CI_APCU is '{$APCu}', not 0 or 1";
}
else if ($APCu === '1') {
   if (extension_loaded('apcu') === false) {
      $failures[] = 'ext-apcu is not loaded (BOOTGLY_CI_APCU=1)';
   }
   else if (apcu_enabled() === false) {
      $failures[] = 'APCu is not enabled for the CLI: apc.enable_cli is off (BOOTGLY_CI_APCU=1)';
   }
}

// ? Io\Poll: PHP 8.6+ cells must expose the native Io\Poll extension so Poll
//   suites never silently fall back to Select or skip (TEST-89)
$requirePoll = (string) getenv('BOOTGLY_REQUIRE_IO_POLL');
if (in_array($requirePoll, ['', '0', '1'], true) === false) {
   $failures[] = "BOOTGLY_REQUIRE_IO_POLL is '{$requirePoll}', not 0 or 1";
}
else if (($requirePoll === '1' || PHP_VERSION_ID >= 80600 || ($claimed !== '' && version_compare($claimed, '8.6', '>='))) && class_exists('Io\\Poll\\Context') === false) {
   $failures[] = 'Io\\Poll\\Context is unavailable on a cell that requires Io\\Poll (PHP 8.6+ / BOOTGLY_REQUIRE_IO_POLL=1)';
}

// ? php.ini parity with setup-php `ini-file: development` + `disable_functions=""`
if (error_reporting() !== E_ALL) {
   $failures[] = 'error_reporting is not E_ALL';
}
if (ini_get('zend.assertions') !== '1') {
   $failures[] = 'zend.assertions is not 1';
}
if (ini_get('disable_functions') !== '') {
   $failures[] = 'disable_functions is not empty';
}
if (in_array(ini_get('display_errors'), ['', '0', 'Off', 'off'], true)) {
   $failures[] = 'display_errors is off';
}
if (ini_get('memory_limit') !== '-1') {
   $failures[] = 'memory_limit is not -1';
}

// ? The published image: every cell that runs on it verifies what it ships. A
//   non-thread-safe PHP (the Skills of an MCP server refuse a ZTS one, and
//   `php:8.6-cli-*` is ZTS), OPcache on for the CLI, and the JIT that this PHP
//   gets right: off on 8.5, `1054` from 8.6 (zz-bootgly.ini says why).
//   BOOTGLY_CI_JIT=0 (docker-image, docker-image-arm) then runs `bootgly test` on that
//   php.ini as it is; BOOTGLY_CI_JIT=1 (the canary docker-image-jit) runs it
//   with `-d opcache.jit=tracing`: that must work here too, or the canary would
//   test nothing.
$CIJIT = (string) getenv('BOOTGLY_CI_JIT');
if (in_array($CIJIT, ['', '0', '1'], true) === false) {
   $failures[] = "BOOTGLY_CI_JIT is '{$CIJIT}', not 0 or 1";
}
else if ($CIJIT === '0' || $CIJIT === '1') {
   if ((bool) PHP_ZTS) {
      $failures[] = "PHP is thread-safe (ZTS): the image must ship a non-thread-safe build (BOOTGLY_CI_JIT={$CIJIT})";
   }
   if (filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL) === false) {
      $failures[] = "opcache.enable is not enabled in shipped php.ini (BOOTGLY_CI_JIT={$CIJIT})";
   }
   if (filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL) === false) {
      $failures[] = "opcache.enable_cli is not enabled in shipped php.ini (BOOTGLY_CI_JIT={$CIJIT})";
   }
   $opcacheStatus = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
   $jitStatus = is_array($opcacheStatus) && is_array($opcacheStatus['jit'] ?? null)
      ? $opcacheStatus['jit']
      : null;
   $mode = (string) ini_get('opcache.jit');
   $shipped = PHP_VERSION_ID < 80600 ? 'disable' : '1054';
   if ($mode !== $shipped || $jitStatus === null || ($jitStatus['on'] ?? false) !== ($shipped !== 'disable')) {
      $on = ($jitStatus['on'] ?? false) === true ? 'on' : 'off';
      $failures[] = "opcache.jit is '{$mode}' in shipped php.ini and the JIT is {$on}: on PHP {$running} the image must ship '{$shipped}' (BOOTGLY_CI_JIT={$CIJIT})";
   }
   if ($shipped === '1054') {
      foreach ([
         'opcache.jit_hot_func' => '48',
         'opcache.jit_hot_return' => '64',
         'opcache.jit_max_exit_counters' => '32768',
      ] as $setting => $expected) {
         $actual = (string) ini_get($setting);
         if ($actual !== $expected) {
            $failures[] = "{$setting} is '{$actual}' in shipped php.ini: on PHP {$running} the image must ship '{$expected}' (BOOTGLY_CI_JIT={$CIJIT})";
         }
      }
   }
   if ($CIJIT === '1') {
      exec(escapeshellarg(PHP_BINARY) . " -d opcache.jit=tracing -r 'exit((opcache_get_status(false)[\"jit\"][\"on\"] ?? false) === true ? 0 : 1);'", $answer, $code);
      if ($code !== 0) {
         $failures[] = '`-d opcache.jit=tracing` does not turn the JIT on (BOOTGLY_CI_JIT=1)';
      }
   }
}

// ? Xdebug: what the cell declares (BOOTGLY_CI_XDEBUG=1: loaded in coverage
//   mode; 0 or unset: absent). It slows every case and switches branches of
//   the suite, so an image must not add or drop it unnoticed.
$declared = (string) getenv('BOOTGLY_CI_XDEBUG');
$modes = function_exists('xdebug_info') ? xdebug_info('mode') : [];
$modes = is_string($modes) ? explode(',', $modes) : (array) $modes;
if (in_array($declared, ['', '0', '1'], true) === false) {
   $failures[] = "BOOTGLY_CI_XDEBUG is '{$declared}', not 0 or 1";
}
else if ($declared === '1' && in_array('coverage', $modes, true) === false) {
   $failures[] = 'the cell declares Xdebug in coverage mode, but it is not loaded in that mode';
}
else if ($declared !== '1' && extension_loaded('xdebug')) {
   $failures[] = 'Xdebug is loaded, but the cell declares none (BOOTGLY_CI_XDEBUG=1 keeps it)';
}

// ? Process: unprivileged, under a PID 1 that reaps orphans (TEST-11)
if (posix_geteuid() === 0) {
   $failures[] = 'running as root: the suite must run unprivileged';
}
$init = $darwin
   ? basename(trim((string) shell_exec('ps -o comm= -p 1 2>/dev/null')))
   : trim((string) @file_get_contents('/proc/1/comm'));
$inits = $darwin
   ? ['launchd']
   : ['systemd', 'init', 'docker-init', 'tini', 'dumb-init', 'catatonit'];
if (in_array($init, $inits, true) === false) {
   $failures[] = "PID 1 is '{$init}', not an init: orphans would never be reaped";
}

// ? Network: IPv6 loopback, TCP and UDP
foreach (['tcp', 'udp'] as $transport) {
   $flags = $transport === 'udp'
      ? STREAM_SERVER_BIND
      : STREAM_SERVER_BIND | STREAM_SERVER_LISTEN;
   $socket = @stream_socket_server("{$transport}://[::1]:0", $code, $message, $flags);
   if ($socket === false) {
      $failures[] = "cannot bind {$transport}://[::1]:0 ({$message})";
      continue;
   }
   fclose($socket);
}

// ---

// @ Report what the cell runs on
if ($darwin) {
   $product = trim((string) shell_exec('sw_vers -productVersion 2>/dev/null'));
   $system = "macOS {$product}";
   $libc = 'libSystem';
   // Kernel limits the macOS port works against (SysV shm, accept backlog,
   // AF_UNIX and UDP datagram caps)
   $sysctls = 'kern.sysv.shmmax kern.sysv.shmall kern.ipc.somaxconn kern.maxfilesperproc net.local.dgram.maxdgram net.local.dgram.recvspace net.inet.udp.maxdgram';
   $tunables = trim((string) shell_exec("sysctl {$sysctls} 2>/dev/null"));
   echo 'preflight: ', str_replace("\n", ' · ', $tunables), "\n";
}
else {
   $release = @parse_ini_file('/etc/os-release');
   $system = is_array($release) ? ($release['PRETTY_NAME'] ?? 'unknown') : 'unknown';
   $libc = glob('/lib/ld-musl-*.so.1') !== [] ? 'musl' : 'glibc';
}
$kernel = php_uname('r');
$machine = php_uname('m');
$version = PHP_VERSION;
$build = (bool) PHP_ZTS ? 'ZTS' : 'NTS';
$loop = class_exists('Io\\Poll\\Context') ? 'Io\\Poll' : 'stream_select()';
$user = posix_getpwuid(posix_geteuid());
$account = is_array($user) ? $user['name'] : 'NO PASSWD ENTRY';
$UID = posix_geteuid();
$limits = posix_getrlimit();
$files = is_array($limits) ? $limits['soft openfiles'] : 'unknown';
$INI = php_ini_loaded_file() ?: '(none)';
$scanned = str_replace(["\n", ' '], '', (string) php_ini_scanned_files());
$CLI = ini_get('opcache.enable_cli') ?: '0';
$JIT = ini_get('opcache.jit') ?: 'unset';
$JITNote = $CIJIT === '1' ? ' (test run: opcache.jit=tracing)' : '';
$enabled = implode(',', $modes) ?: 'off';
$xdebug = extension_loaded('xdebug') ? $enabled : 'absent';
$readline = defined('READLINE_LIB') ? READLINE_LIB : 'unknown';
$iconv = defined('ICONV_IMPL') ? ICONV_IMPL : 'unknown';

echo <<<REPORT
preflight: {$system} · {$libc} · kernel {$kernel} · {$machine}
preflight: PHP {$version} {$build} · loop {$loop} · user {$account} ({$UID}) · PID 1 {$init} · nofile {$files}
preflight: php.ini {$INI} · scanned {$scanned}
preflight: opcache.enable_cli={$CLI} opcache.jit={$JIT}{$JITNote} · xdebug {$xdebug} · readline {$readline} · iconv {$iconv}

REPORT;

// ---

// ?: Fail loudly, naming every gap at once
if ($failures !== []) {
   foreach ($failures as $failure) {
      echo "::error::preflight: {$failure}\n";
   }

   exit(1);
}

// :
echo "preflight: OK\n";
