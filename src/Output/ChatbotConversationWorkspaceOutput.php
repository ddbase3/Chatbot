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

use Base3\CoreFoundation\Api\IOutput;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\Chatbot\Service\ChatbotConversationService;
use Base3\Chatbot\Service\WorkspaceRevisionTransport;
use RuntimeException;
use Throwable;

/**
 * Authenticated conversation file actions using the existing configured runtime.
 */
final class ChatbotConversationWorkspaceOutput implements IOutput {

	public function __construct(
		private readonly IRequest $request,
		private readonly ChatbotConversationService $conversationService,
		private readonly ILogger $logger
	) {}

	public static function getName(): string { return 'chatbotconversationworkspaceoutput'; }
	public function getHelp(): string {
		return 'Conversation workspace upload, input deletion, input and artifact download, ' .
			'and explicit skill installation.';
	}

	public function getOutput(string $out = 'json', bool $final = false): string {
		$stream = null;
		try {
			$method = strtoupper((string)$this->request->server('REQUEST_METHOD', ''));
			if (strtolower((string)$this->request->server('HTTP_SEC_FETCH_SITE', '')) === 'cross-site') throw new RuntimeException('Invalid workspace request.');
			$action = $this->value('workspace_action');
			if (!in_array($action, ['list', 'upload', 'download', 'delete', 'install', 'install_artifact'], true)) {
				throw new RuntimeException('Invalid workspace action.');
			}
			$download = $action === 'download';
			if ($download ? $method !== 'GET' : ($method !== 'POST' || $this->request->server('HTTP_X_BASE3_WORKSPACE') !== '1')) {
				throw new RuntimeException('Invalid workspace request.');
			}
			// The custom header is mandatory on mutations, including multipart forms.
			// Do not enable cross-origin access to this authenticated endpoint.
			$args = [];
			foreach (['artifact_id','etag','sha256','catalog_etag','cursor','area','path'] as $key) {
				$value = $this->value($key);
				if ($value !== '') {
					$args[$key] = in_array($key, ['etag', 'catalog_etag'], true)
						? WorkspaceRevisionTransport::decode($value)
						: $value;
				}
			}
			if ($action === 'upload' || $action === 'install') {
				$file = $this->request->files('file');
				if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
					|| !is_uploaded_file($file['tmp_name']) || !is_int($file['size'] ?? null) || !is_string($file['name'] ?? null)) {
					throw new RuntimeException('Invalid workspace upload.');
				}
				$stream = fopen($file['tmp_name'], 'rb');
				$args['name'] = $file['name'];
				$args['length'] = $file['size'];
			} elseif ($download) {
				// Verify the entire remote transfer before sending any bytes to the browser.
				$stream = tmpfile();
			}
			if (($download || in_array($action, ['upload','install'], true)) && !is_resource($stream)) {
				throw new RuntimeException('Workspace transfer stream unavailable.');
			}
			$result = $this->conversationService->workspaceAction(
				$this->value('config_group'), $this->value('config_name'), $this->value('conversation_id'), $action, $args, $stream
			);
			if ($download) {
				if (!$final || headers_sent() || !rewind($stream)) throw new RuntimeException('Download response unavailable.');
				header('Content-Type: application/octet-stream');
				header('Content-Disposition: attachment; filename="artifact"; filename*=UTF-8\'\'' . rawurlencode($result['name']));
				header('Content-Length: ' . $result['size_bytes']);
				header('Cache-Control: no-store, private');
				header('X-Content-Type-Options: nosniff');
				fpassthru($stream);
				return '';
			}
			$this->jsonHeaders();
			return json_encode(['ok' => true, 'data' => $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
		} catch (Throwable $exception) {
			$this->logger->warning('Conversation workspace request failed.', ['exception' => $exception]);
			http_response_code(400);
			$this->jsonHeaders();
			// Technical details are not user-facing, including remote paths and credentials.
			return '{"ok":false,"error":{"code":"workspace_request_failed"}}';
		} finally {
			if (is_resource($stream)) fclose($stream);
		}
	}

	private function value(string $key): string {
		$value = $this->request->request($key, '');
		if (!is_string($value)) throw new RuntimeException('Invalid workspace parameter.');
		return $value;
	}

	private function jsonHeaders(): void {
		if (!headers_sent()) {
			header('Content-Type: application/json; charset=UTF-8');
			header('Cache-Control: no-store, private');
			header('X-Content-Type-Options: nosniff');
		}
	}
}
