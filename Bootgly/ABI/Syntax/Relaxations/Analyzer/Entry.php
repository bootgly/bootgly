<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Syntax\Relaxations\Analyzer;


/**
 * One `#[Relaxation]` parameter recorded during the declaration pass.
 */
final class Entry
{
   // * Config
   /** Canonical declaring class FQCN without a leading backslash */
   public readonly string $class;
   /** Declaring method name as written (for example `__construct` or `validate`) */
   public readonly string $method;
   /** Parameter name without its leading `$` */
   public readonly string $name;
   /** 0-based positional index in the parameter list */
   public readonly int $position;
   /** Canonical secure default value, or null when the parameter has no statically-normalizable default */
   public readonly null|string $default;
   /** Optional description from `#[Relaxation('...')]`, empty when omitted */
   public readonly string $description;
   /** Absolute path of the declaring file */
   public readonly string $file;
   /** 1-based source line of the parameter declaration */
   public readonly int $line;


   /**
    * @param string $class Canonical declaring class FQCN without a leading backslash
    * @param string $method Declaring method name as written
    * @param string $name Parameter name without `$`
    * @param int $position 0-based positional index in the parameter list
    * @param null|string $default Canonical secure default, or null when absent/dynamic
    * @param string $description Optional description from `#[Relaxation('...')]`
    * @param string $file Absolute path of the declaring file
    * @param int $line 1-based source line of the parameter declaration
    */
   public function __construct (
      string $class,
      string $method,
      string $name,
      int $position,
      null|string $default,
      string $description,
      string $file,
      int $line
   )
   {
      // * Config
      $this->class = $class;
      $this->method = $method;
      $this->name = $name;
      $this->position = $position;
      $this->default = $default;
      $this->description = $description;
      $this->file = $file;
      $this->line = $line;
   }
}
