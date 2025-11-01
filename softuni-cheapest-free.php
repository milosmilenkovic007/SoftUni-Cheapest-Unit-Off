<?php
/**
 * Plugin Name: SoftUni – Cheapest Unit Off (Fixed Cart Coupon)
 * Description: Ako je aktivan označeni kupon i u korpi ima ≥ N artikala, od ukupne sume se oduzima cena NAJJEFTINIJE JEDINICE u korpi (samo 1 komad). Ne dira cene stavki; kupon mora biti tipa "Fixed cart".
 * Author: Milos
 * Version: 1.3.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPLv2 or later
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class SoftUni_Cheapest_Unit_Off {
	// Meta polja na kuponu
	const META_ENABLE  = '_softuni_cheapest_free_enabled';
	const META_MIN_QTY = '_softuni_cheapest_free_min_qty';

	// Interno: dinamički iznos kupona (bez PDV-a, jer Woo popuste računa na neto)
	private $dyn_amount_excl = 0.0;

	public function __construct() {
		/* Admin UI na kuponu */
		add_action( 'woocommerce_coupon_options',      [ $this, 'add_coupon_fields' ], 10 );
		add_action( 'woocommerce_coupon_options_save', [ $this, 'save_coupon_fields' ], 10, 2 );

		/* Validacija: uslov minimalne količine */
		add_filter( 'woocommerce_coupon_is_valid', [ $this, 'validate_coupon' ], 10, 2 );

		/* Izračunaj iznos najjeftinije jedinice kad se preračunava korpa */
		add_action( 'woocommerce_before_calculate_totals', [ $this, 'compute_dynamic_amount' ], 9 );

		/* Dinamički postavi iznos kupona (Fixed cart) na izračunatu vrednost */
		add_filter( 'woocommerce_coupon_get_amount', [ $this, 'filter_coupon_amount' ], 10, 2 );
	}

	/* ---------------- Admin UI ---------------- */
	public function add_coupon_fields() {
		global $thepostid; $thepostid = $thepostid ?: get_the_ID();

		$enabled = get_post_meta( $thepostid, self::META_ENABLE, true );
		$minqty  = absint( get_post_meta( $thepostid, self::META_MIN_QTY, true ) ?: 3 );

		echo '<div class="options_group">';
		woocommerce_wp_checkbox([
			'id'    => self::META_ENABLE,
			'label' => __( 'SoftUni: Najjeftinija jedinica kao popust', 'softuni' ),
			'description' => __( 'Kada je kupon aktivan i u korpi ima ≥ N artikala, od ukupne sume se oduzima cena najjeftinije JEDINICE (1 kom). Kupon treba da bude tipa "Fixed cart".', 'softuni' ),
			'value' => $enabled === 'yes' ? 'yes' : 'no',
		]);
		woocommerce_wp_text_input([
			'id'                => self::META_MIN_QTY,
			'label'             => __( 'Minimalna količina (kom)', 'softuni' ),
			'desc_tip'          => true,
			'description'       => __( 'Default 3. Uslov da se kupon primeni.', 'softuni' ),
			'type'              => 'number',
			'custom_attributes' => [ 'min' => 1, 'step' => 1 ],
			'value'             => $minqty,
		]);
		echo '</div>';
	}

	public function save_coupon_fields( $post_id, $coupon ) {
		update_post_meta( $post_id, self::META_ENABLE,   isset($_POST[self::META_ENABLE]) ? 'yes' : 'no' );
		$min = isset($_POST[self::META_MIN_QTY]) ? absint($_POST[self::META_MIN_QTY]) : 3;
		update_post_meta( $post_id, self::META_MIN_QTY,  $min ?: 3 );
	}

	/* ---------------- Validacija ---------------- */
	public function validate_coupon( $valid, $coupon ) {
		if ( is_admin() && ! wp_doing_ajax() ) return $valid;
		if ( ! $this->is_softuni_coupon( $coupon ) )     return $valid;
		if ( ! WC()->cart )                               return false;

		$min = $this->get_min_qty( $coupon );
		$qty = $this->get_total_qty();

		if ( $qty < $min ) {
			wc_add_notice(
				sprintf( __( 'Ovaj kupon važi kada je u korpi najmanje %1$d komada. Trenutno: %2$d.', 'softuni' ), $min, $qty ),
				'error'
			);
			return false;
		}
		// Takođe upozori ako kupon nije "Fixed cart"
		if ( 'fixed_cart' !== $coupon->get_discount_type() ) {
			wc_add_notice( __( 'Ovaj kupon mora biti tipa „Fixed cart“. Molimo izmenite tip kupona.', 'softuni' ), 'error' );
			return false;
		}
		return $valid;
	}

	/* ---------------- Iznos najjeftinije jedinice ---------------- */
	public function compute_dynamic_amount( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() ) return;

		$this->dyn_amount_excl = 0.0;

		$softuni_coupon = $this->get_applied_softuni_coupon();
		if ( ! $softuni_coupon ) return;

		$min = $this->get_min_qty( $softuni_coupon );
		if ( $this->get_total_qty() < $min ) return;

		$cheapest_unit_excl = null;

		foreach ( $cart->get_cart() as $item ) {
			$qty = isset( $item['quantity'] ) ? (int)$item['quantity'] : 0;
			if ( $qty < 1 ) continue;

			// Koristimo line_subtotal (bez popusta kupona, bez poreza) po JEDINICI
			$line_subtotal = isset($item['line_subtotal']) ? (float)$item['line_subtotal'] : 0.0; // ex tax
			$unit = $qty > 0 ? ($line_subtotal / $qty) : 0.0;

			// Ako je 0 (npr. prilagođene cene), fallback na regularnu cenu bez poreza
			if ( $unit <= 0 && isset($item['data']) && $item['data'] instanceof WC_Product ) {
				/** @var WC_Product $p */
				$p = $item['data'];
				$unit = (float) wc_get_price_excluding_tax( $p, [ 'price' => $p->get_price() ] );
			}
			if ( $unit > 0 ) {
				if ( $cheapest_unit_excl === null || $unit < $cheapest_unit_excl ) {
					$cheapest_unit_excl = $unit;
				}
			}
		}

		if ( $cheapest_unit_excl !== null ) {
			$this->dyn_amount_excl = max( 0, (float) wc_format_decimal( $cheapest_unit_excl, wc_get_price_decimals() ) );
		}
	}

	/* ---------------- Dinamički iznos kupona ---------------- */
	public function filter_coupon_amount( $amount, $coupon ) {
		// Samo za naš kupon i samo za Fixed cart
		if ( ! $this->is_softuni_coupon( $coupon ) ) return $amount;
		if ( 'fixed_cart' !== $coupon->get_discount_type() ) return $amount;

		// Ako je izračunato – vrati dinamički iznos (bez PDV-a).
		if ( $this->dyn_amount_excl > 0 ) {
			return $this->dyn_amount_excl;
		}
		return $amount; // fallback
	}

	/* ---------------- Helpers ---------------- */
	private function is_softuni_coupon( $coupon ) : bool {
		return get_post_meta( $coupon->get_id(), self::META_ENABLE, true ) === 'yes';
	}

	private function get_applied_softuni_coupon() {
		if ( empty( WC()->cart ) ) return null;
		foreach ( WC()->cart->get_applied_coupons() as $code ) {
			$c = new WC_Coupon( $code );
			if ( $this->is_softuni_coupon( $c ) ) return $c;
		}
		return null;
	}

	private function get_min_qty( $coupon ) : int {
		$min = absint( get_post_meta( $coupon->get_id(), self::META_MIN_QTY, true ) ?: 3 );
		return $min > 0 ? $min : 3;
	}

	private function get_total_qty() : int {
		$total = 0;
		if ( ! WC()->cart ) return 0;
		foreach ( WC()->cart->get_cart() as $item ) {
			$total += isset( $item['quantity'] ) ? (int)$item['quantity'] : 0;
		}
		return $total;
	}
}

/* Bootstrap */
add_action( 'plugins_loaded', function() {
	if ( class_exists( 'WooCommerce' ) ) {
		new SoftUni_Cheapest_Unit_Off();
	}
} );
