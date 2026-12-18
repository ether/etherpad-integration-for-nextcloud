<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\Exception\BindingException;
use OCA\EtherpadNextcloud\Exception\MissingBindingException;
use OCA\EtherpadNextcloud\Exception\PadLostException;
use OCA\EtherpadNextcloud\Http\CookieHeaders;
use OCA\EtherpadNextcloud\Util\FilesViewerUrl;
use OCA\EtherpadNextcloud\Util\PadFileType;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IURLGenerator;

class PadResponseService {
	public function __construct(
		private IURLGenerator $urlGenerator,
		private AppConfigService $appConfigService,
		private IL10N $l10n,
	) {
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public function withViewerUrl(array $data): array {
		$data['viewer_url'] = FilesViewerUrl::forFile($this->urlGenerator, (int)$data['file_id'], (string)($data['file'] ?? $data['path']));
		return $data;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public function withViewerAndEmbedUrls(array $data): array {
		$data = $this->withViewerUrl($data);
		$data['embed_url'] = $this->buildEmbedUrl((int)$data['file_id']);
		return $data;
	}

	/** @param array<string,mixed> $data */
	public function lifecycleResponse(array $data): DataResponse {
		$status = ($data['status'] ?? '') === LifecycleResult::SKIPPED
			? Http::STATUS_CONFLICT
			: Http::STATUS_OK;
		return new DataResponse($data, $status);
	}

	/** @return array<string,mixed> */
	public function metaResponse(PadMeta $meta): array {
		if (!$meta->isPad) {
			return [
				'is_pad' => false,
				'file_id' => $meta->fileId,
				'name' => $meta->name,
				'path' => $meta->path,
			];
		}
		return $this->withViewerAndEmbedUrls([
			'is_pad' => true,
			'is_pad_mime' => $meta->isPadMime,
			'file_id' => $meta->fileId,
			'name' => $meta->name,
			'path' => $meta->path,
			'access_mode' => $meta->accessMode,
			'is_external' => $meta->isExternal,
			'pad_id' => $meta->padId,
			'pad_url' => $meta->padUrl(),
			'public_open_url' => $meta->publicOpenUrl(),
		]);
	}

	/** @return array<string,mixed> */
	public function resolveResponse(PadResolution $resolution): array {
		if (!$resolution->isPad) {
			$payload = ['is_pad' => false];
			if ($resolution->fileId !== null) {
				$payload['file_id'] = $resolution->fileId;
			}
			if ($resolution->path !== null) {
				$payload['path'] = $resolution->path;
			}
			return $payload;
		}
		return $this->withViewerUrl([
			'is_pad' => true,
			'is_pad_mime' => $resolution->isPadMime,
			'file_id' => $resolution->fileId
				?? throw new \LogicException('PadResolution::fileId must be set when isPad is true.'),
			'path' => $resolution->path
				?? throw new \LogicException('PadResolution::path must be set when isPad is true.'),
			'access_mode' => $resolution->accessMode,
			'is_external' => $resolution->isExternal,
			'public_open_url' => $resolution->publicOpenUrl(),
		]);
	}

	/** @return array<string,mixed> */
	public function originalLookupResponse(PadOriginalLookup $lookup): array {
		if (!$lookup->found) {
			return ['found' => false];
		}
		return $this->withViewerAndEmbedUrls([
			'found' => true,
			'file_id' => $lookup->fileId
				?? throw new \LogicException('PadOriginalLookup::fileId must be set when found is true.'),
			'path' => $lookup->path
				?? throw new \LogicException('PadOriginalLookup::path must be set when found is true.'),
		]);
	}

	/** @return array<string,mixed> */
	public function syncStatusResponse(PadSyncStatus $status): array {
		$payload = ['status' => $status->status];
		// Always present: null says the state is unavailable (a pad on another
		// server), not out of sync.
		$payload['in_sync'] = $status->inSync;
		if ($status->snapshotRev !== null) {
			$payload['snapshot_rev'] = $status->snapshotRev;
		}
		if ($status->currentRev !== null) {
			$payload['current_rev'] = $status->currentRev;
		}
		if ($status->reason !== null) {
			$payload['reason'] = $status->reason;
		}
		return $payload;
	}

	/** @return array<string,mixed> */
	public function syncResponse(PadSyncResult $result): array {
		$payload = [
			'status' => $result->status,
			'file_id' => $result->fileId,
			'pad_id' => $result->padId,
			'external' => $result->external,
			'forced' => $result->forced,
		];
		if ($result->snapshotRev !== null) {
			$payload['snapshot_rev'] = $result->snapshotRev;
		}
		if ($result->currentRev !== null) {
			$payload['current_rev'] = $result->currentRev;
		}
		if ($result->lockRetries !== null) {
			$payload['lock_retries'] = $result->lockRetries;
		}
		if ($result->retryable) {
			$payload['retryable'] = true;
		}
		return $payload;
	}

	/** @return array<string,mixed> */
	public function initializationResponse(PadInitializationResult $result): array {
		return [
			'status' => $result->status,
			'file' => $result->file,
			'file_id' => $result->fileId,
			'pad_id' => $result->padId,
			'access_mode' => $result->accessMode,
		];
	}

	/**
	 * The answer to an open. A protected pad's session cookie goes out
	 * through $cookies, beside Nextcloud's own, and only once the answer
	 * stands: one that could not be built leaves no session behind in the
	 * browser.
	 */
	public function openResponse(PadOpenTarget $target, CookieHeaders $cookies): DataResponse {
		// Both sync URLs follow the endpoints' file and permission checks.
		$maySync = $target->mayWrite && PadFileType::isPad($target->file);
		$payload = [
			'file' => $target->file,
			'file_id' => $target->fileId,
			'pad_id' => $target->answeredPadId(),
			'access_mode' => $target->accessMode,
			'pad_url' => $target->padUrl(),
			'is_external' => $target->isExternal,
			'is_readonly_view' => $target->isReadOnlyView,
			'original_pad_url' => $target->originalPadUrl(),
			'url' => $target->url(),
			// Only where a surface of ours draws the pad itself: the
			// read-only view, and an external pad, which no frame shows. An
			// editable protected pad is Etherpad's own page and has no use
			// for it.
			'content_url' => ($target->isReadOnlyView || $target->isExternal)
				? $this->urlGenerator->linkToRoute('etherpad_nextcloud.padSession.contentById', ['fileId' => $target->fileId])
				: '',
			'sync_url' => $maySync
				? $this->urlGenerator->linkToRoute('etherpad_nextcloud.padLifecycle.syncById', ['fileId' => $target->fileId])
				: '',
			'sync_status_url' => $maySync
				? $this->urlGenerator->linkToRoute('etherpad_nextcloud.padLifecycle.syncStatusById', ['fileId' => $target->fileId])
				: '',
			'sync_interval_seconds' => $this->appConfigService->getSyncIntervalSeconds(),
		];

		$response = new DataResponse($payload);
		$cookies->add($target->cookieHeader());
		return $response;
	}

	/**
	 * A read-only view's content, checked per reader and so never cached.
	 * `from_file` marks what the file saved, with a `notice` for the
	 * reader.
	 */
	public function padContentResponse(LivePadHtml $content): DataResponse {
		$payload = [
			'html' => $content->html(),
			'is_empty' => $content->isEmpty,
			'from_file' => $content->fromFile,
		];
		if ($content->fromFile) {
			// TRANSLATORS: Above a pad's content, for a file shared from
			// another Nextcloud, alone or in a folder. This one shows what the
			// .pad file saved of its pad, which may be older.
			$payload['notice'] = $this->l10n->t('This file is shared from another Nextcloud. This is its pad\'s content as last saved in the file.');
			$payload['retryable'] = $content->retryable;
		}
		$response = new DataResponse($payload);
		$response->addHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private');
		$response->addHeader('Pragma', 'no-cache');

		return $response;
	}

	/** The signed-in sentence for a binding error. */
	public function bindingErrorMessage(BindingException $e): string {
		if ($e instanceof MissingBindingException) {
			return $this->l10n->t('This .pad file has no matching pad in this Nextcloud.');
		}
		if ($e instanceof PadLostException) {
			return $this->l10n->t('This pad is no longer on the Etherpad server. A new pad can be made from the content saved in this file.');
		}
		// A row naming another pad or access mode than the file - or, once,
		// a row another request made at the same moment. What went wrong is
		// for the log, not the reader.
		return $this->l10n->t('This .pad file and its pad could not be matched. Try again, or contact your administrator if it keeps happening.');
	}

	private function buildEmbedUrl(int $fileId): string {
		return $this->urlGenerator->linkToRoute('etherpad_nextcloud.embed.showById', ['fileId' => $fileId]);
	}
}
