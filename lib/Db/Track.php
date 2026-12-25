<?php declare(strict_types=1);

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Morris Jobke <hey@morrisjobke.de>
 * @author Pauli Järvinen <pauli.jarvinen@gmail.com>
 * @copyright Morris Jobke 2013, 2014
 * @copyright Pauli Järvinen 2016 - 2026
 */

namespace OCA\Music\Db;

use OCA\Music\Utility\ArrayUtil;
use OCA\Music\Utility\StringUtil;
use OCA\Music\Utility\Util;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method ?int getNumber()
 * @method void setNumber(?int $number)
 * @method ?int getDisk()
 * @method void setDisk(?int $disk)
 * @method ?int getYear()
 * @method void setYear(?int $year)
 * @method int getArtistId()
 * @method void setArtistId(int $artistId)
 * @method int getAlbumId()
 * @method void setAlbumId(int $albumId)
 * @method ?int getLength()
 * @method void setLength(?int $length)
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method ?int getBitrate()
 * @method void setBitrate(?int $bitrate)
 * @method ?int getSampleRate()
 * @method void setSampleRate(?int $sampleRate)
 * @method string getMimetype()
 * @method void setMimetype(string $mimetype)
 * @method ?string getMbid()
 * @method void setMbid(?string $mbid)
 * @method ?string getMbidRelTrack()
 * @method void setMbidRelTrack(?string $mbid)
 * @method ?string getStarred()
 * @method void setStarred(?string $timestamp)
 * @method int getRating()
 * @method void setRating(int $rating)
 * @method ?int getGenreId()
 * @method void setGenreId(?int $genreId)
 * @method int getPlayCount()
 * @method void setPlayCount(int $count)
 * @method ?string getLastPlayed()
 * @method void setLastPlayed(?string $timestamp)
 * @method int getDirty()
 * @method void setDirty(int $dirty)
 * @method ?int getBpm()
 * @method void setBpm(?int $bpm)
 * @method ?int getComposerId()
 * @method void setComposerId(?int $composerId)
 * @method ?int getRecordLabelId()
 * @method void setRecordLabelId(?int $labelId)
 * @method ?string getComment()
 * @method void setComment(?string $comment)
 * @method ?int getScanVersion()
 * @method void setScanVersion(?int $version)
 * @method ?float getReplaygainAlbumGain()
 * @method void setReplaygainAlbumGain(?float $gain)
 * @method ?float getReplaygainAlbumPeak()
 * @method void setReplaygainAlbumPeak(?float $peak)
 * @method ?float getReplaygainTrackGain()
 * @method void setReplaygainTrackGain(?float $gain)
 * @method ?float getReplaygainTrackPeak()
 * @method void setReplaygainTrackPeak(?float $peak)
 * @method ?float getR128AlbumGain()
 * @method void setR128AlbumGain(?float $gain)
 * @method ?float getR128TrackGain()
 * @method void setR128TrackGain(?float $gain)
 *
 * @method string getFilename()
 * @method int getSize()
 * @method int getFileModTime()
 * @method ?string getAlbumName()
 * @method ?string getArtistName()
 * @method ?string getGenreName()
 * @method ?string getComposerName()
 * @method ?string getRecordLabelName()
 * @method int getFolderId()
 */
class Track extends Entity {
	public const PREFIX = 'tr';

	public string $title = '';
	public ?int $number = null;
	public ?int $disk = null;
	public ?int $year = null;
	public ?int $artistId = null;
	public ?int $albumId = null;
	public ?int $length = null;
	public int $fileId = 0;
	public ?int $bitrate = null;
	public ?int $sampleRate = null;
	public string $mimetype = '';
	public ?string $mbid = null; // MusicBrainz Recording Id
	public ?string $mbidRelTrack = null; // MusicBrainz Release Track Id
	public ?string $starred = null;
	public int $rating = 0;
	public ?int $genreId = null;
	public int $playCount = 0;
	public ?string $lastPlayed = null;
	public int $dirty = 0;
	public ?int $bpm = null;
	public ?int $composerId = null;
	public ?int $recordLabelId = null;
	public ?string $comment = null;
	public ?int $scanVersion = null; // version of the Music app used to scan this track
	public ?float $replaygainAlbumGain = null;
	public ?float $replaygainAlbumPeak = null;
	public ?float $replaygainTrackGain = null;
	public ?float $replaygainTrackPeak = null;
	public ?float $r128AlbumGain = null;
	public ?float $r128TrackGain = null;

