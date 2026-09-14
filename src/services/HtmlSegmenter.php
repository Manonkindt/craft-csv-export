<?php

namespace manonkindt\csvexport\services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Splits rich text into translatable text segments and puts translations back.
 *
 * A segment is the text of one "leaf container": an element that only contains
 * text and inline formatting (strong, em, a, …). Consecutive sibling containers
 * with the same tag and class, separated only by <br>, are merged into one
 * segment (joined with line breaks). Block boundaries and styled spans with a
 * different class start a new segment. Nested Craft entries (<craft-entry>)
 * are skipped; they are exported as separate nested elements.
 *
 * Example: <h4><span class="small">Produits</span></h4>
 *          <h2><span class="a">Des classiques</span><br><span class="a">qui ont du</span><span class="b">caractère</span></h2>
 * gives the segments: "Produits" | "Des classiques\nqui ont du" | "caractère"
 */
class HtmlSegmenter
{
    /** Inline formatting tags that stay inside a segment (the translator sees them). */
    private const FORMATTING_TAGS = ['strong', 'b', 'em', 'i', 'u', 's', 'a', 'code', 'sub', 'sup', 'mark', 'small', 'abbr', 'cite', 'q', 'kbd'];

    /** Elements whose content is never exported. */
    private const SKIP_TAGS = ['craft-entry', 'script', 'style', 'svg', 'iframe', 'video', 'audio', 'img', 'figure', 'picture', 'table'];

    /**
     * True when the string contains HTML tags (otherwise it is plain text: one segment, no parsing).
     */
    public static function hasTags(string $html): bool
    {
        return (bool)preg_match('/<[a-z][^>]*>/i', $html);
    }

    /**
     * Returns the translatable segments of an HTML string, in document order.
     *
     * @return string[]
     */
    public function segments(string $html): array
    {
        if (!self::hasTags($html)) {
            $text = trim(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $text === '' ? [] : [$text];
        }

        [$doc, $root] = $this->load($html);
        $groups = $this->collect($root);

        return array_map(fn(array $group) => $this->groupText($group), $groups);
    }

    /**
     * Replaces segments (by index, 0-based) with translated texts and returns the new HTML.
     * Segments without a replacement keep their original text.
     *
     * @param array<int, string> $replacements
     */
    public function replace(string $html, array $replacements): string
    {
        if (!self::hasTags($html)) {
            return array_key_exists(0, $replacements) ? $replacements[0] : $html;
        }

        [$doc, $root] = $this->load($html);
        $groups = $this->collect($root);

        foreach ($replacements as $index => $text) {
            if (!isset($groups[$index])) {
                continue;
            }
            $this->replaceGroup($doc, $groups[$index], (string)$text);
        }

        return $this->save($doc, $root);
    }

    // -------------------------------------------------------------------------

    /** @var array<string, string> placeholder => original href value (see load()) */
    private array $hrefMap = [];

    /**
     * Replaces href values with placeholders before parsing: libxml percent-encodes
     * characters like {, } and | when serialising, which would break Craft reference
     * tags such as {entry:12@1:url}. save() and nodesToText() put the originals back.
     */
    protected function protectHrefs(string $html): string
    {
        return preg_replace_callback('/(\shref\s*=\s*)(["\'])(.*?)\2/is', function(array $m) {
            $token = 'csvxhref' . count($this->hrefMap) . 'x';
            $this->hrefMap[$token] = $m[3];
            return $m[1] . $m[2] . $token . $m[2];
        }, $html) ?? $html;
    }

    protected function restoreHrefs(string $html): string
    {
        if (!$this->hrefMap) {
            return $html;
        }
        return strtr($html, $this->hrefMap);
    }

    /**
     * @return array{0: DOMDocument, 1: DOMElement}
     */
    protected function load(string $html): array
    {
        $this->hrefMap = [];
        $html = $this->protectHrefs($html);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="csv-export-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('csv-export-root');
        if (!$root) {
            // Fallback: first element child
            foreach ($doc->childNodes as $node) {
                if ($node instanceof DOMElement) {
                    $root = $node;
                    break;
                }
            }
        }
        return [$doc, $root];
    }

    protected function save(DOMDocument $doc, DOMElement $root): string
    {
        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= $doc->saveHTML($child);
        }
        return $this->restoreHrefs($html);
    }

