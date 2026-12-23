<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Exception\ExternalPadException;
use OCA\EtherpadNextcloud\Exception\ExternalPadHttpErrorException;
use OCA\EtherpadNextcloud\Exception\BindingException;
use OCA\EtherpadNextcloud\Exception\BindingMismatchException;
use OCA\EtherpadNextcloud\Exception\MissingBindingException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadTooLargeException;
use OCA\EtherpadNextcloud\Service\BindingService;
use OCA\EtherpadNextcloud\Service\EtherpadClient;
use OCA\EtherpadNextcloud\Service\ExternalPadExportFetcher;
use OCA\EtherpadNextcloud\Service\LivePadHtmlFetcher;
use OCA\EtherpadNextcloud\Service\PadFileService;
use OCA\EtherpadNextcloud\Service\ParsedPadFile;
use OCA\EtherpadNextcloud\Service\SnapshotHtmlSanitizer;
use OCA\EtherpadNextcloud\Tests\Support\FederatedNodes;
use OCP\Files\File;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LivePadHtmlFetcherTest extends TestCase {
	use FederatedNodes;

	/** What the log says of HTML the sanitizer turns down. */
	private const TURNED_DOWN = 'The pad has too many tags and attributes, or exceeds ' . EtherpadClient::PREVIEW_MAX_BYTES . ' bytes as it is or once sanitized.';

	public function testOwnPadIsFetchedOverTheApiAndSanitized(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->expects($this->once())
			->method('getHTMLForPreview')
			->with('g.group$pad')
			->willReturn('<h1 onclick="x()">Title</h1><p>Body</p><script>steal()</script>');

		$result = $this->buildFetcher($client)->fetchForPadFile($this->pad(), $this->createMock(File::class), 138);

		$this->assertSame('<h1>Title</h1><p>Body</p>', $result->html());
		$this->assertFalse($result->isEmpty);
	}

	/** A row that does not match reaches the caller as it was thrown, and nothing is fetched. */
	public function testABindingErrorReachesTheCallerAsItIs(): void {
		$refused = new MissingBindingException('No binding exists for this file.');
		$bindings = $this->createMock(BindingService::class);
		$bindings->method('assertTextMatchesRow')->willThrowException($refused);
		$client = $this->createMock(EtherpadClient::class);
		$client->expects($this->never())->method('getHTMLForPreview');

		$this->expectExceptionObject($refused);
		$this->buildFetcher($client, bindingService: $bindings)->fetchForPadFile($this->pad(padId: 'pad-a'), $this->createMock(File::class), 138);
	}

	/**
	 * The check that stops a `.pad` file from pointing this app's API key
	 * at somebody else's pad. It runs on every content request, not only
	 * when the file was opened — the file is writable by whoever may write
	 * it, and the fetch is what does the reading.
	 */
	public function testAPadIdThatDoesNotMatchTheBindingIsNotFetched(): void {
		$bindings = $this->createMock(BindingService::class);
		$bindings->expects($this->once())
			->method('assertTextMatchesRow')
			->with(138, 'g.group$somebody-elses', BindingService::ACCESS_PROTECTED, false)
			->willThrowException(new BindingException('pad_id does not match the stored binding.'));

		$client = $this->createMock(EtherpadClient::class);
		$client->expects($this->never())->method('getHTMLForPreview');

		$this->expectException(BindingException::class);
		$this->buildFetcher($client, bindingService: $bindings)
			->fetchForPadFile($this->pad(padId: 'g.group$somebody-elses'), $this->createMock(File::class), 138);
	}

	/** Text anyone may write names that server: refused, it is not asked. */
	public function testAFileWhoseRowRefusesItsTextFetchesNothing(): void {
		$refused = new BindingMismatchException('A file with a row names a pad on another server.');
		$bindings = $this->createMock(BindingService::class);
		$bindings->method('assertTextMatchesRow')->willThrowException($refused);
		$external = $this->createMock(ExternalPadExportFetcher::class);
		$external->expects($this->never())->method('fetchExternalPublicPadHtml');

		$this->expectExceptionObject($refused);

		$this->buildFetcher(externalPadExportFetcher: $external, bindingService: $bindings)
			->fetchForPadFile($this->externalPad(), $this->createMock(File::class), 138);
	}

	public function testForeignPadIsFetchedOverItsPublicExport(): void {
		$bindings = $this->createMock(BindingService::class);
		$bindings->expects($this->once())->method('assertTextMatchesRow')->with(138, $this->anything(), $this->anything(), true);

		$external = $this->createMock(ExternalPadExportFetcher::class);
		$external->expects($this->once())
			->method('fetchExternalPublicPadHtml')
			->with('https://remote.example/p/Test')
			->willReturn('<p>Remote</p><iframe src="x"></iframe>');

		$result = $this->buildFetcher(externalPadExportFetcher: $external, bindingService: $bindings)
			->fetchForPadFile($this->externalPad(), $this->createMock(File::class), 138);

		$this->assertSame('<p>Remote</p>', $result->html());
	}

	/** The rule for an external pad's metadata is ParsedPadFile::externalPadUrl()'s; the fetcher holds it. */
	public function testForeignPadWithoutAUrlIsRejected(): void {
		$external = $this->createMock(ExternalPadExportFetcher::class);
		$external->expects($this->never())->method('fetchExternalPublicPadHtml');

		// The link's problem, not Etherpad failing: its reason reaches the user.
		$this->expectException(ExternalPadException::class);
		$this->buildFetcher(externalPadExportFetcher: $external)
			->fetchForPadFile($this->externalPad(padUrl: ''), $this->createMock(File::class), 138);
	}

	/**
	 * Etherpad answers an untouched pad with markup, not with nothing, so
	 * "empty" has to be decided on the text and not on the string length.
	 * A viewer that got this wrong would show a blank frame and no reason.
	 *
	 * @param string $html
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('emptyLookingExports')]
	public function testAPadWithNothingInItIsReportedAsEmpty(string $html): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('getHTMLForPreview')->willReturn($html);

		$this->assertTrue($this->buildFetcher($client)->fetchForPadFile($this->pad(), $this->createMock(File::class), 138)->isEmpty);
	}

	/** @return array<string,array{0:string}> */
	public static function emptyLookingExports(): array {
		return [
			'an untouched pad' => ['<br>'],
			'blank lines, padded with nbsp' => ['<p>&nbsp;</p><p> </p><br>'],
			// Markup the sanitizer strips down to nothing is empty as well.
			'markup that sanitizes away' => ['<script>alert(1)</script>'],
		];
	}

	private function pad(string $padId = 'g.group$pad'): ParsedPadFile {
		return new ParsedPadFile(
			frontmatter: ['pad_id' => $padId, 'access_mode' => BindingService::ACCESS_PROTECTED],
			body: '',
			padId: $padId,
			accessMode: BindingService::ACCESS_PROTECTED,
			padUrl: '',
			isExternal: false,
			snapshotRev: -1,
		);
	}

	private function externalPad(
		string $accessMode = BindingService::ACCESS_PUBLIC,
		string $padUrl = 'https://remote.example/p/Test',
	): ParsedPadFile {
		return new ParsedPadFile(
			frontmatter: ['pad_id' => 'ext.abc', 'access_mode' => $accessMode],
			body: '',
			padId: 'ext.abc',
			accessMode: $accessMode,
			padUrl: $padUrl,
			isExternal: true,
			snapshotRev: -1,
		);
	}

	/**
	 * A pad of the Nextcloud the file is shared from: a public one from its
	 * server's export, what the file saved where that fails or for a
	 * protected one - and this instance's API and rows are never asked.
	 */
	public function testAPadOfTheSharingNextcloudIsReadLiveOrAsTheFileSavedIt(): void {
		$untouched = function (): array {
			$etherpad = $this->createMock(EtherpadClient::class);
			$etherpad->expects($this->never())->method($this->anything());
			$binding = $this->createMock(BindingService::class);
			$binding->expects($this->never())->method($this->anything());
			$padFiles = $this->createMock(PadFileService::class);
			$padFiles->method('getSnapshotPartsFromBody')->with('the body')->willReturn(['text' => 'Saved', 'html' => '<p>Saved</p><script>x</script>']);
			return [$etherpad, $binding, $padFiles];
		};
		$sharedPad = static fn (string $accessMode, string $padUrl = 'https://pads.other.example/p/abc'): ParsedPadFile => new ParsedPadFile(
			frontmatter: [],
			body: 'the body',
			padId: 'abc',
			accessMode: $accessMode,
			padUrl: $padUrl,
			isExternal: false,
			snapshotRev: 3,
		);

		[$etherpad, $binding, $padFiles] = $untouched();
		$export = $this->createMock(ExternalPadExportFetcher::class);
		$export->expects($this->once())->method('fetchExternalPublicPadHtml')->with('https://pads.other.example/p/abc')->willReturn('<p>Now</p>');
		$live = $this->buildFetcher($etherpad, $export, $binding, $padFiles)->fetchForPadFile($sharedPad(BindingService::ACCESS_PUBLIC), $this->federatedFile(), 138);
		$this->assertSame('<p>Now</p>', $live->html());
		$this->assertFalse($live->fromFile);

		// Whether the next read may answer, as the exception says: a
		// certificate this server does not trust stays, a server error may
		// pass.
		foreach ([
			'not allowed' => [new ExternalPadException('not read', ExternalPadException::NOT_ALLOWED), false],
			'an untrusted certificate' => [new ExternalPadException('not read', ExternalPadException::UNTRUSTED_CERTIFICATE), false],
			'no answer' => [new ExternalPadException('not read', ExternalPadException::UNREACHABLE), true],
			'a server error' => [new ExternalPadHttpErrorException('not read', 503), true],
		] as $case => [$e, $retryable]) {
			[$etherpad, $binding, $padFiles] = $untouched();
			$export = $this->createMock(ExternalPadExportFetcher::class);
			$export->method('fetchExternalPublicPadHtml')->willThrowException($e);
			$logger = $this->createMock(LoggerInterface::class);
			$logger->expects($this->once())->method('info')->with(
				'Showed a pad of the sharing Nextcloud as saved in its file: its server was not read.',
				$this->callback(static fn (array $context): bool => $context['app'] === 'etherpad_nextcloud' && $context['fileId'] === 138
					&& $context['error'] === $e::class && $context['error_message'] === 'not read'),
			);
			$saved = $this->buildFetcher($etherpad, $export, $binding, $padFiles, $logger)->fetchForPadFile($sharedPad(BindingService::ACCESS_PUBLIC), $this->federatedFile(), 138);
			$this->assertSame('<p>Saved</p>', $saved->html(), $case);
			$this->assertTrue($saved->fromFile, $case);
			$this->assertSame($retryable, $saved->retryable, $case);
		}

		// An export past the size limit is refused as anywhere, not covered
		// with what the file saved.
		[$etherpad, $binding, $padFiles] = $untouched();
		$tooLarge = new EtherpadTooLargeException('too large');
		$export = $this->createMock(ExternalPadExportFetcher::class);
		$export->method('fetchExternalPublicPadHtml')->willThrowException($tooLarge);
		try {
			$this->buildFetcher($etherpad, $export, $binding, $padFiles)->fetchForPadFile($sharedPad(BindingService::ACCESS_PUBLIC), $this->federatedFile(), 138);
			$this->fail('An export past the size limit was shown as the file saved it.');
		} catch (EtherpadTooLargeException $e) {
			$this->assertSame($tooLarge, $e);
		}

		foreach ([
			// Not even tried: only that Nextcloud's session reads it.
			'a protected pad' => [$sharedPad(BindingService::ACCESS_PROTECTED), $this->never()],
			'a public pad without a link' => [$sharedPad(BindingService::ACCESS_PUBLIC, ''), $this->once()],
		] as $case => [$pad, $logged]) {
			[$etherpad, $binding, $padFiles] = $untouched();
			$export = $this->createMock(ExternalPadExportFetcher::class);
			$export->expects($this->never())->method('fetchExternalPublicPadHtml');
			$logger = $this->createMock(LoggerInterface::class);
			$logger->expects($logged)->method('info');
			$saved = $this->buildFetcher($etherpad, $export, $binding, $padFiles, $logger)->fetchForPadFile($pad, $this->federatedFile(), 138);
			$this->assertSame('<p>Saved</p>', $saved->html(), $case);
			$this->assertTrue($saved->fromFile, $case);
			$this->assertFalse($saved->retryable, $case);
		}
	}

	/**
	 * A snapshot with no HTML half, a blank one or one the sanitizer turns
	 * down shows its text; text past the size a pad server's answer is held
	 * to, or HTML turned down without a text, is refused as such an answer
	 * is.
	 */
	public function testWhatTheFileSavedShowsItsTextAndKeepsToTheCeiling(): void {
		$export = $this->createMock(ExternalPadExportFetcher::class);
		$export->method('fetchExternalPublicPadHtml')->willThrowException(new ExternalPadException('not read', ExternalPadException::UNREACHABLE));
		$saved = function (string $text, string $html) use ($export): \OCA\EtherpadNextcloud\Service\LivePadHtml {
			$padFiles = $this->createMock(PadFileService::class);
			$padFiles->method('getSnapshotPartsFromBody')->with('the body')->willReturn(['text' => $text, 'html' => $html]);
			return $this->buildFetcher(externalPadExportFetcher: $export, padFileService: $padFiles)->fetchForPadFile($this->sharedPad(), $this->federatedFile(), 138);
		};

		$text = $saved("Grüße\xFF\nB & <C>", " \n");
		$this->assertSame("<pre>Grüße\u{FFFD}\nB &amp; &lt;C&gt;</pre>", $text->html());
		$this->assertFalse($text->isEmpty);
		$this->assertTrue($text->fromFile);
		$this->assertTrue($text->retryable);

		$html = '<p>' . str_repeat('a', EtherpadClient::PREVIEW_MAX_BYTES - 7) . '</p>';
		$this->assertSame($html, $saved('Text', $html)->html());
		$this->assertSame('<pre>Text</pre>', $saved('Text', $html . ' ')->html());
		$tooManyTags = 'a' . str_repeat('<br>', 250_001);
		$textForHtml = $saved('Text', $tooManyTags);
		$this->assertSame('<pre>Text</pre>', $textForHtml->html());
		$this->assertTrue($textForHtml->fromFile);
		$this->assertTrue($textForHtml->retryable);

		// The frame counts: 11 bytes of it.
		$this->assertFalse($saved(str_repeat('a', EtherpadClient::PREVIEW_MAX_BYTES - 11), '')->isEmpty);
		foreach ([
			'the text in its frame' => [str_repeat('a', EtherpadClient::PREVIEW_MAX_BYTES - 10), '', self::TURNED_DOWN],
			'the text at the limit' => [str_repeat('a', EtherpadClient::PREVIEW_MAX_BYTES), '', self::TURNED_DOWN],
			'the text for HTML past it' => [str_repeat('a', EtherpadClient::PREVIEW_MAX_BYTES + 1), $html . ' ', 'The text the file saved exceeds ' . EtherpadClient::PREVIEW_MAX_BYTES . ' bytes.'],
			'HTML past it without a text' => [" \n", $html . ' ', self::TURNED_DOWN],
			'too many tags and a text that shows nothing' => ["\u{00A0}", $tooManyTags, self::TURNED_DOWN],
		] as $case => [$tooLongText, $tooLongHtml, $message]) {
			try {
				$saved($tooLongText, $tooLongHtml);
				$this->fail($case . ': shown');
			} catch (EtherpadTooLargeException $e) {
				$this->assertSame($message, $e->getMessage(), $case);
			}
		}
	}

	/** Never shown in part, nor covered with what the file saved. */
	public function testHtmlTheSanitizerTurnsDownIsRefusedWhenReadLive(): void {
		$html = 'a' . str_repeat('<br>', 250_001);
		$client = $this->createMock(EtherpadClient::class);
		$client->method('getHTMLForPreview')->willReturn($html);
		$export = $this->createMock(ExternalPadExportFetcher::class);
		$export->method('fetchExternalPublicPadHtml')->willReturn($html);
		$fetcher = $this->buildFetcher($client, $export);
		foreach ([
			'an own pad' => [$this->pad(), $this->createMock(File::class)],
			'a pad on another server' => [$this->externalPad(), $this->createMock(File::class)],
			'a pad of the sharing Nextcloud' => [$this->sharedPad(), $this->federatedFile()],
		] as $case => [$pad, $file]) {
			try {
				$fetcher->fetchForPadFile($pad, $file, 138);
				$this->fail($case . ': shown');
			} catch (EtherpadTooLargeException $e) {
				$this->assertSame(self::TURNED_DOWN, $e->getMessage(), $case);
			}
		}
	}

	/**
	 * A pad on another server belongs to no Nextcloud: on such a share its
	 * row is checked and a failed read is reported, as anywhere, not
	 * covered with what the file saved.
	 */
	public function testAPadOnAnotherServerOnAFederatedShareIsReadAsAnywhere(): void {
		$binding = $this->createMock(BindingService::class);
		$binding->expects($this->once())->method('assertTextMatchesRow')->with(138, 'ext.abc', BindingService::ACCESS_PUBLIC, true);
		$failure = new ExternalPadException('not read', ExternalPadException::UNREACHABLE);
		$export = $this->createMock(ExternalPadExportFetcher::class);
		$export->expects($this->once())->method('fetchExternalPublicPadHtml')->willThrowException($failure);
		$padFiles = $this->createMock(PadFileService::class);
		$padFiles->expects($this->never())->method('getSnapshotPartsFromBody');

		$this->expectExceptionObject($failure);

		$this->buildFetcher(externalPadExportFetcher: $export, bindingService: $binding, padFileService: $padFiles)->fetchForPadFile($this->externalPad(), $this->federatedFile(), 138);
	}

	/** A public pad of the Nextcloud the file is shared from. */
	private function sharedPad(): ParsedPadFile {
		return new ParsedPadFile(
			frontmatter: [],
			body: 'the body',
			padId: 'abc',
			accessMode: BindingService::ACCESS_PUBLIC,
			padUrl: 'https://pads.other.example/p/abc',
			isExternal: false,
			snapshotRev: 3,
		);
	}

	private function federatedFile(): File {
		$file = $this->createMock(File::class);
		$this->putOnAFederatedShare($file);
		return $file;
	}

	private function buildFetcher(
		?EtherpadClient $etherpadClient = null,
		?ExternalPadExportFetcher $externalPadExportFetcher = null,
		?BindingService $bindingService = null,
		?PadFileService $padFileService = null,
		?LoggerInterface $logger = null,
	): LivePadHtmlFetcher {
		return new LivePadHtmlFetcher(
			$etherpadClient ?? $this->createMock(EtherpadClient::class),
			$externalPadExportFetcher ?? $this->createMock(ExternalPadExportFetcher::class),
			new SnapshotHtmlSanitizer(),
			$bindingService ?? $this->createMock(BindingService::class),
			$padFileService ?? $this->createMock(PadFileService::class),
			$logger ?? $this->createMock(LoggerInterface::class),
		);
	}
}