	// not from the music_tracks table but still part of the standard content of this entity:
	public string $filename = '';
	public int $size = 0;
	public int $fileModTime = 0;
	public ?string $albumName = null;
	public ?string $artistName = null;
	public ?string $genreName = null;
	public ?string $composerName = null;
	public ?string $recordLabelName = null;
	public int $folderId = 0;

	// the rest of the variables are injected separately when needed
	private ?Album $album = null;
	private ?Artist $artist = null;
	private ?int $numberOnPlaylist = null;
	private ?string $folderPath = null;
	private ?string $lyrics = null;

	public function __construct() {
		$this->addType('number', 'int');
		$this->addType('disk', 'int');
		$this->addType('year', 'int');
		$this->addType('artistId', 'int');
		$this->addType('albumId', 'int');
		$this->addType('length', 'int');
		$this->addType('bitrate', 'int');
		$this->addType('sampleRate', 'int');
		$this->addType('fileId', 'int');
		$this->addType('genreId', 'int');
		$this->addType('playCount', 'int');
		$this->addType('rating', 'int');
		$this->addType('dirty', 'int');
		$this->addType('bpm', 'int');
		$this->addType('composerId', 'int');
		$this->addType('recordLabelId', 'int');
		$this->addType('scanVersion', 'int');
		$this->addType('size', 'int');
		$this->addType('fileModTime', 'int');
		$this->addType('folderId', 'int');
		$this->addType('replaygainAlbumGain', 'float');
		$this->addType('replaygainAlbumPeak', 'float');
		$this->addType('replaygainTrackGain', 'float');
		$this->addType('replaygainTrackPeak', 'float');
		$this->addType('r128AlbumGain', 'float');
		$this->addType('r128TrackGain', 'float');
	}

	public function getAlbum() : ?Album {
		return $this->album;
	}

	public function setAlbum(?Album $album) : void {
		$this->album = $album;
	}

	public function getArtist() : ?Artist {
		return $this->artist;
	}

	public function setArtist(?Artist $artist) : void {
		$this->artist = $artist;
	}

	public function getNumberOnPlaylist() : ?int {
		return $this->numberOnPlaylist;
	}

	public function setNumberOnPlaylist(int $number) : void {
		$this->numberOnPlaylist = $number;
	}

	public function setFolderPath(string $path) : void {
		$this->folderPath = $path;
	}

	public function setLyrics(?string $lyrics) : void {
		$this->lyrics = $lyrics;
	}

	public function getPath() : ?string {
		return ($this->folderPath ?? '') . '/' . $this->filename;
	}

	public function getUri(IURLGenerator $urlGenerator) : string {
		return $urlGenerator->linkToRoute(
			'music.shivaApi.track',
			['id' => $this->id]
		);
	}

	public function getArtistWithUri(IURLGenerator $urlGenerator) : array {
		return [
			'id'  => $this->artistId,
			'uri' => $urlGenerator->linkToRoute(
				'music.shivaApi.artist',
				['id' => $this->artistId]
			)
		];
	}

	public function getAlbumWithUri(IURLGenerator $urlGenerator) : array {
		return [
			'id'  => $this->albumId,
			'uri' => $urlGenerator->linkToRoute(
				'music.shivaApi.album',
				['id' => $this->albumId]
			)
		];
	}

	public function getArtistNameString(IL10N $l10n) : string {
		return $this->getArtistName() ?: Artist::unknownNameString($l10n);
	}

	public function getAlbumNameString(IL10N $l10n) : string {
		return $this->getAlbumName() ?: Album::unknownNameString($l10n);
	}

	public function getGenreNameString(IL10N $l10n) : string {
		return $this->getGenreName() ?: Genre::unknownNameString($l10n);
	}

	public function getPrefixedId() : string {
		return self::PREFIX . '-' . $this->getId();
	}

	public function getPrefixedArtistId() : string {
		return Artist::PREFIX . '-' . $this->getArtistId();
	}

	public function toCollection() : array {
		return [
			'title'      => $this->getTitle(),
			'number'     => $this->getNumber(),
			'disk'       => $this->getDisk(),
			'artistId'   => $this->getArtistId(),
			'composerId' => $this->getComposerId(),
			'length'     => $this->getLength(),
			'files'      => [$this->getMimetype() => $this->getFileId()],
			'id'         => $this->getId(),
		];
	}

