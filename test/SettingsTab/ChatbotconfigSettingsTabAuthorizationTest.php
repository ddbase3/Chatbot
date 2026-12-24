<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of Chatbot for BASE3 Framework.
 *
 * Chatbot extends the BASE3 framework with a modular API
 * foundation for flow-based chatbot services and interfaces.
 * It provides reusable components for AI-driven conversations.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de/v/chatbot
 * https://github.com/ddbase3/Chatbot
 **********************************************************************/

namespace Base3\Chatbot\Test\SettingsTab;

use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\Chatbot\SettingsTab\ChatbotconfigSettingsTab;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ChatbotconfigSettingsTabAuthorizationTest extends TestCase {

	public function testFeatureTabHasOneCanonicalPermissionAndParent(): void {
		$tab = $this->newTabWithDecision(AuthorizationDecision::deny());
		$this->assertSame('chatbotconfigsettingstab', ChatbotconfigSettingsTab::getName());
		$this->assertSame('chatbotsettingstab', $tab->getParentTabName());
		$this->assertSame('chatbotconfigdisplay', $tab->getDisplayName());
		$this->assertSame(10, $tab->getOrder());
		$this->assertNull($tab->getDisplayData());
		$this->assertSame(['group' => 'administration'], $tab->getDefaultAudience());
		$this->assertCount(1, $tab->getPermissions());
		$this->assertSame('feature', $tab->getPermissions()[0]->scope);
		$this->assertSame('chatbotconfigsettingstab', $tab->getPermissions()[0]->permission);
	}

	public function testProjectComposedDisplayDataKeepsChatbotAndResourcesTogether(): void {
		$data = [
			'group' => 'chatbot',
			'name' => 'default',
			'resources' => ['enabled' => true, 'endpoints' => ['list' => '/filemanager?fm_action=list']]
		];
		$tab = new ChatbotconfigSettingsTab(
			$this->createStub(ITranslation::class),
			$this->createStub(IAuthorizationService::class),
			$data
		);
		self::assertSame($data, $tab->getDisplayData());
	}

	public function testOnlyExplicitAllowShowsConfigurationTab(): void {
		foreach ([AuthorizationDecision::allow(), AuthorizationDecision::deny(), AuthorizationDecision::indeterminate()] as $decision) {
			$tab = $this->newTabWithDecision($decision);
			$this->assertSame($decision->isAllowed(), $tab->isVisible());
		}
	}

	public function testDecisionIsBoundToHostAuthorityAndOwnFeaturePermission(): void {
		$authorization = $this->createMock(IAuthorizationService::class);
		$authorization->method('getDefaultAuthority')->willReturn('ilias:course-server');
		$authorization->expects($this->once())->method('decide')->willReturnCallback(function(AuthorizationRequest $request): AuthorizationDecision {
			$this->assertSame('ilias:course-server', $request->authority);
			$this->assertSame('feature', $request->permission->scope);
			$this->assertSame(ChatbotconfigSettingsTab::getName(), $request->permission->permission);
			$this->assertNull($request->subject);
			$this->assertNull($request->resource);
			return AuthorizationDecision::allow();
		});
		$tab = new ChatbotconfigSettingsTab($this->createStub(ITranslation::class), $authorization);
		$this->assertTrue($tab->isVisible());
	}

	public function testMissingAuthorityFailsClosedWithoutDecision(): void {
		$authorization = $this->createMock(IAuthorizationService::class);
		$authorization->method('getDefaultAuthority')->willReturn('');
		$authorization->expects($this->never())->method('decide');
		$tab = new ChatbotconfigSettingsTab($this->createStub(ITranslation::class), $authorization);
		$this->assertFalse($tab->isVisible());
	}

	public function testNativeAuthorityFailureFailsClosed(): void {
		$authorization = $this->createStub(IAuthorizationService::class);
		$authorization->method('getDefaultAuthority')->willReturn('host');
		$authorization->method('decide')->willReturnCallback(static function(): never { throw new RuntimeException('Native authority unavailable'); });
		$tab = new ChatbotconfigSettingsTab($this->createStub(ITranslation::class), $authorization);
		$this->assertFalse($tab->isVisible());
	}

	public function testFeatureLabelAndDescriptionUseItsOwnTranslationKeys(): void {
		$requests = [];
		$translation = $this->createStub(ITranslation::class);
		$translation->method('translate')->willReturnCallback(static function(string $set, string $section, string $key) use (&$requests): string {
			$requests[] = [$set, $section, $key];
			return $key;
		});
		$tab = new ChatbotconfigSettingsTab($translation, $this->createStub(IAuthorizationService::class));
		$this->assertSame('label', $tab->getLabel());
		$this->assertSame('description', $tab->getDescription());
		$this->assertSame([
			['Settings', 'chatbotconfigsettingstab', 'label'],
			['Settings', 'chatbotconfigsettingstab', 'description']
		], $requests);
	}

	private function newTabWithDecision(AuthorizationDecision $decision): ChatbotconfigSettingsTab {
		$authorization = $this->createStub(IAuthorizationService::class);
		$authorization->method('getDefaultAuthority')->willReturn('host');
		$authorization->method('decide')->willReturn($decision);
		return new ChatbotconfigSettingsTab($this->createStub(ITranslation::class), $authorization);
	}
}
