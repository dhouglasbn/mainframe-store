<?php

namespace SureCart\Rest;

use SureCart\Rest\RestServiceInterface;
use SureCart\Controllers\Rest\CheckoutsController;
use SureCart\Form\FormValidationService;
use SureCart\Models\User;
use SureCart\Support\PublicCatalogData;

/**
 * Service provider for Price Rest Requests
 */
class CheckoutRestServiceProvider extends RestServiceProvider implements RestServiceInterface {
	/**
	 * Endpoint.
	 *
	 * @var string
	 */
	protected $endpoint = 'checkouts';

	/**
	 * Rest Controller
	 *
	 * @var string
	 */
	protected $controller = CheckoutsController::class;

	/**
	 * Whether the rest service provider converts currency.
	 *
	 * @var boolean
	 */
	protected $converts_currency = true;

	/**
	 * Filter each index item by schema context, so the edit-only customer
	 * fields are not emitted on view-context lists.
	 *
	 * @var boolean
	 */
	protected $filters_list_items = true;

	/**
	 * Methods allowed for the model.
	 *
	 * @var array
	 */
	protected $methods = array( 'index', 'create', 'find', 'edit' );

	/**
	 * Register Additional REST Routes
	 *
	 * @return void
	 */
	public function registerRoutes() {
		register_rest_route(
			"$this->name/v$this->version",
			$this->endpoint . '/(?P<id>[^/]+)/finalize/',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => $this->callback( $this->controller, 'finalize' ),
					'permission_callback' => array( $this, 'finalize_permissions_check' ),
				),
				// Register our schema callback.
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			"$this->name/v$this->version",
			$this->endpoint . '/(?P<id>[^/]+)/confirm/',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => $this->callback( $this->controller, 'confirm' ),
					'permission_callback' => array( $this, 'confirm_permissions_check' ),
				),
				// Register our schema callback.
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			"$this->name/v$this->version",
			$this->endpoint . '/(?P<id>[^/]+)/manually_pay/',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => $this->callback( $this->controller, 'manuallyPay' ),
					'permission_callback' => array( $this, 'manually_pay_permissions_check' ),
				),
				// Register our schema callback.
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			"$this->name/v$this->version",
			$this->endpoint . '/(?P<id>[^/]+)/cancel/',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => $this->callback( $this->controller, 'cancel' ),
					'permission_callback' => array( $this, 'cancel_item_permissions_check' ),
				),
				// Register our schema callback.
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			"$this->name/v$this->version",
			$this->endpoint . '/(?P<id>[^/]+)/offer_bump/(?P<bump_id>[^/]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => $this->callback( $this->controller, 'offerBump' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
				// Register our schema callback.
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			"$this->name/v$this->version",
			$this->endpoint . '/(?P<id>[^/]+)/offer_upsell/(?P<upsell_id>[^/]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => $this->callback( $this->controller, 'offerUpsell' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
				// Register our schema callback.
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			"$this->name/v$this->version",
			$this->endpoint . '/(?P<id>[^/]+)/decline_upsell/(?P<upsell_id>[^/]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => $this->callback( $this->controller, 'declineUpsell' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
				// Register our schema callback.
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
	}

	/**
	 * Get our sample schema for a post.
	 *
	 * @return array The sample schema for a post
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			// Since WordPress 5.3, the schema can be cached in the $schema property.
			return $this->schema;
		}

		$this->schema = array(
			// This tells the spec of JSON Schema we are using which is draft 4.
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			// The title property marks the identity of the resource.
			'title'      => $this->endpoint,
			'type'       => 'object',
			// In JSON Schema you can specify object properties in the properties attribute.
			'properties' => array(
				'id'          => array(
					'description' => esc_html__( 'Unique identifier for the object.', 'surecart' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit', 'embed' ),
					'readonly'    => true,
				),
				'currency'    => array(
					'description' => esc_html__( 'The currency for the session.', 'surecart' ),
					'type'        => 'string',
				),
				'metadata'    => array(
					'description' => esc_html__( 'Metadata for the order.', 'surecart' ),
					'type'        => 'object',
					// 'context'     => [ 'edit' ],
				),
				'customer_id' => array(
					'description' => esc_html__( 'The customer id for the order.', 'surecart' ),
					'type'        => 'string',
					'context'     => array( 'edit' ),
				),
				'customer'    => array(
					'description' => esc_html__( 'The customer for the session.', 'surecart' ),
					'type'        => 'object',
					'context'     => array( 'edit' ),
				),
				'line_items'  => array(
					'description' => esc_html__( 'The line items for the session.', 'surecart' ),
					'type'        => 'object',
				),
				'discount'    => array(
					'description' => esc_html__( 'The discount for the session.', 'surecart' ),
					'type'        => 'object',
				),
			),
		);

		return $this->schema;
	}

	/**
	 * Finalizing an order requires some server side form validation.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function finalize_permissions_check( \WP_REST_Request $request ) {
		if ( empty( $request['live_mode'] ) ) {
			if ( current_user_can( 'edit_sc_checkouts' ) ) {
				return true;
			}
			if ( empty( \SureCart::settings()->get( 'unrestricted_test_mode' ) ) ) {
				return $this->testModeRestrictedError();
			}
		} elseif ( ! current_user_can( 'edit_sc_checkouts' ) && empty( \SureCart::settings()->get( 'unrestricted_test_mode' ) ) ) {
			// A valid signed token proves the persisted checkout is live, so skip the GET.
			// is_string() keeps an array token (live_mode_token[]=x) from reaching hash_equals.
			$has_valid_live_token = ! empty( $request['live_mode_token'] )
				&& is_string( $request['live_mode_token'] )
				&& hash_equals( $this->liveModeToken( $request['id'] ), $request['live_mode_token'] );

			if ( ! $has_valid_live_token ) {
				// The request's live_mode is client-controlled; finalize acts on the persisted checkout, so check its mode.
				$checkout = \SureCart\Models\Checkout::find( $request['id'] );
				if ( is_wp_error( $checkout ) ) {
					return $checkout;
				}
				if ( empty( $checkout->live_mode ) ) {
					return $this->testModeRestrictedError();
				}
			}
		}

		// Instant checkout sends a non-numeric 'instant-checkout' form_id; treat it as absent.
		$form_id = is_numeric( $request['form_id'] ) ? (int) $request['form_id'] : 0;

		// form id or a product id is required.
		if ( empty( $form_id ) && empty( $request['product_id'] ) ) {
			return new \WP_Error( 'form_id_required', esc_html__( 'Form ID is required.', 'surecart' ), array( 'status' => 400 ) );
		}

		// get form.
		if ( ! empty( $form_id ) ) {
			$form = get_post( $form_id );
			if ( ! $form || 'sc_form' !== $form->post_type ) {
				return new \WP_Error( 'form_id_invalid', esc_html__( 'Form ID is invalid.', 'surecart' ), array( 'status' => 400 ) );
			}
			// validate form input based on saved form content.
			$validator = new FormValidationService( $form->post_content, $request->get_body_params() );
			$validated = $validator->validate();
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}
		}

		return true;
	}

	/**
	 * Error returned when a test checkout is finalized without permission to process test orders.
	 *
	 * @return \WP_Error
	 */
	private function testModeRestrictedError(): \WP_Error {
		$errors = new \WP_Error( 'test_mode_restricted', esc_html__( 'Test order successful, but not processed.', 'surecart' ), [ 'status' => 403 ] );
		$errors->add( 'test_mode_restricted', esc_html__( 'This is a test checkout. No orders were processed. Please contact the store administrator for more information.', 'surecart' ), [ 'status' => 403 ] );
		return $errors;
	}

	/**
	 * Confirming an order was paid for.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function confirm_permissions_check( \WP_REST_Request $request ) {
		return $this->get_item_permissions_check( $request );
	}

	/**
	 * Filters a response based on the context defined in the schema.
	 *
	 * @since 4.7.0
	 *
	 * @param array|\WP_REST_Response $data    Response data to filter.
	 * @param string                  $context Context defined in the schema.
	 * @return array Filtered response.
	 */
	public function filter_response_by_context( $data, $context ) {
		$schema = $this->get_item_schema();
		$source = is_a( $data, 'WP_REST_Response' ) ? $data->get_data() : $data;

		// if the user can edit customers, show the edit context.
		if ( current_user_can( 'edit_sc_customers' ) ) {
			return $this->withLiveModeToken( rest_filter_response_by_context( $data, $schema, 'edit' ), $source );
		}

		$data = $source;

		// if the user is logged in, and we have customer data.
		// if it matches the current customer, then we can show the edit context.
		if ( is_user_logged_in() && ! empty( $data['customer'] ) ) {
			$customer_id = ! empty( $data['customer']['id'] ) ? $data['customer']['id'] : $data['customer'];
			if ( User::current()->customerId() === $customer_id ) {
				return $this->withLiveModeToken( rest_filter_response_by_context( $data, $schema, 'edit' ), $source );
			}
		}

		return $this->withLiveModeToken( rest_filter_response_by_context( PublicCatalogData::response( $data ), $schema, 'view' ), $source );
	}

	/**
	 * Attach a signed token asserting the checkout is in live mode.
	 *
	 * Lets a guest skip the persisted-mode GET on finalize. The token is derived
	 * from the PLATFORM-returned checkout — never the request — and is a one-way
	 * HMAC over a public fact, so it is safe to emit regardless of login state.
	 * It is added after context filtering because `live_mode` is not in the
	 * schema and would otherwise be stripped.
	 *
	 * @param array $filtered Context-filtered response.
	 * @param mixed $source   Unfiltered checkout data from the platform.
	 * @return array Response with the token attached when the checkout is live.
	 */
	protected function withLiveModeToken( $filtered, $source ) {
		if ( ! empty( $source['id'] ) && ! empty( $source['live_mode'] ) ) {
			$filtered['live_mode_token'] = $this->liveModeToken( $source['id'] );
		}
		return $filtered;
	}

	/**
	 * Signed token asserting a checkout is in live mode.
	 *
	 * @param string $id Checkout id.
	 * @return string
	 */
	private function liveModeToken( $id ): string {
		return hash_hmac( 'sha256', 'live|' . $id, wp_salt( 'auth' ) );
	}


	/**
	 * Anyone can get a specific order if they have the unique order id.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function get_item_permissions_check( $request ) {
		return true;
	}

	/**
	 * Listing
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function get_items_permissions_check( $request ) {
		$check = $this->forbidEditContextWithout( $request, 'edit_sc_checkouts' );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		return current_user_can( 'read_sc_checkouts', $request->get_params() );
	}

	/**
	 * Anyone can create.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! empty( $request['tax_behavior'] ) ) {
			return current_user_can( 'edit_sc_checkouts' );
		}
		return true;
	}

	/**
	 * Update permissions.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function update_item_permissions_check( $request ) {
		if ( ! empty( $request['tax_behavior'] ) ) {
			return current_user_can( 'edit_sc_checkouts' );
		}
		return true;
	}

	/**
	 * Nobody can delete.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return false
	 */
	public function delete_item_permissions_check( $request ) {
		return false;
	}

	/**
	 * Can the user manually mark the checkout as paid?
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return boolean
	 */
	public function manually_pay_permissions_check( $request ) {
		return current_user_can( 'edit_sc_checkouts' );
	}

	/**
	 * Cancelling orders.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function cancel_item_permissions_check( $request ) {
		return current_user_can( 'edit_sc_orders' );
	}
}
