<?php
namespace SureCart\Models;

use ArrayAccess;
use JsonSerializable;
use SureCart\Models\Traits\SyncsCustomer;
use WP_Error;

/**
 * User class.
 */
class User implements ArrayAccess, JsonSerializable {
	use SyncsCustomer;

	/**
	 * Holds the user.
	 *
	 * @var \WP_User|null;
	 */
	protected $user;

	/**
	 * Holds the customer
	 *
	 * @var \SureCart\Models\Customer;
	 */
	protected $customer;

	/**
	 * Stores the customer id key.
	 *
	 * @var string
	 */
	protected $customer_id_key = 'sc_customer_ids';

	/**
	 * Get the customer meta key.
	 *
	 * @return string
	 */
	protected function getCustomerMetaKey() {
		return $this->customer_id_key;
	}

	/**
	 * Get the user's customer id.
	 *
	 * @param string $mode Customer mode.
	 *
	 * @return int|null
	 */
	protected function customerId( $mode = 'live' ) {
		if ( empty( $this->user->ID ) ) {
			return null;
		}
		$meta = (array) get_user_meta( $this->user->ID, $this->customer_id_key, true );
		if ( isset( $meta[ $mode ] ) ) {
			return $meta[ $mode ];
		}
		if ( isset( $meta[0] ) ) {
			return $meta[0];
		}
		return null;
	}

	/**
	 * List the users customer ids.
	 *
	 * @return array
	 */
	protected function customerIds() {
		if ( empty( $this->user->ID ) ) {
			return [];
		}
		return array_filter( (array) get_user_meta( $this->user->ID, $this->customer_id_key, true ) );
	}

	/**
	 * Is this user a customer?
	 *
	 * @return boolean
	 */
	protected function isCustomer() {
		return ! empty( array_filter( (array) $this->customerIds() ) );
	}