	/**
	 * @param ?IL10N $l10n Passing null will prevent the "full tree" formatting even when $artist and/or $album are present.
	 */
	public function toShivaApi(IURLGenerator $urlGenerator, ?IL10N $l10n) : array {
		return [
			'title'   => $this->getTitle(),
			'ordinal' => $this->getAdjustedTrackNumber(),
			'artist'  => ($this->artist && $l10n) ? $this->artist->toShivaApi($urlGenerator, $l10n) : $this->getArtistWithUri($urlGenerator),
			'album'   => ($this->album && $l10n) ? $this->album->toShivaApi($urlGenerator, $l10n) : $this->getAlbumWithUri($urlGenerator),
			'length'  => $this->getLength(),
			'files'   => [$this->getMimetype() => $urlGenerator->linkToRoute(
				'music.musicApi.download',
				['fileId' => $this->getFileId()]
			)],
			'bitrate' => $this->getBitrate(),
			'id'      => $this->getId(),
			'slug'    => $this->slugify('title'),
			'uri'     => $this->getUri($urlGenerator)
		];
	}

	public function toAmpacheApi(
			IL10N $l10n,
			callable $createPlayUrl,
			callable $createImageUrl,
			callable $renderAlbumOrArtistRef,
			string $genreKey,
			bool $includeArtists) : array {
		$album = $this->getAlbum();

		$result = [
			'id'                    => (string)$this->getId(),
			'title'                 => $this->getTitle() ?: '',
			'name'                  => $this->getTitle() ?: '',
			'artist'                => $renderAlbumOrArtistRef($this->getArtistId() ?: 0, $this->getArtistNameString($l10n)),
			'albumartist'           => $renderAlbumOrArtistRef($album->getAlbumArtistId() ?: 0, $album->getAlbumArtistNameString($l10n)),
			'album'                 => $renderAlbumOrArtistRef($album->getId() ?: 0, $album->getNameString($l10n)),
			'composer'              => $this->getComposerName() ?: null,
			'url'                   => $createPlayUrl($this),
			'time'                  => $this->getLength(),
			'year'                  => $this->getYear(),
			'track'                 => $this->getAdjustedTrackNumber(), // TODO: maybe there should be a user setting to select plain or adjusted number
			'playlisttrack'         => $this->getAdjustedTrackNumber(),
			'disk'                  => $this->getDisk(),
			'filename'              => $this->getFilename(),
			'format'                => $this->getFileExtension(),
			'stream_format'         => $this->getFileExtension(),
			'bitrate'               => $this->getBitrate(),
			'stream_bitrate'        => $this->getBitrate(),
			'mime'                  => $this->getMimetype(),
			'stream_mime'           => $this->getMimetype(),
			'size'                  => $this->getSize(),
			'art'                   => $createImageUrl($this),
			'rating'                => $this->getRating(),
			'preciserating'         => $this->getRating(),
			'playcount'             => $this->getPlayCount(),
			'flag'                  => !empty($this->getStarred()),
			'language'              => null,
			'lyrics'                => $this->lyrics,
			'mode'                  => null, // cbr/vbr
			'rate'                  => $this->getSampleRate(),
			'comment'               => $this->getComment() ?: null,
			'publisher'             => $this->getRecordLabelName(),
			'mbid'                  => $this->getMbid(),
			'replaygain_album_gain' => $this->getReplaygainAlbumGain(),
			'replaygain_album_peak' => $this->getReplaygainAlbumPeak(),
			'replaygain_track_gain' => $this->getReplaygainTrackGain(),
			'replaygain_track_peak' => $this->getReplaygainTrackPeak(),
			'r128_album_gain'       => $this->getR128AlbumGain(),
			'r128_track_gain'       => $this->getR128TrackGain(),
		];

		// A song carries the art of its album, and so it has art exactly when the album has a cover file
		$result['has_art'] = ($album !== null && $album->getCoverFileId() !== null);

		$genreId = $this->getGenreId();
		if ($genreId !== null) {
			$result[$genreKey] = [[
				'id'    => (string)$genreId,
				'text'  => $this->getGenreNameString($l10n),
				'count' => 1
			]];
		}

		if ($includeArtists) {
			// Add another property `artists`. Apparently, it exists to support multiple artists per song
			// but we don't have such possibility and this is always just a 1-item array.
			$result['artists'] = [$result['artist']];
		}

		return $result;
	}

