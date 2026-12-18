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
 * saved. All go through the same sanitizer under the same size ceiling,
 * so the paths cannot drift apart.
 *
 * Callers settle *who may read the file*; what the file may point at is
 * settled here.
 */
class LivePadHtmlFetcher {
	/**
	 * Reasons not to read a pad's server that the settings or its address
	 * give, so a later read meets them again. Any other failure, of the
	 * network or the server, may be gone by then.
	 */
	private const LASTING_REASONS = [
		ExternalPadException::DISABLED,
		ExternalPadException::NOT_ALLOWED,
		ExternalPadException::LOCAL_ADDRESS,
		ExternalPadException::NO_CURL,
		ExternalPadException::INVALID_URL,
		ExternalPadException::CREDENTIALS_IN_URL,
		ExternalPadException::NOT_A_PAD_URL,
		ExternalPadException::NOT_PUBLIC,
		ExternalPadException::NO_URL,
	];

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
			return $this->fetchForFederatedPad($pad);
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
	 * protected one from what the file saved. An export over the size limit
	 * fails.
	 */
	private function fetchForFederatedPad(ParsedPadFile $pad): LivePadHtml {
		if ($pad->accessMode === BindingService::ACCESS_PUBLIC) {
			try {
				return $this->toPayload($this->externalPadExportFetcher->fetchExternalPublicPadHtml($pad->externalPadUrl()));
			} catch (ExternalPadException $e) {
				// Expected where the external pads' settings leave its server
				// out, so only noted.
				$this->logger->info('Showed a pad of the sharing Nextcloud as saved in its file: its server was not read.', [
					'app' => 'etherpad_nextcloud',
					...SafeError::context($e),
				]);
				return $this->toPayload($this->savedHtml($pad), fromFile: true, retryable: !in_array($e->reason(), self::LASTING_REASONS, true));
			}
		}
		return $this->toPayload($this->savedHtml($pad), fromFile: true);
	}

	/**
	 * What the file saved, held to the preview size limit; a snapshot
	 * without HTML shows its text, escaped.
	 *
	 * @throws EtherpadTooLargeException
	 */
	private function savedHtml(ParsedPadFile $pad): string {
		['text' => $text, 'html' => $html] = $this->padFileService->getSnapshotPartsFromBody($pad->body());
		if (trim($html) === '') {
			$html = '<pre>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
		}
		if (strlen($html) > EtherpadClient::PREVIEW_MAX_BYTES) {
			throw new EtherpadTooLargeException('The pad as its file saved it exceeds ' . EtherpadClient::PREVIEW_MAX_BYTES . ' bytes.');
		}
		return $html;
	}

	private function toPayload(string $html, bool $fromFile = false, bool $retryable = false): LivePadHtml {
		$sanitized = $this->htmlSanitizer->sanitize($html);
		// Etherpad pads out empty lines with `&nbsp;`, so a plain trim
		// would call a blank pad non-empty. Whitespace is whitespace here,
		// whichever way it is written.
		$textOnly = html_entity_decode(strip_tags($sanitized), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$textOnly = (string)preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $textOnly);

		return new LivePadHtml($sanitized, $textOnly === '', $fromFile, $retryable);
	}
}
