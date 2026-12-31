<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Service\PadPlaceholderResolver;
use OCP\IConfig;
use OCP\IUser;
use OCA\EtherpadNextcloud\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;

class PadPlaceholderResolverTest extends TestCase {
	private const FIXED_NOW = 1778976000; // 2026-05-17 (Sunday) 00:00 UTC

	public function testReplacesDateWithDefaultFormat(): void {
		$result = $this->resolver()->applyForContent('Heute ist {{date}}.', $this->user('Jacob Bühler'));
		$this->assertSame('Heute ist 2026-05-17.', $result);
	}

	public function testReplacesDateWithCustomFormat(): void {
		$result = $this->resolver()->applyForContent('Stempel: {{date|d.m.Y}}', $this->user('Jacob Bühler'));
		$this->assertSame('Stempel: 17.05.2026', $result);
	}

	public function testReplacesDateRelativeNextMonday(): void {
		$result = $this->resolver()->applyForContent('Sitzung {{date:next monday|d.m.Y}}', $this->user('Jacob Bühler'));
		// 2026-05-17 is Sunday → next monday is 2026-05-18
		$this->assertSame('Sitzung 18.05.2026', $result);
	}

	public function testReplacesDateOffset(): void {
		$result = $this->resolver()->applyForContent('In sieben Tagen: {{date:+7 days}}', $this->user('Jacob Bühler'));
		$this->assertSame('In sieben Tagen: 2026-05-24', $result);
	}

	public function testReplacesUserDisplayName(): void {
		$result = $this->resolver()->applyForContent('Autor: {{user}}', $this->user('Jacob Bühler'));
		$this->assertSame('Autor: Jacob Bühler', $result);
	}

	public function testReplacesUserUid(): void {
		$result = $this->resolver()->applyForContent('UID: {{user.uid}}', $this->user('Jacob Bühler', 'jaggob'));
		$this->assertSame('UID: jaggob', $result);
	}

	public function testLeavesUnknownDirectivesAsLiteral(): void {
		$result = $this->resolver()->applyForContent('Weather: {{forecast}}', $this->user('x'));
		$this->assertSame('Weather: {{forecast}}', $result);
	}

	public function testLeavesUnknownUserPropertyAsLiteral(): void {
		$result = $this->resolver()->applyForContent('Whoami: {{user.phone}}', $this->user('x'));
		$this->assertSame('Whoami: {{user.phone}}', $result);
	}

	public function testLeavesUnparseableDateExpressionAsLiteral(): void {
		$result = $this->resolver()->applyForContent('Datum: {{date:complete-nonsense-xyz}}', $this->user('x'));
		$this->assertSame('Datum: {{date:complete-nonsense-xyz}}', $result);
	}

	public function testReplacesMultiplePlaceholdersInOneLine(): void {
		$result = $this->resolver()->applyForContent(
			'# Protokoll {{date:next monday|d.m.Y}} ({{user}})',
			$this->user('Jacob Bühler'),
		);
		$this->assertSame('# Protokoll 18.05.2026 (Jacob Bühler)', $result);
	}

	public function testTolerantToWhitespaceInsideBraces(): void {
		$result = $this->resolver()->applyForContent('{{ date | Y }}', $this->user('x'));
		$this->assertSame('2026', $result);
		$this->assertSame('2026', $this->resolver()->applyForContent("{{date|Y\f}}", null));
	}

	public function testLeavesAPlaceholderWithAnotherBraceInsideAsLiteral(): void {
		$result = $this->resolver()->applyForContent('{{date|{Y}}}, {{date: {{date}}', $this->user('x'));
		$this->assertSame('{{date|{Y}}}, {{date: 2026-05-17', $result);
	}

