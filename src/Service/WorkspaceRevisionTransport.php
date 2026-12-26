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

/**
 * Lossless browser transport for opaque strong workspace ETags.
 *
 * The provider and agent contracts continue to use complete quoted ETags.
 * This class only changes their representation in host URLs and form fields.
 */
final class WorkspaceRevisionTransport {

	private const PREFIX = 'b64u.';

	/**
	 * Encode the complete strong ETag, including its quotation marks.
	 *
	 * @param string $etag Exact strong provider ETag.
	 * @return string Canonical unpadded base64url token with a format prefix.
	 * @throws \InvalidArgumentException If the ETag is not strong and well-formed.
	 */
	public static function encode(string $etag): string {
		self::assertStrong($etag);

		return self::PREFIX . rtrim(strtr(base64_encode($etag), '+/', '-_'), '=');
	}

	/**
	 * Recover the exact ETag from a browser parameter.
	 *
	 * Already-persisted links with a complete quoted strong ETag remain valid.
	 * Bare, weak, malformed, noncanonical and quote-stripped values are rejected;
	 * no missing bytes are guessed. Authorization and revision checks are separate.
	 *
	 * @param string $value Canonical browser token or complete legacy ETag.
	 * @return string Exact quoted ETag for the existing runtime.
	 * @throws \InvalidArgumentException On malformed or noncanonical input.
	 */
	public static function decode(string $value): string {
		if (!str_starts_with($value, self::PREFIX)) {
			self::assertStrong($value);
			return $value;
		}

		$payload = substr($value, strlen(self::PREFIX));
		if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $payload)) {
			throw new \InvalidArgumentException('Invalid workspace revision transport.');
		}

		$etag = base64_decode(strtr($payload, '-_', '+/'), true);
		if ($etag === false || self::encode($etag) !== $value) {
			throw new \InvalidArgumentException('Invalid workspace revision transport.');
		}

		return $etag;
	}

	private static function assertStrong(string $etag): void {
		// Match the existing strong HTTP ETag grammar without assuming a hash format.
		if (!preg_match('/\A"[\x21\x23-\x7e\x80-\xff]+"\z/', $etag)) {
			throw new \InvalidArgumentException('Invalid workspace revision transport.');
		}
	}
}
