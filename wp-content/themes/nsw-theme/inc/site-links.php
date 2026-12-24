<?php
/**
 * Links of the header and footer that are set per site: the sign-in page of the trader application, the End User Agreements and the privacy notice.
 *
 * @package NSW_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---- Login link (header) ----
 * The address of the trader application differs per environment, so it is set in
 * wp-config.php (NSW_THEME_LOGIN_URL, NSW_THEME_LOGIN_URL_EN) or under
 * Settings → General. There is no default: a wrong guess would send traders to
 * the wrong sign-in page.
 */

/** Keep only a full http(s) address; anything else becomes ''. */
function nsw_theme_clean_login_url( $value ): string {
	$url = is_string( $value ) ? trim( $value ) : '';
	if ( ! preg_match( '#^https?://[^/?\#\s]#i', $url ) ) {
		return '';
	}
	return (string) esc_url_raw( $url, array( 'http', 'https' ) );
}

/** The value of one address setting: the wp-config.php constant if defined, else the option of the same name. */
function nsw_theme_login_url_setting( string $option ): string {
	$constant = strtoupper( $option );
	return nsw_theme_clean_login_url( defined( $constant ) ? constant( $constant ) : get_option( $option, '' ) );
}

/** Sign-in address of the trader application for a locale; '' when it is not set. */
function nsw_theme_login_url( string $locale ): string {
	$url = 'en' === $locale ? nsw_theme_login_url_setting( 'nsw_theme_login_url_en' ) : '';
	return '' !== $url ? $url : nsw_theme_login_url_setting( 'nsw_theme_login_url' );
}

/** Header Login button. Rendered from the core button blocks so that WordPress loads their styles. */
function nsw_theme_block_login_link(): string {
	$url = nsw_theme_login_url( nsw_theme_current_locale() );
	if ( '' === $url ) {
		return '';
	}
	return do_blocks(
		'<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"className":"site-header__login is-style-fill"} -->'
		. '<div class="wp-block-button site-header__login is-style-fill"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $url ) . '">'
		. esc_html( nsw_theme_t( 'common.login', 'Login' ) )
		. '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
	);
}

/** Save an address: '' removes it, a wrong address is refused and the stored one stays. */
function nsw_theme_sanitize_login_url( $value, string $option ): string {
	$url = nsw_theme_clean_login_url( $value );
	if ( '' !== $url || '' === trim( is_string( $value ) ? $value : '' ) ) {
		return $url;
	}
	if ( function_exists( 'add_settings_error' ) ) {
		add_settings_error( $option, $option, __( 'The Login address was not saved. Enter a full address that starts with https:// or http://.', 'nsw-theme' ) );
	}
	return nsw_theme_clean_login_url( get_option( $option, '' ) );
}

/** Field on Settings → General. Read-only (not disabled, which would empty the option on save) while wp-config.php sets the address. */
function nsw_theme_login_url_field( array $args ): void {
	$option   = (string) $args['label_for'];
	$constant = strtoupper( $option );
	$fixed    = defined( $constant );
	printf(
		'<input type="url" class="regular-text code" id="%1$s" name="%1$s" value="%2$s" aria-describedby="%1$s-description"%3$s />',
		esc_attr( $option ),
		esc_attr( (string) get_option( $option, '' ) ),
		$fixed ? ' readonly' : ''
	);
	if ( $fixed ) {
		/* translators: 1: name of a constant, 2: web address. */
		$text = sprintf( __( 'Set in wp-config.php by %1$s: %2$s', 'nsw-theme' ), $constant, nsw_theme_login_url_setting( $option ) );
	} elseif ( 'nsw_theme_login_url_en' === $option ) {
		$text = __( 'Optional. Without it, English pages use the address above.', 'nsw-theme' );
	} else {
		$text = __( 'Sign-in page of the trader application. Without it, the website shows no Login button.', 'nsw-theme' );
	}
	echo '<p class="description" id="' . esc_attr( $option ) . '-description">' . esc_html( $text ) . '</p>';
}