	/** With a limit this low, a pattern that backtracks already fails on a short text. */
	#[\PHPUnit\Framework\Attributes\DataProvider('textsThatInviteBacktracking')]
	public function testFindsAPlaceholderBehindATextThatInvitesBacktracking(string $text): void {
		$resolver = $this->resolver();
		[$content, $path] = $this->withBacktrackLimit(1000, static fn (): array => [
			$resolver->applyForContent($text . '{{date|Y}}', null),
			$resolver->applyForPath($text . '{{date|Y}}', null),
		]);
		$this->assertSame($text . '2026', $content);
		$this->assertSame($text . '2026', $path);
	}

	/** @return array<string,array{string}> */
	public static function textsThatInviteBacktracking(): array {
		return [
			'many spaces before an argument' => ['{{date:' . str_repeat(' ', 1000) . 'x|}}'],
			'many spaces before a format' => ['{{date|' . str_repeat(' ', 1000) . 'x} '],
			'many `{{` that never close' => [str_repeat('{{a|', 1000)],
		];
	}

	public function testATextThePatternFailsOnStaysAsItIs(): void {
		$resolver = $this->resolver();
		$result = $this->withBacktrackLimit(0, static fn (): string => $resolver->applyForContent('Notes {{date}}', null));
		$this->assertSame('Notes {{date}}', $result);
	}

	public function testRelativeDatesAreDeterministicUnderWesternTimezone(): void {
		// At midnight UTC, Los Angeles is still on the day before: relative
		// dates must take UTC whatever the server's timezone.
		$previous = date_default_timezone_get();
		date_default_timezone_set('America/Los_Angeles');
		try {
			$result = $this->resolver()->applyForContent(
				'{{date}} | {{date:next monday|d.m.Y}} | {{date:+7 days}}',
				$this->user('x'),
			);
			$this->assertSame('2026-05-17 | 18.05.2026 | 2026-05-24', $result);
		} finally {
			date_default_timezone_set($previous);
		}
	}

	public function testApplyForPathStripsSeparatorsFromDisplayName(): void {
		// Defense-in-depth: a display name containing "/" or ".." must not
		// expand into a path-traversal payload when interpolated into a
		// user-supplied target file path.
		$result = $this->resolver()->applyForPath('{{user}}', $this->user('../etc/passwd'));
		$this->assertSame('etc passwd', $result);
	}

	/** One segment of a name; a name that leaves nothing gives way to the UID, which keeps its leading dots. */
	#[\PHPUnit\Framework\Attributes\DataProvider('displayNamesInAPath')]
	public function testApplyForPathKeepsADisplayNameToOneSegment(string $name, string $expected, string $uid = 'user1'): void {
		$this->assertSame($expected, $this->resolver()->applyForPath('{{user}}', $this->user($name, $uid)));
	}

	/** @return array<string,array{0:string,1:string,2?:string}> */
	public static function displayNamesInAPath(): array {
		return [
			'dots behind a separator' => ['/..', 'user1'],
			'dots between spaces' => [' .. ', 'user1'],
			'dots behind a vertical tab' => ["\v..", 'user1'],
			'dots and spaces in turn' => ['. . Anna', 'Anna'],
			'dots before a name' => ['..Anna', 'Anna'],
			'a dot after a name' => ['Anna.', 'Anna.'],
			'a separator at the end' => ['Anna/', 'Anna'],
			'a tab between words' => ["Anna\tMüller", 'Anna Müller'],
			'a control character' => ["An\x01na", 'An na'],
			'the delete character' => ["An\x7Fna", 'An na'],
			'a backslash' => ['Anna\\Müller', 'Anna Müller'],
			'two separators in a row' => ['Anna//Müller', 'Anna Müller'],
			'dots alone, a UID with a dot' => ['/..', '.bob', '.bob'],
		];
	}

	/** The fallback is what keeps a folder or a name in the path. */
	public function testApplyForPathKeepsTheSegmentOfAnEmptiedName(): void {
		$this->assertSame('user1/notes', $this->resolver()->applyForPath('{{user}}/notes', $this->user('/..')));
		$this->assertSame('user1.pad', $this->resolver()->applyForPath('{{user}}.pad', $this->user('/..')));
	}

