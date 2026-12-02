<?php
/**
 * Contact Form 7 integration for Musomo Quote.
 *
 * @package Musomo_Quote
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Musomo_Quote_CF7
 */
class Musomo_Quote_CF7 {

	/**
	 * Singleton instance.
	 *
	 * @var Musomo_Quote_CF7|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return Musomo_Quote_CF7
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Post meta key marking a CF7 form created/managed by Musomo Quote.
	 */
	const MANAGED_META_KEY = '_musomo_quote_managed';

	/**
	 * Constructor.
	 */
	private function __construct() {
		if ( ! musomo_quote_is_cf7_active() ) {
			return;
		}

		// Ensure musomo_product_image is a pure absolute URL in posted data / mail tags.
		add_filter( 'wpcf7_posted_data', array( $this, 'normalize_posted_product_image' ), 20 );
		add_filter( 'wpcf7_mail_tag_replaced', array( $this, 'replace_product_image_mail_tag' ), 20, 4 );

		add_action( 'admin_post_musomo_quote_sync_cf7_form', array( $this, 'handle_sync_cf7_form' ) );
		add_action( 'admin_notices', array( $this, 'render_builder_notices' ) );
	}

	/**
	 * Default title for the managed Ask a Quote CF7 form.
	 *
	 * @return string
	 */
	public static function managed_form_title() {
		return __( 'Ask a Quote', 'musomo-quote' );
	}

	/**
	 * CF7 Template builder page URL.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function builder_url( $args = array() ) {
		$url = admin_url( 'admin.php?page=musomo-quote-cf7-builder' );
		if ( ! empty( $args ) ) {
			$url = add_query_arg( $args, $url );
		}
		return $url;
	}

	/**
	 * Whether a CF7 form post is managed by Musomo Quote.
	 *
	 * @param int $form_id Form ID.
	 * @return bool
	 */
	public static function is_managed_form( $form_id ) {
		$form_id = absint( $form_id );
		if ( ! $form_id ) {
			return false;
		}

		$post = get_post( $form_id );
		if ( ! $post || 'wpcf7_contact_form' !== $post->post_type ) {
			return false;
		}

		if ( '1' === (string) get_post_meta( $form_id, self::MANAGED_META_KEY, true ) ) {
			return true;
		}

		$title = strtolower( trim( (string) get_the_title( $post ) ) );
		return 'ask a quote' === $title;
	}

	/**
	 * Build CF7 Mail property array from the current Musomo Quote builder config.
	 *
	 * @param array $existing Existing mail property (kept for sender/recipient on update).
	 * @return array
	 */
	public static function build_mail_property( $existing = array() ) {
		$config   = Musomo_Quote_CF7_Builder::get_config();
		$existing = is_array( $existing ) ? $existing : array();

		$subject = Musomo_Quote_CF7_Builder::generate_subject( $config );
		$body    = Musomo_Quote_CF7_Builder::generate_email_html( $config );
		$headers = Musomo_Quote_CF7_Builder::generate_reply_to_header( $config );

		$site_title = get_bloginfo( 'name' );
		if ( ! is_string( $site_title ) || '' === $site_title ) {
			$site_title = 'WordPress';
		}

		$sender = isset( $existing['sender'] ) && is_string( $existing['sender'] ) && '' !== trim( $existing['sender'] )
			? $existing['sender']
			: sprintf( '%s <wordpress@[_site_domain]>', $site_title );

		$recipient = isset( $existing['recipient'] ) && is_string( $existing['recipient'] ) && '' !== trim( $existing['recipient'] )
			? $existing['recipient']
			: '[_site_admin_email]';

		return array(
			'active'             => true,
			'subject'            => $subject,
			'sender'             => $sender,
			'recipient'          => $recipient,
			'body'               => $body,
			'additional_headers' => $headers,
			'attachments'        => isset( $existing['attachments'] ) ? $existing['attachments'] : '',
			'use_html'           => 1,
			'exclude_blank'      => ! empty( $existing['exclude_blank'] ) ? 1 : 0,
		);
	}

