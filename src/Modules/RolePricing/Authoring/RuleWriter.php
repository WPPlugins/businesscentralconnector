<?php
/**
 * The bulk-authoring write path.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Authoring;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AmountType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\BatchHandler;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\Bootstrap;

defined( 'ABSPATH' ) || exit;

/**
 * Turns candidates into stored rules, skipping and reporting rather than
 * overwriting (PRC-R-032, PRC-R-034).
 *
 * Both authoring sources — generation from products and copying from another
 * list — end here, so skip-on-conflict, the per-run cap and the result summary
 * exist once. The write itself is dispatched at the module's *own* REST batch
 * endpoint rather than at the repository: spec §5.4 makes the generator an
 * admin-only orchestration that composes the single validated write path, and
 * that path is where validation, channel stamping, the cache-generation bump
 * and the webhook all live. Writing rows directly would be the second admin
 * write path §6.6.8 names as the regression.
 *
 * One batch request, not one request per rule: the cap and
 * {@see BatchHandler::MAX_ITEMS} are the same 100, so a whole run fits in a
 * single dispatch and bumps the cache and delivers the webhook once.
 *
 * Duplicates are skipped *before* dispatch because a `POST` to the rules route
 * is an upsert (PRC-R-026): an unfiltered candidate would silently update the
 * rule it collides with, which is the opposite of what the generator promises.
 */
final class RuleWriter {

	/**
	 * Rules one run may create.
	 *
	 * Tied to the batch endpoint's own limit so the two can never drift: a run
	 * is exactly one batch request. A larger selection generates this many and
	 * asks the admin to run again, which is safe because duplicate-skip makes a
	 * re-run idempotent.
	 *
	 * @var int
	 */
	public const MAX_PER_RUN = BatchHandler::MAX_ITEMS;

	/**
	 * Price rule storage, read for the existing keys a candidate may collide with.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Constructor.
	 *
	 * @param PriceRuleRepository $rules Price rule storage.
	 */
	public function __construct( PriceRuleRepository $rules ) {
		$this->rules = $rules;
	}

	/**
	 * Write what can be written and report what could not.
	 *
	 * Candidates are taken as an iterable and read once, so a lazy producer
	 * stops producing when the cap stops the loop.
	 *
	 * @param PriceList $price_list Destination list, open for editing.
	 * @param iterable  $candidates Candidates, each carrying a `label` and either `fields` or `skip`.
	 * @phpstan-param iterable<int, array<string, mixed>> $candidates
	 * @return array<string, mixed> `created`, `skipped` (label + reason) and `more`.
	 */
	public function write( PriceList $price_list, iterable $candidates ): array {
		$occupied = $this->occupied_keys( (int) $price_list->id );
		$skipped  = array();
		$writes   = array();
		$more     = false;

		foreach ( $candidates as $candidate ) {
			// Tested before the candidate is looked at, so the run stops pulling
			// as soon as it can write no more: the producer behind this loop
			// expands a whole category, and evaluating the rest would load
			// thousands of products to report skips nobody asked for. The cap
			// still counts writes only, which is what makes the re-run pick up
			// exactly where this one stopped.
			if ( count( $writes ) >= self::MAX_PER_RUN ) {
				$more = true;
				break;
			}

			$label = (string) $candidate['label'];

			if ( isset( $candidate['skip'] ) ) {
				$skipped[] = $this->skip( $label, (string) $candidate['skip'] );
				continue;
			}

			$fields    = (array) $candidate['fields'];
			$rule      = $this->as_rule( $price_list, $fields );
			$key       = $rule->effective_key();
			$collision = $this->collision( $occupied, $key, $rule );

			if ( null !== $collision ) {
				$skipped[] = $this->skip( $label, $this->duplicate_reason( $collision ) );
				continue;
			}

			// Claimed before the write lands: two identical candidates in one
			// run duplicate each other, so the second is a skip whatever the
			// first one's outcome turns out to be. Claimed with id 0, which is
			// what {@see self::duplicate_reason()} words as a within-run
			// collision rather than sending the admin after a row id.
			$occupied[ $key ] = $this->claim( $occupied, $key, $rule, 0 );

			$writes[] = array(
				'label'  => $label,
				'fields' => $fields,
			);
		}

		$results = $this->dispatch( (int) $price_list->id, $writes );

		return array(
			'created' => count( $writes ) - count( $results['errors'] ),
			'skipped' => array_merge( $skipped, $results['errors'] ),
			'more'    => $more,
		);
	}

