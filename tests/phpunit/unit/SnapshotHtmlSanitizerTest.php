<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Service\EtherpadClient;
use OCA\EtherpadNextcloud\Service\SnapshotHtmlSanitizer;
use PHPUnit\Framework\TestCase;

class SnapshotHtmlSanitizerTest extends TestCase {
	public function testEmptyInputReturnsEmptyString(): void {
		$this->assertSame('', $this->sanitize(" \n "));
	}

	public function testPreservesBasicBlockAndInlineTags(): void {
		$this->assertSame(
			'<h1>Title</h1><p><strong>Bold</strong> <em>Italic</em> <u>Under</u></p>',
			$this->sanitize('<h1>Title</h1><p><strong>Bold</strong> <em>Italic</em> <u>Under</u></p>')
		);
	}

	public function testPreservesLists(): void {
		$this->assertSame(
			'<ol><li>One</li><li>Two<ul><li>Nested</li></ul></li></ol>',
			$this->sanitize('<ol start="1" class="number"><li>One</li><li>Two<ul><li>Nested</li></ul></li></ol>')
		);
	}

	public function testPreservesPreCodeAndBlockquote(): void {
		$this->assertSame(
			'<blockquote>Quote</blockquote><pre><code>$ echo test</code></pre>',
			$this->sanitize('<blockquote cite="x">Quote</blockquote><pre><code>$ echo test</code></pre>')
		);
	}

	public function testPreservesLineBreakAsVoidTag(): void {
		$this->assertSame('<p>A<br>B</p>', $this->sanitize('<p>A<br>B</p>'));
	}

	public function testDropsAllAttributes(): void {
		$this->assertSame(
			'<h1>Title</h1><p>Text</p>',
			$this->sanitize('<h1 style="color:red" onclick="alert(1)">Title</h1><p class="lead" data-x="1">Text</p>')
		);
	}

	public function testDropsUrlBearingAttributesFromFormattingTags(): void {
		$this->assertSame(
			'<p><strong>Bold</strong> <em>Italic</em></p>',
			$this->sanitize('<p><strong formaction="https://evil.test">Bold</strong> <em background="javascript:alert(1)">Italic</em></p>')
		);
	}

	public function testUnwrapsUnknownTagsButKeepsTextContent(): void {
		$this->assertSame(
			'<p>Before custom text after</p>',
			$this->sanitize('<p>Before <custom-element data-x="1">custom <span>text</span></custom-element> after</p>')
		);
	}

	public function testUnwrapsLinksButKeepsPlainText(): void {
		$this->assertSame(
			'<p>Read this link</p>',
			$this->sanitize('<p>Read <a href="javascript:alert(1)" onclick="alert(2)">this link</a></p>')
		);
	}

	public function testDropsScriptWithContent(): void {
		$this->assertSame('<p>Safe</p>', $this->sanitize('<p>Safe<script>alert(1)</script></p>'));
	}

	public function testDropsEmbeddedMediaWithContent(): void {
		$this->assertSame(
			'<p>Safe</p>',
			$this->sanitize('<p>Safe<iframe src="x">fallback</iframe><svg><text>svg text</text></svg><img src="x"></p>')
		);
	}

	public function testEscapesTextContent(): void {
		$this->assertSame(
			'<p>Tom &amp; Jerry &quot;quoted&quot;</p>',
			$this->sanitize('<p>Tom & Jerry "quoted"</p>')
		);
	}

	public function testEscapesEntityDecodedLessThanText(): void {
		$this->assertSame(
			'<p>1 &lt; 2</p>',
			$this->sanitize('<p>1 &lt; 2</p>')
		);
	}

	public function testMalformedHtmlIsParsedAndSanitized(): void {
		$this->assertSame(
			'<p><strong>Bold</strong></p>',
			$this->sanitize('<p><strong>Bold')
		);
	}

	public function testWholeDocumentInputUsesBodyChildren(): void {
		$this->assertSame(
			'<h2>Heading</h2><p>Body</p>',
			$this->sanitize('<!DOCTYPE HTML><html><body><h2>Heading</h2><p>Body</p></body></html>')
		);
	}

	/** Only the body counts: a head's title is no text of the pad. */
	public function testLeavesTheHeadOut(): void {
		$this->assertSame(
			'<p>Body</p>',
			$this->sanitize('<html><head><title>Export of a pad</title></head><body><p>Body</p></body></html>')
		);
	}

	/** Read as UTF-8: libxml takes markup without a declared encoding for Latin-1. */
	public function testKeepsTextOutsideAscii(): void {
		$this->assertSame('<p>Grüße, 東京 – ✓</p>', $this->sanitize('<p>Grüße, 東京 – ✓</p>'));
	}

