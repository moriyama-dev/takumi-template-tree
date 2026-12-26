<?php
/**
 * The settings screen: who may see the tree.
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings > Takumi Template Tree. One question, answered with a list of roles.
 *
 * Whether somebody may see the tree is decided by tktemplatetree_allowed() in
 * the plugin's main file, so that this class is never needed on the front end.
 */
final class TKTemplateTree_Settings {

	const PAGE  = 'takumi-template-tree';
	const GROUP = 'tktemplatetree';

	/**
	 * Add the screen and register its one setting.
	 */
	public static function init() {
		add_options_page(
			__( 'Takumi Template Tree', 'takumi-template-tree' ),
			__( 'Takumi Template Tree', 'takumi-template-tree' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);

		register_setting(
			self::GROUP,
			TKTEMPLATETREE_ROLES_OPTION,
			array(
				'type'              => 'array',
				'description'       => __( 'Roles that can see the template tree.', 'takumi-template-tree' ),
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Keep the names of roles that exist, and nothing else.
	 *
	 * A form with no box ticked sends no value at all, which arrives here as
	 * null and means "nobody".
	 *
	 * @param mixed $value What the form sent.
	 * @return string[]
	 */
	public static function sanitize( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$value = array_map( 'strval', array_filter( $value, 'is_scalar' ) );

		return array_values( array_intersect( array_keys( wp_roles()->roles ), $value ) );
	}

	/**
	 * The roles that see the tree as things are now.
	 *
	 * @return string[]
	 */
	private static function current() {
		$roles = get_option( TKTEMPLATETREE_ROLES_OPTION );
		if ( is_array( $roles ) && ! has_filter( 'tktemplatetree_capability' ) ) {
			return $roles;
		}

		// Nothing was chosen yet, or code decides: the roles that have the capability.
		$capability = tktemplatetree_capability();
		$roles      = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			if ( '' !== $capability && ! empty( $role['capabilities'][ $capability ] ) ) {
				$roles[] = (string) $slug;
			}
		}
		return $roles;
	}

	/**
	 * Print the screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		require_once TKTEMPLATETREE_PLUGIN_DIR . 'includes/class-tktemplatetree-feedback.php';

		$urls    = TKTemplateTree_Feedback::urls();
		$current = self::current();
		$by_code = (bool) has_filter( 'tktemplatetree_capability' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Takumi Template Tree', 'takumi-template-tree' ); ?></h1>
			<?php if ( $by_code ) : ?>
				<div class="notice notice-info inline"><p>
					<?php
					printf(
						/* translators: %s: name of a filter, tktemplatetree_capability */
						esc_html__( 'Code on this site decides who can see the tree, with the filter %s. The choice below is not used while it does.', 'takumi-template-tree' ),
						'<code>tktemplatetree_capability</code>'
					);
					?>
				</p></div>
			<?php endif; ?>
			<form action="options.php" method="post">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Who can see the template tree', 'takumi-template-tree' ); ?></th>
						<td>
							<fieldset <?php disabled( $by_code ); ?>>
								<legend class="screen-reader-text"><span><?php esc_html_e( 'Who can see the template tree', 'takumi-template-tree' ); ?></span></legend>
								<?php foreach ( wp_roles()->get_names() as $slug => $name ) : ?>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( TKTEMPLATETREE_ROLES_OPTION ); ?>[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( (string) $slug, $current, true ) ); ?>>
										<?php echo esc_html( translate_user_role( $name ) ); ?>
									</label><br>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'The tree shows file names and lines from the source of the theme. Choose only roles you trust with that. Visitors who are not logged in never see it.', 'takumi-template-tree' ); ?></p>
								<p class="description"><?php esc_html_e( 'Administrators can always come back to this screen, even when their own role is not ticked.', 'takumi-template-tree' ); ?></p>
								<?php if ( is_multisite() ) : ?>
									<p class="description"><?php esc_html_e( 'Super admins of the network always see the tree.', 'takumi-template-tree' ); ?></p>
								<?php endif; ?>
							</fieldset>
						</td>
					</tr>
				</table>
				<?php
				if ( ! $by_code ) {
					submit_button();
				}
				?>
			</form>
			<p>
				<a href="<?php echo esc_url( $urls['report'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Report a problem', 'takumi-template-tree' ); ?></a> |
				<a href="<?php echo esc_url( $urls['request'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Send a request', 'takumi-template-tree' ); ?></a> |
				<a href="<?php echo esc_url( $urls['repo'] ); ?>" target="_blank" rel="noopener noreferrer">GitHub</a>
			</p>
		</div>
		<?php
	}
}
