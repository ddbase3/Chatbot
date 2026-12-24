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

use Base3\AssistantFoundation\Api\IAgentRuntimeSelector;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Language\Api\ILanguage;
use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\Chatbot\Content\ChatbotDisplay;
use Base3\Chatbot\Service\StaticChatbotAppearanceProvider;
use Base3\Chatbot\Service\ChatbotExtensionRegistry;
use Base3\Chatbot\Service\ChatbotExtensionService;
use Base3\Chatbot\Service\ChatbotSettingsService;
use PHPUnit\Framework\TestCase;
use Base3\UiFoundation\Api\IChatbotDisplay;

class ChatbotDisplayTest extends TestCase {

	public function testGetNameReturnsExpectedValue(): void {
		$this->assertSame('chatbotdisplay', ChatbotDisplay::getName());
	}

	public function testGetHelpReturnsString(): void {
		$display = $this->createDisplay(new FakeChatbotDisplay());

		$this->assertSame('Display a configurable Chatbot widget.', $display->getHelp());
	}

	public function testGetOutputWithoutStableIdKeepsConversationMemoryOptional(): void {
		$chatbotDisplay = new FakeChatbotDisplay();
		$display = $this->createDisplay($chatbotDisplay, 'missionbay', [
			'chatbot_backend' => 'runtime:missionbay',
			'memory_profile' => ''
		]);
		$display->setData([
			'config_group' => 'chatbot',
			'config_name' => 'existing-chatbot'
		]);

		$html = $display->getOutput('html', true);
		$config = $chatbotDisplay->getData();

		$this->assertArrayNotHasKey('id', $config);
		$this->assertSame(
			'/service/chatbotservice?config_group=chatbot&config_name=existing-chatbot',
			$config['service_url'] ?? null
		);
		$this->assertSame('/service/chatbotturnprepare', $config['turn_prepare_url'] ?? null);
		$this->assertSame('FAKE_CHATBOT_OUTPUT', $html);
	}

	public function testGetOutputUsesHostDefaultRuntime(): void {
		$chatbotDisplay = new FakeChatbotDisplay();
		$display = $this->createDisplay($chatbotDisplay, 'neuronai');

		$html = $display->getOutput('html', true);
		$config = $chatbotDisplay->getData();

		$this->assertSame('runtime:neuronai', $config['chatbot_backend'] ?? null);
		$this->assertSame('chatbotservice', $config['service'] ?? null);
		$this->assertSame('/service/chatbotservice', $config['service_url'] ?? null);
		$this->assertSame('/service/chatbotturnprepare', $config['turn_prepare_url'] ?? null);
		$this->assertTrue($config['use_markdown'] ?? false);
		$this->assertSame([], $config['extensions'] ?? null);
		$this->assertSame([], $config['extension_plugin_options'] ?? null);
		$this->assertTrue($config['use_icons'] ?? false);
		$this->assertTrue($config['use_voice'] ?? false);
		$this->assertTrue($config['use_dialog'] ?? false);
		$this->assertTrue($config['speech_to_text_enabled'] ?? false);
		$this->assertTrue($config['text_to_speech_enabled'] ?? false);
		$this->assertFalse($config['use_threads'] ?? true);
		$this->assertFalse($config['conversation_enabled'] ?? true);
		$this->assertSame('none', $config['first_message_mode'] ?? null);
		$this->assertSame('', $config['conversation_state_url'] ?? null);
		$this->assertSame('above_composer', $config['ai_notice_position'] ?? null);
		$this->assertSame('plugin/Customer/assets/css/chatbot.css', $config['additional_stylesheet'] ?? null);
		$this->assertSame('', $config['message_icons']['user'] ?? null);
		$this->assertSame('', $config['message_icons']['assistant'] ?? null);
		$this->assertSame('plugin/Customer/assets/icons/thinking.svg', $config['message_icons']['thinking'] ?? null);
		$this->assertSame('plugin/Customer/assets/icons/opening.svg', $config['message_icons']['opening'] ?? null);
		$this->assertSame('plugin/Customer/assets/icons/brand.svg', $config['initial_assistant_branding']['logo'] ?? null);
		$this->assertSame('Ask <strong>KIM</strong>', $config['initial_assistant_branding']['title'] ?? null);
		$this->assertSame([], $config['control_icons'] ?? null);
		$this->assertSame('auto', $config['transport_mode'] ?? null);
		$this->assertSame('auto', $config['default_lang'] ?? null);
		$this->assertSame('html', $chatbotDisplay->getLastOutputFormat());
		$this->assertTrue($chatbotDisplay->isLastOutputFinal());
		$this->assertSame('FAKE_CHATBOT_OUTPUT', $html);
	}

