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
 * @copyright Pauli Järvinen 2019 - 2026
 */

namespace OCA\Music\Controller;

use OCA\Music\Service\CoverService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\ISession;

class PageController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private CoverService $coverService,
		private IInitialState $initialState,
		private ISession $session,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index() : TemplateResponse {
		// The user ID may be unavailable when the browser restores a previous session. The front-end then
		// reloads the page because of the missing token, see playercontroller.js.
		if ($this->userId !== null) {
			$token = $this->coverService->getAccessToken($this->userId, $this->session);
			$this->initialState->provideInitialState('cover_access_token', $token);
		}

		return new TemplateResponse($this->appName, 'main');
	}
}
