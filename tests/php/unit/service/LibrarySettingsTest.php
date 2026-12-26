<?php declare(strict_types=1);

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 */

namespace OCA\Music\Service;

use OCA\Music\AppFramework\Core\Logger;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LibrarySettingsTest extends TestCase {
	/** @var IConfig&MockObject */
	private MockObject $configManager;
	/** @var Folder&MockObject */
	private MockObject $userFolder;
	/** @var Logger&MockObject */
	private MockObject $logger;
	private LibrarySettings $librarySettings;
	private string $appName = 'music';
	private string $userId = 'ncuser';
	/** @var array<string, string> */
	private array $userValues = [];

	protected function setUp() : void {
		$this->configManager = $this->createMock(IConfig::class);
		$this->configManager->method('getUserValue')
			->willReturnCallback(function ($userId, $appName, $key, $default = '') {
				return ($userId === $this->userId && $appName === $this->appName && \array_key_exists($key, $this->userValues))
					? $this->userValues[$key]
					: $default;
			});

		$this->userFolder = $this->createMock(Folder::class);
		$this->userFolder->method('getPath')->willReturn('/ncuser/files');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with($this->userId)->willReturn($this->userFolder);

		$this->logger = $this->createMock(Logger::class);

		$this->librarySettings = new LibrarySettings($this->appName, $this->configManager, $rootFolder, $this->logger);
	}

	public function testPathBelongsCheckWorksWhenMusicFolderUnresolvable() : void {
		$this->userValues = ['path' => '/Shared/Music/'];
		$this->userFolder->method('get')
			->willThrowException(new NotFoundException('/Shared/Music/ not found'));

		$this->logger->expects($this->never())->method('warning');

		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Talk/photo.jpg', $this->userId));
		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/a/b.mp3', $this->userId));
	}

	public function testMusicFolderItselfBelongs() : void {
		$this->userValues = ['path' => '/Shared/Music/'];

		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music', $this->userId));
	}

	public function testSiblingFolderDoesNotBelong() : void {
		$this->userValues = ['path' => '/Shared/Music/'];

		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Other/b.mp3', $this->userId));
	}

	public function testFolderWithCommonPrefixDoesNotBelong() : void {
		$this->userValues = ['path' => '/Shared/Music/'];

		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Musical/b.mp3', $this->userId));
	}

	public function testOtherUsersPathDoesNotBelong() : void {
		$this->userValues = ['path' => '/Shared/Music/'];

		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/otheruser/files/Shared/Music/b.mp3', $this->userId));
	}

	public function testDefaultPathCoversWholeUserFolder() : void {
		$this->userValues = [];

		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/song.mp3', $this->userId));
		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/x/y.flac', $this->userId));
	}

	public function testExcludedPathIsNotBelonging() : void {
		$this->userValues = ['path' => '/Shared/Music/', 'excluded_paths' => '["/Shared/Music/Excluded"]'];

		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/Excluded/song.mp3', $this->userId));
		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/Included/song.mp3', $this->userId));
	}

	public function testRelativeExcludedPathIsNotBelonging() : void {
		$this->userValues = ['path' => '/Shared/Music/', 'excluded_paths' => '["Excluded"]'];

		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/Excluded/song.mp3', $this->userId));
		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/Included/song.mp3', $this->userId));
	}

	public function testExcludedPathWithWildcardsIsNotBelonging() : void {
		$this->userValues = [
			'path' => '/Shared/Music/',
			'excluded_paths' => '["/Shared/Music/?xcluded", "*/sub1/sub2", "/Shared/**/ExcludedAnywhere"]'
		];

		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/Excluded/song.mp3', $this->userId));
		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/Eexcluded/song.mp3', $this->userId));

		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/sub0/sub1/sub2/song.mp3', $this->userId));
		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/sub1/sub2/song.mp3', $this->userId));

		$this->assertTrue($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/sub1/sub2/sub3/sub4/song.mp3', $this->userId));
		$this->assertFalse($this->librarySettings->pathBelongsToMusicLibrary('/ncuser/files/Shared/Music/sub1/ExcludedAnywhere/sub3/sub4/song.mp3', $this->userId));
	}
}
