<?php

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Morris Jobke <hey@morrisjobke.de>
 * @author Pauli Järvinen <pauli.jarvinen@gmail.com>
 * @copyright Morris Jobke 2013, 2014
 * @copyright Pauli Järvinen 2017 - 2026
 */

namespace OCA\Music\Db;

class TrackTest extends \PHPUnit\Framework\TestCase {
	private $urlGenerator;
	private $l10n;

	protected function setUp() : void {
		$this->urlGenerator = $this->getMockBuilder(\OCP\IURLGenerator::class)->getMock();
		$this->l10n = $this->getMockBuilder(\OCP\IL10N::class)->getMock();
	}

	public function testSubsonicUsesDistinctCoversForTracksOnTheUnnamedAlbum() : void {
		$album = new Album();
		$album->setId(7);
		$album->setCoverFileId(101);
		$track = new Track();
		$track->setAlbum($album);
		$track->setAlbumId($album->getId());

		foreach ([1, 2, 3] as $id) {
			$track->setId($id);
			$song = $track->toSubsonicApi($this->l10n, [], true);
			$this->assertSame($track->getPrefixedId(), $song['coverArt']);
			$this->assertSame($album->getPrefixedId(), $song['albumId']);
			$this->assertSame($album->getPrefixedId(), $song['parent']);
		}
	}

	public function testSubsonicKeepsNamedAlbumCoversAndOmitsMissingArt() : void {
		$track = new Track();
		$track->setId(1);
		$album = new Album();
		$album->setId(7);
		$track->setAlbum($album);
		$this->assertNull($track->toSubsonicApi($this->l10n, [], false)['coverArt']);

		$album->setName('Studio album');
		$album->setCoverFileId(101);
		$this->assertSame($album->getPrefixedId(), $track->toSubsonicApi($this->l10n, [], false)['coverArt']);
	}

	public function testToShivaApi() {
		$track = new Track();
		$track->setId(1);
		$track->setTitle('The title');
		$track->setArtistId(3);
		$track->setAlbumId(1);
		$track->setNumber(4);
		$track->setLength(123);
		$track->setFileId(3);
		$track->setMimetype('audio/mp3');
		$track->setBitrate(123);

		$this->urlGenerator->expects($this->exactly(4))
			->method('linkToRoute')
			->will($this->returnValue('someUrl'));

		$this->assertEquals([
			'id'      => 1,
			'title'   => 'The title',
			'ordinal' => 4,
			'artist'  => ['id' => 3, 'uri' => 'someUrl'],
			'album'   => ['id' => 1, 'uri' => 'someUrl'],
			'length'  => 123,
			'files'   => ['audio/mp3' => 'someUrl'],
			'bitrate' => 123,
			'slug'    => 'the-title',
			'uri'     => 'someUrl'
		], $track->toShivaApi($this->urlGenerator, $this->l10n));
	}
}
