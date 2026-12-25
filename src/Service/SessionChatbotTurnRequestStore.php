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

use Base3\Chatbot\Api\IChatbotTurnRequestStore;
use Base3\Chatbot\Dto\PendingChatbotTurn;
use Base3\CoreFoundation\Session\Api\ISession;

/**
 * Session-backed, one-time store for large chatbot turn payloads.
 */
final class SessionChatbotTurnRequestStore implements IChatbotTurnRequestStore {

	public const SESSION_KEY = 'chatbot_pending_turns';
	public const TTL_SECONDS = 300;

	public static function getName(): string {
		return 'sessionchatbotturnrequeststore';
	}

	public function __construct(private readonly ISession $session) {}

	public function store(PendingChatbotTurn $turn): string {
		return $this->session->withSession(function() use ($turn): string {
			$entries = $this->currentEntries();
			$id = bin2hex(random_bytes(24));
			$entries[$id] = [
				'created_at' => time(),
				'expires_at' => time() + self::TTL_SECONDS,
				'turn' => $turn->toArray()
			];
			$this->session->set(self::SESSION_KEY, $entries);
			return $id;
		});
	}

	public function claim(string $id): ?PendingChatbotTurn {
		$id = strtolower(trim($id));
		if (preg_match('/^[a-f0-9]{48}$/', $id) !== 1) return null;
		return $this->session->withSession(function() use ($id): ?PendingChatbotTurn {
			$entries = $this->currentEntries();
			$entry = $entries[$id] ?? null;
			unset($entries[$id]);
			$this->session->set(self::SESSION_KEY, $entries);
			if (!is_array($entry) || !is_array($entry['turn'] ?? null)) return null;
			return PendingChatbotTurn::fromArray($entry['turn']);
		});
	}

	private function currentEntries(): array {
		$entries = $this->session->get(self::SESSION_KEY, []);
		if (!is_array($entries)) return [];
		$now = time();
		foreach ($entries as $id => $entry) {
			$expiresAt = is_array($entry) ? (int)($entry['expires_at'] ?? 0) : 0;
			if ($expiresAt <= $now) unset($entries[$id]);
		}
		return $entries;
	}
}
