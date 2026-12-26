<?php declare(strict_types=1);

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Pauli Järvinen <pauli.jarvinen@gmail.com>
 * @copyright Pauli Järvinen 2019 - 2026
 */

namespace OCA\Music\Controller;

use OCA\Music\AppFramework\BusinessLayer\BusinessLayerException;
use OCA\Music\AppFramework\Core\Logger;
use OCA\Music\AppFramework\Utility\RequestParameterExtractor;
use OCA\Music\AppFramework\Utility\RequestParameterExtractorException;
use OCA\Music\BusinessLayer\AlbumBusinessLayer;
use OCA\Music\BusinessLayer\ArtistBusinessLayer;
use OCA\Music\BusinessLayer\BookmarkBusinessLayer;
use OCA\Music\BusinessLayer\GenreBusinessLayer;
use OCA\Music\BusinessLayer\PlaylistBusinessLayer;
use OCA\Music\BusinessLayer\PodcastChannelBusinessLayer;
use OCA\Music\BusinessLayer\PodcastEpisodeBusinessLayer;
use OCA\Music\BusinessLayer\RadioStationBusinessLayer;
use OCA\Music\BusinessLayer\TrackBusinessLayer;
use OCA\Music\Db\Album;
use OCA\Music\Db\Artist;
use OCA\Music\Db\Bookmark;
use OCA\Music\Db\Genre;
use OCA\Music\Db\MatchMode;
use OCA\Music\Db\Playlist;
use OCA\Music\Db\PodcastChannel;
use OCA\Music\Db\PodcastEpisode;
use OCA\Music\Db\RadioStation;
use OCA\Music\Db\SortBy;
use OCA\Music\Db\Track;
use OCA\Music\Http\Attribute\SubsonicAPI;
use OCA\Music\Http\AudioTranscodeResponse;
use OCA\Music\Http\FileResponse;
use OCA\Music\Http\XmlResponse;
use OCA\Music\Middleware\SubsonicException;
use OCA\Music\Service\Ampache\AmpacheImageService;
use OCA\Music\Service\AudioTranscodeService;
use OCA\Music\Service\CoverService;
use OCA\Music\Service\DetailsService;
use OCA\Music\Service\FileSystemService;
use OCA\Music\Service\LastfmService;
use OCA\Music\Service\LibrarySettings;
use OCA\Music\Service\PodcastService;
use OCA\Music\Service\Scrobbling\IScrobbler;
use OCA\Music\Utility\AppInfo;
use OCA\Music\Utility\ArrayUtil;
use OCA\Music\Utility\Concurrency;
use OCA\Music\Utility\HttpUtil;
use OCA\Music\Utility\Random;
use OCA\Music\Utility\StringUtil;
use OCA\Music\Utility\Util;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;

class SubsonicController extends ApiController {
	private const API_VERSION = '1.16.1';
	private const FOLDER_ID_ARTISTS = -1;
	private const FOLDER_ID_FOLDERS = -2;
	private const FOLDER_PREFIX = 'dir';