add_action(
	'admin_init',
	function () {
		$settings = array(
			'nsw_theme_login_url'    => __( 'Login address (trader application)', 'nsw-theme' ),
			'nsw_theme_login_url_en' => __( 'Login address on English pages', 'nsw-theme' ),
		);
		foreach ( $settings as $option => $label ) {
			register_setting(
				'general',
				$option,
				array(
					'type'              => 'string',
					'sanitize_callback' => static function ( $value ) use ( $option ) {
						return nsw_theme_sanitize_login_url( $value, $option );
					},
				)
			);
			add_settings_field( $option, esc_html( $label ), 'nsw_theme_login_url_field', 'general', 'default', array( 'label_for' => $option ) );
		}
	}
);

/** True where administrators see what is still missing: the Dashboard and Settings → General. */
function nsw_theme_show_site_links_notices(): bool {
	$screen = get_current_screen();
	return $screen && in_array( $screen->id, array( 'dashboard', 'options-general' ), true ) && current_user_can( 'manage_options' );
}

add_action(
	'admin_notices',
	function () {
		if ( ! nsw_theme_show_site_links_notices() || '' !== nsw_theme_login_url( 'sq' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'The address of the trader application is missing, so the website shows no Login button.', 'nsw-theme' ),
			esc_url( admin_url( 'options-general.php#nsw_theme_login_url' ) ),
			esc_html__( 'Enter the Login address', 'nsw-theme' )
		);
	}
);

/* ---- Legal links (footer) ---- */

/**
 * Titles of the legal pages per language. From these titles WordPress makes the
 * addresses in nsw_theme_path_slugs(), where the footer looks for the pages.
 */
function nsw_theme_legal_page_titles(): array {
	return array(
		'end-user-agreements' => array( 'sq' => 'Kushtet e përdorimit', 'en' => 'End User Agreements' ),
		'privacy-notice'      => array( 'sq' => 'Njoftimi i privatësisë', 'en' => 'Privacy notice' ),
	);
}

/** The published legal page of a language, or null. */
function nsw_theme_legal_page( string $key, string $locale ): ?WP_Post {
	$page = get_page_by_path( nsw_theme_path_slugs()[ $key ][ $locale ] );
	return $page instanceof WP_Post && 'publish' === $page->post_status ? $page : null;
}

add_action(
	'admin_notices',
	function () {
		if ( ! nsw_theme_show_site_links_notices() ) {
			return;
		}
		$languages = array( 'sq' => __( 'Albanian', 'nsw-theme' ), 'en' => __( 'English', 'nsw-theme' ) );
		$missing   = '';
		foreach ( nsw_theme_legal_page_titles() as $key => $titles ) {
			foreach ( $titles as $locale => $title ) {
				if ( nsw_theme_legal_page( $key, $locale ) ) {
					continue;
				}
				$home     = function_exists( 'pll_home_url' ) ? (string) pll_home_url( $locale ) : home_url( '/' );
				$address  = rtrim( $home, '/' ) . '/' . nsw_theme_path_slugs()[ $key ][ $locale ] . '/';
				$missing .= '<li>' . esc_html( $title . ' (' . $languages[ $locale ] . '): ' ) . '<code>' . esc_html( $address ) . '</code></li>';
			}
		}
		if ( '' === $missing ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%1$s</p><ul class="ul-disc">%2$s</ul><p><a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'These pages are not published, so the footer has no link to them. Publish each page with this title, language and address:', 'nsw-theme' ),
			$missing, // Escaped above.
			esc_url( admin_url( 'post-new.php?post_type=page' ) ),
			esc_html__( 'Add a page', 'nsw-theme' )
		);
	}
);

/** Links to the End User Agreements and the privacy notice in the page language, each only once its page is published. */
function nsw_theme_block_legal_links(): string {
	$locale = nsw_theme_current_locale();
	$labels = array(
		'end-user-agreements' => nsw_theme_t( 'footer.endUserAgreements', 'End User Agreements' ),
		'privacy-notice'      => nsw_theme_t( 'footer.privacyNotice', 'Privacy notice' ),
	);
	$items = '';
	foreach ( $labels as $key => $label ) {
		$page = nsw_theme_legal_page( $key, $locale );
		if ( ! $page ) {
			continue;
		}
		$items .= '<li><a href="' . esc_url( (string) get_permalink( $page ) ) . '">' . esc_html( $label ) . '</a></li>';
	}
	return '' === $items ? '' : '<ul class="site-footer__legal">' . $items . '</ul>';
}
