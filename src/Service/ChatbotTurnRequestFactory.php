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

namespace Base3\Chatbot\Service;

use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
use Base3\Chatbot\Output\ChatbotConversationWorkspaceOutput;
use Base3\Chatbot\Dto\ChatbotTurnRequest;

/**
 * Creates explicit chatbot turn requests from the current HTTP request.
 */
final class ChatbotTurnRequestFactory {

	public function __construct(
		private readonly IRequest $request,
		private readonly ?SessionChatbotConversationDraftStore $draftStore = null,
		private readonly ?ILinkTargetService $linkTargetService = null
	) {}

	public static function getName(): string {
		return 'chatbotturnrequestfactory';
	}

	public function fromCurrentRequest(): ChatbotTurnRequest {
		$prompt = $this->readValue('prompt');
		if ($prompt === null) {
			$prompt = $this->readValue('user');
		}

		return new ChatbotTurnRequest([
			'prompt' => $prompt,
			'config_group' => $this->readValue('config_group'),
			'config_name' => $this->readValue('config_name'),
			'transport_mode' => $this->readValue('transport_mode'),
			'conversation_id' => $this->readValue('conversation_id'),
			'turn_id' => $this->readValue('turn_id'),
			'reference' => $this->readValue('reference'),
			'reference_format' => $this->readValue('reference_format'),
			'resume' => $this->readValue('resume'),
			'resume_handle' => $this->readValue('resume_handle'),
			'resume_response' => $this->readValue('resume_response'),
			'resume_responses' => $this->readValue('resume_responses')
		]);
	}


	public function requireSessionConversationScope(string $channelId, string $conversationId): array {
		if ($this->draftStore === null) throw new \RuntimeException('Session conversation identity unavailable.');
		return $this->draftStore->requireScopeContext($channelId, $conversationId);
	}

	/**
	 * Build host links for artifacts returned during this explicit turn.
	 * The callback captures only the host link generator and turn identity.
	 * The existing workspace download action checks all permissions and the
	 * exact immutable artifact revision again on every GET. The browser link
	 * carries a lossless transport token, not raw HTTP field syntax.
	 *
	 * @return \Closure(string,string):string
	 * @throws \RuntimeException If the host link generator or identity is missing.
	 */
	public function createWorkspaceDownloadLink(ChatbotTurnRequest $turn): \Closure {
		$links = $this->linkTargetService;
		$params = [
			'config_group' => $turn->getConfigGroup(),
			'config_name' => $turn->getConfigName(),
			'conversation_id' => $turn->getConversationId()
		];
		if ($links === null || in_array('', $params, true)) {
			throw new \RuntimeException('Conversation workspace download target unavailable.');
		}
		return static fn(string $artifactId, string $etag): string => $links->getLink(
			['name' => ChatbotConversationWorkspaceOutput::getName()],
			$params + ['workspace_action' => 'download', 'artifact_id' => $artifactId, 'etag' => WorkspaceRevisionTransport::encode($etag)]
		);
	}

	private function readValue(string $key): mixed {
		$value = $this->request->request($key);

		return $value !== null ? $value : $this->request->get($key);
	}
}
