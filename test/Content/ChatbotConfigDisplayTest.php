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

namespace Base3\Chatbot\Test\Content;

use Base3\AssistantFoundation\Api\IAgentConfigFormService;
use Base3\AssistantFoundation\Api\IAgentRuntimeRegistry;
use Base3\AssistantFoundation\Api\IAgentRuntimeSelector;
use Base3\CoreFoundation\Api\IAssetResolver;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\Chatbot\Content\ChatbotConfigDisplay;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ChatbotConfigDisplayTest extends TestCase {

	public function testContextUsesConfiguredSettingsStoreIdentity(): void {
		$display = $this->createDisplay();
		$display->setData([
			'group' => 'uihk-chatbot',
			'name' => 'default'
		]);

		$context = $display->getTestContext();

		$this->assertSame('uihk-chatbot', $context['group'] ?? null);
		$this->assertSame('default', $context['name'] ?? null);
		$this->assertSame('base3_chatbot_config_' . md5('uihk-chatbot/default'), $context['form_id'] ?? null);
	}

	public function testContextUsesExplicitDefaultIdentity(): void {
		$display = $this->createDisplay();

		$context = $display->getTestContext();

		$this->assertSame('chatbot', $context['group'] ?? null);
		$this->assertSame('default', $context['name'] ?? null);
	}

	public function testDefaultSettingsUseCanonicalConversationFields(): void {
		$defaults = $this->createDisplay()->getTestDefaultSettings();

		$this->assertSame([], $defaults['main_headings'] ?? null);
		$this->assertSame('none', $defaults['first_message_mode'] ?? null);
		$this->assertSame([], $defaults['first_messages'] ?? null);
		$this->assertFalse($defaults['chat_history_enabled'] ?? true);
		$this->assertFalse($defaults['automatic_chat_titles'] ?? true);
		$this->assertSame('responsive', $defaults['chat_history_panel_mode'] ?? null);
		$this->assertNotSame('', trim((string)($defaults['ai_notice_text'] ?? '')));
		$this->assertSame('above_composer', $defaults['ai_notice_position'] ?? null);
		$this->assertTrue($defaults['use_dialog'] ?? false);
		$this->assertArrayNotHasKey('base_prompts', $defaults);
		$this->assertArrayNotHasKey('use_threads', $defaults);
	}

	public function testNormalizationDoesNotPreserveRemovedUiFields(): void {
		$settings = $this->createDisplay()->normalizeTestSettings([
			'chatbot_backend' => 'runtime:missionbay',
			'base_prompts' => ['Legacy'],
			'use_threads' => true,
			'start_mode' => 'fixed',
			'start_messages' => ['Legacy start'],
			'main_headings' => ['Headline'],
			'first_message_mode' => 'random',
			'first_messages' => ['Hello'],
			'ai_notice_text' => 'AI can make mistakes.'
		]);

		$this->assertSame(['Headline'], $settings['main_headings'] ?? null);
		$this->assertSame('random', $settings['first_message_mode'] ?? null);
		$this->assertSame(['Hello'], $settings['first_messages'] ?? null);
		$this->assertSame('above_composer', $settings['ai_notice_position'] ?? null);
		$this->assertArrayNotHasKey('start_mode', $settings);
		$this->assertArrayNotHasKey('start_messages', $settings);
		$this->assertArrayNotHasKey('base_prompts', $settings);
		$this->assertArrayNotHasKey('use_threads', $settings);
	}

	public function testNormalizationPreservesMultilineFirstMessagesWithoutLengthLimit(): void {
		$message = "First paragraph.\n\nSecond paragraph.\n" . str_repeat('x', 800);
		$settings = $this->createDisplay()->normalizeTestSettings([
			'chatbot_backend' => 'runtime:missionbay',
			'first_message_mode' => 'random',
			'first_messages' => [$message],
			'ai_notice_text' => 'AI can make mistakes.'
		]);

		$this->assertSame([$message], $settings['first_messages'] ?? null);
	}

	public function testRemovedFixedFirstMessageModeNormalizesToUserStartsChatAndPreservesMessages(): void {
		$settings = $this->createDisplay()->normalizeTestSettings([
			'chatbot_backend' => 'runtime:missionbay',
			'first_message_mode' => 'fixed',
			'first_messages' => ['Legacy fixed message'],
			'ai_notice_text' => 'AI can make mistakes.'
		]);

		$this->assertSame('none', $settings['first_message_mode'] ?? null);
		$this->assertSame(['Legacy fixed message'], $settings['first_messages'] ?? null);
	}

	public function testNormalizationPreservesPreparedFirstMessagesForInactiveModes(): void {
		$display = $this->createDisplay();

		$userStarts = $display->normalizeTestSettings([
			'first_message_mode' => 'none',
			'first_messages' => ['Prepared greeting']
		]);
		$contextual = $display->normalizeTestSettings([
			'first_message_mode' => 'contextual_ai',
			'first_messages' => ['Prepared greeting']
		]);

		$this->assertSame(['Prepared greeting'], $userStarts['first_messages'] ?? null);
		$this->assertSame(['Prepared greeting'], $contextual['first_messages'] ?? null);
	}

	public function testLoadsExistingInstanceSettingsIncludingSpeechServices(): void {
		$settingsStore = $this->createMock(ISettingsStore::class);
		$settingsStore
			->expects($this->once())
			->method('get')
			->with('uihk-chatbot', 'default', $this->isArray())
			->willReturn([
				'chatbot_backend' => 'service:dummychatbotservice',
				'speech_to_text_service' => 'mistral-default',
				'text_to_speech_service' => 'openai-default',
				'use_voice' => true,
				'use_dialog' => false
			]);

		$display = $this->createDisplay($settingsStore);
		$settings = $display->loadTestSettings([
			'group' => 'uihk-chatbot',
			'name' => 'default'
		]);

		$this->assertSame('service:dummychatbotservice', $settings['chatbot_backend'] ?? null);
		$this->assertSame('mistral-default', $settings['speech_to_text_service'] ?? null);
		$this->assertSame('openai-default', $settings['text_to_speech_service'] ?? null);
		$this->assertTrue($settings['use_voice'] ?? false);
		$this->assertFalse($settings['use_dialog'] ?? true);
	}


	public function testNormalizationPreservesIndependentVoiceSelections(): void {
		$settings = $this->createDisplay()->normalizeTestSettings([
			'speech_to_text_service' => 'off',
			'text_to_speech_service' => '',
			'use_voice' => true,
			'use_dialog' => false
		]);

		$this->assertSame('off', $settings['speech_to_text_service'] ?? null);
		$this->assertSame('', $settings['text_to_speech_service'] ?? null);
		$this->assertTrue($settings['use_voice'] ?? false);
		$this->assertFalse($settings['use_dialog'] ?? true);
	}

	public function testResourcesAreOptionalWhenHostDoesNotConfigureThem(): void {
		$display = $this->createDisplay();
		$this->assertSame(['enabled' => false], $display->getTestResourcesConfig());

		$display->setData(['resources' => ['enabled' => false]]);
		$this->assertSame(['enabled' => false], $display->getTestResourcesConfig());
	}

	public function testEnabledResourcesRequireEndpoints(): void {
		$display = $this->createDisplay();
		$display->setData(['resources' => ['enabled' => true]]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Chatbot resources endpoints are missing.');
		$display->getTestResourcesConfig();
	}

	public function testEnabledResourcesPreserveHostEndpoints(): void {
		$endpoints = ['list' => '/files/list', 'upload' => '/files/upload'];
		$display = $this->createDisplay();
		$display->setData(['resources' => [
			'enabled' => true,
			'endpoints' => $endpoints,
			'max_file_size' => 2048,
			'accept' => '.pdf'
		]]);

		$config = $display->getTestResourcesConfig();
		$this->assertTrue($config['enabled']);
		$this->assertSame($endpoints, $config['endpoints']);
		$this->assertSame(2048, $config['max_file_size']);
		$this->assertSame('.pdf', $config['accept']);
		$this->assertSame('/assets/plugin/ClientStack/assets/filemanager/index.js', $config['module_url']);
	}

	private function createDisplay(?ISettingsStore $settingsStore = null): TestableChatbotConfigDisplay {
		$linkTargetService = $this->createStub(ILinkTargetService::class);
		$linkTargetService->method('getLink')->willReturn('/service/chatbotconfigdisplay');

		$agentConfigFormService = $this->createStub(IAgentConfigFormService::class);
		$agentConfigFormService->method('getDefaultSettings')->willReturn([]);

		$agentRuntimeSelector = $this->createStub(IAgentRuntimeSelector::class);
		$agentRuntimeSelector->method('getDefaultRuntimeId')->willReturn('missionbay');
		$agentRuntimeSelector->method('selectRuntimeId')->willReturn('missionbay');

		$assetResolver = $this->createStub(IAssetResolver::class);
		$assetResolver->method('resolve')->willReturnCallback(
			static fn(string $path): string => '/assets/' . $path
		);

		return new TestableChatbotConfigDisplay(
			$this->createStub(IMvcView::class),
			$assetResolver,
			$this->createStub(IRequest::class),
			$settingsStore ?? $this->createStub(ISettingsStore::class),
			$linkTargetService,
			$this->createStub(IClassMap::class),
			$agentConfigFormService,
			$this->createStub(IAgentRuntimeRegistry::class),
			$agentRuntimeSelector,
			$this->createStub(IAuthorizationService::class)
		);
	}
}

require_once __DIR__ . '/TestableChatbotConfigDisplay.php';