	/** What the admin forbids in a name, for Windows clients for example, becomes a space as a separator does, before the trims. */
	#[\PHPUnit\Framework\Attributes\DataProvider('namesWithForbiddenCharacters')]
	public function testApplyForPathReplacesWhatTheAdminForbids(string $name, string $expected, string $key = 'forbidden_filename_characters'): void {
		$resolver = $this->resolver([$key => [':', '?', '*', 7, '€']]);
		$this->assertSame($expected, $resolver->applyForPath('{{user}}', $this->user($name)));
	}

	/** @return array<string,array{0:string,1:string,2?:string}> */
	public static function namesWithForbiddenCharacters(): array {
		return [
			'a colon' => ['Anna:Müller', 'Anna Müller'],
			'a run of them' => ['Anna::Müller', 'Anna Müller'],
			'one at the end' => ['Anna?', 'Anna'],
			'one before a dot' => ['?.', 'user1'],
			'one before two dots' => ['?..', 'user1'],
			'one before a hidden name' => ['?.hidden', 'hidden'],
			'under the older key' => ['Anna*Müller', 'Anna Müller', 'forbidden_chars'],
			'a number listed, which is no character' => ['Anna7', 'Anna7'],
			'a character of several bytes, beside another one' => ['Anna–Müller€5', 'Anna–Müller 5'],
		];
	}

