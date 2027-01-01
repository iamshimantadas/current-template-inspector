<?php
/**
 * Plugin Name: Current Template Inspector
 * Description: Shows the active theme and template file in the admin toolbar, with the files the page loads on hover.
 * Version:     1.0.0
 * Requires at least: 5.9
 * Requires PHP: 7.4
 * Author:      Shimanta Das
 * License:     GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class CTI_Template_Inspector {

	/** Files already included before the template started rendering. */
	private static $boot_files = array();

	public static function init() {
		add_filter( 'template_include', array( __CLASS__, 'snapshot' ), PHP_INT_MAX );
		add_action( 'admin_bar_menu', array( __CLASS__, 'add_nodes' ), 999 );
		add_action( 'wp_head', array( __CLASS__, 'styles' ) );
		// Very late, so footer scripts and template parts are already loaded.
		add_action( 'wp_footer', array( __CLASS__, 'render_details' ), PHP_INT_MAX );
	}

	/** File paths are sensitive, so only administrators see them. */
	private static function allowed() {
		return ! is_admin() && is_admin_bar_showing() && current_user_can( 'manage_options' );
	}

	public static function snapshot( $template ) {
		self::$boot_files = get_included_files();
		return $template;
	}

	/** Returns the main template: its label, file path and an optional note. */
	private static function current_template() {
		global $template, $_wp_current_template_id;

		// Block themes render through template-canvas.php, so find the real .html template.
		if ( 'template-canvas.php' === basename( (string) $template ) && $_wp_current_template_id ) {
			$parts = explode( '//', $_wp_current_template_id, 2 );
			$slug  = end( $parts );
			$block = get_block_template( $_wp_current_template_id );
			$file  = get_theme_file_path( "templates/{$slug}.html" );
			$note  = 'Block template';

			if ( $block && 'custom' === $block->source ) {
				$note = 'Block template, edited in Site Editor (the database copy is in use)';
				$file = '';
			} elseif ( ! is_file( $file ) ) {
				$file = '';
			}

			return array( 'label' => $slug . '.html', 'file' => $file, 'note' => $note );
		}

		return array(
			'label' => $template ? basename( $template ) : 'unknown',
			'file'  => (string) $template,
			'note'  => '',
		);
	}

	public static function add_nodes( $bar ) {
		if ( ! self::allowed() ) {
			return;
		}

		$current = self::current_template();
		$theme   = wp_get_theme();

		$bar->add_node(array(
            'id' => 'cti',
            'title' => esc_html($theme->get('Name')) .
                ' : <span style="color: #ffcc00; font-weight: bold;">' .
                esc_html($current['label']) .
                '</span>',
        ));

		$bar->add_node( array(
			'id'     => 'cti-details',
			'parent' => 'cti',
			'title'  => 'Loading details&hellip;',
		) );
	}

	/** Path relative to the WordPress root, for display. */
	private static function short_path( $path ) {
		$path = wp_normalize_path( $path );
		foreach ( array( ABSPATH, dirname( WP_CONTENT_DIR ) . '/' ) as $root ) {
			$root = wp_normalize_path( $root );
			if ( 0 === strpos( $path, $root ) ) {
				return substr( $path, strlen( $root ) );
			}
		}
		return $path;
	}

	/** Turns a local asset URL into a file path. Returns '' for external files. */
	private static function url_to_path( $src ) {
		$strip = static function ( $url ) {
			return preg_replace( '#^(https?:)?//#i', '', $url );
		};

		$src = strtok( $src, '?#' );
		if ( '/' === substr( $src, 0, 1 ) && '//' !== substr( $src, 0, 2 ) ) {
			$parts = wp_parse_url( site_url() );
			$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
			$src   = '//' . $parts['host'] . $port . $src;
		}

		$map = array(
			content_url( '/' )  => WP_CONTENT_DIR . '/',
			includes_url( '/' ) => ABSPATH . WPINC . '/',
			site_url( '/' )     => ABSPATH,
		);

		foreach ( $map as $url => $dir ) {
			if ( 0 === strpos( $strip( $src ), $strip( $url ) ) ) {
				$path = $dir . substr( $strip( $src ), strlen( $strip( $url ) ) );
				return is_file( $path ) ? $path : '';
			}
		}
		return '';
	}

	/** Says who a file belongs to. */
	private static function source_of( $path ) {
		$path  = wp_normalize_path( $path );
		$roots = array(
			'Theme'        => get_stylesheet_directory(),
			'Parent theme' => get_template_directory(),
			'Plugin'       => WP_PLUGIN_DIR,
			'MU plugin'    => WPMU_PLUGIN_DIR,
			'Core'         => ABSPATH . WPINC,
		);
		foreach ( $roots as $label => $dir ) {
			if ( 0 === strpos( $path, trailingslashit( wp_normalize_path( $dir ) ) ) ) {
				return $label;
			}
		}
		return 'Other';
	}

	/** Keeps only files that live in the active theme or its parent. */
	private static function theme_files( array $files ) {
		return array_values( array_filter( $files, static function ( $file ) {
			return in_array( self::source_of( $file ), array( 'Theme', 'Parent theme' ), true );
		} ) );
	}

	private static function row( $path, $source, $label = '' ) {
		$modified = $path && is_file( $path )
			? wp_date( 'd M Y, H:i', filemtime( $path ) )
			: '-';

		return sprintf(
			'<tr><td>%s</td><td class="cti-path">%s</td><td class="cti-date">%s</td></tr>',
			esc_html( $source ),
			esc_html( $label ? $label : self::short_path( $path ) ),
			esc_html( $modified )
		);
	}

	private static function section( $title, array $rows ) {
		$body = $rows ? implode( '', $rows ) : '<tr><td>None</td></tr>';
		return sprintf(
			'<h4>%s (%d)</h4><table>%s</table>',
			esc_html( $title ),
			count( $rows ),
			$body
		);
	}

	private static function file_rows( array $files ) {
		$rows = array();
		foreach ( $files as $file ) {
			$rows[] = self::row( $file, self::source_of( $file ) );
		}
		return $rows;
	}

	private static function asset_rows( WP_Dependencies $deps ) {
		$rows = array();
		foreach ( array_unique( $deps->done ) as $handle ) {
			if ( empty( $deps->registered[ $handle ] ) ) {
				continue;
			}
			$asset = $deps->registered[ $handle ];
			$src   = is_string( $asset->src ) ? $asset->src : '';

			if ( '' === $src ) {
				// WordPress prints small stylesheets inline and clears their src.
				$path = isset( $asset->extra['path'] ) ? $asset->extra['path'] : '';
				if ( $path ) {
					$rows[] = self::row( $path, self::source_of( $path ), self::short_path( $path ) . ' (inlined)' );
				}
				continue;
			}

			// Core registers many assets as /wp-includes/... relative URLs.
			if ( $deps->base_url && '/' === substr( $src, 0, 1 ) && '//' !== substr( $src, 0, 2 ) ) {
				$src = $deps->base_url . $src;
			}

			$path   = self::url_to_path( $src );
			$rows[] = $path
				? self::row( $path, self::source_of( $path ) )
				: self::row( '', 'External / generated', $src );
		}
		return $rows;
	}

	public static function render_details() {
		if ( ! self::allowed() ) {
			return;
		}

		$current = self::current_template();
		$theme   = wp_get_theme();
		$parent  = $theme->parent();

		$html  = '<p><strong>Theme:</strong> ' . esc_html( $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) );
		$html .= $parent ? ' (child of ' . esc_html( $parent->get( 'Name' ) ) . ')' : '';
		$html .= '</p>';
		if ( $current['note'] ) {
			$html .= '<p>' . esc_html( $current['note'] ) . '</p>';
		}

		$main = $current['file']
			? array( self::row( $current['file'], self::source_of( $current['file'] ) ) )
			: array();

		$rendered = array_diff( get_included_files(), self::$boot_files, array( $current['file'] ) );

		$html .= self::section( 'Main template', $main );
		$html .= self::section( 'Theme files loaded while rendering', self::file_rows( self::theme_files( $rendered ) ) );
		$html .= self::section( 'Theme files loaded at startup', self::file_rows( self::theme_files( self::$boot_files ) ) );
		$html .= self::section( 'CSS on this page', self::asset_rows( wp_styles() ) );
		$html .= self::section( 'JS on this page', self::asset_rows( wp_scripts() ) );
		?>
		<template id="cti-data"><?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above. ?></template>
		<script>
		( function () {
			var data = document.getElementById( 'cti-data' );
			var target = document.querySelector( '#wp-admin-bar-cti-details .ab-item' );
			if ( data && target ) {
				target.innerHTML = data.innerHTML;
			}
		}() );
		</script>
		<?php
	}

	public static function styles() {
		if ( ! self::allowed() ) {
			return;
		}
		?>
		<style>
			#wpadminbar #wp-admin-bar-cti-details .ab-item { height: auto; width: 680px; max-width: 90vw; max-height: 75vh; overflow: auto; white-space: normal; line-height: 1.5; }
			#wpadminbar #wp-admin-bar-cti-details h4 { margin: 10px 0 4px; font-weight: 600; color: #72aee6; }
			#wpadminbar #wp-admin-bar-cti-details table { width: 100%; margin: 0; border: 0; border-collapse: collapse; }
			#wpadminbar #wp-admin-bar-cti-details td { border: 0; padding: 2px 8px 2px 0; vertical-align: top; text-align: left; line-height: 1.5; }
			#wpadminbar #wp-admin-bar-cti-details .cti-path { font-family: monospace; word-break: break-all; }
			#wpadminbar #wp-admin-bar-cti-details .cti-date { white-space: nowrap; }
		</style>
		<?php
	}
}

CTI_Template_Inspector::init();
