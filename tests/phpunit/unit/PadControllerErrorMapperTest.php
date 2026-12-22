<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Exception\BindingNotCreatedException;
use OCA\EtherpadNextcloud\Exception\BindingMismatchException;
use OCA\EtherpadNextcloud\Controller\PadControllerErrorMapper;
use OCA\EtherpadNextcloud\Exception\BindingException;
use OCA\EtherpadNextcloud\Exception\ControllerBadRequestException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadKeyRejectedException;
use OCA\EtherpadNextcloud\Exception\EtherpadRefusedException;
use OCA\EtherpadNextcloud\Exception\EtherpadTooLargeException;
use OCA\EtherpadNextcloud\Exception\ExternalPadException;
use OCA\EtherpadNextcloud\Exception\ExternalPadExportNotFoundException;
use OCA\EtherpadNextcloud\Exception\ExternalPadHttpErrorException;
use OCA\EtherpadNextcloud\Exception\InvalidPadNameException;
use OCA\EtherpadNextcloud\Exception\LegacyPadCollisionException;
use OCA\EtherpadNextcloud\Exception\LegacyPadNotFoundException;
use OCA\EtherpadNextcloud\Exception\LegacyProtectedImportDisabledException;
use OCA\EtherpadNextcloud\Exception\MissingBindingException;
use OCA\EtherpadNextcloud\Exception\PadLostException;
use OCA\EtherpadNextcloud\Exception\MissingFrontmatterException;
use OCA\EtherpadNextcloud\Exception\NotAPadFileException;
use OCA\EtherpadNextcloud\Exception\PadAlreadyHasBindingException;
use OCA\EtherpadNextcloud\Exception\PadOnFederatedShareException;
use OCA\EtherpadNextcloud\Exception\PadFileAlreadyExistsException;
use OCA\EtherpadNextcloud\Exception\PadFileChangedException;
use OCA\EtherpadNextcloud\Exception\PadFileFormatException;
use OCA\EtherpadNextcloud\Exception\PadFileNotWritableException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderNotFoundException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderNotWritableException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderOnFederatedShareException;
use OCA\EtherpadNextcloud\Exception\PadTypeDisabledException;
use OCA\EtherpadNextcloud\Exception\UnauthorizedRequestException;
use OCA\EtherpadNextcloud\Exception\UnrecognisedPadContentException;
use OCA\EtherpadNextcloud\Service\AppConfigService;
use OCA\EtherpadNextcloud\Service\PadResponseService;
use OCA\EtherpadNextcloud\Tests\Support\BuildsErrorMappers;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PadControllerErrorMapperTest extends TestCase {
	use BuildsErrorMappers;

	/**
	 * @return iterable<string, array{\Throwable, int, string, array<string,mixed>}>
	 *   what a client gets: the status, the sentence before it is
	 *   translated, and the rest of the payload
	 */
	public static function answers(): iterable {
		yield 'not signed in' => [new UnauthorizedRequestException('internal wording'), Http::STATUS_UNAUTHORIZED, 'Authentication required.', []];
		yield 'not a pad' => [new NotAPadFileException('internal wording'), Http::STATUS_BAD_REQUEST, 'Selected file is not a .pad file.', []];
		// Most of them are: a path the controller or PathNormalizer refused.
		yield 'bad input' => [new \InvalidArgumentException('internal wording'), Http::STATUS_BAD_REQUEST, 'Invalid file path.', []];
		yield 'not found' => [new NotFoundException('internal wording'), Http::STATUS_NOT_FOUND, '.pad file not found.', []];
		yield 'locked' => [new LockedException('internal wording'), Http::STATUS_SERVICE_UNAVAILABLE, 'Pad file is temporarily locked. Please retry.', ['retryable' => true]];
		// Creating and initialising a file both throw it; trying again is
		// right for both, a new name only for the one.
		yield 'the file changed' => [new PadFileChangedException('internal wording'), Http::STATUS_CONFLICT, 'The file changed while its pad was being set up. Try again.', ['code' => 'pad_file_changed']];
		yield 'a file by that name' => [new PadFileAlreadyExistsException('internal wording'), Http::STATUS_CONFLICT, 'A file with this name already exists.', []];
		yield 'linked already' => [new PadAlreadyHasBindingException('internal wording'), Http::STATUS_CONFLICT, 'This .pad file is already linked to a pad.', []];
		// A host tells these from a name taken by the code.
		yield 'kept by another Nextcloud' => [new PadOnFederatedShareException('internal wording'), Http::STATUS_CONFLICT, 'This file is shared from another Nextcloud, which keeps its pad. Open the file there.', ['code' => 'on_federated_share']];
		yield 'a folder whose pads another Nextcloud makes' => [new PadParentFolderOnFederatedShareException('internal wording'), Http::STATUS_CONFLICT, 'This folder is shared from another Nextcloud, which makes its pads. Create the pad there.', ['code' => 'on_federated_share']];
		yield 'a folder not there' => [new PadParentFolderNotFoundException('internal wording'), Http::STATUS_NOT_FOUND, 'Cannot find the selected parent folder.', []];
		yield 'a folder not writable' => [new PadParentFolderNotWritableException('internal wording'), Http::STATUS_FORBIDDEN, 'Selected parent folder is not writable.', []];
		yield 'a file the user may not change' => [new PadFileNotWritableException('internal wording'), Http::STATUS_FORBIDDEN, 'Only someone who may edit this .pad file can do that.', []];
		yield 'a pad type switched off' => [new PadTypeDisabledException('protected'), Http::STATUS_FORBIDDEN, 'This pad type is disabled on this instance.', ['access_mode' => 'protected', 'code' => 'pad_type_disabled']];
		yield 'both pad types switched off' => [new PadTypeDisabledException(), Http::STATUS_FORBIDDEN, 'This pad type is disabled on this instance.', ['code' => 'pad_type_disabled']];
		// The recovery card hangs off the code.
		yield 'no pad' => [new MissingBindingException('internal wording'), Http::STATUS_BAD_REQUEST, 'This .pad file has no matching pad in this Nextcloud.', ['code' => 'missing_binding']];
		yield 'pad lost' => [new PadLostException('internal wording'), Http::STATUS_BAD_REQUEST, 'This pad is no longer on the Etherpad server. A new pad can be made from the content saved in this file.', ['code' => 'pad_missing']];
		// Not a dead end: a conflict worth trying again.
		// Or a row another request made at the same moment: trying again may do.
		yield 'a row naming another pad' => [new BindingException('Binding pad ID mismatch.'), Http::STATUS_BAD_REQUEST, 'This .pad file and its pad could not be matched. Try again, or contact your administrator if it keeps happening.', []];
		// Two initialisations at once: the next open finds the winner's pad.
		yield 'a row another request made first' => [new BindingNotCreatedException('Could not create unique pad binding.'), Http::STATUS_BAD_REQUEST, 'This .pad file and its pad could not be matched. Try again, or contact your administrator if it keeps happening.', ['retryable' => true]];
		yield 'a legacy import switched off' => [new LegacyProtectedImportDisabledException('internal wording'), Http::STATUS_FORBIDDEN, 'This file is a legacy Ownpad link to a protected pad, and importing those is disabled on this server. Please contact your administrator.', ['code' => 'legacy_protected_import_disabled']];
		yield 'a legacy pad missing from its group' => [new LegacyPadNotFoundException('internal wording'), Http::STATUS_BAD_REQUEST, 'This .pad file names a pad that cannot be linked to it.', []];
		yield 'a legacy pad bound elsewhere' => [new LegacyPadCollisionException('internal wording'), Http::STATUS_CONFLICT, 'This pad is already linked to another file you do not have access to.', ['code' => 'legacy_collision_no_access']];
		yield 'too large to show' => [new EtherpadTooLargeException('internal wording'), Http::STATUS_BAD_REQUEST, 'This pad is too large to show here. Open it in Etherpad instead.', ['code' => 'pad_too_large']];
		// The clients initialise the file and retry, by the code.
		yield 'no metadata' => [new MissingFrontmatterException('internal wording'), Http::STATUS_BAD_REQUEST, 'This .pad file has no pad metadata yet.', ['code' => 'missing_frontmatter']];
		yield 'another format problem' => [new PadFileFormatException('internal wording'), Http::STATUS_BAD_REQUEST, 'The selected .pad file has an invalid format.', []];
		yield 'content neither metadata nor a shortcut' => [new UnrecognisedPadContentException('internal wording'), Http::STATUS_BAD_REQUEST, 'The selected .pad file has an invalid format.', []];
		// Not reachable: the same request may work once it is back.
		yield 'Etherpad not reachable' => [new EtherpadClientException('Etherpad API request failed: createPad'), Http::STATUS_SERVICE_UNAVAILABLE, 'Etherpad cannot be reached right now. Try again later.', ['retryable' => true]];
		// Works again once an admin fixes the key, whom the sentence names.
		yield 'Etherpad rejecting the key' => [new EtherpadKeyRejectedException('Etherpad API error (createPad): no or wrong API Key'), Http::STATUS_SERVICE_UNAVAILABLE, 'Etherpad refused the request. Please contact your administrator.', ['retryable' => true]];
		// It answered, and trying again gives the same answer.
		yield 'Etherpad refusing' => [new EtherpadRefusedException('Etherpad API error (getHTML): padID does not exist'), Http::STATUS_BAD_REQUEST, 'Etherpad refused the request. Please contact your administrator.', []];
		yield 'anything else' => [new \RuntimeException('internal wording'), Http::STATUS_INTERNAL_SERVER_ERROR, 'Request failed.', []];
	}

	/**
	 * Every exception the mapper knows answers with its status, a sentence
	 * of the mapper's own, translated - the exception's message is for the
	 * log - and the code ApiErrorCode has for it.
	 *
	 * @param array<string,mixed> $rest
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('answers')]
	public function testEachExceptionAnswersWithATranslatedSentenceOfItsOwn(\Throwable $e, int $status, string $sentence, array $rest): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => '[de] ' . $text);

		$response = $this->buildMapper(l10n: $l10n)->run(static fn (): array => throw $e, static fn (array $result): DataResponse => new DataResponse($result));

		$this->assertSame(['message' => '[de] ' . $sentence, ...$rest], $response->getData());
		$this->assertSame($status, $response->getStatus());
	}

	/**
	 * A 503 of this app always says the same request may work later: the
	 * clients take a 502, 503 or 504 without `retryable` for a gateway
	 * answering in its place (docs/api-reference.md).
	 */
	public function testEveryServiceUnavailableAnswerIsRetryable(): void {
		$seen = 0;
		foreach (self::answers() as $case => [$e, $status]) {
			if ($status !== Http::STATUS_SERVICE_UNAVAILABLE) {
				continue;
			}
			$response = $this->buildMapper()->run(static fn (): array => throw $e, static fn (array $result): DataResponse => new DataResponse($result));
			$this->assertTrue($response->getData()['retryable'] ?? false, $case);
			$seen++;
		}
		$this->assertSame(3, $seen, 'a locked file, Etherpad not reachable and Etherpad rejecting the key');
	}

	/**
	 * Two pass their message on as worded where they are thrown: a
	 * controller's refusal of a parameter, in English, and a refused name,
	 * translated.
	 */
	public function testWhatItPassesOnReachesTheClientAsItWasThrown(): void {
		foreach ([
			'a parameter refused' => new ControllerBadRequestException('Invalid file ID.'),
			'a name refused' => new InvalidPadNameException('„COM1“ ist ein reservierter Name'),
		] as $case => $e) {
			$response = $this->buildMapper()->run(
				static fn (): array => throw $e,
				static fn (array $result): DataResponse => new DataResponse($result),
				// Its own sentence wins over the endpoint's word for bad input.
				['invalid_argument' => 'Invalid pad name.'],
			);

			$this->assertSame([Http::STATUS_BAD_REQUEST, ['message' => $e->getMessage()]], [$response->getStatus(), $response->getData()], $case);
		}
	}

	/**
	 * What was wrong with a link to a pad on another server is the user's
	 * only hint, and reaches them translated: the sentence of the reason
	 * the exception carries, the log keeping its English message with what
	 * the other server said. Every reason the exception declares is here -
	 * a new one without a sentence makes the match throw, and one here that
	 * is gone fails as well.
	 *
	 * Translated from the German catalogue: a sentence that does not go
	 * through t(), has no translation or is filled before it is translated
	 * comes back in English.
	 */
	public function testAPadOnAnotherServerIsExplainedByItsReason(): void {
		$expected = [
			ExternalPadException::INVALID_URL => 'The link to the pad on another server is not a valid https address.',
			ExternalPadException::CREDENTIALS_IN_URL => 'The link to the pad on another server must not contain a user name or password.',
			ExternalPadException::NOT_A_PAD_URL => 'The link to the pad on another server must end in /p/ and the name of the pad.',
			ExternalPadException::NOT_PUBLIC => 'Only public pads on another server can be linked.',
			ExternalPadException::NO_URL => 'This .pad file names a pad on another server but has no valid link to it.',
			ExternalPadException::DISABLED => 'Pads on other servers are switched off on this Nextcloud.',
			ExternalPadException::NOT_ALLOWED => 'This Nextcloud may not link to pads on that server. Your administrator can add it to the allowed servers.',
			ExternalPadException::LOCAL_ADDRESS => 'That server is on a local or private network, which this Nextcloud does not link to.',
			ExternalPadException::UNRESOLVED => 'The server of the pad could not be found.',
			ExternalPadException::NO_CURL => 'This Nextcloud cannot read pads on other servers: the PHP cURL extension is missing. Please contact your administrator.',
			ExternalPadException::UNREACHABLE => 'The server of the pad could not be reached. Try again later.',
			ExternalPadException::UNTRUSTED_CERTIFICATE => 'The server of the pad has no certificate this Nextcloud trusts.',
			ExternalPadException::REDIRECTED => 'The server of the pad sent the request on elsewhere, usually to a sign-in page. Only pads that can be read without signing in can be linked.',
			ExternalPadException::HTTP_ERROR => 'The server of the pad answered with an error ({status}).',
			ExternalPadException::NOT_FOUND => 'The pad was not found on the other server, or it cannot be exported there.',
			ExternalPadException::UNEXPECTED_ANSWER => 'The server of the pad did not answer with the content of the pad.',
		];
		$this->assertEqualsCanonicalizing(array_values((new \ReflectionClass(ExternalPadException::class))->getConstants()), array_keys($expected));

		/** @var array<string,string> $german */
		$german = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/l10n/de.json'), true, 512, JSON_THROW_ON_ERROR)['translations'];
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $german[$text] ?? $text);

		foreach ($expected as $reason => $sentence) {
			$this->assertArrayHasKey($sentence, $german, $reason);
			$e = match ($reason) {
				ExternalPadException::HTTP_ERROR => new ExternalPadHttpErrorException('internal wording', 502),
				ExternalPadException::NOT_FOUND => new ExternalPadExportNotFoundException('internal wording'),
				default => new ExternalPadException('internal wording', $reason),
			};
			$response = $this->buildMapper(l10n: $l10n)->run(
				static fn (): array => throw $e,
				static fn (array $result): DataResponse => new DataResponse($result),
			);

			$this->assertSame([Http::STATUS_BAD_REQUEST, str_replace('{status}', '502', $german[$sentence])], [$response->getStatus(), $response->getData()['message']], $reason);
			// What may pass: no answer, a name that did not resolve, and an
			// HTTP error by its status, a 502 here.
			$this->assertSame(
				in_array($reason, [ExternalPadException::UNREACHABLE, ExternalPadException::UNRESOLVED, ExternalPadException::HTTP_ERROR], true),
				$response->getData()['retryable'] ?? false,
				$reason,
			);
		}

		// Too many requests and a server error may pass; any other status stays.
		foreach ([403 => false, 429 => true, 499 => false, 500 => true, 503 => true] as $status => $retryable) {
			$e = new ExternalPadHttpErrorException('internal wording', $status);
			$response = $this->buildMapper(l10n: $l10n)->run(
				static fn (): array => throw $e,
				static fn (array $result): DataResponse => new DataResponse($result),
			);
			$this->assertSame($retryable, $response->getData()['retryable'] ?? false, (string)$status);
		}
	}

	/**
	 * An HTTP error is made with its status: the base exception refuses
	 * the reason without one, so no answer reads "an error ()".
	 */
	public function testAnHttpErrorComesWithItsStatus(): void {
		$this->assertSame([ExternalPadException::HTTP_ERROR, 503], [(new ExternalPadHttpErrorException('down', 503))->reason(), (new ExternalPadHttpErrorException('down', 503))->httpStatus()]);

		$this->expectException(\LogicException::class);
		new ExternalPadException('Public export HTTP error', ExternalPadException::HTTP_ERROR);
	}

	/** An endpoint's own word for what the same exception means there. */
	public function testAnEndpointsOwnWording(): void {
		$wording = ['invalid_argument' => 'Invalid pad name.', 'not_found' => 'Template file not found.', 'generic' => 'Could not create pad'];
		foreach ([
			'Invalid pad name.' => new \InvalidArgumentException('raw'),
			'Template file not found.' => new NotFoundException('missing'),
			'Could not create pad' => new \RuntimeException('Detailed failure.'),
		] as $sentence => $e) {
			$response = $this->buildMapper()->run(static fn (): array => throw $e, static fn (array $result): DataResponse => new DataResponse($result), $wording);

			$this->assertSame($sentence, $response->getData()['message']);
		}
	}

	/**
	 * A caller's own wording for its own conflict carries none of our codes:
	 * a code tells a client what the message means, and this message is
	 * not the one the code stands for.
	 */
	public function testACallersOwnWordingCarriesNoCodeOfOurs(): void {
		foreach ([new BindingException('duplicate'), new MissingBindingException('no binding'), new PadLostException('lost')] as $e) {
			$response = $this->buildMapper()->run(
				static fn(): array => throw $e,
				static fn(array $result): DataResponse => new DataResponse($result),
				['binding_message' => 'A file with this name already exists.', 'binding_status' => Http::STATUS_CONFLICT],
			);

			$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus(), $e::class);
			$this->assertSame(['message' => 'A file with this name already exists.'], $response->getData(), $e::class);
		}
	}

	/**
	 * This instance's Etherpad not reachable, or refusing, is a warning
	 * naming the request's file - whatever the endpoint's own line for its
	 * failures, which is for the unforeseen.
	 */
	public function testEtherpadNotReachableOrRefusingIsAWarningNamingTheFile(): void {
		foreach ([
			'Etherpad could not be reached while answering a request.' => new EtherpadClientException('Etherpad API request failed: getRevisionsCount'),
			'Etherpad refused a request.' => new EtherpadRefusedException('Etherpad API error (getRevisionsCount): padID does not exist'),
		] as $line => $e) {
			$logger = $this->createMock(LoggerInterface::class);
			$logger->expects($this->once())->method('warning')->with(
				$line,
				$this->callback(static fn (array $context): bool => $context['app'] === 'etherpad_nextcloud'
					&& $context['file'] === '/Notes.pad'
					&& $context['error'] === $e::class),
			);
			$logger->expects($this->never())->method('error');

			$this->buildMapper($logger)->run(
				static fn (): array => throw $e,
				static fn (array $result): DataResponse => new DataResponse($result),
				['failure' => 'Pad restore API failed', 'context' => ['file' => '/Notes.pad']],
			);
		}
	}

	/** A .pad and its row that do not match are data an admin has to mend: a warning naming the file. */
	public function testARowThatDoesNotMatchItsFileIsAWarning(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'A .pad file and its pad binding could not be matched.',
			$this->callback(static fn (array $context): bool => $context['fileId'] === 42 && $context['error_message'] === 'Binding pad ID mismatch.'),
		);

		$this->buildMapper($logger)->run(
			static fn (): array => throw new BindingMismatchException('Binding pad ID mismatch.'),
			static fn (array $result): DataResponse => new DataResponse($result),
			['context' => ['fileId' => 42]],
		);
	}

	/**
	 * Anything unforeseen is an error, under the endpoint's line where it
	 * has one and naming the request's file, the cause's class but not its
	 * text as an exception object.
	 */
	public function testAnUnforeseenFailureIsAnErrorUnderTheEndpointsLine(): void {
		foreach ([
			'Pad restore API failed' => ['failure' => 'Pad restore API failed', 'context' => ['file' => '/Notes.pad']],
			'Unhandled pad controller error' => ['context' => ['fileId' => 42]],
		] as $line => $options) {
			$logger = $this->createMock(LoggerInterface::class);
			$logger->expects($this->once())->method('error')->with(
				$line,
				$this->callback(static fn (array $context): bool => $context['app'] === 'etherpad_nextcloud'
					&& array_intersect_key($context, $options['context']) === $options['context']
					&& $context['error'] === \RuntimeException::class
					&& !isset($context['exception'])),
			);

			$response = $this->buildMapper($logger)->run(static fn (): array => throw new \RuntimeException('Detailed failure.'), static fn (array $result): DataResponse => new DataResponse($result), $options);

			$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		}
	}

	/**
	 * What the request itself got wrong, a pad on another server, a pad too
	 * large to show: a debug line with the reason the answer leaves out,
	 * nothing louder. An endpoint's own wording for its own conflict is still
	 * reported, once, as what it is: a row that could not be written.
	 */
	public function testARefusalIsADebugLineWithItsReason(): void {
		foreach ([
			new \OCA\EtherpadNextcloud\Exception\ExternalPadHttpErrorException('Public export HTTP error (500)', 500),
			new EtherpadTooLargeException('Pad export is larger than 5242880 bytes.'),
			new NotFoundException('missing'),
			new MissingBindingException('No binding exists for this file.'),
			new \InvalidArgumentException('Template is empty.'),
		] as $e) {
			$logger = $this->createMock(LoggerInterface::class);
			$logger->expects($this->once())->method('debug')->with('A request was refused.', $this->callback(static fn (array $context): bool => $context['error_message'] === $e->getMessage() && $context['fileId'] === 42));
			foreach (['warning', 'error', 'info'] as $louder) {
				$logger->expects($this->never())->method($louder);
			}

			$this->buildMapper($logger)->run(static fn (): array => throw $e, static fn (array $result): DataResponse => new DataResponse($result), ['context' => ['fileId' => 42]]);
		}

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('Could not create pad binding.', $this->anything());
		$response = $this->buildMapper($logger)->run(
			static fn (): array => throw new BindingNotCreatedException('Could not create unique pad binding.'),
			static fn (array $result): DataResponse => new DataResponse($result),
			['binding_message' => 'A file with this name already exists.', 'binding_status' => Http::STATUS_CONFLICT],
		);
		// A create's own wording: no code and no retryable of ours with it.
		$this->assertSame(['message' => 'A file with this name already exists.'], $response->getData());
	}

	private function buildMapper(?LoggerInterface $logger = null, ?IL10N $l10n = null): PadControllerErrorMapper {
		if ($l10n === null) {
			$l10n = $this->createMock(IL10N::class);
			$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => $text);
		}
		return $this->padErrorMapper(
			new PadResponseService($this->createMock(IURLGenerator::class), $this->createMock(AppConfigService::class), $l10n),
			$l10n,
			$logger,
		);
	}
}
