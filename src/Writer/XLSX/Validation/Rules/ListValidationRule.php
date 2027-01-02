<?php

declare(strict_types=1);

namespace OpenSpout\Writer\XLSX\Validation\Rules;

use InvalidArgumentException;
use OpenSpout\Writer\XLSX\Validation\CellReference;
use OpenSpout\Writer\XLSX\Validation\DataValidationRuleInterface;
use OpenSpout\Writer\XLSX\Validation\SerializedValidationRule;
use OpenSpout\Writer\XLSX\Validation\ValidationRuleType;

final readonly class ListValidationRule implements DataValidationRuleInterface
{
    /**
     * @param CellReference|non-empty-list<non-empty-string> $value
     */
    public function __construct(
        public array|CellReference $value,
    ) {
        if ($this->value instanceof CellReference) {
            return;
        }
        foreach ($this->value as $option) {
            if (!str_contains($option, ',')) {
                continue;
            }

            throw new InvalidArgumentException(
                \sprintf(
                    "List validation option '%s' contains a comma, which is not allowed as it is used as a delimiter.",
                    $option,
                )
            );
        }
    }

    public function getValidationRuleType(): ValidationRuleType
    {
        return ValidationRuleType::List;
    }

    public function serialize(): SerializedValidationRule
    {
        if ($this->value instanceof CellReference) {
            return new SerializedValidationRule(
                type: $this->getValidationRuleType()->value,
                operator: null,
                formula1: $this->value->serialize(),
            );
        }

        return new SerializedValidationRule(
            type: $this->getValidationRuleType()->value,
            operator: null,
            formula1: '"'.implode(',', array_map(
                // in a formula, a double quote inside a string is written twice
                static fn (string $o): string => htmlspecialchars(str_replace('"', '""', $o), ENT_XML1 | ENT_DISALLOWED | ENT_SUBSTITUTE, 'UTF-8'),
                $this->value,
            )).'"',
        );
    }
}
