<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Schema\Contracts;

use Prolaxu\IntentQL\Metadata\ForeignKeyMetadata;
use Prolaxu\IntentQL\Metadata\IndexMetadata;
use Prolaxu\IntentQL\Schema\ColumnDefinition;

interface SchemaInspector
{
    /**
     * @return list<ColumnDefinition>
     */
    public function columns(string $table, ?string $connection = null): array;

    /**
     * @return list<IndexMetadata>
     */
    public function indexes(string $table, ?string $connection = null): array;

    /**
     * @return list<ForeignKeyMetadata>
     */
    public function foreignKeys(string $table, ?string $connection = null): array;
}