	private ?string $client;
	private ?string $userId;
	private ?int $keyId;
	private array $ignoredArticles;
	private string $format;
	private ?string $callback;

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
		private AlbumBusinessLayer $albumBusinessLayer,
		private ArtistBusinessLayer $artistBusinessLayer,
		private BookmarkBusinessLayer $bookmarkBusinessLayer,
		private GenreBusinessLayer $genreBusinessLayer,
		private PlaylistBusinessLayer $playlistBusinessLayer,
		private PodcastChannelBusinessLayer $podcastChannelBusinessLayer,
		private PodcastEpisodeBusinessLayer $podcastEpisodeBusinessLayer,
		private RadioStationBusinessLayer $radioStationBusinessLayer,
		private TrackBusinessLayer $trackBusinessLayer,
		private LibrarySettings $librarySettings,
		private CoverService $coverService,
		private FileSystemService $fileSystemService,
		private DetailsService $detailsService,
		private LastfmService $lastfmService,
		private PodcastService $podcastService,
		private AmpacheImageService $imageService,
		private AudioTranscodeService $transcodeService,
		private Random $random,
		private Logger $logger,
		private IConfig $configManager,
		private IScrobbler $scrobbler,
		private Concurrency $concurrency,
	) {
		parent::__construct($appName, $request, 'POST, GET', 'Authorization, Content-Type, Accept, X-Requested-With');

		$this->client = null;
		$this->userId = null;
		$this->keyId = null;
		$this->ignoredArticles = [];
		$this->format = 'xml'; // default, should be immediately overridden by SubsonicMiddleware
	}

	/**
	 * Called by the middleware to set the client name extracted from the request
	 */
	public function setClient(string $client) : void {
		$this->client = $client;
	}

	/**
	 * Called by the middleware to set the response format to be used
	 * @param string $format Response format: xml/json/jsonp
	 * @param string|null $callback Function name to use if the @a $format is 'jsonp'
	 */
	public function setResponseFormat(string $format, ?string $callback = null) : void {
		$this->format = $format;
		$this->callback = $callback;
	}

	/**
	 * Called by the middleware once the user credentials have been checked
	 */
	public function setAuthenticatedUser(string $userId, int $keyId) : void {
		$this->userId = $userId;
		$this->keyId = $keyId;
		$this->ignoredArticles = $this->librarySettings->getIgnoredArticles($userId);
	}

	/** @NoSameSiteCookieRequired */
	#[NoAdminRequired]
	#[PublicPage]
	#[NoCSRFRequired]
	#[CORS]
	public function handleRequest(string $method) : Response {
		$this->logger->debug("Subsonic request $method");

		// Allow calling all methods with or without the postfix ".view"
		if (StringUtil::endsWith($method, '.view')) {
			$method = \substr($method, 0, -\strlen('.view'));
		}

		// There's only one method allowed without a logged-in user
		if ($method !== 'getOpenSubsonicExtensions' && $this->userId === null) {
			throw new SubsonicException('User authentication required', 10);
		}

		// Allow calling any functions annotated to be part of the API
		if (\method_exists($this, $method)) {
			$reflection = new \ReflectionMethod($this, $method);
			if (!empty($reflection->getAttributes(SubsonicAPI::class))) {
				$parameterExtractor = new RequestParameterExtractor($this->request);
				try {
					$parameterValues = $parameterExtractor->getParametersForMethod($reflection);
				} catch (RequestParameterExtractorException $ex) {
					return $this->subsonicErrorResponse(10, $ex->getMessage());
				}
				$response = \call_user_func_array([$this, $method], $parameterValues);
				// The API methods may return either a Response object or an array, which should be converted to Response
				if (!($response instanceof Response)) {
					$response = $this->subsonicResponse($response);
				}
				return $response;
			}
		}

		$this->logger->warning("Request $method not supported");
		return $this->subsonicErrorResponse(0, "Requested action $method is not supported");
	}

	/* -------------------------------------------------------------------------
	 * REST API methods
	 * -------------------------------------------------------------------------
	 */

	#[SubsonicAPI]
	protected function ping() : array {
		return [];
	}

	#[SubsonicAPI]
	protected function getLicense() : array {
		return [
			'license' => [
				'valid' => true
			]
		];
	}

	#[SubsonicAPI]
	protected function getMusicFolders() : array {
		// Only single root folder is supported
		return [
			'musicFolders' => ['musicFolder' => [
				['id' => self::FOLDER_ID_ARTISTS, 'name' => $this->l10n->t('Artists')],
				['id' => self::FOLDER_ID_FOLDERS, 'name' => $this->l10n->t('Folders')]
			]]
		];
	}

	#[SubsonicAPI]
	protected function getIndexes(?int $musicFolderId) : array {
		if ($musicFolderId === self::FOLDER_ID_FOLDERS) {
			return $this->getIndexesForFolders();
		} else {
			return $this->getIndexesForArtists();
		}
	}

	#[SubsonicAPI]
	protected function getMusicDirectory(string $id) : array {
		[$type, $entityId] = self::parseEntityId($id);

		switch ($type) {
			case self::FOLDER_PREFIX:
				return $this->getMusicDirectoryForFolder($entityId);
			case Artist::PREFIX:
				return $this->getMusicDirectoryForArtist($entityId);
			case Album::PREFIX:
				return $this->getMusicDirectoryForAlbum($entityId);
			case PodcastChannel::PREFIX:
				return $this->getMusicDirectoryForPodcastChannel($entityId);
			default:
				throw new SubsonicException("Unsupported id format $id");
		}
	}

	#[SubsonicAPI]
	protected function getAlbumList(string $type, ?string $genre, ?int $fromYear, ?int $toYear, int $size = 10, int $offset = 0) : array {
		$albums = $this->getListByCriteria('albumList', $this->albumBusinessLayer, $type, $genre, $fromYear, $toYear, $size, $offset);
		return ['albumList' => [
			'album' => \array_map([$this, 'albumToOldApi'], $albums)
		]];
	}

	#[SubsonicAPI]
	protected function getAlbumList2(string $type, ?string $genre, ?int $fromYear, ?int $toYear, int $size = 10, int $offset = 0) : array {
		/*
		 * According to the API specification, the difference between this and getAlbumList
		 * should be that this function would organize albums according the metadata while
		 * getAlbumList would organize them by folders. However, we organize by metadata
		 * also in getAlbumList, because that's more natural for the Music app and many older
		 * clients do not support getAlbumList2.
		 */
		$albums = $this->getListByCriteria('albumList2', $this->albumBusinessLayer, $type, $genre, $fromYear, $toYear, $size, $offset);
		return ['albumList2' => [
			'album' => \array_map([$this, 'albumToNewApi'], $albums)
		]];
	}

	#[SubsonicAPI]
	protected function getArtists() : array {
		// Feishin is expecting to get also non-album artists from this function although that's not what the original Subsonic does
		return $this->getIndexesForArtists('artists', $this->client === 'Feishin');
	}

	#[SubsonicAPI]
	protected function getArtist(string $id) : array {
		$artistId = self::ripIdPrefix($id); // get rid of 'artist-' prefix

		$artist = $this->artistBusinessLayer->find($artistId, $this->user());
		$albums = $this->albumBusinessLayer->findAllByArtist($artistId, $this->user());

		$artistNode = $this->artistToApi($artist);
		$artistNode['album'] = \array_map([$this, 'albumToNewApi'], $albums);

		return ['artist' => $artistNode];
	}

	#[SubsonicAPI]
	protected function getArtistInfo(string $id, bool $includeNotPresent = false) : Response {
		return $this->doGetArtistInfo('artistInfo', $id, $includeNotPresent);
	}

	#[SubsonicAPI]
	protected function getArtistInfo2(string $id, bool $includeNotPresent = false) : Response {
		return $this->doGetArtistInfo('artistInfo2', $id, $includeNotPresent);
	}

	#[SubsonicAPI]
	protected function getAlbumInfo(string $id) : Response {
		return $this->doGetAlbumInfo($id);
	}

	#[SubsonicAPI]
	protected function getAlbumInfo2(string $id) : Response {
		return $this->doGetAlbumInfo($id);
	}

	#[SubsonicAPI]
	protected function getSimilarSongs(string $id, int $count = 50) : array {
		return $this->doGetSimilarSongs('similarSongs', $id, $count);
	}

	#[SubsonicAPI]
	protected function getSimilarSongs2(string $id, int $count = 50) : array {
		return $this->doGetSimilarSongs('similarSongs2', $id, $count);
	}

	#[SubsonicAPI]
	protected function getTopSongs(?string $id, ?string $artist, int $count = 50) : array {
		if (!empty($id)) {
			$artist = self::ripIdPrefix($id); // get rid of 'artist-' prefix
		} elseif (empty($artist)) {
			throw new SubsonicException('Either id or artist must be specified', 10);
		}

		$tracks = $this->lastfmService->getTopTracks($artist, $this->user(), $count);
		return ['topSongs' => [
			'song' => $this->tracksToApi($tracks)
		]];
	}

	#[SubsonicAPI]
	protected function getAlbum(string $id) : array {
		$albumId = self::ripIdPrefix($id); // get rid of 'album-' prefix

		$album = $this->albumBusinessLayer->find($albumId, $this->user());
		$tracks = $this->trackBusinessLayer->findAllByAlbum($albumId, $this->user());

		$albumNode = $this->albumToNewApi($album);
		$albumNode['song'] = $this->tracksToApi($tracks);
		return ['album' => $albumNode];
	}

	#[SubsonicAPI]
	protected function getSong(string $id) : array {
		$trackId = self::ripIdPrefix($id); // get rid of 'track-' prefix
		$track = $this->trackBusinessLayer->find($trackId, $this->user());
		return ['song' => $this->trackToApi($track)];
	}

	#[SubsonicAPI]
	protected function getRandomSongs(?string $genre, ?string $fromYear, ?string $toYear, int $size = 10) : array {
		$size = \min($size, 500); // the API spec limits the maximum amount to 500

		if ($genre !== null) {
			$trackPool = $this->findByGenreName($this->trackBusinessLayer, $genre);
		} else {
			$trackPool = $this->trackBusinessLayer->findAll($this->user());
		}

		if ($fromYear !== null) {
			$trackPool = \array_filter($trackPool, fn ($track) => ($track->getYear() !== null && $track->getYear() >= $fromYear));
		}

		if ($toYear !== null) {
			$trackPool = \array_filter($trackPool, fn ($track) => ($track->getYear() !== null && $track->getYear() <= $toYear));
		}

		$tracks = Random::pickItems($trackPool, $size);

		return ['randomSongs' => [
			'song' => $this->tracksToApi($tracks)
		]];
	}

	#[SubsonicAPI]
	protected function getCoverArt(string $id, ?int $size) : Response {
		[$type, $entityId] = self::parseEntityId($id);
		$userId = $this->user();

		if ($type == Album::PREFIX) {
			$entity = $this->albumBusinessLayer->find($entityId, $userId);
		} elseif ($type == Track::PREFIX) {
			$entity = $this->trackBusinessLayer->find($entityId, $userId);
		} elseif ($type == Artist::PREFIX) {
			$entity = $this->artistBusinessLayer->find($entityId, $userId);
		} elseif ($type == PodcastChannel::PREFIX) {
			$entity = $this->podcastService->getChannel($entityId, $userId, /*$includeEpisodes=*/ false);
		} elseif ($type == PodcastEpisode::PREFIX) {
			$episode = $this->podcastService->getEpisode($entityId, $userId);
			$entity = $this->podcastService->getChannel($episode->getChannelId(), $userId, /*$includeEpisodes=*/ false);
		} elseif ($type == Playlist::PREFIX) {
			$entity = $this->playlistBusinessLayer->find($entityId, $userId);
		} elseif ($type == RadioStation::PREFIX) {
			$entity = $this->radioStationBusinessLayer->find($entityId, $userId);
		} else {
			throw new SubsonicException("Unsupported id format $id");
		}

		if (!empty($entity)) {
			$rootFolder = $this->librarySettings->getFolder($userId);
			$coverData = $this->coverService->getCover($entity, $userId, $rootFolder, $size);
			\assert($coverData !== null, 'getCover shouldn\'t return null when placeholder is allowed');
			$response = new FileResponse($coverData);
			HttpUtil::setClientCachingDays($response, 30);
			return $response;
		}

		return $this->subsonicErrorResponse(70, "entity $id has no cover");
	}

	#[SubsonicAPI]
	protected function getLyrics(?string $artist, ?string $title) : array {
		$userId = $this->user();
		$matches = $this->trackBusinessLayer->findAllByNameArtistOrAlbum($title, $artist, null, $userId);
		$matchingCount = \count($matches);

		if ($matchingCount === 0) {
			$this->logger->debug("No matching track for title '$title' and artist '$artist'");
			return ['lyrics' => new \stdClass];
		} else {
			if ($matchingCount > 1) {
				$this->logger->debug("Found $matchingCount tracks matching title "
								. "'$title' and artist '$artist'; using the first");
			}
			$track = $matches[0];

			$artistObj = $this->artistBusinessLayer->find($track->getArtistId(), $userId);
			$rootFolder = $this->librarySettings->getFolder($userId);
			$lyrics = $this->detailsService->getLyricsAsPlainText($track->getFileId(), $rootFolder);

			return ['lyrics' => [
				'artist' => $artistObj->getNameString($this->l10n),
				'title'  => $track->getTitle(),
				'value'  => $lyrics
			]];
		}
	}

	/**
	 * OpenSubsonic extension
	 */
	#[SubsonicAPI]
	protected function getLyricsBySongId(string $id) : array {
		$userId = $this->user();
		$trackId = self::ripIdPrefix($id); // get rid of 'track-' prefix
		$track = $this->trackBusinessLayer->find($trackId, $userId);
		$artist = $this->artistBusinessLayer->find($track->getArtistId(), $userId);
		$rootFolder = $this->librarySettings->getFolder($userId);
		$allLyrics = $this->detailsService->getLyricsAsStructured($track->getFileId(), $rootFolder);

		return ['lyricsList' => [
			'structuredLyrics' => \array_map(function ($lyrics) use ($track, $artist) {
				$isSynced = $lyrics['synced'];
				return [
					'displayArtist' => $artist->getNameString($this->l10n),
					'displayTitle'  => $track->getTitle(),
					'lang'          => 'xxx',
					'offset'        => 0,
					'synced'        => $isSynced,
					'line'          => \array_map(function ($lineVal, $lineKey) use ($isSynced) {
						$line = ['value' => \trim($lineVal)];
						if ($isSynced) {
							$line['start'] = $lineKey;
						};
						return $line;
					}, $lyrics['lines'], \array_keys($lyrics['lines']))
				];
			}, $allLyrics)
		]];
	}

	#[SubsonicAPI]
	protected function stream(
		string $id,
		?string $format,
		?int $maxBitRate,
	): Response {
		return $this->doDownload($id, $format, $maxBitRate);
	}

	#[SubsonicAPI]
	protected function download(string $id): Response {
		return $this->doDownload($id, null, null);
	}

	#[SubsonicAPI]
	protected function search2(string $query, int $artistCount = 20, int $artistOffset = 0,
			int $albumCount = 20, int $albumOffset = 0, int $songCount = 20, int $songOffset = 0) : array {
		$results = $this->doSearch($query, $artistCount, $artistOffset, $albumCount, $albumOffset, $songCount, $songOffset);
		return $this->searchResponse('searchResult2', $results, /*$useNewApi=*/false);
	}

	#[SubsonicAPI]
	protected function search3(string $query, int $artistCount = 20, int $artistOffset = 0,
			int $albumCount = 20, int $albumOffset = 0, int $songCount = 20, int $songOffset = 0) : array {
		$results = $this->doSearch($query, $artistCount, $artistOffset, $albumCount, $albumOffset, $songCount, $songOffset);
		return $this->searchResponse('searchResult3', $results, /*$useNewApi=*/true);
	}

	#[SubsonicAPI]
	protected function getGenres() : array {
		$genres = $this->genreBusinessLayer->findAll($this->user(), SortBy::Name);

		return ['genres' => [
			'genre' => \array_map(fn ($genre) => [
				'songCount'  => $genre->getTrackCount(),
				'albumCount' => $genre->getAlbumCount(),
				'value'      => $genre->getNameString($this->l10n)
			], $genres)
		]];
	}

	#[SubsonicAPI]
	protected function getSongsByGenre(string $genre, int $count = 10, int $offset = 0) : array {
		$tracks = $this->findByGenreName($this->trackBusinessLayer, $genre, $count, $offset);

		return ['songsByGenre' => [
			'song' => $this->tracksToApi($tracks)
		]];
	}

	/**
	 * Proprietary OpenSubsonic extension for track-level song lists, analogous to getAlbumList2.
	 * The supported list types mirror getAlbumList2.
	 */
	#[SubsonicAPI]
	protected function getSongList(string $type, ?string $genre, ?int $fromYear, ?int $toYear, int $size = 10, int $offset = 0) : array {
		$tracks = $this->getListByCriteria('songList', $this->trackBusinessLayer, $type, $genre, $fromYear, $toYear, $size, $offset);
		return ['songList' => [
			'song' => $this->tracksToApi($tracks)
		]];
	}

	#[SubsonicAPI]
	protected function getPlaylists() : array {
		$userId = $this->user();
		$playlists = $this->playlistBusinessLayer->findAll($userId);

		foreach ($playlists as $playlist) {
			$playlist->setDuration($this->playlistBusinessLayer->getDuration($playlist->getId(), $userId));
		}

		return ['playlists' => [
			'playlist' => \array_map(fn ($p) => $p->toSubsonicApi(), $playlists)
		]];
	}

	#[SubsonicAPI]
	protected function getPlaylist(int $id) : array {
		$userId = $this->user();
		$playlist = $this->playlistBusinessLayer->find($id, $userId);
		$tracks = $this->playlistBusinessLayer->getPlaylistTracks($id, $userId);
		$playlist->setDuration(\array_reduce($tracks, function (?int $accuDuration, Track $track) : int {
			return (int)$accuDuration + (int)$track->getLength();
		}));

		$playlistNode = $playlist->toSubsonicApi();
		$playlistNode['entry'] = $this->tracksToApi($tracks);

		return ['playlist' => $playlistNode];
	}

	#[SubsonicAPI]
	protected function createPlaylist(?string $name, ?string $playlistId, array $songId) : array {
		$songIds = \array_map([self::class, 'ripIdPrefix'], $songId);

		// If playlist ID has been passed, then this method actually updates an existing list instead of creating a new one.
		// The updating can't be used to rename the list, even if both ID and name are given (this is how the real Subsonic works, too).
		if (!empty($playlistId)) {
			$playlistId = (int)$playlistId;
		} elseif (!empty($name)) {
			$playlist = $this->playlistBusinessLayer->create($name, $this->user());
			$playlistId = $playlist->getId();
		} else {
			throw new SubsonicException('Playlist ID or name must be specified.', 10);
		}

		$this->playlistBusinessLayer->setTracks($songIds, $playlistId, $this->user());

		return $this->getPlaylist($playlistId);
	}

	#[SubsonicAPI]
	protected function updatePlaylist(int $playlistId, ?string $name, ?string $comment, array $songIdToAdd, array $songIndexToRemove) : array {
		$songIdsToAdd = \array_map([self::class, 'ripIdPrefix'], $songIdToAdd);
		$songIndicesToRemove = \array_map('intval', $songIndexToRemove);
		$userId = $this->user();

		if (!empty($name)) {
			$this->playlistBusinessLayer->rename($name, $playlistId, $userId);
		}

		if ($comment !== null) {
			$this->playlistBusinessLayer->setComment($comment, $playlistId, $userId);
		}

		if (!empty($songIndicesToRemove)) {
			$this->playlistBusinessLayer->removeTracks($songIndicesToRemove, $playlistId, $userId);
		}

		if (!empty($songIdsToAdd)) {
			$this->playlistBusinessLayer->addTracks($songIdsToAdd, $playlistId, $userId);
		}

		return [];
	}

	#[SubsonicAPI]
	protected function deletePlaylist(int $id) : array {
		$this->playlistBusinessLayer->delete($id, $this->user());
		return [];
	}

	#[SubsonicAPI]
	protected function getInternetRadioStations() : array {
		$stations = $this->radioStationBusinessLayer->findAll($this->user());

		return ['internetRadioStations' => [
			'internetRadioStation' => \array_map(fn ($station) => [
				'id'          => $station->getPrefixedId(),
				'name'        => $station->getName() ?: $station->getStreamUrl(),
				'streamUrl'   => $station->getStreamUrl(),
				'homePageUrl' => $station->getHomeUrl()
			], $stations)
		]];
	}

	#[SubsonicAPI]
	protected function createInternetRadioStation(string $streamUrl, string $name, ?string $homepageUrl) : array {
		$this->radioStationBusinessLayer->create($this->user(), $name, $streamUrl, $homepageUrl);
		return [];
	}

	#[SubsonicAPI]
	protected function updateInternetRadioStation(string $id, string $streamUrl, string $name, ?string $homepageUrl) : array {
		[$type, $entityId] = self::parseEntityId($id);
		if ($type !== RadioStation::PREFIX) {
			throw new SubsonicException("Invalid radio station ID $id", 0);
		}
		$this->radioStationBusinessLayer->updateStation($entityId, $this->user(), $name, $streamUrl, $homepageUrl);
		return [];
	}

	#[SubsonicAPI]
	protected function deleteInternetRadioStation(string $id) : array {
		[$type, $entityId] = self::parseEntityId($id);
		if ($type !== RadioStation::PREFIX) {
			throw new SubsonicException("Invalid radio station ID $id", 0);
		}
		$this->radioStationBusinessLayer->delete($entityId, $this->user());
		return [];
	}

	#[SubsonicAPI]
	protected function getUser(string $username) : array {
		$userId = $this->user();
		if (\mb_strtolower($username) != \mb_strtolower($userId)) {
			throw new SubsonicException("$userId is not authorized to get details for other users.", 50);
		}

		$user = $this->userManager->get($userId);

		return [
			'user' => [
				'username'            => $userId,
				'email'               => $user->getEMailAddress(),
				'scrobblingEnabled'   => true,
				'adminRole'           => false,
				'settingsRole'        => false,
				'downloadRole'        => true,
				'uploadRole'          => false,
				'playlistRole'        => true,
				'coverArtRole'        => false,
				'commentRole'         => true,
				'podcastRole'         => true,
				'streamRole'          => true,
				'jukeboxRole'         => false,
				'shareRole'           => false,
				'videoConversionRole' => false,
				'folder'              => [self::FOLDER_ID_ARTISTS, self::FOLDER_ID_FOLDERS],
			]
		];
	}

	#[SubsonicAPI]
	protected function getUsers() : array {
		throw new SubsonicException("{$this->user()} is not authorized to get details for other users.", 50);
	}

	#[SubsonicAPI]
	protected function getAvatar(string $username) : Response {
		$userId = $this->user();
		if (\mb_strtolower($username) != \mb_strtolower($userId)) {
			throw new SubsonicException("$userId is not authorized to get avatar for other users.", 50);
		}

		$image = $this->userManager->get($userId)->getAvatarImage(150);

		if ($image !== null) {
			return new FileResponse(['content' => $image->data(), 'mimetype' => $image->mimeType()]);
		} else {
			return $this->subsonicErrorResponse(70, 'user has no avatar');
		}
	}

	/**
	 * OpenSubsonic extension
	 */
	#[SubsonicAPI]
	protected function tokenInfo() : array {
		// This method is intended to be used when API key is used for authentication and the user name is not
		// directly available for the client. But it shouldn't hurt to allow calling this regardless of the
		// authentication method.
		return ['tokenInfo' => ['username' => $this->user()]];
	}

	#[SubsonicAPI]
	protected function scrobble(string $c, array $id, array $time, bool $submission = true) : array {
		if (\count($id) === 0) {
			throw new SubsonicException("Required parameter 'id' missing", 10);
		}

		// Silently omit IDs other than track IDs (likely podcast episode IDs), as we don't support recording anything else as played
		$parsedIds = \array_map(fn ($aId) => self::parseEntityId($aId), $id);
		$filteredIds = \array_filter($parsedIds, fn ($parsedId) => $parsedId[0] === Track::PREFIX);

		// Get only the numeric part of the track IDs, as that's what the business layer expects. Keep the original keys from the $id array to
		// allow matching them with the corresponding timestamps in the $time array.
		$trackIds = \array_combine(
			\array_keys($filteredIds),
			\array_map(fn ($entry) => $entry[1], $filteredIds)
		);

		$userId = $this->user();
		$tracks = $this->trackBusinessLayer->findById($trackIds, $userId);
		$tracksById = ArrayUtil::createIdLookupTable($tracks);

		$invalidTrackIds = ArrayUtil::diff($trackIds, \array_keys($tracksById));

		// Log the event if any of the requested track IDs were not found. Throw an error only if none of the requested track IDs were found,
		// to allow for partial success in case of multiple IDs. The likely reason for some IDs not being found is that the client is scrobbling
		// old plays from its local history and some of the tracks have been deleted since then.
		if (\count($invalidTrackIds) > 0) {
			$this->logger->warning('Scrobble request with some invalid track IDs: ' . \json_encode($invalidTrackIds));
			if (\count($tracks) === 0) {
				throw new SubsonicException('No track(s) found with ID(s): ' . \json_encode($invalidTrackIds), 70);
			}
		}

		// Some clients make multiple calls to this method in so rapid succession that they get executed
		// in parallel. Enforce serial execution of the critical section.
		$mutex = $this->concurrency->mutexReserve($userId, 'scrobble');

		try {
			foreach ($trackIds as $index => $trackId) {
				// Some of the track IDs may be invalid/obsolete, just skip those. The looping happens in the same order as the IDs were passed in,
				// to properly match the timestamps from the $time and handle any duplicate IDs.
				if (isset($tracksById[$trackId])) {
					if (isset($time[$index])) {
						$timestamp = \substr($time[$index], 0, -3); // cut down from milliseconds to seconds
						$timeOfPlay = new \DateTime('@' . $timestamp);
					} else {
						$timeOfPlay = null;
					}

					if ($submission) {
						$this->scrobbler->recordTrackPlayed($tracksById[$trackId], $c, $timeOfPlay);
					} else {
						$this->scrobbler->setNowPlaying($tracksById[$trackId], $c, $timeOfPlay);
					}
				}
			}
		} catch (\Exception $ex) {
			// We don't expect anything to actually throw within the `try` block, but it's added just
			// in case so that we don't get a dead-lock in case the unexpected happens (although the
			// semaphore auto-release should prevent the dead-lock anyway).
			$this->logger->error('Unexpected exception: ' . $ex->getMessage());
		}

		$this->concurrency->mutexRelease($mutex);

		return [];
	}

	#[SubsonicAPI]
	protected function star(array $id, array $albumId, array $artistId) : array {
		$targetIds = self::parseStarringParameters($id, $albumId, $artistId);
		$userId = $this->user();

		$this->trackBusinessLayer->setStarred($targetIds['tracks'], $userId);
		$this->albumBusinessLayer->setStarred($targetIds['albums'], $userId);
		$this->artistBusinessLayer->setStarred($targetIds['artists'], $userId);
		$this->podcastChannelBusinessLayer->setStarred($targetIds['podcast_channels'], $userId);
		$this->podcastEpisodeBusinessLayer->setStarred($targetIds['podcast_episodes'], $userId);

		return [];
	}

	#[SubsonicAPI]
	protected function unstar(array $id, array $albumId, array $artistId) : array {
		$targetIds = self::parseStarringParameters($id, $albumId, $artistId);
		$userId = $this->user();

		$this->trackBusinessLayer->unsetStarred($targetIds['tracks'], $userId);
		$this->albumBusinessLayer->unsetStarred($targetIds['albums'], $userId);
		$this->artistBusinessLayer->unsetStarred($targetIds['artists'], $userId);
		$this->podcastChannelBusinessLayer->unsetStarred($targetIds['podcast_channels'], $userId);
		$this->podcastEpisodeBusinessLayer->unsetStarred($targetIds['podcast_episodes'], $userId);

		return [];
	}

	#[SubsonicAPI]
	protected function setRating(string $id, int $rating) : array {
		$rating = (int)Util::limit($rating, 0, 5);
		[$type, $entityId] = self::parseEntityId($id);

		switch ($type) {
			case Track::PREFIX:
				$bLayer = $this->trackBusinessLayer;
				break;
			case Album::PREFIX:
				$bLayer = $this->albumBusinessLayer;
				break;
			case Artist::PREFIX:
				$bLayer = $this->artistBusinessLayer;
				break;
			case PodcastEpisode::PREFIX:
				$bLayer = $this->podcastEpisodeBusinessLayer;
				break;
			case self::FOLDER_PREFIX:
				throw new SubsonicException('Rating folders is not supported', 0);
			default:
				throw new SubsonicException("Unexpected ID format: $id", 0);
		}

		$bLayer->setRating($entityId, $rating, $this->user());

		return [];
	}

	#[SubsonicAPI]
	protected function getStarred() : array {
		$starred = $this->doGetStarred();
		return $this->searchResponse('starred', $starred, /*$useNewApi=*/false);
	}

	#[SubsonicAPI]
	protected function getStarred2() : array {
		$starred = $this->doGetStarred();
		return $this->searchResponse('starred2', $starred, /*$useNewApi=*/true);
	}

	#[SubsonicAPI]
	protected function getVideos() : array {
		// Feature not supported, return an empty list
		return [
			'videos' => [
				'video' => []
			]
		];
	}

	#[SubsonicAPI]
	protected function getPodcasts(?string $id, bool $includeEpisodes = true) : array {
		if ($id !== null) {
			$id = self::ripIdPrefix($id);
			$channel = $this->podcastService->getChannel($id, $this->user(), $includeEpisodes);
			if ($channel === null) {
				throw new SubsonicException('Requested channel not found', 70);
			}
			$channels = [$channel];
		} else {
			$channels = $this->podcastService->getAllChannels($this->user(), $includeEpisodes);
		}

		return [
			'podcasts' => [
				'channel' => \array_map(fn ($c) => $c->toSubsonicApi(), $channels)
			]
		];
	}

	/**
	 * OpenSubsonic extension
	 */
	#[SubsonicAPI]
	protected function getPodcastEpisode(string $id) : array {
		$id = self::ripIdPrefix($id);
		$episode = $this->podcastService->getEpisode($id, $this->user());

		if ($episode === null) {
			throw new SubsonicException('Requested episode not found', 70);
		}

		return [
			'podcastEpisode' => $episode->toSubsonicApi()
		];
	}

	#[SubsonicAPI]
	protected function getNewestPodcasts(int $count = 20) : array {
		$episodes = $this->podcastService->getLatestEpisodes($this->user(), $count);

		return [
			'newestPodcasts' => [
				'episode' => \array_map(fn ($e) => $e->toSubsonicApi(), $episodes)
			]
		];
	}

	#[SubsonicAPI]
	protected function refreshPodcasts() : array {
		$this->podcastService->updateAllChannels($this->user());
		return [];
	}

	#[SubsonicAPI]
	protected function createPodcastChannel(string $url) : array {
		$result = $this->podcastService->subscribe($url, $this->user());

		switch ($result['status']) {
			case PodcastService::STATUS_OK:
				return [];
			case PodcastService::STATUS_INVALID_URL:
				throw new SubsonicException("Invalid URL $url", 0);
			case PodcastService::STATUS_INVALID_RSS:
				throw new SubsonicException("The document at URL $url is not a valid podcast RSS feed", 0);
			case PodcastService::STATUS_ALREADY_EXISTS:
				throw new SubsonicException('User already has this podcast channel subscribed', 0);
			default:
				throw new SubsonicException("Unexpected status code {$result['status']}", 0);
		}
	}

	#[SubsonicAPI]
	protected function deletePodcastChannel(string $id) : array {
		$id = self::ripIdPrefix($id);
		$status = $this->podcastService->unsubscribe($id, $this->user());

		switch ($status) {
			case PodcastService::STATUS_OK:
				return [];
			case PodcastService::STATUS_NOT_FOUND:
				throw new SubsonicException('Channel to be deleted not found', 70);
			default:
				throw new SubsonicException("Unexpected status code $status", 0);
		}
	}

	#[SubsonicAPI]
	protected function getBookmarks() : array {
		$userId = $this->user();
		$bookmarkNodes = [];
		$bookmarks = $this->bookmarkBusinessLayer->findAll($userId);

		foreach ($bookmarks as $bookmark) {
			$node = $bookmark->toSubsonicApi();
			$entryId = $bookmark->getEntryId();
			$type = $bookmark->getType();

			try {
				if ($type === Bookmark::TYPE_TRACK) {
					$track = $this->trackBusinessLayer->find($entryId, $userId);
					$node['entry'] = $this->trackToApi($track);
				} elseif ($type === Bookmark::TYPE_PODCAST_EPISODE) {
					$node['entry'] = $this->podcastEpisodeBusinessLayer->find($entryId, $userId)->toSubsonicApi();
				} else {
					$this->logger->warning("Bookmark {$bookmark->getId()} had unexpected entry type $type");
				}
				$bookmarkNodes[] = $node;
			} catch (BusinessLayerException $e) {
				$this->logger->warning("Bookmarked entry with type $type and id $entryId not found");
			}
		}

		return ['bookmarks' => ['bookmark' => $bookmarkNodes]];
	}

	#[SubsonicAPI]
	protected function createBookmark(string $id, int $position, ?string $comment) : array {
		[$type, $entityId] = self::parseBookmarkIdParam($id);
		$this->bookmarkBusinessLayer->addOrUpdate($this->user(), $type, $entityId, $position, $comment);
		return [];
	}

	#[SubsonicAPI]
	protected function deleteBookmark(string $id) : array {
		[$type, $entityId] = self::parseBookmarkIdParam($id);

		$bookmark = $this->bookmarkBusinessLayer->findByEntry($type, $entityId, $this->user());
		$this->bookmarkBusinessLayer->delete($bookmark->getId(), $this->user());

		return [];
	}

	#[SubsonicAPI]
	protected function getPlayQueue() : array {
		$queueByIndex = $this->getPlayQueueByIndex();
		$queue = $queueByIndex['playQueueByIndex'];

		// Replace the property `currentIndex` with `current`
		if (isset($queue['currentIndex'])) {
			$queue['current'] = $queue['entry'][$queue['currentIndex']]['id'] ?? null;
			unset($queue['currentIndex']);
		}

		return ['playQueue' => $queue];
	}

	/**
	 * OpenSubsonic extension
	 */
	#[SubsonicAPI]
	protected function getPlayQueueByIndex() : array {
		/** @var array|false $playQueue */
		$playQueue = \json_decode($this->configManager->getUserValue($this->user(), $this->appName, 'play_queue', 'false'), true);

		if (!$playQueue) {
			return ['playQueueByIndex' => []];
		}

		// If the queue was saved on a legacy version, then it will still have `current` instead of `currentIndex` => convert if necessary
		if (!isset($playQueue['currentIndex'])) {
			$index = \array_search($playQueue['current'] ?? null, $playQueue['entry']);
			$playQueue['currentIndex'] = ($index === false) ? null : $index;
			unset($playQueue['current']);
		}

		// Convert IDs to full entry items
		$apiEntries = $this->apiEntryIdsToApiEntries($playQueue['entry']);

		// In case any unsupported or non-existing entries were removed by the apiEntryIdsToApiEntries above,
		// the array $apiEntries is now sparse. We need to compact it and adjust the currentIndex accordingly.
		if (\count($apiEntries) != \count($playQueue['entry']) && $playQueue['currentIndex'] !== null) {
			$newIndex = \array_search($playQueue['currentIndex'], \array_keys($apiEntries));
			// Even edgier edge case is when the currentIndex is no longer present after the filtering. In that case, reset the index and position to the beginning.
			if ($newIndex === false) {
				$newIndex = (\count($apiEntries) > 0) ? 0 : null;
				unset($playQueue['position']);
			}

			$playQueue['currentIndex'] = $newIndex;
			$apiEntries = \array_values($apiEntries);
		}

		$playQueue['entry'] = $apiEntries;
		return ['playQueueByIndex' => $playQueue];
	}

	#[SubsonicAPI]
	protected function savePlayQueue(array $id, string $c, ?string $current = null, ?int $position = null) : array {
		if ($current === null && !empty($id)) {
			throw new SubsonicException('Parameter `current` is required for a non-empty queue', 10);
		}

		if ($current === null) {
			$currentIdx = null;
		} else {
			$currentIdx = \array_search($current, $id);
			if ($currentIdx === false) {
				throw new SubsonicException('Parameter `current` must be among the listed `id`', 0);
			} else {
				\assert(\is_int($currentIdx)); // technically, $currentIdx could be a string here but that should never happen
			}
		}

		return $this->savePlayQueueByIndex($id, $c, $currentIdx, $position);
	}

	/**
	 * OpenSubsonic extension
	 */
	#[SubsonicAPI]
	protected function savePlayQueueByIndex(array $id, string $c, ?int $currentIndex = null, ?int $position = null) : array {
		if ($currentIndex === null && !empty($id)) {
			throw new SubsonicException('Parameter `currentIndex` is required for a non-empty queue', 10);
		}

		if ($currentIndex !== null && ($currentIndex < 0 || $currentIndex >= \count($id))) {
			// The error code 10 doesn't actually make sense here but it's mandated by the OpenSubsonic API specification
			throw new SubsonicException('Parameter `currentIndex` must be a valid index within `id`', 10);
		}

		$now = new \DateTime();
		$playQueue = [
			'entry'        => $id,
			'changedBy'    => $c,
			'position'     => $position,
			'currentIndex' => $currentIndex,
			'changed'      => Util::formatZuluDateTime($now),
			'username'     => $this->user()
		];

		$playQueueJson = \json_encode($playQueue, \JSON_THROW_ON_ERROR);
		$this->configManager->setUserValue($this->user(), $this->appName, 'play_queue', $playQueueJson);

		return [];
	}

	#[SubsonicAPI]
	protected function getScanStatus() : array {
		return ['scanStatus' => [
			'scanning' => false,
			'count'    => $this->trackBusinessLayer->count($this->user())
		]];
	}

	#[SubsonicAPI]
	protected function getNowPlaying() : array {
		// Note: This is documented to return latest play of all users on the server but we don't want to
		// provide access to other people's data => Always return just this user's data.
		$apiTracks = [];
		try {
			$nowPlaying = $this->trackBusinessLayer->getNowPlaying($this->user());
			if ($nowPlaying !== null) {
				$now = new \DateTime();
				$apiTrack = $this->trackToApi($nowPlaying['track']);
				$apiTrack['username'] = $this->user();
				$apiTrack['minutesAgo'] = (int)(($now->getTimestamp() - $nowPlaying['timeOfPlay']) / 60);
				$apiTrack['playerId'] = 0; // dummy
				$apiTrack['playerName'] = $nowPlaying['client'];
				$apiTracks[] = $apiTrack;
			}
		} catch (BusinessLayerException $e) {
			$this->logger->warning($e->getMessage());
		}

		return ['nowPlaying' => ['entry' => $apiTracks]];
	}

	#[SubsonicAPI]
	protected function getOpenSubsonicExtensions() : array {
		return ['openSubsonicExtensions' => [
			[ 'name' => 'apiKeyAuthentication', 'versions' => [1] ],
			[ 'name' => 'formPost', 'versions' => [1] ],
			[ 'name' => 'getPodcastEpisode', 'versions' => [1] ],
			[ 'name' => 'songLyrics', 'versions' => [1] ],
			[ 'name' => 'indexBasedQueue', 'versions' => [1] ],
			[ 'name' => 'topSongsByArtistId', 'versions' => [1] ],
			[ 'name' => 'songListsNCM', 'versions' => [1] ], // proprietary
		]];
	}

	/* -------------------------------------------------------------------------
	 * Helper methods
	 * -------------------------------------------------------------------------
	 */
	private function doDownload(
		string $id,
		?string $format,
		?int $maxBitrate,
	): Response {
		if (
			$format === AudioTranscodeResponse::FLAC
			&& $maxBitrate !== null
			&& $maxBitrate !== 0
		) {
			return $this->subsonicErrorResponse(
				0,
				'Cannot limit bitrate when requesting a lossless format',
			);
		}
		[$type, $entityId] = self::parseEntityId($id);
		if ($type === Track::PREFIX) {
			$track = $this->trackBusinessLayer->find($entityId, $this->user());
			$file = $this->getFilesystemNode($track->getFileId());

			if ($file instanceof File) {
				return $this->transcodeService->responseForTrack($track, $file, $format, $maxBitrate);
			} else {
				return $this->subsonicErrorResponse(70, 'file not found');
			}
		} elseif ($type === PodcastEpisode::PREFIX) {
			$episode = $this->podcastService->getEpisode(
				$entityId,
				$this->user(),
			);
			if ($episode instanceof PodcastEpisode) {
				return new RedirectResponse($episode->getStreamUrl());
			} else {
				return $this->subsonicErrorResponse(70, 'episode not found');
			}
		} else {
			return $this->subsonicErrorResponse(
				0,
				"id of type $type not supported",
			);
		}
	}

	private static function ensureParamHasValue(string $paramName, string|int|null $paramValue) : void {
		if ($paramValue === null || $paramValue === '') {
			throw new SubsonicException("Required parameter '$paramName' missing", 10);
		}
	}

	private static function parseBookmarkIdParam(string $id) : array {
		[$typeName, $entityId] = self::parseEntityId($id);

		if ($typeName === Track::PREFIX) {
			$type = Bookmark::TYPE_TRACK;
		} elseif ($typeName === PodcastEpisode::PREFIX) {
			$type = Bookmark::TYPE_PODCAST_EPISODE;
		} else {
			throw new SubsonicException("Unsupported ID format $id", 0);
		}

		return [$type, $entityId];
	}

	/**
	 * Parse parameters used in the `star` and `unstar` API methods
	 * @return array{tracks: int[], albums: int[], artists: int[], podcast_channels: int[], podcast_episodes: int[]}
	 */
	private static function parseStarringParameters(array $ids, array $albumIds, array $artistIds) : array {
		// album IDs from newer clients
		$albumIds = \array_map([self::class, 'ripIdPrefix'], $albumIds);

		// artist IDs from newer clients
		$artistIds = \array_map([self::class, 'ripIdPrefix'], $artistIds);

		// Song IDs from newer clients and song/folder/album/artist IDs from older clients are all packed in $ids.
		// Also podcast IDs may come there; that is not documented part of the API but at least DSub does that.

		$trackIds = [];
		$channelIds = [];
		$episodeIds = [];

		foreach ($ids as $prefixedId) {
			[$type, $id] = self::parseEntityId($prefixedId);

			if ($type == Track::PREFIX) {
				$trackIds[] = $id;
			} elseif ($type == Album::PREFIX) {
				$albumIds[] = $id;
			} elseif ($type == Artist::PREFIX) {
				$artistIds[] = $id;
			} elseif ($type == PodcastChannel::PREFIX) {
				$channelIds[] = $id;
			} elseif ($type == PodcastEpisode::PREFIX) {
				$episodeIds[] = $id;
			} elseif ($type == self::FOLDER_PREFIX) {
				throw new SubsonicException('Starring folders is not supported', 0);
			} else {
				throw new SubsonicException("Unexpected ID format: $prefixedId", 0);
			}
		}

		return [
			'tracks'           => $trackIds,
			'albums'           => $albumIds,
			'artists'          => $artistIds,
			'podcast_channels' => $channelIds,
			'podcast_episodes' => $episodeIds
		];
	}

	private function user() : string {
		if ($this->userId === null) {
			throw new SubsonicException('User authentication required', 10);
		}
		return $this->userId;
	}

	private function getFilesystemNode(int $id) : Node {
		$rootFolder = $this->librarySettings->getFolder($this->user());
		$nodes = $rootFolder->getById($id);

		if (\count($nodes) != 1) {
			throw new SubsonicException('file not found', 70);
		}

		return $nodes[0];
	}

	private function nameWithoutArticle(?string $name) : ?string {
		return StringUtil::splitPrefixAndBasename($name, $this->ignoredArticles)['basename'];
	}

	private static function getIndexingChar(?string $name) : string {
		// For unknown artists, use '?'
		$char = '?';

		if (!empty($name)) {
			$char = \mb_convert_case(\mb_substr($name, 0, 1), MB_CASE_UPPER);
		}
		// Bundle all numeric characters together
		if (\is_numeric($char)) {
			$char = '#';
		}

		return $char;
	}

	private function getSubFoldersAndTracks(Folder $folder) : array {
		$nodes = $folder->getDirectoryListing();
		$subFolders = \array_filter($nodes, fn ($n)
			=> ($n instanceof Folder) && $this->librarySettings->pathBelongsToMusicLibrary($n->getPath(), $this->user())
		);

		$tracks = $this->trackBusinessLayer->findAllByFolder($folder->getId(), $this->user());

		return [$subFolders, $tracks];
	}

	private function getIndexesForFolders() : array {
		$rootFolder = $this->librarySettings->getFolder($this->user());

		[$subFolders, $tracks] = $this->getSubFoldersAndTracks($rootFolder);

		$indexes = [];
		foreach ($subFolders as $folder) {
			$sortName = $this->nameWithoutArticle($folder->getName());
			$indexes[self::getIndexingChar($sortName)][] = [
				'sortName' => $sortName,
				'artist'   => [
					'name' => $folder->getName(),
					'id'   => self::FOLDER_PREFIX . '-' . $folder->getId()
				]
			];
		}
		\ksort($indexes, SORT_LOCALE_STRING);

		$folders = [];
		foreach ($indexes as $indexChar => $bucketArtists) {
			ArrayUtil::sortByColumn($bucketArtists, 'sortName');
			$folders[] = ['name' => $indexChar, 'artist' => \array_column($bucketArtists, 'artist')];
		}

		return ['indexes' => [
			'ignoredArticles' => \implode(' ', $this->ignoredArticles),
			'index'           => $folders,
			'child'           => $this->tracksToApi($tracks)
		]];
	}

	private function getMusicDirectoryForFolder(int $id) : array {
		$folder = $this->getFilesystemNode($id);

		if (!($folder instanceof Folder)) {
			throw new SubsonicException("$id is not a valid folder", 70);
		}

		[$subFolders, $tracks] = $this->getSubFoldersAndTracks($folder);

		$children = \array_merge(
			\array_map([$this, 'folderToApi'], $subFolders),
			$this->tracksToApi($tracks)
		);

		$content = [
			'directory' => [
				'id'    => self::FOLDER_PREFIX . '-' . $folder->getId(),
				'name'  => $folder->getName(),
				'child' => $children
			]
		];

		// Parent folder ID is included if and only if the parent folder is not the top level
		$rootFolderId = $this->librarySettings->getFolder($this->user())->getId();
		$parentFolderId = $folder->getParent()->getId();
		if ($rootFolderId != $parentFolderId) {
			$content['directory']['parent'] = self::FOLDER_PREFIX . '-' . $parentFolderId;
		}

		return $content;
	}

	private function getIndexesForArtists(string $rootElementName = 'indexes', bool $includeAllArtists = false) : array {
		if ($includeAllArtists) {
			$artists = $this->artistBusinessLayer->findAll($this->user(), SortBy::Name);
		} else {
			$artists = $this->artistBusinessLayer->findAllHavingAlbums($this->user(), SortBy::Name);
		}

		$indexes = [];
		foreach ($artists as $artist) {
			$sortName = $this->nameWithoutArticle($artist->getName());
			$indexes[self::getIndexingChar($sortName)][] = ['sortName' => $sortName, 'artist' => $this->artistToApi($artist)];
		}
		\ksort($indexes, SORT_LOCALE_STRING);

		$result = [];
		foreach ($indexes as $indexChar => $bucketArtists) {
			ArrayUtil::sortByColumn($bucketArtists, 'sortName');
			$result[] = ['name' => $indexChar, 'artist' => \array_column($bucketArtists, 'artist')];
		}

		return [$rootElementName => [
			'ignoredArticles' => \implode(' ', $this->ignoredArticles),
			'index'           => $result
		]];
	}

	private function getMusicDirectoryForArtist(int $id) : array {
		$artist = $this->artistBusinessLayer->find($id, $this->user());
		$albums = $this->albumBusinessLayer->findAllByArtist($id, $this->user());

		return [
			'directory' => [
				'id'    => $artist->getPrefixedId(),
				'name'  => $artist->getNameString($this->l10n),
				'child' => \array_map([$this, 'albumToOldApi'], $albums)
			]
		];
	}

	private function getMusicDirectoryForAlbum(int $id) : array {
		$album = $this->albumBusinessLayer->find($id, $this->user());
		$albumName = $album->getNameString($this->l10n);
		$tracks = $this->trackBusinessLayer->findAllByAlbum($id, $this->user());

		return [
			'directory' => [
				'id'     => $album->getPrefixedId(),
				'parent' => $album->getPrefixedAlbumArtistId(),
				'name'   => $albumName,
				'child'  => $this->tracksToApi($tracks)
			]
		];
	}

	private function getMusicDirectoryForPodcastChannel(int $id) : array {
		$channel = $this->podcastService->getChannel($id, $this->user(), /*$includeEpisodes=*/ true);

		if ($channel === null) {
			throw new SubsonicException("Podcast channel $id not found", 0);
		}

		return [
			'directory' => [
				'id'    => $channel->getPrefixedId(),
				'name'  => $channel->getTitle(),
				'child' => \array_map(fn ($e) => $e->toSubsonicApi(), $channel->getEpisodes() ?? [])
			]
		];
	}

	private function folderToApi(Folder $folder) : array {
		return [
			'id'    => self::FOLDER_PREFIX . '-' . $folder->getId(),
			'title' => $folder->getName(),
			'isDir' => true
		];
	}

	private function artistToApi(Artist $artist) : array {
		$id = $artist->getId();

		$result = [
			'name'          => $artist->getNameString($this->l10n),
			'id'            => $id ? $artist->getPrefixedId() : '-1', // getArtistInfo may show artists without ID
			'albumCount'    => $id ? $this->albumBusinessLayer->countByArtist($id) : 0,
			'starred'       => Util::formatZuluDateTime($artist->getStarred()),
			'userRating'    => $artist->getRating() ?: null,
			'averageRating' => $artist->getRating() ?: null,
			'sortName'      => $this->nameWithoutArticle($artist->getName()) ?? '', // OpenSubsonic
			'mediaType'     => 'artist', // OpenSubsonic, only specified for the "old" API but we don't separate the APIs here
			'roles'         => $artist->getRoles(), // OpenSubsonic
			'musicBrainzId' => $artist->getMbid(), // OpenSubsonic
		];

		if (!empty($artist->getCoverFileId())) {
			$result['coverArt'] = $result['id'];
			$result['artistImageUrl'] = $this->artistImageUrl($id);
		}

		return $result;
	}

	/**
	 * The "old API" format is used e.g. in getMusicDirectory and getAlbumList
	 */
	private function albumToOldApi(Album $album) : array {
		$result = $this->albumCommonApiFields($album);

		$result['parent'] = $album->getPrefixedAlbumArtistId();
		$result['title'] = $album->getNameString($this->l10n);
		$result['isDir'] = true;
		$result['mediaType'] = 'album'; // OpenSubsonic

		return $result;
	}

	/**
	 * The "new API" format is used e.g. in getAlbum and getAlbumList2
	 */
	private function albumToNewApi(Album $album) : array {
		$result = $this->albumCommonApiFields($album);

		$result['artistId'] = $album->getPrefixedAlbumArtistId();
		$result['name'] = $album->getNameString($this->l10n);
		$result['songCount'] = $this->trackBusinessLayer->countByAlbum($album->getId());
		$result['duration'] = $this->trackBusinessLayer->totalDurationOfAlbum($album->getId());
		$result['isCompilation'] = $album->getCompilation(); // OpenSubsonic
		$result['recordLabels'] = \array_map(fn ($label) => ['name' => $label->getName()], $album->getRecordLabels() ?? []); // OpenSubsonic

		return $result;
	}

	private function albumCommonApiFields(Album $album) : array {
		$genres = \array_map(
			fn (Genre $genre) => $genre->getNameString($this->l10n),
			$album->getGenres() ?? []
		);

		return [
			'id'            => $album->getPrefixedId(),
			'artist'        => $album->getAlbumArtistNameString($this->l10n),
			'created'       => Util::formatZuluDateTime($album->getCreated()),
			'coverArt'      => empty($album->getCoverFileId()) ? null : $album->getPrefixedId(),
			'starred'       => Util::formatZuluDateTime($album->getStarred()),
			'userRating'    => $album->getRating() ?: null,
			'averageRating' => $album->getRating() ?: null,
			'year'          => $album->getYear(),
			'genre'         => \implode(', ', $genres) ?: null,
			'genres'        => \array_map(fn ($name) => ['name' => $name], $genres), // OpenSubsonic
			'sortName'      => $this->nameWithoutArticle($album->getName()) ?? '', // OpenSubsonic
			'musicBrainzId' => $album->getMbid(), // OpenSubsonic
		];
	}

	/**
	 * @param Track[] $tracks
	 */
	private function tracksToApi(array $tracks) : array {
		$userId = $this->user();
		$musicFolder = $this->librarySettings->getFolder($userId);
		$isLegacyClient = \in_array($this->client, ['DSub', 'android']); // 'android' is used by the original Subsonic Music Streamer app
		$this->fileSystemService->injectFolderPathsToTracks($tracks, $userId, $musicFolder);
		$this->albumBusinessLayer->injectAlbumsToTracks($tracks, $userId);
		return \array_map(fn ($t) => $t->toSubsonicApi($this->l10n, $this->ignoredArticles, $isLegacyClient), $tracks);
	}

	private function trackToApi(Track $track) : array {
		return $this->tracksToApi([$track])[0];
	}

	/**
	 * @param PodcastEpisode[] $episodes
	 */
	private function podcastEpisodesToApi(array $episodes) : array {
		return \array_map(fn (PodcastEpisode $p) => $p->toSubsonicApi(), $episodes);
	}

	/**
	 * @param string[] $entryIds A possibly mixed array of IDs like "track-123" or "podcast_episode-45"
	 * @return array Entries in the API format. The array may be sparse, in case there were any unsupported/invalid IDs.
	 */
	private function apiEntryIdsToApiEntries(array $entryIds) : array {
		$parsedEntries = \array_map([self::class, 'parseEntityId'], $entryIds);

		$typeHandlers = [
			[
				Track::PREFIX,
				[$this->trackBusinessLayer, 'findById'],
				[$this, 'tracksToApi']
			],
			[
				PodcastEpisode::PREFIX,
				[$this->podcastEpisodeBusinessLayer, 'findById'],
				[$this, 'podcastEpisodesToApi']
			]
		];

		/** @var array{'tr': Track[], 'pe': PodcastEpisode[]} $apiEntriesLut */
		$apiEntriesLut = \array_merge([], ...\array_map(
			function ($handlers) use ($parsedEntries) {
				[$type, $lookupFn, $toApiFn] = $handlers;
				$typeEntryIds = \array_map(
					fn ($entry) => $entry[1],
					\array_filter($parsedEntries, fn ($parsedEntry) => $parsedEntry[0] === $type)
				);

				$entryInstances = $lookupFn($typeEntryIds, $this->user());

				return [
					$type => $toApiFn(ArrayUtil::createIdLookupTable($entryInstances))
				];
			},
			$typeHandlers
		));

		return \array_filter(\array_map(
			function ($parsedEntry) use ($apiEntriesLut) {
				[$type, $id] = $parsedEntry;
				return $apiEntriesLut[$type][$id] ?? false;
			},
			$parsedEntries
		));
	}

	/**
	 * Common logic for getAlbumList, getAlbumList2, and getSongList.
	 * @return Album[]|Track[]
	 */
	private function getListByCriteria(
			string $listName, AlbumBusinessLayer|TrackBusinessLayer $businessLayer, string $type, ?string $genre, ?int $fromYear, ?int $toYear, int $size, int $offset) : array {
		$size = \min($size, 500); // the API spec limits the maximum amount to 500
		$userId = $this->user();

		switch ($type) {
			case 'random':
				$allEntities = $businessLayer->findAll($userId);
				$indices = $this->random->getIndices(\count($allEntities), $offset, $size, $userId, "subsonic_$listName");
				return ArrayUtil::multiGet($allEntities, $indices);
			case 'starred':
				return $businessLayer->findAllStarred($userId, $size, $offset);
			case 'alphabeticalByName':
				return $businessLayer->findAll($userId, SortBy::Name, $size, $offset);
			case 'alphabeticalByArtist':
				return $businessLayer->findAll($userId, SortBy::Parent, $size, $offset);
			case 'byGenre':
				self::ensureParamHasValue('genre', $genre);
				return $this->findByGenreName($businessLayer, $genre, $size, $offset);
			case 'byYear':
				self::ensureParamHasValue('fromYear', $fromYear);
				self::ensureParamHasValue('toYear', $toYear);
				return $this->findByYearRange($businessLayer, $fromYear, $toYear, $userId, $size, $offset);
			case 'newest':
				return $businessLayer->findAll($userId, SortBy::Newest, $size, $offset);
			case 'frequent':
				return $businessLayer->findFrequentPlay($userId, $size, $offset);
			case 'recent':
				return $businessLayer->findRecentPlay($userId, $size, $offset);
			case 'highest':
				return $businessLayer->findAllRated($userId, $size, $offset);
			default:
				throw new SubsonicException("List type '$type' is not supported", 0);
		}
	}

	/**
	 * Given any entity ID like 'tr-123' or 'al-2' or 'ar-3' or 'dir-4', return the matching numeric artist identifier
	 * if possible (may be e.g. performer of the track or album, or an artist with a name matching the folder name)
	 */
	private function getArtistIdFromEntityId(string $entityId) : ?int {
		[$type, $id] = self::parseEntityId($entityId);
		$userId = $this->user();

		switch ($type) {
			case Artist::PREFIX:
				return $id;
			case Album::PREFIX:
				return $this->albumBusinessLayer->find($id, $userId)->getAlbumArtistId();
			case Track::PREFIX:
				return $this->trackBusinessLayer->find($id, $userId)->getArtistId();
			case self::FOLDER_PREFIX:
				$folder = $this->librarySettings->getFolder($userId)->getById($id)[0] ?? null;
				if ($folder !== null) {
					$artist = $this->artistBusinessLayer->findAllByName($folder->getName(), $userId)[0] ?? null;
					if ($artist !== null) {
						return $artist->getId();
					}
				}
				break;
		}

		return null;
	}

	/**
	 * Common logic for getArtistInfo and getArtistInfo2
	 */
	private function doGetArtistInfo(string $rootName, string $id, bool $includeNotPresent) : Response {
		$content = [];

		$userId = $this->user();
		$artistId = $this->getArtistIdFromEntityId($id);
		if ($artistId !== null) {
			$info = $this->lastfmService->getArtistInfo($artistId, $userId);

			if (isset($info['artist'])) {
				$content = [
					'biography'     => $info['artist']['bio']['summary'],
					'lastFmUrl'     => $info['artist']['url'],
					'musicBrainzId' => $info['artist']['mbid'] ?? null
				];

				$similarArtists = $this->lastfmService->getSimilarArtists($artistId, $userId, $includeNotPresent);
				$content['similarArtist'] = \array_map([$this, 'artistToApi'], $similarArtists);
			}

			$artist = $this->artistBusinessLayer->find($artistId, $userId);
			if ($artist->getCoverFileId() !== null) {
				$content['largeImageUrl'] = $this->artistImageUrl($artistId);
			}
		}

		// return empty object instead of empty array if no details were found
		if (empty($content)) {
			$content = new \stdClass;
		}

		// This method is unusual in how it uses non-attribute elements in the response. On the other hand,
		// all the details of the <similarArtist> elements are rendered as attributes.
		$attributeKeys = ['similarArtist.*'];

		return $this->subsonicResponse([$rootName => $content], $attributeKeys);
	}

	/**
	 * Given any entity ID like 'tr-123' or 'al-2' or 'dir-4', return the matching numeric album identifier if possible
	 * (may be e.g. host album of the track or album with a name matching the folder name)
	 */
	private function getAlbumIdFromEntityId(string $entityId) : ?int {
		[$type, $id] = self::parseEntityId($entityId);
		$userId = $this->user();

		switch ($type) {
			case Album::PREFIX:
				return $id;
			case Track::PREFIX:
				return $this->trackBusinessLayer->find($id, $userId)->getAlbumId();
			case self::FOLDER_PREFIX:
				$folder = $this->librarySettings->getFolder($userId)->getById($id)[0] ?? null;
				if ($folder !== null) {
					$album = $this->albumBusinessLayer->findAllByName($folder->getName(), $userId)[0] ?? null;
					if ($album !== null) {
						return $album->getId();
					}
				}
				break;
		}

		return null;
	}

	/**
	 * Common logic for getAlbumInfo and getAlbumInfo2
	 */
	private function doGetAlbumInfo(string $id) : Response {
		$albumId = $this->getAlbumIdFromEntityId($id);
		if ($albumId === null) {
			throw new SubsonicException("Unexpected ID format: $id", 0);
		}

		$info = $this->lastfmService->getAlbumInfo($albumId, $this->user());

		if (isset($info['album'])) {
			$content = [
				'notes'         => $info['album']['wiki']['summary'] ?? null,
				'lastFmUrl'     => $info['album']['url'],
				'musicBrainzId' => $info['album']['mbid'] ?? null
			];

			foreach ($info['album']['image'] ?? [] as $imageInfo) {
				if (!empty($imageInfo['size'])) {
					$content[$imageInfo['size'] . 'ImageUrl'] = $imageInfo['#text'];
				}
			}
		} else {
			$content = new \stdClass;
		}

		// This method is unusual in how it uses non-attribute elements in the response.
		return $this->subsonicResponse(['albumInfo' => $content], []);
	}

	/**
	 * Common logic for getSimilarSongs and getSimilarSongs2
	 */
	private function doGetSimilarSongs(string $rootName, string $id, int $count) : array {
		$userId = $this->user();
		$artistId = $this->getArtistIdFromEntityId($id);

		if ($artistId === null) {
			throw new SubsonicException("Id $id has a type not supported on getSimilarSongs", 0);
		}

		$artists = $this->lastfmService->getSimilarArtists($artistId, $userId);
		$artists[] = $this->artistBusinessLayer->find($artistId, $userId);

		// Get all songs by the found artists
		$songs = [];
		foreach ($artists as $artist) {
			$songs = \array_merge($songs, $this->trackBusinessLayer->findAllByArtist($artist->getId(), $userId));
		}

		// Randomly select the desired number of songs
		$songs = $this->random->pickItems($songs, $count);

		return [$rootName => [
			'song' => $this->tracksToApi($songs)
		]];
	}

	/**
	 * Common logic for search2 and search3
	 * @return array{artists: Artist[], albums: Album[], tracks: Track[]}
	 */
	private function doSearch(string $query, int $artistCount, int $artistOffset,
			int $albumCount, int $albumOffset, int $songCount, int $songOffset) : array {

		$userId = $this->user();

		// The searches support '*' as a wildcard. Convert those to the SQL wildcard '%' as that's what the business layer searches support.
		$query = \str_replace('*', '%', $query);

		return [
			'artists' => $this->artistBusinessLayer->findAllByName($query, $userId, MatchMode::Substring, $artistCount, $artistOffset),
			'albums'  => $this->albumBusinessLayer->findAllByNameRecursive($query, $userId, $albumCount, $albumOffset),
			'tracks'  => $this->trackBusinessLayer->findAllByNameRecursive($query, $userId, $songCount, $songOffset)
		];
	}

	/**
	 * Common logic for getStarred and getStarred2
	 */
	private function doGetStarred() : array {
		$userId = $this->user();
		return [
			'artists' => $this->artistBusinessLayer->findAllStarred($userId),
			'albums'  => $this->albumBusinessLayer->findAllStarred($userId),
			'tracks'  => $this->trackBusinessLayer->findAllStarred($userId)
		];
	}

	/**
	 * Common response building logic for search2, search3, getStarred, and getStarred2
	 * @param string $title Name of the main node in the response message
	 * @param array $results Search results with keys 'artists', 'albums', and 'tracks'
	 * @param bool $useNewApi Set to true for search3 and getStarred2. There is a difference
	 *                        in the formatting of the album nodes.
	 */
	private function searchResponse(string $title, array $results, bool $useNewApi) : array {
		$albumMapFunc = $useNewApi ? 'albumToNewApi' : 'albumToOldApi';

		return [$title => [
			'artist' => \array_map([$this, 'artistToApi'], $results['artists']),
			'album'  => \array_map([$this, $albumMapFunc], $results['albums']),
			'song'   => $this->tracksToApi($results['tracks'])
		]];
	}

	/**
	 * Find albums or tracks by genre name
	 * @return Album[]|Track[]
	 */
	private function findByGenreName(AlbumBusinessLayer|TrackBusinessLayer $businessLayer, string $genreName, ?int $limit = null, ?int $offset = null) : array {
		$genre = $this->findGenreByName($genreName);
		return $genre ? $businessLayer->findAllByGenre($genre->getId(), $this->user(), $limit, $offset) : [];
	}

	private function findGenreByName(string $name) : ?Genre {
		$genreArr = $this->genreBusinessLayer->findAllByName($name, $this->user());
		if (\count($genreArr) == 0 && $name == Genre::unknownNameString($this->l10n)) {
			$genreArr = $this->genreBusinessLayer->findAllByName('', $this->user());
		}
		return \count($genreArr) ? $genreArr[0] : null;
	}

	private function findByYearRange(
			AlbumBusinessLayer|TrackBusinessLayer $businessLayer, int $fromYear, int $toYear, string $userId, ?int $limit, ?int $offset) : array {
		$reverseOrder = false;
		if ($fromYear > $toYear) {
			$reverseOrder = true;
			Util::swap($fromYear, $toYear);
		}

		$entities = $businessLayer->findAllAdvanced(
			'and', [
				['rule' => 'year', 'operator' => '>=', 'input' => $fromYear],
				['rule' => 'year', 'operator' => '<=', 'input' => $toYear]
			],
			$userId
		);

		// Our Mapper interface does not support sorting by year, so we sort and slice the result here in PHP.
		\usort($entities, function ($entity1, $entity2) use ($reverseOrder) {
			return $reverseOrder
				? $entity2->getYear() - $entity1->getYear()
				: $entity1->getYear() - $entity2->getYear();
		});

		if ($limit !== null || $offset !== null) {
			$entities = \array_slice($entities, $offset ?: 0, $limit);
		}

		return $entities;
	}

	private function artistImageUrl(int $id) : string {
		\assert($this->keyId !== null, 'function should not get called without authenticated user');
		$token = $this->imageService->getToken('artist', $id, $this->keyId);
		return $this->urlGenerator->linkToRouteAbsolute(
			'music.ampacheImage.image',
			['object_type' => 'artist', 'object_id' => $id, 'token' => $token, 'size' => CoverService::DO_NOT_CROP_OR_SCALE]
		);
	}

	/**
	 * Given a prefixed ID like 'artist-123' or 'track-45', return the string part and the numeric part.
	 * @return array{0: string, 1: int} Entity type prefix and the numeric part
	 * @throws SubsonicException with code 0 if the \a $id doesn't follow the expected pattern
	 */
	private static function parseEntityId(string $id) : array {
		$parts = \explode('-', $id);
		if (\count($parts) !== 2) {
			throw new SubsonicException("Unexpected ID format: $id", 0);
		}
		$parts[1] = (int)$parts[1];
		return $parts;
	}

	/**
	 * Given a prefixed ID like 'artist-123' or 'track-45', return just the numeric part.
	 */
	private static function ripIdPrefix(string $id) : int {
		return self::parseEntityId($id)[1];
	}

	/**
	 * @param bool|string[] $useAttributes
	 */
	private function subsonicResponse(array $content, bool|array $useAttributes = true, string $status = 'ok') : Response {
		$content['status'] = $status;
		$content['version'] = self::API_VERSION;
		$content['type'] = AppInfo::getFullName();
		$content['serverVersion'] = AppInfo::getVersion();
		$content['openSubsonic'] = true;
		$responseData = ['subsonic-response' => ArrayUtil::rejectRecursive($content, 'is_null')];

		if ($this->format == 'json') {
			$response = new JSONResponse($responseData);
		} elseif ($this->format == 'jsonp') {
			$responseData = \json_encode($responseData);
			$response = new DataDisplayResponse("{$this->callback}($responseData);");
			$response->addHeader('Content-Type', 'text/javascript; charset=UTF-8');
		} else {
			if (\is_array($useAttributes)) {
				$useAttributes[] = 'subsonic-response.*';
			}
			$responseData['subsonic-response']['xmlns'] = 'http://subsonic.org/restapi';
			$response = new XmlResponse($responseData, $useAttributes);
		}

		return $response;
	}

	public function subsonicErrorResponse(int $errorCode, string $errorMessage) : Response {
		return $this->subsonicResponse([
			'error' => [
				'code'    => $errorCode,
				'message' => $errorMessage
			]
		], true, 'failed');
	}
}