	/**
	 * Create a new managed Ask a Quote form, or update the existing managed one.
	 *
	 * Never modifies unrelated CF7 forms.
	 *
	 * @return array{ok:bool,action:string,form_id:int,message:string}
	 */
	public static function sync_ask_quote_form() {
		if ( ! musomo_quote_is_cf7_active() || ! class_exists( 'WPCF7_ContactForm' ) ) {
			return array(
				'ok'      => false,
				'action'  => 'error',
				'form_id' => 0,
				'message' => __( 'Contact Form 7 is not available.', 'musomo-quote' ),
			);
		}

		$config    = Musomo_Quote_CF7_Builder::get_config();
		$form_code = Musomo_Quote_CF7_Builder::generate_form_code( $config );
		$settings  = musomo_quote_get_settings();
		$linked_id = isset( $settings['cf7_form_id'] ) ? absint( $settings['cf7_form_id'] ) : 0;

		$target_id = 0;
		if ( $linked_id && self::is_managed_form( $linked_id ) ) {
			$target_id = $linked_id;
		}

		if ( $target_id ) {
			$contact_form = wpcf7_contact_form( $target_id );
			if ( ! $contact_form ) {
				return array(
					'ok'      => false,
					'action'  => 'error',
					'form_id' => $target_id,
					'message' => __( 'The linked Ask a Quote form could not be loaded.', 'musomo-quote' ),
				);
			}

			$existing_mail = $contact_form->prop( 'mail' );
			$contact_form->set_properties(
				array(
					'form' => $form_code,
					'mail' => self::build_mail_property( is_array( $existing_mail ) ? $existing_mail : array() ),
				)
			);

			$saved = $contact_form->save();
			if ( ! $saved ) {
				return array(
					'ok'      => false,
					'action'  => 'error',
					'form_id' => $target_id,
					'message' => __( 'Unable to update the Ask a Quote form in Contact Form 7.', 'musomo-quote' ),
				);
			}

			update_post_meta( $target_id, self::MANAGED_META_KEY, '1' );

			return array(
				'ok'      => true,
				'action'  => 'updated',
				'form_id' => $target_id,
				'message' => __( 'Ask a Quote form updated in Contact Form 7.', 'musomo-quote' ),
			);
		}

		if ( ! method_exists( 'WPCF7_ContactForm', 'get_template' ) ) {
			return array(
				'ok'      => false,
				'action'  => 'error',
				'form_id' => 0,
				'message' => __( 'This Contact Form 7 version cannot create forms automatically.', 'musomo-quote' ),
			);
		}

		$contact_form = WPCF7_ContactForm::get_template(
			array(
				'title' => self::managed_form_title(),
			)
		);

		$existing_mail = $contact_form->prop( 'mail' );
		$contact_form->set_properties(
			array(
				'form' => $form_code,
				'mail' => self::build_mail_property( is_array( $existing_mail ) ? $existing_mail : array() ),
			)
		);

		$form_id = (int) $contact_form->save();
		if ( $form_id <= 0 ) {
			return array(
				'ok'      => false,
				'action'  => 'error',
				'form_id' => 0,
				'message' => __( 'Unable to create the Ask a Quote form in Contact Form 7.', 'musomo-quote' ),
			);
		}

		update_post_meta( $form_id, self::MANAGED_META_KEY, '1' );

		$settings['cf7_form_id'] = $form_id;
		update_option( 'musomo_quote_settings', $settings );

		return array(
			'ok'      => true,
			'action'  => 'created',
			'form_id' => $form_id,
			'message' => __( 'Ask a Quote form created in Contact Form 7 and linked to Musomo Quote.', 'musomo-quote' ),
		);
	}

