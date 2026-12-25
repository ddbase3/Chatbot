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

use Base3\AssistantFoundation\Dto\AgentExecutionEvent;
use Base3\AssistantRuntime\Service\CollectingAgentEventSink;
use Base3\CoreFoundation\Language\Api\ILanguage;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\Chatbot\Api\IChatbotService;
use Base3\Chatbot\Dto\ChatbotTurnRequest;
use Base3\Chatbot\Dto\ChatbotTurnResult;
use Throwable;

/**
 * Shared REST and SSE response handling for every chatbot backend.
 */
final class ChatbotTurnResponder {

	public function __construct(
		private readonly ILanguage $language,
		private readonly ChatbotTurnCancellationService $cancellationService,
		private readonly ILogger $logger,
		private readonly ISession $session
	) {}

	public static function getName(): string {
		return 'chatbotturnresponder';
	}

	public function respondRest(
		IChatbotService $service,
		ChatbotTurnRequest $request,
		bool $final = false
	): string {
		if ($final && !headers_sent()) {
			header('Content-Type: application/json; charset=UTF-8');
		}

		$sink = new CancellableAgentEventSink(
			new CollectingAgentEventSink(),
			$this->cancellationService,
			$request->getTurnId()
		);

		try {
			$this->cancellationService->bindRunningSession();
			if (!$this->session->release()) throw new \RuntimeException('Chatbot session could not be saved and released.');
			$result = $service->executeTurn($request, $sink);
			if ($sink->isCancelled() || $result->getType() === 'cancelled') {
				$result = ChatbotTurnResult::cancelled();
			}
		}
		catch (Throwable $exception) {
			if ($this->isCancelledAfterFailure($sink, $service, $request)) {
				$result = ChatbotTurnResult::cancelled();
			}
			else {
				$this->logExecutionFailure($exception, $service, $request, 'rest');
				$result = ChatbotTurnResult::error('[Chatbot runtime error] ' . $exception->getMessage());
			}
		}
		finally {
			$this->clearCancellation($request->getTurnId());
		}

		$json = json_encode(
			$result->toArray(),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
		);

		return is_string($json)
			? $json
			: '{"type":"error","text":"Chatbot response could not be encoded."}';
	}

	public function respondSse(IChatbotService $service, ChatbotTurnRequest $request): string {
		$transportSink = new SseAgentEventSink();
		$sink = new CancellableAgentEventSink(
			$transportSink,
			$this->cancellationService,
			$request->getTurnId()
		);

		try {
			$this->cancellationService->bindRunningSession();
			if (!$this->session->release()) throw new \RuntimeException('Chatbot session could not be saved and released.');
			$transportSink->start();
			$result = $service->executeTurn($request, $sink);
			if ($sink->isCancelled() || $result->getType() === 'cancelled') {
				$transportSink->finish('cancelled');
			}
			else {
				$this->emitTerminalFallbacks($transportSink, $result);
			}
		}
		catch (Throwable $exception) {
			if ($this->isCancelledAfterFailure($sink, $service, $request)) {
				$transportSink->finish('cancelled');
			}
			else {
				$this->logExecutionFailure($exception, $service, $request, 'sse');
				$userMessage = $this->getUserMessage(
					'runtime_error',
					'A technical error occurred. The request could not be completed.'
				);
				if (!$transportSink->hasEmitted('token')) {
					$transportSink->emit(new AgentExecutionEvent('token', ['text' => $userMessage]));
				}
				if (!$transportSink->hasEmitted('error')) {
					$transportSink->emit(new AgentExecutionEvent('error', [
						'message' => $exception->getMessage(),
						'user_message' => $userMessage,
						'type' => get_class($exception),
						'code' => $exception->getCode()
					]));
				}
				$transportSink->finish('error');
			}
		}
		finally {
			$this->clearCancellation($request->getTurnId());
		}

		return '';
	}

	public function getUserMessage(string $key, string $fallback): string {
		$language = strtolower(str_replace('_', '-', trim($this->language->getLanguage())));
		$language = explode('-', $language)[0] ?? 'en';
		if (!in_array($language, ['ar', 'bg', 'de', 'en', 'es', 'fr', 'hi', 'it', 'pl', 'pt', 'ru', 'zh'], true)) {
			$language = 'en';
		}

		$basePath = dirname(__DIR__, 2) . '/lang/Configuration/';
		$files = $basePath === ''
			? []
			: array_values(array_unique([$basePath . $language . '.ini', $basePath . 'en.ini']));

		foreach ($files as $filename) {
			if (!is_file($filename) || !is_readable($filename)) {
				continue;
			}
			$data = parse_ini_file($filename, true);
			$section = is_array($data['chatbot_configuration'] ?? null) ? $data['chatbot_configuration'] : [];
			$value = $section[$key] ?? null;
			if (is_scalar($value) && trim((string)$value) !== '') {
				return trim((string)$value);
			}
		}

		return $fallback;
	}

	private function emitTerminalFallbacks(SseAgentEventSink $sink, ChatbotTurnResult $result): void {
		$payload = $result->toArray();

		if ($result->getType() === 'message') {
			if (!$sink->hasEmitted('msgid')) {
				$sink->emit(new AgentExecutionEvent('msgid', ['id' => $result->getId()]));
			}
			if (!$sink->hasEmitted('token') && $result->getText() !== '') {
				$sink->emit(new AgentExecutionEvent('token', ['text' => $result->getText()]));
			}
		}
		elseif ($result->getType() === 'interaction_required' && !$sink->hasEmitted('agent.interaction.required')) {
			$sink->emit(new AgentExecutionEvent('agent.interaction.required', $payload));
		}
		elseif ($result->getType() === 'error' && !$sink->hasEmitted('error')) {
			$sink->emit(new AgentExecutionEvent('error', [
				'message' => $result->getText(),
				'user_message' => $result->getText()
			]));
		}

		$sink->finish($this->resolveTerminalStatus($result, $payload));
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	private function resolveTerminalStatus(ChatbotTurnResult $result, array $payload): ?string {
		if ($result->getType() === 'cancelled') {
			return 'cancelled';
		}

		if ($result->getType() === 'error') {
			return 'error';
		}

		if ($result->getType() === 'interaction_required') {
			$status = trim((string)($payload['status'] ?? ''));
			return $status !== '' ? $status : 'interaction_required';
		}

		return null;
	}

	private function logExecutionFailure(
		Throwable $exception,
		IChatbotService $service,
		ChatbotTurnRequest $request,
		string $transport
	): void {
		$this->logger->error(
			'Chatbot ' . strtoupper($transport) . ' turn failed '
				. '(service=' . get_class($service)
				. ', config=' . $request->getConfigGroup() . '/' . $request->getConfigName()
				. ', turn=' . $request->getTurnId() . '): '
				. get_class($exception) . ': ' . $exception->getMessage()
				. ' at ' . $exception->getFile() . ':' . $exception->getLine(),
			[
				'scope' => 'chatbot',
				'exception' => $exception
			]
		);
	}

	private function isCancelledAfterFailure(CancellableAgentEventSink $sink, IChatbotService $service, ChatbotTurnRequest $request): bool {
		try {
			return $sink->isCancelled();
		} catch (Throwable $failure) {
			$this->logExecutionFailure($failure, $service, $request, 'cancellation-check');
			return false;
		}
	}

	private function clearCancellation(string $turnId): void {
		try {
			$this->cancellationService->clear($turnId);
		}
		catch (Throwable) {
		}
	}
}