	/** Only the broken character becomes a `?`, also where a tag follows it. */
	public function testKeepsTheTextAroundAByteThatIsNotUtf8(): void {
		foreach ([
			"<p>a\xFFb</p><p>Grüße 東京</p>" => '<p>a?b</p><p>Grüße 東京</p>',
			"<p>a <\xFF b> Grüße</p>" => '<p>a &lt;? b&gt; Grüße</p>',
			"<p>a\xC3<b>b</b> Grüße</p>" => '<p>a?<b>b</b> Grüße</p>',
		] as $html => $expected) {
			$this->assertSame($expected, $this->sanitize($html));
			$this->assertSame($expected, $this->import($html));
		}
	}

	/**
	 * The sanitizer gives libxml's error setting back as it found it and
	 * leaves no errors behind. Those a collecting caller had gathered before
	 * go too, as they do when the collecting is turned off.
	 */
	public function testGivesLibxmlsErrorSettingBackAndLeavesNoErrors(): void {
		$before = libxml_use_internal_errors(false);
		try {
			foreach ([false, true] as $collecting) {
				libxml_use_internal_errors($collecting);
				libxml_clear_errors();
				if ($collecting) {
					(new \DOMDocument())->loadHTML('<p>gathered before</i>');
					$this->assertNotSame([], libxml_get_errors(), 'the caller has gathered an error');
				}

				$this->sanitize('<p>broken <b>markup</p></i>');

				$this->assertSame($collecting, libxml_use_internal_errors(null));
				$this->assertSame([], libxml_get_errors());
				$this->assertFalse(libxml_get_last_error());
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($before);
		}
	}

	/** Where a tag ends and what its attributes hold, as a browser reads them. */
	#[\PHPUnit\Framework\Attributes\DataProvider('tagsAsABrowserReadsThem')]
	public function testReadsATagAsABrowserDoes(string $html, string $expected): void {
		$this->assertSame($expected, $this->sanitize($html));
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function tagsAsABrowserReadsThem(): array {
		$link = static fn (string $href, string $text): string => '<a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . $text . '</a>';
		return [
			'spaces between = and a quoted value' => ['<a href=' . str_repeat(' ', 40) . '"https://e.org/?a>b">Link</a>', $link('https://e.org/?a&gt;b', 'Link')],
			'tabs and newlines around =' => ["<a href\t\n=\n\t'https://e.org/?a>b'>Link</a>", $link('https://e.org/?a&gt;b', 'Link')],
			'spaces before a value that is dropped' => ['<p title=' . str_repeat(' ', 40) . '"a>b">x</p>', '<p>x</p>'],
			'two quoted values holding >' => ['<b x=\'a>b\' y="c>d">t</b>', '<b>t</b>'],
			'an href after a value holding >' => ['<a title="x>y" href="https://e.org">k</a>', $link('https://e.org', 'k')],
			'an href right after a quoted value' => ['<a title="x"href="https://e.org">k</a>', $link('https://e.org', 'k')],
			'a quote inside a name' => ['<p x"y>t</p>', '<p>t</p>'],
			'a quote inside an unquoted value' => ['<p a=b"c>t</p>', '<p>t</p>'],
			'the first of two hrefs' => ['<a href="https://e.org" href="javascript:alert(1)">k</a>', $link('https://e.org', 'k')],
			'an unquoted href' => ['<a href=https://e.org/x>k</a>', $link('https://e.org/x', 'k')],
			'an unquoted href before another attribute' => ['<a href=https://e.org/x title=y>k</a>', $link('https://e.org/x', 'k')],
			'an href in capitals' => ['<A HREF="https://e.org">k</A>', $link('https://e.org', 'k')],
			'a slash between the name and an attribute' => ['<a/href="https://e.org">k</a>', $link('https://e.org', 'k')],
			'a < that opens no tag' => ['<p>1 < 2 and 3 > 2 < 4</p>', '<p>1 &lt; 2 and 3 &gt; 2 &lt; 4</p>'],
			'a < before a letter outside ASCII' => ['<p>a <é b> c</p>', '<p>a &lt;é b&gt; c</p>'],
			'a < before a digit' => ['<p>1 <2 b</p>', '<p>1 &lt;2 b</p>'],
			'a < at the end' => ['<p>a</p><', '<p>a</p>&lt;'],
			'names that start like another' => ['<b-x>a</b-x><b_x>b</b_x><b.x>c</b.x><b1>d</b1><b:x>e</b:x>', 'abcde'],
			'an = right after the name' => ['<p="x>y">z</p>', '<p>y&quot;&gt;z</p>'],
			'an end tag without a name' => ['<p>a</ >b</p>', '<p>ab</p>'],
			'an empty end tag' => ['<p>a</>b</p>', '<p>ab</p>'],
			'a declaration and a processing instruction' => ['<!DOCTYPE html><?xml x?><p>a</p>', '<p>a</p>'],
			'an empty declaration' => ['<p>a<!>b</p>', '<p>ab</p>'],
			'a declaration that starts like a comment' => ['<p>a<!-xy>b</p>', '<p>ab</p>'],
			'tags inside a comment' => ['<p>a<!-- <b>c</b> -->b</p>', '<p>ab</p>'],
			'an empty comment' => ['<p>a<!---->b</p>', '<p>ab</p>'],
			'a comment that ends where it starts' => ['<p>a<!-->b<!--->c</p>', '<p>abc</p>'],
			'a comment that ends in --!>' => ['<p>a<!-- x --!>b<!-- y -->c<!----!>d</p>', '<p>abcd</p>'],
			'a comment that -!> does not end' => ['<p>a<!---!>x-->b</p>', '<p>ab</p>'],
		];
	}

	/** A script or style ends at its own end tag only, in any case and with whatever follows its name. */
	#[\PHPUnit\Framework\Attributes\DataProvider('scriptsAndTheirEnds')]
	public function testDropsAScriptUpToItsEndTag(string $html): void {
		$this->assertSame('<p>a</p><p>b</p>', $this->sanitize($html));
	}

	/** @return array<string,array{0:string}> */
	public static function scriptsAndTheirEnds(): array {
		return [
			'attributes on the end tag' => ['<p>a</p><script>x</script foo="bar"><p>b</p>'],
			'an end tag in capitals' => ['<p>a</p><SCRIPT>x</Script ><p>b</p>'],
			'a longer name first' => ['<p>a</p><script>x</scriptx><p>c</p></script><p>b</p>'],
			'a </ right before the end tag' => ['<p>a</p><script>x</</script><p>b</p>'],
			'a style' => ['<p>a</p><style>p{color:red}</style><p>b</p>'],
		];
	}

	/** Shown up to where the input breaks off; nothing after it was meant as text. */
	#[\PHPUnit\Framework\Attributes\DataProvider('inputsThatBreakOff')]
	public function testDropsWhatFollowsAnUnclosedConstruct(string $html): void {
		$this->assertSame('<p>Start</p>', $this->sanitize($html));
	}

	/** @return array<string,array{0:string}> */
	public static function inputsThatBreakOff(): array {
		return [
			'a comment' => ['<p>Start</p><!-- open <p>Rest</p>'],
			'a comment with one dash before the >' => ['<p>Start</p><!-- open ->Rest'],
			'a quoted value' => ['<p>Start</p><p title="open>Rest</p>'],
			'a tag' => ['<p>Start</p><p'],
			'a declaration' => ['<p>Start</p><!DOCTYPE'],
			'a script' => ['<p>Start</p><script>x<p>Rest</p>'],
			'the end tag of a script' => ['<p>Start</p><script>x</script'],
			'the name in that end tag' => ['<p>Start</p><script>x</scrip'],
			'attributes on that end tag' => ['<p>Start</p><script>x</script foo="bar"'],
		];
	}

	/**
	 * The scan reads on after each construct: a lone `<` behind it stays
	 * text, and an `id` of the file does not pass for the end mark.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('constructsBeforeALoneLessThan')]
	public function testReadsOnAfterEachConstruct(string $construct, string $shown = ''): void {
		$this->assertSame($shown . '<p>1 &lt; 2</p>', $this->sanitize($construct . '<p>1 < 2</p>'));
		$this->assertSame($shown . '<p>a</p>', $this->import($construct . '<svg><b id="end"></b></svg><p>a</p>'));
	}

	/** @return array<string,array{0:string,1?:string}> */
	public static function constructsBeforeALoneLessThan(): array {
		return [
			'a comment' => ['<!-- c -->'],
			'a declaration' => ['<!DOCTYPE html>'],
			'an end tag' => ['</div>'],
			'a script' => ['<script>x</script>'],
			'an svg that closes itself' => ['<svg/>'],
			'a lone <' => ['1 < 2', '1 &lt; 2'],
		];
	}

	/** Both profiles keep what libxml alone would lose, or read otherwise than a browser. */
	#[\PHPUnit\Framework\Attributes\DataProvider('inputsLibxmlWouldCut')]
	public function testKeepsWhatLibxmlWouldCut(string $html, string $expected): void {
		$this->assertSame($expected, $this->sanitize($html));
		$this->assertSame($expected, $this->import($html));
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function inputsLibxmlWouldCut(): array {
		return [
			'content after </body>' => ['<html><body><p>a</p></body><p>b</p></html>', '<p>a</p><p>b</p>'],
			'text after </html>' => ['<html><body><p>a</p></body></html>b', '<p>a</p>b'],
			'a second document' => ['<html><body><p>a</p></body></html><html><body><p>b</p></body></html>', '<p>a</p><p>b</p>'],
			'content before the first paragraph, with no <body>' => ['<html><head><title>T</title></head><header><h1>a</h1><p>b</p></header><p>c</p></html>', '<h1>a</h1><p>b</p><p>c</p>'],
			'the same with no </head> either' => ['<title>T</title><section>a</section><p>b</p>', 'a<p>b</p>'],
			'loose text after a head' => ['<html><head><title>T</title></head><main>a</main></html>', 'a'],
			'a <head> and a <body> in a paragraph' => ['<p>a<head>b<body>c</p>', '<p>abc</p>'],
			'a </body> and a </html> in a paragraph' => ['<p>a</body>b</html>c</p>', '<p>abc</p>'],
			'tags with a prefix' => ['<p>a<o:p></o:p>: <dc:title>b</dc:title></p>', '<p>a: b</p>'],
			'content after a late </head>' => ['<head><td><body>a</head><p>b</p>', 'a<p>b</p>'],
			'text after a tag that has no content' => ['<p>a<embed src="x">b<source src="x">c</p>', '<p>abc</p>'],
			'text after an svg or math that closes itself' => ['<p>a<svg/>b<math x="y" />c</p>', '<p>abc</p>'],
			'a NUL within a tag' => ["<\0p>a</p>", '<p>a</p>'],
			'a NUL first' => ["\0<p>a</p>", '<p>a</p>'],
			'a NUL between tags' => ["<p>a</p>\0<p>b</p>", '<p>a</p><p>b</p>'],
			'a NUL in text' => ["<p>a\0b</p>", '<p>ab</p>'],
		];
	}

	/**
	 * What these hold is plain text to some versions of libxml, the end mark
	 * included. That none reaches it shows in every version: 300 open tags
	 * are more than it nests.
	 */
	public function testLeavesOutTheTagsWhoseContentLibxmlMayTakeForText(): void {
		foreach (['plaintext', 'xmp', 'noembed', 'noframes', 'textarea'] as $tag) {
			$html = '<p>a</p>' . str_repeat('<' . $tag . '>', 300) . '<b>b</b></' . $tag . '>c';

			$this->assertSame('<p>a</p><b>b</b>c', $this->sanitize($html), $tag);
			$this->assertSame('<p>a</p><b>b</b>c', $this->import($html), $tag);
		}
	}

	/** Without a slash of its own right before the `>`, an svg is open, and what follows is its content. */
	public function testDropsTheContentOfAnSvgThatDoesNotCloseItself(): void {
		foreach (['<svg>', '<svg x=a/>', '<svg/ >', '<svg/x>'] as $svg) {
			$this->assertSame('<p>ad</p>', $this->sanitize('<p>a' . $svg . 'b</svg>d</p>'), $svg);
		}
		$this->assertSame('<p>a</p>', $this->sanitize('<p>a<iframe/>b</iframe></p>'), 'the slash of any other tag');
	}

	/** Space around the content is no part of the result. */
	public function testLeavesOutTheSpaceAroundTheBody(): void {
		$html = "<html><body>\n<b>a</b>\n</body></html>";

		$this->assertSame('<b>a</b>', $this->sanitize($html));
		$this->assertSame('<b>a</b>', $this->import($html));

		$this->assertSame('<p>a</p>', $this->sanitize("<p>a\n"), 'nor of a paragraph left open');
	}

	public function testDropsEveryAttributeOfATagThatHasThousands(): void {
		$tag = '<p';
		for ($i = 0; $i < 30000; $i++) {
			$tag .= ' a' . $i . '="v"';
		}

		$this->assertSame('<p>text</p>', $this->sanitize($tag . '>text</p>'));
	}

	private function sanitize(string $html): ?string {
		return (new SnapshotHtmlSanitizer())->sanitize($html);
	}

	/**
	 * Etherpad's own HTML export autolinks URLs — `ExportHtml` emits
	 * `<a href=...>` — so dropping anchors turned every link in a pad into
	 * unclickable text.
	 */
	public function testKeepsLinksAndForcesASafeTarget(): void {
		$out = (new SnapshotHtmlSanitizer())->sanitize('<p>See <a href="https://example.test/a?b=1">this</a></p>');

		$this->assertSame(
			'<p>See <a href="https://example.test/a?b=1" target="_blank" rel="noopener noreferrer">this</a></p>',
			$out
		);
	}

	/**
	 * A quote in the address is escaped, so the address cannot leave the
	 * href attribute and add one of its own.
	 */
	public function testEscapesAQuoteInTheAddress(): void {
		$this->assertSame(
			'<a href="https://example.org/a&quot;onmouseover=&quot;alert(1)" target="_blank" rel="noopener noreferrer">x</a>',
			$this->sanitize('<a href="https://example.org/a&quot;onmouseover=&quot;alert(1)">x</a>'),
		);
	}

	public function testReadsTheSchemeInCapitalsAndTheAddressWithoutSurroundingSpace(): void {
		$this->assertSame(
			'<a href="HTTPS://example.org/x" target="_blank" rel="noopener noreferrer">x</a>',
			$this->sanitize('<a href="  HTTPS://example.org/x ">x</a>')
		);
	}

	public function testKeepsMailtoLinks(): void {
		$out = (new SnapshotHtmlSanitizer())->sanitize('<a href="mailto:a@example.test">write</a>');

		$this->assertStringContainsString('href="mailto:a@example.test"', $out);
	}

	/**
	 * An allowlist, not a `javascript:` denylist. The pad server is not
	 * this app's, and the href travels from a document anyone with write
	 * access to the pad can shape.
	 *
	 * @param string $href
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('unsafeHrefs')]
	public function testDropsTheLinkButKeepsItsTextForAnUnsafeTarget(string $href): void {
		$out = (new SnapshotHtmlSanitizer())->sanitize('<p><a href="' . $href . '">click</a></p>');

		$this->assertSame('<p>click</p>', $out, 'the text stays, the link does not');
		$this->assertStringNotContainsString('href', $out);
	}

	/** @return array<string,array{0:string}> */
	public static function unsafeHrefs(): array {
		return [
			'javascript' => ['javascript:alert(1)'],
			'javascript in mixed case' => ['JaVaScRiPt:alert(1)'],
			// Browsers strip tabs and newlines before they parse a URL, so
			// this is `javascript:` to them.
			'javascript split by a tab' => ["java	script:alert(1)"],
			'javascript with a leading newline' => ["\njavascript:alert(1)"],
			'data uri' => ['data:text/html,<script>alert(1)</script>'],
			'vbscript' => ['vbscript:msgbox(1)'],
			'a space in the scheme' => ['ht tps://example.org'],
			'a tab in the scheme' => ["ht	tps://example.org"],
			'relative path' => ['/settings/admin'],
			'relative path that holds an address' => ['/go?to=https://example.org'],
			'protocol relative' => ['//evil.test/'],
			'empty' => [''],
		];
	}

	/**
	 * A space past the scheme is one a browser encodes, so the address is
	 * not rewritten: `/files/Meetingnotes.pdf` would be a different file
	 * than `/files/Meeting notes.pdf`, or none.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('hrefsThatMustSurviveIntact')]
	public function testKeepsTheAddressExactlyAsGiven(string $href): void {
		$out = (new SnapshotHtmlSanitizer())->sanitize('<a href="' . $href . '">x</a>');

		$this->assertStringContainsString('href="' . $href . '"', $out);
	}

	/** @return array<string,array{0:string}> */
	public static function hrefsThatMustSurviveIntact(): array {
		return [
			'http without TLS' => ['http://example.org/'],
			'a space in the path' => ['https://example.org/files/Meeting notes.pdf'],
			'a space in a query' => ['mailto:a@example.test?subject=Team meeting'],
			'an encoded space' => ['https://example.org/files/Meeting%20notes.pdf'],
			'a query and a fragment' => ['https://example.org/a?b=1&amp;c=2#d'],
		];
	}

	/**
	 * A list keeps its type, but neither its start nor its style, which
	 * Etherpad's import does not read. A link keeps its text, which Etherpad
	 * links again. A list item the export leaves open comes out closed.
	 */
	public function testImportKeepsWhatEtherpadsExportWrites(): void {
		$this->assertSame(
			'Line<br><strong>b</strong><em>i</em><u>u</u><s>s</s><br>'
			. '<h1>Heading</h1><h2>Sub</h2>'
			. '<ul class="bullet"><li>one<ul class="bullet"><li>nested</li></ul></li></ul>'
			. '<ul class="indent"><li>indented</li></ul>'
			. '<ol class="number"><li>first</li><li>second</li></ol><ol class="number"><li>third</li></ol>'
			. 'https://e.org/?a=1&amp;b=2<br>',
			$this->import(self::export(
				'Line<br><strong>b</strong><em>i</em><u>u</u><s>s</s><br>'
				. '<h1>Heading</h1><h2>Sub</h2>'
				. '<ul class="bullet"><li>one<ul class="bullet"><li>nested</ul></li></ul>'
				. '<ul class="indent" style="list-style-type: none;"><li>indented</ul>'
				. '<ol start="1" class="number"><li>first</li><li>second</ol><ol start="3" class="number"><li>third</ol>'
				. '<a href="https://e.org/?a=1&amp;b=2" rel="noreferrer noopener">https://e.org/?a=1&amp;b=2</a><br>'
			)),
		);
	}

	/** Every tag Etherpad's import or a common plugin's reads, and on which of them an alignment stays. */
	public function testImportKeepsTheTagsItReads(): void {
		$lines = ['p', 'div', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code'];
		foreach ([...$lines, 'ul', 'ol', 'li', 'b', 'strong', 'i', 'em', 'u', 'ins', 's', 'del', 'span', 'sub', 'sup'] as $tag) {
			$align = in_array($tag, $lines, true) ? ' style="text-align:center"' : '';
			$this->assertSame("<$tag$align>x</$tag>", $this->import(self::export("<$tag id=\"i\" style=\"text-align:center\">x</$tag>")), $tag);
		}
	}

	/** Each as the plugin's export writes it. */
	#[\PHPUnit\Framework\Attributes\DataProvider('pluginExports')]
	public function testImportKeepsTheFormatsOfCommonPlugins(string $html, string $expected): void {
		$this->assertSame($expected, $this->import(self::export($html)));
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function pluginExports(): array {
		return [
			'ep_headings2' => ['<h3>Three</h3><h4>Four</h4><code>code</code>', '<h3>Three</h3><h4>Four</h4><code>code</code>'],
			'ep_align' => ["<p style='text-align:center'>centred</p><p style='text-align:justify'>justified</p>", '<p style="text-align:center">centred</p><p style="text-align:justify">justified</p>'],
			'ep_align on a heading of ep_headings2' => ["<h1  style='text-align:right'>Title</h1><code style='text-align:left'>c</code>", '<h1 style="text-align:right">Title</h1><code style="text-align:left">c</code>'],
			'ep_font_color within ep_font_size' => ['<span class="font-size:20">big <span class="color:red">and red</span></span>', '<span class="font-size:20">big <span class="color:red">and red</span></span>'],
			'ep_font_family' => ["<span style=\"font-family:'Avant Garde', Avantgarde, sans-serif\">text</span>", '<span style="font-family:&#039;Avant Garde&#039;, Avantgarde, sans-serif">text</span>'],
			'ep_subscript_and_superscript' => ['H<sub>2</sub>O and x<sup>2</sup>', 'H<sub>2</sub>O and x<sup>2</sup>'],
		];
	}

	/**
	 * A declaration is read in any case and with spaces, and written anew;
	 * the first of a kind counts, and a family is held to 200 characters.
	 */
	public function testImportWritesEachKeptDeclarationAnew(): void {
		$this->assertSame(
			'<h2 style="text-align:center">a</h2><span style="font-family:' . str_repeat('3', 200) . '">b</span><span>c</span>',
			$this->import(self::export(
				'<h2 style=" TEXT-ALIGN : Center ; text-align:left">a</h2>'
				. '<span style="Font-Family:' . str_repeat('3', 200) . ';font-family:serif">b</span>'
				. '<span style="font-family:' . str_repeat('3', 201) . '">c</span>'
			)),
		);
	}

	/** Any other class, style or attribute goes, also beside one that stays. */
	public function testImportDropsWhatTheExportDoesNotWrite(): void {
		$this->assertSame(
			'<ul class="bullet"><li>a</li></ul><ol><li>b</li></ol><span>c</span><span class="color:red">d</span><p>e</p><span>f</span><div>g</div>'
			. '<span class="Font-Size2:XL_9-a" style="font-family:serif">h</span>',
			$this->import(self::export(
				'<ul class="bullet lead bullet xbullet indented"><li>a</li></ul>'
				. '<ol class="color:red"><li>b</li></ol>'
				. '<span class="color:&lt;b&gt; author-a-1 x&quot;y bullet 1x:y color:red;x">c</span>'
				. '<span class="color:red color:red" data-color="red" title="t">d</span>'
				. '<p class="color:red" style="color:red; font-family:serif; text-align:middle; text-align:centered">e</p>'
				. '<span style="font-family:a&quot;b; font-family:Arial:x; text-align:center">f</span>'
				. '<div style="font-family:serif; text-align:xleft" onclick="x()">g</div>'
				. '<span class="Font-Size2:XL_9-a" style="font-family:serif">h</span>'
			)),
		);
	}

	/** What a browser keeps out of the page goes with its content; other tags leave their content. */
	public function testImportDropsEmbeddedContentAndUnwrapsTheRest(): void {
		$this->assertSame(
			'<p>kept linked</p>quoted',
			$this->import(self::export(
				'<p><svg><a>x</a></svg><img src="x" onerror="x()"><template><b>t</b></template>'
				. '<noscript>n</noscript><script>s</script><style>p{}</style>'
				. '<x-y>kept</x-y> <a href="https://e.org">linked</a></p><title>t</title><blockquote>quoted</blockquote>'
			)),
		);
	}

	/** Etherpad's export writes an indent and a run of spaces with `&nbsp;`. */
	public function testImportWritesNonBreakingSpacesAsEntities(): void {
		$this->assertSame(
			'a&nbsp; b<br>&nbsp;&nbsp; c&nbsp;d',
			$this->import(self::export("a&nbsp; b<br>&#160;&#xA0; c\u{00A0}d")),
		);
	}

	/** Past 4 KiB a class or style is left out, and the text it was on stays. */
	public function testImportLeavesOutAnOversizedClassOrStyle(): void {
		$this->assertSame('<span class="color:red">a</span><span>b</span>', $this->import(
			'<span class="' . str_pad('color:red', 4096) . '">a</span><span class="' . str_pad('color:red', 4097) . '">b</span>'
		));
		$this->assertSame('<p style="text-align:center">a</p><p>b</p>', $this->import(
			'<p style="' . str_pad('text-align:center', 4096) . '">a</p><p style="' . str_pad('text-align:center', 4097) . '">b</p>'
		));
	}

	/**
	 * Before filtering, however little of it is left, and after it: escaping
	 * makes text longer, and so does the entity an import gets for a
	 * no-break space.
	 */
	public function testTurnsDownHtmlPastThePreviewSizeLimit(): void {
		$max = EtherpadClient::PREVIEW_MAX_BYTES;
		$mostlyComment = str_pad('a<!--', $max - 3) . '-->';
		foreach ([
			'view' => [$this->sanitize(...), '"', '&quot;'],
			'import' => [$this->import(...), "\u{00A0}", '&nbsp;'],
		] as $profile => [$filter, $character, $entity]) {
			$this->assertSame('a', $filter($mostlyComment), $profile);
			$this->assertNull($filter($mostlyComment . 'a'), $profile . ': a byte more');

			$filtered = str_pad(str_repeat($entity, intdiv($max, strlen($entity))), $max, 'a');
			$html = str_replace($entity, $character, $filtered);
			// Not assertSame(), whose diff of 5 MiB would take all of the memory.
			$this->assertTrue($filter($html) === $filtered, $profile . ': filtered');
			$this->assertTrue($filter($html . 'a') === null, $profile . ': filtered, a byte more');
		}
	}

	/**
	 * What counts is what the scan leaves: a start tag, and each attribute
	 * the profile reads. A tag with a name of more than 100 characters does
	 * not. Neither profile shows or seeds the part before the limit: that
	 * would pass for the whole pad.
	 */
	public function testTurnsDownHtmlWithMoreTagsAndAttributesThanTheLimit(): void {
		foreach ([
			'view' => [$this->sanitize(...), '<br class="x" id="y">', 2, '<a href="https://e.org">b</a>', '<a href="https://e.org" target="_blank" rel="noopener noreferrer">b</a>'],
			'import' => [$this->import(...), '<br href="x" id="y">', 3, '<span class="color:red" style="font-family:Arial">b</span>', '<span class="color:red" style="font-family:Arial">b</span>'],
		] as $profile => [$filter, $countsOne, $counts, $tagWithAttributes, $filtered]) {
			$breaks = str_repeat('<br>', 250_000 - 1 - $counts);
			$atTheLimit = 'a' . $countsOne . $breaks . $tagWithAttributes;
			$longName = str_repeat('a', 100);

			$this->assertTrue($filter($atTheLimit . '</b><textarea><svg/><script></script><!-- --><' . $longName . 'a>') === 'a<br>' . $breaks . $filtered, $profile);
			$this->assertTrue($filter($atTheLimit . '<' . $longName . '>') === null, $profile . ': a tag more');
			$this->assertTrue($filter('a<br>' . $breaks . '<br>' . $tagWithAttributes) === null, $profile . ': the attributes one more');
		}
	}

	/** HTML that closes each of its tags has no more end tags than start tags, so they have a count of their own. */
	public function testTurnsDownHtmlWithMoreEndTagsThanTheLimit(): void {
		foreach (['view' => $this->sanitize(...), 'import' => $this->import(...)] as $profile => $filter) {
			$atTheLimit = 'a' . str_repeat('</b>', 250_000);

			$this->assertTrue($filter($atTheLimit . '<br></textarea></x:y>') === 'a<br>', $profile);
			$this->assertTrue($filter($atTheLimit . '</b>') === null, $profile . ': an end tag more');
		}
	}

	/** libxml can read the rest of a longer name as attributes. */
	public function testKeepsTheContentOfATagWithALongName(): void {
		foreach ([100, 101, 5000] as $length) {
			$name = str_repeat('a', $length);
			$html = '<p>a<' . $name . ' class="x">b<b>c</b></' . $name . '>d</p>';

			$this->assertSame('<p>ab<b>c</b>d</p>', $this->sanitize($html), (string)$length);
			$this->assertSame('<p>ab<b>c</b>d</p>', $this->import($html), (string)$length);
		}
	}

	/** At the size limit, with several formats in each line. */
	public function testImportKeepsALargePadFullOfFormatting(): void {
		$line = '<p style="text-align:center">Eine Zeile mit <span class="color:red">Farbe</span>, <strong>fett</strong> und <em>kursiv</em> darin.</p>';
		$html = str_repeat($line, intdiv(EtherpadClient::PREVIEW_MAX_BYTES, strlen($line)));

		$this->assertTrue($this->import($html) === $html);
	}

	/** The rest of the input would be lost, and the text holds it. */
	#[\PHPUnit\Framework\Attributes\DataProvider('inputsThatBreakOff')]
	public function testImportSeedsTheTextOfHtmlThatBreaksOff(string $html): void {
		$this->assertNull($this->import($html));
	}

	/** libxml stops reading at 256 levels, so the rest would be lost here too. */
	public function testImportSeedsTheTextOfHtmlNestedDeeperThanLibxmlReads(): void {
		$nested = static fn (int $levels): string
			=> '<p>before ' . str_repeat('<b>', $levels) . 'inside' . str_repeat('</b>', $levels) . ' after</p>';

		$this->assertSame($nested(250), $this->import($nested(250)));
		$this->assertNull($this->import($nested(260)));
		$this->assertNull($this->import('<x-end id="end"></x-end>' . $nested(260)), 'a file cannot say it was read to its end');
		// Each unknown tag is an error. Some versions of libxml report only
		// so many, and the one that stops them may not be among them.
		$this->assertNull($this->import('<p>before</p>' . str_repeat('<x-y>', 300) . 'inside'));
	}

	/** Left open, a tag that goes with its content would take the rest along; the views show what came before. */
	public function testImportSeedsTheTextWhereADroppedTagIsLeftOpen(): void {
		foreach (['<svg>', '<svg><g>', '<math>', '<video>', '<iframe>', '<title>', '<template>', '<noscript>'] as $open) {
			$this->assertNull($this->import('<p>a</p>' . $open . '<p>b</p>'), $open);
		}
		$this->assertSame('<p>a</p>', $this->sanitize('<p>a</p><svg><p>b</p>'));
		$this->assertSame('<p>a</p><p>b</p>', $this->import('<p>a</p><svg><g>x</g></svg><p>b</p>'));
	}

	/** A pad would be seeded empty where the text may hold what the HTML hid. */
	#[\PHPUnit\Framework\Attributes\DataProvider('htmlThatShowsNothing')]
	public function testImportSeedsTheTextOfHtmlThatShowsNothing(string $html): void {
		$this->assertNull($this->import($html));
	}

	/** @return array<string,array{0:string}> */
	public static function htmlThatShowsNothing(): array {
		return [
			'none' => [''],
			'blank lines' => [self::export('<br><br>')],
			'spaces Etherpad writes for an empty line' => [self::export("<p>&nbsp;\u{200B}\u{FEFF} </p>")],
			'content that is dropped' => [self::export('<template>text</template><img src="x">')],
		];
	}

	private function import(string $html): ?string {
		return (new SnapshotHtmlSanitizer())->forImport($html);
	}

	/** $body as Etherpad's export frames it. */
	private static function export(string $body): string {
		return '<!DOCTYPE HTML><html><body>' . $body . '</body></html>';
	}
}
