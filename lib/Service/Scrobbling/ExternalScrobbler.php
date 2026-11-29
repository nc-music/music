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

use OCA\Music\AppFramework\Core\Logger;
use OCP\IConfig;
use OCP\Security\ICrypto;

abstract class ExternalScrobbler implements IScrobbler {

	public function __construct(
		protected IConfig $config,
		protected Logger $logger,
		protected ICrypto $crypto,
		protected string $name,
		protected string $identifier,
		protected string $appName,
		private bool $useApiKeyAndSecret,
		private bool $manualTokenEntry,
	) {
	}

	public function usesApiKeyAndSecret() : bool {
		return $this->useApiKeyAndSecret;
	}

	public function usesManualTokenEntry() : bool {
		return $this->manualTokenEntry;
	}

	abstract public function createSession(string $token, string $userId) : void;

	/**
	 * @throws \InvalidArgumentException
	 */
	public function clearSession(string $userId) : void {
		try {
			$this->config->deleteUserValue($userId, $this->appName, $this->identifier . '.scrobbleSessionKey');
		} catch (\InvalidArgumentException $e) {
			$this->logger->error(
				'Could not delete user config "' . $this->identifier . '.scrobbleSessionKey". ' . $e->getMessage()
			);
			throw $e;
		}
	}

	public function getApiSession(string $userId) : ?string {
		$encryptedKey = $this->config->getUserValue($userId, $this->appName, $this->identifier . '.scrobbleSessionKey');
		if (!$encryptedKey) {
			return null;
		}
		$key = $this->crypto->decrypt($encryptedKey, $userId . $this->config->getSystemValue('secret'));
		return $key;
	}

	public function getName() : string {
		return $this->name;
	}

	public function getIdentifier() : string {
		return $this->identifier;
	}

	public function getApiKey() : ?string {
		return $this->config->getSystemValue("music.{$this->identifier}_api_key", null);
	}

	/**
	 * @throws \OCP\HintException if config.php isn't writable
	 */
	public function setApiKey(string $apiKey) : void {
		$this->config->setSystemValue("music.{$this->identifier}_api_key", $apiKey);
	}

	public function getApiSecret() : ?string {
		return $this->config->getSystemValue("music.{$this->identifier}_api_secret", null);
	}

	/**
	 * @throws \OCP\HintException if config.php isn't writable
	 */
	public function setApiSecret(string $apiSecret) : void {
		$this->config->setSystemValue("music.{$this->identifier}_api_secret", $apiSecret);
	}

	public function getTokenRequestUrl(): ?string {
		return null;
	}

	protected function saveApiSession(string $userId, string $sessionValue) : void {
		try {
			$encryptedKey = $this->crypto->encrypt(
				$sessionValue,
				$userId . $this->config->getSystemValue('secret')
			);
			$this->config->setUserValue($userId, $this->appName, $this->identifier . '.scrobbleSessionKey', $encryptedKey);
		} catch (\Exception $e) {
			$this->logger->error('Encryption of scrobble session key failed');
			throw $e;
		}
	}

}
