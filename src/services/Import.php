<?php

namespace manonkindt\csvexport\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\Site;
use manonkindt\csvexport\Plugin;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use Throwable;

/**
 * Imports translations from a workbook (one sheet per language) or a CSV (one language).
 *
 * The import is deliberately narrow:
 * - only translatable, textual fields (and titles) are written
 * - the source language is never touched
 * - empty cells are ignored, so nothing is ever cleared
 * - existing translations are kept unless "overwrite" is enabled
 */
class Import extends Component
{
    public const SKIP_EMPTY = 'empty';
    public const SKIP_UNCHANGED = 'unchanged';
    public const SKIP_ALREADY_TRANSLATED = 'already-translated';
    public const SKIP_NOT_TRANSLATABLE = 'not-translatable';
    public const SKIP_UNSUPPORTED = 'unsupported';
    public const SKIP_UNKNOWN_FIELD = 'unknown-field';
    public const SKIP_MISSING_NESTED = 'missing-nested';
    public const SKIP_MISSING_SEGMENT = 'missing-segment';

    /**
     * Reads the file and works out what would change, without saving anything.
     */
    public function plan(string $filePath, string $originalName, int $sourceSiteId, ?int $fallbackSiteId, bool $overwrite): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $sourceSite = Craft::$app->getSites()->getSiteById($sourceSiteId);
        if (!$sourceSite) {
            throw new \InvalidArgumentException("Unknown source site $sourceSiteId");
        }

        $plan = [
            'token' => StringHelper::randomString(32),
            'file' => $originalName,
            'sourceSiteId' => $sourceSiteId,
            'overwrite' => $overwrite,
            'sites' => [],
            'skippedSheets' => [],
            'createdAt' => time(),
        ];

        foreach ($this->readSheets($filePath, $ext) as $sheet) {
            if (strcasecmp(trim($sheet['title']), 'READ ME') === 0) {
                continue;
            }
            $site = $this->resolveSite($sheet['title'], $ext === 'csv' ? $fallbackSiteId : null);
            if (!$site) {
                $plan['skippedSheets'][] = ['sheet' => $sheet['title'], 'reason' => 'no-site'];
                continue;
            }
            if ($site->id === $sourceSite->id) {
                $plan['skippedSheets'][] = ['sheet' => $sheet['title'], 'reason' => 'source'];
                continue;
            }
            if (isset($plan['sites'][$site->id])) {
                $plan['skippedSheets'][] = ['sheet' => $sheet['title'], 'reason' => 'duplicate'];
                continue;
            }
            $plan['sites'][$site->id] = $this->planSheet($sheet, $site, $sourceSite, $overwrite);
        }

