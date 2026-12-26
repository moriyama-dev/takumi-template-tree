<?php
/**
 * A class the test helper loads while a page is rendered.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'TTT_Fixture_Thing' ) ) {
	/**
	 * Does nothing.
	 */
	class TTT_Fixture_Thing {
	}
}
