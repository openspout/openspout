<?php

declare(strict_types=1);

namespace OpenSpout\Writer\ODS\Manager\Style;

use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\Common\AbstractOptions;
use OpenSpout\Writer\Common\ColumnAttributesResolver;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\Common\Entity\Worksheet;
use OpenSpout\Writer\Common\Manager\Style\AbstractStyleManager as CommonStyleManager;
use OpenSpout\Writer\ODS\Helper\BorderHelper;

/**
 * @internal
 *
 * @property StyleRegistry $styleRegistry
 */
final readonly class StyleManager extends CommonStyleManager
{
    public function __construct(
        StyleRegistry $styleRegistry,
        private AbstractOptions $options,
    ) {
        parent::__construct($styleRegistry);
    }

    /**
     * Returns the content of the "styles.xml" file, given a list of styles.
     *
     * @param int $numWorksheets Number of worksheets created
     */
    public function getStylesXMLFileContent(int $numWorksheets): string
    {
        $content = <<<'EOD'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <office:document-styles office:version="1.2" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" xmlns:msoxl="http://schemas.microsoft.com/office/excel/formula" xmlns:number="urn:oasis:names:tc:opendocument:xmlns:datastyle:1.0" xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:xlink="http://www.w3.org/1999/xlink">
            EOD;

        $content .= $this->getFontFaceSectionContent();
        $content .= $this->getStylesSectionContent();
        $content .= $this->getAutomaticStylesSectionContent($numWorksheets);
        $content .= $this->getMasterStylesSectionContent($numWorksheets);

        $content .= <<<'EOD'
            </office:document-styles>
            EOD;

        return $content;
    }

    /**
     * Returns the contents of the "<office:font-face-decls>" section, inside "content.xml" file.
     */
    public function getContentXmlFontFaceSectionContent(): string
    {
        $content = '<office:font-face-decls>';
        foreach ($this->styleRegistry->getUsedFonts() as $fontName) {
            $content .= '<style:font-face style:name="'.$fontName.'" svg:font-family="'.$fontName.'"/>';
        }
        $content .= '</office:font-face-decls>';

        return $content;
    }

    /**
     * Returns the contents of the "<office:automatic-styles>" section, inside "content.xml" file.
     *
     * @param Worksheet[] $worksheets
     */
    public function getContentXmlAutomaticStylesSectionContent(array $worksheets): string
    {
        $content = '<office:automatic-styles>';

        foreach ($this->styleRegistry->getRegisteredStyles() as $styleId => $style) {
            $content .= $this->getStyleSectionContent($styleId, $style);
        }

        $useOptimalRowHeight = null === $this->options->DEFAULT_ROW_HEIGHT ? 'true' : 'false';
        $defaultRowHeight = null === $this->options->DEFAULT_ROW_HEIGHT ? '15pt' : "{$this->options->DEFAULT_ROW_HEIGHT}pt";
        $defaultColumnWidth = null === $this->options->DEFAULT_COLUMN_WIDTH ? '' : "style:column-width=\"{$this->options->DEFAULT_COLUMN_WIDTH}pt\"";

        $content .= <<<EOD
            <style:style style:family="table-column" style:name="default-column-style">
                <style:table-column-properties fo:break-before="auto" {$defaultColumnWidth}/>
            </style:style>
            <style:style style:family="table-row" style:name="ro1">
                <style:table-row-properties fo:break-before="auto" style:row-height="{$defaultRowHeight}" style:use-optimal-row-height="{$useOptimalRowHeight}"/>
            </style:style>
            EOD;

        foreach ($worksheets as $worksheet) {
            $worksheetId = $worksheet->getId();
            $isSheetVisible = $worksheet->getExternalSheet()->isVisible() ? 'true' : 'false';

            $content .= <<<EOD
                <style:style style:family="table" style:master-page-name="mp{$worksheetId}" style:name="ta{$worksheetId}">
                    <style:table-properties style:writing-mode="lr-tb" table:display="{$isSheetVisible}"/>
                </style:style>
                EOD;
        }

        $this->options->resolveIntervals();
        $content .= $this->getTableColumnStylesXMLContent();

        $content .= '</office:automatic-styles>';

        return $content;
    }

    public function getTableColumnStylesXMLContent(): string
    {
        if ([] === $this->options->getColumnWidths()) {
            return '';
        }

        $content = '';
        foreach ($this->options->getColumnWidths() as $styleIndex => $columnWidth) {
            $content .= <<<EOD
                <style:style style:family="table-column" style:name="co{$styleIndex}">
                    <style:table-column-properties fo:break-before="auto" style:use-optimal-column-width="false" style:column-width="{$columnWidth->width}pt"/>
                </style:style>
                EOD;
        }

        return $content;
    }

    public function getStyledTableColumnXMLContent(int $maxNumColumns, Sheet $sheet): string
    {
        $columnWidths = $this->options->getColumnWidths();
        $collapsedColumns = self::buildCollapsedColumnMap($sheet);

        if ([] === $columnWidths && [] === $collapsedColumns && null === $this->options->DEFAULT_COLUMN_WIDTH) {
            return '';
        }

        $content = '';
        $currentCol = 1;
        foreach ($columnWidths as $styleIndex => $columnWidth) {
            if ($currentCol < $columnWidth->start) {
                $content .= self::renderTableColumns('"ce1"', 'default-column-style', $currentCol, $columnWidth->start - $currentCol, $collapsedColumns);
            }
            $numCols = $columnWidth->end - $columnWidth->start + 1;
            $content .= self::renderTableColumns("'Default'", 'co'.$styleIndex, $columnWidth->start, $numCols, $collapsedColumns);
            $currentCol = $columnWidth->end + 1;
        }

        if ($currentCol <= $maxNumColumns) {
            $content .= self::renderTableColumns('"ce1"', 'default-column-style', $currentCol, $maxNumColumns - $currentCol + 1, $collapsedColumns);
        }

        return $content;
    }

    /**
     * Splits a run of columns sharing a style into "<table:table-column>" elements,
     * adding table:visibility="collapse" to the sub-runs that are hidden or collapsed.
     *
     * @param string                    $defaultCellStyle Quoted table:default-cell-style-name value (e.g. "'Default'")
     * @param positive-int              $startCol
     * @param array<positive-int, true> $collapsedColumns
     */
    private static function renderTableColumns(string $defaultCellStyle, string $styleName, int $startCol, int $count, array $collapsedColumns): string
    {
        $content = '';
        $endCol = $startCol + $count - 1;
        $runStart = $startCol;
        for ($column = $startCol; $column <= $endCol; ++$column) {
            $runEnds = $column === $endCol
                || isset($collapsedColumns[$column]) !== isset($collapsedColumns[$column + 1]);
            if (!$runEnds) {
                continue;
            }
            $repeated = $column - $runStart + 1;
            $visibility = isset($collapsedColumns[$runStart]) ? ' table:visibility="collapse"' : '';
            $content .= '<table:table-column table:default-cell-style-name='.$defaultCellStyle.' table:style-name="'.$styleName.'"'.$visibility.' table:number-columns-repeated="'.$repeated.'"/>';
            $runStart = $column + 1;
        }

        return $content;
    }

    /**
     * Builds the set of columns that must be visually collapsed in ODS
     * (hidden and collapsed both map to table:visibility="collapse").
     *
     * @return array<positive-int, true>
     */
    private static function buildCollapsedColumnMap(Sheet $sheet): array
    {
        $collapsedColumns = [];
        foreach ((new ColumnAttributesResolver())->resolve($sheet, []) as $resolvedColumn) {
            if (true !== $resolvedColumn->hidden && true !== $resolvedColumn->collapsed) {
                continue;
            }
            for ($column = $resolvedColumn->start; $column <= $resolvedColumn->end; ++$column) {
                $collapsedColumns[$column] = true;
            }
        }

        return $collapsedColumns;
    }

    /**
     * Returns the content of the "<office:styles>" section, inside "styles.xml" file.
     */
    private function getStylesSectionContent(): string
    {
        $defaultStyle = $this->getDefaultStyle();

        return <<<EOD
            <office:styles>
                <number:number-style style:name="N0">
                    <number:number number:min-integer-digits="1"/>
                </number:number-style>
                <style:style style:data-style-name="N0" style:family="table-cell" style:name="Default">
                    <style:table-cell-properties fo:background-color="transparent" style:vertical-align="automatic"/>
                    <style:text-properties fo:color="#{$defaultStyle->fontColor}"
                                           fo:font-size="{$defaultStyle->fontSize}pt" style:font-size-asian="{$defaultStyle->fontSize}pt" style:font-size-complex="{$defaultStyle->fontSize}pt"
                                           style:font-name="{$defaultStyle->fontName}" style:font-name-asian="{$defaultStyle->fontName}" style:font-name-complex="{$defaultStyle->fontName}"/>
                </style:style>
            </office:styles>
            EOD;
    }

    /**
     * Returns the content of the "<office:master-styles>" section, inside "styles.xml" file.
     *
     * @param int $numWorksheets Number of worksheets created
     */
    private function getMasterStylesSectionContent(int $numWorksheets): string
    {
        $content = '<office:master-styles>';

        for ($i = 1; $i <= $numWorksheets; ++$i) {
            $content .= <<<EOD
                <style:master-page style:name="mp{$i}" style:page-layout-name="pm{$i}">
                    <style:header/>
                    <style:header-left style:display="false"/>
                    <style:footer/>
                    <style:footer-left style:display="false"/>
                </style:master-page>
                EOD;
        }

        $content .= '</office:master-styles>';

        return $content;
    }

    /**
     * Returns the content of the "<office:font-face-decls>" section, inside "styles.xml" file.
     */
    private function getFontFaceSectionContent(): string
    {
        $content = '<office:font-face-decls>';
        foreach ($this->styleRegistry->getUsedFonts() as $fontName) {
            $content .= '<style:font-face style:name="'.$fontName.'" svg:font-family="'.$fontName.'"/>';
        }
        $content .= '</office:font-face-decls>';

        return $content;
    }

    /**
     * Returns the content of the "<office:automatic-styles>" section, inside "styles.xml" file.
     *
     * @param int $numWorksheets Number of worksheets created
     */
    private function getAutomaticStylesSectionContent(int $numWorksheets): string
    {
        $content = '<office:automatic-styles>';

        for ($i = 1; $i <= $numWorksheets; ++$i) {
            $content .= <<<EOD
                <style:page-layout style:name="pm{$i}">
                    <style:page-layout-properties style:first-page-number="continue" style:print="objects charts drawings" style:table-centering="none"/>
                    <style:header-style/>
                    <style:footer-style/>
                </style:page-layout>
                EOD;
        }

        $content .= '</office:automatic-styles>';

        return $content;
    }

    /**
     * Returns the contents of the "<style:style>" section, inside "<office:automatic-styles>" section.
     */
    private function getStyleSectionContent(int $styleId, Style $style): string
    {
        $styleIndex = $styleId + 1; // 1-based

        $content = '<style:style style:data-style-name="N0" style:family="table-cell" style:name="ce'.$styleIndex.'" style:parent-style-name="Default">';

        $content .= $this->getTextPropertiesSectionContent($style);
        $content .= $this->getParagraphPropertiesSectionContent($style);
        $content .= $this->getTableCellPropertiesSectionContent($style);

        $content .= '</style:style>';

        return $content;
    }

    /**
     * Returns the contents of the "<style:text-properties>" section, inside "<style:style>" section.
     */
    private function getTextPropertiesSectionContent(Style $style): string
    {
        if (!$style->shouldApplyFont) {
            return '';
        }

        return '<style:text-properties '
            .$this->getFontSectionContent($style)
            .'/>';
    }

    /**
     * Returns the contents of the fonts definition section, inside "<style:text-properties>" section.
     */
    private function getFontSectionContent(Style $style): string
    {
        $defaultStyle = $this->getDefaultStyle();
        $content = '';

        $fontColor = $style->fontColor;
        if ($fontColor !== $defaultStyle->fontColor) {
            $content .= ' fo:color="#'.$fontColor.'"';
        }

        $fontName = $style->fontName;
        if ($fontName !== $defaultStyle->fontName) {
            $content .= ' style:font-name="'.$fontName.'" style:font-name-asian="'.$fontName.'" style:font-name-complex="'.$fontName.'"';
        }

        $fontSize = $style->fontSize;
        if ($fontSize !== $defaultStyle->fontSize) {
            $content .= ' fo:font-size="'.$fontSize.'pt" style:font-size-asian="'.$fontSize.'pt" style:font-size-complex="'.$fontSize.'pt"';
        }

        if ($style->fontBold) {
            $content .= ' fo:font-weight="bold" style:font-weight-asian="bold" style:font-weight-complex="bold"';
        }
        if ($style->fontItalic) {
            $content .= ' fo:font-style="italic" style:font-style-asian="italic" style:font-style-complex="italic"';
        }
        if ($style->fontUnderline) {
            $content .= ' style:text-underline-style="solid" style:text-underline-type="single"';
        }
        if ($style->fontStrikethrough) {
            $content .= ' style:text-line-through-style="solid"';
        }

        return $content;
    }

    /**
     * Returns the contents of the "<style:paragraph-properties>" section, inside "<style:style>" section.
     */
    private function getParagraphPropertiesSectionContent(Style $style): string
    {
        if (null === $style->cellAlignment) {
            return '';
        }

        return '<style:paragraph-properties '
            .$this->getCellAlignmentSectionContent($style)
            .'/>';
    }

    /**
     * Returns the contents of the cell alignment definition for the "<style:paragraph-properties>" section.
     */
    private function getCellAlignmentSectionContent(Style $style): string
    {
        if (null === $style->cellAlignment) {
            return '';
        }

        return \sprintf(
            ' fo:text-align="%s" ',
            $this->transformCellAlignment($style->cellAlignment)
        );
    }

    /**
     * Returns the contents of the cell vertical alignment definition for the "<style:paragraph-properties>" section.
     */
    private function getCellVerticalAlignmentSectionContent(Style $style): string
    {
        if (null === $style->cellVerticalAlignment) {
            return '';
        }

        return \sprintf(
            ' style:vertical-align="%s" ',
            $this->transformCellVerticalAlignment($style->cellVerticalAlignment)
        );
    }

    /**
     * Even though "left" and "right" alignments are part of the spec, and interpreted
     * respectively as "start" and "end", using the recommended values increase compatibility
     * with software that will read the created ODS file.
     */
    private function transformCellAlignment(CellAlignment $cellAlignment): string
    {
        return match ($cellAlignment) {
            CellAlignment::LEFT => 'start',
            CellAlignment::RIGHT => 'end',
            default => $cellAlignment->value,
        };
    }

    /**
     * Spec uses 'middle' rather than 'center'
     * http://docs.oasis-open.org/office/v1.2/os/OpenDocument-v1.2-os-part1.html#__RefHeading__1420236_253892949.
     */
    private function transformCellVerticalAlignment(CellVerticalAlignment $cellVerticalAlignment): string
    {
        return (CellVerticalAlignment::CENTER === $cellVerticalAlignment)
            ? 'middle'
            : $cellVerticalAlignment->value;
    }

    /**
     * Returns the contents of the "<style:table-cell-properties>" section, inside "<style:style>" section.
     */
    private function getTableCellPropertiesSectionContent(Style $style): string
    {
        $content = '<style:table-cell-properties ';

        if (null !== $style->shouldWrapText) {
            $content .= $this->getWrapTextXMLContent($style->shouldWrapText, null === $style->cellVerticalAlignment);
        }

        if (null !== ($border = $style->border)) {
            $content .= $this->getBorderXMLContent($border);
        }

        if (null !== ($bgColor = $style->backgroundColor)) {
            $content .= $this->getBackgroundColorXMLContent($bgColor);
        }

        $content .= $this->getCellVerticalAlignmentSectionContent($style);

        $content .= '/>';

        return $content;
    }

    /**
     * Returns the contents of the wrap text definition for the "<style:table-cell-properties>" section.
     */
    private function getWrapTextXMLContent(bool $shouldWrapText, bool $withAutomaticVerticalAlignment): string
    {
        $content = ' fo:wrap-option="'.($shouldWrapText ? '' : 'no-').'wrap" ';
        if ($withAutomaticVerticalAlignment) {
            $content .= 'style:vertical-align="automatic" ';
        }

        return $content;
    }

    /**
     * Returns the contents of the borders definition for the "<style:table-cell-properties>" section.
     */
    private function getBorderXMLContent(Border $border): string
    {
        $borders = array_map(static function (BorderPart $borderPart) {
            return BorderHelper::serializeBorderPart($borderPart);
        }, $border->getParts());

        return \sprintf(' %s ', implode(' ', $borders));
    }

    /**
     * Returns the contents of the background color definition for the "<style:table-cell-properties>" section.
     */
    private function getBackgroundColorXMLContent(string $bgColor): string
    {
        return \sprintf(' fo:background-color="#%s" ', $bgColor);
    }
}
