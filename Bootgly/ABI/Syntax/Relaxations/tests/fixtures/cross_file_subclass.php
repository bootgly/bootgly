<?php

namespace Demo\EdgeSub;


use Demo\Net\Endpoint;
use Demo\Net\Endpoint as ParentAlias;
use Demo\Net\Inherited;


class CrossFileSub extends Endpoint
{}

class CrossFileGrandchild extends Inherited
{}

class AliasedCrossSub extends ParentAlias
{}