	/**
	 * Handle Create/Update Ask a Quote form admin action.
	 */
	public function handle_sync_cf7_form() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission for this operation.', 'musomo-quote' ), 403 );
		}

		check_admin_referer( 'musomo_quote_sync_cf7_form', '_wpnonce' );

		$result = self::sync_ask_quote_form();
		$notice = ! empty( $result['ok'] ) ? 'cf7_sync_ok' : 'cf7_sync_error';

		wp_safe_redirect(
			self::builder_url(
				array(
					'mq_notice' => $notice,
					'mq_msg'    => rawurlencode( isset( $result['message'] ) ? (string) $result['message'] : '' ),
				)
			)
		);
		exit;
	}

	/**
	 * Notices for the CF7 Template builder page.
	 */
	public function render_builder_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'musomo-quote-cf7-builder' !== $page ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['mq_notice'] ) ? sanitize_key( wp_unslash( $_GET['mq_notice'] ) ) : '';
		if ( ! in_array( $notice, array( 'cf7_sync_ok', 'cf7_sync_error' ), true ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$mq_msg_raw = isset( $_GET['mq_msg'] ) ? rawurldecode( wp_unslash( $_GET['mq_msg'] ) ) : '';
		$msg        = sanitize_text_field( $mq_msg_raw );

		if ( '' === $msg ) {
			$msg = ( 'cf7_sync_ok' === $notice )
				? __( 'Ask a Quote form synced with Contact Form 7.', 'musomo-quote' )
				: __( 'Unable to sync the Ask a Quote form.', 'musomo-quote' );
		}

		$class = ( 'cf7_sync_ok' === $notice ) ? 'success' : 'error';
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $msg )
		);
	}

	/**
	 * Whether a CF7 form is linked to Musomo Quote.
	 *
	 * @param mixed $contact_form Form object or ID.
	 * @return bool
	 */
	private function is_linked_form( $contact_form ) {
		$id = 0;
		if ( is_object( $contact_form ) && method_exists( $contact_form, 'id' ) ) {
			$id = (int) $contact_form->id();
		} elseif ( is_numeric( $contact_form ) ) {
			$id = absint( $contact_form );
		}

		if ( ! $id ) {
			return false;
		}

		$linked = musomo_quote_get_linked_cf7_form_ids();
		return in_array( $id, $linked, true );
	}

	/**
	 * Extract a scalar string from CF7 posted value.
	 *
	 * @param mixed $value Posted value.
	 * @return string
	 */
	private function posted_scalar( $value ) {
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Resolve absolute product image URL from posted product ID (server-side source of truth).
	 *
	 * @param array $posted_data Posted data.
	 * @return string
	 */
	private function resolve_image_url_from_posted_data( $posted_data ) {
		$posted_data = is_array( $posted_data ) ? $posted_data : array();

		$product_id = absint( $this->posted_scalar( isset( $posted_data['musomo_product_id'] ) ? $posted_data['musomo_product_id'] : '' ) );
		if ( $product_id && musomo_quote_is_woocommerce_active() ) {
			$url = musomo_quote_get_product_image_url( $product_id );
			if ( $url ) {
				return $url;
			}
		}

		// Fallback: clean client-provided URL if already absolute http(s).
		$client = $this->posted_scalar( isset( $posted_data['musomo_product_image'] ) ? $posted_data['musomo_product_image'] : '' );
		return musomo_quote_normalize_image_url( $client );
	}

	/**
	 * Force musomo_product_image to a pure absolute URL for linked forms only.
	 *
	 * @param array $posted_data Posted data.
	 * @return array
	 */
	public function normalize_posted_product_image( $posted_data ) {
		if ( ! is_array( $posted_data ) ) {
			return $posted_data;
		}

		$submission = class_exists( 'WPCF7_Submission' ) ? WPCF7_Submission::get_instance() : null;
		if ( ! $submission || ! method_exists( $submission, 'get_contact_form' ) ) {
			return $posted_data;
		}

		if ( ! $this->is_linked_form( $submission->get_contact_form() ) ) {
			return $posted_data;
		}

		$posted_data['musomo_product_image'] = $this->resolve_image_url_from_posted_data( $posted_data );
		return $posted_data;
	}

	/**
	 * Ensure [musomo_product_image] mail-tag outputs only a clean absolute URL.
	 *
	 * @param string          $replaced  Replaced string.
	 * @param mixed           $submitted Submitted value.
	 * @param bool            $html      Whether HTML mail.
	 * @param WPCF7_MailTag   $mail_tag  Mail tag.
	 * @return string
	 */
	public function replace_product_image_mail_tag( $replaced, $submitted, $html, $mail_tag ) {
		if ( ! is_object( $mail_tag ) || ! method_exists( $mail_tag, 'field_name' ) ) {
			return $replaced;
		}

		if ( 'musomo_product_image' !== $mail_tag->field_name() ) {
			return $replaced;
		}

		$submission = class_exists( 'WPCF7_Submission' ) ? WPCF7_Submission::get_instance() : null;
		if ( ! $submission || ! method_exists( $submission, 'get_contact_form' ) ) {
			return musomo_quote_normalize_image_url( $this->posted_scalar( $submitted ) );
		}

		if ( ! $this->is_linked_form( $submission->get_contact_form() ) ) {
			return $replaced;
		}

		$posted = method_exists( $submission, 'get_posted_data' ) ? $submission->get_posted_data() : array();
		$url    = $this->resolve_image_url_from_posted_data( is_array( $posted ) ? $posted : array() );

		if ( ! $url ) {
			$url = musomo_quote_normalize_image_url( $this->posted_scalar( $submitted ) );
		}

		// Pure URL only — never HTML. CF7 may esc_html afterward; safe for https URLs.
		return $url;
	}

	/**
	 * List published CF7 forms as id => title.
	 *
	 * @return array<int,string>
	 */
	public static function get_forms() {
		if ( ! musomo_quote_is_cf7_active() ) {
			return array();
		}

		$args = array(
			'post_type'              => 'wpcf7_contact_form',
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'orderby'                => 'title',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		// Polylang may otherwise limit results to the current admin language.
		if ( function_exists( 'pll_current_language' ) ) {
			$args['lang'] = '';
		}

		$posts = get_posts( $args );

		$forms = array();

		foreach ( $posts as $post ) {
			$forms[ (int) $post->ID ] = get_the_title( $post );
		}

		return $forms;
	}

	/**
	 * Get CF7 form title by ID.
	 *
	 * @param int $form_id Form post ID.
	 * @return string
	 */
	public static function get_form_title( $form_id ) {
		$form_id = absint( $form_id );

		if ( ! $form_id || ! musomo_quote_is_cf7_active() ) {
			return '';
		}

		$post = get_post( $form_id );

		if ( ! $post || 'wpcf7_contact_form' !== $post->post_type ) {
			return '';
		}

		$title = get_the_title( $post );
		return is_string( $title ) ? $title : '';
	}

	/**
	 * Selected form ID for the current language (fallback: global).
	 *
	 * @return int
	 */
	public static function get_selected_form_id() {
		$candidates = array();

		if ( class_exists( 'Musomo_Quote_I18n' ) ) {
			$lang = Musomo_Quote_I18n::get_current_language();
			if ( $lang ) {
				$translations = Musomo_Quote_I18n::get_stored_translations();
				if ( ! empty( $translations[ $lang ]['cf7_form_id'] ) ) {
					$candidates[] = absint( $translations[ $lang ]['cf7_form_id'] );
				}
			}
			$candidates[] = Musomo_Quote_I18n::get_global_cf7_form_id();
		} else {
			$settings     = musomo_quote_get_settings();
			$candidates[] = isset( $settings['cf7_form_id'] ) ? absint( $settings['cf7_form_id'] ) : 0;
		}

		if ( ! musomo_quote_is_cf7_active() ) {
			return 0;
		}

		foreach ( $candidates as $form_id ) {
			$form_id = absint( $form_id );
			if ( ! $form_id ) {
				continue;
			}
			$post = get_post( $form_id );
			if ( $post && 'wpcf7_contact_form' === $post->post_type && 'publish' === $post->post_status ) {
				return $form_id;
			}
		}

		return 0;
	}

	/**
	 * Global (fallback) CF7 form ID from settings.
	 *
	 * @return int
	 */
	public static function get_global_form_id() {
		if ( class_exists( 'Musomo_Quote_I18n' ) ) {
			$form_id = Musomo_Quote_I18n::get_global_cf7_form_id();
		} else {
			$settings = musomo_quote_get_settings();
			$form_id  = isset( $settings['cf7_form_id'] ) ? absint( $settings['cf7_form_id'] ) : 0;
		}

		return $form_id;
	}

	/**
	 * Render selected CF7 form HTML via official CF7 API.
	 *
	 * @param int $form_id Optional form ID override.
	 */
	public static function render_form( $form_id = 0 ) {
		$form_id = $form_id ? absint( $form_id ) : self::get_selected_form_id();

		if ( ! $form_id || ! musomo_quote_is_cf7_active() ) {
			echo '<p class="musomo-quote-form-missing">';
			echo esc_html( musomo_quote_get_text( 'form_not_configured_text' ) );
			echo '</p>';
			return;
		}

		if ( function_exists( 'wpcf7_contact_form' ) ) {
			$contact_form = wpcf7_contact_form( $form_id );
			if ( $contact_form ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CF7 returns form HTML.
				echo $contact_form->form_html();
				return;
			}
		}

		// Fallback shortcode if API unavailable.
		echo do_shortcode( sprintf( '[contact-form-7 id="%d"]', $form_id ) );
	}

	/**
	 * Ensure CF7 assets load when the form is only printed in the footer modal.
	 */
	public static function enqueue_assets() {
		if ( ! musomo_quote_is_cf7_active() ) {
			return;
		}

		// Load if any linked form exists (current language or global / overrides).
		$linked = musomo_quote_get_linked_cf7_form_ids();
		if ( empty( $linked ) && ! self::get_selected_form_id() ) {
			return;
		}

		if ( function_exists( 'wpcf7_enqueue_scripts' ) ) {
			wpcf7_enqueue_scripts();
		}

		if ( function_exists( 'wpcf7_enqueue_styles' ) ) {
			wpcf7_enqueue_styles();
		}
	}
}
