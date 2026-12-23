<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Exception\BindingException;
use PHPUnit\Framework\MockObject\MockObject;
use OCA\EtherpadNextcloud\Service\BindingService;
use OCA\EtherpadNextcloud\Service\LivePadHtml;
use OCA\EtherpadNextcloud\Service\LivePadHtmlFetcher;
use OCA\EtherpadNextcloud\Service\PadFileLockRetryService;
use OCA\EtherpadNextcloud\Service\PadFileService;
use OCA\EtherpadNextcloud\Service\ParsedPadFile;
use OCA\EtherpadNextcloud\Service\PublicPadContextService;
use OCA\EtherpadNextcloud\Service\PublicPadOpenService;
use OCA\EtherpadNextcloud\Service\PublicPadOpenTarget;
use OCA\EtherpadNextcloud\Service\PublicShareResolver;
use OCA\EtherpadNextcloud\Tests\Support\FederatedNodes;
use OCA\EtherpadNextcloud\Util\PathNormalizer;
use OCP\Constants;
use OCP\Files\File;
use OCP\IURLGenerator;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;

class PublicPadContextServiceTest extends TestCase {
	use FederatedNodes;


	private function buildNoSleepLockRetryService(): PadFileLockRetryService {
		return new PadFileLockRetryService(static function (int $delay): void {
		});
	}

	public function testResolveBuildsPublicPadContextFromCachedShare(): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('Shared.pad');
		// Once: it travels on the result rather than being asked again.
		$file->expects($this->once())->method('getId')->willReturn(42);
		$file->method('getContent')->willReturn('frontmatter');

		$share = $this->createMock(IShare::class);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$share->method('getNode')->willReturn($file);

		$shareManager = $this->createMock(IManager::class);
		$shareManager->expects($this->never())->method('getShareByToken');
		$shareResolver = new PublicShareResolver($shareManager, new PathNormalizer());

		$frontmatter = [
			'pad_id' => 'g.group$pad',
			'access_mode' => BindingService::ACCESS_PROTECTED,
			'pad_url' => '',
		];
		$padFiles = $this->createMock(PadFileService::class);
		$padFiles->expects($this->once())->method('readPad')->with('frontmatter')->willReturn(new ParsedPadFile(
			frontmatter: $frontmatter,
			body: '',
			padId: 'g.group$pad',
			accessMode: BindingService::ACCESS_PROTECTED,
			padUrl: '',
			isExternal: false,
			snapshotRev: -1,
		));

		$bindings = $this->createMock(BindingService::class);
		$bindings->expects($this->once())
			->method('assertTextMatchesRow')
			->with(42, 'g.group$pad', BindingService::ACCESS_PROTECTED, false);

		$openService = $this->createMock(PublicPadOpenService::class);
		$openService->expects($this->once())
			->method('open')
			->with($this->callback(static fn (ParsedPadFile $pad): bool => $pad->padId === 'g.group$pad' && $pad->accessMode === BindingService::ACCESS_PROTECTED && !$pad->isExternal), true, 'token')
			->willReturn(new PublicPadOpenTarget('', '', '', true));

		$urlGenerator = $this->createMock(IURLGenerator::class);
		// By id, so a rename between the two requests keeps the file.
		$urlGenerator->method('linkToRoute')
			->with('etherpad_nextcloud.publicViewer.padContent', ['token' => 'token', 'fileId' => 42])
			->willReturn('/public/content/token');

		$service = new PublicPadContextService(
			$shareResolver,
			$padFiles,
			$bindings,
			$openService,
			$this->createMock(LivePadHtmlFetcher::class),
			$this->buildNoSleepLockRetryService(),
			$urlGenerator,
		);
		$context = $service->resolve('token', '', $share);

