<?php

namespace manonkindt\csvexport\exporters;

use Craft;
use craft\base\ElementExporter;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;
use craft\models\Site;
use manonkindt\csvexport\Plugin;
use manonkindt\csvexport\services\WordDocument;

/**
 * Export type for the entries index "Export…" dialog: a Word document with the
 * source texts on the left and an empty column on the right for the translator.
 * One table per target language; grey rows mark the page (entry) and the block.
 *
 * Hidden runs in the left column carry the entry id and column key, so the
 * document can be imported again with Utilities → CSV Import.
 */
class TranslationDocumentExporter extends ElementExporter
{
    public const META_PREFIX = 'csvx:';

    public static function displayName(): string
    {
        return Craft::t('csv-export', 'Translations (Word, source | translation)');
    }

    public static function isFormattable(): bool
    {
        return false;
    }

    public function export(ElementQueryInterface $query): string
    {
        /** @var Entry[] $entries */
        $entries = $query->all();
        $sourceSite = $entries ? $entries[0]->getSite() : Craft::$app->getSites()->getCurrentSite();

        return $this->build($entries, $sourceSite);
    }

    /**
     * Builds the document for the given entries (from the source site) and every other site they live in.
     *
     * @param Entry[] $entries
     * @param Site[]|null $targetSites Defaults to all other sites of the entries' sections
     */
    public function build(array $entries, Site $sourceSite, ?array $targetSites = null): string
    {
        $export = Plugin::getInstance()->export;
        $doc = new WordDocument();
        $siteName = Craft::t('site', Craft::$app->getSites()->getPrimarySite()->name);

        $targetSites ??= array_values(array_filter(
            TranslationWorkbookExporter::sitesForEntries($entries, $sourceSite),
            fn(Site $site) => $site->id !== $sourceSite->id
        ));

        [$sourceColumns, $sourceRows] = $export->buildTranslationTable($entries, $sourceSite->id);
        $labels = $export->translationLabels($sourceColumns);
        $meta = $export->getLabelMeta();
        $sourceById = [];
        foreach ($sourceRows as $row) {
            $sourceById[(int)$row['id']] = $row;
        }
        $segmentCounts = [];
        foreach ($sourceColumns as $key) {
            if (($pos = strrpos($key, '#')) !== false) {
                $base = substr($key, 0, $pos);
                $segmentCounts[$base] = ($segmentCounts[$base] ?? 0) + 1;
            }
        }

        $doc->title($siteName . ' — ' . Craft::t('csv-export', 'Translations'));
        $doc->subtitle(sprintf('%s → %s · %s', $this->siteLabel($sourceSite), implode(', ', array_map(fn(Site $s) => $this->siteLabel($s), $targetSites)), Craft::$app->getFormatter()->asDate(new \DateTime(), 'medium')));

        $lines = [
            Craft::t('csv-export', 'Fill in the right-hand column with your translation. Leave the left-hand column and the grey rows unchanged.'),
            Craft::t('csv-export', 'Empty cells are ignored on import. Formatting tags such as <strong> or <a> must stay in place; translate only the text between them.'),
        ];
        if (!str_starts_with(Craft::$app->language, 'en')) {
            $lines[] = 'Fill in the right-hand column with your translation. Leave the left-hand column and the grey rows unchanged. Empty cells are ignored on import. Formatting tags such as <strong> or <a> must stay in place; translate only the text between them.';
        }
        foreach ($lines as $line) {
            $doc->text($line, ['color' => WordDocument::COLOR_MUTED]);
        }

        foreach ($targetSites as $index => $targetSite) {
            if ($index > 0) {
                $doc->pageBreak();
            }
            [, $targetRows] = $export->buildTranslationTable($entries, $targetSite->id);
            $targetById = [];
            foreach ($targetRows as $row) {
                $targetById[(int)$row['id']] = $row;
            }

            $rows = [[
                'type' => 'header',
                'cells' => [$this->siteLabel($sourceSite), $this->siteLabel($targetSite)],
                'hidden' => self::META_PREFIX . 'site=' . $targetSite->handle . ';source=' . $sourceSite->handle,
            ]];

            foreach ($entries as $entry) {
                $source = $sourceById[$entry->id] ?? null;
                if (!$source) {
                    continue;
                }
                $target = $targetById[$entry->id] ?? [];
                $rows[] = [
                    'type' => 'group',
                    'text' => (string)$entry->title,
                    'fill' => WordDocument::COLOR_ENTRY,
                    'hidden' => self::META_PREFIX . 'id=' . $entry->id,
                ];

                $currentBlock = null;
                foreach ($sourceColumns as $key) {
                    if ($key === 'id') {
                        continue;
                    }
                    $sourceText = (string)($source[$key] ?? '');
                    if (trim($sourceText) === '') {
                        continue;
                    }

                    // Grey row when we enter another block (the label parts minus the field)
                    $parts = $meta[$key]['parts'] ?? [];
                    array_pop($parts);
                    $blockLabel = implode(' › ', array_map(fn(array $p) => isset($p['position']) ? $p['name'] . ' ' . $p['position'] : $p['name'], $parts));
                    if ($blockLabel !== '' && $blockLabel !== $currentBlock) {
                        $rows[] = ['type' => 'group', 'text' => $blockLabel, 'fill' => WordDocument::COLOR_BLOCK];
                    }
                    $currentBlock = $blockLabel === '' ? $currentBlock : $blockLabel;

                    // Field caption: the field name, with the segment number when the field has several
                    $fieldPart = $meta[$key]['parts'] ?? [];
                    $caption = $fieldPart ? (string)end($fieldPart)['name'] : ($labels[$key] ?? $key);
                    if (!empty($meta[$key]['segment']) && ($segmentCounts[$meta[$key]['base']] ?? 0) > 1) {
                        $caption .= ' (' . $meta[$key]['segment'] . ')';
                    }

                    // Prefill only when the target already differs from the source (= already translated)
                    $targetText = (string)($target[$key] ?? '');
                    if (trim($targetText) === '' || $this->normalize($targetText) === $this->normalize($sourceText)) {
                        $targetText = '';
                    }

                    $rows[] = [
                        'type' => 'row',
                        'caption' => $caption,
                        'cells' => [$sourceText, $targetText],
                        'hidden' => self::META_PREFIX . 'id=' . $entry->id . ';key=' . $key,
                    ];
                }
            }

            $doc->table($rows);
        }

        return $doc->toString();
    }

    public function getFilename(): string
    {
        return sprintf('%s-translations-%s.docx', parent::getFilename(), date('Ymd-His'));
    }

    protected function siteLabel(Site $site): string
    {
        return sprintf('%s (%s)', Craft::t('site', $site->name), $site->language);
    }

    protected function normalize(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value));
    }
}
