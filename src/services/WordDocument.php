<?php

namespace manonkindt\csvexport\services;

use ZipArchive;

/**
 * Minimal .docx writer (no external dependency): a title, paragraphs and
 * two-column tables with shaded group rows and hidden metadata runs.
 *
 * Hidden runs (w:vanish) carry the technical keys the import needs; Word keeps
 * them when the translator edits the other column.
 */
class WordDocument
{
    public const COLOR_HEADER = 'E3EDF7';
    public const COLOR_ENTRY = 'D9D9D9';
    public const COLOR_BLOCK = 'EDEDED';
    public const COLOR_MUTED = '7F7F7F';

    /** @var string[] body XML fragments */
    private array $body = [];

    /** @var array<int, string> hyperlink relationship id => URL */
    private array $hyperlinks = [];

    /** A4 landscape, 2 cm margins → usable width in twips */
    private int $pageWidth = 16838;
    private int $pageHeight = 11906;
    private int $margin = 1134;

    public function usableWidth(): int
    {
        return $this->pageWidth - 2 * $this->margin;
    }

    public function title(string $text): void
    {
        $this->body[] = $this->paragraph($this->run($text, ['bold' => true, 'size' => 32]), ['after' => 120]);
    }

    public function subtitle(string $text): void
    {
        $this->body[] = $this->paragraph($this->run($text, ['size' => 24, 'color' => '404040']), ['after' => 120]);
    }

    public function heading(string $text): void
    {
        $this->body[] = '<w:p><w:pPr><w:keepNext/><w:spacing w:before="360" w:after="120"/></w:pPr>' . $this->run($text, ['bold' => true, 'size' => 26]) . '</w:p>';
    }

    public function text(string $text, array $style = []): void
    {
        $this->body[] = $this->paragraph($this->run($text, $style + ['size' => 20]), ['after' => 160]);
    }

    public function pageBreak(): void
    {
        $this->body[] = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
    }

    /**
     * @param array<int, array{type: string, cells?: string[], text?: string, hidden?: string, fill?: string, caption?: string}> $rows
     *   type "header": cells [left, right], hidden meta, fill
     *   type "group":  text spanning both columns, fill, hidden meta
     *   type "row":    cells [left, right], caption (small label above left text), hidden meta
     */
    public function table(array $rows): void
    {
        $half = intdiv($this->usableWidth(), 2);
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="' . $this->usableWidth() . '" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
            . '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:color="BFBFBF"/><w:left w:val="single" w:sz="4" w:color="BFBFBF"/>'
            . '<w:bottom w:val="single" w:sz="4" w:color="BFBFBF"/><w:right w:val="single" w:sz="4" w:color="BFBFBF"/>'
            . '<w:insideH w:val="single" w:sz="4" w:color="BFBFBF"/><w:insideV w:val="single" w:sz="4" w:color="BFBFBF"/>'
            . '</w:tblBorders><w:tblCellMar><w:top w:w="80" w:type="dxa"/><w:left w:w="120" w:type="dxa"/><w:bottom w:w="80" w:type="dxa"/><w:right w:w="120" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            . '<w:tblGrid><w:gridCol w:w="' . $half . '"/><w:gridCol w:w="' . $half . '"/></w:tblGrid>';

        foreach ($rows as $row) {
            switch ($row['type']) {
                case 'header':
                    $xml .= '<w:tr><w:trPr><w:tblHeader/><w:cantSplit/></w:trPr>';
                    $xml .= $this->cell($half, $this->paragraph($this->hiddenRun($row['hidden'] ?? '') . $this->run($row['cells'][0], ['bold' => true])), $row['fill'] ?? self::COLOR_HEADER);
                    $xml .= $this->cell($half, $this->paragraph($this->run($row['cells'][1], ['bold' => true])), $row['fill'] ?? self::COLOR_HEADER);
                    $xml .= '</w:tr>';
                    break;

                case 'group':
                    $xml .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
                    $xml .= $this->cell($this->usableWidth(), $this->paragraph($this->hiddenRun($row['hidden'] ?? '') . $this->run($row['text'], ['bold' => true])), $row['fill'] ?? self::COLOR_BLOCK, 2);
                    $xml .= '</w:tr>';
                    break;

                default:
                    $left = '';
                    if (!empty($row['caption'])) {
                        $left .= $this->paragraph($this->hiddenRun($row['hidden'] ?? '') . $this->run($row['caption'], ['size' => 16, 'color' => self::COLOR_MUTED]), ['after' => 40]);
                    } else {
                        $left .= $this->paragraph($this->hiddenRun($row['hidden'] ?? ''), ['after' => 0]);
                    }
                    $left .= $this->textParagraphs($row['cells'][0]);
                    $right = $this->textParagraphs($row['cells'][1]);
                    $xml .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>' . $this->cell($half, $left) . $this->cell($half, $right) . '</w:tr>';
            }
        }

        $xml .= '</w:tbl>';
        $this->body[] = $xml;
        $this->body[] = $this->paragraph('', ['after' => 240]);
    }

