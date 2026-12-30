<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC\Health;


use Bootgly\ABI\Data\Protobuf\Field;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;


/**
 * Proto3 `grpc.health.v1.HealthCheckResponse` message.
 */
final class CheckResponse extends Message
{
   // * Data
   /** Reported serving status for the queried service. */
   #[Field(1, Types::Enum, class: Statuses::class)]
   public Statuses $status = Statuses::Unknown;
}
