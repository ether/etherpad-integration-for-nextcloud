<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

/**
 * Sanitizes Etherpad HTML for the read-only views (sanitize()) and for
 * seeding a pad from a file (forImport()).
 *
 * In the views one attribute survives, on one tag: `href` on `<a>`, and
 * only when it names http, https or mailto. Everything else — styles,
 * event handlers, classes, every attribute on every other tag — is
 * dropped. Unknown tags are unwrapped, while explicitly dangerous/embedded
 * content tags are removed with their content.
 *
 * scan() leaves out the attributes the rebuild does not read, before
 * libxml parses the HTML.
 */
class SnapshotHtmlSanitizer {
	private const FORBIDDEN_TAGS = [
		'script',
		'style',
		'iframe',
		'object',
		'svg',
		'math',
		'img',
		'video',
		'audio',
		'link',
		'meta',
		'title',
	];

	private const ALLOWED_TAGS = [
		'p',
		'br',
		'ul',
		'ol',
		'li',
		'h1',
		'h2',
		'h3',
		'h4',
		'h5',
		'h6',
		'strong',
		'b',
		'em',
		'i',
		'u',
		's',
		'del',
		'blockquote',
		'pre',
		'code',
		'a',
	];

	/**
	 * An allowlist rather than a `javascript:` denylist: everything a
	 * denylist would have to anticipate — `data:`, `vbscript:`, a scheme
	 * some browser adds later — is simply not on this list. An address that
	 * does not start with a listed scheme as written is dropped too: a
	 * relative link would resolve against this Nextcloud.
	 */
	private const ALLOWED_LINK_SCHEMES = '/\A(?:https?|mailto):/i';

	/**
	 * Removed with their content when seeding: the ones the views remove,
	 * and those whose content a browser keeps out of the page.
	 */
	private const IMPORT_DROPPED_TAGS = [...self::FORBIDDEN_TAGS, 'template', 'noscript'];

