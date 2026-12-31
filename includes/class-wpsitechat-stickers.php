<?php
/**
 * Animated Lottie stickers bundled with the plugin.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sticker collections.
 */
class WPSiteChat_Stickers {

	/**
	 * Parsed manifest.
	 *
	 * @var array|null
	 */
	private static $manifest = null;

	/**
	 * Collection titles.
	 *
	 * @return array
	 */
	public static function titles() {
		return array(
			'kolobki'  => __( 'Kolobki', 'sd-on-chat' ),
			'cats'     => __( 'Cats', 'sd-on-chat' ),
			'hearts'   => __( 'Hearts & symbols', 'sd-on-chat' ),
			'party'    => __( 'Party & weather', 'sd-on-chat' ),
			'gestures' => __( 'Reactions', 'sd-on-chat' ),
		);
	}

	/**
	 * All collections from the manifest.
	 *
	 * @return array
	 */
	public static function collections() {
		if ( null === self::$manifest ) {
			$file           = WPSITECHAT_DIR . 'assets/stickers/manifest.json';
			$data           = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			self::$manifest = is_array( $data ) && isset( $data['collections'] ) ? $data['collections'] : array();
		}
		$titles = self::titles();
		$out    = array();
		foreach ( self::$manifest as $col ) {
			$out[] = array(
				'id'    => $col['id'],
				'title' => isset( $titles[ $col['id'] ] ) ? $titles[ $col['id'] ] : $col['id'],
				'items' => $col['items'],
			);
		}
		return $out;
	}

	/**
	 * Enabled collections with item URLs.
	 *
	 * @return array
	 */
	public static function enabled() {
		if ( ! WPSiteChat_Settings::get( 'stickers_enabled' ) ) {
			return array();
		}
		$disabled = (array) WPSiteChat_Settings::get( 'disabled_collections' );
		$out      = array();
		foreach ( self::collections() as $col ) {
			if ( in_array( $col['id'], $disabled, true ) ) {
				continue;
			}
			$items = array();
			foreach ( $col['items'] as $item ) {
				$items[] = self::format( $col['id'] . '/' . $item );
			}
			$out[] = array(
				'id'    => $col['id'],
				'title' => $col['title'],
				'items' => $items,
			);
		}
		return $out;
	}

	/**
	 * Whether a sticker exists and is enabled.
	 *
	 * @param string $id collection/name.
	 * @return bool
	 */
	public static function is_available( $id ) {
		if ( ! WPSiteChat_Settings::get( 'stickers_enabled' ) || ! preg_match( '~^([a-z0-9_-]+)/([a-z0-9_-]+)$~', $id, $m ) ) {
			return false;
		}
		if ( in_array( $m[1], (array) WPSiteChat_Settings::get( 'disabled_collections' ), true ) ) {
			return false;
		}
		foreach ( self::collections() as $col ) {
			if ( $col['id'] === $m[1] ) {
				return in_array( $m[2], $col['items'], true );
			}
		}
		return false;
	}

	/**
	 * API representation.
	 *
	 * @param string $id collection/name.
	 * @return array
	 */
	public static function format( $id ) {
		return array(
			'id'  => $id,
			'url' => WPSITECHAT_URL . 'assets/stickers/' . $id . '.json',
		);
	}
}
