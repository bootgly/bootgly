<?php

namespace ScopeA {
   use Demo\Net\Endpoint;

   new Endpoint(anonymous: true);
}

namespace ScopeB {
   use Demo\Other\Upgrade as Endpoint;

   new Endpoint(anonymous: true);
}
