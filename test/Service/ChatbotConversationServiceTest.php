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

namespace Base3\Chatbot\Test\Service;

use Base3\AssistantFoundation\Api\IAgentConversationService;
use Base3\AssistantFoundation\Api\IAgentRuntimeSelector;
use Base3\AssistantFoundation\Api\IAgentTextTaskService;
use Base3\AssistantFoundation\Api\IAgentSuspensionRepository;
use Base3\AssistantFoundation\Dto\AgentConversation;
use Base3\AssistantFoundation\Dto\AgentConversationRequest;
use Base3\AssistantFoundation\Dto\AgentConversationState;
use Base3\AssistantFoundation\Dto\AgentExecutionStatus;
use Base3\AssistantFoundation\Dto\AgentSuspensionScope;
use Base3\AssistantFoundation\Dto\AgentSuspensionState;
use Base3\CoreFoundation\Language\Api\ILanguage;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\Chatbot\Service\ChatbotConversationChannelResolver;
use Base3\Chatbot\Service\ChatbotConversationService;
use Base3\Chatbot\Service\ChatbotOpeningMessageService;
use Base3\Chatbot\Service\ChatbotSettingsService;
use Base3\Chatbot\Service\SessionChatbotConversationDraftStore;
use PHPUnit\Framework\TestCase;

final class ChatbotConversationServiceTest extends TestCase {

	public function testEmptyChannelReturnsUnsavedDraftWithoutCreatingConversation(): void {
		$conversationRuntime = $this->createMock(IAgentConversationService::class);
		$conversationRuntime->expects($this->once())
			->method('getState')
			->with(
				$this->callback(static fn(AgentConversationRequest $request): bool =>
					($request->getContext()['conversation_channel_id'] ?? null)
						=== 'chatbot:' . hash('sha256', "chatbot\0example")
				),
				''
			)
			->willReturn($this->emptyState());
		$conversationRuntime->expects($this->never())->method('createConversation');
		$conversationRuntime->expects($this->never())->method('appendMessage');

		$result = $this->createService($conversationRuntime, [
			'main_headings' => ['Welcome'],
			'first_message_mode' => 'none'
		])->getState('chatbot', 'example');

		$this->assertNull($result->getState()->getActiveConversation());
		$this->assertSame('Welcome', $result->getDraft()?->getOpeningMessage());
		$this->assertSame([], $result->getDraft()?->getMessages());
	}

	public function testConfiguredFirstAssistantMessageRemainsTransientUntilMaterialization(): void {
		$conversationRuntime = $this->createMock(IAgentConversationService::class);
		$conversationRuntime->expects($this->once())->method('getState')->willReturn($this->emptyState());
		$conversationRuntime->expects($this->never())->method('createConversation');
		$conversationRuntime->expects($this->never())->method('appendMessage');

		$result = $this->createService($conversationRuntime, [
			'first_message_mode' => 'random',
			'first_messages' => ['Welcome to this chat.']
		])->createConversation('chatbot', 'example');

		$this->assertNull($result->getState()->getActiveConversation());
		$this->assertSame('assistant', $result->getDraft()?->getMessages()[0]['role'] ?? null);
		$this->assertSame('Welcome to this chat.', $result->getDraft()?->getMessages()[0]['content'] ?? null);
	}