	/**
	 * How a duplicate skip is worded.
	 *
	 * A stored rule is named by its id, which is what the admin can go and look
	 * at. A candidate that collides with an earlier candidate of the same run
	 * has no id yet, and saying "rule #0" would send them looking for a row that
	 * does not exist.
	 *
	 * @param int $rule_id Colliding rule id, or 0 when the collision is within this run.
	 * @return string
	 */
	private function duplicate_reason( int $rule_id ): string {
		if ( 0 === $rule_id ) {
			return __( 'duplicates another rule in this run', 'businesscentralconnector' );
		}

		/* translators: %d: id of the price rule already holding this key. */
		return sprintf( __( 'duplicates rule #%d', 'businesscentralconnector' ), $rule_id );
	}

	/**
	 * One entry of the skip report.
	 *
	 * @param string $label  What was skipped.
	 * @param string $reason Why.
	 * @return array<string, string>
	 */
	private function skip( string $label, string $reason ): array {
		return array(
			'label'  => $label,
			'reason' => $reason,
		);
	}

	/**
	 * The list's existing keys, and which amount spaces each one holds.
	 *
	 * Read once and kept in memory: the alternative is a query per candidate,
	 * and a run considers up to a whole category.
	 *
	 * @param int $list_id Destination list id.
	 * @return array<string, array<int, int|null>> Key => [price rule id, discount rule id].
	 */
	private function occupied_keys( int $list_id ): array {
		$occupied = array();

		foreach ( $this->rules->find_all_by_list( $list_id ) as $rule ) {
			$key = $rule->effective_key();

			$occupied[ $key ] = $this->claim( $occupied, $key, $rule, (int) $rule->id );
		}

		return $occupied;
	}

	/**
	 * Mark the amount spaces a rule holds on its key.
	 *
	 * The id is kept per space rather than per key, because one key can hold a
	 * price rule *and* a discount rule at once — they compose by design
	 * (PRC-R-001) — and a skip naming the rule from the other space sends the
	 * admin to a row that duplicates nothing. `null` is a free space; an id
	 * already there is kept, so the first rule holding a space is the one named.
	 *
	 * @param array<string, array<int, int|null>> $occupied Keys already held.
	 * @param string                              $key      Effective key.
	 * @param PriceRule                           $rule     Rule holding the key.
	 * @param int                                 $rule_id  Its id, 0 within this run.
	 * @return array<int, int|null>
	 */
	private function claim( array $occupied, string $key, PriceRule $rule, int $rule_id ): array {
		$held = $occupied[ $key ] ?? array( null, null );

		return array(
			$rule->defines_price() ? $held[0] ?? $rule_id : $held[0],
			$rule->defines_discount() ? $held[1] ?? $rule_id : $held[1],
		);
	}

	/**
	 * The id of the rule a candidate collides with, or null.
	 *
	 * Amount space is part of the answer (PRC-R-001): a price rule and a
	 * discount rule on one key compose rather than collide, which is why
	 * generating prices over a list of discounts creates rather than skips.
	 *
	 * @param array<string, array<int, int|null>> $occupied Keys already held.
	 * @param string                              $key      Candidate's effective key.
	 * @param PriceRule                           $rule     Candidate as it would be stored.
	 * @return int|null Colliding rule id (0 when it is another candidate of this run), or null for no collision.
	 */
	private function collision( array $occupied, string $key, PriceRule $rule ): ?int {
		$held = $occupied[ $key ] ?? array( null, null );

		if ( $rule->defines_price() && null !== $held[0] ) {
			return $held[0];
		}

		if ( $rule->defines_discount() && null !== $held[1] ) {
			return $held[1];
		}

		return null;
	}

	/**
	 * A candidate as the row it would become, for keying only.
	 *
	 * Header inheritance is applied the same way the REST write path applies it
	 * ({@see PriceRule::defaults_from()}), because the effective key is computed
	 * from the effective row — a candidate keyed on its own bare fields would
	 * miss every collision with a date the list supplied. The audience is
	 * omitted: within one list it is constant.
	 *
	 * @param PriceList            $price_list Destination list.
	 * @param array<string, mixed> $fields     Candidate fields.
	 * @return PriceRule
	 */
	private function as_rule( PriceList $price_list, array $fields ): PriceRule {
		$row = array_merge( PriceRule::defaults_from( $price_list ), $fields );

		return new PriceRule(
			list_id: (int) $price_list->id,
			target_type: TargetType::tryFrom( (string) $row['target_type'] ) ?? TargetType::PRODUCT,
			target_id: (int) ( $row['target_id'] ?? 0 ),
			discount_class: (string) ( $row['discount_class'] ?? '' ),
			min_quantity: (string) ( $row['min_quantity'] ?? '0' ),
			date_start: isset( $row['date_start'] ) ? (string) $row['date_start'] : null,
			date_end: isset( $row['date_end'] ) ? (string) $row['date_end'] : null,
			amount_type: AmountType::tryFrom( (string) $row['amount_type'] ) ?? AmountType::PRICE
		);
	}

