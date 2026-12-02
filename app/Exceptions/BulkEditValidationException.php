<?php

namespace App\Exceptions;

use RuntimeException;

class BulkEditValidationException extends RuntimeException
{
    /**
     * @param  array<int, array{id: int|string, label: string, reason: string}>  $failures
     */
    public function __construct(
        string $message,
        protected array $failures = [],
        protected ?string $field = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @return array<int, array{id: int|string, label: string, reason: string}>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    public function field(): ?string
    {
        return $this->field;
    }
}
