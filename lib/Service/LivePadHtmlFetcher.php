<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\Exception\EtherpadTooLargeException;
use OCA\EtherpadNextcloud\Exception\ExternalPadException;
use OCA\EtherpadNextcloud\Util\FederatedShare;
use OCA\EtherpadNextcloud\Util\SafeError;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;

/**
 * Loads a pad's content for the read-only views.
 *
 * Own pads come over the configured API, foreign ones over their public
 * export, and a pad another Nextcloud keeps may come from what its file
 * saved. All go through the same sanitizer under the same limits,
 * so the paths cannot drift apart.
 *
 * Callers settle *who may read the file*; what the file may point at is
 * settled here.
 */
class LivePadHtmlFetcher {
	public function __construct(
		private EtherpadClient $etherpadClient,
		private ExternalPadExportFetcher $externalPadExportFetcher,
		private SnapshotHtmlSanitizer $htmlSanitizer,
		private BindingService $bindingService,
		private PadFileService $padFileService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The content of the pad this `.pad` file names.
	 *
	 * The binding check lives here, not at each call site: it is what stops
	 * an edited `.pad` file from pointing this app's API key at somebody
	 * else's pad, and the signed-in and public paths must not be able to
	 * disagree about it, nor about a pad another Nextcloud keeps.
	 */
	public function fetchForPadFile(ParsedPadFile $pad, Node $node, int $fileId): LivePadHtml {
		if (FederatedShare::keepsPad($node, $pad)) {
			return $this->fetchForFederatedPad($pad, $fileId);
		}
		$this->bindingService->assertTextMatchesRow($fileId, $pad->padId, $pad->accessMode, $pad->isExternal);

		if ($pad->isExternal) {
			return $this->toPayload($this->externalPadExportFetcher->fetchExternalPublicPadHtml($pad->externalPadUrl()));
		}

		return $this->toPayload($this->etherpadClient->getHTMLForPreview($pad->padId));
	}

	/**
	 * A pad of the Nextcloud the file is shared from (FederatedShare), never
	 * read with this instance's API key: a public one over its export,
	 * falling back to what the file saved on an ExternalPadException; a
	 * protected one from what the file saved. An export over one of the
	 * limits fails.
	 */
	private function fetchForFederatedPad(ParsedPadFile $pad, int $fileId): LivePadHtml {
		if ($pad->accessMode === BindingService::ACCESS_PUBLIC) {
			try {
				return $this->toPayload($this->externalPadExportFetcher->fetchExternalPublicPadHtml($pad->externalPadUrl()));
			} catch (ExternalPadException $e) {
				// Expected where the external pads' settings leave its server
				// out, so only noted.
				$this->logger->info('Showed a pad of the sharing Nextcloud as saved in its file: its server was not read.', [
					'app' => 'etherpad_nextcloud',
					'fileId' => $fileId,
					...SafeError::context($e),
				]);
				return $this->saved($pad, retryable: $e->mayWorkLater());
			}
		}
		return $this->saved($pad);
	}

	/**
	 * What the file saved, held to the same limits as a pad read live: its
	 * HTML or, without any or with HTML over a limit, its text, escaped.
	 *
	 * @throws EtherpadTooLargeException where that text is over a limit, or blank beside HTML that is
	 */
	private function saved(ParsedPadFile $pad, bool $retryable = false): LivePadHtml {
		['text' => $text, 'html' => $html] = $this->padFileService->getSnapshotPartsFromBody($pad->body());
		$tooLarge = null;
		if (trim($html) !== '') {
			try {
				return $this->toPayload($html, fromFile: true, retryable: $retryable);
			} catch (EtherpadTooLargeException $tooLarge) {
				// The text may fit where the HTML is too large.
			}
		}
		// Measured before escaping too, which can make it several times
		// longer.
		if (strlen($text) > EtherpadClient::PREVIEW_MAX_BYTES) {
			throw new EtherpadTooLargeException('The text the file saved exceeds ' . EtherpadClient::PREVIEW_MAX_BYTES . ' bytes.');
		}
		$escaped = '<pre>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
		$payload = $this->toPayload($escaped, fromFile: true, retryable: $retryable);
		// Without a text to show, the file would pass for an empty pad.
		if ($tooLarge !== null && $payload->isEmpty) {
			throw $tooLarge;
		}
		return $payload;
	}

	/** @throws EtherpadTooLargeException */
	private function toPayload(string $html, bool $fromFile = false, bool $retryable = false): LivePadHtml {
		$sanitized = $this->htmlSanitizer->sanitize($html)
			?? throw new EtherpadTooLargeException('The pad has too many tags and attributes, or exceeds ' . EtherpadClient::PREVIEW_MAX_BYTES . ' bytes as it is or once sanitized.');
		return new LivePadHtml($sanitized, !SnapshotHtmlSanitizer::showsText($sanitized), $fromFile, $retryable);
	}
}
