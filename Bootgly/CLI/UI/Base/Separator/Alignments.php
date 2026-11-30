<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\UI\Base\Separator;


/**
 * Where a Separator places its title along the line.
 */
enum Alignments
{
   /** Two glyphs, then the title, then the fill */
   case Left;
   /** The title centered — an odd leftover column goes to the right side */
   case Center;
   /** The fill, then the title, then two glyphs */
   case Right;
}
