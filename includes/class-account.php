<?php
/**
 * Account box (free allowance, wallet, price) + request/cost estimate for the bulk run.
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class TinyKon_Opt_Account {

	public static function card( $force = false ) {
		$nf = 'number_format_i18n';
		if ( ! TinyKon_Opt_Settings::get( 'api_key' ) ) {
			return '<div class="tkno-account"><div class="tkno-account-main"><strong>هنوز کلید API ندارید.</strong><p>یک حساب رایگان بسازید؛ هر ماه سهمیه رایگان دارید.</p></div><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( TinyKon_Opt_Client::site_url( 'dashboard/' ) ) . '">ساخت حساب و کلید رایگان</a></div>';
		}
		$u = TinyKon_Opt_Client::usage_cached( $force );
		if ( is_wp_error( $u ) ) {
			return '<div class="tkno-account is-error"><div class="tkno-account-main"><strong>اتصال برقرار نشد:</strong> ' . esc_html( $u->get_error_message() ) . '</div></div>';
		}
		$html = '<div class="tkno-account">';
		if ( ! empty( $u['unlimited'] ) ) {
			$html .= '<div class="tkno-account-main"><span>سهمیه</span><strong>نامحدود</strong></div>';
		} else {
			$limit = max( 0, (int) $u['monthly_limit'] );
			$used  = (int) ( $u['free_used'] ?? $u['used'] );
			$pct   = $limit ? min( 100, round( $used / $limit * 100 ) ) : 100;
			$html .= '<div class="tkno-account-main"><span>سهمیه رایگان این ماه</span><strong>' . esc_html( $nf( $used ) . ' از ' . $nf( $limit ) ) . '</strong><span class="tkno-meter"><span style="width:' . (int) $pct . '%"></span></span></div>';
		}
		if ( isset( $u['wallet_balance'] ) ) {
			$html .= '<div><span>کیف پول</span><strong>' . esc_html( $nf( $u['wallet_balance'] ) ) . ' <small>تومان</small></strong></div>';
			if ( ! empty( $u['price_per_image'] ) ) {
				$html .= '<div><span>هر تصویر بعد از سهمیه</span><strong>' . esc_html( $nf( $u['price_per_image'] ) ) . ' <small>تومان</small></strong></div>';
			}
			$html .= '<a class="button" target="_blank" rel="noopener" href="' . esc_url( TinyKon_Opt_Client::site_url( 'dashboard/' ) ) . '">شارژ کیف پول ↗</a>';
		}
		return $html . '</div>';
	}

	/** Number of API requests a run over $ids would make (one per size, ×2 in "alongside" mode). */
	public static function requests_for( array $ids ) {
		$skip  = (array) TinyKon_Opt_Settings::get( 'skip_sizes' );
		$total = 0;
		foreach ( $ids as $id ) {
			$meta  = wp_get_attachment_metadata( $id );
			$count = 1;
			if ( is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
				$files = array();
				foreach ( $meta['sizes'] as $name => $s ) {
					if ( ! in_array( $name, $skip, true ) && ! empty( $s['file'] ) ) {
						$files[ $s['file'] ] = true;
					}
				}
				$count += count( $files );
			}
			if ( 'alongside' === TinyKon_Opt_Optimizer::convert_mode( $id ) ) {
				$count *= 2;
			}
			$total += $count;
		}
		return $total;
	}

	/** Human estimate shown before a bulk run. */
	public static function estimate( array $ids ) {
		$req = self::requests_for( $ids );
		$u   = TinyKon_Opt_Settings::get( 'api_key' ) ? TinyKon_Opt_Client::usage_cached() : null;
		$out = array(
			'requests' => $req,
			'free'     => null,
			'paid'     => 0,
			'cost'     => 0,
			'balance'  => null,
		);
		if ( is_array( $u ) && empty( $u['unlimited'] ) ) {
			$out['free']    = (int) ( $u['free_remaining'] ?? max( 0, $u['monthly_limit'] - $u['used'] ) );
			$out['paid']    = max( 0, $req - $out['free'] );
			$out['cost']    = $out['paid'] * (int) ( $u['price_per_image'] ?? 0 );
			$out['balance'] = isset( $u['wallet_balance'] ) ? (int) $u['wallet_balance'] : null;
		}
		return $out;
	}
}
