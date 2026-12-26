<?php

namespace Demo\App;


use Demo\Net\Aliased;
use Demo\Net\Endpoint;
use Demo\Net\FullyQualified;
use Demo\Net\Inherited;
use Demo\Net\Overridden;
use Demo\Other\Endpoint as OtherEndpoint;
use Demo\Other\Upgrade as OtherUpgrade;


$extra = ['timeout' => 15];

new Endpoint();
new Endpoint(timeout: 60);
new Endpoint(
   anonymous: false,
   origins: [],
   verify: true,
   algorithm: 'RS256',
   policy: Endpoint::DEFAULT_POLICY
);
new Endpoint(
   anonymous: FALSE,
   origins: array(),
   verify: (true),
   algorithm: "RS256",
   policy: Endpoint::DEFAULT_POLICY
);
new Endpoint(false, [], true, 'RS256', Endpoint::DEFAULT_POLICY, 10);
new Endpoint(false, [], true, 'RS256', Endpoint::DEFAULT_POLICY, ...$extra);
new Endpoint(
   ...$extra,
   anonymous: false,
   origins: [],
   verify: true,
   algorithm: 'RS256',
   policy: Endpoint::DEFAULT_POLICY
);

Endpoint::connect('https://a.test');
Endpoint::connect('https://a.test', false, 0);
Endpoint::connect('https://a.test', insecure: false, depth: +0);
$Callable = Endpoint::connect(...);

new Aliased(flag: false);
new FullyQualified(open: false);
new Inherited();
new Inherited(anonymous: false);
new Overridden(anonymous: true);
new OtherUpgrade(anonymous: true);
new OtherEndpoint(fake: true);

$class = Endpoint::class;
new $class(anonymous: true);

new class (anonymous: true) extends Endpoint {
   public function __construct (bool $anonymous = false)
   {
      parent::__construct();
   }
};
