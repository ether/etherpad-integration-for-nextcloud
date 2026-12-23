<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Controller\ApiErrorCode;
use OCA\EtherpadNextcloud\Exception\BindingException;
use OCA\EtherpadNextcloud\Exception\BindingNotCreatedException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadRefusedException;
use OCA\EtherpadNextcloud\Exception\ExternalPadException;
use OCA\EtherpadNextcloud\Exception\ExternalPadHttpErrorException;
use OCA\EtherpadNextcloud\Exception\PadFileFormatException;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

class ApiErrorCodeTest extends TestCase {
	/**
	 * docs/api-reference.md lists the full set of codes, each with the
	 * exception it stands for. A code added, renamed or moved to another
	 * exception here and not there - or the other way round - fails.
	 */
	public function testTheApiReferenceListsExactlyTheseCodes(): void {
		$reference = (string)file_get_contents(__DIR__ . '/../../../docs/api-reference.md');
		preg_match_all('/^  - `([a-z_]+)` \(`([A-Za-z]+)`\)/m', $reference, $listed, PREG_SET_ORDER);

		$documented = [];
		foreach ($listed as [, $code, $exception]) {
			$documented[$code] = $exception;
		}
		$defined = [];
		foreach (ApiErrorCode::cases() as $code) {
			$class = $code->exceptionClass();
			$defined[$code->value] = substr($class, (int)strrpos($class, '\\') + 1);
		}
		ksort($documented);
		ksort($defined);

		$this->assertSame($defined, $documented);
	}

	/** Each code stands for its exception, and only that one: a parent type carries none. */
	public function testEachCodeStandsForItsException(): void {
		foreach (ApiErrorCode::cases() as $code) {
			$class = $code->exceptionClass();
			$this->assertSame($code, ApiErrorCode::of(new $class('')), $code->value);
		}
		foreach ([new BindingException('Binding pad ID mismatch.'), new PadFileFormatException('Invalid .pad file.'), new EtherpadClientException('Etherpad API request failed: getText'), new \RuntimeException('')] as $uncoded) {
			$this->assertNull(ApiErrorCode::of($uncoded), $uncoded::class);
		}
	}

	/**
	 * A payload gets the code; on a public share not the three whose action
	 * needs a signed-in user.
	 */
	public function testAPayloadGetsTheCodeAVisitorMayActOn(): void {
		$payload = ['message' => 'm'];
		foreach (ApiErrorCode::cases() as $code) {
			$class = $code->exceptionClass();
			$e = new $class('');
			$marked = ['message' => 'm', 'code' => $code->value];

			$this->assertSame($marked, ApiErrorCode::addTo($payload, $e), $code->value);
			$this->assertSame(
				in_array($code, [ApiErrorCode::MissingBinding, ApiErrorCode::PadMissing, ApiErrorCode::MissingFrontmatter], true) ? $payload : $marked,
				ApiErrorCode::addTo($payload, $e, onAPublicShare: true),
				$code->value . ' on a public share',
			);
		}
		$this->assertSame($payload, ApiErrorCode::addTo($payload, new \RuntimeException('')));
	}

	/** The one rule for whether the same request may work later, at its place: both mappers reach it through addTo(). */
	public function testSaysWhichFailuresMayPass(): void {
		$mayPass = [
			'a file locked for a moment' => new LockedException('Pad.pad'),
			'a row another request made first' => new BindingNotCreatedException('Could not create unique pad binding.'),
			"this instance's Etherpad not reachable" => new EtherpadClientException('Etherpad API request failed: createPad'),
			'a pad on another server that did not answer' => new ExternalPadException('m', ExternalPadException::UNREACHABLE),
			'a pad on another server answering 503' => new ExternalPadHttpErrorException('m', 503),
		];
		$stays = [
			'Etherpad refusing' => new EtherpadRefusedException('Etherpad API error (getHTML): padID does not exist'),
			'a pad on another server the settings leave out' => new ExternalPadException('m', ExternalPadException::NOT_ALLOWED),
			'a pad on another server answering 404' => new ExternalPadHttpErrorException('m', 404),
			'anything else' => new \RuntimeException(''),
		];
		foreach ($mayPass as $case => $e) {
			$this->assertTrue(ApiErrorCode::retryable($e), $case);
		}
		foreach ($stays as $case => $e) {
			$this->assertFalse(ApiErrorCode::retryable($e), $case);
		}
	}
}