		$this->assertSame('Shared.pad', $context->title);
		$this->assertSame('', $context->url());
		$this->assertFalse($context->isExternal);
		$this->assertTrue($context->isReadOnlyView);
		$this->assertSame('/public/content/token', $context->contentUrl(), 'the viewer loads the pad itself');
	}

	/**
	 * The retry goes through the share again — token, password gate and the
	 * file's membership in the share all have to hold at the moment of the
	 * fetch, not merely when the page was opened. What the resolved file is
	 * then allowed to point at is `LivePadHtmlFetcher`'s question.
	 */
	public function testResolveContentResolvesTheShareAgainBeforeFetching(): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('Shared.pad');
		$file->method('getId')->willReturn(42);
		$file->method('getContent')->willReturn('frontmatter');

		$share = $this->createMock(IShare::class);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$share->method('getNode')->willReturn($file);

		$shareManager = $this->createMock(IManager::class);
		$shareManager->expects($this->once())->method('getShareByToken')->with('token')->willReturn($share);
		$shareResolver = new PublicShareResolver($shareManager, new PathNormalizer());

		$padFiles = $this->createMock(PadFileService::class);
		$padFiles->method('readPad')->willReturn(new ParsedPadFile(
			frontmatter: ['pad_id' => 'g.group$pad', 'access_mode' => BindingService::ACCESS_PROTECTED],
			body: '',
			padId: 'g.group$pad',
			accessMode: BindingService::ACCESS_PROTECTED,
			padUrl: '',
			isExternal: false,
			snapshotRev: -1,
		));

		$fetcher = $this->createMock(LivePadHtmlFetcher::class);
		$fetcher->expects($this->once())
			->method('fetchForPadFile')
			->with($this->anything(), $this->identicalTo($file), 42)
			->willReturn(new LivePadHtml('<p>Now</p>', false));

		$service = new PublicPadContextService(
			$shareResolver,
			$padFiles,
			$this->createMock(BindingService::class),
			$this->createMock(PublicPadOpenService::class),
			$fetcher,
			$this->buildNoSleepLockRetryService(),
			$this->createMock(IURLGenerator::class),
		);

		// No cached share: this call resolves the token itself.
		$this->assertSame('<p>Now</p>', $service->resolveContent('token', '')->html());
	}
	/** A row that does not match reaches the caller as it is, and nothing is opened. */
	public function testABindingErrorReachesTheCallerAsItIs(): void {
		$file = $this->sharedFile();
		$mismatch = new BindingException('Pad binding is not active.');
		$bindings = $this->createMock(BindingService::class);
		$bindings->method('assertTextMatchesRow')->with(42, 'g.group$pad', BindingService::ACCESS_PROTECTED, false)->willThrowException($mismatch);
		$openService = $this->createMock(PublicPadOpenService::class);
		$openService->expects($this->never())->method('open');

		$this->expectExceptionObject($mismatch);

		$this->contextService($file, $bindings, $openService)->resolve('token', '', $this->shareOf($file));
	}

	/** As the signed-in open has it, with no row or session of this instance's. */
	public function testAPadOfTheSharingNextcloudOpensWithoutThisInstancesRow(): void {
		foreach ([
			'the content view' => [new PublicPadOpenTarget('', '', '', true), Constants::PERMISSION_READ, true],
			'the link' => [new PublicPadOpenTarget('https://pads.other.example/p/abc', 'https://pads.other.example/p/abc', '', false), Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, false],
		] as $case => [$target, $permissions, $readOnly]) {
			$file = $this->sharedFile();
			$this->putOnAFederatedShare($file);
			$bindings = $this->createMock(BindingService::class);
			$bindings->expects($this->never())->method($this->anything());
			$openService = $this->createMock(PublicPadOpenService::class);
			$openService->expects($this->never())->method('open');
			// Whether the link may change the file decides whether it gets "Edit pad".
			$openService->expects($this->once())->method('openFederated')->with($this->isInstanceOf(ParsedPadFile::class), $readOnly)->willReturn($target);

			$context = $this->contextService($file, $bindings, $openService)->resolve('token', '', $this->shareOf($file, $permissions));
			$this->assertSame($target->isReadOnlyView, $context->isReadOnlyView, $case);
			$this->assertSame(!$target->isReadOnlyView, $context->isExternal, $case);
			$this->assertSame('', $context->cookieHeader(), $case);
		}
	}

	/** A pad on another server belongs to no Nextcloud: on such a share it opens as anywhere. */
	public function testAPadOnAnotherServerOnAFederatedShareOpensAsAnywhere(): void {
		$file = $this->sharedFile();
		$this->putOnAFederatedShare($file);
		$bindings = $this->createMock(BindingService::class);
		$bindings->expects($this->once())->method('assertTextMatchesRow')->with(42, 'ext.abc', BindingService::ACCESS_PUBLIC, true);
		$openService = $this->createMock(PublicPadOpenService::class);
		$openService->expects($this->never())->method('openFederated');
		$openService->expects($this->once())->method('open')->with($this->isInstanceOf(ParsedPadFile::class), true, 'token')
			->willReturn(new PublicPadOpenTarget('https://pads.other.example/p/abc', 'https://pads.other.example/p/abc', '', false));

		$context = $this->contextService($file, $bindings, $openService, $this->externalPad())->resolve('token', '', $this->shareOf($file));
		$this->assertTrue($context->isExternal);
	}

	private function externalPad(): ParsedPadFile {
		return new ParsedPadFile(
			frontmatter: ['pad_id' => 'ext.abc', 'access_mode' => BindingService::ACCESS_PUBLIC, 'pad_url' => 'https://pads.other.example/p/abc'],
			body: '',
			padId: 'ext.abc',
			accessMode: BindingService::ACCESS_PUBLIC,
			padUrl: 'https://pads.other.example/p/abc',
			isExternal: true,
			snapshotRev: -1,
		);
	}

	private function sharedFile(): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('Shared.pad');
		$file->method('getId')->willReturn(42);
		$file->method('getContent')->willReturn('frontmatter');
		$file->method('isUpdateable')->willReturn(true);
		return $file;
	}

	private function shareOf(File $file, int $permissions = Constants::PERMISSION_READ): IShare {
		$share = $this->createMock(IShare::class);
		$share->method('getPermissions')->willReturn($permissions);
		$share->method('getNode')->willReturn($file);
		return $share;
	}

	private function contextService(File $file, BindingService $bindings, PublicPadOpenService $openService, ?ParsedPadFile $pad = null): PublicPadContextService {
		$padFiles = $this->createMock(PadFileService::class);
		$padFiles->method('readPad')->willReturn($pad ?? new ParsedPadFile(
			frontmatter: ['pad_id' => 'g.group$pad', 'access_mode' => BindingService::ACCESS_PROTECTED],
			body: '',
			padId: 'g.group$pad',
			accessMode: BindingService::ACCESS_PROTECTED,
			padUrl: '',
			isExternal: false,
			snapshotRev: -1,
		));
		return new PublicPadContextService(
			new PublicShareResolver($this->createMock(IManager::class), new PathNormalizer()),
			$padFiles,
			$bindings,
			$openService,
			$this->createMock(LivePadHtmlFetcher::class),
			$this->buildNoSleepLockRetryService(),
			$this->createMock(IURLGenerator::class),
		);
	}
}
