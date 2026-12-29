<?php

declare(strict_types=1);

namespace OpenSpout\Reader\ODS\Helper;

use DateInterval;
use DateTimeImmutable;
use Exception;
use OpenSpout\Common\Helper\Escaper\ODS;
use OpenSpout\Reader\Exception\InvalidValueException;
use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\Reader\Wrapper\XMLReader;

/**
 * @internal
 */
final readonly class CellValueFormatter
{
    /**
     * Definition of all possible cell types.
     */
    public const string CELL_TYPE_STRING = 'string';
    public const string CELL_TYPE_FLOAT = 'float';
    public const string CELL_TYPE_BOOLEAN = 'boolean';
    public const string CELL_TYPE_DATE = 'date';
    public const string CELL_TYPE_TIME = 'time';
    public const string CELL_TYPE_CURRENCY = 'currency';
    public const string CELL_TYPE_PERCENTAGE = 'percentage';
    public const string CELL_TYPE_VOID = 'void';

    /**
     * Definition of XML nodes names used to parse data.
     */
    public const string XML_NODE_P = 'p';
    public const string XML_NODE_TEXT_A = 'text:a';
    public const string XML_NODE_TEXT_SPAN = 'text:span';
    public const string XML_NODE_TEXT_S = 'text:s';
    public const string XML_NODE_TEXT_TAB = 'text:tab';
    public const string XML_NODE_TEXT_LINE_BREAK = 'text:line-break';

    /**
     * Definition of XML attributes used to parse data.
     */
    public const string XML_ATTRIBUTE_TYPE = 'office:value-type';
    public const string XML_ATTRIBUTE_VALUE = 'office:value';
    public const string XML_ATTRIBUTE_BOOLEAN_VALUE = 'office:boolean-value';
    public const string XML_ATTRIBUTE_DATE_VALUE = 'office:date-value';
    public const string XML_ATTRIBUTE_TIME_VALUE = 'office:time-value';
    public const string XML_ATTRIBUTE_CURRENCY = 'office:currency';
    public const string XML_ATTRIBUTE_C = 'text:c';

    /**
     * Maximum length of the text of a cell, in bytes. It is way more than the 32,767 characters that Excel allows.
     */
    public const int MAX_BYTES_PER_CELL = 1024 * 1024;

    /**
     * List of XML nodes, other than whitespaces, whose text is a part of the text around them.
     * The last ones are fields, which contain the text that they show.
     */
    private const array INLINE_XML_NODES = [
        self::XML_NODE_TEXT_A => true,
        self::XML_NODE_TEXT_SPAN => true,
        'text:date' => true,
        'text:time' => true,
        'text:title' => true,
        'text:sheet-name' => true,
        'text:file-name' => true,
        'text:page-number' => true,
        'text:page-count' => true,
    ];

    /**
     * List of XML nodes representing whitespaces and their corresponding value.
     */
    private const array WHITESPACE_XML_NODES = [
        self::XML_NODE_TEXT_S => ' ',
        self::XML_NODE_TEXT_TAB => "\t",
        self::XML_NODE_TEXT_LINE_BREAK => "\n",
    ];

    /**
     * @param bool $shouldFormatDates Whether date/time values should be returned as PHP objects or be formatted as strings
     * @param ODS  $escaper           Used to unescape XML data
     */
    public function __construct(
        private bool $shouldFormatDates,
        private ODS $escaper,
    ) {}

    /**
     * Returns the (unescaped) correctly marshalled, value of the cell which the given XML reader is positioned on.
     * Once done, the XML reader is positioned anywhere from the cell to its end, depending on what had to be read.
     *
     * The nodes are read one by one, instead of expanding the cell to a DOM element: a cell can hold any number of them,
     * and the memory taken by the DOM is not subject to PHP's "memory_limit".
     *
     * @see http://docs.oasis-open.org/office/v1.2/os/OpenDocument-v1.2-os-part1.html#refTable13
     *
     * @param int $numRepeatedSpacesLeft Number of repeated spaces the row can still expand to, updated accordingly
     *
     * @return bool|DateInterval|DateTimeImmutable|float|int|string The value associated with the cell, empty string if cell's type is void/undefined
     *
     * @throws InvalidValueException  If the node value is not valid
     * @throws XMLProcessingException If the cell is malformed or its text is too long
     */
    public function extractAndFormatNodeValue(XMLReader $xmlReader, int &$numRepeatedSpacesLeft): bool|DateInterval|DateTimeImmutable|float|int|string
    {
        $cellType = (string) $xmlReader->getAttribute(self::XML_ATTRIBUTE_TYPE);

        return match ($cellType) {
            self::CELL_TYPE_STRING => $this->formatStringCellValue($xmlReader, $numRepeatedSpacesLeft),
            self::CELL_TYPE_FLOAT => $this->formatFloatCellValue($xmlReader),
            self::CELL_TYPE_BOOLEAN => $this->formatBooleanCellValue($xmlReader),
            self::CELL_TYPE_DATE => $this->formatDateCellValue($xmlReader),
            self::CELL_TYPE_TIME => $this->formatTimeCellValue($xmlReader),
            self::CELL_TYPE_CURRENCY => $this->formatCurrencyCellValue($xmlReader),
            self::CELL_TYPE_PERCENTAGE => $this->formatPercentageCellValue($xmlReader),
            default => '',
        };
    }

    /**
     * Returns the cell String value.
     *
     * @param int $numRepeatedSpacesLeft Number of repeated spaces the row can still expand to, updated accordingly
     *
     * @return string The value associated with the cell
     */
    private function formatStringCellValue(XMLReader $xmlReader, int &$numRepeatedSpacesLeft): string
    {
        $cellDepth = $xmlReader->depth;
        $cellValue = '';
        $isFirstParagraph = true;

        while ($this->readNextParagraph($xmlReader, $cellDepth)) {
            if (!$isFirstParagraph) {
                $cellValue .= "\n";
            }
            $isFirstParagraph = false;

            $cellValue .= $this->readParagraphText($xmlReader, $numRepeatedSpacesLeft);
            $this->checkTextLength($cellValue);
        }

        return $this->escaper->unescape($cellValue);
    }

    /**
     * Returns the cell Numeric value from the given node.
     *
     * @return float|int The value associated with the cell
     */
    private function formatFloatCellValue(XMLReader $xmlReader): float|int
    {
        $nodeValue = (string) $xmlReader->getAttribute(self::XML_ATTRIBUTE_VALUE);

        $nodeIntValue = (int) $nodeValue;
        $nodeFloatValue = (float) $nodeValue;

        return ((float) $nodeIntValue === $nodeFloatValue) ? $nodeIntValue : $nodeFloatValue;
    }

    /**
     * Returns the cell Boolean value from the given node.
     *
     * @return bool The value associated with the cell
     */
    private function formatBooleanCellValue(XMLReader $xmlReader): bool
    {
        // the attribute holds an xsd:boolean, so it can be "true", "false", "1" or "0"
        return filter_var((string) $xmlReader->getAttribute(self::XML_ATTRIBUTE_BOOLEAN_VALUE), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Returns the cell Date value from the given node.
     *
     * @throws InvalidValueException If the value is not a valid date
     */
    private function formatDateCellValue(XMLReader $xmlReader): DateTimeImmutable|string
    {
        // The XML node looks like this:
        // <table:table-cell calcext:value-type="date" office:date-value="2016-05-19T16:39:00" office:value-type="date">
        //   <text:p>05/19/16 04:39 PM</text:p>
        // </table:table-cell>

        if ($this->shouldFormatDates) {
            // The date is already formatted in the "p" tag
            $cellValue = $this->getFormattedText($xmlReader, self::XML_ATTRIBUTE_DATE_VALUE);
        } else {
            // otherwise, get it from the "date-value" attribute
            $nodeValue = (string) $xmlReader->getAttribute(self::XML_ATTRIBUTE_DATE_VALUE);

            try {
                $cellValue = new DateTimeImmutable($nodeValue);
            } catch (Exception $previous) {
                throw new InvalidValueException($nodeValue, '', 0, $previous);
            }
        }

        return $cellValue;
    }

    /**
     * Returns the cell Time value from the given node.
     *
     * @return DateInterval|string The value associated with the cell
     *
     * @throws InvalidValueException If the value is not a valid time
     */
    private function formatTimeCellValue(XMLReader $xmlReader): DateInterval|string
    {
        // The XML node looks like this:
        // <table:table-cell calcext:value-type="time" office:time-value="PT13H24M00S" office:value-type="time">
        //   <text:p>01:24:00 PM</text:p>
        // </table:table-cell>

        if ($this->shouldFormatDates) {
            // The date is already formatted in the "p" tag
            $cellValue = $this->getFormattedText($xmlReader, self::XML_ATTRIBUTE_TIME_VALUE);
        } else {
            // otherwise, get it from the "time-value" attribute
            $nodeValue = (string) $xmlReader->getAttribute(self::XML_ATTRIBUTE_TIME_VALUE);

            try {
                $cellValue = $this->createDateInterval($nodeValue);
            } catch (Exception $previous) {
                throw new InvalidValueException($nodeValue, '', 0, $previous);
            }
        }

        return $cellValue;
    }

    /**
     * Creates a DateInterval from an XML duration, which can have a leading minus sign
     * and fractional seconds (e.g. "-PT26H00M00.25S"): the DateInterval constructor supports neither.
     *
     * @throws Exception If the duration is invalid
     */
    private function createDateInterval(string $duration): DateInterval
    {
        $isNegative = str_starts_with($duration, '-');
        if ($isNegative) {
            $duration = substr($duration, 1);
        }

        $microseconds = 0;
        if (1 === preg_match('/^(.*\d)(\.\d+)S$/', $duration, $matches)) {
            $duration = $matches[1].'S';
            $microseconds = (int) round((float) $matches[2] * 1_000_000);
        }

        $interval = new DateInterval($duration);
        $interval->invert = (int) $isNegative;

        // Bubble up the rounding gain, as LibreOffice can write 26 hours as "PT25H59M59.999999997S"
        if (1_000_000 === $microseconds) {
            $microseconds = 0;
            ++$interval->s;
            if (60 === $interval->s) {
                $interval->s = 0;
                ++$interval->i;
            }
            if (60 === $interval->i) {
                $interval->i = 0;
                ++$interval->h;
            }
        }

        // DateInterval truncates to whole microseconds: without the added half, 0.000249 would become 0.000248
        $interval->f = ($microseconds + 0.5) / 1_000_000;

        return $interval;
    }

    /**
     * Returns the cell Currency value from the given node.
     *
     * @return string The value associated with the cell (e.g. "100 USD" or "9.99 EUR")
     */
    private function formatCurrencyCellValue(XMLReader $xmlReader): string
    {
        $value = $xmlReader->getAttribute(self::XML_ATTRIBUTE_VALUE);
        $currency = $xmlReader->getAttribute(self::XML_ATTRIBUTE_CURRENCY);

        return "{$value} {$currency}";
    }

    /**
     * Returns the cell Percentage value from the given node.
     *
     * @return float|int The value associated with the cell
     */
    private function formatPercentageCellValue(XMLReader $xmlReader): float|int
    {
        // percentages are formatted like floats
        return $this->formatFloatCellValue($xmlReader);
    }

    /**
     * Returns the text shown in the cell. This text is optional, so use the raw value of the attribute without it.
     */
    private function getFormattedText(XMLReader $xmlReader, string $valueAttribute): string
    {
        $value = (string) $xmlReader->getAttribute($valueAttribute);

        return $this->readNextParagraph($xmlReader, $xmlReader->depth)
            ? $xmlReader->readText(self::MAX_BYTES_PER_CELL)
            : $value;
    }

    /**
     * Moves to the next "p" node with the text of the cell.
     * The cell can also contain a comment or a drawing, and their "p" nodes are not a part of its value:
     * <table:table-cell office:value-type="string">
     *   <office:annotation><text:p>The comment</text:p></office:annotation>
     *   <text:p>The value</text:p>
     * </table:table-cell>.
     *
     * @param XMLReader $xmlReader XMLReader object, positioned on the cell or on its previous paragraph
     *
     * @return bool TRUE if the reader is positioned on a paragraph, FALSE if there is none left in the cell
     *
     * @throws XMLProcessingException If the cell is malformed
     */
    private function readNextParagraph(XMLReader $xmlReader, int $cellDepth): bool
    {
        // A self-closing cell has no nodes
        if ($xmlReader->isEmptyElement && $xmlReader->depth === $cellDepth) {
            return false;
        }

        while ($xmlReader->readNextDescendantElement($cellDepth)) {
            if ($cellDepth + 1 === $xmlReader->depth && self::XML_NODE_P === $xmlReader->localName) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the text of the paragraph which the given XML reader is positioned on.
     * Once done, the XML reader is positioned on the end of that paragraph.
     *
     * @param int $numRepeatedSpacesLeft Number of repeated spaces the row can still expand to, updated accordingly
     *
     * @throws XMLProcessingException If the paragraph is malformed or too long
     */
    private function readParagraphText(XMLReader $xmlReader, int &$numRepeatedSpacesLeft): string
    {
        if ($xmlReader->isEmptyElement) {
            return '';
        }

        $paragraphDepth = $xmlReader->depth;
        $ignoredDepth = PHP_INT_MAX;
        $text = '';

        while ($xmlReader->read()) {
            $depth = $xmlReader->depth;
            if ($depth <= $paragraphDepth) {
                return $text;
            }

            // Skip everything inside a node whose text is not a part of the text around it
            if ($depth > $ignoredDepth) {
                continue;
            }
            $ignoredDepth = PHP_INT_MAX;

            switch ($xmlReader->nodeType) {
                case XMLReader::TEXT:
                case XMLReader::CDATA:
                case XMLReader::SIGNIFICANT_WHITESPACE:
                    // NOTE: the value has all its XML entities decoded
                    $text .= $xmlReader->value;
                    $this->checkTextLength($text);

                    break;

                case XMLReader::ELEMENT:
                    $nodeName = $xmlReader->name;
                    if ($this->isWhitespaceNode($nodeName)) {
                        $text .= $this->transformWhitespaceNode($xmlReader, $numRepeatedSpacesLeft);
                        $this->checkTextLength($text);
                        $ignoredDepth = $depth;
                    } elseif (!isset(self::INLINE_XML_NODES[$nodeName])) {
                        $ignoredDepth = $depth;
                    }

                    break;
            }
        }

        throw new XMLProcessingException('Unexpected end of the XML document');
    }

    /**
     * @throws XMLProcessingException If the text is too long
     */
    private function checkTextLength(string $text): void
    {
        if (\strlen($text) > self::MAX_BYTES_PER_CELL) {
            throw new XMLProcessingException('The text of a cell is too long');
        }
    }

    /**
     * Returns whether the given node is a whitespace node. It must be one of these:
     *  - <text:s />
     *  - <text:tab />
     *  - <text:line-break />.
     */
    private function isWhitespaceNode(string $nodeName): bool
    {
        return isset(self::WHITESPACE_XML_NODES[$nodeName]);
    }

    /**
     * The "<text:p>" node can contain the string value directly
     * or contain child elements. In this case, whitespaces contain in
     * the child elements should be replaced by their XML equivalent:
     *  - space => <text:s />
     *  - tab => <text:tab />
     *  - line break => <text:line-break />.
     *
     * @see https://docs.oasis-open.org/office/v1.2/os/OpenDocument-v1.2-os-part1.html#__RefHeading__1415200_253892949
     *
     * @param XMLReader $xmlReader             XMLReader object, positioned on a node representing a whitespace
     * @param int       $numRepeatedSpacesLeft Number of repeated spaces the row can still expand to, updated accordingly
     *
     * @return string The corresponding whitespace value
     */
    private function transformWhitespaceNode(XMLReader $xmlReader, int &$numRepeatedSpacesLeft): string
    {
        $whitespace = self::WHITESPACE_XML_NODES[$xmlReader->name];
        $countAttribute = (string) $xmlReader->getAttribute(self::XML_ATTRIBUTE_C);

        // The count is only defined for "<text:s>"
        if (self::XML_NODE_TEXT_S !== $xmlReader->name || '' === $countAttribute) {
            return $whitespace;
        }

        // The count comes from the file and can't be trusted: a tiny file could otherwise exhaust the memory.
        // The limit is shared by the whole row, as a row can contain any number of "<text:s>" nodes.
        $numSpaces = max(0, min((int) $countAttribute, $numRepeatedSpacesLeft));
        $numRepeatedSpacesLeft -= $numSpaces;

        return str_repeat($whitespace, $numSpaces);
    }
}