	/**
	 * Renders the "raw file tags" view of the song used by the Ampache action `song_tags`. The field
	 * set mirrors what the real Ampache server reads from the file's own metadata; fields we have no
	 * corresponding data for are always null, the same way the real server nulls out any tag which
	 * isn't present in the file.
	 */
	public function toAmpacheSongTagsApi(Artist $artist, Album $album, ?string $lyrics) : array {
		return [
			'albumartist'            => $album->getAlbumArtistName(),
			'album'                  => $album->getName(),
			'artist'                 => $artist->getName(),
			'artists'                => null,
			'art'                    => null,
			'audio_codec'            => $this->getFileExtension(),
			'barcode'                => null,
			'bitrate'                => $this->getBitrate(),
			// all songs belong to the single synthetic music catalog (see AmpacheController::CATALOG_MUSIC_ID)
			'catalog'                => 'music',
			'catalog_number'         => null,
			'channels'               => null,
			'comment'                => $this->getComment(),
			'composer'               => $this->getComposerName(),
			'description'            => null,
			'disk'                   => $this->getDisk(),
			'disksubtitle'           => null,
			'display_x'              => null,
			'display_y'              => null,
			'encoding'               => null,
			'file'                   => $this->getFilename(),
			'frame_rate'             => null,
			'genre'                  => $this->getGenreName(),
			'isrc'                   => null,
			'language'               => null,
			'lyrics'                 => $lyrics,
			'mb_albumartistid'       => null,
			'mb_albumartistid_array' => null,
			'mb_albumid_group'       => $album->getMbidGroup(),
			'mb_albumid'             => $album->getMbid(),
			'mb_artistid'            => $artist->getMbid(),
			'mb_artistid_array'      => null,
			'mb_trackid'             => $this->getMbid(),
			'mime'                   => $this->getMimetype(),
			'mode'                   => null,
			'original_name'          => null,
			'original_year'          => null,
			'publisher'              => $this->getRecordLabelName(),
			'r128_album_gain'        => $this->getR128AlbumGain(),
			'r128_track_gain'        => $this->getR128TrackGain(),
			'rate'                   => $this->getSampleRate(),
			'rating'                 => $this->getRating(),
			'release_date'           => null,
			'release_status'         => null,
			'release_type'           => null,
			'replaygain_album_gain'  => $this->getReplaygainAlbumGain(),
			'replaygain_album_peak'  => $this->getReplaygainAlbumPeak(),
			'replaygain_track_gain'  => $this->getReplaygainTrackGain(),
			'replaygain_track_peak'  => $this->getReplaygainTrackPeak(),
			'size'                   => $this->getSize(),
			'version'                => null,
			'summary'                => null,
			'time'                   => $this->getLength(),
			'title'                  => $this->getTitle(),
			'totaldisks'             => $album->getNumberOfDisks(),
			'totaltracks'            => null,
			'track'                  => $this->getNumber(),
			'year'                   => $this->getYear(),
		];
	}

