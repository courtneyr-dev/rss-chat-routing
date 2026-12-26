<?php
/**
 * Settings screen.
 *
 * @package RSS_Chat_Routing
 */

namespace RSS_Chat_Routing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings > RSS Chat Routing.
 */
class Settings {

	const SLUG = 'rss-chat-routing';

	/**
	 * Hook the admin screen.
	 *
	 * @return void
	 */
	public static function init() {
		\add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
	}

	/**
	 * Add the options page.
	 *
	 * @return void
	 */
	public static function add_page() {
		\add_options_page(
			\__( 'RSS Chat Routing', 'rss-chat-routing' ),
			\__( 'RSS Chat Routing', 'rss-chat-routing' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! \current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = Rules::settings();
		$kinds    = self::kind_terms();
		$status   = Reply_Import::status();
		?>
		<div class="wrap">
			<h1><?php echo \esc_html__( 'RSS Chat Routing', 'rss-chat-routing' ); ?></h1>

			<p>
				<?php echo \esc_html__( 'Choose what happens to a post you haven’t marked. Any post can be included or excluded from the rss.chat panel in the editor sidebar, and that choice always wins.', 'rss-chat-routing' ); ?>
			</p>

			<?php if ( ! is_parent_active() ) : ?>
				<div class="notice notice-warning inline">
					<p><?php echo \esc_html__( 'The RSS Chat plugin is not active, so nothing is being sent.', 'rss-chat-routing' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $settings['legacy_all'] ) : ?>
				<div class="notice notice-info inline">
					<p><?php echo \esc_html__( 'This site still uses the original "send every post" setting. It appears below as "Every post unless I opt it out"; saving keeps whichever choice you leave selected.', 'rss-chat-routing' ); ?></p>
				</div>
			<?php endif; ?>

			<form action="options.php" method="post">
				<?php \settings_fields( 'rss_chat_routing' ); ?>

				<h2><?php echo \esc_html__( 'When to send posts', 'rss-chat-routing' ); ?></h2>
				<fieldset>
					<legend class="screen-reader-text"><?php echo \esc_html__( 'When to send posts to rss.chat', 'rss-chat-routing' ); ?></legend>
					<?php foreach ( self::send_mode_choices() as $mode => $choice ) : ?>
						<p>
							<label>
								<input
									type="radio"
									name="<?php echo \esc_attr( Rules::OPTION ); ?>[send_mode]"
									value="<?php echo \esc_attr( $mode ); ?>"
									<?php \checked( $settings['send_mode'], $mode ); ?>
								/>
								<?php echo \esc_html( $choice['title'] ); ?>
								<span class="description"><br /><?php echo \esc_html( $choice['help'] ); ?></span>
							</label>
						</p>
					<?php endforeach; ?>
				</fieldset>

				<h2><?php echo \esc_html__( 'Default post format', 'rss-chat-routing' ); ?></h2>
				<p class="description">
					<?php echo \esc_html__( 'Used only with "Decide by post format and kind." Posts with this format are sent by default. With a default other than Chat, the chat post format no longer sends posts on its own.', 'rss-chat-routing' ); ?>
				</p>
				<fieldset>
					<legend class="screen-reader-text"><?php echo \esc_html__( 'Default post format', 'rss-chat-routing' ); ?></legend>
					<p>
						<label>
							<input
								type="radio"
								name="<?php echo \esc_attr( Rules::OPTION ); ?>[default_format]"
								value=""
								<?php \checked( $settings['default_format'], '' ); ?>
							/>
							<?php echo \esc_html__( 'No format default', 'rss-chat-routing' ); ?>
						</label>
					</p>
					<?php foreach ( self::format_choices() as $slug => $label ) : ?>
						<p>
							<label>
								<input
									type="radio"
									name="<?php echo \esc_attr( Rules::OPTION ); ?>[default_format]"
									value="<?php echo \esc_attr( $slug ); ?>"
									<?php \checked( $settings['default_format'], $slug ); ?>
								/>
								<?php echo \esc_html( $label ); ?>
							</label>
						</p>
					<?php endforeach; ?>
				</fieldset>

				<h2><?php echo \esc_html__( 'Default post kind', 'rss-chat-routing' ); ?></h2>
				<?php if ( empty( $kinds ) ) : ?>
					<p class="description">
						<?php echo \esc_html__( 'No Post Kinds found. Activate Post Kinds for IndieWeb to add a kind default; the format default above works without it.', 'rss-chat-routing' ); ?>
					</p>
				<?php else : ?>
					<p class="description">
						<?php echo \esc_html__( 'Used only with "Decide by post format and kind." Posts with this kind are sent by default, whatever their post format.', 'rss-chat-routing' ); ?>
					</p>
					<p>
						<label for="rss-chat-routing-default-kind">
							<?php echo \esc_html__( 'Default kind', 'rss-chat-routing' ); ?>
						</label>
						<select
							id="rss-chat-routing-default-kind"
							name="<?php echo \esc_attr( Rules::OPTION ); ?>[default_kind]"
						>
							<option value=""><?php echo \esc_html__( 'No kind default', 'rss-chat-routing' ); ?></option>
							<?php foreach ( $kinds as $kind ) : ?>
								<option
									value="<?php echo \esc_attr( $kind->slug ); ?>"
									<?php \selected( $settings['default_kind'], $kind->slug ); ?>
								>
									<?php echo \esc_html( $kind->name ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</p>
				<?php endif; ?>

				<h2><?php echo \esc_html__( 'Replies from rss.chat', 'rss-chat-routing' ); ?></h2>
				<fieldset>
					<legend class="screen-reader-text"><?php echo \esc_html__( 'How replies come back from rss.chat', 'rss-chat-routing' ); ?></legend>
					<?php foreach ( self::reply_import_choices() as $mode => $choice ) : ?>
						<p>
							<label>
								<input
									type="radio"
									name="<?php echo \esc_attr( Rules::OPTION ); ?>[reply_import]"
									value="<?php echo \esc_attr( $mode ); ?>"
									<?php \checked( $settings['reply_import'], $mode ); ?>
								/>
								<?php echo \esc_html( $choice['title'] ); ?>
								<span class="description"><br /><?php echo \esc_html( $choice['help'] ); ?></span>
							</label>
						</p>
					<?php endforeach; ?>
				</fieldset>

				<h3><?php \esc_html_e( 'Webmention switch preview', 'rss-chat-routing' ); ?></h3>
				<ul class="ul-disc">
					<li><?php echo $status['webmention_plugin_active'] ? \esc_html__( 'The Webmention plugin is active.', 'rss-chat-routing' ) : \esc_html__( 'The Webmention plugin is inactive.', 'rss-chat-routing' ); ?></li>
					<li><?php echo $status['server_support_confirmed'] ? \esc_html__( 'The configured rss.chat server supports Webmentions.', 'rss-chat-routing' ) : \esc_html__( 'Webmention support on the configured rss.chat server is unconfirmed.', 'rss-chat-routing' ); ?></li>
					<?php if ( is_parent_active() ) : ?>
						<li>
							<?php
							printf(
								/* translators: 1: local reply records checked, 2: groups sharing a source. */
								\esc_html__( 'Local reply records checked: %1$s. Same-post source groups with multiple records, including a legacy reply: %2$s.', 'rss-chat-routing' ),
								\esc_html( \number_format_i18n( $status['local_duplicates']['checked'] ) ),
								\esc_html( \number_format_i18n( $status['local_duplicates']['duplicate_groups'] ) )
							);
							?>
							<?php if ( $status['local_duplicates']['limited'] ) : ?>
								<?php \esc_html_e( 'The preview checks the newest 250 records with source metadata.', 'rss-chat-routing' ); ?>
							<?php endif; ?>
						</li>
					<?php endif; ?>
				</ul>
				<?php if ( 'webmention' === $status['mode'] && ( ! $status['webmention_plugin_active'] || ! $status['server_support_confirmed'] ) ) : ?>
					<div class="notice notice-warning inline">
						<p><?php \esc_html_e( 'Webmention mode is selected. Reply delivery requires the Webmention plugin and support from the configured rss.chat server.', 'rss-chat-routing' ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( Abilities::is_available() ) : ?>
					<h2><?php echo \esc_html__( 'Agent abilities', 'rss-chat-routing' ); ?></h2>
					<p>
						<input
							type="hidden"
							name="<?php echo \esc_attr( Abilities::OPTION_SET_ROUTE ); ?>"
							value="0"
						/>
						<label>
							<input
								type="checkbox"
								name="<?php echo \esc_attr( Abilities::OPTION_SET_ROUTE ); ?>"
								value="1"
								<?php \checked( Abilities::set_route_enabled() ); ?>
							/>
							<?php echo \esc_html__( "Let agents change a post's rss.chat route (include, exclude or follow the site rules).", 'rss-chat-routing' ); ?>
						</label>
					</p>
				<?php endif; ?>

				<?php \submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Format slugs and labels, standard first as "no format".
	 *
	 * @return array<string, string>
	 */
	public static function format_choices() {
		$choices = array(
			'standard' => \__( 'Standard (posts with no format)', 'rss-chat-routing' ),
		);

		foreach ( \get_post_format_slugs() as $slug ) {
			if ( 'standard' === $slug ) {
				continue;
			}
			$choices[ $slug ] = \get_post_format_string( $slug );
		}

		return $choices;
	}

	/**
	 * The four send modes, with plain descriptions.
	 *
	 * @return array<string, array{title: string, help: string}>
	 */
	public static function send_mode_choices() {
		return array(
			'opt_in'   => array(
				'title' => \__( 'Only posts I opt in', 'rss-chat-routing' ),
				'help'  => \__( 'Nothing goes to rss.chat until you choose Include on a post.', 'rss-chat-routing' ),
			),
			'opt_out'  => array(
				'title' => \__( 'Every post unless I opt it out', 'rss-chat-routing' ),
				'help'  => \__( 'Every published post goes to rss.chat unless you choose Exclude on it.', 'rss-chat-routing' ),
			),
			'rules'    => array(
				'title' => \__( 'Decide by post format and kind', 'rss-chat-routing' ),
				'help'  => \__( 'Posts matching the default format or kind below go to rss.chat. With the Chat format default, this is what RSS Chat does on its own.', 'rss-chat-routing' ),
			),
			'per_post' => array(
				'title' => \__( 'Ask me on every post', 'rss-chat-routing' ),
				'help'  => \__( 'No default. The editor asks you to choose Include or Exclude before publishing, and a post left unchosen isn’t sent.', 'rss-chat-routing' ),
			),
		);
	}

	/**
	 * The three reply-import modes, with plain descriptions.
	 *
	 * @return array<string, array{title: string, help: string}>
	 */
	public static function reply_import_choices() {
		return array(
			'legacy'     => array(
				'title' => \__( 'Imported comments (legacy)', 'rss-chat-routing' ),
				'help'  => \__( 'RSS Chat polls the server and stores replies as ordinary comments. What existing installs already do.', 'rss-chat-routing' ),
			),
			'webmention' => array(
				'title' => \__( 'Verified Webmentions', 'rss-chat-routing' ),
				'help'  => \__( 'Replies arrive as real Webmentions, verified and moderated by the Webmention plugin. Turns the legacy importer off. Needs the Webmention plugin and an rss.chat server that sends Webmentions.', 'rss-chat-routing' ),
			),
			'disabled'   => array(
				'title' => \__( 'No reply import', 'rss-chat-routing' ),
				'help'  => \__( 'Replies stay on rss.chat. Nothing is imported.', 'rss-chat-routing' ),
			),
		);
	}

	/**
	 * Registered kinds, if Post Kinds is around.
	 *
	 * @return \WP_Term[]
	 */
	public static function kind_terms() {
		if ( ! \taxonomy_exists( 'kind' ) ) {
			return array();
		}

		$terms = \get_terms(
			array(
				'taxonomy'   => 'kind',
				'hide_empty' => false,
			)
		);

		return \is_wp_error( $terms ) ? array() : $terms;
	}
}
