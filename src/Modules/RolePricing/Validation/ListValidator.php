<?php
/**
 * Price list header validation.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Validates a price list header at write time (PRC-R-021, PRC-R-027).
 *
 * A header carries the defaults its rules inherit, so an inconsistent one would
 * propagate into every rule created under it. Both channels run this — the
 * admin screens render the result inline, an integrator gets the envelope.
 */
final class ListValidator {

	/**
	 * Group registries, keyed by their value; built on first use.
	 *
	 * @var array<string, CustomerGroupRepository>
	 */
	private array $registries = array();

	/**
	 * Price rule storage, for the audience freeze of PRC-R-028.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Constructor.
	 *
	 * @param CustomerGroupRepository|null $pricing       Pricing-group registry; built on demand when null.
	 * @param CustomerGroupRepository|null $line_discount Line-discount-group registry; built on demand when null.
	 * @param PriceRuleRepository|null     $rules         Price rule storage; built on demand when null.
	 */
	public function __construct( ?CustomerGroupRepository $pricing = null, ?CustomerGroupRepository $line_discount = null, ?PriceRuleRepository $rules = null ) {
		$this->rules = $rules ?? new PriceRuleRepository();

		if ( null !== $pricing ) {
			$this->registries[ GroupRegistry::PRICING->value ] = $pricing;
		}

		if ( null !== $line_discount ) {
			$this->registries[ GroupRegistry::LINE_DISCOUNT->value ] = $line_discount;
		}
	}

	/**
	 * Validate a list about to be written.
	 *
	 * @param PriceList $price_list List to check.
	 * @return true|\WP_Error
	 */
	public function validate( PriceList $price_list ) {
		if ( '' === trim( $price_list->name ) ) {
			return ErrorCodes::invalid_field(
				'name',
				__( 'Give the price list a name.', 'businesscentralconnector' )
			);
		}

		$audience = FieldRules::check_audience( $price_list->audience_type, $price_list->audience_value );

		if ( is_wp_error( $audience ) ) {
			return $audience;
		}

		$group = $this->check_group_audience( $price_list );

		if ( is_wp_error( $group ) ) {
			return $group;
		}

		return FieldRules::check_date_window( $price_list->date_start, $price_list->date_end );
	}

	/**
	 * Refuse an audience change on a list that already holds rules (PRC-R-028).
	 *
	 * Enforced here rather than in the editor because a screen-only freeze is
	 * the second write path §5.4 warns about: it would bind the admin and leave
	 * a machine PUT free to retarget every price in the list at different
	 * shoppers. Both channels run this (PRC-AC-054).
	 *
	 * The freeze binds only while rules exist — delete them and the audience is
	 * editable again.
	 *
	 * @param PriceList $existing Stored list.
	 * @param PriceList $updated  List the write would store.
	 * @return true|\WP_Error
	 */
	public function check_audience_freeze( PriceList $existing, PriceList $updated ) {
		$unchanged = $existing->audience_type === $updated->audience_type
			&& $existing->audience_value === $updated->audience_value;

		if ( $unchanged || null === $existing->id ) {
			return true;
		}

		if ( 0 === $this->rules->count_by_list( (int) $existing->id ) ) {
			return true;
		}

		return ErrorCodes::error(
			ErrorCodes::AUDIENCE_FROZEN,
			__( 'This price list already has rules, so who it applies to is fixed. To price for a different audience, duplicate the list and retire this one.', 'businesscentralconnector' ),
			409,
			array( 'field' => 'audience_type' )
		);
	}

	/**
	 * The canonical spelling of a group audience's code, as the registry holds it.
	 *
	 * Codes are stored in capitals (PRC-R-040), so a list pushed with
	 * `wholesale` against a registry holding `WHOLESALE` must end up storing
	 * `WHOLESALE` — the candidate query matches a stored audience value against
	 * a stored membership exactly, and two spellings of one group would silently
	 * stop matching. Returns the value unchanged for the audiences that name no
	 * group.
	 *
	 * @param PriceList $price_list List being written.
	 * @return string
	 */
	public function canonical_audience_value( PriceList $price_list ): string {
		$registry = $price_list->audience_registry();

		if ( null === $registry ) {
			return $price_list->audience_value;
		}

		$group = $this->registry( $registry )->find( $price_list->audience_value );

		return null === $group ? $price_list->audience_value : $group->code;
	}

	/**
	 * A group audience must name a group its own registry holds (PRC-R-027).
	 *
	 * The registry is named in the error, because "WHOLESALE does not exist" is
	 * actively misleading when a line-discount group of that name does
	 * (PRC-AC-031). There is no mapping step to fall back on: a pushed code *is*
	 * the group, so the fix is to create it and re-send.
	 *
	 * @param PriceList $price_list List to check.
	 * @return true|\WP_Error
	 */
	private function check_group_audience( PriceList $price_list ) {
		$registry = $price_list->audience_registry();

		if ( null === $registry || $this->registry( $registry )->exists( $price_list->audience_value ) ) {
			return true;
		}

		return ErrorCodes::error(
			ErrorCodes::UNKNOWN_GROUP,
			sprintf(
				/* translators: 1: group code, 2: registry name. */
				__( 'Group "%1$s" does not exist in the %2$s registry. Create it, then send the list again.', 'businesscentralconnector' ),
				$price_list->audience_value,
				$registry->value
			),
			400,
			array(
				'field'    => 'audience_value',
				'code'     => $price_list->audience_value,
				'registry' => $registry->value,
			)
		);
	}

	/**
	 * The repository for one registry, built on first use.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return CustomerGroupRepository
	 */
	private function registry( GroupRegistry $registry ): CustomerGroupRepository {
		if ( ! isset( $this->registries[ $registry->value ] ) ) {
			$this->registries[ $registry->value ] = new CustomerGroupRepository( $registry );
		}

		return $this->registries[ $registry->value ];
	}
}
