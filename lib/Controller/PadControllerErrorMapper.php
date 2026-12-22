<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Controller;

use OCA\EtherpadNextcloud\Exception\BindingException;
use OCA\EtherpadNextcloud\Exception\ControllerBadRequestException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadKeyRejectedException;
use OCA\EtherpadNextcloud\Exception\EtherpadRefusedException;
use OCA\EtherpadNextcloud\Exception\EtherpadTooLargeException;
use OCA\EtherpadNextcloud\Exception\ExternalPadException;
use OCA\EtherpadNextcloud\Exception\ExternalPadHttpErrorException;
use OCA\EtherpadNextcloud\Exception\InvalidPadNameException;
use OCA\EtherpadNextcloud\Exception\LegacyPadCollisionException;
use OCA\EtherpadNextcloud\Exception\LegacyPadNotFoundException;
use OCA\EtherpadNextcloud\Exception\LegacyProtectedImportDisabledException;
use OCA\EtherpadNextcloud\Exception\MissingFrontmatterException;
use OCA\EtherpadNextcloud\Exception\NotAPadFileException;
use OCA\EtherpadNextcloud\Exception\PadAlreadyHasBindingException;
use OCA\EtherpadNextcloud\Exception\PadFileAlreadyExistsException;
use OCA\EtherpadNextcloud\Exception\PadFileChangedException;
use OCA\EtherpadNextcloud\Exception\PadFileFormatException;
use OCA\EtherpadNextcloud\Exception\PadFileNotWritableException;
use OCA\EtherpadNextcloud\Exception\PadOnFederatedShareException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderNotFoundException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderNotWritableException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderOnFederatedShareException;
use OCA\EtherpadNextcloud\Exception\PadTypeDisabledException;
use OCA\EtherpadNextcloud\Exception\UnauthorizedRequestException;
use OCA\EtherpadNextcloud\Service\ApiErrorLog;
use OCA\EtherpadNextcloud\Service\PadResponseService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\Lock\LockedException;

/**
 * Maps what the signed-in pad API throws to the response a client gets.
 *
 * The sentence is this mapper's own, translated; an exception's message is
 * for the log. Two pass their message on as worded where they are thrown:
 * a controller's own refusal of a parameter, in English (docs/i18n.md),
 * and a refused name, translated. A pad on another server that cannot be
 * linked or read is told by the reason it carries, in a sentence of this
 * mapper's. The `code` and `retryable` come from ApiErrorCode.
 *
 * An endpoint passes wording only where it means something else by the
 * same exception. Every error answered is reported once through
 * ApiErrorLog, which picks the level; anything unforeseen under the
 * endpoint's `failure` line where it has one. It names the request's file
 * (`context`, which runForUser() fills in).
 *
 * The wording an endpoint may override is named once, here, and imported by
 * everything that passes it along: a caller typing it as a plain array hands
 * DataResponse an int where it takes the set of valid HTTP codes.
 *
 * @psalm-type ErrorWording = array{
 *   invalid_argument?: string,
 *   not_found?: string,
 *   binding_message?: string,
 *   binding_status?: 400|403|404|409|500,
 *   generic?: string,
 *   failure?: string,
 *   context?: array<string, int|string>
 * }
 */
class PadControllerErrorMapper {
	public function __construct(
		private PadResponseService $padResponses,
		private IL10N $l10n,
		private ApiErrorLog $errorLog,
	) {
	}

