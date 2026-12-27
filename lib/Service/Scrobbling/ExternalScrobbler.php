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

	/**
	 * @return string the account name associated with the session, for display purposes
	 * @throws \Exception when curl initialization or session key save fails
	 */
	abstract public function createSession(string $token, string $userId) : string;

	/**
	 * @throws \InvalidArgumentException
	 */
	public function clearSession(string $userId) : void {
		try {
			$this->config->deleteUserValue($userId, $this->appName, $this->identifier . '.scrobbleSessionKey');
			$this->config->deleteUserValue($userId, $this->appName, $this->identifier . '.scrobbleSessionName');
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

	public function getApiSessionName(string $userId) : ?string {
		$encryptedName = $this->config->getUserValue($userId, $this->appName, $this->identifier . '.scrobbleSessionName');
		if (!$encryptedName) {
			return null;
		}
		$name = $this->crypto->decrypt($encryptedName, $userId . $this->config->getSystemValue('secret'));
		return $name;
	}

	public abstract function getApiSessionLink(string $userId) : ?string;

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

	protected function saveApiSession(string $userId, string $sessionValue, string $sessionName) : void {
		try {
			$password = $userId . $this->config->getSystemValue('secret');
			$encryptedSessionKey = $this->crypto->encrypt($sessionValue, $password);
			$encryptedSessionName = $this->crypto->encrypt($sessionName, $password); // the scrobbler user name may be pseudonymous, and we consider it sensitive information
			$this->config->setUserValue($userId, $this->appName, $this->identifier . '.scrobbleSessionKey', $encryptedSessionKey);
			$this->config->setUserValue($userId, $this->appName, $this->identifier . '.scrobbleSessionName', $encryptedSessionName);
		} catch (\Exception $e) {
			$this->logger->error('Encryption of scrobble session key failed');
			throw $e;
		}
	}

}
