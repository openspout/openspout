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
    public const CELL_TYPE_STRING = 'string';
    public const CELL_TYPE_FLOAT = 'float';
    public const CELL_TYPE_BOOLEAN = 'boolean';
    public const CELL_TYPE_DATE = 'date';
    public const CELL_TYPE_TIME = 'time';
    public const CELL_TYPE_CURRENCY = 'currency';
    public const CELL_TYPE_PERCENTAGE = 'percentage';
    public const CELL_TYPE_VOID = 'void';

    /**
     * Definition of XML nodes names used to parse data.
     */
    public const XML_NODE_P = 'p';
    public const XML_NODE_TEXT_A = 'text:a';
    public const XML_NODE_TEXT_SPAN = 'text:span';
    public const XML_NODE_TEXT_S = 'text:s';
    public const XML_NODE_TEXT_TAB = 'text:tab';
    public const XML_NODE_TEXT_LINE_BREAK = 'text:line-break';

    /**
     * Definition of XML attributes used to parse data.
     */
    public const XML_ATTRIBUTE_TYPE = 'office:value-type';
    public const XML_ATTRIBUTE_VALUE = 'office:value';
    public const XML_ATTRIBUTE_BOOLEAN_VALUE = 'office:boolean-value';
    public const XML_ATTRIBUTE_DATE_VALUE = 'office:date-value';
    public const XML_ATTRIBUTE_TIME_VALUE = 'office:time-value';
    public const XML_ATTRIBUTE_CURRENCY = 'office:currency';
    public const XML_ATTRIBUTE_C = 'text:c';

    /**
     * Maximum length of the text of a cell, in bytes. It is way more than the 32,767 characters that Excel allows.
     */
    public const MAX_BYTES_PER_CELL = 1024 * 1024;

    /**
     * List of XML nodes representing whitespaces and their corresponding value.
     */
    private const WHITESPACE_XML_NODES = [
        self::XML_NODE_TEXT_S => ' ',
        self::XML_NODE_TEXT_TAB => "\t",
        self::XML_NODE_TEXT_LINE_BREAK => "\n",
    ];

    /** @var bool Whether date/time values should be returned as PHP objects or be formatted as strings */
    private bool $shouldFormatDates;

    /** @var ODS Used to unescape XML data */
    private ODS $escaper;

    /**
     * @param bool $shouldFormatDates Whether date/time values should be returned as PHP objects or be formatted as strings
     * @param ODS  $escaper           Used to unescape XML data
     */
    public function __construct(bool $shouldFormatDates, ODS $escaper)
    {
        $this->shouldFormatDates = $shouldFormatDates;
        $this->escaper = $escaper;
    }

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
        $cellType = $xmlReader->getAttribute(self::XML_ATTRIBUTE_TYPE);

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
        if ($xmlReader->isEmptyElement) {
            return '';
        }

        $cellDepth = $xmlReader->depth;
        $paragraphs = [];
        $numBytes = 0;

        /** @var array<int, null|int> $paragraphIndexes Paragraph that the text of the current node's ancestors belongs to, by depth (NULL if ignored) */
        $paragraphIndexes = [$cellDepth => null];

        while ($xmlReader->read()) {
            $depth = $xmlReader->depth;
            if ($depth <= $cellDepth) {
                return $this->escaper->unescape(implode("\n", $paragraphs));
            }

            $paragraphIndex = $paragraphIndexes[$depth - 1];
            $text = '';

            switch ($xmlReader->nodeType) {
                case XMLReader::TEXT:
                case XMLReader::CDATA:
                case XMLReader::SIGNIFICANT_WHITESPACE:
                    // NOTE: the value has all its XML entities decoded
                    $text = $xmlReader->value;

                    break;

                case XMLReader::ELEMENT:
                    $nodeName = $xmlReader->name;
                    if (self::XML_NODE_P === $xmlReader->localName) {
                        // A paragraph can be inside another one, for example in a drawing: it is added after it
                        $paragraphIndexes[$depth] = \count($paragraphs);
                        $paragraphs[] = '';
                        ++$numBytes;
                    } elseif (self::XML_NODE_TEXT_A === $nodeName || self::XML_NODE_TEXT_SPAN === $nodeName) {
                        $paragraphIndexes[$depth] = $paragraphIndex;
                    } else {
                        $paragraphIndexes[$depth] = null;
                        if (null !== $paragraphIndex && $this->isWhitespaceNode($nodeName)) {
                            $text = $this->transformWhitespaceNode($xmlReader, $numRepeatedSpacesLeft);
                        }
                    }

                    break;
            }

            if (null !== $paragraphIndex) {
                $paragraphs[$paragraphIndex] .= $text;
                $numBytes += \strlen($text);
            }

            // The first paragraph has no line feed before it
            if ($numBytes - 1 > self::MAX_BYTES_PER_CELL) {
                throw new XMLProcessingException('The text of a cell is too long');
            }
        }

        throw new XMLProcessingException('Unexpected end of the XML document');
    }

    /**
     * Returns the cell Numeric value from the given node.
     *
     * @return float|int The value associated with the cell
     */
    private function formatFloatCellValue(XMLReader $xmlReader): float|int
    {
        $nodeValue = $xmlReader->getAttribute(self::XML_ATTRIBUTE_VALUE);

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
        return (bool) $xmlReader->getAttribute(self::XML_ATTRIBUTE_BOOLEAN_VALUE);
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
                $cellValue = new DateInterval($nodeValue);
            } catch (Exception $previous) {
                throw new InvalidValueException($nodeValue, '', 0, $previous);
            }
        }

        return $cellValue;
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
     * Returns the text of the first paragraph of the cell, or the given attribute if there is none.
     */
    private function getFormattedText(XMLReader $xmlReader, string $valueAttribute): string
    {
        $value = (string) $xmlReader->getAttribute($valueAttribute);
        $cellDepth = $xmlReader->depth;
        $hasNodes = !$xmlReader->isEmptyElement;

        while ($hasNodes && $xmlReader->readNextDescendantElement($cellDepth)) {
            if (self::XML_NODE_P === $xmlReader->localName) {
                return $xmlReader->readText(self::MAX_BYTES_PER_CELL);
            }
        }

        return $value;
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
