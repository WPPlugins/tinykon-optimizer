<?php
/**
 * Media → بهینه‌سازی گروهی
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class TinyKon_Opt_Bulk {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_ajax_tinykon_bulk_ids', array( __CLASS__, 'ajax_ids' ) );
	}

	public static function menu() {
		add_media_page( 'بهینه‌سازی گروهی تاینی‌کن', 'بهینه‌سازی گروهی', 'upload_files', 'tinykon-bulk', array( __CLASS__, 'render' ) );
	}

	public static function ajax_ids() {
		check_ajax_referer( 'tinykon_admin' );
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی ندارید.' ), 403 );
		}
		// Users who cannot edit others' media only get their own uploads.
		$author = current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id();
		$ids    = TinyKon_Opt_Optimizer::pending_ids( ! empty( $_POST['all'] ), 5000, $author );
		$ids    = array_values( array_filter( $ids, function ( $id ) { return current_user_can( 'edit_post', $id ); } ) );
		wp_send_json_success( array( 'ids' => $ids ) );
	}

	public static function render() {
		$total   = TinyKon_Opt_Optimizer::count_images();
		$pending = count( TinyKon_Opt_Optimizer::pending_ids() );
		$stats   = TinyKon_Opt_Optimizer::stats();
		$est     = TinyKon_Opt_Account::estimate( TinyKon_Opt_Optimizer::pending_ids() );
		$saved   = max( 0, $stats['in'] - $stats['out'] );
		$pct     = $stats['in'] ? round( $saved / $stats['in'] * 100, 1 ) : 0;
		?>
		<div class="wrap tkno-wrap">
			<h1>بهینه‌سازی گروهی تصاویر</h1>

			<?php if ( ! TinyKon_Opt_Settings::get( 'api_key' ) ) : ?>
				<div class="notice notice-warning inline"><p>ابتدا <a href="<?php echo esc_url( admin_url( 'options-general.php?page=tinykon-optimizer' ) ); ?>">کلید API را وارد کنید</a>.</p></div>
			<?php endif; ?>

			<?php echo wp_kses_post( TinyKon_Opt_Account::card( true ) ); ?>

			<div class="tkno-cards">
				<div class="tkno-card"><span>تصاویر کتابخانه</span><strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong></div>
				<div class="tkno-card"><span>در انتظار بهینه‌سازی</span><strong data-tkno-pending><?php echo esc_html( number_format_i18n( $pending ) ); ?></strong></div>
				<div class="tkno-card"><span>صرفه‌جویی تا الان</span><strong data-tkno-saved><?php echo esc_html( size_format( $saved, 1 ) ?: '0 B' ); ?></strong><em><?php echo esc_html( number_format_i18n( $pct, 1 ) ); ?>٪</em></div>
				<div class="tkno-card"><span>هزینه از کیف پول تا الان</span><strong data-tkno-cost><?php echo esc_html( number_format_i18n( $stats['cost'] ) ); ?></strong><em>تومان</em></div>
			</div>

			<div class="tkno-panel">
				<p>تمام تصاویر کتابخانه رسانه و همه اندازه‌های بندانگشتی آن‌ها به سرور تاینی‌کن فرستاده، فشرده و جایگزین می‌شوند. <?php echo TinyKon_Opt_Settings::get( 'backup' ) ? 'نسخه اصلی هر فایل نگه داشته می‌شود و قابل بازگردانی است.' : '<strong>پشتیبان‌گیری خاموش است؛ فایل‌های اصلی بازنویسی می‌شوند.</strong>'; ?></p>
				<?php
				$mode = TinyKon_Opt_Optimizer::convert_mode();
				$fmt  = strtoupper( TinyKon_Opt_Optimizer::target_format() );
				if ( 'alongside' === $mode ) {
					echo '<p><strong>تبدیل فرمت روشن است:</strong> برای هر فایل یک نسخه ' . esc_html( $fmt ) . ' هم ساخته می‌شود (هر اندازه ۲ درخواست از سهمیه). تحویل: ' . ( 'htaccess' === TinyKon_Opt_Serve::method() ? 'قوانین ‎.htaccess' : 'تگ &lt;picture&gt;' ) . '.</p>';
				} elseif ( 'replace' === $mode ) {
					echo '<p><strong>جایگزینی کامل با ' . esc_html( $fmt ) . ':</strong> فایل‌های رسانه به ' . esc_html( $fmt ) . ' تبدیل و لینک‌های داخل محتوا به‌روزرسانی می‌شوند.</p>';
				}
				do_action( 'tinykon_opt_bulk_notes' );
				if ( $pending && $est['requests'] ) {
					echo '<p class="tkno-estimate">' . esc_html( sprintf( 'تخمین: حدود %s درخواست برای %s تصویر در انتظار (هر اندازه یک درخواست).', number_format_i18n( $est['requests'] ), number_format_i18n( $pending ) ) );
					if ( null !== $est['free'] ) {
						echo ' ' . esc_html( sprintf( '%s درخواست از سهمیه رایگان باقی مانده است.', number_format_i18n( $est['free'] ) ) );
						if ( $est['paid'] > 0 && $est['cost'] > 0 ) {
							echo ' <strong>' . esc_html( sprintf( 'حدود %s درخواست از کیف پول پرداخت می‌شود (≈ %s تومان).', number_format_i18n( $est['paid'] ), number_format_i18n( $est['cost'] ) ) ) . '</strong>';
							if ( null !== $est['balance'] && $est['balance'] < $est['cost'] ) {
								echo ' <span class="tkno-warn">موجودی فعلی (' . esc_html( number_format_i18n( $est['balance'] ) ) . ' تومان) کافی نیست؛ وقتی تمام شود کار متوقف می‌شود و بعد از شارژ می‌توانید ادامه دهید.</span>';
							}
						} elseif ( $est['paid'] > 0 ) {
							echo ' <span class="tkno-warn">' . esc_html( sprintf( 'حدود %s درخواست بیشتر از سهمیه این ماه است؛ بقیه ماه بعد انجام می‌شود.', number_format_i18n( $est['paid'] ) ) ) . '</span>';
						}
					}
					echo '</p>';
				}
				?>
				<p>
					<button type="button" class="button button-primary button-hero" data-tkno-bulk-start <?php disabled( ! TinyKon_Opt_Settings::get( 'api_key' ) ); ?>>شروع بهینه‌سازی</button>
					<button type="button" class="button button-hero" data-tkno-bulk-pause hidden>توقف</button>
					<label style="margin-right:14px"><input type="checkbox" data-tkno-bulk-all> شامل تصاویری که قبلاً بهینه شده‌اند (دوباره از نسخه اصلی)</label>
				</p>
				<div class="tkno-progress" hidden data-tkno-progress>
					<div class="tkno-progress-bar"><span data-tkno-bar></span></div>
					<div class="tkno-progress-text" data-tkno-progress-text></div>
				</div>
				<div class="notice notice-error inline" hidden data-tkno-bulk-error><p></p></div>
			</div>

			<table class="widefat striped tkno-log" hidden data-tkno-log>
				<thead><tr><th style="width:60px"></th><th>فایل</th><th>اندازه‌ها</th><th>قبل</th><th>بعد</th><th>کاهش</th><th>هزینه</th></tr></thead>
				<tbody></tbody>
			</table>
		</div>
		<?php
	}
}
