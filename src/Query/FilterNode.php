<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Query;

interface FilterNode
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
