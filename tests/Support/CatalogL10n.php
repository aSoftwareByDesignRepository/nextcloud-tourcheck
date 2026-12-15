<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Support;

use OCP\IL10N;

final class CatalogL10n implements IL10N
{
	/** @var array<string, mixed> */
	private array $translations;

	private function __construct(
		private readonly string $language,
		array $translations,
	) {
		$this->translations = $translations;
	}

	public static function forApp(string $language): self
	{
		$file = dirname(__DIR__, 2) . '/l10n/' . $language . '.json';
		$decoded = json_decode((string)file_get_contents($file), true);
		if (!is_array($decoded) || !is_array($decoded['translations'] ?? null)) {
			throw new \RuntimeException('Invalid l10n catalog: ' . $file);
		}
		return new self($language, $decoded['translations']);
	}

	public function t(string $text, $parameters = []): string
	{
		$translated = $this->translations[$text] ?? $text;
		if (is_array($translated)) {
			$translated = implode('|', $translated);
		}
		if (!is_array($parameters)) {
			$parameters = [$parameters];
		}
		return $parameters === [] ? (string)$translated : vsprintf((string)$translated, $parameters);
	}

	public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string
	{
		return $this->t($count === 1 ? $text_singular : $text_plural, $parameters);
	}

	public function l(string $type, $data, array $options = [])
	{
		return false;
	}

	public function getLanguageCode(): string
	{
		return $this->language;
	}

	public function getLocaleCode(): string
	{
		return $this->language;
	}
}
