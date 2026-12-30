<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC\Health\CheckResponse;


/**
 * Proto3 `grpc.health.v1.HealthCheckResponse.ServingStatus` enum.
 */
enum Statuses: int
{
   case Unknown = 0;
   case Serving = 1;
   case NotServing = 2;
   case ServiceUnknown = 3;
}
