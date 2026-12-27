<?php
/**
 * Shortcodes for living Accessibility Statement and accessible Barrier Feedback form.
 *
 * Styles load lazily ONLY when a shortcode actually renders. Zero JS injected on
 * the public frontend.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Shortcodes {

	/**
	 * Runtime status message for feedback form submissions.
	 *
	 * @var array|null
	 */
	private static $feedback_status = null;

	/**
	 * Register shortcodes and POST handler.
	 */
	public static function init() {
		add_shortcode( 'barrierlens_statement', array( __CLASS__, 'render_statement_shortcode' ) );
		add_shortcode( 'barrierlens_feedback', array( __CLASS__, 'render_feedback_shortcode' ) );
		add_action( 'init', array( __CLASS__, 'handle_feedback_submission' ) );
	}

	/**
	 * Enqueue minimal public CSS only when shortcode runs.
	 */
	private static function enqueue_css() {
		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style(
				'barrierlens-shortcodes',
				BARRIERLENS_URL . 'assets/css/shortcodes.css',
				array(),
				BARRIERLENS_VERSION
			);
		}
	}

	/**
	 * [barrierlens_statement lang="en|de|fr|es|nl|it"]
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_statement_shortcode( $atts ) {
		self::enqueue_css();
		$atts = shortcode_atts(
			array( 'lang' => '' ),
			is_array( $atts ) ? $atts : array(),
			'barrierlens_statement'
		);
		return BarrierLens_Statement::render( sanitize_key( (string) $atts['lang'] ) );
	}

	/**
	 * [barrierlens_feedback] (Solo+)
	 *
	 * @return string
	 */
	public static function render_feedback_shortcode() {
		if ( ! BarrierLens_License::can_use( 'feedback_form' ) ) {
			if ( current_user_can( 'manage_options' ) ) {
				return '<p class="barrierlens-feedback-admin-note">' . esc_html__( 'BarrierLens Feedback Form requires a Solo, Studio, or Agency license. Visitors do not see this notice.', 'barrierlens' ) . '</p>';
			}
			return '';
		}

		self::enqueue_css();

		$status_html = '';
		if ( is_array( self::$feedback_status ) ) {
			$cls         = ! empty( self::$feedback_status['ok'] ) ? 'barrierlens-alert-success' : 'barrierlens-alert-error';
			$role        = ! empty( self::$feedback_status['ok'] ) ? 'status' : 'alert';
			$status_html = '<div class="' . esc_attr( $cls ) . '" role="' . esc_attr( $role ) . '" aria-live="polite">' . esc_html( (string) self::$feedback_status['message'] ) . '</div>';
		} elseif ( isset( $_GET['bl_feedback'] ) && 'sent' === sanitize_key( wp_unslash( $_GET['bl_feedback'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$status_html = '<div class="barrierlens-alert-success" role="status" aria-live="polite">' . esc_html__( 'Thank you. Your accessibility barrier report has been recorded.', 'barrierlens' ) . '</div>';
		}

		$current_url = ( is_ssl() ? 'https://' : 'http://' )
			. ( isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '' )
			. ( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' );
		if ( '' === $current_url || false === wp_parse_url( $current_url, PHP_URL_HOST ) ) {
			$current_url = home_url( '/' );
		}

		$uid = 'blfb-' . wp_rand( 1000, 9999 );

		ob_start();
		?>
		<section class="barrierlens-feedback-section" aria-labelledby="<?php echo esc_attr( $uid ); ?>-heading">
			<h2 id="<?php echo esc_attr( $uid ); ?>-heading"><?php esc_html_e( 'Report an Accessibility Barrier', 'barrierlens' ); ?></h2>
			<p id="<?php echo esc_attr( $uid ); ?>-intro"><?php esc_html_e( 'Let us know if you experienced difficulty accessing any page, form, or document on this website. Fields marked * are required.', 'barrierlens' ); ?></p>
			<?php echo $status_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<form method="post" class="barrierlens-feedback-form" aria-describedby="<?php echo esc_attr( $uid ); ?>-intro" novalidate="novalidate">
				<?php wp_nonce_field( 'barrierlens_feedback_submit', 'barrierlens_feedback_nonce' ); ?>
				<input type="hidden" name="barrierlens_feedback_submit" value="1" />

				<div class="barrierlens-hp" aria-hidden="true">
					<label for="<?php echo esc_attr( $uid ); ?>-website"><?php esc_html_e( 'Leave this field blank', 'barrierlens' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $uid ); ?>-website" name="barrierlens_website_hp" tabindex="-1" autocomplete="off" value="" />
				</div>

				<div class="barrierlens-field">
					<label for="<?php echo esc_attr( $uid ); ?>-url"><?php esc_html_e( 'Page or Document URL', 'barrierlens' ); ?></label>
					<input type="url" id="<?php echo esc_attr( $uid ); ?>-url" name="barrierlens_page_url" value="<?php echo esc_attr( $current_url ); ?>" />
				</div>

				<div class="barrierlens-field">
					<label for="<?php echo esc_attr( $uid ); ?>-name"><?php esc_html_e( 'Your Name (optional)', 'barrierlens' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $uid ); ?>-name" name="barrierlens_reporter_name" autocomplete="name" />
				</div>

				<div class="barrierlens-field">
					<label for="<?php echo esc_attr( $uid ); ?>-email"><?php esc_html_e( 'Your Email (optional, for a reply)', 'barrierlens' ); ?></label>
					<input type="email" id="<?php echo esc_attr( $uid ); ?>-email" name="barrierlens_reporter_email" autocomplete="email" />
				</div>

				<div class="barrierlens-field">
					<label for="<?php echo esc_attr( $uid ); ?>-at"><?php esc_html_e( 'Browser or Assistive Technology (optional)', 'barrierlens' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $uid ); ?>-at" name="barrierlens_assistive_tech" placeholder="e.g. NVDA + Firefox, VoiceOver + Safari, keyboard only" />
				</div>

				<div class="barrierlens-field">
					<label for="<?php echo esc_attr( $uid ); ?>-desc"><?php esc_html_e( 'Describe the barrier you encountered *', 'barrierlens' ); ?></label>
					<textarea id="<?php echo esc_attr( $uid ); ?>-desc" name="barrierlens_description" rows="5" required="required" aria-required="true"></textarea>
				</div>

				<button type="submit" class="barrierlens-feedback-btn"><?php esc_html_e( 'Send Accessibility Report', 'barrierlens' ); ?></button>
			</form>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Handle accessible barrier feedback POST submissions securely.
	 */
	public static function handle_feedback_submission() {
		if ( ! isset( $_POST['barrierlens_feedback_submit'] ) ) {
			return;
		}
		if ( ! BarrierLens_License::can_use( 'feedback_form' ) ) {
			self::$feedback_status = array(
				'ok'      => false,
				'message' => __( 'Feedback submissions are not enabled on this plan.', 'barrierlens' ),
			);
			return;
		}

		$nonce = isset( $_POST['barrierlens_feedback_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['barrierlens_feedback_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'barrierlens_feedback_submit' ) ) {
			self::$feedback_status = array(
				'ok'      => false,
				'message' => __( 'Security check failed. Please reload the page and try again.', 'barrierlens' ),
			);
			return;
		}

		// Honeypot check: silently accept bots without storing or emailing.
		$honeypot = isset( $_POST['barrierlens_website_hp'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['barrierlens_website_hp'] ) ) ) : '';
		if ( '' !== $honeypot ) {
			self::$feedback_status = array(
				'ok'      => true,
				'message' => __( 'Thank you. Your accessibility barrier report has been recorded.', 'barrierlens' ),
			);
			return;
		}

		// Salted SHA-256 IP rate limit (max 5 submissions per 15 min, zero raw IP storage).
		$raw_ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$salt      = function_exists( 'wp_salt' ) ? wp_salt( 'nonce' ) : 'barrierlens';
		$rate_key  = 'barrierlens_fb_rl_' . substr( hash( 'sha256', $raw_ip . '|' . $salt ), 0, 24 );
		$hits      = (int) get_transient( $rate_key );
		if ( $hits >= 5 ) {
			self::$feedback_status = array(
				'ok'      => false,
				'message' => __( 'Too many submissions in a short period. Please wait a few minutes before trying again.', 'barrierlens' ),
			);
			return;
		}

		$description = isset( $_POST['barrierlens_description'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['barrierlens_description'] ) ) ) : '';
		if ( strlen( $description ) < 5 ) {
			self::$feedback_status = array(
				'ok'      => false,
				'message' => __( 'Please describe the accessibility barrier (at least 5 characters).', 'barrierlens' ),
			);
			return;
		}

		$page_url       = isset( $_POST['barrierlens_page_url'] ) ? esc_url_raw( wp_unslash( $_POST['barrierlens_page_url'] ) ) : '';
		$reporter_name  = isset( $_POST['barrierlens_reporter_name'] ) ? sanitize_text_field( wp_unslash( $_POST['barrierlens_reporter_name'] ) ) : '';
		$reporter_email = isset( $_POST['barrierlens_reporter_email'] ) ? sanitize_email( wp_unslash( $_POST['barrierlens_reporter_email'] ) ) : '';
		$assistive_tech = isset( $_POST['barrierlens_assistive_tech'] ) ? sanitize_text_field( wp_unslash( $_POST['barrierlens_assistive_tech'] ) ) : '';

		$id = BarrierLens_DB::insert_feedback(
			array(
				'page_url'       => $page_url,
				'reporter_name'  => $reporter_name,
				'reporter_email' => $reporter_email,
				'assistive_tech' => $assistive_tech,
				'description'    => $description,
			)
		);

		set_transient( $rate_key, $hits + 1, 900 );

		// Notify site admin / statement contact email.
		$stmt   = BarrierLens_Statement::get_settings();
		$to     = ! empty( $stmt['contact_email'] ) && is_email( $stmt['contact_email'] )
			? $stmt['contact_email']
			: get_option( 'admin_email' );
		if ( is_email( $to ) ) {
			$subject = sprintf( '[BarrierLens] New Accessibility Barrier Report #%d', $id );
			$body    = implode(
				"\n",
				array(
					'A visitor submitted an accessibility barrier report:',
					'',
					'Page URL: ' . $page_url,
					'Name: ' . $reporter_name,
					'Email: ' . $reporter_email,
					'Assistive Tech: ' . $assistive_tech,
					'',
					'Description:',
					$description,
				)
			);
			wp_mail( $to, $subject, $body );
		}

		self::$feedback_status = array(
			'ok'      => true,
			'message' => __( 'Thank you. Your accessibility barrier report has been recorded.', 'barrierlens' ),
		);
	}
}