	/**
	 * The same API format is used both on "old" and "new" API methods. The "new" API adds some
	 * new fields for the songs, but providing some extra fields shouldn't be a problem for the
	 * older clients. The $track entity must have the Album reference injected prior to calling this.
	 *
	 * @param string[] $ignoredArticles
	 * @param bool $legacyCompatibilityMode if true, the `contributors` sub-element is omitted from the result;
	 *                                      DSub would parse the response incorrectly if it had nested `artist` element(s)
	 */
	public function toSubsonicApi(IL10N $l10n, array $ignoredArticles, bool $legacyCompatibilityMode) : array {
		$album = $this->getAlbum() ?? new Album();
		$coverArt = null;
		if (!empty($album->getCoverFileId())) {
			// The unnamed album can group unrelated tracks with different embedded pictures.
			// Clients cache covers by this ID, independently of the song and album IDs.
			$coverArt = StringUtil::isNonEmptyString($album->getName()) ? $album->getPrefixedId() : $this->getPrefixedId();
		}

		$result = [
			'id'              => $this->getPrefixedId(),
			'parent'          => $album->getPrefixedId(),
			'discNumber'      => $this->getDisk(),
			'title'           => $this->getTitle(),
			'artist'          => $this->getArtistNameString($l10n),
			'isDir'           => false,
			'album'           => $this->getAlbumNameString($l10n),
			'year'            => $this->getYear(),
			'size'            => $this->getSize(),
			'contentType'     => $this->getMimetype(),
			'suffix'          => $this->getFileExtension(),
			'duration'        => $this->getLength() ?? 0,
			'bitRate'         => empty($this->getBitrate()) ? null : (int)\round($this->getBitrate() / 1000), // convert bps to kbps
			'samplingRate'    => $this->getSampleRate(), // OpenSubsonic
			'path'            => $this->getPath(),
			'isVideo'         => false,
			'albumId'         => $album->getPrefixedId(),
			'artistId'        => $this->getPrefixedArtistId(),
			'type'            => 'music',
			'mediaType'       => 'song', // OpenSubsonic
			'created'         => Util::formatZuluDateTime($this->getCreated()),
			'track'           => $this->getAdjustedTrackNumber(false), // DSub would get confused of playlist numbering, https://github.com/nc-music/oc-music/issues/994
			'starred'         => Util::formatZuluDateTime($this->getStarred()),
			'userRating'      => $this->getRating() ?: null,
			'averageRating'   => $this->getRating() ?: null,
			'genre'           => empty($this->getGenreId()) ? null : $this->getGenreNameString($l10n),
			'bpm'             => $this->getBpm() ?: null, // OpenSubsonic
			'comment'         => $this->getComment() ?: null, // OpenSubsonic
			'contributors'    => $legacyCompatibilityMode ? null : $this->buildContributors(), // OpenSubsonic
			'displayComposer' => $this->getComposerName() ?: null, // OpenSubsonic
			'coverArt'        => $coverArt,
			'playCount'       => $this->getPlayCount(),
			'played'          => Util::formatZuluDateTime($this->getLastPlayed()) ?? '', // OpenSubsonic
			'sortName'        => StringUtil::splitPrefixAndBasename($this->getTitle(), $ignoredArticles)['basename'], // OpenSubsonic
			'musicBrainzId'   => $this->getMbid(), // OpenSubsonic
			'replayGain'      => [ // OpenSubsonic
				'albumGain' => $this->getReplaygainAlbumGain(),
				'albumPeak' => $this->getReplaygainAlbumPeak(),
				'trackGain' => $this->getReplaygainTrackGain(),
				'trackPeak' => $this->getReplaygainTrackPeak(),
			],
		];

		// replayGain is removed if it doesn't contain any data
		if (ArrayUtil::all($result['replayGain'], fn ($val) => \is_null($val))) {
			$result['replayGain'] = null;
		}

		return $result;
	}

	private function buildContributors() : array {
		$contributors = [];
		if ($this->getComposerId() !== null) {
			$contributors[] = ['role' => 'composer', 'artist' => ['id' => 'artist-' . $this->getComposerId(), 'name' => $this->getComposerName()]];
		}
		return $contributors;
	}

	public function getAdjustedTrackNumber(bool $enablePlaylistNumbering = true) : ?int {
		// Unless disabled, the number on playlist overrides the track number if it is set.
		if ($enablePlaylistNumbering && $this->numberOnPlaylist !== null) {
			$trackNumber = $this->numberOnPlaylist;
		} else {
			// On single-disk albums, the track number is given as-is.
			// On multi-disk albums, the disk-number is applied to the track number.
			// In case we have no Album reference, the best we can do is to apply the
			// disk number if it is greater than 1. For disk 1, we don't know if this
			// is a multi-disk album or not.
			$numberOfDisks = ($this->album) ? $this->album->getNumberOfDisks() : null;
			$trackNumber = $this->getNumber();

			if ($this->disk > 1 || $numberOfDisks > 1) {
				$trackNumber = $trackNumber ?: 0;
				$trackNumber += (100 * $this->disk);
			}
		}

		return $trackNumber;
	}

	public function getFileExtension() : string {
		$parts = Util::explode('.', $this->getFilename());
		return empty($parts) ? '' : \end($parts);
	}

	/**
	 * Get an instance which has all the mandatory fields set to valid but empty values
	 */
	public static function emptyInstance() : Track {
		$track = new self();

		$track->id = -1;
		$track->title = '';
		$track->artistId = -1;
		$track->albumId = -1;
		$track->fileId = -1;
		$track->mimetype = '';
		$track->playCount = 0;
		$track->dirty = 0;

		$track->filename = '';
		$track->size = 0;
		$track->fileModTime = 0;
		$track->folderId = -1;

		return $track;
	}
}
