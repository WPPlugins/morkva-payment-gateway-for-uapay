<?php
/**
 * Logo and right sidebar on the gateway settings screen: review, other morkva plugins.
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Same sidebar as the other free morkva payment plugins (IBAN, LiqPay, Plata by Mono).
 */
class MRKV_UAPAY_SIDEBAR {

	const WPORG_URL = 'https://wordpress.org/plugins/morkva-payment-gateway-for-uapay/';
	const SITE_URL  = 'https://morkva.co.ua/';
	const DOCS_URL  = 'https://docs.morkva.co.ua/uk';

	/** Plugin list endpoint and the transient all morkva plugins share for it. */
	const PLUGINS_API = 'https://morkva.co.ua/wp-json/pluginManagementPro/v2';
	const PLUGINS_KEY = 'morkva_plugin_management_data';

	/**
	 * morkva logo linking to the site.
	 */
	public static function logo() {
		?>
		<a class="mrkv-uapay-logo" href="<?php echo esc_url( self::utm( self::SITE_URL ) ); ?>" target="_blank" rel="noopener noreferrer">
			<img src="<?php echo esc_url( MRKV_UAPAY_URL . 'assets/images/morkva-logo.svg' ); ?>" alt="morkva" width="114" height="35">
		</a>
		<?php
	}

	/**
	 * Prints the sidebar.
	 */
	public static function render() {
		?>
		<div class="mrkv-uapay-sidebar">
			<div class="mrkv-uapay-sidebar__card">
				<h3><?php esc_html_e( 'Like this plugin?', 'morkva-payment-gateway-for-uapay' ); ?></h3>
				<p>
					<?php esc_html_e( 'Support our efforts with a 5-star review at', 'morkva-payment-gateway-for-uapay' ); ?>
					<a href="<?php echo esc_url( self::WPORG_URL . '#reviews' ); ?>" target="_blank" rel="noopener">WordPress.org</a>
				</p>
				<a class="button button-primary" href="<?php echo esc_url( self::WPORG_URL . '#reviews' ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'Leave a review', 'morkva-payment-gateway-for-uapay' ); ?>
					<?php self::stars(); ?>
				</a>
				<p><?php esc_html_e( 'Not good enough for 5 stars? Contact us via the widget on our website, or check the documentation.', 'morkva-payment-gateway-for-uapay' ); ?></p>
				<div class="mrkv-uapay-sidebar__buttons">
					<a class="button button-primary" href="<?php echo esc_url( self::utm( self::SITE_URL ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Go to the website', 'morkva-payment-gateway-for-uapay' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::utm( self::DOCS_URL ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Documentation', 'morkva-payment-gateway-for-uapay' ); ?></a>
				</div>
			</div>

			<?php self::other_plugins(); ?>
		</div>
		<?php
	}

	/**
	 * "Other free plugins" card, from the morkva plugin list (cached for 12 hours, 1 hour after a failure).
	 */
	private static function other_plugins() {
		$plugins = self::fetch_plugins();
		unset( $plugins['morkva-payment-gateway-for-uapay'] );

		if ( empty( $plugins ) ) {
			return;
		}

		$ukrainian = 0 === strpos( get_user_locale(), 'uk' );
		?>
		<div class="mrkv-uapay-sidebar__card">
			<h3><?php esc_html_e( 'Other free plugins', 'morkva-payment-gateway-for-uapay' ); ?></h3>
			<p><?php esc_html_e( 'All our plugins are cross-compatible', 'morkva-payment-gateway-for-uapay' ); ?></p>
			<ul class="mrkv-uapay-sidebar__plugins">
				<?php foreach ( $plugins as $plugin ) : ?>
					<?php
					if ( ! is_array( $plugin ) || empty( $plugin['url'] ) || empty( $plugin['label'] ) ) {
						continue;
					}
					$description = $ukrainian ? ( $plugin['description'] ?? '' ) : ( $plugin['description_en'] ?? '' );
					?>
					<li>
						<a href="<?php echo esc_url( self::utm( $plugin['url'] ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $plugin['label'] ); ?></a>
						<?php if ( '' !== $description ) : ?>
							<span>&ndash; <?php echo esc_html( $description ); ?></span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Plugin list keyed by slug, or an empty array.
	 *
	 * @return array
	 */
	private static function fetch_plugins() {
		$cached = get_transient( self::PLUGINS_KEY );

		if ( false === $cached ) {
			$response = wp_remote_get( self::PLUGINS_API, array( 'timeout' => 6 ) );
			$data     = is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response )
				? null
				: json_decode( wp_remote_retrieve_body( $response ), true );

			if ( empty( $data ) || ! is_array( $data ) ) {
				set_transient( self::PLUGINS_KEY, 'error', HOUR_IN_SECONDS );
				return array();
			}

			set_transient( self::PLUGINS_KEY, $data, 12 * HOUR_IN_SECONDS );
			$cached = $data;
		}

		return ( is_array( $cached ) && isset( $cached['plugins'] ) && is_array( $cached['plugins'] ) ) ? $cached['plugins'] : array();
	}

	/**
	 * Five stars from WordPress itself (wp_star_rating(), as on Plugins → Add New; styled by core admin CSS).
	 */
	private static function stars() {
		if ( ! function_exists( 'wp_star_rating' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}
		echo '<span class="mrkv-uapay-stars">' . wp_kses_post( wp_star_rating( array( 'rating' => 5, 'echo' => false ) ) ) . '</span>';
	}

	/**
	 * Adds this plugin's UTM tags to a link.
	 *
	 * @param string $url Link.
	 * @return string
	 */
	private static function utm( $url ) {
		return add_query_arg(
			array(
				'utm_source'   => 'plugin',
				'utm_medium'   => 'sidebar',
				'utm_campaign' => 'uapay',
			),
			$url
		);
	}
}
