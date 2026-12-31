<?php

declare(strict_types=1);

namespace OpenSpout\Writer\ODS\Manager;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\InvalidArgumentException;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Common\Helper\Escaper\ODS as ODSEscaper;
use OpenSpout\Writer\Common\Entity\Worksheet;
use OpenSpout\Writer\Common\Helper\CellHelper;
use OpenSpout\Writer\Common\Manager\WorksheetManagerInterface;
use OpenSpout\Writer\ODS\Manager\Style\StyleManager;

/**
 * @internal
 */
final readonly class WorksheetManager implements WorksheetManagerInterface
{
    public function __construct(
        private StyleManager $styleManager,
        private ODSEscaper $stringsEscaper
    ) {}

    /**
     * Prepares the worksheet to accept data.
     *
     * @param Worksheet $worksheet The worksheet to start
     *
     * @throws IOException If the sheet data file cannot be opened for writing
     */
    public function startSheet(Worksheet $worksheet): void
    {
        $sheetFilePointer = fopen($worksheet->getFilePath(), 'w');
        \assert(false !== $sheetFilePointer);

        $worksheet->setFilePointer($sheetFilePointer);
    }

    /**
     * Returns the table XML root node as string.
     *
     * @return string "<table>" node as string
     */
    public function getTableElementStartAsString(Worksheet $worksheet): string
    {
        $externalSheet = $worksheet->getExternalSheet();
        $escapedSheetName = $this->stringsEscaper->escape($externalSheet->getName());
        $tableStyleName = 'ta'.($externalSheet->getIndex() + 1);

        $tableElement = '<table:table table:style-name="'.$tableStyleName.'" table:name="'.$escapedSheetName.'">';
        $tableElement .= $this->styleManager->getStyledTableColumnXMLContent($worksheet->getMaxNumColumns(), $externalSheet);

        return $tableElement;
    }

    /**
     * Returns the table:database-range XML node for AutoFilter as string.
     */
    public function getTableDatabaseRangeElementAsString(Worksheet $worksheet): string
    {
        $externalSheet = $worksheet->getExternalSheet();
        $quotedSheetName = $this->stringsEscaper->escape(CellHelper::quoteSheetName($externalSheet->getName()));
        $databaseRange = '';

        if (null !== $autofilter = $externalSheet->getAutoFilter()) {
            $rangeAddress = \sprintf(
                '%s.%s%s:%s.%s%s',
                $quotedSheetName,
                CellHelper::getColumnLettersFromColumnIndex($autofilter->fromColumnIndex),
                $autofilter->fromRow,
                $quotedSheetName,
                CellHelper::getColumnLettersFromColumnIndex($autofilter->toColumnIndex),
                $autofilter->toRow
            );
            $databaseRange = '<table:database-range table:name="__Anonymous_Sheet_DB__'.$externalSheet->getIndex().'" table:target-range-address="'.$rangeAddress.'" table:display-filter-buttons="true"/>';
        }

        return $databaseRange;
    }

    /**
     * Adds a row to the given worksheet.
     *
     * @param Worksheet $worksheet The worksheet to add the row to
     * @param Row       $row       The row to be added
     *
     * @throws InvalidArgumentException If a cell value's type is not supported
     * @throws IOException              If the data cannot be written
     */
    public function addRow(Worksheet $worksheet, Row $row): void
    {
        $cells = $row->cells;

        // ODS has no equivalent for a collapsed row on its own: collapsing is a state of the
        // row groups, which are not written (yet), so only hidden rows are taken into account.
        $data = '<table:table-row table:style-name="ro1"'.($row->hidden ? ' table:visibility="collapse"' : '').'>';

        $currentCellIndex = 0;
        $nextCellIndex = 1;

        for ($i = 0; $i < $row->getNumCells(); ++$i) {
            $cell = $cells[$currentCellIndex];
            $nextCell = $cells[$nextCellIndex] ?? null;

            if (null === $nextCell || !$this->canBeRepeated($cell, $nextCell)) {
                $styleId = $this->styleManager->registerCellStyle($cell);

                $data .= $this->getCellXMLWithStyle($cell, $styleId, $currentCellIndex, $nextCellIndex);
                $currentCellIndex = $nextCellIndex;
            }

            ++$nextCellIndex;
        }

        $data .= '</table:table-row>';

        $wasWriteSuccessful = fwrite($worksheet->getFilePointer(), $data);
        if (false === $wasWriteSuccessful) {
            throw new IOException("Unable to write data in {$worksheet->getFilePath()}");
        }

        // only update the count if the write worked
        $lastWrittenRowIndex = $worksheet->getLastWrittenRowIndex();
        $worksheet->setLastWrittenRowIndex($lastWrittenRowIndex + 1);
    }

    /**
     * Closes the worksheet.
     */
    public function close(Worksheet $worksheet): void
    {
        $fp = $worksheet->getFilePointer();
        if (null !== $fp) {
            fclose($fp);
            $worksheet->setFilePointer(null);
        }
    }

    public function suspendSheet(Worksheet $worksheet): void
    {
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
    }

    private function canBeRepeated(Cell $cell, Cell $nextCell): bool
    {
        // a formula cell writes its own formula and result
        if ($cell instanceof Cell\FormulaCell || $nextCell instanceof Cell\FormulaCell) {
            return false;
        }

        // the value of an error cell is always null, like the one of an empty cell: compare what is written instead
        $value = $cell instanceof Cell\ErrorCell ? $cell->getRawValue() : $cell->getValue();
        $nextValue = $nextCell instanceof Cell\ErrorCell ? $nextCell->getRawValue() : $nextCell->getValue();

        return $cell::class === $nextCell::class && $value === $nextValue && $cell->style === $nextCell->style;
    }

    /**
     * @param non-negative-int $styleId
     */
    private function getCellXMLWithStyle(
        Cell $cell,
        int $styleId,
        int $currentCellIndex,
        int $nextCellIndex,
    ): string {
        $numTimesValueRepeated = ($nextCellIndex - $currentCellIndex);

        $data = '<table:table-cell table:style-name="ce'.(1 + $styleId).'"';

        if (1 !== $numTimesValueRepeated) {
            $data .= ' table:number-columns-repeated="'.$numTimesValueRepeated.'"';
        }

        if ($cell instanceof Cell\FormulaCell) {
            // the "msoxl" namespace is for formulas in the Excel syntax, the same one the XLSX writer uses
            $data .= ' table:formula="msoxl:'.$this->stringsEscaper->escape($cell->getValue()).'"';

            // the computed value, when given, is written like the value of any other cell
            $computedValue = $cell->getComputedValue();
            if (\is_float($computedValue) && !is_finite($computedValue)) {
                $computedValue = null;
            }
            $cell = Cell::fromValue($computedValue, detectFormulas: false);
        }

        if ($cell instanceof Cell\StringCell) {
            $data .= ' office:value-type="string" calcext:value-type="string">';

            $cellValueLines = explode("\n", str_replace(["\r\n", "\r"], "\n", $cell->getValue()));
            foreach ($cellValueLines as $cellValueLine) {
                $data .= '<text:p>'.$this->getParagraphXML($cellValueLine).'</text:p>';
            }

            $data .= '</table:table-cell>';
        } elseif ($cell instanceof Cell\BooleanCell) {
            $value = $cell->getValue() ? 'true' : 'false'; // boolean-value spec: http://docs.oasis-open.org/office/v1.2/os/OpenDocument-v1.2-os-part1.html#datatype-boolean
            $data .= ' office:value-type="boolean" calcext:value-type="boolean" office:boolean-value="'.$value.'">';
            $data .= '<text:p>'.$cell->getValue().'</text:p>';
            $data .= '</table:table-cell>';
        } elseif ($cell instanceof Cell\NumericCell) {
            $cellValue = CellHelper::formatNumber($cell->getValue());
            $data .= ' office:value-type="float" calcext:value-type="float" office:value="'.$cellValue.'">';
            $data .= '<text:p>'.$cellValue.'</text:p>';
            $data .= '</table:table-cell>';
        } elseif ($cell instanceof Cell\DateTimeCell) {
            // spreadsheet applications ignore time zones: write the date and time as they are, like the XLSX writer does
            $datevalue = $cell->getValue()->format('Y-m-d\TH:i:s');
            $data .= ' office:value-type="date" calcext:value-type="date" office:date-value="'.$datevalue.'">';
            $data .= '<text:p>'.$datevalue.'</text:p>';
            $data .= '</table:table-cell>';
        } elseif ($cell instanceof Cell\DateIntervalCell) {
            // workaround for missing DateInterval::format('c'), see https://stackoverflow.com/a/61088115/53538
            static $f = ['M0S', 'H0M', 'DT0H', 'M0D', 'Y0M', 'P0Y', 'Y0M', 'P0M'];
            static $r = ['M', 'H', 'DT', 'M', 'Y0M', 'P', 'Y', 'P'];
            $microseconds = (int) $cell->getValue()->format('%f');
            $fraction = 0 < $microseconds ? rtrim(\sprintf('.%06d', $microseconds), '0') : '';
            $value = rtrim(str_replace($f, $r, $cell->getValue()->format('P%yY%mM%dDT%hH%iM%s').$fraction.'S'), 'PT') ?: 'PT0S';
            if (1 === $cell->getValue()->invert && 'PT0S' !== $value) {
                $value = '-'.$value;
            }
            $data .= ' office:value-type="time" office:time-value="'.$value.'">';
            $data .= '<text:p>'.$value.'</text:p>';
            $data .= '</table:table-cell>';
        } elseif ($cell instanceof Cell\ErrorCell) {
            // only writes the error value if it's a string
            $data .= ' office:value-type="string" calcext:value-type="error" office:value="">';
            $data .= '<text:p>'.$this->stringsEscaper->escape($cell->getRawValue()).'</text:p>';
            $data .= '</table:table-cell>';
        } elseif ($cell instanceof Cell\EmptyCell) {
            $data .= '/>';
        } elseif ($cell instanceof Cell\ImageCell) {
            throw new UnsupportedTypeException('ImageCell is not supported in ODS format.');
        } elseif ($cell instanceof Cell\TextRunCell) {
            throw new UnsupportedTypeException('TextRunCell is not supported in ODS format.');
        }

        return $data;
    }

    /**
     * In ODF, consecutive spaces count as one, spaces around the text of a paragraph are ignored and a tab counts
     * as a space. They are only kept when they are written as elements.
     *
     * @see https://docs.oasis-open.org/office/v1.2/os/OpenDocument-v1.2-os-part1.html#White-space_Characters
     */
    private function getParagraphXML(string $text): string
    {
        $paragraphXML = preg_replace_callback(
            '/\t|^ +| +$| {2,}/',
            static fn (array $matches): string => "\t" === $matches[0]
                ? '<text:tab/>'
                : '<text:s text:c="'.\strlen($matches[0]).'"/>',
            $this->stringsEscaper->escape($text)
        );
        \assert(null !== $paragraphXML);

        return $paragraphXML;
    }
}
