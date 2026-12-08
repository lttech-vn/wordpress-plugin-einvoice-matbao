#!/usr/bin/env bash
# Prepares the running Docker Compose site for the browser E2E suite. Idempotent.
#
#   EINV_E2E_MODE=fake ./tests/e2e/setup-site.sh            # default: Mat Bao answered locally
#   EINV_E2E_MODE=demo EINV_DEMO_E2E=1 EINV_DEMO_MST=... EINV_DEMO_USER=... EINV_DEMO_PASS=... \
#       ./tests/e2e/setup-site.sh                          # real demo API (drafts only)
#
# Credentials go to the container only as environment variables of one `wp eval-file` process.
set -euo pipefail

cd "$(dirname "$0")/../.."
mode="${EINV_E2E_MODE:-fake}"
if [ "$mode" = "demo" ] && [ "${EINV_DEMO_E2E:-}" != "1" ]; then
	echo "demo mode calls the Mat Bao demo API; set EINV_DEMO_E2E=1 to confirm." >&2
	exit 1
fi

read -r -a compose <<<"${EINV_COMPOSE:-docker compose}"
wp() { "${compose[@]}" exec -T wordpress wp "$@" 2>/dev/null; }
plugin=/var/www/html/wp-content/plugins/einvoice-matbao

"${compose[@]}" exec -T wordpress sh -c "
	set -e
	mkdir -p /var/www/html/wp-content/mu-plugins
	cp $plugin/tests/e2e/wordpress/einv-e2e-http.php /var/www/html/wp-content/mu-plugins/einv-e2e-http.php
	# Action Scheduler runs async actions through a loopback request to the public URL (with port);
	# make Apache answer that port inside the container too.
	port=\$(printf '%s' \"\$EINV_SITE_URL\" | sed -n 's/.*:\\([0-9]*\\)\$/\\1/p')
	if [ -n \"\$port\" ] && [ \"\$port\" != 80 ] && ! grep -qs \"Listen \$port\" /etc/apache2/conf-enabled/einv-e2e-port.conf; then
		echo \"Listen \$port\" > /etc/apache2/conf-enabled/einv-e2e-port.conf
		apache2ctl -k graceful 2>/dev/null
	fi
"

if ! wp config has EINVOICE_MATBAO_ENCRYPTION_KEY --path=/var/www/html; then
	wp config set EINVOICE_MATBAO_ENCRYPTION_KEY "e2e-$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')-key-material" --path=/var/www/html >/dev/null
fi

# Fake Mat Bao API (tests/e2e/fake-matbao): a PHP built-in server inside the WordPress container, reached
# through EINVOICE_MATBAO_BASE_URL. Demo mode leaves the constant out so the real demo host is used.
if [ "$mode" = "fake" ]; then
	"${compose[@]}" exec -T wordpress sh -c "
		set -e
		if ! curl -fsS -o /dev/null -X POST http://127.0.0.1:8099/__control/reset 2>/dev/null; then
			nohup php -S 127.0.0.1:8099 $plugin/tests/e2e/fake-matbao/router.php >/tmp/einv-fake-matbao.log 2>&1 &
			for i in 1 2 3 4 5 6 7 8 9 10; do curl -fsS -o /dev/null -X POST http://127.0.0.1:8099/__control/reset 2>/dev/null && break; sleep 0.5; done
		fi
		curl -fsS -o /dev/null -X POST http://127.0.0.1:8099/__control/reset
	"
	wp config set EINVOICE_MATBAO_BASE_URL "http://127.0.0.1:8099" --path=/var/www/html >/dev/null
else
	wp config delete EINVOICE_MATBAO_BASE_URL --path=/var/www/html >/dev/null 2>&1 || true
fi

# E2E-only markers: the mu-plugin seams answer only where EINV_E2E is defined, and the plugin honours its
# encryption-key filter (used by the "no key" test) only in a local/development environment.
wp config set EINV_E2E true --raw --path=/var/www/html >/dev/null
wp config set WP_ENVIRONMENT_TYPE local --path=/var/www/html >/dev/null

wp user update admin --user_pass="${EINV_E2E_ADMIN_PASS:?set EINV_E2E_ADMIN_PASS (the runner generates one per run)}" >/dev/null
wp option update woocommerce_currency VND >/dev/null
wp option update woocommerce_price_num_decimals 0 >/dev/null
wp option update woocommerce_default_country VN >/dev/null
wp option update woocommerce_calc_taxes yes >/dev/null
wp option update woocommerce_prices_include_tax no >/dev/null
wp option update woocommerce_enable_guest_checkout yes >/dev/null
# Pin the order storage: HPOS (the default for new shops). The legacy screens are covered by PHPUnit.
wp option update woocommerce_custom_orders_table_enabled yes >/dev/null
wp option update woocommerce_custom_orders_table_data_sync_enabled no >/dev/null
wp option update woocommerce_coming_soon no >/dev/null
wp option update woocommerce_checkout_phone_field required >/dev/null
wp option update woocommerce_cod_settings --format=json '{"enabled":"yes","title":"COD","description":"","instructions":"","enable_for_methods":[],"enable_for_virtual":"yes"}' >/dev/null

"${compose[@]}" exec -T wordpress wp eval '
	global $wpdb;
	if ( ! $wpdb->get_var( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class = \"\" AND tax_rate = \"10.0000\"" ) ) {
		WC_Tax::_insert_tax_rate( array( "tax_rate_country" => "", "tax_rate_state" => "", "tax_rate" => "10", "tax_rate_name" => "VAT 10", "tax_rate_priority" => 1, "tax_rate_compound" => 0, "tax_rate_shipping" => 1, "tax_rate_order" => 0, "tax_rate_class" => "" ) );
	}
	if ( ! wc_get_product_id_by_sku( "E2E-SVC" ) ) {
		$p = new WC_Product_Simple();
		$p->set_name( "Dịch vụ E2E" );
		$p->set_sku( "E2E-SVC" );
		$p->set_regular_price( "100000" );
		$p->set_virtual( true );
		$p->set_status( "publish" );
		$p->save();
	}
	// Extra fixtures for the failure scenarios: a tax class per rate (one rate per order line), a tax-exempt
	// product and a free one. Idempotent; synthetic names and prices.
	foreach ( array( "vat-7" => array( "VAT 7 (unsupported)", "7" ), "vat-8" => array( "VAT 8", "8" ), "vat-5" => array( "VAT 5", "5" ), "kct" => array( "KCT", "0" ), "kkknt" => array( "KKKNT", "0" ), "other" => array( "VAT 3,5", "3.5" ) ) as $slug => $def ) {
		if ( ! in_array( $slug, WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( $def[0], $slug );
		}
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class = %s", $slug ) ) ) {
			WC_Tax::_insert_tax_rate( array( "tax_rate_country" => "", "tax_rate_state" => "", "tax_rate" => $def[1], "tax_rate_name" => $def[0], "tax_rate_priority" => 1, "tax_rate_compound" => 0, "tax_rate_shipping" => 0, "tax_rate_order" => 0, "tax_rate_class" => $slug ) );
		}
	}
	foreach ( array(
		"E2E-VAT7"  => array( "Dịch vụ thuế 7%", "100000", "taxable", "vat-7" ),
		"E2E-VAT8"  => array( "Dịch vụ thuế 8%", "100000", "taxable", "vat-8" ),
		"E2E-VAT5"  => array( "Dịch vụ thuế 5%", "100000", "taxable", "vat-5" ),
		"E2E-KCT"   => array( "Dịch vụ KCT", "100000", "taxable", "kct" ),
		"E2E-KKKNT" => array( "Dịch vụ KKKNT", "100000", "taxable", "kkknt" ),
		"E2E-OTHER" => array( "Dịch vụ thuế 3,5%", "100000", "taxable", "other" ),
		"E2E-NOTAX" => array( "Dịch vụ không chịu thuế", "100000", "none", "" ),
		"E2E-FREE"  => array( "Dịch vụ miễn phí", "0", "taxable", "" ),
	) as $sku => $def ) {
		if ( ! wc_get_product_id_by_sku( $sku ) ) {
			$q = new WC_Product_Simple();
			$q->set_name( $def[0] );
			$q->set_sku( $sku );
			$q->set_regular_price( $def[1] );
			$q->set_virtual( true );
			$q->set_tax_status( $def[2] );
			$q->set_tax_class( $def[3] );
			$q->set_status( "publish" );
			$q->save();
		}
	}
	if ( ! get_page_by_path( "classic-checkout" ) ) {
		wp_insert_post( array( "post_type" => "page", "post_status" => "publish", "post_name" => "classic-checkout", "post_title" => "Classic checkout", "post_content" => "<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->" ) );
	}
	// Block hooks insert the invoice block only when the page is saved in the editor, so a
	// checkout page created before the plugin was active needs it placed explicitly.
	$checkout = get_post( wc_get_page_id( "checkout" ) );
	$anchor   = "<!-- /wp:woocommerce/checkout-contact-information-block -->";
	if ( $checkout && false === strpos( $checkout->post_content, "data-block-name=\"einvoice-matbao/invoice-request\"" ) && false !== strpos( $checkout->post_content, $anchor ) ) {
		wp_update_post( array( "ID" => $checkout->ID, "post_content" => str_replace( $anchor, $anchor . "\n\n<!-- wp:einvoice-matbao/invoice-request -->\n<div data-block-name=\"einvoice-matbao/invoice-request\" class=\"wp-block-einvoice-matbao-invoice-request\"></div>\n<!-- /wp:einvoice-matbao/invoice-request -->", str_replace( "<!-- wp:einvoice-matbao/invoice-request /-->", "", $checkout->post_content ) ) ) );
	}
	// Default Mat Bao tax map, the same one resetWorld sends: without it every 10% line is blocked. Rates are resolved by
	// name and class so reruns stay idempotent.
	$rate_id = function ( $name, $class ) use ( $wpdb ) {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_name = %s AND tax_rate_class = %s", $name, $class ) );
	};
	$map = array(
		"vat10" => array( $rate_id( "VAT 10", "" ) ),
		"vat8"  => array( $rate_id( "VAT 8", "vat-8" ) ),
		"vat5"  => array( $rate_id( "VAT 5", "vat-5" ) ),
		"kct"   => array( $rate_id( "KCT", "kct" ) ),
		"kkknt" => array( $rate_id( "KKKNT", "kkknt" ) ),
		"other" => array( $rate_id( "VAT 3,5", "other" ) ),
	);
	if ( in_array( 0, array_merge( ...array_values( $map ) ), true ) ) {
		throw new \RuntimeException( "tax rate missing for the default Mat Bao tax map" );
	}
	( new \LTTech\EinvoiceMatbao\Settings() )->save_tax_rate_map( $map );
	echo "product ", wc_get_product_id_by_sku( "E2E-SVC" ), "\n";
' 2>/dev/null

"${compose[@]}" exec -T -e EINV_E2E_MODE="$mode" -e EINV_DEMO_MST -e EINV_DEMO_USER -e EINV_DEMO_PASS \
	wordpress wp eval-file "$plugin/tests/e2e/wordpress/configure.php" 2>/dev/null
