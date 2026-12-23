<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OC\Security\CSRF\CsrfToken;
use OC\Security\CSRF\CsrfTokenManager;
use OCA\EtherpadNextcloud\Controller\EmbedController;
use OCA\EtherpadNextcloud\Controller\EmbedControllerErrorMapper;
use OCA\EtherpadNextcloud\Service\AppConfigService;
use OCA\EtherpadNextcloud\Service\EmbedResponseBuilder;
use OCA\EtherpadNextcloud\Service\UserNodeResolver;
use OCA\EtherpadNextcloud\Tests\Support\TemplateKeys;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EmbedControllerTest extends TestCase {
	public function testShowByIdBuildsEmbedTemplate(): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('Example.pad');

		$userNodeResolver = $this->createMock(UserNodeResolver::class);
		$userNodeResolver->expects($this->once())
			->method('resolveUserFileNodeById')
			->with('alice', 42)
			->willReturn($file);

		$controller = $this->buildController($userNodeResolver, l10n: $this->translatingL10n());

		$response = $controller->showById(42);
		$params = $response->getParams();

		$this->assertSame('embed', $response->getTemplateName());
		$this->assertSame(TemplateResponse::RENDER_AS_BLANK, $response->getRenderAs());
		$this->assertSame('csrf-token-value', $params['requesttoken']);
		$this->assertSame(['https://portal.example.test'], $params['trusted_embed_origins']);
		$this->assertSame(42, $params['file_id']);
		$this->assertSame(['/open-by-id', '/initialize/__FILE_ID__', '/recover/__FILE_ID__', '/find-original/__FILE_ID__'], [
			$params['open_by_id_url'],
			$params['initialize_by_id_url_template'],
			$params['recover_url_template'],
			$params['find_original_url_template'],
		]);
		// The page's own sentence for a request nothing came back for.
		$this->assertSame('[de] Nextcloud did not answer. Check your connection and try again.', $params['l10n']['unanswered']);
		// For an answer without a sentence of its own, for a throttle, and for
		// a page missing what it needs.
		$this->assertSame('[de] Request failed.', $params['l10n']['request_failed']);
		$this->assertSame('[de] Could not initialize .pad file.', $params['l10n']['initialize_failed']);
		$this->assertSame('[de] Could not recover pad from this file.', $params['l10n']['recovery_failed']);
		$this->assertSame('[de] Embed configuration is incomplete.', $params['l10n']['incomplete_config']);
		$this->assertSame('[de] Too many requests. Try again later.', $params['l10n']['too_many']);
		// The link that edits a pad shown read-only.
		$this->assertSame('[de] Edit pad', $params['l10n']['external_link']);
		$this->assertSame('[de] This file contains no saved pad content.', $params['l10n']['content_empty_file']);
		// For an ended session and an outdated token, which Nextcloud refuses in English.
		$this->assertSame('[de] Your Nextcloud session has ended. Log in to Nextcloud again, then reload this page.', $params['l10n']['logged_out']);
		$this->assertSame('[de] Reload the page and try again.', $params['l10n']['stale_token']);
		$this->assertSame('[de] Reload page', $params['l10n']['reload']);
	}

	/**
	 * A sentence the controller leaves out shows blank or falls back to
	 * English, and one no template reads is dead: each page gets exactly the
	 * sentences its template reads.
	 */
	public function testEachPageGetsTheSentencesItsTemplateReads(): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('Example.pad');
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$folder->method('isCreatable')->willReturn(true);
		$resolver = $this->createMock(UserNodeResolver::class);
		$resolver->method('resolveUserFileNodeById')->willReturn($file);
		$resolver->method('resolveUserFolderNodeById')->willReturn($folder);
		$controller = $this->buildController($resolver);

		foreach (['embed' => $controller->showById(42), 'embed-create' => $controller->createByParent(99)] as $template => $response) {
			$this->assertSame($template, $response->getTemplateName());
			$given = array_keys($response->getParams()['l10n']);
			sort($given);
			$this->assertSame(TemplateKeys::read($template)['l10n'], $given, $template);
		}
	}

	public function testShowByIdReturnsNoviewerOnInvalidFileId(): void {
		$controller = $this->buildController($this->createMock(UserNodeResolver::class));

		$response = $controller->showById('not-a-number');
		$params = $response->getParams();

		$this->assertSame('noviewer', $response->getTemplateName());
		$this->assertSame('Invalid file ID.', $params['error']);
		$this->assertSame('Could not open pad', $params['title']);
	}

	public function testShowByIdReturnsNoviewerWhenFileIsNotPad(): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('NotAPad.txt');
		$resolver = $this->createMock(UserNodeResolver::class);
		$resolver->method('resolveUserFileNodeById')->willReturn($file);

		$controller = $this->buildController($resolver);

		$response = $controller->showById(42);
		$params = $response->getParams();

		$this->assertSame('noviewer', $response->getTemplateName());
		$this->assertSame('Selected file is not a .pad file.', $params['error']);
		$this->assertSame('Could not open pad', $params['title']);
	}

	public function testShowByIdReturnsNoviewerWhenFileCannotBeResolved(): void {
		$resolver = $this->createMock(UserNodeResolver::class);
		$resolver->method('resolveUserFileNodeById')
			->willThrowException(new NotFoundException());

		$controller = $this->buildController($resolver);

		$response = $controller->showById(42);
		$params = $response->getParams();

		$this->assertSame('noviewer', $response->getTemplateName());
		$this->assertSame('Cannot open selected .pad file.', $params['error']);
		$this->assertSame('Could not open pad', $params['title']);
	}

	public function testShowByIdReturnsNoviewerWhenNotLoggedIn(): void {
		$userNodeResolver = $this->createMock(UserNodeResolver::class);
		$controller = $this->buildController($userNodeResolver, anonymous: true);

		$response = $controller->showById(42);
		$params = $response->getParams();

		$this->assertSame('noviewer', $response->getTemplateName());
		$this->assertSame('Authentication required.', $params['error']);
	}

	/**
	 * Read strictly, the file and the folder alike: `1e3` named 1000 and
	 * `7.5` named 7.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('notAnId')]
	public function testIdsThatAreNoWholeNumberAreRefused(string $id): void {
		$resolver = $this->createMock(UserNodeResolver::class);
		$resolver->expects($this->never())->method('resolveUserFileNodeById');
		$resolver->expects($this->never())->method('resolveUserFolderNodeById');
		$controller = $this->buildController($resolver, l10n: $this->translatingL10n());

		// Shown on a page the embedding site's visitors read, so translated.
		$this->assertSame('[de] Invalid file ID.', $controller->showById($id)->getParams()['error']);
		$this->assertSame('[de] Invalid parent folder ID.', $controller->createByParent($id)->getParams()['error']);
	}

	/** @return array<string, array{string}> */
	public static function notAnId(): array {
		return [
			'an exponent' => ['1e3'],
			'a fraction' => ['7.5'],
			'a sign' => ['+7'],
			'a space' => [' 7'],
		];
	}

	public function testCreateByParentRejectsInvalidParentFolderId(): void {
		$controller = $this->buildController($this->createMock(UserNodeResolver::class));

		$response = $controller->createByParent(0);
		$params = $response->getParams();

		$this->assertSame('noviewer', $response->getTemplateName());
		$this->assertSame('Invalid parent folder ID.', $params['error']);
		$this->assertSame('Could not create pad', $params['title']);
	}

	public function testCreateByParentReturnsNoviewerForNonWritableParent(): void {
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$folder->method('isCreatable')->willReturn(false);

		$resolver = $this->createMock(UserNodeResolver::class);
		$resolver->method('resolveUserFolderNodeById')->willReturn($folder);

		$controller = $this->buildController($resolver);

		$response = $controller->createByParent(99);
		$params = $response->getParams();

		$this->assertSame('noviewer', $response->getTemplateName());
		$this->assertSame('Selected parent folder is not writable.', $params['error']);
		$this->assertSame('Could not create pad', $params['title']);
	}

	public function testCreateByParentReturnsParentFolderErrorWhenResolverThrowsNotFound(): void {
		// Regression: createByParent must surface "Cannot find the selected parent folder."
		// rather than the open-pad default when the parent folder cannot be resolved.
		$resolver = $this->createMock(UserNodeResolver::class);
		$resolver->method('resolveUserFolderNodeById')
			->willThrowException(new NotFoundException());

		$controller = $this->buildController($resolver);

		$response = $controller->createByParent(99);
		$params = $response->getParams();

		$this->assertSame('noviewer', $response->getTemplateName());
		$this->assertSame('Cannot find the selected parent folder.', $params['error']);
		$this->assertSame('Could not create pad', $params['title']);
	}

	public function testCreateByParentBuildsEmbedCreateTemplate(): void {
		$folder = $this->createMock(\OCP\Files\Folder::class);
		$folder->method('isCreatable')->willReturn(true);

		$resolver = $this->createMock(UserNodeResolver::class);
		$resolver->method('resolveUserFolderNodeById')->with('alice', 99)->willReturn($folder);

		$controller = $this->buildController($resolver, l10n: $this->translatingL10n());

		$response = $controller->createByParent(99);
		$params = $response->getParams();

		$this->assertSame('embed-create', $response->getTemplateName());
		$this->assertSame(99, $params['parent_folder_id']);
		$this->assertSame('/create-by-parent', $params['create_by_parent_url']);
		$this->assertSame('csrf-token-value', $params['requesttoken']);
		// No answer to a create leaves its outcome open, and the page says so.
		$this->assertSame('[de] Nextcloud did not answer. The pad may have been created anyway; look in the folder before you try again.', $params['l10n']['unanswered']);
		$this->assertSame('[de] Pad creation failed.', $params['l10n']['failed']);
		$this->assertSame('[de] This page creates a pad only inside the page that embeds it.', $params['l10n']['not_embedded']);
		// What the embedding site sent wrong, read by its visitors.
		$this->assertSame('[de] Invalid access mode.', $params['l10n']['invalid_access_mode']);
		$this->assertSame('[de] Embed configuration is incomplete.', $params['l10n']['incomplete_config']);
		$this->assertSame('[de] The server did not say where to load this pad from.', $params['l10n']['no_url']);
		$this->assertSame('[de] Too many requests. Try again later.', $params['l10n']['too_many']);
		$this->assertSame('[de] Your Nextcloud session has ended. Log in to Nextcloud again, then reload this page.', $params['l10n']['logged_out']);
		$this->assertSame('[de] Reload the page and try again.', $params['l10n']['stale_token']);
	}

	private function buildController(UserNodeResolver $userNodeResolver, bool $anonymous = false, ?IL10N $l10n = null): EmbedController {
		$request = $this->createMock(IRequest::class);

		$user = $this->createConfiguredMock(IUser::class, ['getUID' => 'alice']);
		$userSession = $this->createConfiguredMock(IUserSession::class, [
			'getUser' => $anonymous ? null : $user,
		]);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturnMap([
			['etherpad_nextcloud.padSession.openById', [], '/open-by-id'],
			['etherpad_nextcloud.padSession.initializeById', ['fileId' => '__FILE_ID__'], '/initialize/__FILE_ID__'],
			['etherpad_nextcloud.padLifecycle.recoverByFileId', ['fileId' => '__FILE_ID__'], '/recover/__FILE_ID__'],
			['etherpad_nextcloud.padLifecycle.findOriginalByFileId', ['fileId' => '__FILE_ID__'], '/find-original/__FILE_ID__'],
			['etherpad_nextcloud.padCreate.createByParent', [], '/create-by-parent'],
		]);

		if ($l10n === null) {
			$l10n = $this->createMock(IL10N::class);
			$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);
		}

		$appConfigService = $this->createMock(AppConfigService::class);
		$appConfigService->method('getTrustedEmbedOrigins')->willReturn(['https://portal.example.test']);

		$responseBuilder = new EmbedResponseBuilder(
			new CsrfTokenManager(new CsrfToken('csrf-token-value')),
			$appConfigService,
		);
		$errorMapper = new EmbedControllerErrorMapper(
			$responseBuilder,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		return new EmbedController(
			'etherpad_nextcloud',
			$request,
			$userSession,
			$urlGenerator,
			$l10n,
			$responseBuilder,
			$userNodeResolver,
			$errorMapper,
		);
	}

	/** Marks what went through t(), so a test sees a sentence is translated. */
	private function translatingL10n(): IL10N {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => '[de] ' . $text);
		return $l10n;
	}
}