	/** A UID that leaves nothing refuses the path rather than drop a folder from it. */
	#[\PHPUnit\Framework\Attributes\DataProvider('uidsThatLeaveNothing')]
	public function testApplyForPathRefusesAUidThatLeavesNothing(string $template, string $uid, array $system = []): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->resolver($system)->applyForPath($template, $this->user('/..', $uid));
	}

	/** @return array<string,array{0:string,1:string,2?:array<string,mixed>}> */
	public static function uidsThatLeaveNothing(): array {
		return [
			'two dots' => ['{{user.uid}}/notes', '..'],
			'one dot' => ['{{user.uid}}/notes', '.'],
			'forbidden whole, as the fallback' => ['{{user}}/notes', 'x', ['forbidden_filename_characters' => ['x']]],
		];
	}

	/** A list written with keys of its own still names its characters. */
	public function testApplyForPathReadsAForbiddenListWithKeys(): void {
		$resolver = $this->resolver(['forbidden_filename_characters' => ['colon' => ':', 3 => '?']]);
		$this->assertSame('Anna Müller', $resolver->applyForPath('{{user}}', $this->user('Anna:Müller?')));
	}

	/** A UID keeps its leading dots, as another user may have the same UID without them. */
	#[\PHPUnit\Framework\Attributes\DataProvider('uidsInAPath')]
	public function testApplyForPathKeepsAUidApartFromAnother(string $uid, string $expected): void {
		$this->assertSame($expected, $this->resolver()->applyForPath('{{user.uid}}', $this->user('Anna', $uid)));
	}

	/** @return array<string,array{string,string}> */
	public static function uidsInAPath(): array {
		return [
			'a leading dot' => ['.anna', '.anna'],
			'dots alone, which Nextcloud takes as a login' => ['...', '...'],
			'a separator' => ['an/na', 'an na'],
		];
	}

	public function testLeavesDotedDateDirectiveAsLiteral(): void {
		// `date.something` is not a real property — the date directive only
		// supports `:arg` and `|format`. Silently rendering today's date
		// would mask the typo, so we keep the original literal.
		$result = $this->resolver()->applyForContent('Stempel: {{date.foo}}', $this->user('x'));
		$this->assertSame('Stempel: {{date.foo}}', $result);
	}

	public function testApplyForContentPreservesSlashesInDisplayName(): void {
		// In body / snapshot context the display name must reach the user
		// verbatim — stripping `/` from "AC/DC" would silently mangle visible
		// document content. Only `applyForPath` sanitizes.
		$result = $this->resolver()->applyForContent('Band: {{user}}', $this->user('AC/DC'));
		$this->assertSame('Band: AC/DC', $result);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('placeholdersInHtml')]
	public function testApplyForHtmlResolvesAPlaceholderAsItsText(string $html, string $expected): void {
		$this->assertSame($expected, $this->resolver()->applyForHtml($html, $this->user('Anna <AC/DC "A&amp;O\'s">')));
	}

	/** @return array<string,array{string,string}> */
	public static function placeholdersInHtml(): array {
		return [
			'a quote in the format' => ['{{date|M &#x27;y}}', 'May &#039;26'],
			'an entity written as text in the format' => ['{{date|Y &amp;#47; m}}', '2026 &amp;#47; 05'],
			'a non-breaking space written as a number' => ['{{date:+7&#160; days}}', '2026-05-24'],
			'a non-breaking space as a character' => ["{{date:+7\u{A0} days}}", '2026-05-24'],
			'two spaces in a row' => ['{{date:+7&nbsp; days|d.&nbsp; m}}', '24.  05'],
			'a display name like a tag, an entity in it' => ['{{user}}', 'Anna &lt;AC/DC &quot;A&amp;amp;O&#039;s&quot;&gt;'],
			'in braces of its own' => ['{{{date}}}', '{2026-05-17}'],
			'behind a `{{` that never closes' => ['{{R&nbsp; D {{date}}', '{{R&nbsp; D 2026-05-17'],
			'two placeholders and the HTML around them' => ['<p>R&amp;D&nbsp; <b>{{date}}</b> {{date|Y}}</p>', '<p>R&amp;D&nbsp; <b>2026-05-17</b> 2026</p>'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('placeholdersThatStayInHtml')]
	public function testApplyForHtmlLeavesAPlaceholderItCannotResolveAsItIs(string $html): void {
		$this->assertSame($html, $this->resolver()->applyForHtml($html, null));
	}

	/** @return array<string,array{string}> */
	public static function placeholdersThatStayInHtml(): array {
		return [
			'an unknown directive' => ['{{forecast|d&#x2F;m}}'],
			'an expression that is no date' => ['{{date:R&amp;D}}'],
			'no user' => ['{{user}}'],
			'another `{` inside' => ['{{date|{Y}}'],
			'only a space as the argument' => ['{{date: }}'],
			'only a space as the format' => ['{{date| }}'],
			'a tag inside' => ['{{date|d.<em>m</em>.Y}}'],
			'many spaces, and nothing after the `|`' => ['{{date:' . str_repeat('&nbsp;', 1000) . ' x|}}'],
		];
	}

	public function testNoUserSilentlySkipsUserDirectives(): void {
		// Public-share / anonymous context: user is null. Leave the directive
		// alone rather than render the empty string.
		$result = $this->resolver()->applyForContent('Autor: {{user}}, Datum: {{date}}', null);
		$this->assertSame('Autor: {{user}}, Datum: 2026-05-17', $result);
	}

	/**
	 * @template T
	 * @param callable(): T $run
	 * @return T
	 */
	private function withBacktrackLimit(int $limit, callable $run): mixed {
		$previous = ini_set('pcre.backtrack_limit', (string)$limit);
		try {
			return $run();
		} finally {
			ini_set('pcre.backtrack_limit', (string)$previous);
		}
	}

	/** @param array<string,mixed> $system Nextcloud's system config */
	private function resolver(array $system = []): PadPlaceholderResolver {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = ''): mixed => $system[$key] ?? $default,
		);
		return new PadPlaceholderResolver(new FixedClock(self::FIXED_NOW), $config);
	}

	private function user(string $displayName, string $uid = 'user1'): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn($displayName);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}
}
