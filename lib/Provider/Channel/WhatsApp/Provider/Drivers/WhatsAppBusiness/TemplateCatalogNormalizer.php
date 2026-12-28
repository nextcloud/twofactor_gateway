<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\WhatsApp\Provider\Drivers\WhatsAppBusiness;

/** Maps Meta's untrusted catalog response into the stable wizard view model. */
final class TemplateCatalogNormalizer {
	/**
	 * @param array<mixed> $rawTemplates
	 * @return list<array<string, string|bool|list<string>>>
	 */
	public function normalize(array $rawTemplates): array {
		$templates = [];
		foreach ($rawTemplates as $rawTemplate) {
			if (!is_array($rawTemplate)) {
				continue;
			}

			$name = self::text($rawTemplate['name'] ?? null);
			$language = self::text($rawTemplate['language'] ?? null);
			if ($name === '' || $language === '') {
				continue;
			}

			$status = strtoupper(self::text($rawTemplate['status'] ?? null));
			$category = strtoupper(self::text($rawTemplate['category'] ?? null));
			$components = TemplateComponentSummary::fromMeta($rawTemplate['components'] ?? null);
			$codes = TemplateSelectionPolicy::rejectionCodes(
				$status,
				$category,
				$components,
				strtoupper(self::text($rawTemplate['parameter_format'] ?? null)),
			);

			$templates[] = [
				'name' => $name,
				'language' => $language,
				'status' => $status,
				'category' => $category,
				'body' => $components->body,
				'header' => $components->header,
				'footer' => $components->footer,
				'is_selectable' => $codes === [],
				'unselectable_reason' => TemplateSelectionPolicy::describe($codes),
				'rejection_codes' => $codes,
			];
		}
		usort($templates, static fn (array $a, array $b): int => (int)$b['is_selectable'] <=> (int)$a['is_selectable']
			?: strcmp($a['name'], $b['name']) ?: strcmp($a['language'], $b['language']));
		return $templates;
	}

	private static function text(mixed $value): string {
		return is_string($value) ? trim($value) : '';
	}
}
