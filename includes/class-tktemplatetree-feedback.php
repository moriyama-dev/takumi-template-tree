<?php
/**
 * Links for reporting a problem and sending a request.
 *
 * @package TakumiTemplateTree
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the GitHub links shown in the panel and on the Plugins screen.
 */
final class TKTemplateTree_Feedback {

	const REPO = 'https://github.com/moriyama-dev/takumi-template-tree';

	/**
	 * Report a problem / Send a request / GitHub.
	 *
	 * The issue is pre-filled with what is needed to reproduce a problem:
	 * versions, the kind of theme, language and time. Nothing that
	 * identifies the site - no address, no theme name, no file names - is
	 * included.
	 *
	 * @return array{report:string,request:string,repo:string}
	 */
	public static function urls() {
		$env = self::environment_lines();

		$bug = implode(
			"\n",
			array_merge(
				array(
					'## ' . __( 'What happened?', 'takumi-template-tree' ),
					'',
					'',
					'## ' . __( 'What did you expect?', 'takumi-template-tree' ),
					'',
					'',
					'## ' . __( 'Environment', 'takumi-template-tree' ),
				),
				$env
			)
		);

		$request = implode(
			"\n",
			array_merge(
				array(
					'## ' . __( 'What would you like Takumi Template Tree to do?', 'takumi-template-tree' ),
					'',
					'',
					'## ' . __( 'Why would it help?', 'takumi-template-tree' ),
					'',
					'',
					'## ' . __( 'Environment', 'takumi-template-tree' ),
				),
				$env
			)
		);

		return array(
			'report'  => self::REPO . '/issues/new?labels=bug&body=' . rawurlencode( $bug ),
			'request' => self::REPO . '/issues/new?labels=enhancement&body=' . rawurlencode( $request ),
			'repo'    => self::REPO,
		);
	}

	/**
	 * The environment block of an issue.
	 *
	 * @return string[]
	 */
	private static function environment_lines() {
		$toronto = new DateTimeImmutable( 'now', new DateTimeZone( 'America/Toronto' ) );

		return array(
			'- Takumi Template Tree: ' . TKTEMPLATETREE_VERSION,
			'- WordPress: ' . get_bloginfo( 'version' ),
			'- PHP: ' . PHP_VERSION,
			'- ' . __( 'Theme type', 'takumi-template-tree' ) . ': ' . ( wp_is_block_theme() ? 'block' : 'classic' ) . ( is_child_theme() ? ', child theme' : '' ),
			'- ' . __( 'Language', 'takumi-template-tree' ) . ': ' . get_user_locale(),
			'- ' . __( 'Time', 'takumi-template-tree' ) . ': ' . $toronto->format( 'Y-m-d H:i T' ) . ' (America/Toronto)',
		);
	}
}
