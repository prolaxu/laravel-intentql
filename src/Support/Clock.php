<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Support;

use Carbon\CarbonImmutable;

interface Clock
{
    public function now(): CarbonImmutable;
}
