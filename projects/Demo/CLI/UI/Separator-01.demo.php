<?php
namespace Bootgly\CLI;

use const Bootgly\CLI;
use Bootgly\CLI\UI\Base\Frame\Borders;
use Bootgly\CLI\UI\Base\Separator;
use Bootgly\CLI\UI\Base\Separator\Alignments;

$Output = CLI->Terminal->Output;
$Output->reset();

$Output->render(<<<OUTPUT
/* @*:
 * @#green: Bootgly CLI UI - Separator component @;
 * @#yellow: @@: Demo 63 - Example #1 - titled full-width lines @;
 * {$location}
 */\n\n
OUTPUT);

// @ A plain line — the terminal's width (80 columns when unknown)
$Separator = new Separator($Output);
$Separator->render();

$Output->write("\n");

// @ A title placed left, centered or right
$Separator->title = 'Build';
$Separator->Alignment = Alignments::Left;
$Separator->render();

$Separator->title = 'Tests';
$Separator->Alignment = Alignments::Center;
$Separator->render();

$Separator->title = 'Deploy';
$Separator->Alignment = Alignments::Right;
$Separator->render();

$Output->write("\n");

// @ Glyph sets from the Frame borders — and a color for the line
$Separator->Alignment = Alignments::Center;
$Separator->glyph = Borders::Double;
$Separator->color = '@#cyan:';
$Separator->title = '@#White:Double@;';
$Separator->render();

$Separator->glyph = Borders::Heavy;
$Separator->color = '@#yellow:';
$Separator->title = '@#White:Heavy@;';
$Separator->render();

// @ Any glyph string repeats as a pattern
$Separator->glyph = '·•';
$Separator->color = '@#magenta:';
$Separator->title = 'Pattern';
$Separator->render();

$Output->write("\n");

// @ A fixed width — and a title too wide for it is cropped, never wrapped
$Separator->glyph = Borders::Sharp;
$Separator->color = '@#Black:';
$Separator->width = 32;
$Separator->title = 'A very long title that cannot fit in thirty-two columns';
$Separator->render();

$Separator->title = '日本語のとても長いタイトルです (wide)';
$Separator->render();
