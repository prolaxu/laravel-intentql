<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Tests\Fixtures\Models;

class EagerOrder extends Order
{
    protected $with = ['customer'];
}
