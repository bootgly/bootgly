<?php

namespace Demo\R3Cases;


use Demo\Net\Endpoint;
use Demo\R2Override\SafeOverrideTrait;


// @ R3S-03: anonymous subclass using cross-file unmarked SafeOverrideTrait when $withTraits === false
new class (anonymous: true) extends Endpoint {
   use SafeOverrideTrait;
};
