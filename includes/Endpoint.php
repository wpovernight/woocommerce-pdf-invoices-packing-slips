<?php
namespace WPO\IPS;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\Endpoint' ) ) :

class Endpoint {

	public string $action_suffix      = '_wpo_wcpdf';
	public array $events              = array( 'generate', 'printed' );
	public array $actions;

	protected static ?self $_instance = null;

	/**
	 * Singleton instance accessor.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Constructor.
	 *
	 */
	public function __construct() {
		if ( $this->pretty_links_enabled() ) {
			add_action( 'init', array( $this, 'add_endpoint' ) );
			add_action( 'query_vars', array( $this, 'add_query_vars' ) );
			add_action( 'parse_request', array( $this, 'handle_document_requests' ) );
		}

		$this->actions = $this->get_actions();
	}

	/**
	 * Get the list of actions with suffixes.
	 *
	 * @return array
	 */
	public function get_actions(): array {
		$actions = [];
		foreach ( $this->events as $event ) {
			$actions[ $event ] = $event . $this->action_suffix;
		}
		return $actions;
	}

	/**
	 * Check if pretty document links is enabled.
	 *
	 * Pretty document links require pretty permalinks to not be set to "Plain" (empty string).
	 *
	 * @return bool
	 */
	public function pretty_links_enabled(): bool {
		$debug_settings = get_option( 'wpo_wcpdf_settings_debug', array() );

		return ! empty( $debug_settings['pretty_document_links'] ) && ! empty( get_option( 'permalink_structure' ) );
	}

	/**
	 * Get the identifier for the pretty document links.
	 *
	 * @return string
	 */
	public function get_identifier(): string {
		return (string) apply_filters(
			'wpo_wcpdf_pretty_document_link_identifier',
			'wcpdf'
		);
	}

	/**
	 * Add the rewrite rule for the pretty document links.
	 *
	 * @return void
	 */
	public function add_endpoint(): void {
		add_rewrite_rule(
			'^' . $this->get_identifier() . '/([^/]*)/([^/]*)/([^/]*)/([^/]*)?',
			'index.php?action=' . $this->actions['generate'] . '&document_type=$matches[1]&order_ids=$matches[2]&access_key=$matches[3]&output=$matches[4]',
			'top'
		);
	}
	
	/**
	 * Add the query vars for the document endpoint.
	 *
	 * @param array $vars
	 * @return array
	 */
	public function add_query_vars( array $vars ): array {
		$vars[] = 'action';
		$vars[] = 'document_type';
		$vars[] = 'order_ids';
		$vars[] = 'access_key';
		$vars[] = 'output';
		return $vars;
	}

	/**
	 * Handle incoming requests to the document endpoint.
	 *
	 * @return void
	 */
	public function handle_document_requests(): void {
		global $wp;

		if ( ! empty( $wp->query_vars['action'] ) && $this->actions['generate'] == $wp->query_vars['action'] ) {
			if ( ! empty( $wp->query_vars['document_type'] ) && ! empty( $wp->query_vars['order_ids'] ) && ! empty( $wp->query_vars['access_key'] ) && ! empty( $wp->query_vars['output'] ) ) {
				$_REQUEST['action']        = $this->actions['generate'];
				$_REQUEST['document_type'] = sanitize_text_field( $wp->query_vars['document_type'] );
				$_REQUEST['order_ids']     = sanitize_text_field( $wp->query_vars['order_ids'] );
				$_REQUEST['access_key']    = sanitize_text_field( $wp->query_vars['access_key'] );
				$_REQUEST['output']        = sanitize_text_field( $wp->query_vars['output'] );

				do_action( 'wp_ajax_' . $this->actions['generate'] );
			}
		}
	}

	/**
	 * Get the nonce action for a document link, bound to the document type, order(s), output and context.
	 *
	 * @param string $document_type
	 * @param int|string|array $order_ids
	 * @param string $output
	 * @param string $context 'my-account', 'shortcode' or empty
	 * @return string
	 */
	public function get_document_nonce_action( string $document_type, int|string|array $order_ids, string $output = 'pdf', string $context = '' ): string {
		if ( is_array( $order_ids ) ) {
			$order_ids = implode( 'x', array_map( 'absint', $order_ids ) );
		} else {
			$order_ids = (string) absint( $order_ids );
		}

		$output = sanitize_key( $output );
		if ( '' === $output ) {
			$output = 'pdf';
		}

		$context = sanitize_key( $context );

		return implode( '_', array( $this->actions['generate'], sanitize_key( $document_type ), $order_ids, $output, $context ) );
	}

