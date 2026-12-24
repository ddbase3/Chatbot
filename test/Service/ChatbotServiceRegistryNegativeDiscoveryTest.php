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

use Base3\CoreFoundation\Api\IClassMap;
use Base3\Chatbot\Api\IChatbotService;
use Base3\Chatbot\Service\ChatbotServiceRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ChatbotServiceRegistryNegativeDiscoveryTest extends TestCase {

	public function testEmptyServiceListIsCachedAndDoesNotInvokeDiscoveryRepeatedly(): void {
		$map = $this->createMock(IClassMap::class);
		$map->expects($this->once())->method('getInstancesByInterface')
			->with(IChatbotService::class)->willReturn([]);
		$registry = new ChatbotServiceRegistry($map);
		$this->assertFalse($registry->has('unregistered'));
		$this->assertFalse($registry->has('another'));
		try {
			$registry->get('unregistered');
			$this->fail('An unregistered service was resolved.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString('unregistered', $exception->getMessage());
		}
	}

	public function testInvalidIdentifierIsRejectedBeforeScanningClassMap(): void {
		$map = $this->createMock(IClassMap::class);
		$map->expects($this->never())->method('getInstancesByInterface');
		$registry = new ChatbotServiceRegistry($map);
		$this->assertFalse($registry->has(' ! ? '));
		try {
			$registry->get(' ! ? ');
			$this->fail('Empty normalized service ID was accepted.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString('[empty]', $exception->getMessage());
		}
	}

	public function testClassmapDiscoveryFailureIsPropagatedWithoutChoosingAnotherBackend(): void {
		$map = $this->createMock(IClassMap::class);
		$map->expects($this->once())->method('getInstancesByInterface')
			->with(IChatbotService::class)->willReturnCallback(static function(): never {
				throw new RuntimeException('Service discovery unavailable');
			});
		$registry = new ChatbotServiceRegistry($map);
		try {
			$registry->get('dummychatbotservice');
			$this->fail('Classmap failure was hidden.');
		} catch (RuntimeException $exception) {
			$this->assertSame('Service discovery unavailable', $exception->getMessage());
		}
	}

	public function testDiscoveredServiceWithEmptyTechnicalNameIsRejected(): void {
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([new ChatbotServiceWithoutNameFixture()]);
		try {
			(new ChatbotServiceRegistry($map))->has('anything');
			$this->fail('A service without a technical name was accepted.');
		} catch (RuntimeException $exception) {
			$this->assertSame('Chatbot service returned an empty technical name.', $exception->getMessage());
		}
	}

	public function testUnknownServiceErrorUsesCanonicalIdentifier(): void {
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([new ChatbotServiceRegistryTestDouble()]);
		$registry = new ChatbotServiceRegistry($map);
		try {
			$registry->get('  UNREGISTERED ! SERVICE  ');
			$this->fail('Unknown service resolved unexpectedly.');
		} catch (RuntimeException $exception) {
			$this->assertSame('Unknown chatbot service: unregisteredservice', $exception->getMessage());
		}
	}
}

require_once __DIR__ . '/ChatbotServiceWithoutNameFixture.php';

require_once __DIR__ . '/ChatbotServiceRegistryTestDouble.php';