        return $plan;
    }

    /**
     * Applies a plan created by [[plan()]].
     *
     * @return array{saved: int, cells: int, errors: array<int, array{entryId: int, title: string, site: string, errors: string[]}>}
     */
    public function apply(array $plan): array
    {
        $result = ['saved' => 0, 'cells' => 0, 'errors' => []];
        $elements = Craft::$app->getElements();

        foreach ($plan['sites'] as $siteId => $sheet) {
            $siteId = (int)$siteId;
            $byElement = [];
            foreach ($sheet['changes'] as $change) {
                $byElement[$change['elementId']][] = $change;
            }

            foreach ($byElement as $elementId => $changes) {
                $element = $elements->getElementById((int)$elementId, null, $siteId);
                if (!$element) {
                    $result['errors'][] = [
                        'entryId' => $changes[0]['entryId'],
                        'title' => $changes[0]['entryTitle'],
                        'site' => $sheet['siteName'],
                        'errors' => [Craft::t('csv-export', 'Element no longer exists.')],
                    ];
                    continue;
                }

                // Text segments of one field are put back together in a single pass
                $segments = [];
                foreach ($changes as $change) {
                    if (($change['kind'] ?? null) === 'segment') {
                        $segments[$change['handle']][(int)$change['segment'] - 1] = (string)$change['new'];
                        continue;
                    }
                    $this->setValue($element, $change);
                }
                foreach ($segments as $handle => $replacements) {
                    $this->setSegments($element, $handle, $replacements);
                }

                try {
                    $saved = $elements->saveElement($element, true, true, false);
                } catch (Throwable $e) {
                    $saved = false;
                    $element->addError('general', $e->getMessage());
                }

                if ($saved) {
                    $result['saved']++;
                    $result['cells'] += count($changes);
                } else {
                    $result['errors'][] = [
                        'entryId' => $changes[0]['entryId'],
                        'title' => $changes[0]['entryTitle'],
                        'site' => $sheet['siteName'],
                        'errors' => $element->getErrorSummary(true),
                    ];
                }
            }
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Plan storage (between preview and confirmation)
    // -------------------------------------------------------------------------

    public function savePlan(array $plan): string
    {
        $dir = $this->planDir();
        FileHelper::createDirectory($dir);
        // Housekeeping: drop plans older than a day
        foreach (glob($dir . '/*.json') ?: [] as $old) {
            if (filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        FileHelper::writeToFile($dir . '/' . $plan['token'] . '.json', Json::encode($plan));
        return $plan['token'];
    }

    public function loadPlan(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9]{32}$/', $token)) {
            return null;
        }
        $path = $this->planDir() . '/' . $token . '.json';
        if (!is_file($path)) {
            return null;
        }
        return Json::decode(file_get_contents($path));
    }

    public function deletePlan(string $token): void
    {
        if (preg_match('/^[A-Za-z0-9]{32}$/', $token)) {
            @unlink($this->planDir() . '/' . $token . '.json');
        }
    }

    protected function planDir(): string
    {
        return Craft::$app->getPath()->getRuntimePath() . DIRECTORY_SEPARATOR . 'csv-export';
    }

    // -------------------------------------------------------------------------
    // Reading
    // -------------------------------------------------------------------------

    /**
     * @return array<int, array{title: string, rows: array<int, array<int, mixed>>}>
     */
    protected function readSheets(string $filePath, string $ext): array
    {
        if ($ext === 'docx') {
            return $this->readDocx($filePath);
        }
        if ($ext === 'csv') {
            $reader = new Csv();
            $reader->setInputEncoding(Csv::GUESS_ENCODING);
            $reader->setDelimiter($this->guessDelimiter($filePath));
        } else {
            $reader = IOFactory::createReader('Xlsx');
        }
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($filePath);

        $sheets = [];
        foreach ($spreadsheet->getAllSheets() as $worksheet) {
            $sheets[] = [
                'title' => $worksheet->getTitle(),
                'rows' => $worksheet->toArray(null, false, false, false),
            ];
        }
        $spreadsheet->disconnectWorksheets();

        return $sheets;
    }

    /**
     * Reads a Word document made by the "Translations (Word)" export: every table becomes a
     * sheet named after the target site handle, with one row per entry and one column per key.
     * The keys come from hidden runs in the left column; the translations from the right column.
     *
     * @return array<int, array{title: string, rows: array<int, array<int, mixed>>}>
     */
    protected function readDocx(string $filePath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new \RuntimeException('Could not open the Word document.');
        }
        $xml = $zip->getFromName('word/document.xml');
        $relsXml = $zip->getFromName('word/_rels/document.xml.rels');
        $zip->close();
        if ($xml === false) {
            throw new \RuntimeException('The Word document has no content.');
        }

        $doc = new \DOMDocument();
        $doc->loadXML($xml, LIBXML_NONET);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

        // Hyperlink targets (rId => URL)
        $this->docxLinks = [];
        if ($relsXml) {
            $rels = new \DOMDocument();
            $rels->loadXML($relsXml, LIBXML_NONET);
            foreach ($rels->getElementsByTagName('Relationship') as $rel) {
                if (str_ends_with((string)$rel->getAttribute('Type'), '/hyperlink')) {
                    $this->docxLinks[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
                }
            }
        }

        // Tables of the same target site (one per page) are merged into one sheet
        $bySite = []; // site handle => ['entries' => id => [key => text], 'keys' => [key => true]]
        foreach ($xpath->query('//w:tbl') as $table) {
            $site = null;
            $entries = []; // id => [key => text]
            $keys = [];

            foreach ($xpath->query('./w:tr', $table) as $tr) {
                $cells = $xpath->query('./w:tc', $tr);
                if ($cells->length === 0) {
                    continue;
                }
                $left = $cells->item(0);
                $meta = $this->docxMeta($xpath, $left);
                if (isset($meta['site'])) {
                    $site = $meta['site'];
                    continue;
                }
                if (!isset($meta['key']) || !isset($meta['id']) || $cells->length < 2) {
                    continue; // group row or unknown row
                }
                $text = $this->docxCellText($xpath, $cells->item(1));
                $entries[(int)$meta['id']][$meta['key']] = $text;
                $keys[$meta['key']] = true;
            }

            if ($site === null || !$entries) {
                continue;
            }
            $bySite[$site]['keys'] = ($bySite[$site]['keys'] ?? []) + $keys;
            foreach ($entries as $id => $values) {
                $bySite[$site]['entries'][$id] = ($bySite[$site]['entries'][$id] ?? []) + $values;
            }
        }

        $sheets = [];
        foreach ($bySite as $site => $data) {
            $keyList = array_keys($data['keys']);
            $rows = [array_merge(['id'], $keyList)];
            foreach ($data['entries'] as $id => $values) {
                $row = [(string)$id];
                foreach ($keyList as $key) {
                    $row[] = $values[$key] ?? '';
                }
                $rows[] = $row;
            }
            $sheets[] = ['title' => (string)$site, 'rows' => $rows];
        }

        return $sheets;
    }

    /**
     * Metadata from hidden runs ("csvx:id=14;key=blokken[1:hero].tekst#1").
     *
     * @return array<string, string>
     */
    protected function docxMeta(\DOMXPath $xpath, \DOMNode $cell): array
    {
        $meta = [];
        foreach ($xpath->query('.//w:r[w:rPr/w:vanish]/w:t', $cell) as $t) {
            $text = trim($t->textContent);
            if (!str_starts_with($text, 'csvx:')) {
                continue;
            }
            foreach (explode(';', substr($text, 5)) as $pair) {
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $meta[$k] = $v;
            }
        }
        return $meta;
    }

    /** @var array<string, string> hyperlink relationship id => URL of the document being read */
    protected array $docxLinks = [];

    /**
     * Visible text of a cell. Paragraphs and line breaks become "\n", hidden runs are
     * skipped, and Word formatting is turned back into simple HTML: bold → <strong>,
     * italic → <em>, underline → <u>, hyperlinks → <a href="…">.
     */
    protected function docxCellText(\DOMXPath $xpath, \DOMNode $cell): string
    {
        $paragraphs = [];
        foreach ($xpath->query('./w:p', $cell) as $p) {
            $paragraphs[] = $this->docxInline($xpath, $p);
        }
        return trim(implode("\n", $paragraphs));
    }

    /**
     * Runs (and hyperlinks) of a paragraph as text with simple HTML.
     */
    protected function docxInline(\DOMXPath $xpath, \DOMNode $paragraph): string
    {
        $html = '';
        $open = []; // currently open formatting tags in order
        $close = function() use (&$html, &$open) {
            while ($open) {
                $html .= '</' . array_pop($open) . '>';
            }
        };

        foreach ($xpath->query('./w:r | ./w:hyperlink | ./w:ins/w:r', $paragraph) as $node) {
            if ($node->localName === 'hyperlink') {
                $close();
                $rid = $node->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                $url = $this->docxLinks[$rid] ?? null;
                $inner = '';
                $innerOpen = [];
                foreach ($xpath->query('./w:r', $node) as $r) {
                    $inner .= $this->docxRun($xpath, $r, $innerOpen, false);
                }
                while ($innerOpen) {
                    $inner .= '</' . array_pop($innerOpen) . '>';
                }
                $html .= $url !== null ? '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . $inner . '</a>' : $inner;
                continue;
            }
            $html .= $this->docxRun($xpath, $node, $open, true);
        }
        $close();

        return $html;
    }

    /**
     * One run as (escaped) text, opening/closing formatting tags as the style changes.
     *
     * @param string[] $open
     */
    protected function docxRun(\DOMXPath $xpath, \DOMNode $run, array &$open, bool $trackStyle): string
    {
        if ($xpath->query('./w:rPr/w:vanish', $run)->length) {
            return '';
        }
        $wanted = [];
        if ($xpath->query('./w:rPr/w:b[not(@w:val="0") and not(@w:val="false")]', $run)->length) {
            $wanted[] = 'strong';
        }
        if ($xpath->query('./w:rPr/w:i[not(@w:val="0") and not(@w:val="false")]', $run)->length) {
            $wanted[] = 'em';
        }
        // Explicit underline only (a hyperlink's underline comes from its style, not from w:u)
        if ($xpath->query('./w:rPr/w:u[not(@w:val="none")]', $run)->length) {
            $wanted[] = 'u';
        }

        $text = '';
        foreach ($run->childNodes as $child) {
            if ($child->localName === 't') {
                $text .= $child->textContent;
            } elseif ($child->localName === 'br') {
                $text .= "\n";
            } elseif ($child->localName === 'tab') {
                $text .= "\t";
            }
        }
        if ($text === '') {
            return '';
        }

        $html = '';
        if ($open !== $wanted) {
            while ($open) {
                $html .= '</' . array_pop($open) . '>';
            }
            foreach ($wanted as $tag) {
                $html .= "<$tag>";
                $open[] = $tag;
            }
        }
        // Only escape when the cell actually carries formatting; plain text stays plain
        return $html . ($wanted || $open ? htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8') : $text);
    }

    protected function guessDelimiter(string $filePath): string
    {
        $fh = fopen($filePath, 'r');
        $line = (string)fgets($fh);
        fclose($fh);
        $counts = [';' => substr_count($line, ';'), ',' => substr_count($line, ','), "\t" => substr_count($line, "\t")];
        arsort($counts);
        $best = array_key_first($counts);
        return $counts[$best] > 0 ? $best : ',';
    }

    protected function resolveSite(string $sheetTitle, ?int $fallbackSiteId): ?Site
    {
        $sites = Craft::$app->getSites();
        $title = trim($sheetTitle);
        foreach ($sites->getAllSites() as $site) {
            if (
                strcasecmp($site->handle, $title) === 0
                || strcasecmp((string)$site->name, $title) === 0
                || strcasecmp((string)$site->language, $title) === 0
                || strcasecmp(mb_substr($site->handle, 0, 31), $title) === 0
            ) {
                return $site;
            }
        }
        return $fallbackSiteId ? $sites->getSiteById($fallbackSiteId) : null;
    }

    // -------------------------------------------------------------------------
    // Planning
    // -------------------------------------------------------------------------

    protected function planSheet(array $sheet, Site $site, Site $sourceSite, bool $overwrite): array
    {
        $result = [
            'siteId' => $site->id,
            'siteName' => $site->name,
            'siteHandle' => $site->handle,
            'sheet' => $sheet['title'],
            'rows' => 0,
            'changes' => [],
            'skipped' => [],
            'missing' => [],
            'error' => null,
        ];

        $rows = $sheet['rows'];
        $header = array_map(static fn($h) => trim((string)$h), (array)array_shift($rows));
        $idIndex = null;
        foreach ($header as $i => $column) {
            if (strcasecmp($column, 'id') === 0) {
                $idIndex = $i;
                break;
            }
        }
        if ($idIndex === null) {
            $result['error'] = 'no-id-column';
            return $result;
        }

        foreach ($rows as $row) {
            $row = (array)$row;
            $entryId = (int)($row[$idIndex] ?? 0);
            if ($entryId <= 0) {
                continue;
            }
            $result['rows']++;

            $target = Entry::find()->id($entryId)->siteId($site->id)->status(null)->one();
            if (!$target) {
                $result['missing'][] = $entryId;
                continue;
            }
            $source = Entry::find()->id($entryId)->siteId($sourceSite->id)->status(null)->one();

            // Nested element ids present in the row (e.g. "data[2].id" => 123)
            $nestedIds = [];
            foreach ($header as $i => $column) {
                if (preg_match('/^(.+\[\d+\])\.id$/', $column, $m) && !empty($row[$i])) {
                    $nestedIds[$m[1]] = (int)$row[$i];
                }
            }

            foreach ($header as $i => $column) {
                if ($i === $idIndex || $column === '' || str_ends_with($column, '].id')) {
                    continue;
                }
                $new = trim((string)($row[$i] ?? ''));
                if ($new === '') {
                    $this->skip($result, self::SKIP_EMPTY);
                    continue;
                }

                $descriptor = $this->resolve($target, $column, $nestedIds);
                if ($descriptor === 'id') {
                    continue;
                }
                if (is_string($descriptor)) {
                    $this->skip($result, $descriptor);
                    continue;
                }
                if ($this->normalize($descriptor['current']) === $this->normalize($new)) {
                    $this->skip($result, self::SKIP_UNCHANGED);
                    continue;
                }
                if (!$overwrite && $descriptor['current'] !== '') {
                    $sourceDescriptor = $source ? $this->resolve($source, $column, $nestedIds) : null;
                    $sourceCurrent = is_array($sourceDescriptor) ? $sourceDescriptor['current'] : null;
                    // Non-empty and different from the source text = already translated: keep it
                    if ($sourceCurrent === null || $this->normalize($descriptor['current']) !== $this->normalize($sourceCurrent)) {
                        $this->skip($result, self::SKIP_ALREADY_TRANSLATED);
                        continue;
                    }
                }

                $result['changes'][] = [
                    'elementId' => $descriptor['element']->id,
                    'entryId' => $target->id,
                    'entryTitle' => (string)$target->title,
                    'column' => $column,
                    'kind' => $descriptor['kind'],
                    'handle' => $descriptor['handle'] ?? null,
                    'seoKey' => $descriptor['seoKey'] ?? null,
                    'segment' => $descriptor['segment'] ?? null,
                    'old' => $descriptor['current'],
                    'new' => $new,
                ];
            }
        }

        return $result;
    }

    protected function skip(array &$result, string $reason): void
    {
        $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + 1;
    }

    protected function normalize(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Works out which element/attribute a column points to.
     *
     * @param array<string, int> $nestedIds
     * @return array{element: ElementInterface, kind: string, handle?: string, seoKey?: string, current: string}|string A descriptor, or a skip reason
     */
    protected function resolve(ElementInterface $element, string $column, array $nestedIds): array|string
    {
        $export = Plugin::getInstance()->export;

        // First path segment: handle, optional [n] or [n:type], optional #segment, optional .rest
        if (!preg_match('/^([^\[.#]+)(?:\[(\d+)(?::([A-Za-z0-9_-]+))?\])?(?:#(\d+))?(?:\.(.+))?$/', $column, $m)) {
            return self::SKIP_UNKNOWN_FIELD;
        }
        $handle = $m[1];
        $position = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
        $type = isset($m[3]) && $m[3] !== '' ? $m[3] : null;
        $segment = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : null;
        $rest = isset($m[5]) && $m[5] !== '' ? $m[5] : null;

        // Nested element: Matrix/Neo block or entry embedded in a CKEditor field
        if ($position !== null) {
            if ($rest === null || $rest === 'id') {
                return 'id';
            }
            $nested = $this->nestedElement($element, $handle, $position, $type, $nestedIds["{$handle}[$position]"] ?? null);
            if (!$nested) {
                return self::SKIP_MISSING_NESTED;
            }
            return $this->resolve($nested, $rest, []);
        }

        if ($handle === 'title' && $rest === null && $segment === null) {
            if (!$element->getIsTitleTranslatable()) {
                return self::SKIP_NOT_TRANSLATABLE;
            }
            return ['element' => $element, 'kind' => 'title', 'current' => (string)$element->title];
        }

        $field = $this->fieldByHandle($element, $handle);
        if (!$field) {
            return self::SKIP_UNKNOWN_FIELD;
        }
        $value = $element->getFieldValue($handle);

        // Content Block: single nested element (its own fields decide about translatability)
        if ($rest !== null && $value instanceof ElementInterface) {
            return $this->resolve($value, $rest, []);
        }

        if (!$field->getIsTranslatable($element)) {
            return self::SKIP_NOT_TRANSLATABLE;
        }

        if ($rest !== null) {
            $seo = $export->seoColumns($value, $handle);
            if ($seo === null || !array_key_exists("$handle.$rest", $seo)) {
                return self::SKIP_UNKNOWN_FIELD;
            }
            if (str_ends_with($rest, 'Image')) {
                return self::SKIP_UNSUPPORTED;
            }
            return ['element' => $element, 'kind' => 'seo', 'handle' => $handle, 'seoKey' => $rest, 'current' => $seo["$handle.$rest"]];
        }

        // Hyper link text
        if ($export->isHyperLinks($value)) {
            $text = $export->hyperLinkText($value);
            if ($text === null) {
                return self::SKIP_UNSUPPORTED;
            }
            return ['element' => $element, 'kind' => 'hyper', 'handle' => $handle, 'current' => $text];
        }

        if ($value instanceof ElementQueryInterface || $value instanceof ElementCollection || $value instanceof ElementInterface) {
            return self::SKIP_UNSUPPORTED;
        }

        $raw = $this->rawText($value);
        if ($raw === null) {
            if (!$export->isTextual($field, $value)) {
                return self::SKIP_UNSUPPORTED;
            }
            $raw = '';
        }

        // Text segment of a rich text field
        if ($segment !== null) {
            $segments = $export->segmenter()->segments($raw);
            if (!isset($segments[$segment - 1])) {
                return self::SKIP_MISSING_SEGMENT;
            }
            return ['element' => $element, 'kind' => 'segment', 'handle' => $handle, 'segment' => $segment, 'current' => $segments[$segment - 1]];
        }

        return ['element' => $element, 'kind' => 'field', 'handle' => $handle, 'current' => $raw];
    }

    /**
     * The raw stored text of a text-like value (HTML for rich text), or null when it isn't text.
     */
    protected function rawText(mixed $value): ?string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }
        if (Plugin::getInstance()->export->isCkeditorData($value)) {
            return (string)$value->getRawContent();
        }
        if (is_object($value) && method_exists($value, 'getRawContent')) {
            return (string)$value->getRawContent();
        }
        if (is_object($value) && method_exists($value, '__toString') && Plugin::getInstance()->export->isTextual(null, $value)) {
            return (string)$value;
        }
        return null;
    }

    protected function fieldByHandle(ElementInterface $element, string $handle): ?FieldInterface
    {
        $layout = $element->getFieldLayout();
        if (!$layout) {
            return null;
        }
        foreach ($layout->getCustomFields() as $field) {
            if ($field->handle === $handle) {
                return $field;
            }
        }
        return null;
    }

    protected function nestedElement(ElementInterface $owner, string $handle, int $n, ?string $type, ?int $nestedId): ?ElementInterface
    {
        if (!$this->fieldByHandle($owner, $handle)) {
            return null;
        }
        $export = Plugin::getInstance()->export;
        $value = $owner->getFieldValue($handle);
        $elements = [];
        if ($value instanceof ElementQueryInterface || $value instanceof ElementCollection) {
            $elements = array_values($value->all());
        } elseif ($export->isCkeditorData($value)) {
            $elements = $export->ckeditorEntries($value);
        }

        if ($nestedId) {
            foreach ($elements as $el) {
                if ((int)$el->id === $nestedId) {
                    return $el;
                }
            }
            return Craft::$app->getElements()->getElementById($nestedId, null, $owner->siteId);
        }

        $nested = $elements[$n - 1] ?? null;
        if ($nested && $type !== null && method_exists($nested, 'getType')) {
            try {
                $actual = $nested->getType()->handle ?? null;
            } catch (Throwable) {
                $actual = null;
            }
            if ($actual !== null && $actual !== $type) {
                return null; // the block at this position is of another type in this language
            }
        }
        return $nested;
    }

    // -------------------------------------------------------------------------
    // Writing
    // -------------------------------------------------------------------------

    protected function setValue(ElementInterface $element, array $change): void
    {
        $new = (string)$change['new'];

        switch ($change['kind']) {
            case 'title':
                $element->title = $new;
                return;

            case 'field':
                $element->setFieldValue($change['handle'], $new);
                return;

            case 'seo':
                $model = $element->getFieldValue($change['handle']);
                $this->setSeoValue($model, $change['seoKey'], $new);
                $element->setFieldValue($change['handle'], $model);
                return;

            case 'hyper':
                $links = $element->getFieldValue($change['handle']);
                $link = method_exists($links, 'first') ? $links->first() : null;
                if ($link) {
                    $link->linkText = $new;
                    $element->setFieldValue($change['handle'], $links);
                }
                return;
        }
    }

    /**
     * Replaces text segments (0-based index => text) in a rich text field.
     *
     * @param array<int, string> $replacements
     */
    protected function setSegments(ElementInterface $element, string $handle, array $replacements): void
    {
        $raw = $this->rawText($element->getFieldValue($handle));
        if ($raw === null) {
            return;
        }
        $html = Plugin::getInstance()->export->segmenter()->replace($raw, $replacements);
        $element->setFieldValue($handle, $html);
    }

    protected function setSeoValue(mixed $model, string $key, string $value): void
    {
        if (!is_object($model)) {
            return;
        }

        if (is_a($model, 'studioespresso\\seofields\\models\\SeoFieldModel')) {
            $map = ['metaTitle' => 'metaTitle', 'metaDescription' => 'metaDescription', 'socialTitle' => 'facebookTitle', 'socialDescription' => 'facebookDescription'];
            if (isset($map[$key])) {
                $model->{$map[$key]} = $value;
            }
            return;
        }

        if (is_a($model, 'nystudio107\\seomatic\\models\\MetaBundle')) {
            $map = ['metaTitle' => 'seoTitle', 'metaDescription' => 'seoDescription', 'socialTitle' => 'ogTitle', 'socialDescription' => 'ogDescription', 'twitterTitle' => 'twitterTitle', 'twitterDescription' => 'twitterDescription'];
            if (!isset($map[$key]) || !isset($model->metaGlobalVars)) {
                return;
            }
            $prop = $map[$key];
            $model->metaGlobalVars->$prop = $value;
            // Make sure SEOmatic uses the custom text rather than pulling it from a field
            if (isset($model->metaBundleSettings) && property_exists($model->metaBundleSettings, $prop . 'Source')) {
                $model->metaBundleSettings->{$prop . 'Source'} = 'fromCustom';
            }
            return;
        }

        if (is_a($model, 'ether\\seo\\models\\data\\SeoData')) {
            switch ($key) {
                case 'metaTitle':
                    $raw = $model->titleRaw;
                    if (is_array($raw) && count($raw) === 1) {
                        $model->titleRaw = [array_key_first($raw) => $value];
                    } else {
                        $model->titleRaw = [$value];
                    }
                    return;
                case 'metaDescription':
                    $model->descriptionRaw = $value;
                    return;
                default:
                    $network = str_starts_with($key, 'twitter') ? 'twitter' : 'facebook';
                    $prop = str_ends_with($key, 'Title') ? 'title' : 'description';
                    $social = $model->social[$network] ?? [];
                    if (is_object($social)) {
                        $social->$prop = $value;
                    } else {
                        $social = (array)$social;
                        $social[$prop] = $value;
                    }
                    $model->social[$network] = $social;
                    return;
            }
        }
    }
}
