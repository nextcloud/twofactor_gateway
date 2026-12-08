<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Provider\Channel\WhatsApp\Provider\Drivers\WhatsAppBusiness;

/** Classifies templates against the gateway's authentication contract, not the transport API. */
final class TemplateSelectionPolicy {
	/** @return list<string> */
	public static function rejectionCodes(
		string $status,
		string $category,
		TemplateComponentSummary $components,
		string $parameterFormat = '',
	): array {
		$reasons = [];
		if ($status !== 'APPROVED') {
			$reasons[] = 'not_approved';
		}
		if ($category !== 'AUTHENTICATION') {
			$reasons[] = 'not_authentication';
		}
		if ($components->hasUnsupportedComponent) {
			$reasons[] = 'unsupported_components';
		}
		if (($components->bodyKnown && !$components->hasSingleBodyVariable())
			|| !in_array($parameterFormat, ['', 'POSITIONAL'], true)) {
			$reasons[] = 'body_parameters';
		}
		if ($components->hasDynamicHeader || $components->hasDynamicButton) {
			$reasons[] = 'dynamic_components';
		}
		if ($components->buttonsKnown && (!$components->hasCopyCodeButtonAtIndexZero() || $components->hasUnsupportedOtpButton)) {
			$reasons[] = 'unsupported_otp_button';
		}
		return $reasons;
	}

	/** @param list<string> $codes */
	public static function describe(array $codes): string {
		return implode(' ', array_map(static fn (string $code): string => match ($code) {
			'not_approved' => 'Template is not approved.',
			'not_authentication' => 'Template category must be AUTHENTICATION.',
			'unsupported_components' => 'Template contains unsupported or unavailable components.',
			'body_parameters' => 'Template must contain exactly one positional body variable {{1}}.',
			'dynamic_components' => 'Template requires header or button parameters this gateway cannot send.',
			'unsupported_otp_button' => 'Only one Copy Code OTP button at index zero is supported.',
			default => 'Template is not compatible with authentication.',
		}, $codes));
	}
}
