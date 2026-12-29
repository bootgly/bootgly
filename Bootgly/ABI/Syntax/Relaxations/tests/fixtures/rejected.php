<?php

namespace Demo\App;


use Demo\Net;
use Demo\Net\Aliased;
use Demo\Net\Endpoint;
use Demo\Net\Endpoint as EP;
use Demo\Net\FullyQualified;
use Demo\Net\Inherited;


$flag = false;
$origin = 'https://app.test';
$cfg = ['origins' => []];
$args = [];

new Endpoint(anonymous: true);
new Endpoint(origins: ['*']);
new Endpoint(origins: ['https://app.test']);
new Endpoint(anonymous: $flag);
new Endpoint(origins: $cfg['origins']);
new Endpoint(origins: [$origin]);
new Endpoint(true);
new Endpoint(false, ['*']);
new Endpoint(verify: false);
new Endpoint(algorithm: null);
Endpoint::require('https://a.test', false);
Endpoint::connect('http://a.test', insecure: true);
Endpoint::connect('http://a.test', false, 2);
new EP(anonymous: true);
new \Demo\Net\Endpoint(anonymous: true);
new Net\Endpoint(anonymous: true);
new Aliased(flag: true);
new FullyQualified(open: true);
new Inherited(anonymous: true);
new class (anonymous: true) extends Endpoint {};
wrap(new Endpoint(anonymous: true));
new Aliased(...$args);

class SubEndpoint extends Endpoint
{
   public function __construct ()
   {
      parent::__construct(anonymous: true);
      self::connect('http://a.test', insecure: true);
      static::connect('http://a.test', depth: 1);
   }
}

$AnonWithClosure = new class (static function () { return 1; }) extends Endpoint {
   public function __construct (callable $fn)
   {
      parent::__construct(origins: ['*']);
   }
};
