<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Facades;

use Illuminate\Support\Facades\Facade;
use Prolaxu\IntentQL\IntentQLManager;

/**
 * @method static \Prolaxu\IntentQL\PendingQuery for(class-string<\Illuminate\Database\Eloquent\Model> $model)
 * @method static \Prolaxu\IntentQL\Metadata\EntityMetadata inspect(class-string<\Illuminate\Database\Eloquent\Model> $model)
 * @method static void clearSchemaCache(?string $model = null)
 * @method static \Prolaxu\IntentQL\AI\Contracts\LanguageModel provider(?string $name = null)
 * @method static IntentQLManager extend(string $name, \Closure $factory)
 * @method static \Prolaxu\IntentQL\AI\Providers\FakeLanguageModel fake(array $responses = [])
 * @method static \Prolaxu\IntentQL\AI\Contracts\LanguageModel swap(\Prolaxu\IntentQL\AI\Contracts\LanguageModel $planner)
 * @method static void forgetOverride()
 * @method static \Prolaxu\IntentQL\Runtime\QueryPipeline pipeline()
 * @method static \Prolaxu\IntentQL\Validation\QueryConstraints defaultConstraints()
 *
 * @see IntentQLManager
 */
final class IntentQL extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return IntentQLManager::class;
    }
}