	/**
	 * @param callable(): mixed $action
	 * @param callable(mixed): DataResponse $success
	 * @param ErrorWording $options
	 */
	public function run(callable $action, callable $success, array $options = []): DataResponse {
		try {
			return $success($action());
		} catch (UnauthorizedRequestException $e) {
			return $this->answer($options, $e, ['message' => $this->l10n->t('Authentication required.')], Http::STATUS_UNAUTHORIZED);
		} catch (ControllerBadRequestException $e) {
			// Which parameter, worded where it was refused.
			return $this->answer($options, $e, [
				'message' => $e->getMessage() !== '' ? $e->getMessage() : $this->l10n->t('Invalid input.'),
			], Http::STATUS_BAD_REQUEST);
		} catch (InvalidPadNameException $e) {
			// Nextcloud said which rule the name broke, and that sentence is
			// worth more to the user than "Invalid pad name".
			return $this->answer($options, $e, ['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotAPadFileException $e) {
			return $this->answer($options, $e, ['message' => $this->l10n->t('Selected file is not a .pad file.')], Http::STATUS_BAD_REQUEST);
		} catch (\InvalidArgumentException $e) {
			return $this->answer($options, $e, [
				'message' => $options['invalid_argument'] ?? $this->l10n->t('Invalid file path.'),
			], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return $this->answer($options, $e, [
				'message' => $options['not_found'] ?? $this->l10n->t('.pad file not found.'),
			], Http::STATUS_NOT_FOUND);
		} catch (LockedException $e) {
			return $this->answer($options, $e, [
				'message' => $this->l10n->t('Pad file is temporarily locked. Please retry.'),
			], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (PadFileChangedException $e) {
			// Creating and initialising a file both throw it; trying again
			// is right for both.
			return $this->answer($options, $e, [
				'message' => $this->l10n->t('The file changed while its pad was being set up. Try again.'),
			], Http::STATUS_CONFLICT);
		} catch (PadFileAlreadyExistsException $e) {
			return $this->answer($options, $e, ['message' => $this->l10n->t('A file with this name already exists.')], Http::STATUS_CONFLICT);
		} catch (PadParentFolderOnFederatedShareException $e) {
			// TRANSLATORS: Answer to creating a pad in a folder shared from
			// another Nextcloud. That Nextcloud makes the pads of its files.
			return $this->answer($options, $e, ['message' => $this->l10n->t('This folder is shared from another Nextcloud, which makes its pads. Create the pad there.')], Http::STATUS_CONFLICT);
		} catch (PadOnFederatedShareException $e) {
			// TRANSLATORS: Answer to setting up, restoring or syncing a pad
			// for a file shared from another Nextcloud, alone or in a folder.
			// That Nextcloud makes and keeps the pads of its files.
			return $this->answer($options, $e, ['message' => $this->l10n->t('This file is shared from another Nextcloud, which keeps its pad. Open the file there.')], Http::STATUS_CONFLICT);
		} catch (PadAlreadyHasBindingException $e) {
			return $this->answer($options, $e, ['message' => $this->l10n->t('This .pad file is already linked to a pad.')], Http::STATUS_CONFLICT);
		} catch (PadParentFolderNotFoundException $e) {
			return $this->answer($options, $e, ['message' => $this->l10n->t('Cannot find the selected parent folder.')], Http::STATUS_NOT_FOUND);
		} catch (PadParentFolderNotWritableException $e) {
			return $this->answer($options, $e, ['message' => $this->l10n->t('Selected parent folder is not writable.')], Http::STATUS_FORBIDDEN);
		} catch (PadFileNotWritableException $e) {
			return $this->answer($options, $e, ['message' => $this->l10n->t('Only someone who may edit this .pad file can do that.')], Http::STATUS_FORBIDDEN);
		} catch (PadTypeDisabledException $e) {
			$payload = ['message' => $this->l10n->t('This pad type is disabled on this instance.')];
			if ($e->getAccessMode() !== '') {
				$payload['access_mode'] = $e->getAccessMode();
			}
			return $this->answer($options, $e, $payload, Http::STATUS_FORBIDDEN);
		} catch (BindingException $e) {
			$status = $options['binding_status'] ?? Http::STATUS_BAD_REQUEST;
			if (isset($options['binding_message'])) {
				// The caller's wording for its own conflict. No code of ours goes
				// with a message that is not ours, but the error is reported
				// like any other.
				$this->errorLog->report($e, $options['context'] ?? []);
				return new DataResponse(['message' => $options['binding_message']], $status);
			}
			return $this->answer($options, $e, ['message' => $this->padResponses->bindingErrorMessage($e)], $status);
		} catch (LegacyProtectedImportDisabledException $e) {
			// 403, not 409: nothing conflicts, the instance does not offer
			// this import at all.
			return $this->answer($options, $e, [
				// TRANSLATORS: Ownpad is the name of another Nextcloud app;
				// keep it.
				'message' => $this->l10n->t('This file is a legacy Ownpad link to a protected pad, and importing those is disabled on this server. Please contact your administrator.'),
			], Http::STATUS_FORBIDDEN);
		} catch (LegacyPadCollisionException $e) {
			// 409, not 403: the conflict is with the *other* file's binding,
			// not access denied to the file being opened.
			return $this->answer($options, $e, [
				'message' => $this->l10n->t('This pad is already linked to another file you do not have access to.'),
			], Http::STATUS_CONFLICT);
		} catch (EtherpadTooLargeException $e) {
			// The pad is fine and still editable; only this preview refuses
			// to read that much of it.
			return $this->answer($options, $e, [
				'message' => $this->l10n->t('This pad is too large to show here. Open it in Etherpad instead.'),
			], Http::STATUS_BAD_REQUEST);
		} catch (MissingFrontmatterException $e) {
			// The one .pad problem the clients act on rather than report, by
			// its code: they initialise the file and retry.
			return $this->answer($options, $e, ['message' => $this->l10n->t('This .pad file has no pad metadata yet.')], Http::STATUS_BAD_REQUEST);
		} catch (LegacyPadNotFoundException $e) {
			// The file is well-formed; the pad it names cannot be linked.
			return $this->answer($options, $e, ['message' => $this->l10n->t('This .pad file names a pad that cannot be linked to it.')], Http::STATUS_BAD_REQUEST);
		} catch (PadFileFormatException $e) {
			return $this->answer($options, $e, ['message' => $this->l10n->t('The selected .pad file has an invalid format.')], Http::STATUS_BAD_REQUEST);
		} catch (EtherpadRefusedException $e) {
			// Etherpad answered. A pad or parameter it refuses stays refused,
			// and its own internal error is answered the same: no retry.
			return $this->answer($options, $e, ['message' => $this->l10n->t('Etherpad refused the request. Please contact your administrator.')], Http::STATUS_BAD_REQUEST);
		} catch (ExternalPadException $e) {
			// What was wrong with the link to another server, or with that
			// server, in the user's language. Mostly the user's to mend; the
			// few this admin mends say so.
			return $this->answer($options, $e, ['message' => $this->whyAnExternalPadFailed($e)], Http::STATUS_BAD_REQUEST);
		} catch (EtherpadKeyRejectedException $e) {
			// Retryable like an outage (see the exception); only an admin
			// can fix the key, so the sentence says whom to ask.
			return $this->answer($options, $e, ['message' => $this->l10n->t('Etherpad refused the request. Please contact your administrator.')], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (EtherpadClientException $e) {
			// Not reachable, or no proper answer: the same request may work
			// once Etherpad is back.
			return $this->answer($options, $e, ['message' => $this->l10n->t('Etherpad cannot be reached right now. Try again later.')], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (\Throwable $e) {
			$this->errorLog->report($e, $options['context'] ?? [], $options['failure'] ?? 'Unhandled pad controller error');
			return new DataResponse([
				'message' => $options['generic'] ?? $this->l10n->t('Request failed.'),
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * What was wrong with a pad on another server, as the user reads it:
	 * one sentence for each reason the exception carries. Its message is
	 * the log's, with what the other server said.
	 */
	private function whyAnExternalPadFailed(ExternalPadException $e): string {
		return match ($e->reason()) {
			ExternalPadException::INVALID_URL => $this->l10n->t('The link to the pad on another server is not a valid https address.'),
			ExternalPadException::CREDENTIALS_IN_URL => $this->l10n->t('The link to the pad on another server must not contain a user name or password.'),
			// TRANSLATORS: /p/ is part of the address of a pad; keep it.
			ExternalPadException::NOT_A_PAD_URL => $this->l10n->t('The link to the pad on another server must end in /p/ and the name of the pad.'),
			ExternalPadException::NOT_PUBLIC => $this->l10n->t('Only public pads on another server can be linked.'),
			ExternalPadException::NO_URL => $this->l10n->t('This .pad file names a pad on another server but has no valid link to it.'),
			ExternalPadException::DISABLED => $this->l10n->t('Pads on other servers are switched off on this Nextcloud.'),
			ExternalPadException::NOT_ALLOWED => $this->l10n->t('This Nextcloud may not link to pads on that server. Your administrator can add it to the allowed servers.'),
			ExternalPadException::LOCAL_ADDRESS => $this->l10n->t('That server is on a local or private network, which this Nextcloud does not link to.'),
			ExternalPadException::UNRESOLVED => $this->l10n->t('The server of the pad could not be found.'),
			ExternalPadException::NO_CURL => $this->l10n->t('This Nextcloud cannot read pads on other servers: the PHP cURL extension is missing. Please contact your administrator.'),
			ExternalPadException::UNREACHABLE => $this->l10n->t('The server of the pad could not be reached. Try again later.'),
			ExternalPadException::UNTRUSTED_CERTIFICATE => $this->l10n->t('The server of the pad has no certificate this Nextcloud trusts.'),
			ExternalPadException::REDIRECTED => $this->l10n->t('The server of the pad sent the request on elsewhere, usually to a sign-in page. Only pads that can be read without signing in can be linked.'),
			// TRANSLATORS: {status} is the HTTP status code, such as 502.
			ExternalPadException::HTTP_ERROR => str_replace('{status}', $e instanceof ExternalPadHttpErrorException ? (string)$e->httpStatus() : '', $this->l10n->t('The server of the pad answered with an error ({status}).')),
			ExternalPadException::NOT_FOUND => $this->l10n->t('The pad was not found on the other server, or it cannot be exported there.'),
			ExternalPadException::UNEXPECTED_ANSWER => $this->l10n->t('The server of the pad did not answer with the content of the pad.'),
		};
	}

	/**
	 * The answer to an error the mapper knows, reported once.
	 *
	 * @param ErrorWording $options
	 * @param array<string,mixed> $payload
	 * @param Http::STATUS_* $status
	 */
	private function answer(array $options, \Throwable $e, array $payload, int $status): DataResponse {
		$this->errorLog->report($e, $options['context'] ?? []);
		return new DataResponse(ApiErrorCode::addTo($payload, $e), $status);
	}
}
