<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX;

use OpenSpout\Reader\Common\ColumnWidth;
use OpenSpout\Reader\SheetWithMergeCellsInterface;
use OpenSpout\Reader\SheetWithVisibilityInterface;

/**
 * @implements SheetWithVisibilityInterface<RowIterator>
 * @implements SheetWithMergeCellsInterface<RowIterator>
 */
final readonly class Sheet implements SheetWithVisibilityInterface, SheetWithMergeCellsInterface
{
    /**
     * @param RowIterator       $rowIterator    The corresponding row iterator
     * @param SheetHeaderReader $headerReader   To read the header of the sheet, containing for instance the col widths
     * @param int               $sheetIndex     Index of the sheet, based on order in the workbook (zero-based)
     * @param string            $sheetName      Name of the sheet
     * @param bool              $isSheetActive  Whether the sheet was defined as active
     * @param bool              $isSheetVisible Whether the sheet is visible
     * @param list<string>      $mergeCells     Merge cells list ["C7:E7", "A9:D10"]
     */
    public function __construct(
        private RowIterator $rowIterator,
        private SheetHeaderReader $headerReader,
        private int $sheetIndex,
        private string $sheetName,
        private bool $isSheetActive,
        private bool $isSheetVisible,
        private array $mergeCells,
    ) {}

    public function getRowIterator(): RowIterator
    {
        return $this->rowIterator;
    }

    /**
     * @return ColumnWidth[] a list of column-widths
     */
    public function getColumnWidths(): array
    {
        return $this->headerReader->getColumnWidths();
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

    /**
     * @return list<string> Merge cells list ["C7:E7", "A9:D10"]
     */
    public function getMergeCells(): array
    {
        return $this->mergeCells;
    }
}