    /**
     * Collects segment groups. Each group is a list of "containers" (DOMElement leaf
     * containers, or arrays of bare inline nodes) that together form one segment.
     *
     * @return array<int, array<int, DOMElement|array<int, DOMNode>>>
     */
    protected function collect(DOMElement $element): array
    {
        $groups = [];
        $this->walk($element, $groups);
        return $groups;
    }

    /**
     * @param array<int, array<int, DOMElement|array<int, DOMNode>>> $groups
     */
    protected function walk(DOMElement $element, array &$groups): void
    {
        $children = iterator_to_array($element->childNodes);
        $bareRun = [];           // consecutive bare text / formatting nodes directly in $element
        $lastGroupSignature = null;
        $brSinceLast = false;    // a <br> directly follows the last container (merge candidate)

        $flushBare = function() use (&$bareRun, &$groups, &$lastGroupSignature, &$brSinceLast) {
            if ($bareRun && $this->runHasText($bareRun)) {
                $groups[] = [$bareRun];
            }
            $bareRun = [];
            $lastGroupSignature = null;
            $brSinceLast = false;
        };

        foreach ($children as $child) {
            if ($child instanceof DOMText) {
                if (self::trim($child->nodeValue) === '' && !$bareRun) {
                    continue; // leading whitespace between elements
                }
                $bareRun[] = $child;
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue; // comments etc.
            }
            $tag = strtolower($child->tagName);

            if (in_array($tag, self::SKIP_TAGS, true)) {
                $flushBare();
                continue;
            }
            if ($tag === 'br') {
                if ($bareRun) {
                    $bareRun[] = $child;
                } elseif ($lastGroupSignature !== null) {
                    // <br> between two mergeable containers: remember it in the last group
                    $groups[count($groups) - 1][] = $child;
                    $brSinceLast = true;
                }
                continue;
            }
            if ($this->isFormatting($child)) {
                $bareRun[] = $child;
                continue;
            }

            // A real container element: flush any bare run first
            if ($bareRun) {
                $flushBare();
            }

            if ($this->isLeafContainer($child)) {
                if (!$this->elementHasText($child)) {
                    $lastGroupSignature = null;
                    continue;
                }
                $signature = $tag . '.' . trim((string)$child->getAttribute('class'));
                if ($lastGroupSignature === $signature && $brSinceLast && $groups) {
                    // Same kind of container, separated only by <br>: one segment
                    $groups[count($groups) - 1][] = $child;
                } else {
                    $groups[] = [$child];
                }
                $lastGroupSignature = $signature;
                $brSinceLast = false;
            } else {
                $lastGroupSignature = null;
                $brSinceLast = false;
                $this->walk($child, $groups);
            }
        }

        $flushBare();
    }

    protected function isFormatting(DOMElement $el): bool
    {
        $tag = strtolower($el->tagName);
        if (in_array($tag, self::FORMATTING_TAGS, true)) {
            return true;
        }
        // A span without a class is plain formatting; a span with a class is a styled container
        return $tag === 'span' && trim((string)$el->getAttribute('class')) === '';
    }

