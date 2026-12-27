<?php

declare(strict_types=1);

namespace OpenSpout\Reader\Exception;

use Throwable;

final class InvalidValueException extends ReaderException
{
    public function __construct(
        private readonly string $invalidValue,
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getInvalidValue(): string
    {
        return $this->invalidValue;
    }
}
