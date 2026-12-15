<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\L10n;

use OCA\TourCheck\Tests\Support\CatalogL10n;
use Test\TestCase;

final class TransferDropzoneCatalogTest extends TestCase
{
	private const TITLE = 'Click to choose a transfer file';
	private const DROP_HINT = 'or drag and drop the .nctransfer file here';

	public function testEveryShippedCatalogCarriesBothDropzoneStrings(): void
	{
		$files = glob(dirname(__DIR__, 3) . '/l10n/*.json') ?: [];
		self::assertCount(16, $files);

		foreach ($files as $file) {
			$locale = basename((string)$file, '.json');
			$catalog = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
			$translations = $catalog['translations'] ?? null;
			self::assertIsArray($translations, $locale);
			self::assertArrayHasKey(self::TITLE, $translations, $locale);
			self::assertArrayHasKey(self::DROP_HINT, $translations, $locale);
			self::assertNotSame('', trim((string)$translations[self::TITLE]), $locale);
			self::assertNotSame('', trim((string)$translations[self::DROP_HINT]), $locale);
			self::assertStringContainsString('.nctransfer', (string)$translations[self::DROP_HINT], $locale);
		}
	}

	public function testRepresentativeNonEnglishLocalesDoNotFallBackToEnglish(): void
	{
		foreach (['de', 'fr', 'ru', 'zh_CN', 'zh_TW'] as $locale) {
			$l10n = CatalogL10n::forApp($locale);
			self::assertNotSame(self::TITLE, $l10n->t(self::TITLE), $locale);
			self::assertNotSame(self::DROP_HINT, $l10n->t(self::DROP_HINT), $locale);
		}
	}

	public function testEnglishCatalogKeepsCanonicalMsgids(): void
	{
		$l10n = CatalogL10n::forApp('en');
		self::assertSame(self::TITLE, $l10n->t(self::TITLE));
		self::assertSame(self::DROP_HINT, $l10n->t(self::DROP_HINT));
	}
}
