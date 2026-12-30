<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Proto\Fault;


/**
 * Structured failure classifications for proto3 lexing, parsing, import/symbol
 * resolution, and PHP code generation.
 */
enum Kinds: string
{
   case Syntax = 'syntax';
   case UnsupportedProto2 = 'unsupported_proto2';
   case SizeExceeded = 'size_exceeded';
   case DepthExceeded = 'depth_exceeded';
   case LimitExceeded = 'limit_exceeded';
   case ImportLimit = 'import_limit';
   case ImportNotFound = 'import_not_found';
   case CircularImport = 'circular_import';
   case PathEscape = 'path_escape';
   case DuplicateSymbol = 'duplicate_symbol';
   case UnresolvedType = 'unresolved_type';
   case InvalidField = 'invalid_field';
   case InvalidEnum = 'invalid_enum';
   case InvalidOption = 'invalid_option';
   case InvalidIdentifier = 'invalid_identifier';
   case InvalidCodegen = 'invalid_codegen';
}
