<?php

declare(strict_types=1);

namespace OpenSpout\Writer\XLSX\Manager;

use DateInterval;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\InvalidArgumentException;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Helper\Escaper\XLSX as XLSXEscaper;
use OpenSpout\Common\Helper\StringHelper;
use OpenSpout\Writer\Common\Entity\Worksheet;
use OpenSpout\Writer\Common\Helper\CellHelper;
use OpenSpout\Writer\Common\Manager\WorksheetManagerInterface;
use OpenSpout\Writer\XLSX\Helper\DateHelper;
use OpenSpout\Writer\XLSX\Helper\DateIntervalHelper;
use OpenSpout\Writer\XLSX\Manager\Style\StyleManager;
use OpenSpout\Writer\XLSX\Options;

/**
 * @internal
 */
final readonly class WorksheetManager implements WorksheetManagerInterface
{
    /**
     * Maximum number of characters a cell can contain.
     *
     * @see https://support.office.com/en-us/article/Excel-specifications-and-limits-16c69c74-3d6a-4aaf-ba35-e6eb276e8eaa [Excel 2007]
     * @see https://support.office.com/en-us/article/Excel-specifications-and-limits-1672b34d-7043-467e-8e27-269d656771c3 [Excel 2010]
     * @see https://support.office.com/en-us/article/Excel-specifications-and-limits-ca36e2dc-1f09-4620-b726-67c00b05040f [Excel 2013/2016]
     */
    public const int MAX_CHARACTERS_PER_CELL = 32767;

    public function __construct(
        private Options $options,
        private StyleManager $styleManager,
        private CommentsManager $commentsManager,
        private HyperlinkManager $hyperlinkManager,
        private ImageManager $imageManager,
        private SharedStringsManager $sharedStringsManager,
        private XLSXEscaper $stringsEscaper,
        private StringHelper $stringHelper
    ) {}

    public function getSharedStringsManager(): SharedStringsManager
    {
        return $this->sharedStringsManager;
    }

    public function startSheet(Worksheet $worksheet): void
    {
        $sheetFilePointer = fopen($worksheet->getFilePath(), 'w');
        \assert(false !== $sheetFilePointer);

        $worksheet->setFilePointer($sheetFilePointer);
        $this->commentsManager->createWorksheetCommentFiles($worksheet);
    }

    public function addRow(Worksheet $worksheet, Row $row): void
    {
        $this->writeRow($worksheet, $row);
        $this->commentsManager->addComments($worksheet, $row);
        $this->hyperlinkManager->addHyperlinks($worksheet, $row);

        $worksheet->setLastWrittenRowIndex($worksheet->getLastWrittenRowIndex() + 1);
    }

    public function close(Worksheet $worksheet): void
    {
        $this->commentsManager->closeWorksheetCommentFiles($worksheet);
        $this->hyperlinkManager->closeFiles($worksheet);
        $this->imageManager->closeFile($worksheet);
        $fp = $worksheet->getFilePointer();
        if (null !== $fp) {
            fclose($fp);
            $worksheet->setFilePointer(null);
        }
    }

    public function suspendSheet(Worksheet $worksheet): void
    {
        $this->commentsManager->closeTempCommentFiles($worksheet);
        $this->hyperlinkManager->closeFiles($worksheet);
        $this->imageManager->closeFile($worksheet);
        fclose($worksheet->getFilePointer());
        $worksheet->setFilePointer(null);
    }

    public function resumeSheet(Worksheet $worksheet): void
    {
        if (null !== $worksheet->getFilePointer()) {
            return;
        }

        $sheetFilePointer = fopen($worksheet->getFilePath(), 'a');
        \assert(false !== $sheetFilePointer);
        $worksheet->setFilePointer($sheetFilePointer);
        $this->commentsManager->reopenTempCommentFiles($worksheet);
    }

    /**
     * Writes the row, along with its cells, to the worksheet.
     * An empty row with neither attributes nor cells to write is skipped.
     *
     * @param Worksheet $worksheet The worksheet to add the row to
     * @param Row       $row       The row to be written
     *
     * @throws InvalidArgumentException If a cell value's type is not supported
     * @throws IOException              If the data cannot be written
     */
    private function writeRow(Worksheet $worksheet, Row $row): void
    {
        $sheetFilePointer = $worksheet->getFilePointer();
        $rowIndexOneBased = $worksheet->getLastWrittenRowIndex() + 1;
        $numCells = $row->getNumCells();

        $rowHeight = $row->height;

        // A row only receives an explicit height (plus the customHeight flag) when one is
        // actually set. Auto-height rows (Row::DEFAULT_HEIGHT) must carry neither `ht`
        // nor `customHeight`, otherwise strict viewers (e.g. Excel Online, Teams/SharePoint)
        // treat them as fixed-height instead of auto-fitting their content.
        // The DEFAULT_ROW_HEIGHT option only affects the sheet's <sheetFormatPr
        // defaultRowHeight>; it must not mark individual rows as custom-height.
        // See https://github.com/openspout/openspout/issues/367
        $attributesXML = $rowHeight > 0 ? " ht=\"{$rowHeight}\" customHeight=\"1\"" : '';
        if ($row->hidden) {
            $attributesXML .= ' hidden="1"';
        }
        if (Row::DEFAULT_OUTLINE_LEVEL !== $row->outlineLevel) {
            $attributesXML .= " outlineLevel=\"{$row->outlineLevel}\"";
        }
        if ($row->collapsed) {
            $attributesXML .= ' collapsed="1"';
        }

        $cellsXML = '';
        foreach ($row->cells as $columnIndexZeroBased => $cell) {
            if ($cell instanceof Cell\ImageCell) {
                $this->imageManager->addImage($worksheet, $rowIndexOneBased - 1, $columnIndexZeroBased, $cell);
            }
            $styleId = $this->styleManager->registerCellStyle($cell);
            $cellsXML .= $this->getCellXML($rowIndexOneBased, $columnIndexZeroBased, $cell, $styleId);
        }

        if ('' === $attributesXML && '' === $cellsXML && $row->isEmpty()) {
            return;
        }

        $spansXML = $numCells > 0 ? " spans=\"1:{$numCells}\"" : '';
        $rowXML = "<row r=\"{$rowIndexOneBased}\"{$spansXML}{$attributesXML}>{$cellsXML}</row>";

        $wasWriteSuccessful = fwrite($sheetFilePointer, $rowXML);
        if (false === $wasWriteSuccessful) {
            throw new IOException("Unable to write data in {$worksheet->getFilePath()}");
        }
    }

    /**
     * Builds and returns xml for a single cell.
     *
     * @throws InvalidArgumentException If the given value cannot be processed
     */
    private function getCellXML(
        int $rowIndexOneBased,
        int $columnIndexZeroBased,
        Cell $cell,
        int $styleId,
    ): string {
        $columnLetters = CellHelper::getColumnLettersFromColumnIndex($columnIndexZeroBased);
        $cellXML = '<c r="'.$columnLetters.$rowIndexOneBased.'"';
        $cellXML .= ' s="'.$styleId.'"';

        if ($cell instanceof Cell\StringCell) {
            $cellXML .= $this->getCellXMLFragmentForNonEmptyString($cell->getValue());
        } elseif ($cell instanceof Cell\BooleanCell) {
            $cellXML .= ' t="b"><v>'.(int) $cell->getValue().'</v></c>';
        } elseif ($cell instanceof Cell\NumericCell) {
            $cellXML .= '><v>'.CellHelper::formatNumber($cell->getValue()).'</v></c>';
        } elseif ($cell instanceof Cell\FormulaCell) {
            $cellXML .= $this->getCellXMLFragmentForFormula($cell);
        } elseif ($cell instanceof Cell\DateTimeCell) {
            $cellXML .= '><v>'.DateHelper::toExcel($cell->getValue()).'</v></c>';
        } elseif ($cell instanceof Cell\DateIntervalCell) {
            $cellXML .= '><v>'.DateIntervalHelper::toExcel($cell->getValue()).'</v></c>';
        } elseif ($cell instanceof Cell\ErrorCell) {
            // only writes the error value if it's a string
            $cellXML .= ' t="e"><v>'.$this->stringsEscaper->escape($cell->getRawValue()).'</v></c>';
        } elseif ($cell instanceof Cell\TextRunCell) {
            $sharedStringId = $this->sharedStringsManager->writeTextRuns($cell->getValue());
            $cellXML .= ' t="s"><v>'.$sharedStringId.'</v></c>';
        } elseif ($cell instanceof Cell\EmptyCell || $cell instanceof Cell\ImageCell) {
            // An image is embedded as a drawing, so its cell has no value and is written like an empty cell
            if ($this->styleManager->shouldApplyStyleOnEmptyCell($styleId)) {
                $cellXML .= '/>';
            } else {
                // don't write empty cells that do no need styling
                // NOTE: not appending to $cellXML is the right behavior!!
                $cellXML = '';
            }
        }

        return $cellXML;
    }

    /**
     * Returns the XML fragment for a formula cell. The computed value, when given, is written
     * as the cached result, so viewers that don't recalculate formulas still show it.
     */
    private function getCellXMLFragmentForFormula(Cell\FormulaCell $cell): string
    {
        $formulaXML = '<f>'.$this->stringsEscaper->escapeExceptCarriageReturns(substr($cell->getValue(), 1)).'</f>';
        $computedValue = $cell->getComputedValue();

        if (\is_int($computedValue) || (\is_float($computedValue) && is_finite($computedValue))) {
            return '>'.$formulaXML.'<v>'.CellHelper::formatNumber($computedValue).'</v></c>';
        }
        if (\is_bool($computedValue)) {
            return ' t="b">'.$formulaXML.'<v>'.(int) $computedValue.'</v></c>';
        }
        if (\is_string($computedValue)) {
            $computedValue = mb_substr($computedValue, 0, self::MAX_CHARACTERS_PER_CELL, 'UTF-8');

            return ' t="str">'.$formulaXML.'<v>'.$this->stringsEscaper->escape($computedValue).'</v></c>';
        }
        if ($computedValue instanceof DateTimeImmutable) {
            return '>'.$formulaXML.'<v>'.DateHelper::toExcel($computedValue).'</v></c>';
        }
        if ($computedValue instanceof DateInterval) {
            return '>'.$formulaXML.'<v>'.DateIntervalHelper::toExcel($computedValue).'</v></c>';
        }

        return '>'.$formulaXML.'</c>';
    }

    /**
     * Returns the XML fragment for a cell containing a non-empty string.
     *
     * @param string $cellValue The cell value
     *
     * @return string The XML fragment representing the cell
     *
     * @throws InvalidArgumentException If the string exceeds the maximum number of characters allowed per cell
     */
    private function getCellXMLFragmentForNonEmptyString(string $cellValue): string
    {
        if ($this->stringHelper->getStringLength($cellValue) > self::MAX_CHARACTERS_PER_CELL) {
            $cellValue = mb_substr($cellValue, 0, self::MAX_CHARACTERS_PER_CELL, 'UTF-8');
        }

        if ($this->options->SHOULD_USE_INLINE_STRINGS) {
            // Without this attribute, Excel removes the whitespace around the text
            $xmlSpace = trim($cellValue, " \t\n") !== $cellValue ? ' xml:space="preserve"' : '';

            return ' t="inlineStr"><is><t'.$xmlSpace.'>'.$this->stringsEscaper->escape($cellValue).'</t></is></c>';
        }

        $sharedStringId = $this->sharedStringsManager->writeString($cellValue);

        return ' t="s"><v>'.$sharedStringId.'</v></c>';
    }
}
