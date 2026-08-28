<?php
/**
 * Plugin Name:       WC Real ALT
 * Plugin URI:        https://github.com/neevalex/wc-real-alt
 * Description:       Uses the real ALT text set on an image in the Media Library for WooCommerce product images (single product, archive/shop, related products, etc.) instead of WooCommerce's generated "product name + SKU" text. Falls back to the default generated ALT text when the image has no real ALT text set.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * WC requires at least: 6.0
 * Author:            Neevalex
 * Author URI:        https://github.com/neevalex
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:        wc-real-alt
 * Requires Plugins:   woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WC_Real_Alt {

	const VERSION = '1.1.0';

	/**
	 * Request-scoped cache of resolved src => attachment ID lookups, so the
	 * output-buffer pass doesn't run attachment_url_to_postid() more than
	 * once per unique image URL on a page.
	 *
	 * @var array<string, int>
	 */
	private $attachment_id_cache = array();

	public function __construct() {
		add_action( 'plugins_loaded', array( $this, 'init' ) );
	}

	public function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Native WooCommerce hooks: correct in cases where nothing downstream
		// (theme/other plugin) re-overrides alt after these run. Priority is
		// set as late as possible so we win over anything at default priority.
		add_filter( 'wc_get_product_attachment_props', array( $this, 'use_real_alt_for_props' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_gallery_image_html_attachment_image_params', array( $this, 'use_real_alt_for_gallery_params' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'use_real_alt_for_image_attributes' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_product_get_image', array( $this, 'use_real_alt_for_product_get_image' ), PHP_INT_MAX, 2 );

		// Safety net: some themes build gallery/loop markup themselves and
		// re-inject generated ALT text after all of the above have run, so we
		// also patch the final rendered HTML on product-related pages.
		add_action( 'template_redirect', array( $this, 'maybe_start_output_buffer' ) );
	}

	/**
	 * Get the real ALT text stored on the attachment in the Media Library, if any.
	 */
	private function get_real_alt( $attachment_id ) {
		$alt = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );

		return is_string( $alt ) ? trim( wp_strip_all_tags( $alt ) ) : '';
	}

	/**
	 * Filters the props array WooCommerce builds for gallery/thumbnail images
	 * (see wc_get_product_attachment_props()).
	 */
	public function use_real_alt_for_props( $props, $attachment_id, $product = null ) {
		$real_alt = $this->get_real_alt( $attachment_id );

		if ( '' !== $real_alt ) {
			$props['alt'] = $real_alt;
		}

		return $props;
	}

	/**
	 * Filters the image params wc_get_gallery_image_html() passes to
	 * wp_get_attachment_image() for the single product gallery image.
	 */
	public function use_real_alt_for_gallery_params( $image_params, $attachment_id ) {
		$real_alt = $this->get_real_alt( $attachment_id );

		if ( '' !== $real_alt && is_array( $image_params ) ) {
			$image_params['alt'] = esc_attr( $real_alt );
		}

		return $image_params;
	}

	/**
	 * Filters attributes for any image rendered via wp_get_attachment_image(),
	 * which is how WooCommerce renders product thumbnails in loops/archives.
	 * Scoped to product images only, so it doesn't affect unrelated site images.
	 */
	public function use_real_alt_for_image_attributes( $attributes, $attachment, $size ) {
		if ( ! $this->is_product_attachment( $attachment->ID ) ) {
			return $attributes;
		}

		$real_alt = $this->get_real_alt( $attachment->ID );

		if ( '' !== $real_alt ) {
			$attributes['alt'] = $real_alt;
		}

		return $attributes;
	}

	/**
	 * Filters the final HTML string WC_Product::get_image() returns for
	 * archive/shop loop thumbnails, related products, cross-sells, etc.
	 */
	public function use_real_alt_for_product_get_image( $image, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $image;
		}

		return $this->patch_alt_in_html( $image, $product->get_image_id() );
	}

	/**
	 * Determine whether an attachment belongs to a product: either uploaded
	 * directly to the product, or used as its featured/gallery image (which
	 * covers Media Library images reused across products, where post_parent
	 * isn't set to the product).
	 */
	private function is_product_attachment( $attachment_id ) {
		$parent_id = wp_get_post_parent_id( $attachment_id );

		if ( $parent_id && 'product' === get_post_type( $parent_id ) ) {
			return true;
		}

		global $product;

		if ( $product instanceof WC_Product ) {
			if ( (int) $product->get_image_id() === (int) $attachment_id ) {
				return true;
			}

			$gallery_ids = array_map( 'intval', $product->get_gallery_image_ids() );

			if ( in_array( (int) $attachment_id, $gallery_ids, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Start an output buffer on product-related front-end pages so we can
	 * patch ALT/title text in the final rendered HTML as a last resort,
	 * regardless of how the active theme builds its image markup.
	 */
	public function maybe_start_output_buffer() {
		if ( is_admin() || ! function_exists( 'is_woocommerce' ) ) {
			return;
		}

		if ( is_product() || is_shop() || is_product_taxonomy() ) {
			ob_start( array( $this, 'patch_output_buffer' ) );
		}
	}

	/**
	 * Patch ALT/title text on every <img> tag in the buffered HTML whose src
	 * resolves to an attachment with real ALT text set.
	 */
	public function patch_output_buffer( $html ) {
		if ( false === strpos( $html, '<img' ) ) {
			return $html;
		}

		return preg_replace_callback( '/<img\b[^>]*>/i', array( $this, 'patch_single_img_tag' ), $html );
	}

	private function patch_single_img_tag( $matches ) {
		$tag = $matches[0];

		if ( ! preg_match( '/\ssrc="([^"]+)"/i', $tag, $src_match ) ) {
			return $tag;
		}

		$attachment_id = $this->resolve_attachment_id( html_entity_decode( $src_match[1] ) );

		if ( ! $attachment_id ) {
			return $tag;
		}

		return $this->patch_alt_in_html( $tag, $attachment_id );
	}

	private function resolve_attachment_id( $src ) {
		if ( isset( $this->attachment_id_cache[ $src ] ) ) {
			return $this->attachment_id_cache[ $src ];
		}

		$attachment_id = attachment_url_to_postid( $src );

		$this->attachment_id_cache[ $src ] = $attachment_id;

		return $attachment_id;
	}

	/**
	 * Replace the alt="" (and title="") attribute of the <img> tag(s) in
	 * $html with the real Media Library ALT text for $attachment_id, if set.
	 * Leaves $html untouched when there is no real ALT text to fall back on.
	 */
	private function patch_alt_in_html( $html, $attachment_id ) {
		if ( ! $attachment_id || false === strpos( $html, '<img' ) ) {
			return $html;
		}

		$real_alt = $this->get_real_alt( $attachment_id );

		if ( '' === $real_alt ) {
			return $html;
		}

		$escaped_alt = esc_attr( $real_alt );

		if ( preg_match( '/\salt="[^"]*"/i', $html ) ) {
			$html = preg_replace( '/\salt="[^"]*"/i', ' alt="' . $escaped_alt . '"', $html, 1 );
		} else {
			$html = preg_replace( '/<img\b/i', '<img alt="' . $escaped_alt . '"', $html, 1 );
		}

		if ( preg_match( '/\stitle="[^"]*"/i', $html ) ) {
			$html = preg_replace( '/\stitle="[^"]*"/i', ' title="' . $escaped_alt . '"', $html, 1 );
		}

		return $html;
	}
}

new WC_Real_Alt();
