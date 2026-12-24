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

namespace Base3\Chatbot\Output;

use Base3\AssistantFoundation\Dto\AgentExecutionEvent;
use Base3\CoreFoundation\Api\IOutput;
use Base3\CoreFoundation\Api\IRequest;
use Base3\Chatbot\Api\IChatbotTurnRequestStore;
use Base3\Chatbot\Service\ChatbotServiceRegistry;
use Base3\Chatbot\Service\ChatbotTurnResponder;
use Base3\Chatbot\Service\SseAgentEventSink;
use Throwable;

/**
 * Claims one prepared chatbot turn and executes it directly over SSE.
 */
final class ChatbotTurnStreamOutput implements IOutput {

	public function __construct(
		private readonly IRequest $request,
		private readonly IChatbotTurnRequestStore $turnStore,
		private readonly ChatbotServiceRegistry $serviceRegistry,
		private readonly ChatbotTurnResponder $turnResponder
	) {}

	public static function getName(): string {
		return 'chatbotturnstream';
	}

	public function getOutput(string $out = 'html', bool $final = false): string {
		$id = trim((string)($this->request->get('id') ?? ''));
		$turn = null;

		try {
			$turn = $this->turnStore->claim($id);
		}
		catch (Throwable $exception) {
			return $this->emitBootstrapError($exception->getMessage());
		}


		if ($turn === null) {
			return $this->emitBootstrapError('Invalid or expired chatbot turn id.');
		}

		try {
			$service = $this->serviceRegistry->get($turn->getServiceId());
		}
		catch (Throwable $exception) {
			return $this->emitBootstrapError($exception->getMessage());
		}

		return $this->turnResponder->respondSse($service, $turn->getRequest());
	}

	public function getHelp(): string {
		return 'Executes a prepared single-use chatbot turn through Server-Sent Events.';
	}

	private function emitBootstrapError(string $message): string {
		$sink = new SseAgentEventSink();
		$sink->start();
		$sink->emit(new AgentExecutionEvent('error', [
			'message' => $message,
			'user_message' => $this->turnResponder->getUserMessage(
				'stream_start_error',
				'The chat stream could not be started.'
			)
		]));
		$sink->finish('error');

		return '';
	}
}
