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

use Base3\AssistantFoundation\Api\IAssistantResponseExtension;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\Chatbot\Service\ChatbotExtensionRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ChatbotExtensionRegistryTest extends TestCase {

	public function testDiscoveryNormalizesIdsAndOrdersByPriorityThenId(): void {
		$first = $this->extension('zeta', 10);
		$second = $this->extension('beta', 1);
		$third = $this->extension('alpha', 10);
		$map = $this->createMock(IClassMap::class);
		$map->expects($this->once())->method('getInstancesByInterface')->with(IAssistantResponseExtension::class)->willReturn([$first, $second, $third]);
		$registry = new ChatbotExtensionRegistry($map);
		$this->assertSame('chatbotextensionregistry', ChatbotExtensionRegistry::getName());
		$this->assertSame(['beta', 'alpha', 'zeta'], array_keys($registry->all()));
		$this->assertSame($first, $registry->all()['zeta']);
	}

	public function testEmptyDiscoveryReturnsEmptyArray(): void {
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([]);
		$this->assertSame([], (new ChatbotExtensionRegistry($map))->all());
	}

	public function testInvalidDiscoveredInstanceIsRejected(): void {
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn(['invalid']);
		$this->expectException(RuntimeException::class);
		(new ChatbotExtensionRegistry($map))->all();
	}

	public function testInvalidExtensionTechnicalIdsAreRejected(): void {
		foreach (['', ' a b ', 'Uppercase', 'bad/slash'] as $id) {
			$map = $this->createStub(IClassMap::class);
			$map->method('getInstancesByInterface')->willReturn([$this->extension($id, 1)]);
			try {
				(new ChatbotExtensionRegistry($map))->all();
				$this->fail('Invalid extension ID accepted.');
			} catch (RuntimeException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testDuplicateNormalizedIdsAreRejected(): void {
		$map = $this->createStub(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([$this->extension('same', 1), $this->extension(' same ', 2)]);
		$this->expectException(RuntimeException::class);
		(new ChatbotExtensionRegistry($map))->all();
	}

	private function extension(string $id, int $priority): IAssistantResponseExtension {
		$extension = $this->createStub(IAssistantResponseExtension::class);
		$extension->method('id')->willReturn($id);
		$extension->method('getPriority')->willReturn($priority);
		return $extension;
	}
}
