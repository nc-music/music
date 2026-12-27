<?php declare(strict_types=1);

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Matthew Wells
 * @author Pauli Järvinen <pauli.jarvine@gmail.com>
 * @copyright Matthew Wells 2025
 * @copyright Pauli Järvinen 2026
 */

namespace OCA\Music\Service\Scrobbling;

use DateTime;
use OCA\Music\AppFramework\Core\Logger;
use OCA\Music\BusinessLayer\AlbumBusinessLayer;
use OCA\Music\Db\Track;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;

class LastfmScrobbler extends ExternalScrobbler {

	public function __construct(
		IConfig $config,
		Logger $logger,
		private IURLGenerator $urlGenerator,
		private AlbumBusinessLayer $albumBusinessLayer,
		ICrypto $crypto,
		string $name,
		string $identifier,
		private string $endpoint,
		private string $tokenRequestUrl,
		string $appName,
	) {
		parent::__construct($config, $logger, $crypto, $name, $identifier, $appName, true, false);
	}

	/**
	 * @throws \Exception when curl initialization or session key save fails
	 * @throws ScrobbleServiceException when auth.getSession call fails
	 */
	public function createSession(string $token, string $userId) : string {
		$xml = $this->execRequest($this->generateMethodParams('auth.getSession', ['token' => $token]));

		$status = (string)$xml['status'];
		if ($status !== 'ok') {
			if ($xml instanceof \SimpleXMLElement) {
				$error = (string)$xml->error;
				$code = (int)$xml->error['code'];
			} else {
				$error = 'Empty response';
				$code = 0;
			}
			throw new ScrobbleServiceException($error, $code);
		}
		$sessionValue = (string)$xml->session->key;
		$sessionName = (string)$xml->session->name;

		$this->saveApiSession($userId, $sessionValue, $sessionName);

		return $sessionName;
	}

	public function getApiSessionLink(string $userId) : ?string {
		$name = $this->getApiSessionName($userId);
		return ($name === null) ? null : "https://www.last.fm/user/$name";
	}

	public function recordTrackPlayed(Track $track, string $client, ?\DateTime $timeOfPlay = null) : void {
		$timeOfPlay = $timeOfPlay ?? new \DateTime();
		$userId = $track->getUserId();
		$sessionKey = $this->getApiSession($userId);
		if (!$sessionKey) {
			return;
		}

		if (empty($track->getArtistName())) {
			$this->logger->info("Skip scrobbling track {$track->getId()} '{$track->getTitle()}' with unknown artist to {$this->name}");
			return;
		}

		// Last.fm's docs say a track must be >30 seconds in order to scrobble
		// This scrobbler uses the Last.fm Scrobbler 2.0 spec, so we follow that rule
		// https://www.last.fm/api/scrobbling#when-is-a-scrobble-a-scrobble
		if ($track->getLength() <= 30) {
			$this->logger->info("Track '{$track->getTitle()}' by '{$track->getArtistName()}' is too short to scrobble to {$this->name}");
			return;
		}

		$this->albumBusinessLayer->injectAlbumsToTracks([$track], $userId);
		$scrobbleData = \array_merge([
			'sk'        => $sessionKey,
			'timestamp' => $timeOfPlay->getTimestamp()
		], $this->generateTrackData($track));

		$xml = $this->execRequest($this->generateMethodParams('track.scrobble', $scrobbleData));

		if ((string)$xml['status'] !== 'ok') {
			$this->logger->warning("Failed to scrobble to {$this->name}, error: {$xml->error['code']} '{$xml->error}'");
		}
	}

	public function setNowPlaying(Track $track, string $client, ?DateTime $timeOfPlay = null): void {
		$userId = $track->getUserId();
		$sessionKey = $this->getApiSession($userId);
		if (!$sessionKey) {
			return;
		}

		if (empty($track->getArtistName())) {
			$this->logger->info("Skip setting now playing track {$track->getId()} '{$track->getTitle()}' with unknown artist to {$this->name}");
			return;
		}

		$this->albumBusinessLayer->injectAlbumsToTracks([$track], $userId);
		$nowPlayingData = \array_merge([
			'sk' => $sessionKey
		], $this->generateTrackData($track));
		// Unlike `scrobble`, `updateNowPlaying` does not take a timestamp. The parameters $timeOfPlay and $client
		// inherited from IScrobbler are ignored here.

		$xml = $this->execRequest($this->generateMethodParams('track.updateNowPlaying', $nowPlayingData));

		if ((string)$xml['status'] !== 'ok') {
			$this->logger->warning("Failed to set now playing track on {$this->name}, error: {$xml->error['code']} '{$xml->error}'");
		}
	}