	public function testFirstUserTurnMaterializesDraftAndItsAssistantMessage(): void {
		$conversation = $this->conversation('conversation-reserved');
		$created = $this->state($conversation);
		$withMessage = $this->state($conversation, [[
			'id' => 'msg_welcome',
			'role' => 'assistant',
			'content' => 'Welcome to this chat.',
			'timestamp' => '2026-07-29T18:00:00+02:00',
			'feedback' => null
		]]);

		$conversationRuntime = $this->createMock(IAgentConversationService::class);
		$conversationRuntime->expects($this->exactly(2))
			->method('getState')
			->willReturnOnConsecutiveCalls($this->emptyState(), $this->emptyState());
		$conversationRuntime->expects($this->once())
			->method('createConversation')
			->with(
				$this->isInstanceOf(AgentConversationRequest::class),
				$this->callback(static fn(?string $id): bool => is_string($id) && str_starts_with($id, 'conversation-')),
				$this->stringStartsWith('Chat '),
				AgentConversation::TITLE_SOURCE_TEMPORARY,
				''
			)
			->willReturnCallback(function(
				AgentConversationRequest $request,
				?string $conversationId
			) use (&$conversation, &$created): AgentConversationState {
				$conversation = $this->conversation((string)$conversationId);
				$created = $this->state($conversation);
				return $created;
			});
		$conversationRuntime->expects($this->once())
			->method('appendMessage')
			->with(
				$this->isInstanceOf(AgentConversationRequest::class),
				$this->callback(static fn(string $id): bool => str_starts_with($id, 'conversation-')),
				$this->callback(static fn(array $message): bool =>
					($message['role'] ?? null) === 'assistant'
					&& ($message['content'] ?? null) === 'Welcome to this chat.'
				)
			)
			->willReturnCallback(function(
				AgentConversationRequest $request,
				string $conversationId,
				array $message
			): AgentConversationState {
				return $this->state($this->conversation($conversationId), [$message]);
			});

		$service = $this->createService($conversationRuntime, [
			'first_message_mode' => 'random',
			'first_messages' => ['Welcome to this chat.']
		]);
		$draftState = $service->createConversation('chatbot', 'example');
		$result = $service->materializeConversation(
			'chatbot',
			'example',
			(string)$draftState->getDraft()?->getId()
		);

		$this->assertNotNull($result->getState()->getActiveConversation());
		$this->assertNull($result->getDraft());
		$this->assertSame('Welcome to this chat.', $result->getState()->getMessages()[0]['content'] ?? null);
	}

	public function testExistingConversationIsReturnedWithoutDraft(): void {
		$conversation = $this->conversation('conversation-1');
		$conversationRuntime = $this->createMock(IAgentConversationService::class);
		$conversationRuntime->expects($this->once())
			->method('getState')
			->willReturn($this->state($conversation));

		$result = $this->createService($conversationRuntime)->getState('chatbot', 'example');

		$this->assertSame('conversation-1', $result->getState()->getActiveConversation()?->getId());
		$this->assertNull($result->getDraft());
	}


	public function testExistingConversationProjectsPendingSuspensionFromCanonicalRepositoryState(): void {
		$conversation = $this->conversation('conversation-1');
		$conversationRuntime = $this->createMock(IAgentConversationService::class);
		$conversationRuntime->expects($this->once())
			->method('getState')
			->willReturn($this->state($conversation));
		$suspensionRepository = $this->createMock(IAgentSuspensionRepository::class);
		$suspensionRepository->expects($this->once())
			->method('findAll')
			->with(AgentSuspensionScope::forConversation(
				'chatbot:' . hash('sha256', "chatbot\0example"),
				'conversation-1'
			))
			->willReturn([new AgentSuspensionState(
				true,
				AgentExecutionStatus::AWAITING_APPROVAL,
				[
					['id' => 'request-1', 'kind' => 'approval'],
					['id' => 'request-2', 'kind' => 'approval']
				],
				'scope.resume',
				'2026-08-27T07:00:00+00:00',
				'2026-08-27T07:15:00+00:00',
				AgentSuspensionState::LIFECYCLE_ACTIVE,
				null,
				'suspension-1'
			)]);

		$result = $this->createService($conversationRuntime, [], $suspensionRepository)
			->getState('chatbot', 'example')
			->toArray();

		$this->assertSame('suspension-1', $result['pending_interaction']['id'] ?? null);
		$this->assertSame('scope.resume', $result['pending_interaction']['resume_handle'] ?? null);
		$this->assertSame(
			AgentExecutionStatus::AWAITING_APPROVAL,
			$result['pending_interaction']['status'] ?? null
		);
		$this->assertSame(2, count($result['pending_interaction']['interaction_requests'] ?? []));
		$this->assertSame('request-1', $result['pending_interaction']['interaction_requests'][0]['id'] ?? null);
		$this->assertSame('request-2', $result['pending_interaction']['interaction_requests'][1]['id'] ?? null);
		$this->assertSame(1, count($result['interactions'] ?? []));
	}

