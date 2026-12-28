<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\WhatsApp\Provider\Drivers\WhatsAppBusiness;

/** Transport-independent description of a Meta template's requirements. */
final readonly class TemplateComponentSummary {
	/**
	 * @param list<string> $bodyVariables
	 * @param list<int> $copyCodeButtonIndexes
	 */
	private function __construct(
		public string $body,
		public string $header,
		public string $footer,
		public array $bodyVariables,
		public array $copyCodeButtonIndexes,
		public bool $hasUnsupportedOtpButton,
		public bool $hasDynamicHeader,
		public bool $hasDynamicButton,
		public bool $hasUnsupportedComponent,
		public bool $bodyKnown,
		public bool $buttonsKnown,
	) {
	}

	public static function fromMeta(mixed $rawComponents): self {
		if (!is_array($rawComponents)) {
			return new self('', '', '', [], [], false, false, false, true, false, false);
		}

		[$components, $invalidComponents] = self::indexComponents($rawComponents);
		$bodyKnown = is_string($components['BODY']['text'] ?? null);
		$body = self::text($components['BODY']['text'] ?? null);
		$header = self::text($components['HEADER']['text'] ?? null);
		$footer = self::text($components['FOOTER']['text'] ?? null);

		$hasDynamicHeader = isset($components['HEADER'])
			&& (self::hasVariable($header)
				|| self::upper($components['HEADER']['format'] ?? 'TEXT') !== 'TEXT');
		$rawButtons = isset($components['BUTTONS']) ? ($components['BUTTONS']['buttons'] ?? null) : [];
		[$copyCodeIndexes, $unsupportedOtp, $dynamicButton, $invalidButtons] = self::inspectButtons($rawButtons);

		preg_match_all('/\{\{\s*([^{}]+?)\s*\}\}/', $body, $matches);
		return new self(
			$body,
			$header,
			$footer,
			$matches[1] ?? [],
			$copyCodeIndexes,
			$unsupportedOtp,
			$hasDynamicHeader,
			$dynamicButton,
			$invalidComponents || !$bodyKnown || self::hasVariable($footer) || $invalidButtons,
			$bodyKnown,
			!$invalidButtons && !$invalidComponents,
		);
	}

	/** @return array{array<string, array<string, mixed>>, bool} */
	private static function indexComponents(array $rawComponents): array {
		$indexed = [];
		$invalid = false;
		foreach ($rawComponents as $component) {
			if (!is_array($component)) {
				$invalid = true;
				continue;
			}

			$type = self::upper($component['type'] ?? null);
			if (!in_array($type, ['BODY', 'HEADER', 'FOOTER', 'BUTTONS'], true) || isset($indexed[$type])) {
				$invalid = true;
				continue;
			}
			$indexed[$type] = $component;
		}
		return [$indexed, $invalid];
	}

	/** @return array{list<int>, bool, bool, bool} */
	private static function inspectButtons(mixed $rawButtons): array {
		if (!is_array($rawButtons) || !array_is_list($rawButtons)) {
			return [[], false, false, true];
		}

		$copyCodeIndexes = [];
		$unsupportedOtp = false;
		$dynamicButton = false;
		$invalid = false;
		foreach ($rawButtons as $index => $button) {
			if (!is_array($button)) {
				$invalid = true;
				continue;
			}
			$type = self::upper($button['type'] ?? null);
			$url = self::text($button['url'] ?? null);
			if ($type === 'OTP') {
				if (self::upper($button['otp_type'] ?? null) === 'COPY_CODE') {
					$copyCodeIndexes[] = $index;
				} else {
					$unsupportedOtp = true;
				}
			} elseif ($type === 'URL' && self::isCopyCodeUrl($url)) {
				// Graph GET represents approved Copy Code buttons as URLs.
				$copyCodeIndexes[] = $index;
			} elseif ($type === 'URL') {
				$dynamicButton = $dynamicButton || self::hasVariable(rawurldecode($url));
			} elseif (!in_array($type, ['QUICK_REPLY', 'PHONE_NUMBER'], true)) {
				$invalid = true;
			}
		}
		return [$copyCodeIndexes, $unsupportedOtp, $dynamicButton, $invalid];
	}

	private static function isCopyCodeUrl(string $url): bool {
		$parts = parse_url($url);
		if (!is_array($parts)
			|| ($parts['scheme'] ?? '') !== 'https'
			|| ($parts['host'] ?? '') !== 'www.whatsapp.com'
			|| ($parts['path'] ?? '') !== '/otp/code/'
			|| isset($parts['user']) || isset($parts['pass'])
			|| isset($parts['port']) || isset($parts['fragment'])) {
			return false;
		}
		$query = $parts['query'] ?? '';
		parse_str($query, $parameters);
		return ($parameters['otp_type'] ?? null) === 'COPY_CODE'
			&& ($parameters['code'] ?? null) === 'otp{{1}}'
			&& substr_count(rawurldecode($query), '{{') === 1
			&& substr_count($query, 'otp_type=') === 1
			&& preg_match_all('/(?:^|&)code=/', $query) === 1;
	}

	public function hasSingleBodyVariable(): bool {
		return $this->bodyVariables === ['1'] && substr_count($this->body, '{{') === 1;
	}

	public function hasCopyCodeButtonAtIndexZero(): bool {
		return $this->copyCodeButtonIndexes === [0];
	}

	private static function text(mixed $value): string {
		return is_string($value) ? $value : '';
	}

	private static function upper(mixed $value): string {
		return strtoupper(trim(self::text($value)));
	}

	private static function hasVariable(string $value): bool {
		return str_contains($value, '{{');
	}
}
