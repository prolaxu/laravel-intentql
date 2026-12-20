<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Console;

use Illuminate\Console\Command;
use Prolaxu\IntentQL\IntentQLManager;

final class ClearSchemaCacheCommand extends Command
{
    protected $signature = 'intentql:clear';

    protected $description = 'Clear the cached IntentQL schema metadata';

    public function handle(IntentQLManager $intentql): int
    {
        $intentql->clearSchemaCache();
        $this->components->info('IntentQL schema cache cleared.');

        return self::SUCCESS;
    }
}
