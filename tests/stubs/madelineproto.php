<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * MadelineProto is installed in vendor-bin/telegram-client, outside the
 * autoloader that Psalm uses. Declare only what lib/ consumes from it.
 */

namespace danog\MadelineProto {
	use danog\MadelineProto\Namespace\AbstractAPI;
	use danog\MadelineProto\Settings\AppInfo;
	use danog\MadelineProto\Settings\Logger as LoggerSettings;
	use danog\MadelineProto\TL\Types\LoginQrCode;

	final class API {
		public const WAITING_PASSWORD = 2;
		public const LOGGED_IN = 3;

		public AbstractAPI $contacts;
		public AbstractAPI $messages;

		public function __construct(string $session, ?SettingsAbstract $settings = null) {
		}

		public function getAuthorization(): int {
		}

		public function start(): array {
		}

		public function logout(): void {
		}

		public function getHint(): string {
		}

		public function complete2faLogin(string $password): array {
		}

		public function qrLogin(): ?LoginQrCode {
		}

		public function fullGetSelf(): array|false {
		}
	}

	final class Logger {
		public const LEVEL_NOTICE = 3;
		public const LOGGER_FILE = 2;
		public const LOGGER_CALLABLE = 4;
	}

	class RPCErrorException extends \Exception {
	}

	abstract class SettingsAbstract {
	}

	final class Settings extends SettingsAbstract {
		public function setAppInfo(AppInfo $appInfo): self {
		}

		public function setLogger(LoggerSettings $logger): self {
		}
	}
}

namespace danog\MadelineProto\Namespace {
	final class AbstractAPI {
		public function __call(string $name, array $arguments): mixed {
		}
	}
}

namespace danog\MadelineProto\Settings {
	use danog\MadelineProto\SettingsAbstract;

	final class AppInfo extends SettingsAbstract {
		public function setApiId(int $apiId): self {
		}

		public function setApiHash(string $apiHash): self {
		}

		public function setDeviceModel(string $deviceModel): self {
		}
	}

	final class Logger extends SettingsAbstract {
		public function setType(int $type): self {
		}

		public function setExtra(callable|string|null $extra): self {
		}

		public function setLevel(int $level): self {
		}
	}
}

namespace danog\MadelineProto\TL\Types {
	final class LoginQrCode {
		public readonly string $link;

		public function expiresIn(): int {
		}

		public function getQRSvg(int $size = 400, int $margin = 4): string {
		}
	}
}
