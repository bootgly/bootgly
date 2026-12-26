<?php

namespace Demo\EdgeTraits;


use Demo\Edge\BaseRelaxedTrait;


trait NestedRelaxedTrait
{
   use BaseRelaxedTrait;
}

class TraitConsumer
{
   use NestedRelaxedTrait;
}