	/**
	 * Does the user have this customer id?
	 *
	 * @param string $id The customer id.
	 *
	 * @return boolean
	 */
	protected function hasCustomerId( $id ) {
		foreach ( (array) $this->customerIds() as $saved_id ) {
			if ( $saved_id === $id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Set the customer id in the user meta.
	 *
	 * @param string  $id Customer id.
	 * @param string  $mode Customer mode (live or test).
	 * @param boolean $force Overwrite an existing link.
	 * @return $this|\WP_Error
	 */
	protected function setCustomerId( $id, $mode = 'live', $force = false ) {
		$meta = (array) get_user_meta( $this->user->ID, $this->customer_id_key, true );

		// if we are setting something here.
		if ( ! empty( $id ) ) {
			// if they already have one set for this mode.
			if ( ! empty( $meta[ $mode ] ) ) {
				// if we have not passed force = true.
				if ( ! $force ) {
					return new \WP_Error( 'already_linked', __( 'This user is already linked to a customer.', 'surecart' ) );
				}
			}

			// prevent a second account binding a customer id another user already holds (account takeover vector).
			if ( ! $force ) {
				$holder = ( new static() )->findByCustomerId( $id );
				if ( $holder && (int) $holder->ID !== (int) $this->user->ID ) {
					return new \WP_Error( 'customer_id_in_use', __( 'This customer is already linked to another user.', 'surecart' ) );
				}
			}
		}

		// update id.
		$meta[ $mode ] = $id;
		// update meta.
		update_user_meta( $this->user->ID, $this->customer_id_key, $meta );
		return $this;
	}

	/**
	 * Remove the the customer id from the user meta.
	 *
	 * @param string $mode Customer mode.
	 * @return $this
	 */
	protected function removeCustomerId( $mode = 'live' ) {
		$meta = (array) get_user_meta( $this->user->ID, $this->customer_id_key, true );

		// if we are setting something here.
		if ( ! empty( $meta[ $mode ] ) ) {
			// set mode empty.
			unset( $meta[ $mode ] );
		}

		// update meta.
		update_user_meta( $this->user->ID, $this->customer_id_key, $meta );

		// return this.
		return $this;
	}

	/**
	 * Find an existing live customer by this user's email.
	 *
	 * A read-only lookup — it never links the customer. Matching on an unverified
	 * email and adopting the customer is an account-takeover vector, so callers
	 * must treat a match as "needs verification", not "this is you".
	 *
	 * @return \SureCart\Models\Customer|null|WP_Error Customer if found, null if none, WP_Error on failure.
	 */
	protected function findLiveCustomerByEmail() {
		$existing_customer = Customer::where(
			[
				'email'     => strtolower( $this->user->user_email ),
				'live_mode' => true,
			]
		)->first();

		if ( is_wp_error( $existing_customer ) ) {
			return $existing_customer;
		}

		return empty( $existing_customer->id ) ? null : $existing_customer;
	}

	/**
	 * Create a new live customer and link it to this user.
	 *
	 * @return string|WP_Error Customer ID on success, WP_Error on failure.
	 */
	protected function createAndLinkLiveCustomer() {
		$email = strtolower( $this->user->user_email );

		$customer = Customer::create(
			[
				'name'      => $this->user->display_name,
				'email'     => $email,
				'live_mode' => true,
			],
			false
		);

		if ( is_wp_error( $customer ) ) {
			return $customer;
		}

		$customer_id = $customer->id ?? null;
		if ( empty( $customer_id ) ) {
			return new WP_Error(
				'sc_no_customer_created',
				__( 'Sorry, no customer is being created, please contact with admin.', 'surecart' )
			);
		}

		$linked = $this->setCustomerId( $customer_id, 'live' );
		if ( is_wp_error( $linked ) ) {
			return $linked;
		}

		return $customer_id;
	}

	/**
	 * Get or create the live customer id for this user.
	 *
	 * Returns an already-linked customer id. Otherwise it refuses to adopt an
	 * existing customer that merely shares this user's (unverified) email — that
	 * is an account-takeover vector — and only creates a new customer when none
	 * exists for the email.
	 *
	 * @return string|null|WP_Error Customer ID on success, WP_Error on failure.
	 */
	protected function getOrCreateLiveCustomerId() {
		// Check for already linked customer.
		$customer_id = $this->customerId( 'live' );
		if ( ! empty( $customer_id ) ) {
			return $customer_id;
		}

		// Look up an existing live customer by email, but never adopt it.
		$existing_customer = $this->findLiveCustomerByEmail();
		if ( is_wp_error( $existing_customer ) ) {
			return $existing_customer;
		}

		// A customer already owns this email — require verification instead of linking.
		if ( ! empty( $existing_customer->id ) ) {
			return new \WP_Error(
				'sc_email_requires_verification',
				__( 'This email already has a store account. Sign out, then sign in with an email code or the customer dashboard login link to access it.', 'surecart' ),
				[ 'status' => 403 ]
			);
		}

		// No existing customer found, create a new one.
		return $this->createAndLinkLiveCustomer();
	}

	/**
	 * Link the existing live customer that owns this user's email.
	 *
	 * Only call after SureCart itself has proven the user controls the inbox
	 * (e.g. a verified email code). A WordPress user_email alone never proves
	 * ownership — it can be changed without confirmation.
	 *
	 * @return $this|false|WP_Error This on link, false when there is nothing to link, WP_Error on failure.
	 */
	protected function linkVerifiedCustomerByEmail() {
		if ( empty( $this->user->ID ) || $this->customerId( 'live' ) ) {
			return false;
		}

		$customer = $this->findLiveCustomerByEmail();
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		if ( empty( $customer->id ) ) {
			return false;
		}

		// no force: a customer already held by another user stays theirs.
		return $this->setCustomerId( $customer->id, 'live' );
	}

	/**
	 * Claim a verified customer for this user, locking out anyone else who holds the account.
	 *
	 * A user_email can be set without confirmation, so the account a claim lands in may have
	 * been prepared by someone else. When a link is made the claim acts as a password reset:
	 * new random password, application passwords deleted, every session destroyed, the
	 * claiming visitor signed back in. Nothing changes when no link is made.
	 *
	 * Only call after SureCart itself has proven the visitor controls the inbox.
	 *
	 * @param \SureCart\Models\Customer|null $customer Verified customer to claim. Defaults to the live customer owning this user's email.
	 *
	 * @return $this|false|WP_Error This on claim, false when there is nothing to claim, WP_Error on failure.
	 */
	protected function claimVerifiedCustomer( $customer = null ) {
		if ( empty( $this->user->ID ) ) {
			return false;
		}

		if ( null === $customer ) {
			$linked = $this->linkVerifiedCustomerByEmail();
		} else {
			$mode   = empty( $customer->live_mode ) ? 'test' : 'live';
			$linked = ( empty( $customer->id ) || $this->customerId( $mode ) ) ? false : $this->setCustomerId( $customer->id, $mode );
		}

		if ( ! $linked || is_wp_error( $linked ) ) {
			return $linked;
		}

		wp_set_password( wp_generate_password( 32, true, true ), $this->user->ID );

		// a pre-made application password could otherwise set a new password over REST.
		if ( class_exists( \WP_Application_Passwords::class ) ) {
			\WP_Application_Passwords::delete_all_application_passwords( $this->user->ID );
		}

		// reload so login() doesn't re-cache the old password hash.
		$this->user = get_user_by( 'id', $this->user->ID );

		// destroys every session, then issues the visitor a cookie for the new password.
		$logged_in = $this->login();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		return $this;
	}

	/**
	 * Disallow overriding the constructor in child classes and make the code safe that way.
	 */
	final public function __construct() {
	}

	/**
	 * Get a user's subscriptions
	 *
	 * @return mixed
	 */
	protected function subscriptions() {
		return Subscription::where( [ 'customer_ids' => [ $this->customerId() ] ] );
	}

	/**
	 * Get a users orders
	 *
	 * @param array $query Query args.
	 * @return SureCart\Models\Order[];
	 */
	protected function orders() {
		return Order::where( [ 'customer_ids' => [ $this->customerId() ] ] );
	}

	/**
	 * Login the user.
	 *
	 * @return true|\WP_Error
	 */
	protected function login() {
		if ( empty( $this->user->ID ) ) {
			return new WP_Error( 'not_found', esc_html__( 'This user could not be found.', 'surecart' ) );
		}

		clean_user_cache( $this->user->ID );
		if ( class_exists( \WP_Session_Tokens::class ) ) {
			\WP_Session_Tokens::get_instance( $this->user->ID )->destroy_all();
		}
		wp_set_current_user( $this->user->ID );

		// Inject the fresh cookie into $_COOKIE so wp_create_nonce() in this same
		// request uses the real session token — otherwise the returned nonce fails
		// on the next REST call (rest_cookie_invalid_nonce 403).
		$populate_cookie = function ( $logged_in_cookie ) {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $logged_in_cookie;
		};
		add_action( 'set_logged_in_cookie', $populate_cookie );
		wp_set_auth_cookie( $this->user->ID );
		remove_action( 'set_logged_in_cookie', $populate_cookie );

		update_user_caches( $this->user );

		return true;
	}

	/**
	 * Create a new user and return this model context
	 * If the user already exists, just set the customer and role in that case.
	 */
	protected function create( $args ) {
		$args = wp_parse_args(
			$args,
			[
				'user_name'     => '',
				'user_email'    => '',
				'user_password' => '',
				'first_name'    => '',
				'last_name'     => '',
			]
		);

		// use the username or the email as a fallback.
		$name     = ! empty( sanitize_user( $args['user_name'], true ) ) ? sanitize_user( $args['user_name'], true ) : $args['user_email'];
		$username = $this->createUniqueUsername( sanitize_user( $name, true ) );

		$user_password = trim( $args['user_password'] );
		$user_created  = false;

		// password is not provided.
		if ( empty( $user_password ) ) {
			$user_password = wp_generate_password( 12, false );
			$user_id       = wp_create_user( sanitize_user( $username, true ), $user_password, $args['user_email'] );
			// turn off this feature with a filter.
			if ( apply_filters( 'surecart/default_password_nag', true, $user_id ) ) {
				update_user_meta( $user_id, 'default_password_nag', true );
			}
			$user_created = true;
		} else {
			// Password has been provided.
			$user_id      = wp_create_user( sanitize_user( $username, true ), $user_password, $args['user_email'] );
			$user_created = true;
		}

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$user = new \WP_User( $user_id );
		$user->add_role( 'sc_customer' );

		if ( $args['first_name'] ) {
			$user->first_name = $args['first_name'];
		}
		if ( $args['last_name'] ) {
			$user->last_name = $args['last_name'];
		}

		if ( $user_created ) {
			wp_update_user( $user );
		}

		return $this->find( $user_id );
	}

	/**
	 * Create a unique username for the user.
	 *
	 * @param string $name The username.
	 *
	 * @return string
	 */
	protected function createUniqueUsername( $name ) {
		$base_name = $name;
		$i         = 0;
		while ( username_exists( $name ) ) {
			$name = $base_name . ( ++$i );
		}
		return $name;
	}

	/**
	 * Retrieve user info by a given field
	 *
	 * @param string     $field The field to retrieve the user with. id | ID | slug | email | login.
	 * @param int|string $value A value for $field. A user ID, slug, email address, or login name.
	 * @return this|false This object on success, false on failure.
	 */
	protected function getUserBy( $field, $value ) {
		$this->user = get_user_by( $field, $value ?? '' );
		return $this->user ? $this : false;
	}

	/**
	 * Get the customer from the user.
	 *
	 * @param string $mode Customer mode.
	 * @param array  $with With array.
	 *
	 * @return \SureCart\Models\Customer|false
	 */
	protected function customer( $mode = 'live', $with = [] ) {
		$id = $this->customerId( $mode );
		if ( ! $id ) {
			return false;
		}
		return Customer::with( $with )->find( $this->customerId( $mode ) );
	}

	/**
	 * Get the current user
	 *
	 * @return $this
	 */
	protected function current() {
		$this->user = wp_get_current_user();
		return $this;
	}

	/**
	 * Find the user.
	 *
	 * @param integer $id ID of the WordPress user.
	 * @return $this
	 */
	protected function find( $id ) {
		$this->user = get_user_by( 'id', $id );
		return $this;
	}

	/**
	 * Find the user by customer id.
	 *
	 * Fails closed when more than one user holds the id — resolving an
	 * ambiguous id to an arbitrary user is an account takeover vector.
	 *
	 * @param string $id Customer id string.
	 * @return $this|false This object on success, false if not found or ambiguous.
	 */
	protected function findByCustomerId( $id ) {
		if ( ! is_string( $id ) || empty( $id ) ) {
			return false;
		}

		// anchor on the serialized value delimiters (s:<len>:"<value>";) so 'cus_ABC' cannot match 'cus_ABCDEF'.
		$users = new \WP_User_Query(
			[
				'number'     => 2, // two rows is enough to detect ambiguity.
				'fields'     => 'ID',
				'meta_query' => [
					[
						'key'     => $this->customer_id_key,
						'value'   => ':"' . $id . '";',
						'compare' => 'LIKE',
					],
				],
			]
		);

		// verify in PHP — the LIKE can also match a serialized mode key (e.g. an id literally named 'test').
		$verified = [];
		foreach ( (array) $users->get_results() as $user_id ) {
			if ( ( new static() )->find( $user_id )->hasCustomerId( $id ) ) {
				$verified[] = (int) $user_id;
			}
		}

		if ( 1 !== count( $verified ) ) {
			return false;
		}

		$this->user = get_user_by( 'id', $verified[0] );
		return $this->user ? $this : false;
	}

	/**
	 * Get the WordPress user.
	 *
	 * @return \WP_User|null;
	 */
	public function getWPUser() {
		return $this->user;
	}

	/**
	 * Get a specific attribute
	 *
	 * @param string $key Attribute name.
	 *
	 * @return mixed
	 */
	public function getAttribute( $key ) {
		$attribute = null;

		if ( $this->hasAttribute( $key ) ) {
			$attribute = $this->user->$key;
		}

		return $attribute;
	}

	/**
	 * Sets a user attribute
	 * Optionally calls a mutator based on set{Attribute}Attribute
	 *
	 * @param string $key Attribute key.
	 * @param mixed  $value Attribute value.
	 *
	 * @return mixed|void
	 */
	public function setAttribute( $key, $value ) {
		$this->user->$key = $value;
	}

	/**
	 * Does it have the attribute
	 *
	 * @param string $key Attribute key.
	 *
	 * @return boolean
	 */
	public function hasAttribute( $key ) {
		return $this->user->$key ?? false;
	}

	/**
	 * Serialize to json.
	 *
	 * @return Array
	 */
	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return $this->user->to_array();
	}

	/**
	 * Get the attribute
	 *
	 * @param string $key Attribute name.
	 *
	 * @return mixed
	 */
	public function __get( $key ) {
		return $this->getAttribute( $key );
	}

	/**
	 * Set the attribute
	 *
	 * @param string $key Attribute name.
	 * @param mixed  $value Value of attribute.
	 *
	 * @return void
	 */
	public function __set( $key, $value ) {
		$this->setAttribute( $key, $value );
	}

	/**
	 * Determine if the given attribute exists.
	 *
	 * @param  mixed $offset Name.
	 * @return bool
	 */
	public function offsetExists( $offset ): bool {
		return ! is_null( $this->getAttribute( $offset ) );
	}

	/**
	 * Get the value for a given offset.
	 *
	 * @param  mixed $offset Name.
	 * @return mixed
	 */
	#[\ReturnTypeWillChange]
	public function offsetGet( $offset ) {
		return $this->getAttribute( $offset );
	}

	/**
	 * Set the value for a given offset.
	 *
	 * @param  mixed $offset Name.
	 * @param  mixed $value Value.
	 * @return void
	 */
	public function offsetSet( $offset, $value ): void {
		$this->setAttribute( $offset, $value );
	}

	/**
	 * Unset the value for a given offset.
	 *
	 * @param  mixed $offset Name.
	 * @return void
	 */
	public function offsetUnset( $offset ): void {
		$this->user->$offset = null;
	}

	/**
	 * Get the user object.
	 *
	 * @return \WP_User|null
	 */
	public function getUser() {
		return $this->user;
	}

	/**
	 * Determine if an attribute or relation exists on the model.
	 *
	 * @param  string $key Name.
	 * @return bool
	 */
	public function __isset( $key ) {
		return $this->offsetExists( $key );
	}

	/**
	 * Unset an attribute on the model.
	 *
	 * @param  string $key Name.
	 * @return void
	 */
	public function __unset( $key ) {
		$this->offsetUnset( $key );
	}

	/**
	 * Forward call to method
	 *
	 * @param string $method Method to call.
	 * @param mixed  $params Method params.
	 */
	public function __call( $method, $params ) {
		return call_user_func_array( [ $this, $method ], $params );
	}

	/**
	 * Static Facade Accessor
	 *
	 * @param string $method Method to call.
	 * @param mixed  $params Method params.
	 *
	 * @return mixed
	 */
	public static function __callStatic( $method, $params ) {
		return call_user_func_array( [ new static(), $method ], $params );
	}
}
