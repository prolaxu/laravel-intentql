<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema;

final readonly class ColumnDefinition
{
    /**
     * @param  list<string>  $allowedValues
     */
    public function __construct(
        public string $name,
        public string $type,
        public string $typeName,
        public bool $nullable,
        public ?string $comment = null,
        public array $allowedValues = [],
    ) {}
}
