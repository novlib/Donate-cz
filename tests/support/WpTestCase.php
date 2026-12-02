<?php
/**
 * Base test case that resets the WordPress shims.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Resets shared shim state before every test.
 */
abstract class WpTestCase extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\DczWpState::reset();
		$_REQUEST = array();
		$_GET     = array();
		$_POST    = array();
	}
}
