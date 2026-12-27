<?php declare(strict_types=1);

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Pauli Järvinen <pauli.jarvinen@gmail.com>
 * @copyright Pauli Järvinen 2026
 */

namespace OCA\Music\Service\Scrobbling;

use OCA\Music\AppFramework\Core\Logger;
use OCA\Music\BusinessLayer\AlbumBusinessLayer;
use OCA\Music\BusinessLayer\ArtistBusinessLayer;
use OCA\Music\Db\Track;
use OCA\Music\Utility\ArrayUtil;
use OCA\Music\Utility\HttpUtil;
use OCP\IConfig;
use OCP\Security\ICrypto;

class ListenBrainzScrobbler extends ExternalScrobbler {

	public function __construct(
		IConfig $config,
		Logger $logger,
		ICrypto $crypto,
		string $appName,
		private AlbumBusinessLayer $albumBusinessLayer,
		private ArtistBusinessLayer $artistBusinessLayer,
		private string $hostUrl = 'https://api.listenbrainz.org',
	) {
		parent::__construct($config, $logger, $crypto, 'ListenBrainz', 'listenbrainz', $appName, false, true);
	}

	public function createSession(string $token, string $userId) : string {
		// For ListenBrainz, the token is already provided by the user and does not require any further processing.
		// However, we check the validity of the token by making a request to the ListenBrainz API before saving it.
		// The validation also gives us the account name associated with the token, which we save for display purposes.
		$response = $this->execRequest('/1/validate-token', $token);
		if ($response === null || !isset($response['valid'])) {
			throw new ScrobbleServiceException('Failure on calling the ListenBrainz API.');
		} else if ($response['valid'] !== true) {
			throw new ScrobbleServiceException('Invalid ListenBrainz token provided.');
		}
		$accountName = $response['user_name'] ?? '';
		$this->saveApiSession($userId, $token, $accountName);
		return $accountName;
	}

	public function getApiSessionLink(string $userId) : ?string {
		$name = $this->getApiSessionName($userId);
		return ($name === null) ? null : "https://listenbrainz.org/user/$name";
	}

	public function recordTrackPlayed(Track $track, string $client, ?\DateTime $timeOfPlay = null) : void {
		$timestamp = $timeOfPlay ? $timeOfPlay->getTimestamp() : \time();
		$this->submitListen('single', $track, $client, $timestamp);
	}

	public function setNowPlaying(Track $track, string $client, ?\DateTime $timeOfPlay = null) : void {
		// The timestamp must be omitted in the "playing_now" request according the API specification
		$this->submitListen('playing_now', $track, $client, null);
	}

	public function unsetNowPlaying(Track $track, string $client): void {
		$token = $this->getApiSession($track->getUserId());
		if ($token) {
			$this->execRequest('/1/playing-now/delete', $token, ['client' => $client]);
		}
	}

	private function submitListen(string $listenType, Track $track, string $client, ?int $timestamp) : void {

		$userId = $track->getUserId();
		$token = $this->getApiSession($userId);
		if (!$token) {
			$this->logger->debug("ListenBrainz token not set for user $userId, skipping scrobble");
			return;
		}

		$album = $this->albumBusinessLayer->find($track->getAlbumId(), $userId);
		$artist = $this->artistBusinessLayer->find($track->getArtistId(), $userId);

		$data = [
			'listen_type' => $listenType,
			'payload'     => [
				[
					'listened_at'    => $timestamp,
					'track_metadata' => [
						'artist_name'     => $track->getArtistName(),
						'track_name'      => $track->getTitle(),
						'release_name'    => $track->getAlbumName(),
						'additional_info' => [
							'artist_mbids'       => $artist->getMbid() ? [$artist->getMbid()] : null,
							'release_group_mbid' => $album->getMbidGroup(),
							'release_mbid'       => $album->getMbid(),
							'recording_mbid'     => $track->getMbid(),
							'track_mbid'         => $track->getMbidRelTrack(),
							'tracknumber'        => $track->getNumber(),
							'media_player'       => $client,
							'duration'           => $track->getLength(),
							'label'              => $track->getRecordLabelName(),
						],
					],
				],
			],
		];
		$data = ArrayUtil::rejectRecursive($data, 'is_null');

		$this->execRequest('/1/submit-listens', $token, $data);
	}

	private function execRequest(string $endpoint, string $token, ?array $postData = null) : ?array {
		$ch = \curl_init($this->hostUrl . $endpoint);
		\curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		\curl_setopt($ch, CURLOPT_HTTPHEADER, [
			'Authorization: Token ' . $token,
			'Content-Type: application/json',
			HttpUtil::userAgentHeader(),
		]);

		if ($postData !== null) {
			\curl_setopt($ch, CURLOPT_POSTFIELDS, \json_encode($postData));
		}

		$response = \curl_exec($ch);
		if ($response === false) {
			$this->logger->error("Failed to execute request on endpoint $endpoint: " . \curl_error($ch));
			return null;
		} else {
			$httpCode = \curl_getinfo($ch, CURLINFO_HTTP_CODE);
			if ($httpCode !== 200) {
				$this->logger->error("Endpoint $endpoint returned an error: HTTP $httpCode $response");
				return null;
			}
		}

		\assert(\is_string($response)); // for Scrutinizer, CURLOPT_RETURNTRANSFER guarantees that $response is a string if not false
		return \json_decode($response, true);
	}
}
