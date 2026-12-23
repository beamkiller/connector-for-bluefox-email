<?php
/**
 * Product lists: buyers of chosen products join a bluefox list.
 *
 * @package CFBE
 */

namespace CFBE;

defined( 'ABSPATH' ) || exit;

/**
 * A paid order of a chosen product adds the buyer to that product's list (Checkout tab → Product lists),
 * without the newsletter checkbox: buying the product (e.g. an email course) is the reason for the emails.
 * The order hook only queues one job per list; the bluefox calls run in the background.
 */
class Product_Lists {

	const JOB          = 'cfbe_product_list_subscribe';
	const META_DONE    = '_cfbe_product_lists_done';
	const MAX_ATTEMPTS = 4;
	const RETRY_DELAY  = 600;

	/**
	 * Client (null when not configured).
	 *
	 * @var Bluefox_Client|null
	 */
	private $client;

	/**
	 * Jobs.
	 *
	 * @var Jobs
	 */
	private $jobs;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param Bluefox_Client|null $client Client.
	 * @param Jobs                $jobs   Jobs.
	 * @param Logger              $logger Logger.
	 */
	public function __construct( ?Bluefox_Client $client, Jobs $jobs, Logger $logger ) {
		$this->client = $client;
		$this->jobs   = $jobs;
		$this->logger = $logger;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( self::JOB, array( $this, 'subscribe' ), 10, 4 );
		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		foreach ( $paid as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_order_paid' ), 10, 2 );
		}
	}

	/**
	 * The stored mapping, cleaned: list ID => product IDs.
	 *
	 * @param array|null $settings `checkout` settings (null = stored).
	 * @return array<string, int[]>
	 */
	public static function mapping( ?array $settings = null ): array {
		$settings = null === $settings ? Settings::get( 'checkout' ) : $settings;
		return self::clean_mapping( $settings['product_lists'] ?? array() );
	}

	/**
	 * Cleans a list ID => product IDs mapping (lists without products are dropped).
	 *
	 * @param mixed $raw Raw mapping.
	 * @return array<string, int[]>
	 */
	public static function clean_mapping( $raw ): array {
		$out = array();
		foreach ( (array) $raw as $list_id => $ids ) {
			$list_id = (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $list_id );
			$ids     = Sync\Fields::clean_product_ids( $ids );
			if ( '' !== $list_id && $ids ) {
				$out[ $list_id ] = $ids;
			}
		}
		return $out;
	}

	/**
	 * Lists whose products are in the order.
	 *
	 * @param int[]                $product_ids Product IDs of the order (variations as their parent product).
	 * @param array<string, int[]> $mapping     List ID => product IDs.
	 * @return string[]
	 */
	public static function lists_for( array $product_ids, array $mapping ): array {
		$out = array();
		foreach ( $mapping as $list_id => $ids ) {
			if ( array_intersect( $product_ids, $ids ) ) {
				$out[] = (string) $list_id;
			}
		}
		return $out;
	}

	/**
	 * Order paid: queues the buyer for every list of a bought product (once per order).
	 *
	 * @param int            $order_id Order ID.
	 * @param \WC_Order|null $order    Order (passed by the status hooks; loaded with wc_get_order() otherwise).
	 */
	public function on_order_paid( $order_id, $order = null ): void {
		$mapping = self::mapping();
		if ( ! $mapping ) {
			return;
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		}
		if ( ! $order || $order->get_meta( self::META_DONE ) ) {
			return;
		}
		$email = Subscriber_Repository::normalize_email( (string) $order->get_billing_email() );
		if ( '' === $email ) {
			return;
		}

		$product_ids = array();
		foreach ( $order->get_items() as $item ) {
			if ( is_object( $item ) && method_exists( $item, 'get_product_id' ) ) {
				$product_ids[] = (int) $item->get_product_id();
			}
		}
		$lists = self::lists_for( $product_ids, $mapping );
		if ( ! $lists ) {
			return;
		}

		$order->update_meta_data( self::META_DONE, implode( ',', $lists ) );
		$order->save();
		foreach ( $lists as $list_id ) {
			$this->jobs->enqueue(
				self::JOB,
				array(
					'email'   => $email,
					'list_id' => $list_id,
					'name'    => Checkout_Optin::order_name( $order ),
					'attempt' => 1,
				)
			);
		}
	}

	/**
	 * Job: adds the buyer to the list unless already on it. Someone who unsubscribed from it stays unsubscribed.
	 *
	 * @param string $email   Email address.
	 * @param string $list_id List ID.
	 * @param string $name    Billing name.
	 * @param int    $attempt Attempt (1-based).
	 */
	public function subscribe( $email, $list_id, $name = '', $attempt = 1 ): void {
		$email   = (string) $email;
		$list_id = (string) $list_id;
		$ctx     = array(
			'email'   => $email,
			'list_id' => $list_id,
		);
		if ( null === $this->client ) {
			$this->logger->error( 'Product list skipped: bluefox is not configured', $ctx );
			return;
		}

		$subscriber = $this->client->get_subscriber( $list_id, $email );
		if ( ! is_wp_error( $subscriber ) ) {
			$this->logger->info( 'Product list: already on the list (' . (string) ( $subscriber['status'] ?? '' ) . ')', $ctx );
			return;
		}
		if ( 'cfbe_bluefox_not_found' === $subscriber->get_error_code() ) {
			$body = array( 'email' => $email );
			if ( '' !== (string) $name ) {
				$body['name'] = (string) $name;
			}
			$added = $this->client->add_subscriber( $list_id, $body );
			if ( ! is_wp_error( $added ) ) {
				$this->logger->info( 'Product list: buyer added', $ctx );
				return;
			}
			$subscriber = $added;
		}

		$data   = $subscriber->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$retry  = 0 === $status || 429 === $status || $status >= 500 || 'cfbe_bluefox_invalid_json' === $subscriber->get_error_code();
		if ( $retry && (int) $attempt < self::MAX_ATTEMPTS ) {
			$this->jobs->schedule(
				self::RETRY_DELAY,
				self::JOB,
				array(
					'email'   => $email,
					'list_id' => $list_id,
					'name'    => (string) $name,
					'attempt' => (int) $attempt + 1,
				)
			);
			$this->logger->warning( 'Product list: bluefox unavailable, retry scheduled', $ctx + array( 'status' => $status ) );
			return;
		}
		$this->logger->error( 'Product list: adding the buyer failed', $ctx + array( 'status' => $status ) );
	}
}
