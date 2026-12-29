<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use Behat\Gherkin\Node\TableNode;
use Behat\Hook\AfterScenario;
use Behat\Hook\BeforeScenario;
use Behat\Hook\BeforeSuite;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Behat\Testwork\Hook\Scope\BeforeSuiteScope;
use donatj\MockWebServer\MockWebServer;
use donatj\MockWebServer\RequestInfo;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Libresign\NextcloudBehat\NextcloudApiContext;
use PhpBuiltin\RunServerListener;
use PHPUnit\Framework\Assert;
use PHPUnit\TextUI\Configuration\Builder;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/FakeServices.php';

class FeatureContext extends NextcloudApiContext {
	private const API = '/apps/twofactor_gateway';

	private ?MockWebServer $fakeServer = null;
	private string $code = '';
	private ?Client $browser = null;
	private ?ResponseInterface $page = null;

	#[BeforeSuite()]
	public static function beforeSuite(BeforeSuiteScope $scope): void {
		parent::beforeSuite($scope);
		// Without a configuration, PHPUnit fails to describe a failed comparison and hides the real error.
		(new Builder())->build(['behat']);
		self::runCommandWithResultCode('config:system:set debug --value true --type boolean');
		// The fake services run on localhost.
		self::runCommandWithResultCode('config:system:set allow_local_remote_servers --value true --type boolean');
	}

	#[BeforeScenario()]
	public function removeAllGateways(): void {
		$this->setCurrentUser('admin');
		$this->sendOCSRequest('GET', self::API . '/admin/gateways');
		$this->theResponseShouldHaveStatusCode('200');
		foreach ($this->responseData() as $gateway) {
			foreach ($gateway['instances'] as $instance) {
				$this->sendOCSRequest('DELETE', self::API . '/admin/gateways/' . $gateway['id'] . '/instances/' . $instance['id'], ['purge' => 'true']);
				$this->theResponseShouldHaveStatusCode('200');
			}
		}
		$this->setCurrentUser('');
	}

	/** Without a provider, the list of gateways names the SMS gateway "sms", so that removeAllGateways() can delete it. */
	#[AfterScenario('@sms')]
	public static function forgetSmsProvider(): void {
		self::runCommandWithResultCode('config:app:delete twofactor_gateway sms_provider_name');
	}

	#[AfterScenario()]
	public function stopFakeServer(): void {
		$this->fakeServer?->stop();
		$this->fakeServer = null;
	}

	#[Given('a fake :service service is running')]
	public function aFakeServiceIsRunning(string $service): void {
		$this->fakeServer = new MockWebServer();
		$this->fakeServer->start();
		$this->fields['FAKE_SERVICE'] = $this->fakeServer->getServerRoot();
		$this->theFakeServiceIs($service);
	}

	#[Given('the fake service starts to behave as :service')]
	public function theFakeServiceIs(string $service): void {
		foreach (FakeServices::responses($service) as $path => $response) {
			$this->fakeServer->setResponseOfPath($path, $response);
		}
	}

	/** @param string $config Query string with the fields of the instance */
	#[Given('the gateway :gateway is configured with :config')]
	public function theGatewayIsConfiguredWith(string $gateway, string $config): void {
		parse_str($this->parseText($config), $fields);
		if ($gateway === 'sms') {
			// The provider of the SMS gateway is not a field of the instance: occ chooses it for all of them.
			self::runCommandWithResultCode('config:app:set twofactor_gateway sms_provider_name --value ' . escapeshellarg($fields['provider']));
			unset($fields['provider']);
		}
		$this->setCurrentUser('admin');
		$this->sendOCSRequest('POST', self::API . '/admin/gateways/' . $gateway . '/instances', [
			'label' => 'Fake service',
			'config' => $fields,
		]);
		$this->theResponseShouldHaveStatusCode('201');
		Assert::assertTrue($this->responseData()['isComplete'], 'The gateway configuration is not complete');
	}

	#[When('user :user asks for a code of :gateway to :identifier')]
	public function userAsksForACode(string $user, string $gateway, string $identifier): void {
		$this->setCurrentUser($user);
		$this->sendOCSRequest('POST', self::API . '/settings/' . $gateway . '/verification/start', ['identifier' => $identifier]);
	}

	#[When('user :user confirms :gateway with the received code')]
	public function userConfirmsWithTheReceivedCode(string $user, string $gateway): void {
		$this->userConfirmsWithTheCode($user, $gateway, $this->code);
	}

	#[When('user :user confirms :gateway with a wrong code')]
	public function userConfirmsWithAWrongCode(string $user, string $gateway): void {
		$this->userConfirmsWithTheCode($user, $gateway, $this->wrongCode());
	}

	private function userConfirmsWithTheCode(string $user, string $gateway, string $code): void {
		$this->setCurrentUser($user);
		$this->sendOCSRequest('POST', self::API . '/settings/' . $gateway . '/verification/finish', ['verificationCode' => $code]);
	}