	public function testAppearanceProviderForwardsDomClassesToClientDisplay(): void {
		$chatbotDisplay = new FakeChatbotDisplay();
		$display = $this->createDisplay(
			$chatbotDisplay,
			'missionbay',
			[],
			['root' => ['example-style']]
		);

		$display->getOutput('html');
		$config = $chatbotDisplay->getData();

		$this->assertSame(['root' => ['example-style']], $config['dom_classes'] ?? null);
	}

	public function testAppearanceProviderForwardsControlIconsToClientDisplay(): void {
		$chatbotDisplay = new FakeChatbotDisplay();
		$display = $this->createDisplay(
			$chatbotDisplay,
			'missionbay',
			[],
			[],
			[
				'conversation_new' => 'plugin/Customer/assets/icons/new-chat.svg',
				'voice_dialog' => 'plugin/Customer/assets/icons/dialog.svg'
			]
		);

		$display->getOutput('html');
		$config = $chatbotDisplay->getData();

		$this->assertSame([
			'conversation_new' => 'plugin/Customer/assets/icons/new-chat.svg',
			'voice_dialog' => 'plugin/Customer/assets/icons/dialog.svg'
		], $config['control_icons'] ?? null);
	}

	public function testConversationMemoryExposesServerSideConversationEndpoints(): void {
		$chatbotDisplay = new FakeChatbotDisplay();
		$display = $this->createDisplay($chatbotDisplay, 'missionbay', [
			'chatbot_backend' => 'runtime:missionbay',
			'memory_profile' => 'database-memory',
			'chat_history_enabled' => true,
			'automatic_chat_titles' => true,
			'first_message_mode' => 'contextual_ai',
			'ai_notice_text' => 'AI can make mistakes.'
		]);
		$display->setData([
			'config_group' => 'chatbot',
			'config_name' => 'with-memory'
		]);

		$display->getOutput('html');
		$config = $chatbotDisplay->getData();

		$this->assertTrue($config['conversation_enabled'] ?? false);
		$this->assertTrue($config['chat_history_enabled'] ?? false);
		$this->assertFalse($config['use_threads'] ?? true);
		$this->assertSame('contextual_ai', $config['first_message_mode'] ?? null);
		$this->assertSame(
			'/service/chatbotconversationstate?config_group=chatbot&config_name=with-memory',
			$config['conversation_state_url'] ?? null
		);
		$this->assertSame(
			'/service/chatbotconversationcreate?config_group=chatbot&config_name=with-memory',
			$config['conversation_create_url'] ?? null
		);
		$this->assertSame(
			'/service/chatbotconversationmaterialize?config_group=chatbot&config_name=with-memory',
			$config['conversation_materialize_url'] ?? null
		);
		$this->assertSame('AI can make mistakes.', $config['ai_notice_text'] ?? null);
		$this->assertSame('above_composer', $config['ai_notice_position'] ?? null);
	}

	public function testStoredBackendOverridesHostDefaultRuntime(): void {
		$chatbotDisplay = new FakeChatbotDisplay();
		$display = $this->createDisplay($chatbotDisplay, 'missionbay', [
			'chatbot_backend' => 'service:dummychatbotservice',
			'transport_mode' => 'rest'
		]);
		$display->setData([
			'config_group' => 'chatbot',
			'config_name' => 'stored-dummy'
		]);

		$display->getOutput('html');
		$config = $chatbotDisplay->getData();

		$this->assertSame('service:dummychatbotservice', $config['chatbot_backend'] ?? null);
		$this->assertSame('dummychatbotservice', $config['service'] ?? null);
		$this->assertSame('/service/dummychatbotservice?config_group=chatbot&config_name=stored-dummy', $config['service_url'] ?? null);
		$this->assertSame('rest', $config['transport_mode'] ?? null);
	}


	public function testDirectBackendOverridesAgentRuntime(): void {
		$chatbotDisplay = new FakeChatbotDisplay();
		$display = $this->createDisplay($chatbotDisplay);
		$display->setData([
			'chatbot_backend' => 'service:dummychatbotservice',
			'use_markdown' => false,
			'transport_mode' => 'rest',
			'default_lang' => 'de-DE',
			'speech_to_text_service' => 'mistral-default',
			'text_to_speech_service' => 'openai-default',
			'config_group' => 'chatbot-three',
			'config_name' => 'floating'
		]);

		$display->getOutput('html');
		$config = $chatbotDisplay->getData();

		$this->assertSame('service:dummychatbotservice', $config['chatbot_backend'] ?? null);
		$this->assertSame('dummychatbotservice', $config['service'] ?? null);
		$this->assertSame('/service/dummychatbotservice?config_group=chatbot-three&config_name=floating', $config['service_url'] ?? null);
		$this->assertFalse($config['use_markdown'] ?? true);
		$this->assertSame('rest', $config['transport_mode'] ?? null);
		$this->assertSame('de-DE', $config['default_lang'] ?? null);
		$this->assertSame('mistral-default', $config['speech_to_text_service'] ?? null);
		$this->assertSame('/service/realtimespeechtotextsession?config_group=chatbot-three&config_name=floating', $config['speech_to_text_session_url'] ?? null);
		$this->assertSame('openai-default', $config['text_to_speech_service'] ?? null);
		$this->assertSame('/service/texttospeech?config_group=chatbot-three&config_name=floating', $config['text_to_speech_url'] ?? null);
		$this->assertTrue($config['use_icons'] ?? false);
		$this->assertTrue($config['use_voice'] ?? false);
		$this->assertTrue($config['use_dialog'] ?? false);
		$this->assertTrue($config['speech_to_text_enabled'] ?? false);
		$this->assertTrue($config['text_to_speech_enabled'] ?? false);
	}

