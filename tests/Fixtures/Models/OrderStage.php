<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Tests\Fixtures\Models;

/**
 * Mirrors the common Laravel shape: an int-backed enum cast over an integer column,
 * where the label a person says bears no resemblance to the value stored.
 */
enum OrderStage: int
{
    case DRAFT = 0;
    case SUBMITTED = 1;
    case COMPLETED = 12;
    case CANCELLED = 2;
}
