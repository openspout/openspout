<?php

declare(strict_types=1);

namespace OpenSpout\Reader\ODS\Helper;

use DateInterval;
use DOMDocument;
use DOMElement;
use OpenSpout\Common\Helper\Escaper\ODS;
use OpenSpout\Reader\Exception\InvalidValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class CellValueFormatterTest extends TestCase
{
    /**
     * @throws InvalidValueException
     */
    #[DataProvider('provideBooleanCases')]
    public function testBoolean(?string $booleanValue, bool $expectedValue): void
    {
        $formatter = new CellValueFormatter(false, new ODS());

        $numRepeatedSpacesLeft = 0;
        self::assertSame($expectedValue, $formatter->extractAndFormatNodeValue($this->getBooleanNode($booleanValue), $numRepeatedSpacesLeft));
    }

    public static function provideBooleanCases(): iterable
    {
        return [
            // "office:boolean-value" holds an xsd:boolean, which has four lexical forms
            'true' => ['true', true],
            'false' => ['false', false],
            'one' => ['1', true],
            'zero' => ['0', false],

            'empty' => ['', false],
            'missing attribute' => [null, false],
        ];
    }

    /**
     * @throws InvalidValueException
     */
    #[DataProvider('provideCellWithCommentCases')]
    public function testCellWithComment(string $attributes, string $text, string $expectedValue): void
    {
        $formatter = new CellValueFormatter(true, new ODS());

        $node = $this->getNode(
            $attributes,
            '<office:annotation><dc:date>2025-12-11T13:59:00</dc:date><text:p>Some</text:p><text:p>comment</text:p></office:annotation>'
            .'<draw:frame><draw:text-box><text:p>Text of a drawing</text:p></draw:text-box></draw:frame>'
            .$text,
        );

        $numRepeatedSpacesLeft = 0;
        self::assertSame($expectedValue, $formatter->extractAndFormatNodeValue($node, $numRepeatedSpacesLeft));
    }

    public static function provideCellWithCommentCases(): iterable
    {
        return [
            'string' => ['office:value-type="string"', '<text:p>The main</text:p><text:p><text:span>content</text:span></text:p>', "The main\ncontent"],
            'empty string' => ['office:value-type="string"', '', ''],
            'date' => ['office:value-type="date" office:date-value="2016-05-19"', '<text:p>05/19/2016</text:p>', '05/19/2016'],
            'time' => ['office:value-type="time" office:time-value="PT11H29M00S"', '<text:p>11:29</text:p>', '11:29'],
            'date without text' => ['office:value-type="date" office:date-value="2016-05-19"', '', '2016-05-19'],
            'time without text' => ['office:value-type="time" office:time-value="PT11H29M00S"', '', 'PT11H29M00S'],
        ];
    }

    /**
     * @throws InvalidValueException
     */
    #[DataProvider('provideFieldsCases')]
    public function testFields(string $text, string $expectedValue): void
    {
        $numRepeatedSpacesLeft = 0;
        $node = $this->getNode('office:value-type="string"', $text);

        self::assertSame($expectedValue, (new CellValueFormatter(false, new ODS()))->extractAndFormatNodeValue($node, $numRepeatedSpacesLeft));
    }

    public static function provideFieldsCases(): iterable
    {
        return [
            'date and time' => ['<text:p>Printed on <text:date>05/19/2016</text:date> at <text:time>11:29</text:time></text:p>', 'Printed on 05/19/2016 at 11:29'],
            'document' => ['<text:p><text:title>Budget</text:title> (<text:file-name>budget.ods</text:file-name>)</text:p>', 'Budget (budget.ods)'],
            'sheet' => ['<text:p><text:span>Total of <text:sheet-name>May</text:sheet-name></text:span></text:p>', 'Total of May'],
            'pages' => ['<text:p><text:page-number>1</text:page-number>/<text:page-count>99</text:page-count></text:p>', '1/99'],
            'comment' => ['<text:p>Text<office:annotation><text:p>Comment</text:p></office:annotation></text:p>', 'Text'],
        ];
    }

    /**
     * @throws InvalidValueException
     */
    #[DataProvider('provideTimeCases')]
    public function testTime(string $timeValue, string $expectedValue): void
    {
        $numRepeatedSpacesLeft = 0;
        $value = (new CellValueFormatter(false, new ODS()))->extractAndFormatNodeValue($this->getTimeNode($timeValue), $numRepeatedSpacesLeft);

        self::assertInstanceOf(DateInterval::class, $value);
        self::assertSame($expectedValue, $value->format('%r%y-%m-%d %h:%i:%s.%F'));
    }

    public static function provideTimeCases(): iterable
    {
        return [
            'positive' => ['P1DT2H', '0-0-1 2:0:0.000000'],
            'negative' => ['-P1DT2H', '-0-0-1 2:0:0.000000'],
            'negative, as written by LibreOffice' => ['-PT37H30M55S', '-0-0-0 37:30:55.000000'],
            'fractional seconds' => ['PT00H30M00.25S', '0-0-0 0:30:0.250000'],
            'negative fractional seconds' => ['-PT26H00M07.5S', '-0-0-0 26:0:7.500000'],
            'not truncated to the previous microsecond' => ['PT1.000249S', '0-0-0 0:0:1.000249'],
            'more digits than microseconds' => ['PT1.1234564S', '0-0-0 0:0:1.123456'],
            'rounded up to the next microsecond' => ['PT1.1234567S', '0-0-0 0:0:1.123457'],
            'rounded up to the next second' => ['PT1H2M3.9999999S', '0-0-0 1:2:4.000000'],
            'rounded up to the next minute' => ['PT1H2M59.9999999S', '0-0-0 1:3:0.000000'],
            'rounded up to the next hour' => ['-PT25H59M59.999999997S', '-0-0-0 26:0:0.000000'],
        ];
    }

    #[DataProvider('provideInvalidTimeCases')]
    public function testInvalidTime(string $timeValue): void
    {
        $numRepeatedSpacesLeft = 0;

        try {
            (new CellValueFormatter(false, new ODS()))->extractAndFormatNodeValue($this->getTimeNode($timeValue), $numRepeatedSpacesLeft);
            self::fail('An exception should have been thrown');
        } catch (InvalidValueException $exception) {
            self::assertSame($timeValue, $exception->getInvalidValue());
        }
    }

    public static function provideInvalidTimeCases(): iterable
    {
        return [
            'empty' => [''],
            'minus sign only' => ['-'],
            'two minus signs' => ['--P1D'],
            'fraction without digits' => ['PT1.S'],
            'fractional minutes' => ['PT1.5M'],
            'fraction only' => ['PT.5S'],
        ];
    }

    private function getTimeNode(string $timeValue): DOMElement
    {
        return $this->getNode("office:value-type=\"time\" office:time-value=\"{$timeValue}\"", '');
    }

    /**
     * @param null|string $booleanValue Value of the "office:boolean-value" attribute, null to omit the attribute
     */
    private function getBooleanNode(?string $booleanValue): DOMElement
    {
        $booleanAttribute = null === $booleanValue ? '' : " office:boolean-value=\"{$booleanValue}\"";

        return $this->getNode('office:value-type="boolean"'.$booleanAttribute, '');
    }

    private function getNode(string $attributes, string $content): DOMElement
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML(
            '<table:table-cell xmlns:table="urn:table" xmlns:office="urn:office" xmlns:text="urn:text" xmlns:dc="urn:dc" xmlns:draw="urn:draw"'
            .' '.$attributes.'>'.$content.'</table:table-cell>'
        ));

        $node = $document->documentElement;
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
