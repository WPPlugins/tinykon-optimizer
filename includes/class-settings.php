<?php
/**
 * Settings → تاینی‌کن
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class TinyKon_Opt_Settings {

	const OPTION = 'tinykon_optimizer';
	const PAGE   = 'tinykon-optimizer';

	public static function defaults() {
		return array(
			'api_url'       => TINYKON_OPTIMIZER_DEFAULT_API,
			'api_key'       => '',
			'level'         => 'balanced',
			'auto'          => 1,
			'backup'        => 1,
			'resize'        => 0,
			'max_width'     => 2560,
			'max_height'    => 2560,
			'keep_metadata' => 0,
			'skip_sizes'    => array(),
			'convert_mode'  => 'off',
			'convert_format'=> 'webp',
			'serve_method'  => 'auto',
			'delete_old'    => 0,
		);
	}

	public static function get( $key = null ) {
		$opts = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		if ( defined( 'TINYKON_API_KEY' ) && TINYKON_API_KEY ) {
			$opts['api_key'] = TINYKON_API_KEY; // wp-config.php override.
		}
		return null === $key ? $opts : ( $opts[ $key ] ?? null );
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'wp_ajax_tinykon_test', array( __CLASS__, 'ajax_test' ) );
	}

	public static function menu() {
		add_options_page( 'تاینی‌کن', 'تاینی‌کن', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function register() {
		register_setting( self::PAGE, self::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$in  = (array) $in;
		$out = self::defaults();
		$out['api_url']       = esc_url_raw( untrailingslashit( trim( $in['api_url'] ?? '' ) ) ) ?: TINYKON_OPTIMIZER_DEFAULT_API;
		$out['api_key']       = sanitize_text_field( trim( $in['api_key'] ?? '' ) );
		$out['level']         = in_array( $in['level'] ?? '', array( 'light', 'balanced', 'strong' ), true ) ? $in['level'] : 'balanced';
		$out['auto']          = empty( $in['auto'] ) ? 0 : 1;
		$out['backup']        = empty( $in['backup'] ) ? 0 : 1;
		$out['resize']        = empty( $in['resize'] ) ? 0 : 1;
		$out['max_width']     = max( 320, absint( $in['max_width'] ?? 2560 ) );
		$out['max_height']    = max( 320, absint( $in['max_height'] ?? 2560 ) );
		$out['keep_metadata'] = empty( $in['keep_metadata'] ) ? 0 : 1;
		$out['skip_sizes']    = array_values( array_map( 'sanitize_key', (array) ( $in['skip_sizes'] ?? array() ) ) );
		$out['convert_mode']  = in_array( $in['convert_mode'] ?? '', array( 'off', 'alongside', 'replace' ), true ) ? $in['convert_mode'] : 'off';
		$out['convert_format']= in_array( $in['convert_format'] ?? '', array( 'webp', 'avif' ), true ) ? $in['convert_format'] : 'webp';
		$out['serve_method']  = in_array( $in['serve_method'] ?? '', array( 'auto', 'htaccess', 'picture' ), true ) ? $in['serve_method'] : 'auto';
		$out['delete_old']    = empty( $in['delete_old'] ) ? 0 : 1;
		return apply_filters( 'tinykon_opt_sanitize', $out, $in );
	}

	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) || self::get( 'api_key' ) ) {
			return;
		}
		// Only where it matters (Plugins list, Media Library, bulk page), never on unrelated screens.
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'upload', 'media_page_tinykon-bulk' ), true ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning is-dismissible"><p><strong>تاینی‌کن:</strong> برای شروع بهینه‌سازی تصاویر، <a href="%s">کلید API را وارد کنید</a>.</p></div>',
			esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) )
		);
	}

	public static function ajax_test() {
		check_ajax_referer( 'tinykon_admin' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی ندارید.' ), 403 );
		}
		$res = TinyKon_Opt_Client::usage();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	protected static function signup_url() {
		$api = self::get( 'api_url' );
		return TinyKon_Opt_Client::site_url( 'dashboard/' );
	}

	public static function render() {
		$o     = self::get();
		$name  = self::OPTION;
		$sizes = wp_get_registered_image_subsizes();
		wp_enqueue_style( 'tinykon-opt-admin' );
		wp_enqueue_script( 'tinykon-opt-admin' );
		?>
		<div class="wrap tkno-wrap">
			<h1>تاینی‌کن — بهینه‌سازی تصاویر</h1>
			<?php echo wp_kses_post( TinyKon_Opt_Account::card() ); ?>
			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<h2 class="title">اتصال به سرویس</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="tkno-key">کلید API</label></th>
						<td>
							<input id="tkno-key" type="text" class="regular-text code" dir="ltr" name="<?php echo esc_attr( $name ); ?>[api_key]" value="<?php echo esc_attr( $o['api_key'] ); ?>" placeholder="tkn_…" <?php disabled( defined( 'TINYKON_API_KEY' ) ); ?>>
							<button type="button" class="button" data-tkno-test>بررسی اتصال</button>
							<span class="tkno-test-result" data-tkno-test-result></span>
							<p class="description">کلید ندارید؟ <a href="<?php echo esc_url( self::signup_url() ); ?>" target="_blank" rel="noopener">رایگان بسازید</a>. (می‌توانید در wp-config.php ثابت <code>TINYKON_API_KEY</code> را تعریف کنید.)</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tkno-url">آدرس API</label></th>
						<td><input id="tkno-url" type="url" class="regular-text code" dir="ltr" name="<?php echo esc_attr( $name ); ?>[api_url]" value="<?php echo esc_attr( $o['api_url'] ); ?>"></td>
					</tr>
				</table>

				<h2 class="title">فشرده‌سازی</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">میزان فشرده‌سازی</th>
						<td>
							<?php foreach ( array( 'light' => 'کم (بیشترین کیفیت)', 'balanced' => 'متعادل (پیشنهادی)', 'strong' => 'زیاد (کمترین حجم)' ) as $v => $l ) : ?>
								<label style="margin-left:18px"><input type="radio" name="<?php echo esc_attr( $name ); ?>[level]" value="<?php echo esc_attr( $v ); ?>" <?php checked( $o['level'], $v ); ?>> <?php echo esc_html( $l ); ?></label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">بهینه‌سازی خودکار</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto]" value="1" <?php checked( $o['auto'], 1 ); ?>> تصاویر جدید پس از آپلود در پس‌زمینه سبک شوند</label></td>
					</tr>
					<tr>
						<th scope="row">پشتیبان</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[backup]" value="1" <?php checked( $o['backup'], 1 ); ?>> قبل از جایگزینی، نسخه اصلی همه اندازه‌ها نگه داشته شود (امکان بازگردانی)</label>
							<?php if ( TinyKon_Opt_Optimizer::backups_exposed() ) : ?>
								<div class="notice notice-warning inline"><p>
									<strong>پوشه پشتیبان از وب قابل دسترسی است.</strong>
									سرور شما (احتمالاً Nginx) قوانین ‎.htaccess را اجرا نمی‌کند. آدرس پوشه تصادفی است و جایی نمایش داده نمی‌شود، ولی برای اطمینان این قانون را به تنظیمات Nginx اضافه کنید یا پشتیبان را خاموش کنید:
								</p><p><code dir="ltr">location ^~ /wp-content/uploads/tinykon-optimizer/ { deny all; }</code></p></div>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">کوچک‌کردن تصویر اصلی</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[resize]" value="1" <?php checked( $o['resize'], 1 ); ?>> اگر بزرگ‌تر از</label>
							<input type="number" min="320" class="small-text" name="<?php echo esc_attr( $name ); ?>[max_width]" value="<?php echo esc_attr( $o['max_width'] ); ?>"> ×
							<input type="number" min="320" class="small-text" name="<?php echo esc_attr( $name ); ?>[max_height]" value="<?php echo esc_attr( $o['max_height'] ); ?>"> پیکسل بود، کوچک شود
						</td>
					</tr>
					<tr>
						<th scope="row">متادیتا</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[keep_metadata]" value="1" <?php checked( $o['keep_metadata'], 1 ); ?>> اطلاعات EXIF (دوربین، کپی‌رایت) حذف نشود</label></td>
					</tr>
					<tr>
						<th scope="row">اندازه‌هایی که بهینه نشوند</th>
						<td>
							<?php foreach ( $sizes as $size => $d ) : ?>
								<label style="display:inline-block;margin-left:16px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[skip_sizes][]" value="<?php echo esc_attr( $size ); ?>" <?php checked( in_array( $size, $o['skip_sizes'], true ) ); ?>> <?php echo esc_html( $size . ' (' . $d['width'] . '×' . $d['height'] . ')' ); ?></label>
							<?php endforeach; ?>
							<p class="description">هر اندازه یک درخواست از سهمیه ماهانه مصرف می‌کند.</p>
						</td>
					</tr>
					<?php do_action( 'tinykon_opt_settings_rows', $o, $name ); ?>
				</table>

				<h2 class="title">تبدیل فرمت (WebP / AVIF)</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">حالت تبدیل</th>
						<td>
							<fieldset>
								<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[convert_mode]" value="off" <?php checked( $o['convert_mode'], 'off' ); ?>> خاموش — فقط فشرده‌سازی در همان فرمت</label><br>
								<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[convert_mode]" value="alongside" <?php checked( $o['convert_mode'], 'alongside' ); ?>> <strong>ساخت نسخه کنار فایل اصلی (پیشنهادی)</strong> — مثلاً <code>photo.jpg.webp</code>؛ مرورگرهایی که پشتیبانی می‌کنند WebP/AVIF می‌گیرند و بقیه همان JPEG/PNG. بدون تغییر در محتوا.</label><br>
								<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[convert_mode]" value="replace" <?php checked( $o['convert_mode'], 'replace' ); ?>> جایگزینی کامل — فایل رسانه به <code>photo.webp</code> تبدیل و لینک‌های داخل نوشته‌ها/برگه‌ها (و Elementor) به‌روزرسانی می‌شود.</label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tkno-fmt">فرمت مقصد</label></th>
						<td>
							<select id="tkno-fmt" name="<?php echo esc_attr( $name ); ?>[convert_format]">
								<option value="webp" <?php selected( $o['convert_format'], 'webp' ); ?>>WebP — پشتیبانی همه مرورگرهای امروزی</option>
								<option value="avif" <?php selected( $o['convert_format'], 'avif' ); ?>>AVIF — حجم کمتر، نیازمند پشتیبانی سرور تاینی‌کن</option>
							</select>
							<?php if ( version_compare( get_bloginfo( 'version' ), '6.5', '<' ) ) : ?><p class="description">برای حالت جایگزینی با AVIF، وردپرس ۶٫۵ یا بالاتر لازم است.</p><?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">روش تحویل نسخه کنار فایل</th>
						<td>
							<?php $detected = TinyKon_Opt_Serve::server_supports_htaccess() ? 'Apache/LiteSpeed — ‎.htaccess' : 'تگ &lt;picture&gt;'; ?>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[serve_method]" value="auto" <?php checked( $o['serve_method'], 'auto' ); ?>> خودکار (این سرور: <?php echo $detected; // phpcs:ignore ?>)</label><br>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[serve_method]" value="htaccess" <?php checked( $o['serve_method'], 'htaccess' ); ?>> قوانین ‎.htaccess در پوشه uploads (بدون تغییر HTML، همان آدرس)</label><br>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[serve_method]" value="picture" <?php checked( $o['serve_method'], 'picture' ); ?>> تگ &lt;picture&gt; در HTML (برای Nginx)</label>
						</td>
					</tr>
					<tr>
						<th scope="row">فایل‌های قدیمی</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[delete_old]" value="1" <?php checked( $o['delete_old'], 1 ); ?>> در حالت جایگزینی کامل، فایل‌های JPEG/PNG قدیمی حذف شوند</label>
						<p class="description">خاموش (پیشنهادی): فایل قدیمی سر جایش می‌ماند تا لینک‌هایی که خارج از محتوای نوشته‌ها هستند نشکنند.</p></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<p><a class="button button-primary button-hero" href="<?php echo esc_url( admin_url( 'upload.php?page=tinykon-bulk' ) ); ?>">رفتن به بهینه‌سازی گروهی ←</a></p>
		</div>
		<?php
	}
}
