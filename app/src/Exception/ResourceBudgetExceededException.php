<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

final class ResourceBudgetExceededException extends RuntimeException
{
    public function __construct(private readonly string $resource)
    {
        parent::__construct(sprintf('Project trends exceeded the %s budget.', $resource));
    }

    public function resource(): string
    {
        return $this->resource;
    }
}
