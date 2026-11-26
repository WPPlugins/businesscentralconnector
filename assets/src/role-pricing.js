/*
 * B2B Pricing admin screens.
 *
 * The screens are server-rendered (plan D-9); this file is only the write path.
 * Every create, update, status change, duplicate, and delete is dispatched
 * against the module's own REST API through wp.apiFetch — which carries the
 * logged-in author's nonce, so the write is validated and channel-stamped in the
 * one place spec §5.4 requires. After a successful write we reload, so the fresh
 * state comes back from the same server-rendered read rather than being patched
 * into the DOM by hand.
 *
 * Confirmations use window.confirm/alert by design — an admin authoring screen,
 * not a storefront — so no-alert is disabled file-wide.
 */
/* eslint-disable no-alert */
( function ( wp ) {
	const cfg = window.bccentralconnectorRolePricing || {};
	const apiFetch = wp.apiFetch;
	const __ = wp.i18n.__;
	const sprintf = wp.i18n.sprintf;
	const base = `/${ cfg.namespace }/price-lists`;

	/**
	 * Blank a feedback node.
	 *
	 * An error belongs to the attempt that produced it, so it is cleared both
	 * before the next write and whenever the form it sits in is reopened.
	 *
	 * @param {HTMLElement|null} feedback Node to clear.
	 */
	function clearFeedback( feedback ) {
		if ( ! feedback ) {
			return;
		}

		feedback.textContent = '';
		feedback.classList.remove( 'is-error' );
	}

	/**
	 * Run a REST write, surfacing any error to the given feedback node.
	 *
	 * @param {Object}      options  apiFetch options (path, method, data).
	 * @param {HTMLElement} feedback Node to write an error message into.
	 * @return {Promise<Object|null>} The response, or null on failure.
	 */
	async function write( options, feedback ) {
		clearFeedback( feedback );

		try {
			return await apiFetch( options );
		} catch ( error ) {
			const message =
				error && error.message
					? error.message
					: __(
							'Something went wrong.',
							'businesscentralconnector'
					  );

			if ( feedback ) {
				feedback.textContent = message;
				feedback.classList.add( 'is-error' );
			} else {
				window.alert( message );
			}

			return null;
		}
	}

	/**
	 * Read a form control's value by name within a root element.
	 *
	 * @param {HTMLElement} root Container to search.
	 * @param {string}      name Control name.
	 * @return {string} Trimmed value, or an empty string.
	 */
	function val( root, name ) {
		const el = root.querySelector( `[name="${ name }"]` );
		return el ? el.value.trim() : '';
	}

	/**
	 * Read a checkbox's state by name.
	 *
	 * @param {HTMLElement} root Container to search.
	 * @param {string}      name Control name.
	 * @return {boolean} Whether it is checked.
	 */
	function checked( root, name ) {
		const el = root.querySelector( `[name="${ name }"]` );
		return !! ( el && el.checked );
	}

	/**
	 * Confirm a transition that takes an active list's prices off the shop.
	 *
	 * Shared by the two paths that can start one — the table's row actions and
	 * the editor's status bar — so the same click asks the same question either
	 * way. Any other transition passes straight through.
	 *
	 * @param {string} action The transition slug.
	 * @return {boolean} Whether to go ahead with the write.
	 */
	function confirmStatusLoss( action ) {
		if ( 'deactivate' !== action && 'to-draft' !== action ) {
			return true;
		}

		return window.confirm(
			__(
				'This list applies to shoppers now. Its rules stop applying while it is out of active. Continue?',
				'businesscentralconnector'
			)
		);
	}

	/**
	 * Resolve the price list's audience value for its audience type.
	 *
	 * Each group audience reads its own registry's select: the same code in the
	 * two registries is two unrelated groups, so one shared field would let a
	 * pricing-group list be sourced at a line-discount code.
	 *
	 * @param {HTMLElement} root         The editor root holding the controls.
	 * @param {string}      audienceType Selected audience type.
	 * @return {string} The group code, customer id, or empty for everyone.
	 */
	function audienceValue( root, audienceType ) {
		if (
			'pricing_group' === audienceType ||
			'line_discount_group' === audienceType
		) {
			return val( root, `audience_value_${ audienceType }` );
		}
		if ( 'customer' === audienceType ) {
			return val( root, 'audience_value_customer' );
		}
		return '';
	}

	/**
	 * Reload the current screen after a successful write.
	 */
	function reload() {
		window.location.reload();
	}

	/* ------------------------------------------------------------------ *
	 * Price lists table: the lifecycle row actions.
	 * ------------------------------------------------------------------ */

	/**
	 * Dispatch a list row action against the REST API.
	 *
	 * @param {string} action The action slug (activate/deactivate/duplicate/delete).
	 * @param {number} id     The list id.
	 */
	async function listAction( action, id ) {
		const path = `${ base }/${ id }`;

		if ( 'delete' === action ) {
			if (
				! window.confirm(
					__(
						'Delete this price list and its rules?',
						'businesscentralconnector'
					)
				)
			) {
				return;
			}
			const deleted = await write( { path, method: 'DELETE' }, null );
			if ( deleted ) {
				reload();
			}
			return;
		}

		if ( 'duplicate' === action ) {
			const copy = await write(
				{ path: `${ path }/duplicate`, method: 'POST' },
				null
			);
			if ( copy ) {
				reload();
			}
			return;
		}

		if ( ! confirmStatusLoss( action ) ) {
			return;
		}

		const status = { activate: 'active', deactivate: 'inactive' }[ action ];
		const result = await write(
			{ path, method: 'PUT', data: { status } },
			null
		);
		if ( result ) {
			reload();
		}
	}

	function bindListActions() {
		document
			.querySelectorAll( '.bccentralconnector-list-action' )
			.forEach( ( link ) => {
				link.addEventListener( 'click', ( event ) => {
					event.preventDefault();
					listAction(
						link.dataset.action,
						parseInt( link.dataset.id, 10 )
					);
				} );
			} );
	}

	/* ------------------------------------------------------------------ *
	 * List editor: header form + status transitions.
	 * ------------------------------------------------------------------ */

	/**
	 * Collect the list header fields into a REST payload.
	 *
	 * @param {HTMLElement} root The editor root.
	 * @return {Object} The header payload.
	 */
	function headerPayload( root ) {
		const audienceType = val( root, 'audience_type' );
		const start = val( root, 'date_start' );
		const end = val( root, 'date_end' );

		return {
			name: val( root, 'name' ),
			audience_type: audienceType,
			audience_value: audienceValue( root, audienceType ),
			amount_type: val( root, 'amount_type' ),
			date_start: '' === start ? null : start,
			date_end: '' === end ? null : end,
			allow_line_discount: checked( root, 'allow_line_discount' ),
		};
	}

	function bindEditor() {
		const root = document.querySelector( '[data-bccentralconnector-list-form]' );
		if ( ! root ) {
			return;
		}

		const listId = parseInt( root.dataset.listId, 10 ) || 0;

		const saveBtn = root.querySelector( '[data-bccentralconnector-save-list]' );
		if ( saveBtn ) {
			const feedback = root.querySelector(
				'[data-bccentralconnector-list-feedback]'
			);
			saveBtn.addEventListener( 'click', async () => {
				const data = headerPayload( root );
				const options = listId
					? { path: `${ base }/${ listId }`, method: 'PUT', data }
					: { path: base, method: 'POST', data };
				const result = await write( options, feedback );
				if ( ! result ) {
					return;
				}
				if ( listId ) {
					reload();
				} else {
					// A new list has no rules screen until it exists: land on its editor.
					window.location.href = editUrl( result.id );
				}
			} );
		}

		root.querySelectorAll( '[data-bccentralconnector-status]' ).forEach( ( btn ) => {
			btn.addEventListener( 'click', () =>
				statusTransition( listId, btn.dataset.bccentralconnectorStatus )
			);
		} );

		bindHeaderAudience( root );
		bindRuleForm( root, listId );
		bindVerify( root, listId );
		bindQuickEdit( root, listId );
		bindRuleBulk( root, listId );
	}

	/**
	 * Reveal the group or customer picker as the header's "Applies to" changes.
	 *
	 * @param {HTMLElement} root The editor root.
	 */
	function bindHeaderAudience( root ) {
		const fields = root.querySelector( '.bccentralconnector-fields' );
		if ( ! fields ) {
			return;
		}

		const audienceType = fields.querySelector( '[name="audience_type"]' );
		if ( ! audienceType ) {
			return;
		}

		const apply = () => {
			const pricing = fields.querySelector(
				'.bccentralconnector-audience-pricing-group'
			);
			const lineDiscount = fields.querySelector(
				'.bccentralconnector-audience-line-discount-group'
			);
			const customer = fields.querySelector(
				'.bccentralconnector-audience-customer'
			);
			if ( pricing ) {
				pricing.style.display =
					'pricing_group' === audienceType.value ? '' : 'none';
			}
			if ( lineDiscount ) {
				lineDiscount.style.display =
					'line_discount_group' === audienceType.value ? '' : 'none';
			}
			if ( customer ) {
				customer.style.display =
					'customer' === audienceType.value ? '' : 'none';
			}
		};

		audienceType.addEventListener( 'change', apply );
		apply();
	}

	/**
	 * Build the editor URL for a list id from the current query string.
	 *
	 * @param {number} id The list id.
	 * @return {string} The editor URL.
	 */
	function editUrl( id ) {
		const url = new URL( window.location.href );
		url.searchParams.set( 'page', cfg.page );
		url.searchParams.set( 'tab', cfg.tab );
		url.searchParams.set( 'action', 'edit' );
		url.searchParams.set( 'list', String( id ) );
		return url.toString();
	}

	/**
	 * Run a list status transition.
	 *
	 * @param {number} listId The list id.
	 * @param {string} action The transition slug.
	 */
	async function statusTransition( listId, action ) {
		const status = {
			activate: 'active',
			deactivate: 'inactive',
			'to-draft': 'draft',
		}[ action ];

		if ( ! confirmStatusLoss( action ) ) {
			return;
		}

		const result = await write(
			{ path: `${ base }/${ listId }`, method: 'PUT', data: { status } },
			null
		);
		if ( result ) {
			reload();
		}
	}

	/* ------------------------------------------------------------------ *
	 * List editor: the type-driven rule form.
	 * ------------------------------------------------------------------ */

	/**
	 * Wire the add/edit rule form's fields, type-driving, and save.
	 *
	 * @param {HTMLElement} root   The editor root.
	 * @param {number}      listId The list id.
	 */
	function bindRuleForm( root, listId ) {
		const form = root.querySelector( '[data-bccentralconnector-rule-form]' );
		if ( ! form ) {
			return;
		}

		const addBtn = root.querySelector( '[data-bccentralconnector-add-rule]' );
		const cancelBtn = form.querySelector( '[data-bccentralconnector-cancel-rule]' );
		const saveBtn = form.querySelector( '[data-bccentralconnector-save-rule]' );
		const title = form.querySelector( '[data-bccentralconnector-rule-form-title]' );
		const feedback = form.querySelector( '[data-bccentralconnector-rule-feedback]' );
		const targetType = form.querySelector( '[name="target_type"]' );
		const amountType = form.querySelector( '[name="amount_type"]' );
		const targetField = form
			.querySelector( '[name="target_id"]' )
			.closest( '.form-field' );

		const show = ( el, on ) => {
			if ( el ) {
				el.style.display = on ? '' : 'none';
			}
		};

		const applyTarget = () => {
			const type = targetType.value;
			const isClass = 'discount_class' === type;
			const isBroad = isClass || 'all_products' === type;
			show( targetField, ! isBroad );
			show(
				form.querySelector( '.bccentralconnector-rule-discount-class' ),
				isClass
			);
			// Class and all-products rules are discount-only (PRC-R-022): lock
			// the type rather than letting an invalid combination be entered.
			if ( isBroad ) {
				amountType.value = 'discount';
			}
			amountType.disabled = isBroad;
			applyAmount();
		};

		const applyAmount = () => {
			const type = amountType.value;
			show(
				form.querySelector( '.bccentralconnector-rule-unit-price' ),
				'discount' !== type
			);
			show(
				form.querySelector( '.bccentralconnector-rule-discount' ),
				'price' !== type
			);
			// Only a price-bearing rule has a price for the flag to gate.
			show(
				form.querySelector( '.rule_allow_line_discount' ),
				'discount' !== type
			);
		};

		targetType.addEventListener( 'change', applyTarget );
		amountType.addEventListener( 'change', applyAmount );

		const open = ( rule ) => {
			fillRuleForm( form, rule );
			clearFeedback( feedback );
			applyTarget();
			title.textContent = rule
				? __( 'Edit rule', 'businesscentralconnector' )
				: __( 'Add rule', 'businesscentralconnector' );
			form.hidden = false;
			// Not the hidden attribute: core's `.wp-core-ui .button` sets
			// display, and an author rule beats the UA sheet's [hidden].
			show( addBtn, false );
		};

		const close = () => {
			form.hidden = true;
			show( addBtn, true );
		};

		if ( addBtn ) {
			addBtn.addEventListener( 'click', () => open( null ) );
		}
		if ( cancelBtn ) {
			cancelBtn.addEventListener( 'click', close );
		}

		// The asset name and the Edit action both open the form; the rule's
		// payload rides on their row.
		root.querySelectorAll( '.bccentralconnector-rule-edit' ).forEach( ( link ) => {
			link.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				open( JSON.parse( link.closest( 'tr' ).dataset.rule ) );
			} );
		} );

		root.querySelectorAll( '.bccentralconnector-rule-delete' ).forEach( ( link ) => {
			link.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				deleteRule( listId, parseInt( link.dataset.ruleId, 10 ) );
			} );
		} );

		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', () =>
				saveRule( form, listId, feedback )
			);
		}
	}

	/**
	 * Point a WooCommerce product search field at one product, or clear it.
	 *
	 * The field is a select2 widget that renders only the options its select
	 * carries — search results are fetched, never pre-loaded — so re-selecting a
	 * stored id means writing the option ourselves. The change event is what
	 * select2 listens on to redraw; jQuery's handlers see a native one.
	 *
	 * @param {HTMLSelectElement|null} select The search field.
	 * @param {number}                 id     Product or variation id, 0 to clear.
	 * @param {string}                 label  How the product should read.
	 */
	function setProductSearch( select, id, label ) {
		if ( ! select ) {
			return;
		}

		select.innerHTML = '';

		if ( id ) {
			const option = document.createElement( 'option' );
			option.value = String( id );
			option.textContent = label || `#${ id }`;
			option.selected = true;
			select.appendChild( option );
		}

		select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	/**
	 * Populate the rule form from a stored rule (or blank for a new one).
	 *
	 * @param {HTMLElement} form The rule form.
	 * @param {Object|null} rule The rule payload, or null.
	 */
	function fillRuleForm( form, rule ) {
		const set = ( name, value ) => {
			const el = form.querySelector( `[name="${ name }"]` );
			if ( el ) {
				el.value = null === value || undefined === value ? '' : value;
			}
		};

		const setChecked = ( name, on ) => {
			const el = form.querySelector( `[name="${ name }"]` );
			if ( el ) {
				el.checked = on;
			}
		};

		set( 'rule_id', rule ? rule.id : '' );
		set( 'target_type', rule ? rule.target_type : 'product' );
		setProductSearch(
			form.querySelector( '[name="target_id"]' ),
			rule ? rule.target_id : 0,
			rule ? rule.target_label : ''
		);
		set( 'discount_class', rule ? rule.discount_class : '' );
		set( 'amount_type', rule ? rule.amount_type : 'price' );
		set( 'unit_price', rule ? rule.unit_price : '' );
		set( 'line_discount_pct', rule ? rule.line_discount_pct : '' );
		set( 'min_quantity', rule ? rule.min_quantity : '0' );

		// A stored rule shows its own flag; a new one opens on the list's, which
		// is what it would inherit if the form did not post it.
		setChecked(
			'rule_allow_line_discount',
			rule
				? rule.allow_line_discount
				: '1' === form.dataset.defaultLineDisc
		);
	}

	/**
	 * Collect the rule form into a REST payload.
	 *
	 * @param {HTMLElement} form The rule form.
	 * @return {Object} The rule payload.
	 */
	function rulePayload( form ) {
		const targetType = val( form, 'target_type' );
		const amountType = form.querySelector( '[name="amount_type"]' ).value;
		const isClass = 'discount_class' === targetType;
		const isBroad = isClass || 'all_products' === targetType;

		const data = {
			target_type: targetType,
			amount_type: amountType,
			min_quantity: val( form, 'min_quantity' ) || '0',
			unit_price:
				'discount' === amountType
					? null
					: val( form, 'unit_price' ) || null,
			line_discount_pct:
				'price' === amountType
					? null
					: val( form, 'line_discount_pct' ) || null,
		};

		// Both addressing fields go on every write, the unused one cleared: an
		// update merges over the stored row, so omitting one would leave the old
		// value behind and RuleValidator::check_target_shape() would reject the
		// merge for carrying both.
		data.target_id = isBroad
			? 0
			: parseInt( val( form, 'target_id' ), 10 ) || 0;
		data.discount_class = isClass ? val( form, 'discount_class' ) : '';

		// The allow-line-discount flag gates what may apply on top of a price this
		// rule sets, so a pure discount rule has none to gate — and the API rejects
		// the field there rather than ignoring it (RuleValidator::check_flags).
		if ( 'discount' !== amountType ) {
			data.allow_line_discount = checked(
				form,
				'rule_allow_line_discount'
			);
		}

		return data;
	}

	/**
	 * Save the rule form — create or update — then reload.
	 *
	 * @param {HTMLElement} form     The rule form.
	 * @param {number}      listId   The list id.
	 * @param {HTMLElement} feedback The feedback node.
	 */
	async function saveRule( form, listId, feedback ) {
		const ruleId = parseInt( val( form, 'rule_id' ), 10 ) || 0;
		const data = rulePayload( form );
		const options = ruleId
			? {
					path: `${ base }/${ listId }/rules/${ ruleId }`,
					method: 'PUT',
					data,
			  }
			: { path: `${ base }/${ listId }/rules`, method: 'POST', data };

		const result = await write( options, feedback );
		if ( result ) {
			reload();
		}
	}

	/**
	 * Delete a rule after confirmation, then reload.
	 *
	 * @param {number} listId The list id.
	 * @param {number} ruleId The rule id.
	 */
	async function deleteRule( listId, ruleId ) {
		if (
			! window.confirm(
				__( 'Delete this rule?', 'businesscentralconnector' )
			)
		) {
			return;
		}
		const deleted = await write(
			{
				path: `${ base }/${ listId }/rules/${ ruleId }`,
				method: 'DELETE',
			},
			null
		);
		if ( deleted ) {
			reload();
		}
	}

	/* ------------------------------------------------------------------ *
	 * List editor: the "Verify & activate rules" bar (PRC-R-020).
	 * ------------------------------------------------------------------ */

	/**
	 * Wire the verify bar to re-activate the list's draft rules.
	 *
	 * The bar names every draft rule, so it asks for every one of them — which
	 * on a generated list is more than one request may carry. It goes through
	 * the same {@link runBatch} the bulk toolbar uses rather than posting the
	 * whole set: that splits it at the cap and reports what each rule did, so a
	 * rule the check refused is named instead of quietly reloading still-draft.
	 *
	 * @param {HTMLElement} root   The editor root.
	 * @param {number}      listId The list id.
	 */
	function bindVerify( root, listId ) {
		const runBtn = root.querySelector( '[data-bccentralconnector-verify-run]' );
		if ( ! runBtn ) {
			return;
		}

		runBtn.addEventListener( 'click', async () => {
			const items = Array.from(
				root.querySelectorAll( '[data-rule-status="draft"]' )
			).map( ( row ) => ( {
				id: parseInt( row.dataset.ruleId, 10 ),
				label: ruleLabel( row ),
				url: '',
			} ) );

			if ( ! items.length ) {
				reload();
				return;
			}

			await runBatch(
				`${ base }/${ listId }/rules/batch`,
				'update',
				items.map( ( item ) => ( {
					id: item.id,
					status: 'active',
				} ) ),
				items
			);
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Quick Edit and bulk actions (PRC-R-033).
	 * ------------------------------------------------------------------ */

	/**
	 * Where a bulk run's summary waits for the reload that follows it.
	 */
	const SUMMARY_KEY = 'bccentralconnectorBulkSummary';

	/**
	 * Remember a bulk run's outcome across the reload.
	 *
	 * Reloading is how every write on these screens gets its fresh state back
	 * from the server, and a summary rendered before it would be thrown away by
	 * it. Session storage outlives the reload and nothing else does.
	 *
	 * @param {Object} summary The run's outcome.
	 */
	function stashSummary( summary ) {
		try {
			window.sessionStorage.setItem(
				SUMMARY_KEY,
				JSON.stringify( summary )
			);
		} catch {
			// A browser refusing session storage costs the summary, never the
			// writes — those already landed.
		}
	}

	/**
	 * Render the summary a bulk run left behind, if there is one.
	 */
	function renderSummary() {
		let summary = null;

		try {
			const stored = window.sessionStorage.getItem( SUMMARY_KEY );
			window.sessionStorage.removeItem( SUMMARY_KEY );
			summary = stored ? JSON.parse( stored ) : null;
		} catch {
			return;
		}

		const wrap = document.querySelector( '.bccentralconnector-pricing' );

		if ( ! summary || ! wrap ) {
			return;
		}

		const rejected = summary.rejected || [];
		const notice = document.createElement( 'div' );
		notice.className = rejected.length
			? 'notice notice-warning bccentralconnector-bulk-summary'
			: 'notice notice-success bccentralconnector-bulk-summary';

		const heading = document.createElement( 'p' );
		heading.textContent = sprintf(
			/* translators: 1: number of items the action applied to, 2: number of items it was asked to apply to. */
			__( 'Applied to %1$d of %2$d.', 'businesscentralconnector' ),
			summary.total - rejected.length,
			summary.total
		);
		notice.appendChild( heading );

		if ( rejected.length ) {
			const list = document.createElement( 'ul' );

			rejected.forEach( ( item ) => {
				const entry = document.createElement( 'li' );

				if ( item.url ) {
					const link = document.createElement( 'a' );
					link.href = item.url;
					link.textContent = item.label;
					entry.appendChild( link );
					entry.appendChild(
						document.createTextNode( ' — ' + item.message )
					);
				} else {
					entry.textContent = item.label + ' — ' + item.message;
				}

				list.appendChild( entry );
			} );

			notice.appendChild( list );
		}

		wrap.insertBefore( notice, wrap.firstChild );
	}

	/**
	 * The checked rows of a grid, in table order.
	 *
	 * Document order is table order, which is what makes bulk list activation
	 * validate each list against the ones activated before it (AC-065).
	 *
	 * @param {HTMLElement} root     Container holding the checkboxes.
	 * @param {string}      selector Checkbox selector.
	 * @param {Function}    describe Maps a checked box to its summary entry.
	 * @return {Array} The selected items, in table order.
	 */
	function selection( root, selector, describe ) {
		return Array.from( root.querySelectorAll( selector ) )
			.filter( ( box ) => box.checked )
			.map( describe );
	}

	/**
	 * Items one batch request may carry, mirroring BatchHandler::MAX_ITEMS.
	 *
	 * A request over the cap is refused whole, with a 413 — so a selection over
	 * it is split here rather than handed to the server to reject. The rules
	 * grid is not paged, so select-all on a generated list reaches this.
	 */
	const BATCH_LIMIT = 100;

	/**
	 * Send a batch operation and stash its per-item outcome.
	 *
	 * Shared by the bulk toolbars and the verify bar — every screen control that
	 * writes more than one row at a time. The batch endpoints degrade per item
	 * (PRC-R-026), so a rejected row is reported in place instead of aborting the
	 * run, which is exactly the accept/reject-with-a-summary behaviour PRC-R-033
	 * asks of bulk actions.
	 *
	 * A selection over the cap goes as several requests, awaited one after the
	 * other. Sequential is not an accident: chunk n+1 is validated against what
	 * chunk n did, which is the same table-order guarantee that holds within a
	 * single request (AC-065).
	 *
	 * @param {string} path      Batch endpoint path.
	 * @param {string} operation Operation key: the body key, and the key the results come back under.
	 * @param {Array}  payload   Per-item bodies, aligned with `items`.
	 * @param {Array}  items     The selection, in the order it is sent.
	 */
	async function runBatch( path, operation, payload, items ) {
		const rejected = [];

		for ( let start = 0; start < items.length; start += BATCH_LIMIT ) {
			const chunk = payload.slice( start, start + BATCH_LIMIT );
			const results = await write(
				{ path, method: 'POST', data: { [ operation ]: chunk } },
				null
			);

			// A whole chunk that failed is not a per-item rejection: `write` has
			// already reported it, and going on would send later chunks against
			// state the failed one was supposed to have produced.
			if ( ! results ) {
				return;
			}

			( results[ operation ] || [] ).forEach( ( result, index ) => {
				const item = items[ start + index ];

				if ( result && result.error && item ) {
					rejected.push(
						Object.assign( {}, item, {
							message: result.error.message,
						} )
					);
				}
			} );
		}

		stashSummary( { total: items.length, rejected } );
		reload();
	}

	/**
	 * Wire a select-all checkbox to the row checkboxes below it.
	 *
	 * @param {HTMLElement} root        Container holding both.
	 * @param {string}      allSelector Select-all checkbox selector.
	 * @param {string}      rowSelector Row checkbox selector.
	 */
	function bindSelectAll( root, allSelector, rowSelector ) {
		const all = root.querySelector( allSelector );

		if ( ! all ) {
			return;
		}

		all.addEventListener( 'change', () => {
			root.querySelectorAll( rowSelector ).forEach( ( box ) => {
				box.checked = all.checked;
			} );
		} );
	}

	/**
	 * Apply a bulk action to the selected price lists.
	 *
	 * @param {string}      action The chosen action.
	 * @param {HTMLElement} form   The list table's form.
	 */
	async function listBulk( action, form ) {
		const items = selection(
			form,
			'input[name="price-list[]"]',
			( box ) => {
				const title = box.closest( 'tr' ).querySelector( '.row-title' );

				return {
					id: parseInt( box.value, 10 ),
					label: title ? title.textContent : box.value,
					url: title ? title.href : '',
				};
			}
		);

		if ( ! items.length ) {
			return;
		}

		if ( 'delete' === action ) {
			if (
				! window.confirm(
					__(
						'Delete the selected price lists and their rules?',
						'businesscentralconnector'
					)
				)
			) {
				return;
			}

			await runBatch(
				`${ base }/batch`,
				'delete',
				items.map( ( item ) => item.id ),
				items
			);
			return;
		}

		if (
			'deactivate' === action &&
			! window.confirm(
				__(
					'Deactivate the selected price lists? Any that are active stop applying to shoppers.',
					'businesscentralconnector'
				)
			)
		) {
			return;
		}

		const status = 'activate' === action ? 'active' : 'inactive';

		await runBatch(
			`${ base }/batch`,
			'update',
			items.map( ( item ) => ( { id: item.id, status } ) ),
			items
		);
	}

	/**
	 * Wire the price-list table's bulk actions.
	 *
	 * Core renders the dropdown and its Apply button; the click is taken over
	 * here so the writes go through the REST API like every other write on
	 * these screens (plan D-9) rather than a second server-side handler.
	 */
	function bindListBulk() {
		const table = document.querySelector( '.wp-list-table.price-lists' );
		const form = table ? table.closest( 'form' ) : null;

		if ( ! form ) {
			return;
		}

		bindSelectAll( form, '#cb-select-all-1', 'input[name="price-list[]"]' );

		form.querySelectorAll( '.bulkactions' ).forEach( ( actions ) => {
			const apply = actions.querySelector( '.button.action' );
			const select = actions.querySelector( 'select' );

			if ( ! apply || ! select ) {
				return;
			}

			apply.addEventListener( 'click', ( event ) => {
				event.preventDefault();

				if ( '-1' !== select.value ) {
					listBulk( select.value, form );
				}
			} );
		} );
	}

	/**
	 * The asset name of a rule row: its name only, never the row actions under it.
	 *
	 * @param {HTMLElement} row A rules-grid row.
	 * @return {string} The rule's asset label.
	 */
	function ruleLabel( row ) {
		const name = row.querySelector( 'td strong' );

		return name ? name.textContent : '';
	}

	/**
	 * Apply a bulk action to the selected rules.
	 *
	 * "Activate" re-runs duplicate validation once, at the end, over the whole
	 * list — the only ordering under which a rule set that is valid together,
	 * but not one rule at a time, can be activated (PRC-R-020). What comes out
	 * of draft is the selection alone; the drafts beside it are context for the
	 * check, not prices anyone asked to publish. The option is rendered only on
	 * an active list, since a rule is active only while its list is.
	 *
	 * @param {string}      action The chosen action.
	 * @param {HTMLElement} root   The editor root.
	 * @param {number}      listId The list id.
	 */
	async function ruleBulk( action, root, listId ) {
		const items = selection( root, '.bccentralconnector-rule-select', ( box ) => ( {
			id: parseInt( box.value, 10 ),
			label: ruleLabel( box.closest( 'tr' ) ),
			url: '',
		} ) );

		if ( ! items.length ) {
			return;
		}

		const path = `${ base }/${ listId }/rules/batch`;

		if ( 'delete' === action ) {
			if (
				! window.confirm(
					__(
						'Delete the selected rules?',
						'businesscentralconnector'
					)
				)
			) {
				return;
			}

			await runBatch(
				path,
				'delete',
				items.map( ( item ) => item.id ),
				items
			);
			return;
		}

		const status = 'activate' === action ? 'active' : 'draft';

		await runBatch(
			path,
			'update',
			items.map( ( item ) => ( { id: item.id, status } ) ),
			items
		);
	}

	/**
	 * Wire the rules grid's bulk actions.
	 *
	 * @param {HTMLElement} root   The editor root.
	 * @param {number}      listId The list id.
	 */
	function bindRuleBulk( root, listId ) {
		const apply = root.querySelector( '[data-bccentralconnector-rules-apply]' );
		const select = root.querySelector( '[data-bccentralconnector-rules-bulk]' );

		if ( ! apply || ! select ) {
			return;
		}

		bindSelectAll( root, '[data-bccentralconnector-rules-all]', '.bccentralconnector-rule-select' );

		apply.addEventListener( 'click', () => {
			if ( '' !== select.value ) {
				ruleBulk( select.value, root, listId );
			}
		} );
	}

	/**
	 * Wire inline Quick Edit on the rules grid.
	 *
	 * Scalar amounts only, and only the ones the rule's type carries — the
	 * row's own stored payload, the one the full form reads, says which those
	 * are. The write is the same PUT the full form makes, so it runs the same
	 * validation and the same PRC-R-020 flip to draft.
	 *
	 * @param {HTMLElement} root   The editor root.
	 * @param {number}      listId The list id.
	 */
	function bindQuickEdit( root, listId ) {
		const editor = root.querySelector( '[data-bccentralconnector-quick-edit]' );

		if ( ! editor ) {
			return;
		}

		const feedback = editor.querySelector( '[data-bccentralconnector-quick-feedback]' );
		let current = null;

		const show = ( selector, on ) => {
			const el = editor.querySelector( selector );
			if ( el ) {
				el.style.display = on ? '' : 'none';
			}
		};

		const set = ( name, value ) => {
			const el = editor.querySelector( `[name="${ name }"]` );
			if ( el ) {
				el.value = null === value || undefined === value ? '' : value;
			}
		};

		const open = ( row ) => {
			if ( ! row.dataset.rule ) {
				return;
			}

			current = JSON.parse( row.dataset.rule );

			set( 'quick_unit_price', current.unit_price );
			set( 'quick_line_discount_pct', current.line_discount_pct );
			set( 'quick_min_quantity', current.min_quantity );

			show(
				'.bccentralconnector-quick-unit-price',
				'discount' !== current.amount_type
			);
			show( '.bccentralconnector-quick-discount', 'price' !== current.amount_type );

			clearFeedback( feedback );
			row.after( editor );
			editor.hidden = false;
		};

		root.querySelectorAll( '.bccentralconnector-rule-quick-edit' ).forEach(
			( link ) => {
				link.addEventListener( 'click', ( event ) => {
					event.preventDefault();
					open( link.closest( 'tr' ) );
				} );
			}
		);

		editor
			.querySelector( '[data-bccentralconnector-quick-cancel]' )
			.addEventListener( 'click', () => {
				editor.hidden = true;
				current = null;
			} );

		editor
			.querySelector( '[data-bccentralconnector-quick-save]' )
			.addEventListener( 'click', async () => {
				if ( ! current ) {
					return;
				}

				const data = {
					min_quantity: val( editor, 'quick_min_quantity' ) || '0',
				};

				if ( 'discount' !== current.amount_type ) {
					data.unit_price = val( editor, 'quick_unit_price' ) || null;
				}

				if ( 'price' !== current.amount_type ) {
					data.line_discount_pct =
						val( editor, 'quick_line_discount_pct' ) || null;
				}

				const result = await write(
					{
						path: `${ base }/${ listId }/rules/${ current.id }`,
						method: 'PUT',
						data,
					},
					feedback
				);

				if ( result ) {
					reload();
				}
			} );
	}

	/* ------------------------------------------------------------------ *
	 * Price preview (PRC-UI-004): a read, rendered from GET /resolve.
	 * ------------------------------------------------------------------ */

	/**
	 * Build the query the preview asks the resolve endpoint.
	 *
	 * @param {HTMLElement} root The preview root.
	 * @return {Object} Query arguments for GET /resolve.
	 */
	function previewQuery( root ) {
		const previewAs = val( root, 'preview_as' );

		return {
			product_id: val( root, 'product_id' ),
			variation_id: val( root, 'variation_id' ) || 0,
			quantity: val( root, 'quantity' ) || '1',
			date: val( root, 'date' ),
			customer_id:
				'customer' === previewAs ? val( root, 'customer_id' ) : 0,
			pricing_group:
				'group' === previewAs ? val( root, 'pricing_group' ) : '',
			line_discount_group:
				'group' === previewAs ? val( root, 'line_discount_group' ) : '',
			candidate_status: checked( root, 'candidate_status' )
				? 'all'
				: 'active',
		};
	}

	/**
	 * What a candidate offers, in the units it competes in.
	 *
	 * A price rule competes on its net at the *resolved* discount — the one this
	 * shopper actually gets — or on its plain price when it allows no line
	 * discount; never on its own discount. A discount-only rule has no price to
	 * net, so it shows the percentage it would take off instead of an empty cell.
	 *
	 * @param {Object} candidate One reported candidate.
	 * @return {string} The net amount, a signed percentage, or an em dash.
	 */
	function candidateOffer( candidate ) {
		if ( null !== candidate.net ) {
			return candidate.net;
		}

		// Zero is a value, not an absence: a 0% rule is a real candidate that can
		// shadow a lower level and resolve as the discount (PRC-AC-072), so it
		// reads as "−0.00%" here and never as "nothing offered".
		return null === candidate.line_discount_pct ||
			undefined === candidate.line_discount_pct
			? '—'
			: `−${ formatPct( Number( candidate.line_discount_pct ) ) }%`;
	}

	/**
	 * One allow-discount flag of a candidate, as the rules table words it.
	 *
	 * Null means the rule sets no price for the flag to gate (a discount-only
	 * rule), which reads the same as "not allowed" here — an em dash either way.
	 *
	 * @param {boolean|null} allowed The reported flag.
	 * @return {string} "Yes" or an em dash.
	 */
	function flagLabel( allowed ) {
		return allowed ? __( 'Yes', 'businesscentralconnector' ) : '—';
	}

	/**
	 * A stored percentage at display precision.
	 *
	 * Percentages are stored with four decimals like every other amount, which
	 * the admin never needs to see — two matches the money beside them.
	 *
	 * @param {string|number} value Stored percentage.
	 * @return {string} The percentage at two decimals.
	 */
	function formatPct( value ) {
		return Number( value ).toFixed( 2 );
	}

	/**
	 * How the price was arrived at, in one sentence.
	 *
	 * Price and discount are two separate contests, so a rule can win the
	 * discount while the price still falls back to the store's own — saying "no
	 * rule matched" there would contradict the table right below it. The store
	 * price is the sale price while a native sale runs, the regular one
	 * otherwise (PRC-R-009); a rule price never competes with either
	 * (PRC-R-012).
	 *
	 * @param {Object} resolution The /resolve response.
	 * @return {string} The summary line.
	 */
	function summaryFor( resolution ) {
		if ( ! resolution.is_priced ) {
			return __(
				'No rule matched and this item has no regular price — nothing to resolve.',
				'businesscentralconnector'
			);
		}

		if ( resolution.price_rule_id && resolution.discount_rule_id ) {
			return __(
				'Resolved from a price rule, with a line discount applied.',
				'businesscentralconnector'
			);
		}

		if ( resolution.price_rule_id ) {
			return __(
				'Resolved from a price rule.',
				'businesscentralconnector'
			);
		}

		if ( resolution.discount_rule_id ) {
			return __(
				'No price rule matched — the store price, with a line discount from a rule.',
				'businesscentralconnector'
			);
		}

		return __(
			'No rule matched — the store price applies.',
			'businesscentralconnector'
		);
	}

	/**
	 * Render the winner card and the candidates table.
	 *
	 * @param {HTMLElement} target     Node to render into.
	 * @param {Object}      resolution The /resolve response.
	 */
	function renderPreview( target, resolution ) {
		const heading = document.createElement( 'h2' );
		heading.className = 'bccentralconnector-preview-price';
		heading.textContent = resolution.is_priced
			? resolution.displayed_price
			: '—';

		const summary = document.createElement( 'p' );
		summary.className = 'description';

		summary.textContent = summaryFor( resolution );

		const table = document.createElement( 'table' );
		table.className = 'wp-list-table widefat striped';

		const head = document.createElement( 'tr' );
		[
			__( 'Rule', 'businesscentralconnector' ),
			__( 'Applies to', 'businesscentralconnector' ),
			__( 'Min qty', 'businesscentralconnector' ),
			__( 'Net at resolved discount', 'businesscentralconnector' ),
			__( 'Line disc', 'businesscentralconnector' ),
			__( 'Reason', 'businesscentralconnector' ),
		].forEach( ( label ) => {
			const cell = document.createElement( 'th' );
			cell.textContent = label;
			head.appendChild( cell );
		} );

		const header = document.createElement( 'thead' );
		header.appendChild( head );
		table.appendChild( header );

		const body = document.createElement( 'tbody' );

		resolution.candidates.forEach( ( candidate ) => {
			const row = document.createElement( 'tr' );
			row.dataset.ruleId = candidate.rule_id;

			// A discount-only rule wins its own contest, so it is a winner too.
			if ( candidate.is_price_winner || candidate.is_discount_winner ) {
				row.className = 'is-winner';
			}

			[
				candidate.label,
				candidate.applies_to,
				// Quantities are stored as DECIMAL(19,4); shoppers count in whole
				// units, so "1.0000" reads as 1.
				Math.round( Number( candidate.min_quantity ) ),
				candidateOffer( candidate ),
				flagLabel( candidate.allow_line_discount ),
				candidate.reason,
			].forEach( ( value ) => {
				const cell = document.createElement( 'td' );
				cell.textContent = value;
				row.appendChild( cell );
			} );
			body.appendChild( row );
		} );

		if ( ! resolution.candidates.length ) {
			const row = document.createElement( 'tr' );
			const cell = document.createElement( 'td' );
			cell.colSpan = 7;
			cell.textContent = __(
				'No candidate rules for this context.',
				'businesscentralconnector'
			);
			row.appendChild( cell );
			body.appendChild( row );
		}

		table.appendChild( body );

		target.textContent = '';
		target.className = 'postbox bccentralconnector-preview-result';
		target.append( heading, summary, table );
	}

	/**
	 * Wire the preview screen.
	 */
	function bindPreview() {
		const root = document.querySelector( '[data-bccentralconnector-preview]' );
		if ( ! root ) {
			return;
		}

		const as = root.querySelector( '[name="preview_as"]' );
		const toggle = () => {
			root.querySelector( '.bccentralconnector-preview-customer' ).style.display =
				'customer' === as.value ? '' : 'none';
			root.querySelectorAll( '.bccentralconnector-preview-group' ).forEach(
				( field ) => {
					field.style.display = 'group' === as.value ? '' : 'none';
				}
			);
		};
		as.addEventListener( 'change', toggle );
		toggle();

		const feedback = root.querySelector( '[data-bccentralconnector-preview-feedback]' );
		const target = root.querySelector( '[data-bccentralconnector-preview-result]' );

		root.querySelector( '[data-bccentralconnector-preview-run]' ).addEventListener(
			'click',
			async () => {
				const query = previewQuery( root );

				if ( ! query.product_id ) {
					feedback.textContent = __(
						'Enter a product id.',
						'businesscentralconnector'
					);
					feedback.classList.add( 'is-error' );
					return;
				}

				const path = `/${
					cfg.namespace
				}/resolve?${ new URLSearchParams( query ).toString() }`;
				const resolution = await write( { path }, feedback );

				if ( resolution ) {
					renderPreview( target, resolution );
				}
			}
		);
	}

	/* ------------------------------------------------------------------ *
	 * The three code registries: discount classes (PRC-UI-005) and the two
	 * customer-group registries (PRC-UI-007). One binder for all three — the
	 * screens are the same two-column shape and differ only in their endpoint
	 * and their wording, so a second copy could only drift.
	 * ------------------------------------------------------------------ */

	/**
	 * Wire one two-column registry screen against its endpoint.
	 *
	 * @param {Object} spec               What this registry is.
	 * @param {string} spec.selector      Attribute selector for the screen root.
	 * @param {string} spec.route         REST route base, relative to the namespace.
	 * @param {string} spec.prefix        Data-attribute prefix for the form nodes.
	 * @param {string} spec.missingCode   Message shown when the code field is empty.
	 * @param {string} spec.updateLabel   Save-button label while editing a row.
	 * @param {string} spec.confirmDelete Confirmation shown before a delete.
	 */
	function bindRegistry( spec ) {
		const root = document.querySelector( spec.selector );
		if ( ! root ) {
			return;
		}

		const registryBase = `/${ cfg.namespace }/${ spec.route }`;
		const feedback = root.querySelector(
			`[data-bccentralconnector-${ spec.prefix }-feedback]`
		);
		const codeInput = root.querySelector( '[name="code"]' );
		const nameInput = root.querySelector( '[name="name"]' );
		const saveBtn = root.querySelector(
			`[data-bccentralconnector-${ spec.prefix }-save]`
		);
		const cancelBtn = root.querySelector(
			`[data-bccentralconnector-${ spec.prefix }-cancel]`
		);
		const addLabel = saveBtn ? saveBtn.textContent : '';

		// Return the shared add/edit form to its "add a new row" state, so
		// clicking Edit is never a dead end that needs a page reload to leave.
		const resetForm = () => {
			codeInput.value = '';
			codeInput.readOnly = false;
			nameInput.value = '';
			clearFeedback( feedback );
			if ( saveBtn ) {
				saveBtn.textContent = addLabel;
			}
			if ( cancelBtn ) {
				cancelBtn.style.display = 'none';
			}
		};

		if ( cancelBtn ) {
			cancelBtn.addEventListener( 'click', resetForm );
		}

		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', async () => {
				const code = codeInput.value.trim();
				if ( ! code ) {
					feedback.textContent = spec.missingCode;
					feedback.classList.add( 'is-error' );
					return;
				}

				const result = await write(
					{
						path: registryBase,
						method: 'POST',
						data: { code, name: nameInput.value.trim() },
					},
					feedback
				);
				if ( result ) {
					reload();
				}
			} );
		}

		// Edit reuses the add form: the code becomes the (read-only) key and the
		// POST upserts its name — there is no separate update surface.
		root.querySelectorAll( `.bccentralconnector-${ spec.prefix }-edit` ).forEach(
			( link ) => {
				link.addEventListener( 'click', ( event ) => {
					event.preventDefault();
					clearFeedback( feedback );
					codeInput.value = link.dataset.code;
					codeInput.readOnly = true;
					nameInput.value = link.dataset.name || '';
					saveBtn.textContent = spec.updateLabel;
					if ( cancelBtn ) {
						cancelBtn.style.display = '';
					}
					nameInput.focus();
				} );
			}
		);

		// Delete: the server refuses a code something still references and the
		// error surfaces through the alert, so no client-side check is needed.
		// Addressed by id: a code may hold any character, `/` included.
		root.querySelectorAll( `.bccentralconnector-${ spec.prefix }-delete` ).forEach(
			( link ) => {
				link.addEventListener( 'click', async ( event ) => {
					event.preventDefault();
					if ( ! window.confirm( spec.confirmDelete ) ) {
						return;
					}
					const deleted = await write(
						{
							path: `${ registryBase }/${ link.dataset.id }`,
							method: 'DELETE',
						},
						null
					);
					if ( deleted ) {
						reload();
					}
				} );
			}
		);
	}

	/**
	 * Wire the Discount classes tab.
	 */
	function bindDiscountClasses() {
		bindRegistry( {
			selector: '[data-bccentralconnector-classes]',
			route: 'discount-classes',
			prefix: 'class',
			missingCode: __(
				'Enter a discount class code.',
				'businesscentralconnector'
			),
			updateLabel: __(
				'Update discount class',
				'businesscentralconnector'
			),
			confirmDelete: __(
				'Delete this discount class?',
				'businesscentralconnector'
			),
		} );
	}

	/**
	 * Wire whichever customer-group registry tab is on screen.
	 *
	 * The registry travels on the root's data attribute rather than being
	 * inferred from the URL: the two tabs render the identical markup, and the
	 * endpoint they write is the only thing that must not be guessed.
	 */
	function bindCustomerGroups() {
		const root = document.querySelector( '[data-bccentralconnector-groups]' );
		if ( ! root ) {
			return;
		}

		const isPricing = 'pricing' === root.dataset.registry;

		bindRegistry( {
			selector: '[data-bccentralconnector-groups]',
			route: isPricing ? 'pricing-groups' : 'line-discount-groups',
			prefix: 'group',
			missingCode: __(
				'Enter a group code.',
				'businesscentralconnector'
			),
			updateLabel: __( 'Update group', 'businesscentralconnector' ),
			confirmDelete: isPricing
				? __(
						'Delete this pricing group?',
						'businesscentralconnector'
				  )
				: __(
						'Delete this line discount group?',
						'businesscentralconnector'
				  ),
		} );
	}

	/**
	 * Wire the Generate rules dialog.
	 *
	 * The one form on these screens that posts to the server instead of calling
	 * the REST API: bulk authoring orchestrates server-side by decision (spec
	 * §5.4). So there is no write path here — only showing the fields the chosen
	 * source and mode actually use, and hiding the ones they do not.
	 */
	function bindGenerator() {
		const form = document.querySelector( '[data-bccentralconnector-generate]' );
		const openBtn = document.querySelector( '[data-bccentralconnector-generate-open]' );
		if ( ! form || ! openBtn ) {
			return;
		}

		const display = ( selector, on ) => {
			const el = form.querySelector( selector );
			if ( el ) {
				el.style.display = on ? '' : 'none';
			}
		};

		const source = form.querySelector( '[name="source"]' );
		const mode = form.querySelector( '[name="mode"]' );

		const apply = () => {
			const fromProducts = 'products' === source.value;
			// A copy always has unit prices for the factor to adjust; generation
			// only offers it in price mode. On a list whose audience fixes the
			// mode, `mode` is a hidden input carrying that fixed value.
			const wantsPrice = ! fromProducts || 'discount' !== mode.value;

			display( '.bccentralconnector-generate-products', fromProducts );
			display( '.bccentralconnector-generate-copy', ! fromProducts );
			display( '.bccentralconnector-generate-mode', fromProducts );
			display( '.bccentralconnector-generate-factor', wantsPrice );
			display( '.bccentralconnector-generate-rounding', wantsPrice );
			display(
				'.bccentralconnector-generate-discount',
				fromProducts && ! wantsPrice
			);
			// A copied rule keeps its own minimum quantity.
			display( '.bccentralconnector-generate-minqty', fromProducts );
		};

		source.addEventListener( 'change', apply );
		mode.addEventListener( 'change', apply );
		apply();

		openBtn.addEventListener( 'click', () => {
			form.hidden = false;
			// Not the hidden attribute: core's `.wp-core-ui .button` sets
			// display, and an author rule beats the UA sheet's [hidden].
			openBtn.style.display = 'none';
		} );

		form.querySelector( '[data-bccentralconnector-generate-cancel]' ).addEventListener(
			'click',
			() => {
				form.hidden = true;
				openBtn.style.display = '';
			}
		);
	}

	/**
	 * Start the customer search fields.
	 *
	 * The product fields need none of this: WooCommerce's `.wc-product-search`
	 * reads its ajax action off the markup, so pointing one at a different action
	 * is all it takes. `.wc-customer-search` hard-codes its action and labels
	 * every result by first and last name, so the customer fields carry our own
	 * class and are started here — the same selectWoo widget, the same
	 * `search-customers` nonce, aimed at the endpoint that labels by username.
	 */
	function bindCustomerSearch() {
		const params = window.wc_enhanced_select_params;
		const jq = window.jQuery;

		if ( ! params || ! jq || ! jq.fn.selectWoo ) {
			return;
		}

		jq( 'select.bccentralconnector-customer-search' ).each( function () {
			const select = this;

			jq( select ).selectWoo( {
				allowClear: true,
				placeholder: select.dataset.placeholder,
				minimumInputLength: 1,
				ajax: {
					url: params.ajax_url,
					dataType: 'json',
					delay: 250,
					data: ( query ) => ( {
						term: query.term,
						action: select.dataset.action,
						security: params.search_customers_nonce,
					} ),
					// The endpoint answers `{ id: label }`, the shape every
					// WooCommerce search uses.
					processResults: ( data ) => ( {
						results: Object.keys( data || {} ).map( ( id ) => ( {
							id,
							text: data[ id ],
						} ) ),
					} ),
					cache: true,
				},
			} );
		} );
	}

	wp.domReady( () => {
		renderSummary();
		bindListActions();
		bindListBulk();
		bindEditor();
		bindGenerator();
		bindPreview();
		bindDiscountClasses();
		bindCustomerGroups();
		bindCustomerSearch();
	} );
} )( window.wp );