	public function testDisabledVoiceSelectionsRemoveProviderEndpointsAndDialog(): void {
		$chatbotDisplay = new FakeChatbotDisplay();
		$display = $this->createDisplay($chatbotDisplay);
		$display->setData([
			'speech_to_text_service' => 'off',
			'text_to_speech_service' => 'off',
			'use_voice' => true,
			'use_dialog' => true,
			'config_group' => 'chatbot-three',
			'config_name' => 'floating'
		]);

		$display->getOutput('html');
		$config = $chatbotDisplay->getData();

		$this->assertSame('off', $config['speech_to_text_service'] ?? null);
		$this->assertSame('off', $config['text_to_speech_service'] ?? null);
		$this->assertFalse($config['speech_to_text_enabled'] ?? true);
		$this->assertFalse($config['text_to_speech_enabled'] ?? true);
		$this->assertFalse($config['use_dialog'] ?? true);
		$this->assertSame('', $config['speech_to_text_session_url'] ?? null);
		$this->assertSame('', $config['text_to_speech_url'] ?? null);
	}

	public function testGetSchemaUsesHostDefaultBackend(): void {
		$display = $this->createDisplay(new FakeChatbotDisplay(), 'neuronai');
		$schema = $display->getSchema();
		$properties = $schema['properties'] ?? [];

		$this->assertSame('https://json-schema.org/draft-2020-12/schema', $schema['$schema'] ?? null);
		$this->assertSame('object', $schema['type'] ?? null);
		$this->assertArrayNotHasKey('id', $properties);
		$this->assertArrayHasKey('chatbot_backend', $properties);
		$this->assertSame('runtime:neuronai', $properties['chatbot_backend']['default'] ?? null);
		$this->assertSame(['auto', 'sse', 'rest'], $properties['transport_mode']['enum'] ?? null);
		$this->assertArrayNotHasKey('use_mathjax', $properties);
		$this->assertArrayHasKey('text_to_speech_service', $properties);
		$this->assertSame(true, $properties['use_dialog']['default'] ?? null);
		$this->assertNotContains('id', $schema['required'] ?? []);
		$this->assertContains('chatbot_backend', $schema['required'] ?? []);
	}

	/**
	 * @param array<string,mixed> $storedSettings
	 * @param array<string,string|array<int,string>> $domClasses
	 * @param array<string,string> $controlIcons
	 */
	private function createDisplay(
		FakeChatbotDisplay $chatbotDisplay,
		string $defaultRuntime = 'missionbay',
		array $storedSettings = [],
		array $domClasses = [],
		array $controlIcons = []
	): ChatbotDisplay {
		$linkTargetService = $this->createStub(ILinkTargetService::class);
		$linkTargetService->method('getLink')->willReturnCallback(
			static function(array $target, array $params = []): string {
				$url = '/service/' . (string)($target['name'] ?? '');
				return $params === [] ? $url : $url . '?' . http_build_query($params);
			}
		);
		$settingsStore = $this->createStub(ISettingsStore::class);
		$settingsStore->method('get')->willReturn($storedSettings);
		$runtimeSelector = $this->createStub(IAgentRuntimeSelector::class);
		$runtimeSelector->method('getDefaultRuntimeId')->willReturn($defaultRuntime);
		$language = $this->createStub(ILanguage::class);
		$language->method('getLanguage')->willReturn('en');

		$classMap = $this->createStub(IClassMap::class);
		$classMap->method('getInstancesByInterface')->willReturn([]);

		return new ChatbotDisplay(
			$chatbotDisplay,
			$linkTargetService,
			new ChatbotSettingsService($settingsStore, $runtimeSelector),
			new ChatbotExtensionService(
				new ChatbotExtensionRegistry($classMap),
				$settingsStore
			),
			$runtimeSelector,
			$language,
			new StaticChatbotAppearanceProvider(
				'plugin/Customer/assets/css/chatbot.css',
				'',
				'',
				'plugin/Customer/assets/icons/thinking.svg',
				'plugin/Customer/assets/icons/opening.svg',
				$domClasses,
				$controlIcons,
				'plugin/Customer/assets/icons/brand.svg',
				'Ask <strong>KIM</strong>'
			)
		);
	}
}

require_once __DIR__ . '/FakeChatbotDisplay.php';
