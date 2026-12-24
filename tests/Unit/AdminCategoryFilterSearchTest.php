<?php

use PHPUnit\Framework\TestCase;

/**
 * XC_DM v072: the category filter of the admin list pages is searchable
 * (Select2), and the list reloads on its jQuery change event. A native
 * addEventListener('change') would miss the change Select2 triggers.
 */
class AdminCategoryFilterSearchTest extends TestCase {
	public static function pages(): array {
		return [['streams'], ['movies'], ['series'], ['radios'], ['created_channels'], ['ondemand']];
	}

	/** @dataProvider pages */
	public function testCategoryFilterIsSearchable(string $rPage): void {
		$rSrc = (string) file_get_contents(__DIR__ . '/../../src/Public/Views/admin/' . $rPage . '.php');
		$this->assertStringContainsString('id="filter-category"', $rSrc);
		$this->assertMatchesRegularExpression("/jQuery\\('#filter-category'\\)[\\s\\S]{0,120}\\.select2\\(\\{ width: '100%' \\}\\)/", $rSrc);
		$this->assertMatchesRegularExpression("/cat\\.on\\('change', function\\(\\) \\{\\s*table\\.ajax\\.reload\\(\\);/", $rSrc);
		$this->assertDoesNotMatchRegularExpression("/getElementById\\('filter-category'\\)\\.addEventListener/", $rSrc);
		$this->assertDoesNotMatchRegularExpression("/\\['filter-category'/", $rSrc);
	}

	public function testSelect2LoadsOnEveryAdminPage(): void {
		$rSrc = (string) file_get_contents(__DIR__ . '/../../src/Public/Views/admin/vendors.php');
		$this->assertMatchesRegularExpression("/\\\$default\\s*=\\s*\\[[^\\]]*'select2'/", $rSrc);
	}
}
