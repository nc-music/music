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
use OCA\Music\Db\Track;
use OCA\Music\Utility\HttpUtil;
use OCP\IConfig;

class ListenBrainzScrobbler implements IScrobbler {

	public function __construct(
		private IConfig $config,
		private Logger $logger,
		private string $hostUrl = 'https://api.listenbrainz.org',
	) {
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

		$token = $this->config->getUserValue($track->getUserId(), 'music', 'listenbrainz.token');
		if (!$token) {
			$this->logger->debug('ListenBrainz token not set for user ' . $track->getUserId());
			return;
		}

		$data = [
			'listen_type' => $listenType,
			'payload'     => [
				[
					'track_metadata' => [
						'additional_info' => [
							'media_player' => $client,
						],
						'artist_name'  => $track->getArtistName(),
						'track_name'   => $track->getTitle(),
						'release_name' => $track->getAlbumName(),
					],
				],
			],
		];

		if ($timestamp !== null) {
			$data['payload'][0]['listened_at'] = $timestamp;
		}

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
