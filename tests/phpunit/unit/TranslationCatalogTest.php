<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * l10n/ is generated from translationfiles/ by scripts/l10n.sh (see
 * docs/i18n.md). A locale may be partly translated, and may still carry a
 * string the gettext template dropped: its .po keeps it until the next
 * export from translatewiki.net. What a catalog holds comes from its .po,
 * and its `.js` and `.json` must agree.
 */
class TranslationCatalogTest extends TestCase {
	private const ROOT = __DIR__ . '/../../..';
	private const POT = self::ROOT . '/translationfiles/templates/etherpad_nextcloud.pot';
	/** Locales seeded before translatewiki.net; losing one is a regression, not a sync. */
	private const SEEDED = ['de', 'de_DE', 'es', 'fr', 'it'];

	public function testTheTemplateHoldsStrings(): void {
		$this->assertNotSame([], $this->msgids(self::POT), 'no msgid was read from the template');
	}

	public function testEveryCatalogHasAPoFile(): void {
		foreach ($this->locales() as $locale) {
			$this->assertFileExists(
				self::ROOT . "/translationfiles/$locale/etherpad_nextcloud.po",
				"l10n/$locale.json has no translationfiles/$locale/etherpad_nextcloud.po to be built from",
			);
		}
	}

	public function testTheSeededLocalesAreStillShipped(): void {
		$this->assertSame([], array_values(array_diff(self::SEEDED, $this->locales())), 'a seeded locale has no l10n/*.json');
	}

	public function testEveryCatalogStringComesFromItsPoFile(): void {
		foreach ($this->locales() as $locale) {
			$po = array_flip($this->msgids(self::ROOT . "/translationfiles/$locale/etherpad_nextcloud.po"));
			$strays = array_keys(array_diff_key($this->readJson($locale), $po));
			$this->assertSame([], $strays, "l10n/$locale.json holds strings its .po does not");
		}
	}

	public function testEachLocalesTwoFormatsAgree(): void {
		foreach ($this->locales() as $locale) {
			$this->assertSame(
				$this->readJson($locale),
				$this->readJs($locale),
				"l10n/$locale.js and l10n/$locale.json disagree",
			);
		}
	}

