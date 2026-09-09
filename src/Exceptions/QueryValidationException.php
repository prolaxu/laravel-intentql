<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Exceptions;

class QueryValidationException extends IntentQLException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(private readonly array $errors)
    {
        parent::__construct('The generated query definition is invalid: '.implode(' ', $errors));
    }

    /**
     * @param  list<string>  $errors
     */
    public static function withErrors(array $errors): self
    {
        return new self($errors);
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
