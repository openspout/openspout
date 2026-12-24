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
        self::assertSame($expectedValue, $value->format('%r%y-%m-%d %h:%i:%s'));
    }

    public static function provideTimeCases(): iterable
    {
        return [
            'positive' => ['P1DT2H', '0-0-1 2:0:0'],
            'negative' => ['-P1DT2H', '-0-0-1 2:0:0'],
            'negative, as written by LibreOffice' => ['-PT37H30M55S', '-0-0-0 37:30:55'],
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
