<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC;


/**
 * Canonical gRPC call cardinalities.
 */
enum Calls: string
{
   case Unary = 'unary';
   case ServerStream = 'server_stream';
   case ClientStream = 'client_stream';
   case BidiStream = 'bidi_stream';
}
