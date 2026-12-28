<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorGateway\Tests\Unit\Provider\Channel\WhatsApp\Provider\Drivers\WhatsAppBusiness;

use OCA\TwoFactorGateway\Provider\Channel\WhatsApp\Provider\Drivers\WhatsAppBusiness\TemplateCatalogNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TemplateCatalogNormalizerTest extends TestCase {
	#[DataProvider('eligibilityCases')]
	public function testCompatibilityDecision(
		string $status,
		string $category,
		mixed $components,
		array $expectedCodes,
		string $format = '',
	): void {
		$catalog = (new TemplateCatalogNormalizer())->normalize([[
			'name' => 'verification_code',
			'language' => 'pt_BR',
			'status' => $status,
			'category' => $category,
			'components' => $components,
			'parameter_format' => $format,
		]]);
		$this->assertCount(1, $catalog);
		$this->assertSame($expectedCodes === [], $catalog[0]['is_selectable']);
		$this->assertSame($expectedCodes, $catalog[0]['rejection_codes']);
		$this->assertSame($expectedCodes === [], $catalog[0]['unselectable_reason'] === '');
	}

	public static function eligibilityCases(): array {
		$body = ['type' => 'BODY', 'text' => 'Your code is {{1}}'];
		$bodyWithoutVariable = ['type' => 'BODY', 'text' => 'Your code'];
		$copy = ['type' => 'OTP', 'otp_type' => 'COPY_CODE'];
		$copyButtons = ['type' => 'BUTTONS', 'buttons' => [$copy]];
		$oneTapButtons = ['type' => 'BUTTONS', 'buttons' => [
			['type' => 'OTP', 'otp_type' => 'ONE_TAP'],
		]];
		$staticUrl = ['type' => 'BUTTONS', 'buttons' => [
			['type' => 'URL', 'url' => 'https://example.com'],
		]];
		$dynamicUrl = ['type' => 'BUTTONS', 'buttons' => [
			['type' => 'URL', 'url' => 'https://example.com/{{1}}'],
		]];
		$category = 'not_authentication';
		$approval = 'not_approved';
		$component = 'unsupported_components';
		$parameter = 'body_parameters';
		$dynamic = 'dynamic_components';
		$button = 'unsupported_otp_button';
		$url = 'https://www.whatsapp.com/otp/code/?otp_type=COPY_CODE&code=otp{{1}}';
		$urlButtons = ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => $url]]];

		return [
			'approved OTP' => ['APPROVED', 'AUTHENTICATION', [$body, $copyButtons], []],
			'approved Graph URL' => ['APPROVED', 'AUTHENTICATION', [$body, $urlButtons], []],
			'case insensitive' => [' approved ', ' authentication ', [$body, $copyButtons], []],
			'utility one variable' => ['APPROVED', 'UTILITY', [$body], [$category, $button]],
			'marketing fixed URL' => ['APPROVED', 'MARKETING', [$body, $staticUrl], [$category, $button]],
			'unknown category' => ['APPROVED', '', [$body], [$category, $button]],
			'pending' => ['PENDING', 'AUTHENTICATION', [$body, $copyButtons], [$approval]],
			'missing copy button' => ['APPROVED', 'AUTHENTICATION', [$body], [$button]],
			'one tap' => ['APPROVED', 'AUTHENTICATION', [$body, $oneTapButtons], [$button]],
			'multiple copy buttons' => ['APPROVED', 'AUTHENTICATION', [$body, ['type' => 'BUTTONS', 'buttons' => [$copy, $copy]]], [$button]],
			'copy button not first' => ['APPROVED', 'AUTHENTICATION', [$body, ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => 'https://example.invalid'], $copy]]], [$button]],
			'missing parameter' => ['APPROVED', 'AUTHENTICATION', [$bodyWithoutVariable, $copyButtons], [$parameter]],
			'utility no parameter' => ['APPROVED', 'UTILITY', [$bodyWithoutVariable], [$category, $parameter, $button]],
			'utility two parameters' => ['APPROVED', 'UTILITY', [['type' => 'BODY', 'text' => '{{1}} and {{2}}']], [$category, $parameter, $button]],
			'repeated parameter' => ['APPROVED', 'AUTHENTICATION', [['type' => 'BODY', 'text' => '{{1}} and {{1}}'], $copyButtons], [$parameter]],
			'named parameter' => ['APPROVED', 'AUTHENTICATION', [['type' => 'BODY', 'text' => '{{code}}'], $copyButtons], [$parameter], 'NAMED'],
			'mixed parameters' => ['APPROVED', 'AUTHENTICATION', [['type' => 'BODY', 'text' => '{{1}} {{name}}'], $copyButtons], [$parameter]],
			'named format' => ['APPROVED', 'AUTHENTICATION', [$body, $copyButtons], [$parameter], 'NAMED'],
			'header variable' => ['APPROVED', 'AUTHENTICATION', [$body, $copyButtons, ['type' => 'HEADER', 'text' => 'Hello {{name}}']], [$dynamic]],
			'media header' => ['APPROVED', 'AUTHENTICATION', [$body, $copyButtons, ['type' => 'HEADER', 'format' => 'IMAGE']], [$dynamic]],
			'dynamic URL' => ['APPROVED', 'AUTHENTICATION', [$body, $dynamicUrl], [$dynamic, $button]],
			'lookalike URL' => ['APPROVED', 'AUTHENTICATION', [$body, ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => str_replace('www.whatsapp.com', 'www.whatsapp.com.example.invalid', $url)]]]], [$dynamic, $button]],
			'extra URL variable' => ['APPROVED', 'AUTHENTICATION', [$body, ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => $url . '&other={{2}}']]]], [$dynamic, $button]],
			'footer variable' => ['APPROVED', 'AUTHENTICATION', [$body, $copyButtons, ['type' => 'FOOTER', 'text' => '{{1}}']], [$component]],
			'OTP on utility' => ['APPROVED', 'UTILITY', [$body, $copyButtons], [$category]],
			'invalid component' => ['APPROVED', 'UTILITY', [$body, null], [$category, $component]],
			'unknown component' => ['APPROVED', 'UTILITY', [$body, ['type' => 'CAROUSEL']], [$category, $component]],
			'duplicate body' => ['APPROVED', 'UTILITY', [$body, $body], [$category, $component]],
			'invalid buttons' => ['APPROVED', 'UTILITY', [$body, ['type' => 'BUTTONS', 'buttons' => 'invalid']], [$category, $component]],
			'missing components' => ['APPROVED', 'UTILITY', null, [$category, $component]],
			'duplicate buttons' => ['APPROVED', 'AUTHENTICATION', [$body, $copyButtons, $copyButtons], [$component]],
			'missing body' => ['APPROVED', 'UTILITY', [$staticUrl], [$category, $component, $button]],
			'malformed button' => ['APPROVED', 'UTILITY', [$body, ['type' => 'BUTTONS', 'buttons' => [null]]], [$category, $component]],
			'all independent reasons' => ['REJECTED', 'UTILITY', [$bodyWithoutVariable, $dynamicUrl], [$approval, $category, $parameter, $dynamic, $button]],
		];
	}

	public function testRejectsUtilityTemplateEvenWithOneParameter(): void {
		$catalog = (new TemplateCatalogNormalizer())->normalize([[
			'name' => 'utility', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'UTILITY',
			'components' => [['type' => 'BODY', 'text' => 'Your order: {{1}}']],
		]]);
		$this->assertFalse($catalog[0]['is_selectable']);
	}

	public function testNormalizerPreservesPreviewAndRejectsMalformedCatalogEntries(): void {
		$input = [
			null,
			['name' => '', 'language' => 'pt_BR'],
			['name' => ['malformed'], 'language' => 'pt_BR'],
			['name' => 'z_compatible', 'language' => 'pt_BR', 'status' => 'approved',
				'category' => 'authentication', 'components' => [
					['type' => 'HEADER', 'text' => 'Static header'],
					['type' => 'BODY', 'text' => 'Use {{ 1 }} to login'],
					['type' => 'FOOTER', 'text' => 'Static footer'],
					['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]],
				]],
			['name' => 'second', 'language' => 'en_US', 'status' => 'REJECTED',
				'category' => 'UTILITY', 'components' => [
					['type' => 'BODY', 'text' => 'Use {{1}}'],
				]],
		];

		$actual = (new TemplateCatalogNormalizer())->normalize($input);

		$this->assertCount(2, $actual);
		$this->assertSame([
			'name' => 'z_compatible',
			'language' => 'pt_BR',
			'status' => 'APPROVED',
			'category' => 'AUTHENTICATION',
			'body' => 'Use {{ 1 }} to login',
			'header' => 'Static header',
			'footer' => 'Static footer',
			'is_selectable' => true,
			'unselectable_reason' => '',
			'rejection_codes' => [],
		], $actual[0]);
		$this->assertSame(['not_approved', 'not_authentication', 'unsupported_otp_button'], $actual[1]['rejection_codes']);
		$this->assertSame($actual, (new TemplateCatalogNormalizer())->normalize(array_reverse($input)));
	}
}
