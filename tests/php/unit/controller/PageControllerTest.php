<?php

/**
 * Nextcloud Music app
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 */

namespace OCA\Music\Controller;

use OCA\Music\Service\CoverService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\ISession;

class PageControllerTest extends \PHPUnit\Framework\TestCase {
	public function testIndexProvidesCoverAccessToken() {
		$request = $this->getMockBuilder(IRequest::class)->getMock();
		$session = $this->getMockBuilder(ISession::class)->getMock();
		$coverService = $this->getMockBuilder(CoverService::class)
			->disableOriginalConstructor()
			->getMock();
		$coverService->expects($this->once())
			->method('getAccessToken')
			->with('john', $session)
			->willReturn('abc123');
		$initialState = $this->getMockBuilder(IInitialState::class)->getMock();
		$initialState->expects($this->once())
			->method('provideInitialState')
			->with('cover_access_token', 'abc123');

		$controller = new PageController('music', $request, $coverService, $initialState, $session, 'john');
		$response = $controller->index();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertEquals('main', $response->getTemplateName());
	}
}