	/**
	 * Send the run's writes through the rules batch endpoint.
	 *
	 * @param int                              $list_id Destination list id.
	 * @param array<int, array<string, mixed>> $writes  Candidates that survived the skip pass.
	 * @return array<string, mixed> `errors`, the per-item refusals as skip entries.
	 */
	private function dispatch( int $list_id, array $writes ): array {
		if ( array() === $writes ) {
			return array( 'errors' => array() );
		}

		$request = new \WP_REST_Request(
			'POST',
			'/' . Bootstrap::REST_NAMESPACE . '/price-lists/' . $list_id . '/rules/batch'
		);

		$request->set_param( 'create', array_values( wp_list_pluck( $writes, 'fields' ) ) );

		$response = $this->as_admin( $request );

		// The batch degrades per item, so an error on the *response* means the
		// whole dispatch was refused — the list vanished, or the edit gate
		// closed between the form and the submit. Reporting nothing created and
		// every candidate skipped is the truthful answer; claiming successes
		// would be the dangerous one.
		if ( $response->is_error() ) {
			$message = $this->message_of( $response );

			return array(
				'errors' => array_map(
					fn( array $write ): array => $this->skip( (string) $write['label'], $message ),
					$writes
				),
			);
		}

		$results = (array) $response->get_data();
		$errors  = array();

		foreach ( (array) ( $results['create'] ?? array() ) as $index => $result ) {
			if ( isset( $result['error']['message'] ) ) {
				$errors[] = $this->skip( (string) $writes[ $index ]['label'], (string) $result['error']['message'] );
			}
		}

		return array( 'errors' => $errors );
	}

	/**
	 * The message of a refused dispatch.
	 *
	 * @param \WP_REST_Response $response Refused response.
	 * @return string
	 */
	private function message_of( \WP_REST_Response $response ): string {
		$data = $response->get_data();

		if ( is_array( $data ) && isset( $data['message'] ) && '' !== $data['message'] ) {
			return (string) $data['message'];
		}

		return __( 'The rules could not be saved.', 'businesscentralconnector' );
	}

	/**
	 * Dispatch a request that the admin channel owns.
	 *
	 * `rest_do_request()` runs the route without running REST authentication —
	 * `check_authentication()` belongs to `serve_request()`, which this path
	 * never enters — so the two things
	 * {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\ChannelResolver} reads are
	 * absent, and every generated rule would be stamped `rest-api`:
	 * store-authored rows that the ownership guard would then let a machine
	 * sweep overwrite (PRC-R-019). Both are supplied here, and both are true by
	 * construction — the only caller is the `admin_post` handler, whose request
	 * is cookie-authenticated and whose own nonce that handler verified.
	 *
	 * The nonce is a **fresh `wp_rest` one, in the header**, for two reasons
	 * that outlive the current code. The `_wpnonce` already in `$_REQUEST` is
	 * the *generate* action's nonce, not a `wp_rest` one; nothing on this path
	 * verifies it — the resolver only asks whether a nonce is present — but
	 * passing off one nonce as another leans on the absence of a check rather
	 * than on being right. And `$_REQUEST` belongs to the outer request, which
	 * still owns that value: writing a REST nonce over it would leave the
	 * submit's own nonce rewritten for everything downstream. The header is
	 * ours to set, and core reads a REST nonce from it too.
	 *
	 * Both are restored to exactly what they were — including being absent,
	 * which is not the same as being null.
	 *
	 * @param \WP_REST_Request $request Request to dispatch.
	 * @return \WP_REST_Response
	 */
	private function as_admin( \WP_REST_Request $request ): \WP_REST_Response {
		$had_auth  = array_key_exists( 'wp_rest_auth_cookie', $GLOBALS );
		$auth      = $GLOBALS['wp_rest_auth_cookie'] ?? null;
		$had_nonce = array_key_exists( 'HTTP_X_WP_NONCE', $_SERVER );
		$nonce     = $_SERVER['HTTP_X_WP_NONCE'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved to be put back untouched, never read as input.

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own global, set here rather than defined: see the docblock.
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );

		$response = rest_do_request( $request );

		if ( $had_auth ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring core's global to what was there before the dispatch.
			$GLOBALS['wp_rest_auth_cookie'] = $auth;
		} else {
			unset( $GLOBALS['wp_rest_auth_cookie'] );
		}

		if ( $had_nonce ) {
			$_SERVER['HTTP_X_WP_NONCE'] = $nonce;
		} else {
			unset( $_SERVER['HTTP_X_WP_NONCE'] );
		}

		return $response;
	}
}
