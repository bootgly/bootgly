<?php


use Bootgly\ABI\IO\FS\File;
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ABI\Templates\Template;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'It should recompile only when the source mtime reaches the cache mtime',
   test: new Assertions(function () {
      // !
      $storage = Config::locate() . '/templates/';
      $file = sys_get_temp_dir() . '/bootgly-' . uniqid('', true) . '.template.php';
      // The cache entry is identified by observation, not by rebuilding the key: it also
      // carries the compiler identity (see BUGS TPL-15), which this spec does not pin.
      $before = array_flip(glob($storage . '*.php') ?: []);

      // @ Valid
      // First render compiles
      file_put_contents($file, 'version A');

      $Template1 = new Template(new File($file));
      $Template1->render();

      yield new Assertion(
         description: 'First render compiles the template',
         fallback: "Template #1: output does not match: \n`" . $Template1->output . '`'
      )
         ->assert(
            actual: $Template1->output,
            expected: 'version A'
         );

      // Source older than cache -> warm cache is reused (content change ignored)
      file_put_contents($file, 'version B');
      touch($file, time() - 10);

      $Template2 = new Template(new File($file));
      $Template2->render();

      yield new Assertion(
         description: 'Older source keeps the warm cache',
         fallback: "Template #2: output does not match: \n`" . $Template2->output . '`'
      )
         ->assert(
            actual: $Template2->output,
            expected: 'version A'
         );

      // Source newer than cache -> recompiled
      touch($file, time() + 10);

      $Template3 = new Template(new File($file));
      $Template3->render();

      yield new Assertion(
         description: 'Newer source invalidates the cache',
         fallback: "Template #3: output does not match: \n`" . $Template3->output . '`'
      )
         ->assert(
            actual: $Template3->output,
            expected: 'version B'
         );

      // @ OPcache file_update_protection backdating via atomic File::replace()
      $protection = (int) ini_get('opcache.file_update_protection');
      if ($protection > 0) {
         $originalRequestTime = $_SERVER['REQUEST_TIME'] ?? null;
         $fileBackdate = sys_get_temp_dir() . '/bootgly-' . uniqid('', true) . '.template.php';
         $fileFresh = sys_get_temp_dir() . '/bootgly-' . uniqid('', true) . '.template.php';
         try {
            $requestTime = time() + 100;
            $_SERVER['REQUEST_TIME'] = $requestTime;
            $safeMtime = $requestTime - $protection - 1;

            // Older source (< $safeMtime) -> compiled cache is stamped atomically to $safeMtime
            file_put_contents($fileBackdate, 'backdated A');
            touch($fileBackdate, $safeMtime - 30);
            $beforeBackdate = array_flip(glob($storage . '*.php') ?: []);
            $TemplateBackdate = new Template(new File($fileBackdate));
            $TemplateBackdate->render();
            $createdBackdate = array_keys(array_diff_key(array_flip(glob($storage . '*.php') ?: []), $beforeBackdate));
            $backdateCache = $createdBackdate[0] ?? '';
            clearstatcache(true, $backdateCache);

            yield new Assertion(
               description: 'Older source stamps cache mtime to REQUEST_TIME - protection - 1',
               fallback: "Expected cache mtime {$safeMtime}, got " . ($backdateCache !== '' ? (string) @filemtime($backdateCache) : 'none')
            )
               ->assert(
                  actual: $backdateCache !== '' && @filemtime($backdateCache) === $safeMtime,
                  expected: true
               );

            // Pre-existing warm cache whose mtime > $safeMtime (not OPcached) is
            // stamped back down to $safeMtime via fd without recompiling from disk
            if ($backdateCache !== '' && function_exists('opcache_is_script_cached') && opcache_is_script_cached($backdateCache) === false) {
               touch($backdateCache, $safeMtime + 5);
               clearstatcache(true, $backdateCache);
               $TemplateWarm = new Template(new File($fileBackdate));
               $TemplateWarm->render();
               clearstatcache(true, $backdateCache);

               yield new Assertion(
                  description: 'Warm cache newer than cutoff is stamped to safeMtime without creating a new file',
                  fallback: "Expected warm cache mtime {$safeMtime} and output `backdated A`, got mtime=" . (string) @filemtime($backdateCache) . " output=`{$TemplateWarm->output}`"
               )
                  ->assert(
                     actual: $TemplateWarm->output === 'backdated A' && @filemtime($backdateCache) === $safeMtime,
                     expected: true
                  );
            }

            // Race guard: unlinking the cache file between lstat() and stamp() must
            // never recreate an empty 0-byte trusted cache file (O_RDONLY / no O_CREAT)
            if ($backdateCache !== '') {
               clearstatcache(true, $backdateCache);
               $staleState = @lstat($backdateCache);
               @unlink($backdateCache);
               if (is_array($staleState)) {
                  (function () use ($backdateCache, $staleState, $safeMtime): void {
                     $this->stamp($backdateCache, $staleState, $safeMtime);
                  })->call($TemplateBackdate);
               }
               clearstatcache(true, $backdateCache);

               yield new Assertion(
                  description: 'stamp() never recreates a cache file deleted between lstat() and stamp()',
                  fallback: "Cache file `{$backdateCache}` was unexpectedly recreated after unlink"
               )
                  ->assert(
                     actual: file_exists($backdateCache),
                     expected: false
                  );
            }

            // Editing the source past $safeMtime still invalidates the backdated cache
            file_put_contents($fileBackdate, 'backdated B');
            touch($fileBackdate, $safeMtime + 10);
            $TemplateBackdate2 = new Template(new File($fileBackdate));
            $TemplateBackdate2->render();

            yield new Assertion(
               description: 'Source edit past backdated mtime invalidates cache',
               fallback: "Expected `backdated B`, got `{$TemplateBackdate2->output}`"
            )
               ->assert(
                  actual: $TemplateBackdate2->output,
                  expected: 'backdated B'
               );

            // Newer source (>= $safeMtime) -> cache must NOT be backdated below source mtime
            $freshSourceMtime = $safeMtime + 5;
            file_put_contents($fileFresh, 'fresh A');
            touch($fileFresh, $freshSourceMtime);
            $beforeFresh = array_flip(glob($storage . '*.php') ?: []);
            $TemplateFresh = new Template(new File($fileFresh));
            $TemplateFresh->render();
            $createdFresh = array_keys(array_diff_key(array_flip(glob($storage . '*.php') ?: []), $beforeFresh));
            $freshCache = $createdFresh[0] ?? '';
            clearstatcache(true, $freshCache);

            yield new Assertion(
               description: 'Source newer than cutoff is not backdated',
               fallback: "Cache mtime was unexpectedly backdated to {$safeMtime}"
            )
               ->assert(
                  actual: $freshCache !== '' && @filemtime($freshCache) !== $safeMtime,
                  expected: true
               );
         }
         finally {
            if ($originalRequestTime === null) {
               unset($_SERVER['REQUEST_TIME']);
            }
            else {
               $_SERVER['REQUEST_TIME'] = $originalRequestTime;
            }
            @unlink($fileBackdate);
            @unlink($fileFresh);
         }
      }

      // @ Invalid
      // ...

      // ! Cleanup
      @unlink($file);
      foreach (array_keys(array_diff_key(array_flip(glob($storage . '*.php') ?: []), $before)) as $cache) {
         @unlink($cache);
      }
   })
);