	/**
	 * Get document link for a given order and document type.
	 *
	 * @param \WC_Abstract_Order $order
	 * @param string $document_type
	 * @param array $additional_vars
	 * @param bool $bypass_login_access  Whether to bypass login access check (for example when generating links in the admin)
	 * @return string
	 */
	public function get_document_link( \WC_Abstract_Order $order, string $document_type, array $additional_vars = array(), bool $bypass_login_access = false ): string {
		if ( empty( $order ) || empty( $document_type ) ) {
			return '';
		}

		$access_type       = $this->get_document_link_access_type();
		$is_user_logged_in = is_user_logged_in() && ! $bypass_login_access;

		// handle additional query vars (before creating the nonce)
		$additional_vars = apply_filters( 'wpo_wcpdf_document_link_additional_vars', $additional_vars, $order, $document_type );

		// output and context, normalised as in Main::generate_document_ajax()
		$output  = isset( $additional_vars['output'] ) && is_string( $additional_vars['output'] ) ? sanitize_key( $additional_vars['output'] ) : '';
		if ( '' === $output ) {
			$output = 'pdf';
		}
		$context = '';
		if ( isset( $additional_vars['my-account'] ) ) {
			$context = 'my-account';
		} elseif ( isset( $additional_vars['shortcode'] ) ) {
			$context = 'shortcode';
		}

		switch ( $access_type ) {
			case 'logged_in':
			default:
				$access_key = $is_user_logged_in ? wp_create_nonce( $this->get_document_nonce_action( $document_type, $order->get_id(), $output, $context ) ) : '';
				break;
			case 'full':
				if ( $order instanceof \WC_Order_Refund ) { // EDI Credit Note specific
					$parent_order = wc_get_order( $order->get_parent_id() );
					$access_key   = $parent_order ? $parent_order->get_order_key() : '';
				} else {
					$access_key   = $order->get_order_key();
				}
				break;
		}

		if ( empty( $access_key ) ) {
			return '';
		}

		if ( $this->pretty_links_enabled() ) {
			$parameters = array(
				$this->get_identifier(),
				$document_type,
				$order->get_id(),
				$access_key,
				esc_attr( $output )
			);
			$document_link = trailingslashit( get_home_url() ) . implode( '/', $parameters );
		} else {
			$document_link = add_query_arg( array(
				'action'        => $this->actions['generate'],
				'document_type' => $document_type,
				'order_ids'     => $order->get_id(),
				'access_key'    => $access_key,
			), admin_url( 'admin-ajax.php' ) );
		}

		if ( ! empty( $additional_vars ) && is_array( $additional_vars ) ) {
			if ( isset( $additional_vars['output'] ) && $this->pretty_links_enabled() ) {
				unset( $additional_vars['output'] );
			}
			$document_link = add_query_arg( $additional_vars, $document_link );
		}

		return (string) apply_filters(
			'wpo_wcpdf_document_link',
			esc_url( $document_link ),
			$order,
			$document_type,
			$additional_vars,
			$access_key,
			$this
		);
	}

	/**
	 * Get mark/unmark document printed link
	 *
	 * @param string $event  Can be 'mark' or 'unmark'
	 * @param \WC_Abstract_Order $order
	 * @param string $document_type
	 * @param string $trigger
	 * @return string
	 */
	public function get_document_printed_link( string $event, \WC_Abstract_Order $order, string $document_type, string $trigger = 'manually' ): string {
		if ( empty( $event ) || ! in_array( $event, array( 'mark', 'unmark' ), true ) ) {
			return '';
		}

		if ( empty( $order ) || empty( $document_type ) || ! is_admin() ) {
			return '';
		}

		$printed_link = add_query_arg( array(
			'action'        => $this->actions['printed'],
			'event'         => $event,
			'document_type' => $document_type,
			'order_id'      => $order->get_id(),
			'trigger'       => $trigger,
			'security'      => wp_create_nonce( $this->actions['printed'] ),
		), admin_url( 'admin-ajax.php' ) );

		return esc_url( $printed_link );
	}

	/**
	 * Get document link access type from debug settings
	 *
	 * @return string
	 */
	public function get_document_link_access_type(): string {
		$debug_settings = get_option( 'wpo_wcpdf_settings_debug', array() );
		$access_type    = isset( $debug_settings['document_link_access_type'] ) ? $debug_settings['document_link_access_type'] : 'logged_in';

		$access_type = apply_filters(
			'wpo_wcpdf_document_link_access_type',
			$access_type,
			$this
		);

		// An invalid value must never select an unauthenticated access path.
		return in_array( $access_type, array( 'logged_in', 'full' ), true ) ? $access_type : 'logged_in';
	}

	/**
	 * Get document denied frontend redirect URL
	 *
	 * @return string
	 */
	public function get_document_denied_frontend_redirect_url(): string {
		$redirect_url   = '';
		$debug_settings = get_option( 'wpo_wcpdf_settings_debug', array() );

		if ( isset( $debug_settings['document_access_denied_redirect_page'] ) ) {
			switch ( $debug_settings['document_access_denied_redirect_page'] ) {
				case 'login_page':
					$redirect_url = wp_login_url();
					break;
				case 'myaccount_page':
					$redirect_url = wc_get_page_permalink( 'myaccount' );
					break;
				case 'custom_page':
					if ( isset( $debug_settings['document_custom_redirect_page'] ) && ! empty( $debug_settings['document_custom_redirect_page'] ) ) {
						$redirect_url = $debug_settings['document_custom_redirect_page'];
					}
					break;
				case 'blank_page':
				default:
					break;
			}
		}

		return (string) apply_filters(
			'wpo_wcpdf_document_denied_frontend_redirect_url',
			wp_sanitize_redirect( $redirect_url ),
			$debug_settings,
			$this
		);
	}

}

endif; // class_exists
