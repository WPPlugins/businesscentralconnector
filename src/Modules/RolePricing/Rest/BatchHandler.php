<?php
/**
 * Shared batch request handling.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the `create` / `update` / `delete` arrays of a batch request.
 *
 * One request, per-item results (PRC-R-026). A failing item never aborts the
 * batch: it is reported in place, in the same `error` envelope WooCommerce's own
 * batch endpoints use, so an integrator can retry that item alone.
 */
final class BatchHandler {

	/**
	 * Operations a batch request may carry, in execution order.
	 *
	 * @var string[]
	 */
	public const OPERATIONS = array( 'create', 'update', 'delete' );

	/**
	 * Maximum items across all operations in one request.
	 *
	 * The same default WooCommerce uses, refused with the same status (413) so
	 * a client that already splits oversized WooCommerce batches needs no
	 * special case here. A bigger sweep pages.
	 *
	 * @var int
	 */
	public const MAX_ITEMS = 100;

	/**
	 * Execute a batch request.
	 *
	 * @param \WP_REST_Request                                          $request Incoming request.
	 * @param callable(string, array<string, mixed>): (mixed|\WP_Error) $handler Applies one item; returns its response body or a WP_Error.
	 * @return array<string, array<int, mixed>>|\WP_Error Results keyed by operation.
	 */
	public static function run( \WP_REST_Request $request, callable $handler ) {
		$batch = array();

		foreach ( self::OPERATIONS as $operation ) {
			$items = $request->get_param( $operation );

			if ( is_array( $items ) && array() !== $items ) {
				$batch[ $operation ] = $items;
			}
		}

		$total = array_sum( array_map( 'count', $batch ) );

		if ( $total > self::MAX_ITEMS ) {
			return ErrorCodes::error(
				ErrorCodes::TOO_MANY_ITEMS,
				sprintf(
					/* translators: %d: maximum number of items allowed in one batch request. */
					__( 'A batch request may carry at most %d items.', 'businesscentralconnector' ),
					self::MAX_ITEMS
				),
				413,
				array( 'limit' => self::MAX_ITEMS )
			);
		}

		$results = array();

		foreach ( $batch as $operation => $items ) {
			foreach ( $items as $item ) {
				$results[ $operation ][] = self::run_item( $handler, $operation, self::normalize_item( $item ) );
			}
		}

		return $results;
	}

	/**
	 * Normalize one submitted item to the array shape handlers receive.
	 *
	 * WooCommerce's batch convention sends the delete array as bare ids
	 * (`"delete": [12, 13]`), so a scalar means "this id" — casting it would
	 * produce a positional array with no `id` key.
	 *
	 * @param mixed $item Submitted item.
	 * @return array<string, mixed>
	 */
	private static function normalize_item( $item ): array {
		if ( is_array( $item ) ) {
			return $item;
		}

		return is_scalar( $item ) ? array( 'id' => $item ) : array();
	}

	/**
	 * Apply one item, mapping a failure onto the error envelope.
	 *
	 * @param callable(string, array<string, mixed>): (mixed|\WP_Error) $handler   Item handler.
	 * @param string                                                    $operation Operation being run.
	 * @param array<string, mixed>                                      $item      Submitted item.
	 * @return mixed
	 */
	private static function run_item( callable $handler, string $operation, array $item ) {
		$outcome = $handler( $operation, $item );

		if ( ! $outcome instanceof \WP_Error ) {
			return $outcome;
		}

		return self::error_item( $item['id'] ?? null, $outcome );
	}

	/**
	 * A refused batch item, in WooCommerce's batch error envelope.
	 *
	 * Public so a batch WooCommerce itself runs — the customers batch, whose
	 * items this module refuses before WooCommerce sees them — reports a refusal
	 * in the same shape as every other item.
	 *
	 * @param int|string|null $id    The id the item was sent with, if any.
	 * @param \WP_Error       $error The refusal.
	 * @return array{id: int|string|null, error: array{code: string|int, message: string, data: mixed}}
	 */
	public static function error_item( $id, \WP_Error $error ): array {
		return array(
			'id'    => $id,
			'error' => array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $error->get_error_data(),
			),
		);
	}
}
