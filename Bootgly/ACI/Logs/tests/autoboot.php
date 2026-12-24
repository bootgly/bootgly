<?php

namespace Bootgly\ACI\Logs;

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      // # Levels + Record
      '1.1-levels',
      '1.2-record',
      // # Logger pipeline
      '2.1-logger-dispatch',
      '2.2-logger-validation',
      // # Formatters
      '3.1-formatter-line',
      '3.2-formatter-json',
      // # Processors
      '4.1-processors',
      // # Filters
      '5.1-filters',
      // # Handlers
      '6.1-handlers',
      // # File rotation
      '7.1-file-rotation',
      // # Viewer transport primitives (Record::import, Filter/Search, Handler/Pipe)
      '8.1-record-import',
      '8.2-filter-search',
      '8.3-handler-pipe',
      // # Live viewer
      '8.4-viewer',
      '8.5-viewer-detail',
      // # Provenance (project + instance fields)
      '9.1-record-provenance',
      '9.2-file-project-placeholder',
      '9.3-record-instance',
      // # A sink never appends through a planted symbolic link
      '9.4-file-symlink-refusal',
      '9.5-memory-handler',
      '9.6-syslog-handler',
      '9.7-file-overflow-uid',
      // # Backlog (persisted-log reading + file-follow)
      '10.1-backlog-scan',
      '10.2-backlog-merge',
      '10.3-backlog-follow',
      // # Terminal control sequences never reach the operator (M9)
      '3.3-formatter-controls',
      '8.6-viewer-controls',
      // # 1.0.x: rotation under the append lock
      '7.2-file-rotation-lock',
      '7.3-file-rotation-policy',
      // # 1.3.x: Display::NONE mutes only the Stream handlers
      '2.3-logger-display-none',
      // # 1.5.x: a lost creation race never creates through a dangling link
      '9.8-file-creation-race',
      // # 1.5.x: where hard links fail, a log is created in place only in a directory nobody else can write
      '9.9-file-linkless-creation',
      // # 1.5.0: Backlog discovers storage/projects/<scope>/logs and storage/logs/<project> without following symlinks
      '10.4-backlog-project-discovery',
      // # 1.5.8: what a refused storage loses is reported with its remedy
      '9.10-file-refused-storage',
   ]
);
