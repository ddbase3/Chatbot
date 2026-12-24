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

use Base3\Chatbot\Service\ChatbotService;

final class ChatbotServiceFlowFilesTestDouble extends ChatbotService {

	public string $systemPromptPath = '';
	public string $agentFlowPath = '';
	public string $suggestionPromptPath = '';
	public string $suggestionFlowPath = '';

	public function inspectSystemPrompt(array $settings): string {
		return $this->getSystemPrompt($settings);
	}

	protected function getSystemPromptFile(): string {
		return $this->systemPromptPath;
	}

	protected function getAgentFlowFile(): string {
		return $this->agentFlowPath;
	}

	protected function getSuggestionPromptFile(): string {
		return $this->suggestionPromptPath;
	}

	protected function getSuggestionFlowFile(): string {
		return $this->suggestionFlowPath;
	}
}