	public function unsetNowPlaying(Track $track, string $client): void {
		$userId = $track->getUserId();
		$sessionKey = $this->getApiSession($userId);
		if (!$sessionKey) {
			return;
		}

		// This API method is not documented in the Last.fm API docs, but it was mentioned in Last.fm's announcement
		// https://support.last.fm/t/api-update-pro-will-not-be-required-to-use-scrobbling-methods/121188
		$xml = $this->execRequest($this->generateMethodParams('track.removeNowPlaying', ['sk' => $sessionKey]));

		if ((string)$xml['status'] !== 'ok') {
			$this->logger->warning("Failed to unset now playing track on {$this->name}, error: {$xml->error['code']} '{$xml->error}'");
		}
	}

	public function getTokenRequestUrl(): ?string {
		$apiKey = $this->getApiKey();
		if (!$apiKey) {
			return null;
		}

		$tokenHandleUrl = $this->urlGenerator->linkToRouteAbsolute('music.scrobbler.handleToken', [
			'serviceIdentifier' => $this->identifier
		]);
		return "{$this->tokenRequestUrl}?api_key={$apiKey}&cb={$tokenHandleUrl}";
	}

	/**
	 * @param array<string, string|array> $params
	 */
	private function generateSignature(array $params) : string {
		\ksort($params);
		$paramString = '';
		foreach ($params as $key => $value) {
			if (\is_array($value)) {
				foreach ($value as $valIdx => $valVal) {
					$paramString .= "{$key}[{$valIdx}]{$valVal}";
				}
			} else {
				$paramString .= $key . $value;
			}
		}

		$paramString .= $this->getApiSecret();
		return \md5($paramString);
	}

	/**
	 * @param array<string, mixed> $moreParams
	 * @return array<string, mixed>
	 */
	private function generateMethodParams(string $method, array $moreParams = [], bool $sign = true) : array {
		$params = \array_merge($moreParams, [
			'method'  => $method,
			'api_key' => $this->getApiKey()
		]);

		if ($sign) {
			$params['api_sig'] = $this->generateSignature($params);
		}

		return $params;
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function execRequest(array $params) : ?\SimpleXMLElement {
		$ch = \curl_init();
		if (!$ch) {
			$this->logger->error('Failed to initialize a curl handle, is the php curl extension installed?');
			throw new \RuntimeException('Unable to initialize a curl handle');
		}
		\curl_setopt($ch, \CURLOPT_URL, $this->endpoint);
		\curl_setopt($ch, \CURLOPT_CONNECTTIMEOUT, 10);
		\curl_setopt($ch, \CURLOPT_POST, true);
		\curl_setopt($ch, \CURLOPT_RETURNTRANSFER, true);
		\curl_setopt($ch, \CURLOPT_POSTFIELDS, \http_build_query($params));
		$xmlString = \curl_exec($ch) ?: '';
		\assert(\is_string($xmlString), 'CURLOPT_RETURNTRANSFER and ?: operator should ensure $xmlString is a string');
		/** @var \SimpleXMLElement|false $xml */
		$xml = \simplexml_load_string($xmlString);
		return $xml ?: null;
	}

	/**
	 * @return array{
	 *	artist: string|null,
	 *	track: string,
	 *	album?: string,
	 *	trackNumber?: int,
	 *	albumArtist?: string
	 * }
	 */
	private function generateTrackData(Track $track) : array {
		$trackData = [
			'artist' => $track->getArtistName(),
			'track'  => $track->getTitle(),
		];

		if (!empty($track->getAlbumName())) {
			$trackData['album'] = $track->getAlbumName();
		}

		if (!empty($track->getNumber())) {
			$trackData['trackNumber'] = $track->getNumber();
		}

		if (!empty($track->getMbidRelTrack())) {
			$trackData['mbid'] = $track->getMbidRelTrack();
		}

		$albumArtistName = $track->getAlbum()?->getAlbumArtistName();
		if (!empty($albumArtistName) && $albumArtistName !== $track->getArtistName()) {
			$trackData['albumArtist'] = $albumArtistName;
		}

		return $trackData;
	}
}