	/** The tags of a line, which an alignment belongs to. */
	private const IMPORT_LINE_TAGS = ['p', 'div', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code'];

	/** The tags Etherpad's import and the import of its common plugins read. */
	private const IMPORT_TAGS = [
		...self::IMPORT_LINE_TAGS,
		'br', 'ul', 'ol', 'li',
		'b', 'strong', 'i', 'em', 'u', 'ins', 's', 'del', 'span', 'sub', 'sup',
	];

	/** The longest class or style value kept when seeding, in bytes: many times what an export writes. */
	private const IMPORT_VALUE_MAX_BYTES = 4096;

	/**
	 * Tags scan() leaves out while it keeps their content, as libxml reads
	 * them otherwise than a browser or not the same in every version: html,
	 * head and body end an open paragraph to it; embed and source have no
	 * content but are open to it; and what the others hold is plain text to
	 * some versions, up to an end tag that may never come.
	 */
	private const LEFT_OUT_TAGS = [
		'html', 'head', 'body',
		'embed', 'source',
		'plaintext', 'xmp', 'noembed', 'noframes', 'textarea',
	];

	/** What the HTML tokenizer counts as space between attributes. */
	private const SPACE = " \t\n\r\f";

	/** A tag up to the end of its name. libxml reads the same name up to MAX_NAME_LENGTH, but takes what stands before a `:` for a prefix. */
	private const TAG_START = '~\G<(/?)([A-Za-z][A-Za-z0-9:_.-]*)~';

	/**
	 * The longest tag name scan() keeps, in characters. libxml can read only
	 * that many and make attributes of the rest, which would not count
	 * towards MAX_TAGS_AND_ATTRIBUTES.
	 */
	private const MAX_NAME_LENGTH = 100;

	/**
	 * The most start tags and attributes scan() keeps, counted together.
	 * libxml takes over a hundred bytes of memory for each tag, and more for
	 * each attribute, however short it is in the HTML. End tags, which libxml
	 * has to read as well, have the same limit, counted on their own: HTML
	 * that closes each of its tags has no more of them than start tags.
	 */
	private const MAX_TAGS_AND_ATTRIBUTES = 250_000;

	/** Stands behind HTML that scan() read to its end. No tag of a file can pass for it, as scan() keeps no id. */
	private const END = '<x-end id="end"></x-end>';

	/**
	 * Null where the HTML is too large to show: past the preview size
	 * limit, as it is or once filtered, or past MAX_TAGS_AND_ATTRIBUTES.
	 */
	public function sanitize(string $html): ?string {
		if (self::nullIfTooLarge($html) === null) {
			return null;
		}
		$document = self::parse(trim($html), ['a' => ['href']]);
		return $document === null ? null : self::nullIfTooLarge(trim(self::rebuildChildren($document, false)));
	}

	/**
	 * A file's HTML as Etherpad's setHTML may get it: its text, and of its
	 * markup only the formatting that Etherpad and its common plugins export
	 * and import.
	 *
	 * Null where the text is to be seeded instead: HTML past a limit of
	 * sanitize(), HTML whose rest would be lost (losesItsEnd()), and HTML
	 * that shows nothing once filtered, which would seed an empty pad.
	 */
	public function forImport(string $html): ?string {
		if (self::nullIfTooLarge($html) === null) {
			return null;
		}
		$document = self::parse($html, array_fill_keys(self::IMPORT_TAGS, ['class', 'style']));
		if ($document === null || self::losesItsEnd($document)) {
			return null;
		}
		$output = self::nullIfTooLarge(trim(self::rebuildChildren($document, true)));
		if ($output === null || !self::showsText($output)) {
			return null;
		}
		// As the entity: some versions of Etherpad read the bare character as
		// a space, and more than one space in a row as one.
		return self::nullIfTooLarge(str_replace("\u{00A0}", '&nbsp;', $output));
	}

	/** Null past the preview size limit, else $html. Filtering can take it there, for example by escaping text. */
	private static function nullIfTooLarge(string $html): ?string {
		return strlen($html) <= EtherpadClient::PREVIEW_MAX_BYTES ? $html : null;
	}

	/**
	 * Whether sanitized HTML shows anything but space. Etherpad pads out
	 * empty lines with `&nbsp;`, so that and its zero-width kin are space
	 * too. The text is judged escaped, as every character escape() rewrites
	 * is visible either way.
	 */
	public static function showsText(string $html): bool {
		return preg_match('/[^\s\x{00A0}\x{200B}\x{FEFF}]/u', strip_tags($html)) === 1;
	}

	/**
	 * What libxml makes of $html once scan() has been over it, in a body
	 * given to it: where libxml adds the body itself, it can put loose text
	 * into a paragraph the file does not have. Null where scan() gives none.
	 *
	 * Where a caller collects libxml's errors, that is off meanwhile: it
	 * would take memory for each stray tag, and nothing reads them.
	 *
	 * @param array<string,list<string>> $keep as for scan()
	 */
	private static function parse(string $html, array $keep): ?\DOMDocument {
		$html = self::scan($html, $keep);
		if ($html === null) {
			return null;
		}
		// A byte that is not UTF-8 can have libxml read all that follows as
		// Latin-1. Not before the scan: the `?` such a byte becomes would
		// make a processing instruction of a `<` in front of it.
		$html = mb_scrub($html, 'UTF-8');
		// Overwritten, so that the scan's result is not kept while libxml reads.
		$html = '<?xml encoding="UTF-8"><body>' . $html;
		$previous = libxml_use_internal_errors(false);
		$document = new \DOMDocument();
		$document->loadHTML($html, LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
		// The last error outlives the parse that raised it.
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		return $document;
	}

	/**
	 * Whether seeding from $document would lose the rest of its HTML: END is
	 * missing, as scan() or libxml stopped early (libxml at tags nested past
	 * its limit), or stands in a tag that is removed with its content.
	 */
	private static function losesItsEnd(\DOMDocument $document): bool {
		$node = $document->getElementById('end');
		if ($node === null) {
			return true;
		}
		while ($node !== null && !in_array($node->nodeName, self::IMPORT_DROPPED_TAGS, true)) {
			$node = $node->parentNode;
		}
		return $node !== null;
	}

	/**
	 * $html with every tag rewritten as its name and the attributes $keep
	 * names for it, and without comments, declarations, processing
	 * instructions, and script or style with their content. END follows,
	 * but not where the input never closes a construct: what comes after
	 * that is dropped with it. Null where that would leave more than
	 * MAX_TAGS_AND_ATTRIBUTES, or more end tags than that.
	 *
	 * Also left out is what libxml reads otherwise than a browser:
	 * LEFT_OUT_TAGS; tags with a `:` in their name, which it takes for the
	 * tag after the prefix; tags with a name past MAX_NAME_LENGTH; a NUL,
	 * which can stop it; and an svg or math that closes itself but is open
	 * to it.
	 *
	 * One forward pass over offsets.
	 *
	 * @param array<string,list<string>> $keep attribute names by tag name, all lower case
	 */
	private static function scan(string $html, array $keep): ?string {
		$html = str_replace("\0", '', $html);
		$out = '';
		$length = strlen($html);
		$pos = 0;
		$kept = 0;
		$endTags = 0;
		while (($lt = strpos($html, '<', $pos)) !== false) {
			$out .= substr($html, $pos, $lt - $pos);
			if (substr_compare($html, '<!--', $lt, 4) === 0) {
				// `<!-->` and `<!--->` are whole comments, and `--!>` ends one too.
				if (preg_match('/\G-?>|--!?>/', $html, $end, PREG_OFFSET_CAPTURE, $lt + 4) !== 1) {
					return $out;
				}
				$pos = $end[0][1] + strlen($end[0][0]);
				continue;
			}

			if (preg_match(self::TAG_START, $html, $tag, 0, $lt) !== 1) {
				// Any other `<` is text, as a browser shows it.
				if (!in_array($html[$lt + 1] ?? '', ['!', '?', '/'], true)) {
					$out .= '&lt;';
					$pos = $lt + 1;
					continue;
				}
				// A declaration, a processing instruction, or `</` without a
				// name: to the tokenizer all of them run to the next `>`.
				$end = strpos($html, '>', $lt + 2);
				if ($end === false) {
					return $out;
				}
				$pos = $end + 1;
				continue;
			}

			$closing = $tag[1] === '/';
			$name = strtolower($tag[2]);
			[$end, $values, $closesItself] = self::readAttributes($html, $lt + strlen($tag[0]), $keep[$name] ?? []);
			if ($end >= $length) {
				return $out;
			}
			$pos = $end + 1;
			if (strlen($name) > self::MAX_NAME_LENGTH || in_array($name, self::LEFT_OUT_TAGS, true) || str_contains($name, ':')) {
				continue;
			}
			if ($closing) {
				if (++$endTags > self::MAX_TAGS_AND_ATTRIBUTES) {
					return null;
				}
				$out .= '</' . $name . '>';
				continue;
			}
			if ($name === 'script' || $name === 'style') {
				$after = self::afterEndTag($html, $name, $pos);
				if ($after === null) {
					return $out;
				}
				$pos = $after;
				continue;
			}
			// The slash of `<p/>` means nothing; only svg and math heed theirs.
			if ($closesItself && ($name === 'svg' || $name === 'math')) {
				continue;
			}
			$kept += 1 + count($values);
			if ($kept > self::MAX_TAGS_AND_ATTRIBUTES) {
				return null;
			}

			$out .= '<' . $name;
			foreach ($values as $attribute => $value) {
				$out .= ' ' . $attribute . '="' . self::escape($value) . '"';
			}
			$out .= '>';
		}
		return $out . substr($html, $pos) . self::END;
	}

	/**
	 * A tag's attributes read forward from $from, as the HTML tokenizer
	 * reads them: a quote opens a value only right after `=` and the
	 * spaces that may follow it, so a `>` inside such a value does not end
	 * the tag and one anywhere else does.
	 *
	 * @param list<string> $wanted
	 * @return array{int,array<string,string>,bool} the offset of the `>` that ends the tag, or the input's length where none does; the first value of each wanted attribute, entities decoded; and whether a `/` that is no part of a value stands right before that `>`
	 */
	private static function readAttributes(string $html, int $from, array $wanted): array {
		$length = strlen($html);
		$values = [];
		while (true) {
			$skipped = strspn($html, self::SPACE . '/', $from);
			$from += $skipped;
			if ($from >= $length || $html[$from] === '>') {
				return [$from, $values, $skipped > 0 && $html[$from - 1] === '/'];
			}
			// A name runs to a space, `/`, `>` or `=`, but its first
			// character can be `=`.
			$nameLength = 1 + strcspn($html, self::SPACE . '/>=', $from + 1);
			$name = strtolower(substr($html, $from, $nameLength));
			$from += $nameLength;
			$afterName = $from + strspn($html, self::SPACE, $from);
			$value = '';
			if (($html[$afterName] ?? '') === '=') {
				$from = $afterName + 1;
				$from += strspn($html, self::SPACE, $from);
				$quote = $html[$from] ?? '';
				if ($quote === '"' || $quote === "'") {
					$close = strpos($html, $quote, $from + 1);
					if ($close === false) {
						return [$length, $values, false];
					}
					$value = substr($html, $from + 1, $close - $from - 1);
					$from = $close + 1;
				} else {
					$valueLength = strcspn($html, self::SPACE . '>', $from);
					$value = substr($html, $from, $valueLength);
					$from += $valueLength;
				}
			}
			if (in_array($name, $wanted, true) && !isset($values[$name])) {
				$values[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			}
		}
	}

	/**
	 * The offset just past the end tag of the script or style whose content
	 * starts at $from, or null where none ends it.
	 *
	 * The name is compared in place: stripos() before PHP 8.2, and
	 * preg_match() ignoring case without JIT, can go through the rest of the
	 * input on each call.
	 */
	private static function afterEndTag(string $html, string $name, int $from): ?int {
		$nameLength = strlen($name);
		while (($at = strpos($html, '</', $from)) !== false) {
			$after = $at + 2 + $nameLength;
			if (substr_compare($html, $name, $at + 2, $nameLength, true) === 0 && strspn($html, self::SPACE . '/>', $after, 1) === 1) {
				[$end] = self::readAttributes($html, $after, []);
				return $end >= strlen($html) ? null : $end + 1;
			}
			$from = $at + 2;
		}
		return null;
	}

	/**
	 * $node written anew with only what the views show or, $forImport, what
	 * may go into a pad. A tag on neither of the profile's two lists leaves
	 * its content.
	 */
	private static function rebuild(\DOMNode $node, bool $forImport): string {
		if ($node instanceof \DOMText) {
			return self::escape($node->nodeValue ?? '');
		}
		if (!$node instanceof \DOMElement) {
			return '';
		}

		$tag = $node->tagName;
		if (in_array($tag, $forImport ? self::IMPORT_DROPPED_TAGS : self::FORBIDDEN_TAGS, true)) {
			return '';
		}

		$content = self::rebuildChildren($node, $forImport);
		if (!in_array($tag, $forImport ? self::IMPORT_TAGS : self::ALLOWED_TAGS, true)) {
			return $content;
		}
		if ($tag === 'br') {
			return '<br>';
		}
		if ($tag === 'a') {
			$href = trim($node->getAttribute('href'));
			// A link with nowhere safe to go is still text worth keeping.
			if (preg_match(self::ALLOWED_LINK_SCHEMES, $href) !== 1) {
				return $content;
			}

			return '<a href="' . self::escape($href) . '" target="_blank" rel="noopener noreferrer">' . $content . '</a>';
		}
		$attributes = $forImport
			? self::importClass($tag, $node->getAttribute('class')) . self::importStyle($tag, $node->getAttribute('style'))
			: '';
		return '<' . $tag . $attributes . '>' . $content . '</' . $tag . '>';
	}

	private static function rebuildChildren(\DOMNode $node, bool $forImport): string {
		$content = '';
		/** @var \DOMNode $child */
		foreach ($node->childNodes as $child) {
			$content .= self::rebuild($child, $forImport);
		}
		return $content;
	}

	private static function escape(string $text): string {
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	/**
	 * A list keeps its type, as Etherpad's export writes it; a span keeps its
	 * `name:value` classes, the form in which plugins such as ep_font_color
	 * and ep_font_size export their formats.
	 */
	private static function importClass(string $tag, string $class): string {
		$kept = match ($tag) {
			'ul', 'ol' => '/^(?:bullet|number|indent)$/',
			'span' => '/^[A-Za-z][A-Za-z0-9-]*:[A-Za-z0-9_-]+$/',
			default => null,
		};
		if ($kept === null || strlen($class) > self::IMPORT_VALUE_MAX_BYTES) {
			return '';
		}
		preg_match_all('/\S+/', $class, $tokens);
		$classes = array_unique(preg_grep($kept, $tokens[0]));
		return $classes === [] ? '' : ' class="' . implode(' ', $classes) . '"';
	}

	/**
	 * One declaration, written anew: the alignment of a line's tag, as
	 * ep_align exports it, or the font family of a span, as ep_font_family
	 * does.
	 */
	private static function importStyle(string $tag, string $style): string {
		if (strlen($style) > self::IMPORT_VALUE_MAX_BYTES) {
			return '';
		}
		foreach (explode(';', $style) as $declaration) {
			[$property, $value] = array_map('trim', explode(':', $declaration, 2) + [1 => '']);
			$property = strtolower($property);
			if ($property === 'text-align' && in_array($tag, self::IMPORT_LINE_TAGS, true)
				&& preg_match('/^(?:left|center|right|justify)$/i', $value) === 1) {
				return ' style="text-align:' . strtolower($value) . '"';
			}
			if ($property === 'font-family' && $tag === 'span'
				&& preg_match("/^[A-Za-z0-9 ,'-]{1,200}$/", $value) === 1) {
				return ' style="font-family:' . self::escape($value) . '"';
			}
		}
		return '';
	}
}
