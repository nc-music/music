<?php declare(strict_types=1);

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Pauli Järvinen <pauli.jarvinen@gmail.com>
 * @copyright Pauli Järvinen 2020 - 2026
 */

namespace OCA\Music\Db;

/**
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method string getStreamUrl()
 * @method void setStreamUrl(string $url)
 * @method ?string getHomeUrl()
 * @method void setHomeUrl(?string $url)
 */
class RadioStation extends Entity {
	public const PREFIX = 'rs';

	public ?string $name = null;
	public string $streamUrl = '';
	public ?string $homeUrl = null;

	public function getPrefixedId() : string {
		return self::PREFIX . '-' . $this->getId();
	}

	public function toApi() : array {
		return [
			'id'         => $this->getId(),
			'name'       => $this->getName(),
			'stream_url' => $this->getStreamUrl(),
			'home_url'   => $this->getHomeUrl(),
			'created'    => $this->getCreated(),
			'updated'    => $this->getUpdated()
		];
	}

	public function toAmpacheApi(callable $createImageUrl, ?callable $createStreamUrl = null) : array {
		return [
			'id'       => (string)$this->getId(),
			'name'     => $this->getName() ?? $this->getStreamUrl(),
			'url'      => $createStreamUrl ? $createStreamUrl($this) : $this->getStreamUrl(),
			'site_url' => $this->getHomeUrl(),
			'art'      => $createImageUrl($this),
			'has_art'  => false, // art is always a placeholder on radio stations
		];
	}
}
