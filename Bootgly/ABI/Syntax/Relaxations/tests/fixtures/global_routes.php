<?php

use Demo\Net\Endpoint;


$Safe = new Endpoint();
$Unsafe = new Endpoint(anonymous: true);
