<?php

/**
 * Modal public-facing functionality.
 *
 * @package    Wa_AetJ
 * @subpackage Wa_AetJ/public
 */
class Wa_AetJ_Modal {

	private $plugin_name;
	private $version;

	public function __construct( $plugin_name, $version ) {
		$this->plugin_name = $plugin_name;
		$this->version     = $version;
	}

	public function enqueue_styles() {
		wp_enqueue_style(
			$this->plugin_name . '-modal',
			plugin_dir_url( __FILE__ ) . 'css/wa-aetj-modal.css',
			array(),
			$this->version,
			'all'
		);
	}

	public function enqueue_scripts() {
		wp_enqueue_script(
			$this->plugin_name . '-modal',
			plugin_dir_url( __FILE__ ) . 'js/wa-aetj-modal.js',
			array(),
			$this->version,
			true
		);
	}

	public function render_modal() {
		if ( ! function_exists( 'rwmb_meta' ) ) {
			return;
		}

		$settings = $this->get_modal_settings();

		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		include plugin_dir_path( __FILE__ ) . 'partials/wa-aetj-modal.php';
	}

	private function get_modal_settings() {
		$prefix = 'wa_aetj_';
		$ctx    = [ 'object_type' => 'setting' ];
		$page   = 'custom-settings';

		$logo_url = '';
		$logo_ids = rwmb_meta( $prefix . 'modal_logo', $ctx, $page );
		if ( ! empty( $logo_ids ) && is_array( $logo_ids ) ) {
			$logo_id  = (int) array_key_first( $logo_ids );
			$logo_url = wp_get_attachment_image_url( $logo_id, 'medium' ) ?: '';
		}

		$header_image_url = '';
		$header_ids       = rwmb_meta( $prefix . 'modal_header_image', $ctx, $page );
		if ( ! empty( $header_ids ) && is_array( $header_ids ) ) {
			$header_id        = (int) array_key_first( $header_ids );
			$header_image_url = wp_get_attachment_image_url( $header_id, 'large' ) ?: '';
		}

		return [
			'enabled'          => (bool) rwmb_meta( $prefix . 'modal_enabled', $ctx, $page ),
			'header_image_url' => $header_image_url,
			'logo_url'         => $logo_url,
			'text_fr'          => $this->parse_bold( rwmb_meta( $prefix . 'modal_text_fr', $ctx, $page ) ),
			'text_uk'          => $this->parse_bold( rwmb_meta( $prefix . 'modal_text_uk', $ctx, $page ) ),
			'btn1_label_fr' => rwmb_meta( $prefix . 'modal_btn1_label_fr', $ctx, $page ),
			'btn1_url_fr'   => rwmb_meta( $prefix . 'modal_btn1_url_fr', $ctx, $page ),
			'btn2_label_fr' => rwmb_meta( $prefix . 'modal_btn2_label_fr', $ctx, $page ),
			'btn2_url_fr'   => rwmb_meta( $prefix . 'modal_btn2_url_fr', $ctx, $page ),
			'btn1_label_uk' => rwmb_meta( $prefix . 'modal_btn1_label_uk', $ctx, $page ),
			'btn1_url_uk'   => rwmb_meta( $prefix . 'modal_btn1_url_uk', $ctx, $page ),
			'btn2_label_uk' => rwmb_meta( $prefix . 'modal_btn2_label_uk', $ctx, $page ),
			'btn2_url_uk'   => rwmb_meta( $prefix . 'modal_btn2_url_uk', $ctx, $page ),
		];
	}

	private function parse_bold( $text ) {
		return preg_replace( '/\*([^*\n]+)\*/', '<strong>$1</strong>', $text );
	}
}
