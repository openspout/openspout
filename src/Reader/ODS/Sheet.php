<?php

declare(strict_types=1);

namespace OpenSpout\Reader\ODS;

use OpenSpout\Reader\SheetWithVisibilityInterface;

/**
 * @implements SheetWithVisibilityInterface<RowIterator>
 */
final readonly class Sheet implements SheetWithVisibilityInterface
{
    /**
     * @param RowIterator $rowIterator    The corresponding row iterator
     * @param int         $sheetIndex     Index of the sheet, based on order in the workbook (zero-based)
     * @param string      $sheetName      Name of the sheet
     * @param bool        $isSheetActive  Whether the sheet was defined as active
     * @param bool        $isSheetVisible Whether the sheet is visible
     */
    public function __construct(
        private RowIterator $rowIterator,
        private int $sheetIndex,
        private string $sheetName,
        private bool $isSheetActive,
        private bool $isSheetVisible,
    ) {}

    public function getRowIterator(): RowIterator
    {
        return $this->rowIterator;
    }

    /**
     * @return int Index of the sheet, based on order in the workbook (zero-based)
     */
    public function getIndex(): int
    {
        return $this->sheetIndex;
    }

    /**
     * @return string Name of the sheet
     */
    public function getName(): string
    {
        return $this->sheetName;
    }

    /**
     * @return bool Whether the sheet was defined as active
     */
    public function isActive(): bool
    {
        return $this->isSheetActive;
    }

    /**
     * @return bool Whether the sheet is visible
     */
    public function isVisible(): bool
    {
        return $this->isSheetVisible;
    }
}