	public function testManualRenameUsesManualTitleSource(): void {
		$conversationRuntime = $this->createMock(IAgentConversationService::class);
		$conversationRuntime->expects($this->once())
			->method('renameConversation')
			->with(
				$this->isInstanceOf(AgentConversationRequest::class),
				'conversation-1',
				'My chat',
				AgentConversation::TITLE_SOURCE_MANUAL
			)
			->willReturn($this->state($this->conversation(
				'conversation-1',
				'',
				'My chat',
				AgentConversation::TITLE_SOURCE_MANUAL
			)));

		$result = $this->createService($conversationRuntime)
			->renameConversation('chatbot', 'example', 'conversation-1', ' My chat ');

		$this->assertSame(
			AgentConversation::TITLE_SOURCE_MANUAL,
			$result->getState()->getActiveConversation()?->getTitleSource()
		);
	}

	/**
	 * @param array<string,mixed> $overrides
	 */
	private function createService(
		IAgentConversationService $conversationRuntime,
		array $overrides = [],
		?IAgentSuspensionRepository $suspensionRepository = null
	): ChatbotConversationService {
		$settings = array_merge([
			'chatbot_backend' => 'runtime:missionbay',
			'memory_profile' => 'database-memory',
			'automatic_chat_titles' => true,
			'main_headings' => [],
			'first_message_mode' => 'none',
			'first_messages' => []
		], $overrides);
		$settingsStore = $this->createStub(ISettingsStore::class);
		$settingsStore->method('has')->willReturn(true);
		$settingsStore->method('get')->willReturn($settings);
		$runtimeSelector = $this->createStub(IAgentRuntimeSelector::class);
		$runtimeSelector->method('getDefaultRuntimeId')->willReturn('missionbay');
		$runtimeSelector->method('selectRuntimeId')->willReturn('missionbay');
		$settingsService = new ChatbotSettingsService($settingsStore, $runtimeSelector);
		$textTaskService = $this->createStub(IAgentTextTaskService::class);
		$language = $this->createStub(ILanguage::class);
		$language->method('getLanguage')->willReturn('en');
		$openingMessageService = new ChatbotOpeningMessageService(
			$textTaskService,
			$settingsService,
			$language
		);
		$draftStore = new SessionChatbotConversationDraftStore(new ChatbotDraftSessionStub());

		return new ChatbotConversationService(
			$conversationRuntime,
			$textTaskService,
			$suspensionRepository ?? $this->createStub(IAgentSuspensionRepository::class),
			$settingsService,
			new ChatbotConversationChannelResolver(),
			$openingMessageService,
			$draftStore,
			$this->createStub(ILogger::class)
		);
	}

	private function conversation(
		string $id,
		string $openingMessage = '',
		string $title = 'Chat 2026-07-29 18:00',
		string $titleSource = AgentConversation::TITLE_SOURCE_TEMPORARY
	): AgentConversation {
		return new AgentConversation(
			$id,
			$title,
			$titleSource,
			$openingMessage,
			'2026-07-29T18:00:00+02:00',
			'2026-07-29T18:00:00+02:00',
			'2026-07-29T18:00:00+02:00'
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $messages
	 */
	private function state(AgentConversation $conversation, array $messages = []): AgentConversationState {
		return new AgentConversationState([$conversation], $conversation, $messages, 'assistant');
	}

	private function emptyState(): AgentConversationState {
		return new AgentConversationState([], null, [], 'assistant');
	}
}

require_once __DIR__ . '/ChatbotDraftSessionStub.php';
