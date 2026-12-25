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

namespace Base3\Chatbot;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\AssistantFoundation\Api\IAgentConversationService;
use Base3\AssistantFoundation\Api\IAgentTextTaskService;
use Base3\AssistantFoundation\Api\IAgentRuntimeSelector;
use Base3\AssistantFoundation\Api\IAgentSuspensionRepository;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
use Base3\CoreFoundation\Language\Api\ILanguage;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\CoreFoundation\State\Api\IStateStore;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\Chatbot\Api\IChatbotAppearanceProvider;
use Base3\Chatbot\Api\IChatbotTurnRequestStore;
use Base3\Chatbot\Service\ChatbotConversationChannelResolver;
use Base3\Chatbot\Service\ChatbotConversationService;
use Base3\Chatbot\Service\ChatbotExtensionRegistry;
use Base3\Chatbot\Service\ChatbotExtensionService;
use Base3\Chatbot\Service\ChatbotOpeningMessageService;
use Base3\Chatbot\Service\ChatbotSettingsService;
use Base3\Chatbot\Service\ChatbotServiceRegistry;
use Base3\Chatbot\Service\ChatbotTurnRequestFactory;
use Base3\Chatbot\Service\ChatbotTurnCancellationService;
use Base3\Chatbot\Service\ChatbotTurnResponder;
use Base3\Chatbot\Service\SessionChatbotConversationDraftStore;
use Base3\Chatbot\Service\SessionChatbotTurnRequestStore;
use Base3\Chatbot\Service\StaticChatbotAppearanceProvider;

class ChatbotPlugin implements IPlugin {

	public function __construct(private readonly IContainer $container) {}

	public static function getName(): string {
		return 'chatbotplugin';
	}

	public function init() {
		$this->container
			->set(self::getName(), $this, IContainer::SHARED)
			->set(
				IChatbotAppearanceProvider::class,
				fn() => new StaticChatbotAppearanceProvider(),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotConversationChannelResolver::class,
				fn() => new ChatbotConversationChannelResolver(),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotSettingsService::class,
				fn($c) => new ChatbotSettingsService(
					$c->get(ISettingsStore::class),
					$c->get(IAgentRuntimeSelector::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotOpeningMessageService::class,
				fn($c) => new ChatbotOpeningMessageService(
					$c->get(IAgentTextTaskService::class),
					$c->get(ChatbotSettingsService::class),
					$c->get(ILanguage::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				SessionChatbotConversationDraftStore::class,
				fn($c) => new SessionChatbotConversationDraftStore($c->get(ISession::class)),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotConversationService::class,
				fn($c) => new ChatbotConversationService(
					$c->get(IAgentConversationService::class),
					$c->get(IAgentTextTaskService::class),
					$c->get(IAgentSuspensionRepository::class),
					$c->get(ChatbotSettingsService::class),
					$c->get(ChatbotConversationChannelResolver::class),
					$c->get(ChatbotOpeningMessageService::class),
					$c->get(SessionChatbotConversationDraftStore::class),
					$c->get(ILogger::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotTurnRequestFactory::class,
				fn($c) => new ChatbotTurnRequestFactory(
					$c->get(IRequest::class),
					$c->get(SessionChatbotConversationDraftStore::class),
					$c->get(ILinkTargetService::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotTurnCancellationService::class,
				fn($c) => new ChatbotTurnCancellationService($c->get(IStateStore::class)),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotTurnResponder::class,
				fn($c) => new ChatbotTurnResponder(
					$c->get(ILanguage::class),
					$c->get(ChatbotTurnCancellationService::class),
					$c->get(ILogger::class),
					$c->get(ISession::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				SessionChatbotTurnRequestStore::class,
				fn($c) => new SessionChatbotTurnRequestStore($c->get(ISession::class)),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				IChatbotTurnRequestStore::class,
				fn($c) => $c->get(SessionChatbotTurnRequestStore::class),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotServiceRegistry::class,
				fn($c) => new ChatbotServiceRegistry($c->get(IClassMap::class)),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotExtensionRegistry::class,
				fn($c) => new ChatbotExtensionRegistry($c->get(IClassMap::class)),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				ChatbotExtensionService::class,
				fn($c) => new ChatbotExtensionService(
					$c->get(ChatbotExtensionRegistry::class),
					$c->get(ISettingsStore::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			);
	}
}
