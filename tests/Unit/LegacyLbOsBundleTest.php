<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\Commands\LbInstallFlow;

/**
 * XC_DM v092: a self-hosted load balancer may run Ubuntu 24.04 or 26.04, each
 * with its own bundled PHP/nginx archive and apt runtime list; 26.04 takes the
 * 24.04 package list, whose packages it has under the same names.
 *
 * @covers \XcVm\Cli\Commands\LbInstallFlow
 */
final class LegacyLbOsBundleTest extends TestCase {
	public function testUbuntu2404KeepsItsBundle(): void {
		$this->assertSame(['binaries' => 'binaries_ubuntu_24.tar.gz', 'runtime' => 'runtime_packages.txt'], LbInstallFlow::legacyBundle('ubuntu', '24.04'));
		$this->assertSame(['binaries' => 'binaries_ubuntu_24.tar.gz', 'runtime' => 'runtime_packages.txt'], LbInstallFlow::legacyBundle('Ubuntu', ' 24.04 '));
	}

	public function testUbuntu2604HasItsOwnBundle(): void {
		$this->assertSame(['binaries' => 'binaries_ubuntu_26.tar.gz', 'runtime' => 'runtime_packages_26.txt'], LbInstallFlow::legacyBundle('ubuntu', '26.04'));
	}

	public function testOtherSystemsHaveNone(): void {
		foreach ([['ubuntu', '22.04'], ['ubuntu', '25.10'], ['debian', '13'], ['', ''], ['ubuntu', '']] as [$rDist, $rVersion]) {
			$this->assertNull(LbInstallFlow::legacyBundle($rDist, $rVersion), "$rDist $rVersion");
		}
	}

	public function testUbuntu2604TakesThe2404PackageList(): void {
		$this->assertSame(LbInstallFlow::getPackages('ubuntu', '24.04'), LbInstallFlow::getPackages('ubuntu', '26.04'));
		$this->assertContains('libssh2-1t64', LbInstallFlow::getPackages('ubuntu', '26.04'));
	}
}