	/**
	 * Cases msgfmt reads in which reading by lines would make up a key, lose
	 * a plural or cut a msgid short.
	 *
	 * @param list<string> $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('poSources')]
	public function testAPoFileIsReadAsGettextReadsIt(string $source, array $expected): void {
		$this->assertSame($expected, self::readMsgids($source, 'test.po'));
	}

	/** @return array<string, array{string, list<string>}> */
	public static function poSources(): array {
		$header = "msgid \"\"\nmsgstr \"\"\n\"Language: de\\n\"\n\n";
		return [
			'the header alone' => [$header, []],
			'a plural, then an entry without a blank line' => [
				$header . "msgid \"%n file\"\nmsgid_plural \"%n files\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\nmsgid \"Next\"\nmsgstr \"\"\n",
				['_%n file_::_%n files_', 'Next'],
			],
			'a tab after the keyword' => [$header . "msgid \"%n file\"\nmsgid_plural\t\"%n files\"\nmsgstr[0] \"\"\n", ['_%n file_::_%n files_']],
			'no space after the keyword' => [$header . "msgid \"%n file\"\nmsgid_plural\"%n files\"\nmsgstr[0] \"\"\n", ['_%n file_::_%n files_']],
			'the keyword alone on its line' => [$header . "msgid \"%n file\"\nmsgid_plural\n\"%n files\"\nmsgstr[0] \"\"\n", ['_%n file_::_%n files_']],
			'space around a line' => [$header . "  msgid \"Indented\" \n  \" more\"\nmsgstr \"\"\n", ['Indented more']],
			'a blank line inside a msgid' => [$header . "msgid \"Wrapped \"\n\n\"text\"\nmsgstr \"\"\n", ['Wrapped text']],
			'escapes' => [$header . 'msgid "\"Quoted\"\\\\\n\t\056\x2e"' . "\nmsgstr \"\"\n", ["\"Quoted\"\\\n\t.."]],
			'comments and an obsolete entry' => [
				$header . "# translator\n#. extracted\n#: lib/A.php:3\n#| msgid \"Earlier\"\nmsgid \"Now\"\nmsgstr \"\"\n\n#~ msgid \"Gone\"\n#~ msgstr \"\"\n",
				['Now'],
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unreadablePoSources')]
	public function testWhatGettextWouldReadOtherwiseIsRefused(string $source, string $why): void {
		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage($why);
		self::readMsgids($source, 'test.po');
	}

	/** @return array<string, array{string, string}> */
	public static function unreadablePoSources(): array {
		return [
			// msgfmt reads a singular with a plural form; the catalog key cannot say so.
			'an empty plural' => ["msgid \"%n file\"\nmsgid_plural \"\"\nmsgstr[0] \"\"\n", 'empty msgid_plural'],
			'a string left open' => ["msgid \"Open\nmsgstr \"\"\n", 'neither a gettext keyword nor a string'],
			'a context' => ["msgctxt \"menu\"\nmsgid \"Open\"\nmsgstr \"\"\n", 'msgctxt'],
		];
	}

	/** @return list<string> */
	private function locales(): array {
		$locales = [];
		foreach ((array)glob(self::ROOT . '/l10n/*.json') as $path) {
			$locales[] = basename((string)$path, '.json');
		}
		$this->assertNotSame([], $locales, 'no l10n/*.json catalog was found');
		return $locales;
	}

	/**
	 * Every non-empty msgid of a gettext file; a plural as the key
	 * Nextcloud's catalogs give it, `_singular_::_plural_`.
	 *
	 * @return list<string>
	 */
	private function msgids(string $path): array {
		$this->assertFileExists($path);
		return self::readMsgids((string)file_get_contents($path), $path);
	}

	/**
	 * Read as gettext reads it, in keywords and quoted strings: space and
	 * line breaks between them count for nothing. What is neither, outside a
	 * comment, is refused rather than skipped, so no entry goes unread; so is
	 * a context, which a catalog key has no room for.
	 *
	 * @return list<string>
	 */
	private static function readMsgids(string $source, string $where): array {
		// A comment, an obsolete entry's too, runs to the end of its line.
		$source = (string)preg_replace('/^[ \t]*#.*$/m', '', $source);
		preg_match_all(
			'/\s*(?:(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?)|"((?:[^"\\\\\n]|\\\\.)*)"|(\S+))/',
			$source,
			$tokens,
			PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
		);
		/** @var list<array{msgid: string, msgid_plural: ?string}> $entries */
		$entries = [];
		$field = null;
		foreach ($tokens as [, $keyword, $string, $other]) {
			if ($other !== null) {
				throw new \UnexpectedValueException("$where: \"$other\" is neither a gettext keyword nor a string");
			}
			if ($keyword === 'msgctxt') {
				throw new \UnexpectedValueException("$where: a msgctxt has no place in a catalog key");
			}
			if ($keyword !== null) {
				if ($keyword === 'msgid') {
					$entries[] = ['msgid' => '', 'msgid_plural' => null];
				}
				$field = ($keyword === 'msgid' || $keyword === 'msgid_plural') && $entries !== [] ? $keyword : null;
				if ($field !== null) {
					$entries[array_key_last($entries)][$field] ??= '';
				}
			} elseif ($field !== null) {
				// gettext's escapes are C's, octal and hex included.
				$entries[array_key_last($entries)][$field] .= stripcslashes((string)$string);
			}
		}
		$ids = [];
		foreach ($entries as ['msgid' => $msgid, 'msgid_plural' => $plural]) {
			if ($msgid === '') {
				continue;
			}
			if ($plural === '') {
				throw new \UnexpectedValueException("$where: \"$msgid\" has an empty msgid_plural");
			}
			$ids[] = $plural === null ? $msgid : '_' . $msgid . '_::_' . $plural . '_';
		}
		return $ids;
	}

	/** @return array<string,string|list<string>> */
	private function readJson(string $locale): array {
		$path = self::ROOT . "/l10n/$locale.json";
		$this->assertFileExists($path);
		$decoded = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		$this->assertIsArray($decoded);
		$this->assertArrayHasKey('translations', $decoded);
		/** @var array<string,string|list<string>> $translations */
		$translations = $decoded['translations'];
		ksort($translations);
		return $translations;
	}

	/**
	 * The `.js` catalog is an `OC.L10N.register(...)` call, so the object
	 * literal is lifted out and read as JSON rather than executed.
	 *
	 * @return array<string,string|list<string>>
	 */
	private function readJs(string $locale): array {
		$path = self::ROOT . "/l10n/$locale.js";
		$this->assertFileExists($path);
		$source = (string)file_get_contents($path);
		$open = strpos($source, '{');
		$close = strrpos($source, '}');
		$this->assertIsInt($open, "l10n/$locale.js has no object literal");
		$this->assertIsInt($close);
		$decoded = json_decode(substr($source, $open, $close - $open + 1), true, 512, JSON_THROW_ON_ERROR);
		$this->assertIsArray($decoded);
		/** @var array<string,string|list<string>> $decoded */
		ksort($decoded);
		return $decoded;
	}
}
