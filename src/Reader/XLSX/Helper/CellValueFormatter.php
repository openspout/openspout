<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Helper;

use DateInterval;
use DateTimeImmutable;
use DOMElement;
use Exception;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Helper\Escaper\XLSX;
use OpenSpout\Reader\XLSX\Manager\SharedStringsManager;
use OpenSpout\Reader\XLSX\Manager\StyleManagerInterface;

/**
 * This class provides helper functions to format cell values.
 */
final readonly class CellValueFormatter
{
    /**
     * Definition of all possible cell types.
     */
    public const string CELL_TYPE_INLINE_STRING = 'inlineStr';
    public const string CELL_TYPE_STR = 'str';
    public const string CELL_TYPE_SHARED_STRING = 's';
    public const string CELL_TYPE_BOOLEAN = 'b';
    public const string CELL_TYPE_NUMERIC = 'n';
    public const string CELL_TYPE_DATE = 'd';
    public const string CELL_TYPE_ERROR = 'e';

    /**
     * Definition of XML nodes names used to parse data.
     */
    public const string XML_NODE_VALUE = 'v';
    public const string XML_NODE_INLINE_STRING_VALUE = 't';
    public const string XML_NODE_FORMULA = 'f';
    public const string XML_NODE_INLINE_STRING = 'is';
    public const string XML_NODE_RICH_TEXT_RUN = 'r';

    /**
     * Definition of XML attributes used to parse data.
     */
    public const string XML_ATTRIBUTE_TYPE = 't';
    public const string XML_ATTRIBUTE_STYLE_ID = 's';

    /**
     * Constants used for date formatting.
     */
    public const int NUM_SECONDS_IN_ONE_DAY = 86400;

    /**
     * @param SharedStringsManager  $sharedStringsManager Manages shared strings
     * @param StyleManagerInterface $styleManager         Manages styles
     * @param bool                  $shouldFormatDates    Whether date/time values should be returned as PHP objects or be formatted as strings
     * @param bool                  $shouldUse1904Dates   Whether date/time values should use a calendar starting in 1904 instead of 1900
     * @param XLSX                  $escaper              Used to unescape XML data
     */
    public function __construct(
        private SharedStringsManager $sharedStringsManager,
        private StyleManagerInterface $styleManager,
        private bool $shouldFormatDates,
        private bool $shouldUse1904Dates,
        private XLSX $escaper,
    ) {}

    /**
     * Returns the (unescaped) correctly marshalled, cell value associated to the given XML node.
     */
    public function extractAndFormatNodeValue(DOMElement $node): Cell
    {
        $cellType = $node->getAttribute(self::XML_ATTRIBUTE_TYPE);

        return $this->formatCell(
            $cellType,
            (int) $node->getAttribute(self::XML_ATTRIBUTE_STYLE_ID),
            $this->getFirstNodeValue($node, self::XML_NODE_VALUE),
            $this->getFirstNodeValue($node, self::XML_NODE_FORMULA),
            self::CELL_TYPE_INLINE_STRING === $cellType ? $this->getInlineStrings($node) : [],
        );
    }

    /**
     * Returns the (unescaped) correctly marshalled, cell value associated to the given contents of a cell.
     *
     * @param string       $cellType      Type of the cell, empty if it has none
     * @param int          $cellStyleId   0 being the default style
     * @param null|string  $value         Text of the "v" node, NULL if there is none
     * @param null|string  $formula       Text of the "f" node, NULL if there is none
     * @param list<string> $inlineStrings Texts of the "t" nodes that make the inline string
     *
     * @internal
     */
    public function formatCell(string $cellType, int $cellStyleId, ?string $value, ?string $formula, array $inlineStrings): Cell
    {
        // Default cell type is "n"
        if ('' === $cellType) {
            $cellType = self::CELL_TYPE_NUMERIC;
        }

        // for cell types having a "v" tag containing the value.
        // if not, the value is an empty string.
        $vNodeValue = (string) $value;

        if (null !== $formula) {
            // A formula without cached result (not calculated by the application that wrote the file)
            // has no computed value. An empty "v" is only a result for formulas returning a string.
            $hasCachedResult = self::CELL_TYPE_INLINE_STRING === $cellType
                || '' !== $vNodeValue
                || (null !== $value && self::CELL_TYPE_STR === $cellType);
            $computedValue = $hasCachedResult
                ? $this->formatRawValueForCellType($cellType, $cellStyleId, $vNodeValue, $inlineStrings)
                : null;

            return new Cell\FormulaCell(
                '='.$formula,
                $computedValue instanceof Cell\ErrorCell ? null : $computedValue,
                null,
            );
        }

        if ('' === $vNodeValue && self::CELL_TYPE_INLINE_STRING !== $cellType) {
            return Cell::fromValue($vNodeValue);
        }

        $rawValue = $this->formatRawValueForCellType($cellType, $cellStyleId, $vNodeValue, $inlineStrings);

        if ($rawValue instanceof Cell) {
            return $rawValue;
        }

        return Cell::fromValue($rawValue);
    }

    /**
     * Returns whether a "t" node holds a part of the inline string, given the name of its parent.
     * Only the ones of <is> or of a rich text run <r> do: the ones of the pronunciation (<rPh>) must be skipped,
     * as done for shared strings.
     *
     * @internal
     */
    public static function isInlineStringParent(string $parentTagName): bool
    {
        return self::XML_NODE_INLINE_STRING === $parentTagName || self::XML_NODE_RICH_TEXT_RUN === $parentTagName;
    }

    private function getFirstNodeValue(DOMElement $node, string $tagName): ?string
    {
        $firstNode = $node->getElementsByTagName($tagName)->item(0);

        return null === $firstNode ? null : (string) $firstNode->nodeValue;
    }

    /**
     * @return list<string> Texts of the "t" nodes that make the inline string
     */
    private function getInlineStrings(DOMElement $node): array
    {
        $inlineStrings = [];
        foreach ($node->getElementsByTagName(self::XML_NODE_INLINE_STRING_VALUE) as $tNode) {
            $parentNode = $tNode->parentNode;
            \assert(null !== $parentNode);
            if (self::isInlineStringParent((string) $parentNode->localName)) {
                $nodeValue = $tNode->nodeValue;
                \assert(null !== $nodeValue);
                $inlineStrings[] = $nodeValue;
            }
        }

        return $inlineStrings;
    }

    /**
     * Returns the cell String value where string is inline.
     *
     * @param list<string> $inlineStrings
     *
     * @return string The value associated with the cell
     */
    private function formatInlineStringCellValue(array $inlineStrings): string
    {
        // inline strings are formatted this way (they can contain any number of <t> nodes):
        // <c r="A1" t="inlineStr"><is><t>[INLINE_STRING]</t><t>[INLINE_STRING_2]</t></is></c>
        return implode('', array_map($this->escaper->unescape(...), $inlineStrings));
    }

    /**
     * Returns the cell String value from shared-strings file using nodeValue index.
     *
     * @return string The value associated with the cell
     */
    private function formatSharedStringCellValue(string $nodeValue): string
    {
        // shared strings are formatted this way:
        // <c r="A1" t="s"><v>[SHARED_STRING_INDEX]</v></c>
        $sharedStringIndex = (int) $nodeValue;
        $escapedCellValue = $this->sharedStringsManager->getStringAtIndex($sharedStringIndex);

        return $this->escaper->unescape($escapedCellValue);
    }

    /**
     * Returns the cell String value, where string is stored in value node.
     *
     * @return string The value associated with the cell
     */
    private function formatStrCellValue(string $nodeValue): string
    {
        return $this->escaper->unescape($nodeValue);
    }

    /**
     * Returns the cell Numeric value from string of nodeValue.
     * The value can also represent a timestamp and a DateTime will be returned.
     *
     * @param int $cellStyleId 0 being the default style
     */
    private function formatNumericCellValue(float|int|string $nodeValue, int $cellStyleId): Cell\ErrorCell|DateInterval|DateTimeImmutable|float|int|string
    {
        // Numeric values can represent numbers as well as timestamps.
        // We need to look at the style of the cell to determine whether it is one or the other.
        $formatCode = $this->styleManager->getNumberFormatCode($cellStyleId);

        if (DateIntervalFormatHelper::isDurationFormat($formatCode)) {
            $cellValue = $this->formatExcelDateIntervalValue((float) $nodeValue, $formatCode);
        } elseif ($this->styleManager->shouldFormatNumericValueAsDate($cellStyleId)) {
            $cellValue = $this->formatExcelTimestampValue((float) $nodeValue, $cellStyleId);
        } else {
            $cellValue = $nodeValue;
            if (\is_string($nodeValue)) {
                $cellValue = (float) $nodeValue;
            }
            if ($nodeValue < PHP_INT_MAX && $nodeValue > PHP_INT_MIN) {
                $nodeIntValue = (int) $nodeValue;
                $nodeFloatValue = (float) $nodeValue;
                $cellValue = ((float) $nodeIntValue === $nodeFloatValue) ? $nodeIntValue : $nodeFloatValue;
            }
        }

        return $cellValue;
    }

    private function formatExcelDateIntervalValue(float $nodeValue, string $excelFormat): DateInterval|string
    {
        if ($this->shouldFormatDates) {
            $dateInterval = DateIntervalFormatHelper::createDateIntervalFromHours(
                $nodeValue,
                DateIntervalFormatHelper::getNumDecimals($excelFormat),
            );

            return DateIntervalFormatHelper::formatDateInterval($dateInterval, $excelFormat);
        }

        return DateIntervalFormatHelper::createDateIntervalFromHours($nodeValue);
    }

    /**
     * Returns a cell's PHP Date value, associated to the given timestamp.
     * NOTE: The timestamp is a float representing the number of days since the base Excel date:
     *       Dec 30th 1899, 1900 or Jan 1st, 1904, depending on the Workbook setting.
     * NOTE: The timestamp can also represent a time, if it is a value between 0 and 1.
     *
     * @param int $cellStyleId 0 being the default style
     *
     * @see ECMA-376 Part 1 - §18.17.4
     */
    private function formatExcelTimestampValue(float $nodeValue, int $cellStyleId): Cell\ErrorCell|DateTimeImmutable|string
    {
        if (!$this->isValidTimestampValue($nodeValue)) {
            return new Cell\ErrorCell((string) $nodeValue);
        }

        return $this->formatExcelTimestampValueAsDateTimeValue($nodeValue, $cellStyleId);
    }

    /**
     * Returns whether the given timestamp is supported by SpreadsheetML.
     *
     * @see ECMA-376 Part 1 - §18.17.4 - this specifies the timestamp boundaries.
     */
    private function isValidTimestampValue(float $timestampValue): bool
    {
        // @NOTE: some versions of Excel don't support negative dates (e.g. Excel for Mac 2011)
        return
            $this->shouldUse1904Dates && $timestampValue >= -695055 && $timestampValue <= 2957003.9999884
            || !$this->shouldUse1904Dates && $timestampValue >= -693593 && $timestampValue <= 2958465.9999884;
    }

    /**
     * Returns a cell's PHP DateTime value, associated to the given timestamp.
     * Only the time value matters. The date part is set to the base Excel date:
     * Dec 30th 1899, 1900 or Jan 1st, 1904, depending on the Workbook setting.
     *
     * @param int $cellStyleId 0 being the default style
     */
    private function formatExcelTimestampValueAsDateTimeValue(float $nodeValue, int $cellStyleId): DateTimeImmutable|string
    {
        $baseDate = $this->shouldUse1904Dates ? '1904-01-01' : '1899-12-30';

        $daysSinceBaseDate = (int) $nodeValue;
        $daysSign = '+';
        if ($daysSinceBaseDate < 0) {
            $daysSinceBaseDate = abs($daysSinceBaseDate);
            $daysSign = '-';
        }
        $timeRemainder = fmod($nodeValue, 1);
        $secondsRemainder = round($timeRemainder * self::NUM_SECONDS_IN_ONE_DAY, 0);
        $secondsSign = '+';
        if ($secondsRemainder < 0) {
            $secondsRemainder = abs($secondsRemainder);
            $secondsSign = '-';
        }

        $dateObj = DateTimeImmutable::createFromFormat('|Y-m-d', $baseDate);
        \assert(false !== $dateObj);
        $dateObj = $dateObj->modify($daysSign.$daysSinceBaseDate.'days');
        $dateObj = $dateObj->modify($secondsSign.$secondsRemainder.'seconds');

        if ($this->shouldFormatDates) {
            $styleNumberFormatCode = $this->styleManager->getNumberFormatCode($cellStyleId);
            $phpDateFormat = DateFormatHelper::toPHPDateFormat($styleNumberFormatCode);

            return $dateObj->format($phpDateFormat);
        }

        return $dateObj;
    }

    /**
     * Returns the cell Boolean value from a specific node's Value.
     *
     * @return bool The value associated with the cell
     */
    private function formatBooleanCellValue(string $nodeValue): bool
    {
        return (bool) $nodeValue;
    }

    /**
     * Returns a cell's PHP Date value, associated to the given stored nodeValue.
     *
     * @see ECMA-376 Part 1 - §18.17.4
     *
     * @param string $nodeValue ISO 8601 Date string
     */
    private function formatDateCellValue(string $nodeValue): Cell\ErrorCell|DateTimeImmutable|string
    {
        // Mitigate thrown Exception on invalid date-time format (http://php.net/manual/en/datetime.construct.php)
        try {
            $cellValue = ($this->shouldFormatDates) ? $nodeValue : new DateTimeImmutable($nodeValue);
        } catch (Exception) {
            return new Cell\ErrorCell($nodeValue, null);
        }

        return $cellValue;
    }

    /**
     * @param list<string> $inlineStrings
     */
    private function formatRawValueForCellType(
        string $cellType,
        int $cellStyleId,
        string $vNodeValue,
        array $inlineStrings,
    ): bool|Cell\ErrorCell|DateInterval|DateTimeImmutable|float|int|string {
        return match ($cellType) {
            self::CELL_TYPE_INLINE_STRING => $this->formatInlineStringCellValue($inlineStrings),
            self::CELL_TYPE_SHARED_STRING => $this->formatSharedStringCellValue($vNodeValue),
            self::CELL_TYPE_STR => $this->formatStrCellValue($vNodeValue),
            self::CELL_TYPE_BOOLEAN => $this->formatBooleanCellValue($vNodeValue),
            self::CELL_TYPE_NUMERIC => $this->formatNumericCellValue($vNodeValue, $cellStyleId),
            self::CELL_TYPE_DATE => $this->formatDateCellValue($vNodeValue),
            default => new Cell\ErrorCell($vNodeValue, null),
        };
    }
}
