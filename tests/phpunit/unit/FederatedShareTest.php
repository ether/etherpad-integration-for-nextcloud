<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Exception\PadOnFederatedShareException;
use OCA\EtherpadNextcloud\Service\BindingService;
use OCA\EtherpadNextcloud\Service\ParsedPadFile;
use OCA\EtherpadNextcloud\Tests\Support\FederatedNodes;
use OCA\EtherpadNextcloud\Util\FederatedShare;
use OCP\Files\File;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\TestCase;

class FederatedShareTest extends TestCase {
	use FederatedNodes;

	public function testAFileOnAShareFromAnotherNextcloudIsHeldThere(): void {
		$file = $this->createMock(File::class);
		$this->putOnAFederatedShare($file);

		$this->assertTrue(FederatedShare::holds($file));
		$this->expectException(PadOnFederatedShareException::class);
		PadOnFederatedShareException::unlessHeldHere($file);
	}

	public function testAFileOnAnyOtherStorageIsHeldHere(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->expects($this->once())->method('instanceOfStorage')->with('OCA\Files_Sharing\External\Storage')->willReturn(false);
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);

		$this->assertFalse(FederatedShare::holds($file));
	}

	public function testAPadOnAnotherEtherpadServerIsNoNextcloudsToKeep(): void {
		$file = $this->createMock(File::class);
		$this->putOnAFederatedShare($file);
		$pad = static fn (bool $isExternal): ParsedPadFile => new ParsedPadFile(
			frontmatter: [],
			body: '',
			padId: $isExternal ? 'ext.abc' : 'abc',
			accessMode: BindingService::ACCESS_PUBLIC,
			padUrl: 'https://pads.other.example/p/abc',
			isExternal: $isExternal,
			snapshotRev: -1,
		);

		$this->assertTrue(FederatedShare::keepsPad($file));
		$this->assertTrue(FederatedShare::keepsPad($file, $pad(false)));
		$this->assertFalse(FederatedShare::keepsPad($file, $pad(true)));
		PadOnFederatedShareException::unlessHeldHere($file, $pad(true));
	}

	public function testRefusesNothingHeldHere(): void {
		$this->expectNotToPerformAssertions();
		PadOnFederatedShareException::unlessHeldHere($this->createMock(File::class));
	}
}
