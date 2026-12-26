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

use Base3\Chatbot\Dto\ChatbotTurnRequest;
use Base3\Chatbot\Service\ChatbotTurnRequestFactory;
use Base3\Chatbot\Service\WorkspaceRevisionTransport;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
use PHPUnit\Framework\TestCase;

final class WorkspaceRevisionTransportTest extends TestCase {

	public function testStrongOpaqueRevisionsRoundTripWithoutQuotesOnTheWire(): void {
		foreach (['"r1"', '"' . str_repeat('a', 64) . '"', '"catalog-1"', '"!#%+/?=\\~"', '"ä😀"', "\"\xff\""] as $etag) {
			$token = WorkspaceRevisionTransport::encode($etag);
			$this->assertMatchesRegularExpression('/\Ab64u\.[A-Za-z0-9_-]+\z/', $token);
			$this->assertSame($etag, WorkspaceRevisionTransport::decode($token));
			$this->assertSame($etag, WorkspaceRevisionTransport::decode($etag));
		}
		$this->assertSame('b64u.InIxIg', WorkspaceRevisionTransport::encode('"r1"'));
	}

	public function testMalformedAndQuoteStrippedRevisionsAreRejected(): void {
		foreach (['', 'r1', '*', 'W/"r1"', '""', '"a b"', '"a""b"', "\"a\r\nb\"", 'b64u.',
			'b64u.InIxIg=', 'b64u.InIxIh', 'b64u.cmV2', 'b64u.A', 'b64u.InIxIg' . "\n"] as $value) {
			try {
				WorkspaceRevisionTransport::decode($value);
				$this->fail('Invalid revision transport accepted.');
			} catch (\InvalidArgumentException $exception) {
				$this->assertSame('Invalid workspace revision transport.', $exception->getMessage());
			}
		}
	}

	public function testPublishedLinkSurvivesQuoteRemovingHostNormalization(): void {
		$links = $this->createMock(ILinkTargetService::class);
		$links->expects($this->once())->method('getLink')
			->with(['name' => 'chatbotconversationworkspaceoutput'], [
				'config_group' => 'uihk-chatbot', 'config_name' => 'default',
				'conversation_id' => 'conversation-test', 'workspace_action' => 'download',
				'artifact_id' => '12345678-1234-1234-1234-123456789012',
				'etag' => 'b64u.InIxIg'
			])
			->willReturnCallback(static fn(array $target, array $params): string =>
				'/index.php?' . http_build_query($target + $params));
		$factory = new ChatbotTurnRequestFactory($this->createStub(IRequest::class), null, $links);
		$link = $factory->createWorkspaceDownloadLink(new ChatbotTurnRequest([
			'config_group' => 'uihk-chatbot', 'config_name' => 'default', 'conversation_id' => 'conversation-test'
		]));
		parse_str((string)parse_url($link('12345678-1234-1234-1234-123456789012', '"r1"'), PHP_URL_QUERY), $params);
		$received = str_replace('"', '', $params['etag']);
		$this->assertSame('b64u.InIxIg', $received);
		$this->assertSame('"r1"', WorkspaceRevisionTransport::decode($received));
	}
}
