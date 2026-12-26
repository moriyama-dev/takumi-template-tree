<?php
/**
 * Remembers what was found in each source file, so that a file is read
 * once and not on every page view.
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

/**
 * What the scanner found, kept between page views.
 *
 * One transient holds everything: with a persistent object cache it lives
 * there, without one it is a single row in the options table. An entry is
 * used only while the file's modification time and size are what they were
 * when it was read, so an edited file is read again on the next page view.
 */
final class TKTemplateTree_Cache {

	/**
	 * Name of the transient.
	 */
	const KEY = 'tktemplatetree_scans';

	/**
	 * How many files are remembered at most. The oldest go first.
	 */
	const MAX_FILES = 800;

	/**
	 * How large the stored data may get, serialized.
	 */
	const MAX_BYTES = 524288;

	/**
	 * What every entry depends on besides its file: the plugin's version and the theme's folders.
	 *
	 * @var string
	 */
	private $stamp;

	/**
	 * File => [ state of the file when it was read, what was found ]. Null until first needed.
	 *
	 * @var array<string,array>|null
	 */
	private $files = null;

	/**
	 * Whether there is something new to store.
	 *
	 * @var bool
	 */
	private $changed = false;

	/**
	 * Set what the entries depend on.
	 *
	 * @param string[] $depends_on Values that, when one changes, make every entry worthless.
	 */
	public function __construct( array $depends_on ) {
		$this->stamp = md5( implode( '|', $depends_on ) );
	}

	/**
	 * What was found in a file the last time it was read.
	 *
	 * @param string $file Path to the file.
	 * @return array[]|null Null when the file was not read before or has changed since.
	 */
	public function get( $file ) {
		if ( null === $this->files ) {
			$this->load();
		}
		if ( ! isset( $this->files[ $file ] ) ) {
			return null;
		}

		$entry = $this->files[ $file ];
		if ( ! is_array( $entry ) || 2 !== count( $entry ) || ! is_array( $entry[1] ) || self::state( $file ) !== $entry[0] ) {
			return null;
		}
		return $entry[1];
	}

	/**
	 * Remember what was found in a file.
	 *
	 * @param string  $file Path to the file.
	 * @param array[] $refs What the scanner found.
	 */
	public function set( $file, array $refs ) {
		if ( null === $this->files ) {
			$this->load();
		}

		$state = self::state( $file );
		if ( '' === $state ) {
			return;
		}

		// Taken out first, so that it goes back in as the newest.
		unset( $this->files[ $file ] );
		$this->files[ $file ] = array( $state, $refs );
		$this->changed        = true;
	}

	/**
	 * Store what is new. Does nothing when nothing was read.
	 */
	public function save() {
		if ( ! $this->changed || null === $this->files ) {
			return;
		}
		$this->changed = false;

		$files = $this->files;
		if ( count( $files ) > self::MAX_FILES ) {
			$files = array_slice( $files, -self::MAX_FILES, null, true );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only measured, never stored or read back.
		while ( count( $files ) > 1 && strlen( serialize( $files ) ) > self::MAX_BYTES ) {
			$files = array_slice( $files, (int) ceil( count( $files ) / 2 ), null, true );
		}

		set_transient(
			self::KEY,
			array(
				'stamp' => $this->stamp,
				'files' => $files,
			),
			WEEK_IN_SECONDS
		);
	}

	/**
	 * Read the stored data, and drop it when it is for another theme or version.
	 */
	private function load() {
		$this->files = array();

		$stored = get_transient( self::KEY );
		if ( is_array( $stored ) && isset( $stored['stamp'], $stored['files'] ) && $stored['stamp'] === $this->stamp && is_array( $stored['files'] ) ) {
			$this->files = $stored['files'];
		}
	}

	/**
	 * What tells one state of a file from another.
	 *
	 * @param string $file Path to the file.
	 * @return string '' when there is no such file.
	 */
	private static function state( $file ) {
		if ( ! is_file( $file ) ) {
			return '';
		}
		return filemtime( $file ) . '-' . filesize( $file );
	}
}
