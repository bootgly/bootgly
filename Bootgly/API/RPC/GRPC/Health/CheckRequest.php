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


/**
 * Proto3 `grpc.health.v1.HealthCheckRequest` message.
 */
final class CheckRequest extends Message
{
   // * Data
   /** Fully-qualified gRPC service name to query (`''` for overall server health). */
   #[Field(1, Types::String)]
   public string $service = '';
}
