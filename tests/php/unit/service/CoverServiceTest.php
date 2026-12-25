<?php declare(strict_types=1);

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 */

namespace OCA\Music\Service;

use OCA\Music\AppFramework\Core\Logger;
use OCA\Music\BusinessLayer\AlbumBusinessLayer;
use OCA\Music\Db\Album;
use OCA\Music\Db\Cache;
use OCA\Music\Db\Track;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class CoverServiceTest extends TestCase {
	private CoverService $covers;
	private Folder $folder;
	private ExtractorGetID3 $extractor;
	private AlbumBusinessLayer $albums;

	protected function setUp() : void {
		$this->folder = $this->createMock(Folder::class);
		$this->extractor = $this->createMock(ExtractorGetID3::class);
		$this->albums = $this->createMock(AlbumBusinessLayer::class);
		$cache = $this->createMock(Cache::class);
		$rows = [];
		$cache->method('add')->willReturnCallback(static function ($user, $key, $data) use (&$rows) {
			$rows[$user][$key] = $data;
			return \count($rows[$user]);
		});
		$cache->method('get')->willReturnCallback(static function ($user, $key) use (&$rows) {
			return $rows[$user][$key] ?? null;
		});
		$this->covers = new CoverService($this->extractor, $cache, $this->albums,
			$this->createMock(IL10N::class), $this->createMock(Logger::class), $this->createMock(IConfig::class));
	}

	public function testTrackCoversAreCachedSeparatelyAndRefreshedAfterAnEdit() : void {
		$first = new Track();
		$first->setId(1);
		$first->setFileId(101);
		$first->setAlbumId(7);
		$second = clone $first;
		$second->setId(2);
		$second->setFileId(102);

		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn('audio/mpeg');
		$this->folder->expects($this->exactly(3))->method('getById')
			->withConsecutive([101], [102], [101])->willReturn([$file]);
		$this->albums->expects($this->never())->method('find');
		// A single square pixel needs no GD resizing.
		$gif = \base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==');
		$other = \str_replace("\xff\xff\xff", "\xff\x00\x00", $gif);
		$this->extractor->expects($this->exactly(3))->method('parseEmbeddedCoverArt')
			->willReturnOnConsecutiveCalls(
				['image_mime' => 'image/gif', 'data' => $gif],
				['image_mime' => 'image/gif', 'data' => $other],
				['image_mime' => 'image/gif', 'data' => $other]
			);

		$this->assertSame($gif, $this->covers->getCover($first, 'john', $this->folder)['content']);
		$this->assertSame($other, $this->covers->getCover($second, 'john', $this->folder)['content']);
		$this->assertSame($gif, $this->covers->getCover($first, 'john', $this->folder)['content']);
		$first->setFileModTime(100);
		$this->assertSame($other, $this->covers->getCover($first, 'john', $this->folder)['content']);
	}

	public function testMissingPictureFallsBackToTheUsersAlbumCover() : void {
		$track = new Track();
		$track->setFileId(101);
		$track->setAlbumId(7);
		$album = new Album();
		$album->setCoverFileId(202);
		$this->albums->expects($this->once())->method('find')->with(7, 'john')->willReturn($album);

		$audio = $this->createMock(File::class);
		$audio->method('getMimeType')->willReturn('audio/mpeg');
		$this->extractor->expects($this->once())->method('parseEmbeddedCoverArt')->with($audio)->willReturn(null);
		$image = $this->createMock(File::class);
		$image->method('getMimeType')->willReturn('image/jpeg');
		$image->method('getContent')->willReturn('album cover');
		$this->folder->method('getById')->willReturnMap([[101, [$audio]], [202, [$image]]]);

		$cover = $this->covers->getCover($track, 'john', $this->folder, CoverService::DO_NOT_CROP_OR_SCALE);
		$this->assertSame(['mimetype' => 'image/jpeg', 'content' => 'album cover'], $cover);
	}
}