    /**
     * Writes the document and returns the .docx binary.
     */
    public function toString(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csvx');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $zip->addFromString('_rels/.rels', $this->relsXml());
        $zip->addFromString('word/_rels/document.xml.rels', $this->documentRelsXml());
        $zip->addFromString('word/document.xml', $this->documentXml());
        $zip->addFromString('word/styles.xml', $this->stylesXml());
        $zip->addFromString('word/settings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:displayBackgroundShape/></w:settings>');
        $zip->close();
        $content = file_get_contents($tmp);
        @unlink($tmp);
        return $content;
    }

    // -------------------------------------------------------------------------

    /**
     * Text with simple inline HTML (<strong>, <em>, <u>, <code>, <a href>, <br>) as real
     * Word formatting: bold, italic, underline, monospace and hyperlinks. Line breaks
     * become paragraphs.
     */
    protected function textParagraphs(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $xml = '';
        foreach (explode("\n", $text) as $line) {
            $xml .= $this->paragraph($this->richRuns($line), ['after' => 0]);
        }
        return $xml ?: $this->paragraph('');
    }

    /**
     * Converts one line of simple HTML into runs (and w:hyperlink elements).
     */
    protected function richRuns(string $html): string
    {
        if (!preg_match('/<[a-z][^>]*>/i', $html)) {
            return $this->run(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="r">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('r');
        if (!$root) {
            return $this->run(strip_tags($html));
        }
        return $this->nodesToRuns(iterator_to_array($root->childNodes), []);
    }

    /**
     * @param \DOMNode[] $nodes
     * @param array{bold?: bool, italic?: bool, underline?: bool, code?: bool} $style
     */
    protected function nodesToRuns(array $nodes, array $style): string
    {
        $xml = '';
        foreach ($nodes as $node) {
            if ($node instanceof \DOMText) {
                $xml .= $this->run($node->nodeValue, $style);
                continue;
            }
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($node->tagName);
            $children = iterator_to_array($node->childNodes);
            switch ($tag) {
                case 'br':
                    $xml .= '<w:r><w:br/></w:r>';
                    break;
                case 'strong':
                case 'b':
                    $xml .= $this->nodesToRuns($children, $style + ['bold' => true]);
                    break;
                case 'em':
                case 'i':
                    $xml .= $this->nodesToRuns($children, $style + ['italic' => true]);
                    break;
                case 'u':
                    $xml .= $this->nodesToRuns($children, $style + ['underline' => true]);
                    break;
                case 'code':
                    $xml .= $this->nodesToRuns($children, $style + ['code' => true]);
                    break;
                case 'a':
                    $href = trim((string)$node->getAttribute('href'));
                    if ($href === '') {
                        $xml .= $this->nodesToRuns($children, $style);
                        break;
                    }
                    $rid = $this->hyperlinkId($href);
                    $xml .= '<w:hyperlink r:id="rId' . $rid . '" w:history="1">' . $this->nodesToRuns($children, $style + ['link' => true]) . '</w:hyperlink>';
                    break;
                default:
                    $xml .= $this->nodesToRuns($children, $style);
            }
        }
        return $xml;
    }

    protected function hyperlinkId(string $url): int
    {
        $id = array_search($url, $this->hyperlinks, true);
        if ($id === false) {
            $id = 100 + count($this->hyperlinks);
            $this->hyperlinks[$id] = $url;
        }
        return $id;
    }

    protected function cell(int $width, string $content, ?string $fill = null, int $span = 1): string
    {
        $pr = '<w:tcW w:w="' . $width . '" w:type="dxa"/>';
        if ($span > 1) {
            $pr .= '<w:gridSpan w:val="' . $span . '"/>';
        }
        if ($fill) {
            $pr .= '<w:shd w:val="clear" w:color="auto" w:fill="' . $fill . '"/>';
        }
        return '<w:tc><w:tcPr>' . $pr . '</w:tcPr>' . ($content ?: '<w:p/>') . '</w:tc>';
    }

    protected function paragraph(string $runs, array $opts = []): string
    {
        $after = $opts['after'] ?? 60;
        return '<w:p><w:pPr><w:spacing w:before="0" w:after="' . (int)$after . '"/></w:pPr>' . $runs . '</w:p>';
    }

    /**
     * @param array{bold?: bool, italic?: bool, size?: int, color?: string} $style size in half-points
     */
    protected function run(string $text, array $style = []): string
    {
        if ($text === '') {
            return '';
        }
        $pr = '';
        if (!empty($style['bold'])) {
            $pr .= '<w:b/>';
        }
        if (!empty($style['italic'])) {
            $pr .= '<w:i/>';
        }
        if (!empty($style['underline'])) {
            $pr .= '<w:u w:val="single"/>';
        }
        if (!empty($style['code'])) {
            $pr .= '<w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/>';
        }
        if (!empty($style['link'])) {
            $pr = '<w:rStyle w:val="Hyperlink"/>' . $pr;
        }
        if (!empty($style['color'])) {
            $pr .= '<w:color w:val="' . $style['color'] . '"/>';
        }
        if (!empty($style['size'])) {
            $pr .= '<w:sz w:val="' . (int)$style['size'] . '"/><w:szCs w:val="' . (int)$style['size'] . '"/>';
        }
        $rpr = $pr ? '<w:rPr>' . $pr . '</w:rPr>' : '';
        // Tabs and line breaks inside a run
        $parts = preg_split('/(\t)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $xml = '';
        foreach ($parts as $part) {
            if ($part === "\t") {
                $xml .= '<w:tab/>';
            } elseif ($part !== '') {
                $xml .= '<w:t xml:space="preserve">' . $this->esc($part) . '</w:t>';
            }
        }
        return '<w:r>' . $rpr . $xml . '</w:r>';
    }

    protected function hiddenRun(string $text): string
    {
        if ($text === '') {
            return '';
        }
        return '<w:r><w:rPr><w:vanish/><w:sz w:val="2"/><w:color w:val="FFFFFF"/></w:rPr><w:t xml:space="preserve">' . $this->esc($text) . '</w:t></w:r>';
    }

    protected function esc(string $text): string
    {
        // Strip control characters Word refuses, then XML-escape
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? $text;
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    protected function documentXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:body>' . implode('', $this->body)
            . '<w:sectPr><w:pgSz w:w="' . $this->pageWidth . '" w:h="' . $this->pageHeight . '" w:orient="landscape"/>'
            . '<w:pgMar w:top="' . $this->margin . '" w:right="' . $this->margin . '" w:bottom="' . $this->margin . '" w:left="' . $this->margin . '" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr>'
            . '</w:body></w:document>';
    }

    protected function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri" w:eastAsia="Calibri"/><w:sz w:val="20"/><w:szCs w:val="20"/><w:lang w:val="en-US"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="60" w:line="264" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . '<w:style w:type="character" w:styleId="Hyperlink"><w:name w:val="Hyperlink"/><w:rPr><w:color w:val="0563C1"/><w:u w:val="single"/></w:rPr></w:style>'
            . '<w:style w:type="table" w:default="1" w:styleId="TableNormal"><w:name w:val="Normal Table"/><w:tblPr><w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="108" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="108" w:type="dxa"/></w:tblCellMar></w:tblPr></w:style>'
            . '</w:styles>';
    }

    protected function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
            . '</Types>';
    }

    protected function relsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
    }

    protected function hyperlinkRels(): string
    {
        $xml = '';
        foreach ($this->hyperlinks as $id => $url) {
            $xml .= '<Relationship Id="rId' . $id . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="' . $this->esc($this->uri($url)) . '" TargetMode="External"/>';
        }
        return $xml;
    }

    /**
     * Percent-encodes characters that aren't allowed in a URI (Word rejects the file otherwise),
     * e.g. the braces of a Craft reference tag. Already-encoded sequences are kept.
     */
    protected function uri(string $url): string
    {
        return preg_replace_callback('/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/u', fn($m) => rawurlencode($m[0]), $url) ?? $url;
    }

    protected function documentRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
            . $this->hyperlinkRels()
            . '</Relationships>';
    }
}
