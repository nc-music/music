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

	public function createSession(string $token, string $userId) : void {
		// For ListenBrainz, the token is already provided by the user and does not require any further processing.
		// We simply store it in the user configuration for future use.
		$this->saveApiSession($userId, $token);
	}

	public function recordTrackPlayed(Track $track, string $client, ?\DateTime $timeOfPlay = null) : void {
		$timestamp = $timeOfPlay ? $timeOfPlay->getTimestamp() : \time();
		$this->submitListen('single', $track, $client, $timestamp);
	}

	public function setNowPlaying(Track $track, string $client, ?\DateTime $timeOfPlay = null) : void {
		// The timestamp must be omitted in the "playing_now" request according the API specification
		$this->submitListen('playing_now', $track, $client, null);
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

		$ch = \curl_init($this->hostUrl . '/1/submit-listens');
		\curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		\curl_setopt($ch, CURLOPT_HTTPHEADER, [
			'Authorization: Token ' . $token,
			'Content-Type: application/json',
			HttpUtil::userAgentHeader(),
		]);
		\curl_setopt($ch, CURLOPT_POSTFIELDS, \json_encode($data));

		$response = \curl_exec($ch);
		if ($response === false) {
			$this->logger->error('Failed to send scrobble: ' . \curl_error($ch));
		} else {
			$httpCode = \curl_getinfo($ch, CURLINFO_HTTP_CODE);
			if ($httpCode !== 200) {
				$this->logger->error("Failed to send scrobble: HTTP $httpCode $response");
			}
		}
	}
}
