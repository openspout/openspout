<?php

declare(strict_types=1);

namespace OpenSpout\Reader\ODS\Helper;

use DateInterval;
use DateTimeImmutable;
use DOMElement;
use DOMNode;
use DOMText;
use Exception;
use OpenSpout\Common\Helper\Escaper\ODS;
use OpenSpout\Reader\Exception\InvalidValueException;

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
     * Returns the (unescaped) correctly marshalled, cell value associated to the given XML node.
     *
     * @see http://docs.oasis-open.org/office/v1.2/os/OpenDocument-v1.2-os-part1.html#refTable13
     *
     * @param int $numRepeatedSpacesLeft Number of repeated spaces the row can still expand to, updated accordingly
     *
     * @return bool|DateInterval|DateTimeImmutable|float|int|string The value associated with the cell, empty string if cell's type is void/undefined
     *
     * @throws InvalidValueException If the node value is not valid
     */
    public function extractAndFormatNodeValue(DOMElement $node, int &$numRepeatedSpacesLeft): bool|DateInterval|DateTimeImmutable|float|int|string
    {
        $cellType = $node->getAttribute(self::XML_ATTRIBUTE_TYPE);

        return match ($cellType) {
            self::CELL_TYPE_STRING => $this->formatStringCellValue($node, $numRepeatedSpacesLeft),
            self::CELL_TYPE_FLOAT => $this->formatFloatCellValue($node),
            self::CELL_TYPE_BOOLEAN => $this->formatBooleanCellValue($node),
            self::CELL_TYPE_DATE => $this->formatDateCellValue($node),
            self::CELL_TYPE_TIME => $this->formatTimeCellValue($node),
            self::CELL_TYPE_CURRENCY => $this->formatCurrencyCellValue($node),
            self::CELL_TYPE_PERCENTAGE => $this->formatPercentageCellValue($node),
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
    private function formatStringCellValue(DOMElement $node, int &$numRepeatedSpacesLeft): string
    {
        $pNodeValues = [];

        foreach ($this->getParagraphs($node) as $pNode) {
            $pNodeValues[] = $this->extractTextValueFromNode($pNode, $numRepeatedSpacesLeft);
        }

        $escapedCellValue = implode("\n", $pNodeValues);

        return $this->escaper->unescape($escapedCellValue);
    }

    /**
     * Returns the cell Numeric value from the given node.
     *
     * @return float|int The value associated with the cell
     */
    private function formatFloatCellValue(DOMElement $node): float|int
    {
        $nodeValue = $node->getAttribute(self::XML_ATTRIBUTE_VALUE);

        $nodeIntValue = (int) $nodeValue;
        $nodeFloatValue = (float) $nodeValue;

        return ((float) $nodeIntValue === $nodeFloatValue) ? $nodeIntValue : $nodeFloatValue;
    }

    /**
     * Returns the cell Boolean value from the given node.
     *
     * @return bool The value associated with the cell
     */
    private function formatBooleanCellValue(DOMElement $node): bool
    {
        // the attribute holds an xsd:boolean, so it can be "true", "false", "1" or "0"
        return filter_var($node->getAttribute(self::XML_ATTRIBUTE_BOOLEAN_VALUE), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Returns the cell Date value from the given node.
     *
     * @throws InvalidValueException If the value is not a valid date
     */
    private function formatDateCellValue(DOMElement $node): DateTimeImmutable|string
    {
        // The XML node looks like this:
        // <table:table-cell calcext:value-type="date" office:date-value="2016-05-19T16:39:00" office:value-type="date">
        //   <text:p>05/19/16 04:39 PM</text:p>
        // </table:table-cell>

        if ($this->shouldFormatDates) {
            // The date is already formatted in the "p" tag
            $cellValue = $this->getFormattedText($node, self::XML_ATTRIBUTE_DATE_VALUE);
        } else {
            // otherwise, get it from the "date-value" attribute
            $nodeValue = $node->getAttribute(self::XML_ATTRIBUTE_DATE_VALUE);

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
    private function formatTimeCellValue(DOMElement $node): DateInterval|string
    {
        // The XML node looks like this:
        // <table:table-cell calcext:value-type="time" office:time-value="PT13H24M00S" office:value-type="time">
        //   <text:p>01:24:00 PM</text:p>
        // </table:table-cell>

        if ($this->shouldFormatDates) {
            // The date is already formatted in the "p" tag
            $cellValue = $this->getFormattedText($node, self::XML_ATTRIBUTE_TIME_VALUE);
        } else {
            // otherwise, get it from the "time-value" attribute
            $nodeValue = $node->getAttribute(self::XML_ATTRIBUTE_TIME_VALUE);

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
    private function formatCurrencyCellValue(DOMElement $node): string
    {
        $value = $node->getAttribute(self::XML_ATTRIBUTE_VALUE);
        $currency = $node->getAttribute(self::XML_ATTRIBUTE_CURRENCY);

        return "{$value} {$currency}";
    }

    /**
     * Returns the cell Percentage value from the given node.
     *
     * @return float|int The value associated with the cell
     */
    private function formatPercentageCellValue(DOMElement $node): float|int
    {
        // percentages are formatted like floats
        return $this->formatFloatCellValue($node);
    }

    /**
     * Returns the text shown in the cell. This text is optional, so use the raw value of the attribute without it.
     */
    private function getFormattedText(DOMElement $node, string $valueAttribute): string
    {
        $paragraphs = $this->getParagraphs($node);

        return [] === $paragraphs ? $node->getAttribute($valueAttribute) : $paragraphs[0]->textContent;
    }

    /**
     * Returns the "p" nodes with the text of the cell.
     * The cell can also contain a comment or a drawing, and their "p" nodes are not a part of its value:
     * <table:table-cell office:value-type="string">
     *   <office:annotation><text:p>The comment</text:p></office:annotation>
     *   <text:p>The value</text:p>
     * </table:table-cell>.
     *
     * @return list<DOMElement>
     */
    private function getParagraphs(DOMElement $node): array
    {
        $paragraphs = [];

        foreach ($node->childNodes as $childNode) {
            if ($childNode instanceof DOMElement && self::XML_NODE_P === $childNode->localName) {
                $paragraphs[] = $childNode;
            }
        }

        return $paragraphs;
    }

    /**
     * @param int $numRepeatedSpacesLeft Number of repeated spaces the row can still expand to, updated accordingly
     */
    private function extractTextValueFromNode(DOMNode $pNode, int &$numRepeatedSpacesLeft): string
    {
        $textValue = '';

        foreach ($pNode->childNodes as $childNode) {
            if ($childNode instanceof DOMText) {
                $textValue .= $childNode->nodeValue;
            } elseif ($this->isWhitespaceNode($childNode->nodeName) && $childNode instanceof DOMElement) {
                $textValue .= $this->transformWhitespaceNode($childNode, $numRepeatedSpacesLeft);
            } elseif (isset(self::INLINE_XML_NODES[$childNode->nodeName])) {
                $textValue .= $this->extractTextValueFromNode($childNode, $numRepeatedSpacesLeft);
            }
        }

        return $textValue;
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
     * @param DOMElement $node                  The XML node representing a whitespace
     * @param int        $numRepeatedSpacesLeft Number of repeated spaces the row can still expand to, updated accordingly
     *
     * @return string The corresponding whitespace value
     */
    private function transformWhitespaceNode(DOMElement $node, int &$numRepeatedSpacesLeft): string
    {
        $whitespace = self::WHITESPACE_XML_NODES[$node->nodeName];
        $countAttribute = $node->getAttribute(self::XML_ATTRIBUTE_C);

        // The count is only defined for "<text:s>"
        if (self::XML_NODE_TEXT_S !== $node->nodeName || '' === $countAttribute) {
            return $whitespace;
        }

        // The count comes from the file and can't be trusted: a tiny file could otherwise exhaust the memory.
        // The limit is shared by the whole row, as a row can contain any number of "<text:s>" nodes.
        $numSpaces = max(0, min((int) $countAttribute, $numRepeatedSpacesLeft));
        $numRepeatedSpacesLeft -= $numSpaces;

        return str_repeat($whitespace, $numSpaces);
    }
}