	/** Checks the last request that the service received and keeps the code that it carries. */
	#[Then('the service receives a code by :method on :path')]
	#[Then('the service receives a code by :method on :path with:')]
	public function theServiceReceivesACode(string $method, string $path, ?TableNode $expected = null): void {
		$request = $this->fakeServer->getLastRequest();
		Assert::assertNotNull($request, 'The service received no request');
		Assert::assertSame($method . ' ' . $path, $request->getRequestMethod() . ' ' . $request->getParsedUri()['path']);

		$content = $this->requestContent($request);
		foreach ($expected?->getRowsHash() ?? [] as $field => $value) {
			Assert::assertSame($value, $content[$field] ?? null, 'Field ' . $field . ' in ' . json_encode($content));
		}

		// The phone numbers have more digits, so only the code matches.
		preg_match_all('/(?<!\d)\d{6}(?!\d)/', implode("\n", $content), $matches);
		// SMS repeats the code in the line that the browsers read.
		$codes = array_values(array_unique($matches[0]));
		Assert::assertCount(1, $codes, 'Expected one code in ' . json_encode($content));
		Assert::assertNotSame($this->code, $codes[0], 'The service received the previous code again');
		$this->code = $codes[0];
	}

	/** @return array<string, string> Nested fields use a dot, such as params.message */
	private function requestContent(RequestInfo $request): array {
		$json = json_decode($request->getInput(), true);
		$content = is_array($json) ? $json : [...$request->getGet(), ...$request->getPost()];
		if ($content === []) {
			return ['body' => $request->getInput()];
		}
		$flat = [];
		$iterator = new RecursiveIteratorIterator(new RecursiveArrayIterator($content));
		foreach ($iterator as $value) {
			$keys = array_map(fn (int $depth): string => (string)$iterator->getSubIterator($depth)->key(), range(0, $iterator->getDepth()));
			$flat[implode('.', $keys)] = (string)$value;
		}
		return $flat;
	}

	#[When('user :user logs in with the password')]
	public function userLogsInWithThePassword(string $user): void {
		$this->browser = new Client([
			'base_uri' => rtrim(RunServerListener::getServerRoot(), '/'),
			'cookies' => new CookieJar(),
			'http_errors' => false,
		]);
		$this->page = $this->browser->get('/index.php/login');
		$this->submit('/index.php/login', ['user' => $user, 'password' => $this->testPassword]);
	}

	#[When('the user opens the :gateway challenge')]
	public function theUserOpensTheChallenge(string $gateway): void {
		$this->page = $this->browser->get('/index.php/login/challenge/gateway_' . $gateway);
	}

	#[When('the user answers the :gateway challenge with the received code')]
	public function theUserAnswersWithTheReceivedCode(string $gateway): void {
		$this->submit('/index.php/login/challenge/gateway_' . $gateway, ['challenge' => $this->code]);
	}

	#[When('the user answers the :gateway challenge with a wrong code')]
	public function theUserAnswersWithAWrongCode(string $gateway): void {
		$this->submit('/index.php/login/challenge/gateway_' . $gateway, ['challenge' => $this->wrongCode()]);
	}

	#[Then('the page contains :text')]
	public function thePageContains(string $text): void {
		Assert::assertStringContainsString($text, (string)$this->page->getBody());
	}

	#[Then('the user is logged in as :user')]
	public function theUserIsLoggedInAs(string $user): void {
		$response = $this->requestCurrentUser();
		Assert::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
		Assert::assertSame($user, json_decode((string)$response->getBody(), true)['ocs']['data']['id']);
	}

	#[Then('the user is not logged in')]
	public function theUserIsNotLoggedIn(): void {
		// A session that still needs the second factor is redirected to the challenge.
		Assert::assertContains($this->requestCurrentUser()->getStatusCode(), [303, 401, 403]);
	}

	private function requestCurrentUser(): ResponseInterface {
		return $this->browser->get('/ocs/v2.php/cloud/user', [
			'headers' => ['OCS-APIRequest' => 'true', 'Accept' => 'application/json'],
			'allow_redirects' => false,
		]);
	}

	/** Submits a form of the current page, as the browser does. */
	private function submit(string $url, array $fields): void {
		Assert::assertSame(1, preg_match('/data-requesttoken="([^"]+)"/', (string)$this->page->getBody(), $matches), 'The page has no request token');
		$this->page = $this->browser->post($url, [
			'form_params' => [...$fields, 'requesttoken' => html_entity_decode($matches[1])],
			'headers' => ['Origin' => rtrim(RunServerListener::getServerRoot(), '/')],
		]);
	}

	private function wrongCode(): string {
		return $this->code === '000000' ? '111111' : '000000';
	}

	private function responseData(): array {
		$this->response->getBody()->rewind();
		return json_decode($this->response->getBody()->getContents(), true)['ocs']['data'];
	}
}
