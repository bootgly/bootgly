<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\RPC_Client_CLI;


use SensitiveParameter;

use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;


/**
 * Completed unary or client-streaming gRPC reply carrying the decoded response
 * message, canonical terminal `Status`, initial server `Metadata`, and trailing
 * server `Metadata`.
 *
 * Both `$Headers` and `$Trailers` redact credentials and `-bin` values on debug
 * dumps via `Metadata`'s `Redactable` contract.
 *
 * @template T of Message
 */
final class Reply
{
   use Redactable;


   // * Config
   /**
    * Decoded protobuf response message.
    *
    * @var T
    */
   #[Secret]
   public readonly Message $Message;
   /** Canonical terminal gRPC `Status` (`Codes::Ok`). */
   public readonly Status $Status;
   /** Initial server response metadata (ASCII and `-bin` entries). */
   public readonly Metadata $Headers;
   /** Trailing server response metadata (ASCII and `-bin` entries). */
   public readonly Metadata $Trailers;


   /**
    * @param T $Message Decoded protobuf response message.
    * @param Status $Status Terminal gRPC status (`Codes::Ok`).
    * @param null|Metadata $Headers Optional initial server metadata.
    * @param null|Metadata $Trailers Optional trailing server metadata.
    */
   public function __construct (
      #[SensitiveParameter] Message $Message,
      Status $Status,
      #[SensitiveParameter] null|Metadata $Headers = null,
      #[SensitiveParameter] null|Metadata $Trailers = null,
   )
   {
      // * Config
      $this->Message = $Message;
      $this->Status = $Status;
      $this->Headers = $Headers ?? new Metadata;
      $this->Trailers = $Trailers ?? new Metadata;
   }
}
