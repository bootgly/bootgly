<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Syntax;


use Bootgly\ABI\Syntax\Analyzers\Result;
use Bootgly\ABI\Syntax\Relaxations\Analyzer;
use Bootgly\ABI\Syntax\Relaxations\Analyzer\Index;


/**
 * `Rules::Relaxations` — flags static call sites that pass a non-default or
 * dynamic value to a parameter marked `#[Relaxation]` without a recorded
 * `Exemption` in `bootgly.Lint.php`. Two-pass (declaration index, then call
 * sites), check-only.
 */
class Relaxations extends Analyzers
{
   // * Data
   private readonly Analyzer $Analyzer;

   // * Metadata
   /** Total number of `#[Relaxation]` parameter declarations currently indexed */
   public int $declarations {
      get => $this->Analyzer->Index->count;
   }


   /**
    * @param null|Index $Index Optional pre-built declaration index
    */
   public function __construct (null|Index $Index = null)
   {
      // * Data
      $this->Analyzer = new Analyzer($Index);
   }

   /**
    * Index `#[Relaxation]` parameter declarations across the given PHP files (Pass 1).
    *
    * @param array<int,string> $files Absolute paths to PHP files
    *
    * @return int Total number of indexed `#[Relaxation]` parameters
    */
   public function index (array $files): int
   {
      return $this->Analyzer->index($files);
   }

   /**
    * Analyze a PHP file for unexempted security-relaxation arguments (Pass 2).
    *
    * @param string $file Absolute path to the PHP file
    *
    * @return Result
    */
   public function analyze (string $file): Result
   {
      return $this->Analyzer->analyze($file);
   }
}
