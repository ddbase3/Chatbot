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

namespace Base3\Chatbot\Test\Output;

use Base3\AssistantFoundation\Api\IAgentConversationService;
use Base3\AssistantFoundation\Api\IAgentConversationWorkspaceService;
use Base3\AssistantFoundation\Api\IAgentRuntimeSelector;
use Base3\AssistantFoundation\Api\IAgentSuspensionRepository;
use Base3\AssistantFoundation\Api\IAgentTextTaskService;
use Base3\AssistantFoundation\Dto\AgentConversationRequest;
use Base3\Chatbot\Output\ChatbotConversationWorkspaceOutput;
use Base3\Chatbot\Service\ChatbotConversationChannelResolver;
use Base3\Chatbot\Service\ChatbotConversationService;
use Base3\Chatbot\Service\ChatbotOpeningMessageService;
use Base3\Chatbot\Service\ChatbotSettingsService;
use Base3\Chatbot\Service\SessionChatbotConversationDraftStore;
use Base3\Chatbot\Service\WorkspaceRevisionTransport;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Language\Api\ILanguage;
use Base3\CoreFoundation\Logger\Api\ILogger;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ChatbotConversationWorkspaceOutputRevisionTest extends TestCase {

	public function testEncodedArtifactAndInputDownloadsForwardExactRevisionAndStream(): void {
		foreach ([
			['artifact_id' => '12345678-1234-1234-1234-123456789012'],
			['area' => 'input', 'path' => 'input/example.bin']
		] as $identity) {
			$revision = '"opaque-ä/+"';
			$runtime = $this->createMockForIntersectionOfInterfaces([IAgentConversationService::class, IAgentConversationWorkspaceService::class]);
			$runtime->expects($this->once())->method('workspaceAction')->willReturnCallback(
				function(AgentConversationRequest $request, string $id, string $action, array $args, mixed $stream) use ($identity, $revision): array {
					$this->assertSame('conversation-test', $id);
					$this->assertSame('download', $action);
					foreach ($identity + ['etag' => $revision] as $name => $expected) {
						$this->assertSame($expected, $args[$name]);
					}
					$this->assertIsResource($stream);
					fwrite($stream, "a\0b");
					return ['name' => 'example.bin', 'size_bytes' => 3];
				}
			);
			$wire = str_replace('"', '', WorkspaceRevisionTransport::encode($revision));
			$output = $this->createWorkspaceOutputFixture($runtime, ['workspace_action' => 'download', 'etag' => $wire] + $identity, 'GET');
			ob_start();
			try {
				$this->assertSame('', $output->getOutput('php', true));
				$this->assertSame("a\0b", ob_get_contents());
			} finally {
				ob_end_clean();
			}
		}
	}

	public function testMutationsForwardExactRevisionAndLeaveSha256Unchanged(): void {
		foreach ([
			['delete', 'etag', ['area' => 'input', 'path' => 'input/example.bin']],
			['install_artifact', 'catalog_etag', ['artifact_id' => '12345678-1234-1234-1234-123456789012', 'sha256' => str_repeat('a', 64)]]
		] as [$action, $field, $identity]) {
			$runtime = $this->createMockForIntersectionOfInterfaces([IAgentConversationService::class, IAgentConversationWorkspaceService::class]);
			$runtime->expects($this->once())->method('workspaceAction')->willReturnCallback(
				function(AgentConversationRequest $request, string $id, string $actualAction, array $args) use ($action, $field, $identity): array {
					$this->assertSame('conversation-test', $id);
					$this->assertSame($action, $actualAction);
					foreach ($identity + [$field => '"revision-1"'] as $name => $expected) {
						$this->assertSame($expected, $args[$name]);
					}
					return ['confirmed' => true];
				}
			);
			$response = $this->createWorkspaceOutputFixture($runtime, [
				'workspace_action' => $action, $field => WorkspaceRevisionTransport::encode('"revision-1"')
			] + $identity)->getOutput();
			$this->assertSame(['ok' => true, 'data' => ['confirmed' => true]], json_decode($response, true));
		}
	}

	public function testMalformedRevisionAndMissingMutationHeaderNeverReachRuntime(): void {
		foreach ([
			['revision-1', '1'], ['b64u.broken=', '1'], [WorkspaceRevisionTransport::encode('"revision-1"'), '']
		] as [$wire, $header]) {
			$runtime = $this->createMockForIntersectionOfInterfaces([IAgentConversationService::class, IAgentConversationWorkspaceService::class]);
			$runtime->expects($this->never())->method('workspaceAction');
			$output = $this->createWorkspaceOutputFixture($runtime, [
				'workspace_action' => 'delete', 'area' => 'input', 'path' => 'input/example.bin', 'etag' => $wire
			], 'POST', $header);
			$this->assertSame(['ok' => false, 'error' => ['code' => 'workspace_request_failed']], json_decode($output->getOutput(), true));
		}
	}

	public function testValidStaleRevisionStillFailsWhenRuntimeDenies(): void {
		$runtime = $this->createMockForIntersectionOfInterfaces([IAgentConversationService::class, IAgentConversationWorkspaceService::class]);
		$runtime->expects($this->once())->method('workspaceAction')->willReturnCallback(
			function(AgentConversationRequest $request, string $id, string $action, array $args): array {
				$this->assertSame('"stale"', $args['etag']);
				throw new \RuntimeException('Input file revision changed.');
			}
		);
		$response = $this->createWorkspaceOutputFixture($runtime, [
			'workspace_action' => 'delete', 'area' => 'input', 'path' => 'input/example.bin',
			'etag' => WorkspaceRevisionTransport::encode('"stale"')
		])->getOutput();
		$this->assertFalse(json_decode($response, true)['ok']);
		$this->assertSame(400, http_response_code());
	}

	private function createWorkspaceOutputFixture(
		IAgentConversationService&IAgentConversationWorkspaceService $runtime,
		array $parameters,
		string $method = 'POST',
		string $header = '1'
	): ChatbotConversationWorkspaceOutput {
		$settingsStore = $this->createStub(ISettingsStore::class);
		$settingsStore->method('has')->willReturn(true);
		$settingsStore->method('get')->willReturn(['workspace_service' => 'sandbox', 'memory_profile' => 'history']);
		$settings = new ChatbotSettingsService($settingsStore, $this->createStub(IAgentRuntimeSelector::class));
		$tasks = $this->createStub(IAgentTextTaskService::class);
		$logger = $this->createStub(ILogger::class);
		$service = new ChatbotConversationService(
			$runtime, $tasks, $this->createStub(IAgentSuspensionRepository::class), $settings,
			new ChatbotConversationChannelResolver(),
			new ChatbotOpeningMessageService($tasks, $settings, $this->createStub(ILanguage::class)),
			new SessionChatbotConversationDraftStore($this->createStub(ISession::class)), $logger
		);
		$request = $this->createStub(IRequest::class);
		$parameters += ['config_group' => 'uihk-chatbot', 'config_name' => 'default', 'conversation_id' => 'conversation-test'];
		$request->method('request')->willReturnCallback(static fn(string $key, mixed $default = null): mixed => $parameters[$key] ?? $default);
		$request->method('server')->willReturnCallback(static fn(string $key, mixed $default = null): mixed =>
			match ($key) {
				'REQUEST_METHOD' => $method, 'HTTP_X_BASE3_WORKSPACE' => $header,
				'HTTP_SEC_FETCH_SITE' => 'same-origin', default => $default
			});
		return new ChatbotConversationWorkspaceOutput($request, $service, $logger);
	}
}
