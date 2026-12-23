<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Exception\BindingException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadRefusedException;
use OCA\EtherpadNextcloud\Exception\ExternalPadException;
use OCA\EtherpadNextcloud\Exception\PadLostException;
use OCA\EtherpadNextcloud\Service\ManagedPadLifecycle;
use OCA\EtherpadNextcloud\Service\BindingService;
use OCA\EtherpadNextcloud\Service\EtherpadClient;
use OCA\EtherpadNextcloud\Service\ExternalPadExportFetcher;
use OCA\EtherpadNextcloud\Service\PadFileLockRetryService;
use OCA\EtherpadNextcloud\Service\PadFileService;
use OCA\EtherpadNextcloud\Service\PadOpenService;
use OCA\EtherpadNextcloud\Service\PadSessionService;
use OCA\EtherpadNextcloud\Service\UserNodeResolver;
use OCA\EtherpadNextcloud\Tests\Support\FederatedNodes;
use OCA\EtherpadNextcloud\Util\PathNormalizer;
use OCA\EtherpadNextcloud\Service\ParsedPadFile;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PadOpenServiceTest extends TestCase {
	use FederatedNodes;

	public function testOpenByPathRejectsEmptyNormalizedPath(): void {
		$padPaths = $this->createMock(PathNormalizer::class);
		$padPaths->method('normalizeViewerFilePath')
			->with(" \t")
			->willReturn('');

		$userNodeResolver = $this->createMock(UserNodeResolver::class);
		$userNodeResolver->expects($this->never())->method('resolveUserFileNodeByPath');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid file path.');

		$this->buildService($padPaths, $userNodeResolver)
			->openByPath('alice', 'Alice', " \t");
	}

	/**
	 * A share that grants no write permission must not hand out a way to
	 * edit. Nextcloud's own read-only share stops at the file; the pad
	 * lives on another host, where the session and the URL are the whole of
	 * the access — so withholding them is the only thing that makes "view
	 * only" mean anything there.
	 */
	public function testGivesAProtectedPadAsAReadOnlyViewWhenTheShareIsReadOnly(): void {
		$session = $this->createMock(PadSessionService::class);
		$session->expects($this->never())->method('createProtectedOpenContext');

		// Nor any address. The content arrives over the separate content
		// endpoint, so nothing here needs the pad server — asking it
		// anything would put that dependency back into the open.
		$client = $this->createMock(EtherpadClient::class);
		$client->expects($this->never())->method('buildPadUrl');
		$client->expects($this->never())->method('getReadOnlyPadUrl');

		$target = $this->openWith(
			BindingService::ACCESS_PROTECTED,
			updateable: false,
			padSessionService: $session,
			etherpadClient: $client,
		);

		$this->assertTrue($target->isReadOnlyView);
		$this->assertSame('', $target->url(), 'a viewer must not be given a pad to open');
		$this->assertSame('', $target->cookieHeader(), 'and no session to open it with');
		// The response ships this as `pad_url`. Withholding one address and
		// handing back the same one under another key would undo the whole
		// thing, and no client reads it today — which is why it would go
		// unnoticed.
		$this->assertSame('', $target->padUrl(), 'nor the address under a second name');
	}

	/** With write permission, the same pad opens as it always did. */
	public function testGivesAProtectedPadAsAnEditorWhenTheShareAllowsWriting(): void {
		$session = $this->createMock(PadSessionService::class);
		$session->expects($this->once())
			->method('createProtectedOpenContext')
			->willReturn([
				'url' => 'https://pad.example.test/p/g.ABCDEFGHIJKLMNOP$pad-1',
				'cookie' => [
					'name' => 'sessionID', 'value' => 's.x', 'expires' => 0, 'path' => '/',
					'domain' => '', 'secure' => true, 'http_only' => false, 'same_site' => 'lax',
				],
			]);

		$target = $this->openWith(
			BindingService::ACCESS_PROTECTED,
			updateable: true,
			padSessionService: $session,
		);

		$this->assertFalse($target->isReadOnlyView);
		$this->assertSame('https://pad.example.test/p/g.ABCDEFGHIJKLMNOP$pad-1', $target->url());
	}

	/** A user without a display name is shown in Etherpad by their uid. */
	public function testAUserWithoutADisplayNameOpensUnderTheirUid(): void {
		$session = $this->createMock(PadSessionService::class);
		$session->expects($this->once())
			->method('createProtectedOpenContext')
			->with('alice', 'alice', 'g.ABCDEFGHIJKLMNOP$pad-1')
			->willReturn(['url' => 'https://pad.example.test/p/x', 'cookie' => ['name' => 'sessionID', 'value' => 's.x', 'expires' => 0, 'path' => '/', 'domain' => '', 'secure' => true, 'http_only' => false, 'same_site' => 'lax'], 'authorId' => 'a.alice']);

		$this->openWith(BindingService::ACCESS_PROTECTED, updateable: true, padSessionService: $session, displayName: ' ');
	}

	/**
	 * A public pad has no session to withhold, so the editable URL is the
	 * whole of the access. Etherpad's own read-only view is the one thing
	 * that cannot be typed into.
	 */
	public function testGivesAPublicPadItsReadOnlyUrlWhenTheShareIsReadOnly(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('buildPadUrl')->willReturn('https://pad.example.test/p/pad-1');
		$client->expects($this->once())
			->method('getReadOnlyPadUrl')
			->with('pad-1')
			->willReturn('https://pad.example.test/p/r.readonlyid');

		$target = $this->openWith(
			BindingService::ACCESS_PUBLIC,
			updateable: false,
			etherpadClient: $client,
			padId: 'pad-1',
		);

		$this->assertSame('https://pad.example.test/p/r.readonlyid', $target->url());
	}

	public static function readOnlyUrlFailures(): iterable {
		yield 'Etherpad not reachable' => [new EtherpadClientException('Connection timed out')];
		yield 'Etherpad refusing' => [new EtherpadRefusedException('Etherpad API error (getReadOnlyID): padID does not exist')];
	}

	/**
	 * The editable address must not stand in for the read-only one.
	 */
	#[DataProvider('readOnlyUrlFailures')]
	public function testFailsWhereTheReadOnlyUrlCannotBeResolved(EtherpadClientException $failure): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->expects($this->never())->method('buildPadUrl');
		$client->method('getReadOnlyPadUrl')->willThrowException($failure);

		$this->expectExceptionObject($failure);

		$this->openWith(
			BindingService::ACCESS_PUBLIC,
			updateable: false,
			etherpadClient: $client,
			padId: 'pad-1',
		);
	}

	/**
	 * A file whose row does not match opens on no pad: the open hands out
	 * neither a session nor an address, and lets the mapper say why.
	 */
	public function testABindingErrorReachesTheCallerAsItIs(): void {
		$mismatch = new BindingException('Pad binding is not active.');
		$bindings = $this->createMock(BindingService::class);
		$bindings->method('assertTextMatchesRow')->willThrowException($mismatch);
		$session = $this->createMock(PadSessionService::class);
		$session->expects($this->never())->method($this->anything());
		$client = $this->createMock(EtherpadClient::class);
		$client->expects($this->never())->method($this->anything());

		$this->expectExceptionObject($mismatch);

		$this->openWith(
			BindingService::ACCESS_PROTECTED,
			updateable: true,
			padSessionService: $session,
			etherpadClient: $client,
			bindingService: $bindings,
		);
	}

	/** The rule for an external pad's metadata is ParsedPadFile::externalPadUrl()'s; the open holds it. */
	public function testAForeignPadWithBrokenMetadataIsTheLinksProblem(): void {
		$this->expectException(ExternalPadException::class);
		$this->openWith(BindingService::ACCESS_PROTECTED, updateable: true, padId: 'ext.remote', isExternal: true);
	}

	/**
	 * An open that may write asks whether Etherpad has lost the pad, with
	 * the file's snapshot revision and text, before any address or session: a lost
	 * one is refused with PadLostException, so the file can offer a new
	 * pad. A reader and an external link are not asked.
	 */
	public function testAPadEtherpadHasLostIsNotOpened(): void {
		foreach ([BindingService::ACCESS_PROTECTED, BindingService::ACCESS_PUBLIC] as $accessMode) {
			$lifecycle = $this->createMock(ManagedPadLifecycle::class);
			$lifecycle->expects($this->once())->method('isKnownLost')->with('g.ABCDEFGHIJKLMNOP$pad-1', $accessMode, $this->callback(static fn (ParsedPadFile $pad): bool => $pad->snapshotRev === 5 && $pad->savedText() === 'snapshot text'))->willReturn(true);
			$session = $this->createMock(PadSessionService::class);
			$session->expects($this->never())->method('createProtectedOpenContext');
			$etherpad = $this->createMock(EtherpadClient::class);
			$etherpad->expects($this->never())->method('buildPadUrl');
			try {
				$this->openWith($accessMode, updateable: true, padSessionService: $session, etherpadClient: $etherpad, padLifecycle: $lifecycle);
				$this->fail($accessMode . ': opened');
			} catch (PadLostException) {
				$this->addToAssertionCount(1);
			}
		}

		$lifecycle = $this->createMock(ManagedPadLifecycle::class);
		$lifecycle->expects($this->never())->method('isKnownLost');
		$this->openWith(BindingService::ACCESS_PROTECTED, updateable: false, padLifecycle: $lifecycle);
		$this->openWith(BindingService::ACCESS_PUBLIC, updateable: false, padLifecycle: $lifecycle);
		$fetcher = $this->createMock(ExternalPadExportFetcher::class);
		$fetcher->method('normalizeAndValidateExternalPublicPadUrl')->willReturn(['pad_url' => 'https://other.example/p/remote']);
		$this->openWith(BindingService::ACCESS_PUBLIC, updateable: true, padId: 'ext.remote', isExternal: true, padLifecycle: $lifecycle, padUrl: 'https://other.example/p/remote', externalPadExportFetcher: $fetcher);
	}

	/** The link's address is checked for its form only, never against the external pads' settings. */
	public function testOpensAPadOfTheSharingNextcloudInTheContentView(): void {
		$untouched = function (): array {
			$binding = $this->createMock(BindingService::class);
			$binding->expects($this->never())->method('assertTextMatchesRow');
			$lifecycle = $this->createMock(ManagedPadLifecycle::class);
			$lifecycle->expects($this->never())->method('isKnownLost');
			$etherpad = $this->createMock(EtherpadClient::class);
			// Asked only where its pads are, for the link.
			$etherpad->expects($this->never())->method($this->logicalNot($this->equalTo('getConfiguredOrigin')));
			$etherpad->method('getConfiguredOrigin')->willReturn('https://own.pad.test');
			$session = $this->createMock(PadSessionService::class);
			$session->expects($this->never())->method($this->anything());
			return ['bindingService' => $binding, 'padLifecycle' => $lifecycle, 'etherpadClient' => $etherpad, 'padSessionService' => $session];
		};
		$link = 'https://pads.other.example/p/abc';

		$fetcher = $this->createMock(ExternalPadExportFetcher::class);
		$fetcher->expects($this->once())->method('publicPadLink')->with($this->isInstanceOf(ParsedPadFile::class), 'https://own.pad.test')->willReturn($link);
		$fetcher->expects($this->never())->method('normalizeAndValidateExternalPublicPadUrl');
		$editor = $this->openWith(BindingService::ACCESS_PUBLIC, ...$untouched(), updateable: true, padId: 'abc', padUrl: $link, externalPadExportFetcher: $fetcher, federated: true);
		$this->assertTrue($editor->isExternal);
		$this->assertFalse($editor->isReadOnlyView);
		$this->assertFalse($editor->mayWrite);
		$this->assertSame(138, $editor->fileId);
		$this->assertSame($link, $editor->url());
		$this->assertSame($link, $editor->padUrl());
		$this->assertSame($link, $editor->originalPadUrl());
		$this->assertSame('', $editor->cookieHeader());
		$this->assertSame('abc', $editor->answeredPadId());

		$refused = $this->createMock(ExternalPadExportFetcher::class);
		$refused->method('publicPadLink')->willReturn('');
		$unasked = $this->createMock(ExternalPadExportFetcher::class);
		$unasked->expects($this->never())->method('publicPadLink');
		foreach ([
			'a reader' => [BindingService::ACCESS_PUBLIC, false, $unasked, ''],
			'a pad with no public link' => [BindingService::ACCESS_PROTECTED, true, $refused, 'abc'],
		] as $case => [$accessMode, $updateable, $padFetcher, $answeredPadId]) {
			$target = $this->openWith($accessMode, ...$untouched(), updateable: $updateable, padId: 'abc', padUrl: $link, externalPadExportFetcher: $padFetcher, federated: true);
			$this->assertTrue($target->isReadOnlyView, $case);
			$this->assertFalse($target->isExternal, $case);
			$this->assertFalse($target->mayWrite, $case);
			$this->assertSame('', $target->url(), $case);
			$this->assertSame('', $target->padUrl(), $case);
			$this->assertSame($answeredPadId, $target->answeredPadId(), $case);
		}
	}

	/** A pad on another server opens the same from a federated share. */
	public function testAnExternalPadOnAFederatedShareOpensAsAnywhere(): void {
		$binding = $this->createMock(BindingService::class);
		$binding->expects($this->once())->method('assertTextMatchesRow');
		$fetcher = $this->createMock(ExternalPadExportFetcher::class);
		$fetcher->method('normalizeAndValidateExternalPublicPadUrl')->willReturn(['pad_url' => 'https://other.example/p/remote']);

		$target = $this->openWith(BindingService::ACCESS_PUBLIC, updateable: true, padId: 'ext.remote', bindingService: $binding, isExternal: true, padUrl: 'https://other.example/p/remote', externalPadExportFetcher: $fetcher, federated: true);

		$this->assertTrue($target->mayWrite);
	}

	private function openWith(
		string $accessMode,
		bool $updateable,
		?PadSessionService $padSessionService = null,
		?EtherpadClient $etherpadClient = null,
		string $padId = 'g.ABCDEFGHIJKLMNOP$pad-1',
		?BindingService $bindingService = null,
		bool $isExternal = false,
		?ManagedPadLifecycle $padLifecycle = null,
		string $padUrl = '',
		?ExternalPadExportFetcher $externalPadExportFetcher = null,
		string $displayName = 'Alice',
		bool $federated = false,
	): \OCA\EtherpadNextcloud\Service\PadOpenTarget {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(138);
		$file->method('getContent')->willReturn('frontmatter');
		$file->method('isUpdateable')->willReturn($updateable);
		if ($federated) {
			$this->putOnAFederatedShare($file);
		}

		$userNodeResolver = $this->createMock(UserNodeResolver::class);
		$userNodeResolver->method('resolveUserFileNodeById')->willReturn($file);

		$padFileService = $this->createMock(PadFileService::class);
		$padFileService->method('readPad')->willReturn(new ParsedPadFile(
			frontmatter: ['pad_id' => $padId, 'access_mode' => $accessMode],
			body: 'snapshot text',
			padId: $padId,
			accessMode: $accessMode,
			padUrl: $padUrl,
			isExternal: $isExternal,
			snapshotRev: 5,
			savedText: 'snapshot text',
		));

		$client = $etherpadClient ?? $this->createMock(EtherpadClient::class);
		$service = new PadOpenService(
			$padFileService,
			$this->createMock(PathNormalizer::class),
			$userNodeResolver,
			new PadFileLockRetryService(static function (int $delay): void {
			}),
			$bindingService ?? $this->createMock(BindingService::class),
			$client,
			$padLifecycle ?? $this->createMock(ManagedPadLifecycle::class),
			$externalPadExportFetcher ?? $this->createMock(ExternalPadExportFetcher::class),
			$padSessionService ?? $this->createMock(PadSessionService::class),
		);

		return $service->openById('alice', $displayName, 138);
	}

	private function buildService(PathNormalizer $padPaths, UserNodeResolver $userNodeResolver): PadOpenService {
		$padFileService = $this->createMock(PadFileService::class);
		return new PadOpenService(
			$padFileService,
			$padPaths,
			$userNodeResolver,
			$this->createMock(PadFileLockRetryService::class),
			$this->createMock(BindingService::class),
			$this->createMock(EtherpadClient::class),
			$this->createMock(ManagedPadLifecycle::class),
			$this->createMock(ExternalPadExportFetcher::class),
			$this->createMock(PadSessionService::class),
		);
	}
}