    /**
     * A leaf container only holds text, <br> and formatting elements.
     */
    protected function isLeafContainer(DOMElement $el): bool
    {
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if ($tag === 'br') {
                    continue;
                }
                if (in_array($tag, self::SKIP_TAGS, true)) {
                    return false;
                }
                if (!$this->isFormatting($child) || !$this->isLeafContainer($child)) {
                    return false;
                }
            }
        }
        return true;
    }

    protected function elementHasText(DOMElement $el): bool
    {
        return self::trim($el->textContent) !== '';
    }

    /** trim() that also strips non-breaking spaces */
    protected static function trim(string $text): string
    {
        return trim($text, " \t\n\r\0\x0B\xC2\xA0");
    }

    /**
     * The element whose content holds the text: unwraps a single classless <span>
     * (or nested ones) so the translator doesn't see <span>…</span> around everything.
     */
    protected function innerTarget(DOMElement $container): DOMElement
    {
        while (true) {
            $onlyChild = null;
            foreach ($container->childNodes as $child) {
                if ($child instanceof DOMText && self::trim($child->nodeValue) === '') {
                    continue;
                }
                if ($onlyChild !== null) {
                    return $container;
                }
                $onlyChild = $child;
            }
            if ($onlyChild instanceof DOMElement && strtolower($onlyChild->tagName) === 'span' && trim((string)$onlyChild->getAttribute('class')) === '') {
                $container = $onlyChild;
                continue;
            }
            return $container;
        }
    }

    /**
     * @param DOMNode[] $run
     */
    protected function runHasText(array $run): bool
    {
        foreach ($run as $node) {
            if (self::trim($node->textContent) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Cell text for a group: containers joined with line breaks, <br> as line break,
     * formatting tags kept as-is.
     *
     * @param array<int, DOMElement|array<int, DOMNode>> $group
     */
    protected function groupText(array $group): string
    {
        $parts = [];
        foreach ($group as $container) {
            if ($container instanceof DOMElement && strtolower($container->tagName) === 'br') {
                continue; // separator between merged containers
            }
            $nodes = $container instanceof DOMElement ? iterator_to_array($this->innerTarget($container)->childNodes) : $container;
            $parts[] = self::trim($this->nodesToText($nodes));
        }
        return implode("\n", array_filter($parts, fn($p) => $p !== ''));
    }

    /**
     * @param DOMNode[] $nodes
     */
    protected function nodesToText(array $nodes, bool $top = true): string
    {
        $text = '';
        foreach ($nodes as $node) {
            if ($node instanceof DOMText) {
                $text .= $node->nodeValue;
            } elseif ($node instanceof DOMElement) {
                if (strtolower($node->tagName) === 'br') {
                    $text .= "\n";
                } elseif (strtolower($node->tagName) === 'span' && trim((string)$node->getAttribute('class')) === '') {
                    // Classless span: just its content (wrapTextInSpans() restores it on import)
                    $text .= $this->nodesToText(iterator_to_array($node->childNodes), false);
                } else {
                    $inner = $this->restoreHrefs($node->ownerDocument->saveHTML($this->simplified($node)));
                    $text .= preg_replace('/<br\s*\/?>/i', "\n", $inner);
                }
            }
        }
        if (!$top) {
            return $text;
        }
        // Collapse whitespace runs inside lines, keep the line breaks
        $lines = array_map(fn($l) => self::trim(preg_replace('/[ \t\r\f\x{00A0}]+/u', ' ', $l)), explode("\n", $text));
        return implode("\n", $lines);
    }

    /**
     * A copy of a formatting element the translator can read: classless <span> wrappers
     * are unwrapped and only the href of links is kept. The original attributes are
     * restored on import by matching the href.
     */
    protected function simplified(DOMElement $el): DOMElement
    {
        $clone = $el->cloneNode(true);
        $this->simplifyInPlace($clone);
        return $clone;
    }

    protected function simplifyInPlace(DOMElement $el): void
    {
        // Unwrap classless spans among the children
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                $this->simplifyInPlace($child);
                if (strtolower($child->tagName) === 'span' && trim((string)$child->getAttribute('class')) === '') {
                    while ($child->firstChild) {
                        $el->insertBefore($child->firstChild, $child);
                    }
                    $el->removeChild($child);
                }
            }
        }
        $keep = strtolower($el->tagName) === 'a' ? ['href'] : [];
        foreach (iterator_to_array($el->attributes) as $attr) {
            if (!in_array($attr->name, $keep, true)) {
                $el->removeAttribute($attr->name);
            }
        }
    }

    /**
     * Puts a translated text back into a group of containers.
     *
     * @param array<int, DOMElement|array<int, DOMNode>> $group
     */
    protected function replaceGroup(DOMDocument $doc, array $group, string $text): void
    {
        $containers = array_values(array_filter($group, fn($c) => !($c instanceof DOMElement && strtolower($c->tagName) === 'br')));
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));

        if (count($containers) > 1 && count($lines) === count($containers)) {
            // One line per merged container
            foreach ($containers as $i => $container) {
                $this->setContainerContent($doc, $container, $lines[$i]);
            }
            return;
        }

        // Everything into the first container; remove the others and the <br> separators
        $this->setContainerContent($doc, $containers[0], $text);
        foreach (array_slice($group, 1) as $extra) {
            if ($extra instanceof DOMElement) {
                $extra->parentNode?->removeChild($extra);
            } elseif (is_array($extra)) {
                foreach ($extra as $node) {
                    $node->parentNode?->removeChild($node);
                }
            }
        }
    }

    /**
     * @param DOMElement|array<int, DOMNode> $container
     */
    protected function setContainerContent(DOMDocument $doc, DOMElement|array $container, string $text): void
    {
        $fragmentHtml = $this->protectHrefs(str_replace("\n", '<br>', $this->escapeText($text)));
        $fragment = $doc->createDocumentFragment();
        $previous = libxml_use_internal_errors(true);
        $ok = $fragment->appendXML($this->toXmlFragment($fragmentHtml));
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok) {
            $fragment = $doc->createDocumentFragment();
            $fragment->appendChild($doc->createTextNode(strip_tags($text)));
        }

        if ($container instanceof DOMElement) {
            $target = $this->innerTarget($container);
            $originals = $this->collectAnchors($target);
            $wrapper = $this->singleAnchor($target);
            $spanWrapped = $this->textIsSpanWrapped($target);
            while ($target->firstChild) {
                $target->removeChild($target->firstChild);
            }
            $target->appendChild($fragment);
            $this->restoreAnchors($target, $originals, $wrapper);
            if ($spanWrapped) {
                $this->wrapTextInSpans($target);
            }
            return;
        }

        // Bare run: replace the first node with the fragment, drop the rest
        $first = $container[0];
        $parent = $first->parentNode;
        $originals = [];
        foreach ($container as $node) {
            if ($node instanceof DOMElement) {
                $originals += $this->collectAnchors($node, true);
            }
        }
        $marker = $doc->createComment('csvx');
        $parent->insertBefore($marker, $first);
        $parent->insertBefore($fragment, $marker);
        foreach ($container as $node) {
            $node->parentNode?->removeChild($node);
        }
        $this->restoreAnchors($parent, $originals, null);
        $marker->parentNode?->removeChild($marker);
    }

    /**
     * True when every piece of text directly in the element sat inside a classless <span>
     * (a common CKEditor artefact); the replacement then gets the same wrappers so the
     * markup stays identical apart from the text.
     */
    protected function textIsSpanWrapped(DOMElement $el): bool
    {
        $spans = 0;
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMText) {
                if (self::trim($child->nodeValue) !== '') {
                    return false;
                }
                continue;
            }
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'span' && trim((string)$child->getAttribute('class')) === '') {
                $spans++;
            }
        }
        return $spans > 0;
    }

    protected function wrapTextInSpans(DOMElement $el): void
    {
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof DOMText && self::trim($child->nodeValue) !== '') {
                $span = $el->ownerDocument->createElement('span');
                $el->replaceChild($span, $child);
                $span->appendChild($child);
            }
        }
    }

    /**
     * Original <a> elements inside an element, keyed by href.
     *
     * @return array<string, DOMElement>
     */
    protected function collectAnchors(DOMElement $el, bool $includeSelf = false): array
    {
        $anchors = [];
        if ($includeSelf && strtolower($el->tagName) === 'a') {
            $anchors[$this->hrefKey($el->getAttribute('href'))] = $el->cloneNode(true);
        }
        foreach ($el->getElementsByTagName('a') as $a) {
            $anchors[$this->hrefKey($a->getAttribute('href'))] = $a->cloneNode(true);
        }
        return $anchors;
    }

    /**
     * Comparison key for hrefs: placeholders resolved, percent-encoding and whitespace ignored,
     * so a link that went through Word (which encodes { } |) still matches its original.
     */
    protected function hrefKey(string $href): string
    {
        $href = $this->hrefMap[$href] ?? $href;
        return trim(rawurldecode($href));
    }

    /**
     * When the element's only content is one link (e.g. an address, phone or e-mail),
     * returns a clone of that link so a translation without the link can be re-wrapped.
     */
    protected function singleAnchor(DOMElement $el): ?DOMElement
    {
        $only = null;
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMText && self::trim($child->nodeValue) === '') {
                continue;
            }
            if ($only !== null) {
                return null;
            }
            $only = $child;
        }
        return $only instanceof DOMElement && strtolower($only->tagName) === 'a' ? $only->cloneNode(true) : null;
    }

    /**
     * Gives the new links their original attributes (target, rel, class, …) and inner
     * <span> wrapper back, matched by href. If the translation lost the link entirely
     * while the original was a single link around everything, wraps it again.
     *
     * @param array<string, DOMElement> $originals
     */
    protected function restoreAnchors(DOMElement $parent, array $originals, ?DOMElement $wrapper): void
    {
        $newAnchors = iterator_to_array($parent->getElementsByTagName('a'));

        if (!$newAnchors && $wrapper !== null) {
            $anchor = $wrapper->cloneNode(false);
            $inner = $this->innerSpanTemplate($wrapper);
            $host = $anchor;
            if ($inner !== null) {
                $host = $inner->cloneNode(false);
                $anchor->appendChild($host);
            }
            while ($parent->firstChild) {
                $host->appendChild($parent->firstChild);
            }
            $parent->appendChild($anchor);
            return;
        }

        foreach ($newAnchors as $a) {
            $original = $originals[$this->hrefKey($a->getAttribute('href'))] ?? null;
            if (!$original) {
                continue;
            }
            foreach ($original->attributes as $attr) {
                // The original href wins (exact value, e.g. a Craft reference tag)
                if ($attr->name === 'href' || !$a->hasAttribute($attr->name)) {
                    $a->setAttribute($attr->name, $attr->value);
                }
            }
            $inner = $this->innerSpanTemplate($original);
            if ($inner !== null && !$this->hasSingleSpanChild($a, $inner)) {
                $span = $inner->cloneNode(false);
                while ($a->firstChild) {
                    $span->appendChild($a->firstChild);
                }
                $a->appendChild($span);
            }
        }
    }

    /**
     * The single inline element that wrapped a link's text in the original markup
     * (a classless <span>, or <u>/<strong>/<em> around everything), if any.
     */
    protected function innerSpanTemplate(DOMElement $anchor): ?DOMElement
    {
        $only = null;
        foreach ($anchor->childNodes as $child) {
            if ($child instanceof DOMText && self::trim($child->nodeValue) === '') {
                continue;
            }
            if ($only !== null) {
                return null;
            }
            $only = $child;
        }
        if (!$only instanceof DOMElement) {
            return null;
        }
        $tag = strtolower($only->tagName);
        $isPlainSpan = $tag === 'span' && trim((string)$only->getAttribute('class')) === '';
        return $isPlainSpan || in_array($tag, ['u', 'strong', 'em', 'b', 'i'], true) ? $only : null;
    }

    /** True when the (translated) link already contains an element wrapper of that tag. */
    protected function hasSingleSpanChild(DOMElement $el, ?DOMElement $template = null): bool
    {
        if ($el->childNodes->length !== 1 || !$el->firstChild instanceof DOMElement) {
            return false;
        }
        $tag = strtolower($el->firstChild->tagName);
        return $template === null ? $tag === 'span' : $tag === strtolower($template->tagName);
    }

    /**
     * Escapes bare ampersands and stray "<" so the translator's text (which may contain
     * simple formatting tags) can be parsed as an XML fragment.
     */
    protected function escapeText(string $text): string
    {
        $text = preg_replace('/&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#x[0-9a-fA-F]+);)/', '&amp;', $text);
        // "<" not followed by a tag-like sequence
        return preg_replace('/<(?![a-zA-Z\/][^<>]*>)/', '&lt;', $text);
    }

    protected function toXmlFragment(string $html): string
    {
        // Self-close void tags so the fragment is well-formed XML
        $html = preg_replace('/<(br|hr)(\s[^>]*)?\s*\/?>/i', '<$1/>', $html);
        $html = preg_replace('/<img(\s[^>]*?)?\s*\/?>/i', '<img$1/>', $html);
        // Decode HTML-only named entities (&nbsp;, &eacute;, …); keep the five XML ones
        return preg_replace_callback(
            '/&([a-zA-Z][a-zA-Z0-9]*);/',
            fn($m) => in_array($m[1], ['amp', 'lt', 'gt', 'quot', 'apos'], true) ? $m[0] : html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $html
        );
    }
}
