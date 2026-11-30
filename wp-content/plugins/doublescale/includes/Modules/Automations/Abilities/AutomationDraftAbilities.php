<?php
/**
 * Draft-only automation abilities, and the catalogs an agent needs to write one.
 *
 * @package DoubleScale\Modules\Automations
 */

namespace DoubleScale\Modules\Automations\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Abilities\BuilderDocument;
use DoubleScale\Core\Abilities\DraftThrottle;
use DoubleScale\Core\Abilities\SafeHtml;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Campaigns\Models\TemplateModel;
use DoubleScale\Modules\Automations\Models\AutomationModel;
use DoubleScale\Modules\Automations\Models\AutomationStepModel;
use DoubleScale\Modules\Automations\Services\ActionsManager;
use DoubleScale\Modules\Automations\Services\TriggersManager;
use DoubleScale\Modules\Automations\Services\VersionManager;

/**
 * Lets an agent build an automation, and only ever as a DRAFT.
 *
 * A workflow keeps running by itself against every contact that enters it, so
 * the dangerous moment is activation, not authoring. A draft is inert: the
 * trigger lookup only reads `active` workflows, so nobody is enrolled and no
 * step runs until a person switches it on in the app. That is enforced
 * structurally:
 *
 * - There is no `status` input anywhere. {@see self::create_automation()}
 *   writes the literal `draft`, and nothing an agent passes can change it.
 * - Updating refuses any workflow that is not a draft, so a workflow already
 *   running is never edited from here.
 * - Nothing is deleted. A mistaken step is corrected with `update_steps`;
 *   removing one is a person's job in the app.
 * - Only steps that do something are offered (actions and waits). Branches and
 *   goals are built in the app.
 */
final class AutomationDraftAbilities {

	/**
	 * Most steps accepted in one call.
	 *
	 * @var int
	 */
	private const MAX_STEPS = 25;

	/**
	 * Largest request, as JSON, accepted in one call's steps.
	 *
	 * @var int
	 */
	private const MAX_STEPS_BYTES = 500000;

	/**
	 * Action sources an agent may not place in a draft.
	 *
	 * `send_data` pushes contact data to a URL or a third party the agent
	 * names; `wp` changes WordPress users and roles. Either is a real harm if a
	 * reviewer activates the draft without reading it closely, so a person adds
	 * them in the app.
	 *
	 * @var array<int, string>
	 */
	private const BLOCKED_ACTION_SOURCES = array( 'send_data', 'wp' );

	/**
	 * Individual actions an agent may not place in a draft: they delete
	 * records, change a contact's consent status, or create discounts. Nothing
	 * in these abilities deletes or touches consent.
	 *
	 * @var array<int, string>
	 */
	private const BLOCKED_ACTIONS = array( 'delete_ticket', 'delete_task', 'change_contact_status', 'create_coupon' );

	/**
	 * Step settings that choose who an email appears to come from. The same
	 * rule as for campaigns: the sender is checked by a person in the app.
	 *
	 * @var array<int, string>
	 */
	private const SENDER_KEYS = array( 'from_email', 'from_name', 'reply_to' );

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'can_manage_all_automations' );

		$step_items = array(
			'type'       => 'object',
			'properties' => array(
				'action'   => array(
					'type'        => 'string',
					'description' => 'Action key from list-automation-actions, e.g. add_tags or send_email.',
				),
				'settings' => array(
					'type'        => 'object',
					'description' => 'Settings for the action, shaped by that action\'s settings_schema.',
				),
			),
			'required'   => array( 'action' ),
		);

		$list_properties = array(
			'search'              => array(
				'type'        => 'string',
				'description' => 'Match on key, name or description.',
			),
			'include_unavailable' => array(
				'type'        => 'boolean',
				'description' => 'Also list entries that need Pro or a plugin that is not active. They cannot be used until then.',
				'default'     => false,
			),
			'limit'               => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
			'offset'              => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
		);

		return array(
			'doublescale/list-automation-triggers' => array(
				'module_slug'      => 'automations',
				'label'            => __( 'List automation triggers', 'doublescale' ),
				'description'      => __( 'The events that can start an automation, with the settings each one takes. Use the key as the trigger when creating an automation. Read-only.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => $list_properties,
				),
				'execute_callback' => array( self::class, 'list_automation_triggers' ),
			),

			'doublescale/list-automation-actions'  => array(
				'module_slug'      => 'automations',
				'label'            => __( 'List automation actions', 'doublescale' ),
				'description'      => __( 'The steps an automation can run (add a tag, send an email, wait…), with the settings each one takes. Some actions only work with certain triggers, listed in required_triggers. An action with an empty settings_schema takes no settings through this tool, and one marked blocked (sending data out, changing users, deleting, changing consent) is added by a person in DoubleScale. Read-only.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => $list_properties,
				),
				'execute_callback' => array( self::class, 'list_automation_actions' ),
			),

			'doublescale/create-automation'        => array(
				'module_slug'      => 'automations',
				'label'            => __( 'Create an automation draft', 'doublescale' ),
				'description'      => __( 'Create an automation as a DRAFT. A draft does not run: no contact is enrolled and no step happens until a person opens it in DoubleScale, reviews it, and activates it there. This tool cannot activate an automation. Tell the user it was saved as a draft. Call list-automation-triggers and list-automation-actions first for valid keys and settings. Steps run in the order given.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'name'             => array(
							'type'        => 'string',
							'description' => 'Automation name.',
						),
						'trigger'          => array(
							'type'        => 'string',
							'description' => 'Trigger key from list-automation-triggers.',
						),
						'trigger_settings' => array(
							'type'        => 'object',
							'description' => 'Settings for the trigger, shaped by its settings_schema.',
						),
						'steps'            => array(
							'type'        => 'array',
							'description' => 'Steps in order. Up to 25.',
							'items'       => $step_items,
						),
					),
					'required'   => array( 'name', 'trigger' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						// A draft never runs, so it reaches no one.
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'create_automation' ),
			),

			'doublescale/update-automation'        => array(
				'module_slug'      => 'automations',
				'label'            => __( 'Update an automation draft', 'doublescale' ),
				'description'      => __( 'Change an automation that is still a DRAFT: rename it, change the trigger settings, add steps at the end (append_steps), or change the settings of an existing step (update_steps). Refuses an automation that is active, paused or inactive: those are edited by a person in the app. Cannot activate, reorder or remove anything.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'               => array(
							'type'        => 'integer',
							'description' => 'Automation id.',
						),
						'name'             => array(
							'type'        => 'string',
							'description' => 'New name.',
						),
						'trigger_settings' => array(
							'type'        => 'object',
							'description' => 'Replaces the trigger settings.',
						),
						'append_steps'     => array(
							'type'        => 'array',
							'description' => 'Steps to add after the existing ones. Up to 25.',
							'items'       => $step_items,
						),
						'update_steps'     => array(
							'type'        => 'array',
							'description' => 'Changes to existing steps: each has the step id and the settings to change. Other settings are kept.',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'id'       => array(
										'type'        => 'integer',
										'description' => 'Step id from get-automation.',
									),
									'settings' => array(
										'type'        => 'object',
										'description' => 'Settings to change.',
									),
								),
								'required'   => array( 'id', 'settings' ),
							),
						),
					),
					'required'   => array( 'id' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'update_automation' ),
			),
		);
	}

	/**
	 * List triggers.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_automation_triggers( $input ) {
		return self::list_catalog( 'triggers', (array) $input );
	}

	/**
	 * List actions.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_automation_actions( $input ) {
		return self::list_catalog( 'actions', (array) $input );
	}

	/**
	 * Create an automation draft.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_automation( $input ) {
		$input = (array) $input;

		$invalid = AbilityInput::required( $input, array( 'name', 'trigger' ) );
		if ( $invalid ) {
			return $invalid;
		}

		$name = self::clean_name( $input['name'] );
		if ( is_wp_error( $name ) ) {
			return $name;
		}

		$trigger = self::resolve_trigger( (string) $input['trigger'] );
		if ( is_wp_error( $trigger ) ) {
			return $trigger;
		}

		$trigger_settings = self::checked_settings( $input['trigger_settings'] ?? array(), $trigger['object']->get_attributes_schema(), 'trigger_settings' );
		if ( is_wp_error( $trigger_settings ) ) {
			return $trigger_settings;
		}

		$steps = self::resolve_steps( $input['steps'] ?? array(), (string) $input['trigger'], 'steps' );
		if ( is_wp_error( $steps ) ) {
			return $steps;
		}

		// Counted last, after every check, so a refused call costs nothing.
		$throttled = DraftThrottle::take();
		if ( $throttled ) {
			return $throttled;
		}

		$automation = null;

		try {
			$automation = AutomationModel::create(
				array(
					// The status is written here and nowhere else. No input can
					// reach it, which is what keeps this tool unable to start a
					// workflow.
					'status'     => 'draft',
					'name'       => $name,
					'trigger'    => (string) $input['trigger'],
					'settings'   => $trigger_settings,
					'created_by' => get_current_user_id() > 0 ? get_current_user_id() : null,
				)
			);

			if ( ! $automation ) {
				return self::failed();
			}

			$trigger['object']->set_settings( $automation );

			$created = self::add_steps( $automation, $steps, 1 );

			VersionManager::instance()->snapshot( $automation->id, __( 'Created by an AI agent', 'doublescale' ) );
		} catch ( \Throwable $e ) {
			// A half-built draft is worse than none. Only what this call just
			// created is removed: the automation, its steps, and the hidden
			// email templates those steps generated.
			if ( $automation && $automation->exists ) {
				$templates = array();
				foreach ( $automation->steps()->get() as $step ) {
					$settings  = is_array( $step->settings ) ? $step->settings : array();
					$generated = isset( $settings['template_ids'] ) && is_array( $settings['template_ids'] ) ? $settings['template_ids'] : array();
					foreach ( $generated as $template_id ) {
						$templates[] = (int) $template_id;
					}
				}

				$automation->delete();

				if ( array() !== $templates ) {
					TemplateModel::query()->whereIn( 'id', $templates )->where( 'hidden', 1 )->delete();
				}
			}

			throw $e;
		}

		return array(
			'created' => true,
			'id'      => (int) $automation->id,
			'name'    => (string) $automation->name,
			'status'  => 'draft',
			'trigger' => (string) $automation->trigger,
			'steps'   => $created,
			'running' => false,
			'notice'  => self::draft_notice(),
		);
	}

	/**
	 * Update an automation that is still a draft.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_automation( $input ) {
		$input = (array) $input;

		$invalid = AbilityInput::id( $input['id'] ?? null, 'id' );
		if ( $invalid ) {
			return $invalid;
		}

		$automation = AutomationModel::find( (int) $input['id'] );
		if ( ! $automation ) {
			return AbilityResult::not_found( __( 'Automation not found.', 'doublescale' ) );
		}

		if ( ! Permissions::can_edit_automation( $automation ) ) {
			return AbilityResult::forbidden( __( 'You may not change this automation.', 'doublescale' ) );
		}

		if ( 'draft' !== $automation->status ) {
			return new \WP_Error(
				'doublescale_automation_not_draft',
				sprintf(
					/* translators: %s: automation status, e.g. active. */
					__( 'This automation is "%s", not a draft, so it cannot be changed here. Editing a running automation changes what it does to every contact; a person does that in DoubleScale.', 'doublescale' ),
					(string) $automation->status
				),
				array( 'status' => 409 )
			);
		}

		$wanted = array_intersect( array( 'name', 'trigger_settings', 'append_steps', 'update_steps' ), array_keys( $input ) );
		if ( array() === $wanted ) {
			return new \WP_Error(
				'doublescale_nothing_to_update',
				__( 'Nothing to change. Provide at least one of name, trigger_settings, append_steps or update_steps.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		// Validate everything before changing anything, so a bad step does not
		// leave the draft half edited.
		$name = null;
		if ( array_key_exists( 'name', $input ) ) {
			$name = self::clean_name( $input['name'] );
			if ( is_wp_error( $name ) ) {
				return $name;
			}
		}

		// The trigger is only looked up when its settings are being changed. A
		// draft whose trigger has since become unavailable can still be
		// renamed or given steps.
		$trigger          = null;
		$trigger_settings = null;
		if ( array_key_exists( 'trigger_settings', $input ) ) {
			$trigger = self::resolve_trigger( (string) $automation->trigger );
			if ( is_wp_error( $trigger ) ) {
				return $trigger;
			}

			$trigger_settings = self::checked_settings( $input['trigger_settings'], $trigger['object']->get_attributes_schema(), 'trigger_settings' );
			if ( is_wp_error( $trigger_settings ) ) {
				return $trigger_settings;
			}
		}

		$appended = array();
		if ( array_key_exists( 'append_steps', $input ) ) {
			$appended = self::resolve_steps( $input['append_steps'], (string) $automation->trigger, 'append_steps' );
			if ( is_wp_error( $appended ) ) {
				return $appended;
			}
		}

		$changes = array();
		if ( array_key_exists( 'update_steps', $input ) ) {
			$changes = self::resolve_step_updates( $automation, $input['update_steps'] );
			if ( is_wp_error( $changes ) ) {
				return $changes;
			}
		}

		// What to put back if a write fails part way.
		$before_name     = (string) $automation->name;
		$before_settings = (array) $automation->settings;
		$before_steps    = array();
		foreach ( $changes as $change ) {
			$before_steps[ (int) $change['step']->id ] = (array) $change['step']->settings;
		}
		$created_ids = array();

		try {
			if ( null !== $name ) {
				$automation->name = $name;
			}

			if ( null !== $trigger_settings ) {
				// Merged, not replaced: the stored settings also hold keys the
				// trigger and the version history keep for themselves (a webhook
				// key, the undo cursor) that an agent never supplies.
				$automation->settings = array_merge( $before_settings, $trigger_settings );
			}

			$automation->save();

			if ( null !== $trigger ) {
				$trigger['object']->set_settings( $automation );
			}

			foreach ( $changes as $change ) {
				$change['step']->settings = $change['settings'];
				$change['step']->save();
			}

			$last = (int) $automation->steps()->where( 'status', '!=', AutomationStepModel::STATUS_DELETED )->max( 'order' );
			$new  = self::add_steps( $automation, $appended, $last + 1, $created_ids );

			VersionManager::instance()->snapshot( $automation->id, __( 'Updated by an AI agent', 'doublescale' ) );
		} catch ( \Throwable $e ) {
			// The edit was validated up front, so a failure here is rare. When
			// it happens, put the draft back as it was rather than leave it
			// half edited: the previous name and settings, the previous step
			// settings, and none of the steps this call added.
			$automation->name     = $before_name;
			$automation->settings = $before_settings;
			$automation->save();

			foreach ( $before_steps as $step_id => $settings ) {
				$step = AutomationStepModel::find( $step_id );
				if ( $step ) {
					$step->settings = $settings;
					$step->save();
				}
			}

			self::remove_steps( $created_ids );

			throw $e;
		}

		return array(
			'updated'       => true,
			'id'            => (int) $automation->id,
			'name'          => (string) $automation->name,
			'status'        => 'draft',
			'added_steps'   => $new,
			'changed_steps' => count( $changes ),
			'running'       => false,
			'notice'        => self::draft_notice(),
		);
	}

	/**
	 * What the agent is told about the result, and what it should tell the user.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	private static function draft_notice(): string {
		return __( 'Saved as a DRAFT automation. It is not running and no contact has been enrolled. Tell the user it is a draft: they need to open it in DoubleScale under Automations, review the steps, and activate it themselves.', 'doublescale' );
	}

	/**
	 * Build one page of the trigger or action catalog.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $kind  'triggers' or 'actions'.
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	private static function list_catalog( string $kind, array $input ): array {
		$limit  = AbilityResult::limit( $input, 20 );
		$offset = AbilityResult::offset( $input );
		$search = isset( $input['search'] ) ? strtolower( trim( (string) $input['search'] ) ) : '';
		$all    = ! empty( $input['include_unavailable'] );

		$matching = array();

		foreach ( self::catalog( $kind ) as $slug => $entry ) {
			if ( ! $all && ! $entry['available'] ) {
				continue;
			}

			if ( '' !== $search && false === strpos( strtolower( $slug . ' ' . $entry['label'] . ' ' . $entry['description'] ), $search ) ) {
				continue;
			}

			$matching[ $slug ] = $entry;
		}

		$total = count( $matching );
		$page  = array_slice( $matching, $offset, $limit, true );

		$items = array();
		foreach ( $page as $slug => $entry ) {
			$object = self::registered( $kind, (string) $slug );
			$schema = $object ? $object->get_attributes_schema() : array();

			$item = array(
				'key'             => (string) $slug,
				'label'           => $entry['label'],
				'description'     => $entry['description'],
				'group'           => $entry['group'],
				'available'       => $entry['available'],
				'settings_schema' => ! empty( $schema['properties'] ) ? $schema['properties'] : new \stdClass(),
			);

			if ( 'actions' === $kind ) {
				$item['required_triggers'] = $entry['required_triggers'];
				$item['blocked']           = ! empty( $entry['blocked'] );
			}

			$items[] = $item;
		}

		return AbilityResult::collection( $items, $total, $limit, $offset );
	}

	/**
	 * Flatten a manager's source tree into slug => entry.
	 *
	 * The tree is shaped for the editor's pickers (source > tab > group), so the
	 * entries are collected wherever they sit.
	 *
	 * @since 1.0.0
	 *
	 * @param string $kind 'triggers' or 'actions'.
	 * @return array<string, array<string, mixed>>
	 */
	private static function catalog( string $kind ): array {
		$tree = 'triggers' === $kind
			? TriggersManager::instance()->get_sources()
			: ActionsManager::instance()->get_sources();

		$found = array();
		self::collect( (array) $tree, $kind, array(), $found );

		if ( 'actions' === $kind ) {
			foreach ( array_keys( $found ) as $slug ) {
				if ( self::is_blocked_action( (string) $slug ) ) {
					$found[ $slug ]['blocked']   = true;
					$found[ $slug ]['available'] = false;
				}
			}
		}

		return $found;
	}

	/**
	 * Walk a source tree and gather the entries under `$kind` keys.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>                $node  Tree node.
	 * @param string                              $kind  'triggers' or 'actions'.
	 * @param array<int, string>                  $path  Labels walked so far.
	 * @param array<string, array<string, mixed>> $found Collected entries.
	 * @return void
	 */
	private static function collect( array $node, string $kind, array $path, array &$found, bool $disabled = false ): void {
		foreach ( $node as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			if ( $kind === $key ) {
				foreach ( $value as $slug => $definition ) {
					if ( ! is_array( $definition ) ) {
						continue;
					}

					// A whole group can be switched off (an integration that is
					// not connected), which the entries inside do not repeat.
					$unavailable = $disabled || ! empty( $definition['is_pro'] ) || ! empty( $definition['is_disabled'] );

					$found[ (string) $slug ] = array(
						'label'             => (string) ( $definition['label'] ?? $slug ),
						'description'       => wp_strip_all_tags( (string) ( $definition['description'] ?? '' ) ),
						'group'             => implode( ' > ', $path ),
						'available'         => ! $unavailable,
						'required_triggers' => array_values( array_map( 'strval', (array) ( $definition['required_triggers'] ?? array() ) ) ),
					);
				}
				continue;
			}

			$next = $path;
			if ( isset( $value['label'] ) && is_string( $value['label'] ) ) {
				$next[] = $value['label'];
			}

			self::collect( $value, $kind, $next, $found, $disabled || ! empty( $value['is_disabled'] ) );
		}
	}

	/**
	 * The registered trigger or action object for a key, or null.
	 *
	 * @since 1.0.0
	 *
	 * @param string $kind 'triggers' or 'actions'.
	 * @param string $slug Key.
	 * @return object|null
	 */
	private static function registered( string $kind, string $slug ) {
		if ( 'triggers' === $kind ) {
			$object = TriggersManager::instance()->get_trigger( $slug );
			return $object ? $object : null;
		}

		try {
			return ActionsManager::instance()->get_action( $slug );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Check a trigger key is real and usable.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Trigger key.
	 * @return array{object: object}|\WP_Error
	 */
	private static function resolve_trigger( string $slug ) {
		$object = self::registered( 'triggers', $slug );
		$entry  = self::catalog( 'triggers' )[ $slug ] ?? null;

		if ( ! $object || ! $entry ) {
			return new \WP_Error(
				'doublescale_unknown_trigger',
				sprintf(
					/* translators: %s: trigger key. */
					__( 'Unknown trigger "%s". Call list-automation-triggers for the keys that exist.', 'doublescale' ),
					$slug
				),
				array(
					'status' => 400,
					'field'  => 'trigger',
				)
			);
		}

		if ( ! $entry['available'] ) {
			return new \WP_Error(
				'doublescale_trigger_unavailable',
				sprintf(
					/* translators: %s: trigger key. */
					__( 'The trigger "%s" needs DoubleScale Pro or a plugin that is not active on this site.', 'doublescale' ),
					$slug
				),
				array(
					'status' => 400,
					'field'  => 'trigger',
				)
			);
		}

		return array( 'object' => $object );
	}

	/**
	 * Validate the steps of a request and prepare them for saving.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $raw     Raw steps input.
	 * @param string $trigger Trigger key the automation uses.
	 * @param string $field   Field name for messages.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private static function resolve_steps( $raw, string $trigger, string $field ) {
		if ( ! is_array( $raw ) ) {
			return self::bad_field( $field, __( 'must be an array of steps.', 'doublescale' ) );
		}

		if ( count( $raw ) > self::MAX_STEPS ) {
			return self::bad_field(
				$field,
				sprintf(
					/* translators: %d: maximum steps. */
					__( 'accepts at most %d steps per call.', 'doublescale' ),
					self::MAX_STEPS
				)
			);
		}

		if ( strlen( (string) wp_json_encode( $raw ) ) > self::MAX_STEPS_BYTES ) {
			return self::bad_field( $field, __( 'is too large. Send fewer or shorter steps.', 'doublescale' ) );
		}

		$actions  = self::catalog( 'actions' );
		$resolved = array();

		foreach ( array_values( $raw ) as $index => $step ) {
			$where = sprintf( '%s[%d]', $field, $index );

			if ( ! is_array( $step ) || empty( $step['action'] ) || ! is_string( $step['action'] ) ) {
				return self::bad_field( $where, __( 'needs an action key.', 'doublescale' ) );
			}

			$slug   = $step['action'];
			$object = self::registered( 'actions', $slug );
			$entry  = $actions[ $slug ] ?? null;

			if ( ! $object || ! $entry ) {
				return new \WP_Error(
					'doublescale_unknown_action',
					sprintf(
						/* translators: 1: step position, 2: action key. */
						__( 'Step %1$s: unknown action "%2$s". Call list-automation-actions for the keys that exist.', 'doublescale' ),
						$where,
						$slug
					),
					array(
						'status' => 400,
						'field'  => $where,
					)
				);
			}

			if ( ! empty( $entry['blocked'] ) ) {
				return self::bad_field(
					$where,
					sprintf(
						/* translators: %s: action key. */
						__( 'uses "%s", which an agent cannot add: it sends data out, changes users, deletes records or changes consent. Ask the user to add that step in DoubleScale.', 'doublescale' ),
						$slug
					)
				);
			}

			if ( ! $entry['available'] ) {
				return self::bad_field(
					$where,
					sprintf(
						/* translators: %s: action key. */
						__( 'uses "%s", which needs DoubleScale Pro or a plugin that is not active on this site.', 'doublescale' ),
						$slug
					)
				);
			}

			if ( array() !== $entry['required_triggers'] && ! in_array( $trigger, $entry['required_triggers'], true ) ) {
				return self::bad_field(
					$where,
					sprintf(
						/* translators: 1: action key, 2: comma-separated trigger keys. */
						__( 'uses "%1$s", which only works with these triggers: %2$s.', 'doublescale' ),
						$slug,
						implode( ', ', $entry['required_triggers'] )
					)
				);
			}

			$settings = self::checked_step_settings( $step['settings'] ?? array(), $object->get_attributes_schema(), $where . '.settings' );
			if ( is_wp_error( $settings ) ) {
				return $settings;
			}

			// The email step's body is saved in the builder's own structure,
			// so the person reviewing the draft sees it in the editor.
			if ( 'send_email' === $slug && isset( $settings['body'] ) && is_string( $settings['body'] ) ) {
				$settings['body'] = BuilderDocument::from_html( $settings['body'] );
			}

			$resolved[] = array(
				'action'   => $slug,
				'type'     => ( isset( $object->group ) && 'delay' === $object->group ) ? 'delay' : 'action',
				'label'    => (string) $object->name,
				'settings' => $settings,
			);
		}

		return $resolved;
	}

	/**
	 * Validate edits to existing steps.
	 *
	 * @since 1.0.0
	 *
	 * @param AutomationModel $automation Draft automation.
	 * @param mixed           $raw        Raw update_steps input.
	 * @return array<int, array{step: AutomationStepModel, settings: array<string, mixed>}>|\WP_Error
	 */
	private static function resolve_step_updates( AutomationModel $automation, $raw ) {
		if ( ! is_array( $raw ) ) {
			return self::bad_field( 'update_steps', __( 'must be an array.', 'doublescale' ) );
		}

		if ( count( $raw ) > self::MAX_STEPS ) {
			return self::bad_field( 'update_steps', __( 'accepts at most 25 changes per call.', 'doublescale' ) );
		}

		$out = array();

		foreach ( array_values( $raw ) as $index => $change ) {
			$where = sprintf( 'update_steps[%d]', $index );

			if ( ! is_array( $change ) || ! isset( $change['id'] ) || ! is_array( $change['settings'] ?? null ) ) {
				return self::bad_field( $where, __( 'needs an id and a settings object.', 'doublescale' ) );
			}

			$step = $automation->steps()
				->where( 'id', (int) $change['id'] )
				->where( 'status', '!=', AutomationStepModel::STATUS_DELETED )
				->first();

			if ( ! $step || ! in_array( $step->type, array( 'action', 'delay' ), true ) ) {
				return new \WP_Error(
					'doublescale_unknown_step',
					sprintf(
						/* translators: 1: step position, 2: step id. */
						__( '%1$s: step %2$s is not an editable step of this automation. Call get-automation for its step ids.', 'doublescale' ),
						$where,
						(string) (int) $change['id']
					),
					array(
						'status' => 400,
						'field'  => $where,
					)
				);
			}

			$object = self::registered( 'actions', (string) $step->action );
			$schema = $object ? $object->get_attributes_schema() : array();

			$current = is_array( $step->settings ) ? $step->settings : array();

			$declared = (array) ( $schema['properties'] ?? array() );

			$refused = self::reject_sender_keys( $change['settings'], $where . '.settings' );
			if ( ! $refused ) {
				$refused = self::reject_reserved_keys( $change['settings'], $declared, $where . '.settings' );
			}
			if ( $refused ) {
				return $refused;
			}

			if ( array() === $declared && array() !== $change['settings'] ) {
				return self::bad_field( $where . '.settings', __( 'takes no settings through this tool. Configure it in DoubleScale.', 'doublescale' ) );
			}

			// Nothing declared and nothing sent: there is nothing to change.
			if ( array() === $declared ) {
				continue;
			}

			// Name a mistyped key before anything else, so the message lists
			// what the action accepts.
			$unknown = array_diff( array_keys( $change['settings'] ), array_keys( $declared ) );
			if ( array() !== $declared && array() !== $unknown ) {
				return self::unknown_keys( $where . '.settings', $unknown, array_keys( $declared ) );
			}

			// Check the step as it will be stored. A change names only the keys
			// it touches, so required settings are judged on the merged result
			// rather than on the change. The step also carries bookkeeping keys
			// of its own (the display label, generated template ids) that an
			// agent never supplies and the schema does not know, so only the
			// declared keys are validated.
			$merged  = array_merge( self::coerce_stored( $current, $declared ), self::clean_strings( $change['settings'] ) );
			$subject = array() === $declared ? $merged : array_intersect_key( $merged, $declared );

			$whole = self::checked_settings( $subject, $schema, $where . '.settings' );
			if ( is_wp_error( $whole ) ) {
				return $whole;
			}

			// Same as when the step is created: the body is stored in the
			// builder's structure, and only when the agent changed it.
			if ( 'send_email' === $step->action && array_key_exists( 'body', $change['settings'] ) && isset( $whole['body'] ) && is_string( $whole['body'] ) ) {
				$whole['body'] = BuilderDocument::from_html( $whole['body'] );
			}

			$out[] = array(
				'step'     => $step,
				'settings' => array_merge( $current, array_intersect_key( $whole, $change['settings'] ) ),
			);
		}

		return $out;
	}

	/**
	 * Save steps onto a draft, in order.
	 *
	 * @since 1.0.0
	 *
	 * @param AutomationModel                  $automation Draft automation.
	 * @param array<int, array<string, mixed>> $steps      Validated steps.
	 * @param int                              $first      Order for the first one.
	 * @return array<int, array<string, mixed>> Saved steps, for the result.
	 */
	private static function add_steps( AutomationModel $automation, array $steps, int $first, array &$created_ids = array() ): array {
		$saved = array();

		foreach ( $steps as $offset => $step ) {
			$settings                  = $step['settings'];
			$settings['_action_label'] = $step['label'];

			$row = AutomationStepModel::create(
				array(
					'automation_id' => (int) $automation->id,
					'parent_id'     => 0,
					'action'        => $step['action'],
					'type'          => $step['type'],
					'status'        => AutomationStepModel::STATUS_ACTIVE,
					'settings'      => $settings,
					'order'         => $first + $offset,
				)
			);

			$created_ids[] = (int) $row->id;

			$saved[] = array(
				'id'     => (int) $row->id,
				'order'  => (int) $row->order,
				'action' => $step['action'],
				'label'  => $step['label'],
			);
		}

		return $saved;
	}

	/**
	 * Remove steps this call just created, and the hidden email templates they
	 * generated. Used only to undo a failed write.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, int> $step_ids Steps created by this call.
	 * @return void
	 */
	private static function remove_steps( array $step_ids ): void {
		if ( array() === $step_ids ) {
			return;
		}

		$templates = array();
		foreach ( AutomationStepModel::query()->whereIn( 'id', $step_ids )->get() as $step ) {
			$settings  = is_array( $step->settings ) ? $step->settings : array();
			$generated = isset( $settings['template_ids'] ) && is_array( $settings['template_ids'] ) ? $settings['template_ids'] : array();
			foreach ( $generated as $template_id ) {
				$templates[] = (int) $template_id;
			}
		}

		AutomationStepModel::query()->whereIn( 'id', $step_ids )->delete();

		if ( array() !== $templates ) {
			TemplateModel::query()->whereIn( 'id', $templates )->where( 'hidden', 1 )->delete();
		}
	}

	/**
	 * Validate settings against a registered schema and clean what is left.
	 *
	 * Unknown keys are refused rather than dropped: an agent that mistyped a
	 * setting name would otherwise get a success and a step that does nothing.
	 * Markup in text values is reduced to what a post may contain, since a
	 * person reviews the draft in the admin.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed                $settings Raw settings.
	 * @param array<string, mixed> $schema   Registered attributes schema.
	 * @param string               $field    Field name for messages.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function checked_settings( $settings, array $schema, string $field ) {
		if ( ! is_array( $settings ) ) {
			return self::bad_field( $field, __( 'must be an object.', 'doublescale' ) );
		}

		$settings = self::clean_strings( $settings );
		$allowed  = (array) ( $schema['properties'] ?? array() );

		$reserved = self::reject_reserved_keys( $settings, $allowed, $field );
		if ( $reserved ) {
			return $reserved;
		}

		// No declared settings means nothing an agent can validate. Rather than
		// store whatever it sends, say so: that item is configured in the app.
		if ( array() === $allowed ) {
			if ( array() !== $settings ) {
				return self::bad_field( $field, __( 'takes no settings through this tool. Configure it in DoubleScale.', 'doublescale' ) );
			}

			return $settings;
		}

		$unknown = array_diff( array_keys( $settings ), array_keys( $allowed ) );
		if ( array() !== $unknown ) {
			return self::unknown_keys( $field, $unknown, array_keys( $allowed ) );
		}

		$valid = rest_validate_value_from_schema( $settings, $schema, $field );
		if ( is_wp_error( $valid ) ) {
			return new \WP_Error(
				'doublescale_invalid_field',
				$valid->get_error_message(),
				array(
					'status' => 400,
					'field'  => $field,
				)
			);
		}

		$clean = rest_sanitize_value_from_schema( $settings, $schema, $field );

		return is_array( $clean ) ? $clean : $settings;
	}

	/**
	 * Validate the settings of an action step.
	 *
	 * Same as {@see self::checked_settings()}, plus: a step may not choose who
	 * an email appears to come from. Campaign drafts take no sender either, and
	 * a free-text From name also carries line breaks into mail headers.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed                $settings Raw settings.
	 * @param array<string, mixed> $schema   Registered attributes schema.
	 * @param string               $field    Field name for messages.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function checked_step_settings( $settings, array $schema, string $field ) {
		if ( is_array( $settings ) ) {
			$sender = self::reject_sender_keys( $settings, $field );
			if ( $sender ) {
				return $sender;
			}
		}

		return self::checked_settings( $settings, $schema, $field );
	}

	/**
	 * Bring values the app stored into the types the schema declares.
	 *
	 * The editor saves a wait of "2" days as the number 2, while the schema
	 * says string. Validating the stored value as it is would fail an edit of
	 * a different setting on a step the agent never touched.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $stored   Stored step settings.
	 * @param array<string, mixed> $declared Declared properties.
	 * @return array<string, mixed>
	 */
	private static function coerce_stored( array $stored, array $declared ): array {
		foreach ( $declared as $key => $property ) {
			if ( ! array_key_exists( $key, $stored ) || ! is_scalar( $stored[ $key ] ) ) {
				continue;
			}

			switch ( $property['type'] ?? '' ) {
				case 'string':
					$stored[ $key ] = (string) $stored[ $key ];
					break;
				case 'integer':
					if ( is_numeric( $stored[ $key ] ) ) {
						$stored[ $key ] = (int) $stored[ $key ];
					}
					break;
				case 'number':
					if ( is_numeric( $stored[ $key ] ) ) {
						$stored[ $key ] = $stored[ $key ] + 0;
					}
					break;
				case 'boolean':
					$stored[ $key ] = rest_sanitize_boolean( $stored[ $key ] );
					break;
			}
		}

		return $stored;
	}

	/**
	 * Refuse the product's own bookkeeping keys.
	 *
	 * Keys that start with an underscore, and `template_ids`, are what the
	 * product writes itself (display labels, the templates a step generated).
	 * `template_ids` in particular points a step at an existing template by id,
	 * so accepting it from outside would let an agent aim an edit at someone
	 * else's template.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings Settings sent.
	 * @param array<string, mixed> $allowed  Declared properties, for the message.
	 * @param string               $field    Field name for messages.
	 * @return \WP_Error|null
	 */
	private static function reject_reserved_keys( array $settings, array $allowed, string $field ): ?\WP_Error {
		$reserved = array();

		foreach ( array_keys( $settings ) as $key ) {
			if ( is_string( $key ) && '' !== $key && ( '_' === $key[0] || 'template_ids' === $key ) ) {
				$reserved[] = $key;
			}
		}

		return array() === $reserved ? null : self::unknown_keys( $field, $reserved, array_keys( $allowed ) );
	}

	/**
	 * Refuse settings that choose an email's sender.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings Settings sent.
	 * @param string               $field    Field name for messages.
	 * @return \WP_Error|null
	 */
	private static function reject_sender_keys( array $settings, string $field ): ?\WP_Error {
		$sender = array_values( array_intersect( self::SENDER_KEYS, array_keys( $settings ) ) );

		if ( array() === $sender ) {
			return null;
		}

		return self::bad_field(
			$field,
			sprintf(
				/* translators: %s: comma-separated setting names. */
				__( 'cannot set %s. The sender of an email is checked by a person in DoubleScale; leave it out.', 'doublescale' ),
				implode( ', ', $sender )
			)
		);
	}

	/**
	 * Whether an action is one an agent may not place in a draft.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Action key.
	 * @return bool
	 */
	private static function is_blocked_action( string $slug ): bool {
		if ( in_array( $slug, self::BLOCKED_ACTIONS, true ) ) {
			return true;
		}

		$object = self::registered( 'actions', $slug );

		return $object && isset( $object->source ) && in_array( (string) $object->source, self::BLOCKED_ACTION_SOURCES, true );
	}

	/**
	 * Strip unsafe markup from every text value.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Value or tree of values.
	 * @return mixed
	 */
	private static function clean_strings( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'clean_strings' ), $value );
		}

		if ( is_string( $value ) && false !== strpos( $value, '<' ) ) {
			return SafeHtml::clean( $value );
		}

		return $value;
	}

	/**
	 * Clean an automation name.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $raw Raw name.
	 * @return string|\WP_Error
	 */
	private static function clean_name( $raw ) {
		$name = trim( sanitize_text_field( (string) $raw ) );

		if ( '' === $name ) {
			return self::bad_field( 'name', __( 'must not be empty.', 'doublescale' ) );
		}

		if ( mb_strlen( $name ) > 190 ) {
			return self::bad_field( 'name', __( 'is too long (maximum 190 characters).', 'doublescale' ) );
		}

		return $name;
	}

	/**
	 * An unknown-settings error that lists what would have been accepted.
	 *
	 * @since 1.0.0
	 *
	 * @param string             $field   Field name.
	 * @param array<int, string> $unknown Keys that were sent.
	 * @param array<int, string> $allowed Keys that are accepted.
	 * @return \WP_Error
	 */
	private static function unknown_keys( string $field, array $unknown, array $allowed ): \WP_Error {
		return new \WP_Error(
			'doublescale_unknown_setting',
			sprintf(
				/* translators: 1: field, 2: unknown keys, 3: accepted keys. */
				__( '%1$s has unknown keys: %2$s. Accepted keys: %3$s.', 'doublescale' ),
				$field,
				implode( ', ', array_map( 'strval', $unknown ) ),
				implode( ', ', array_map( 'strval', $allowed ) )
			),
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * A field-level validation error.
	 *
	 * @since 1.0.0
	 *
	 * @param string $field   Field name.
	 * @param string $problem What is wrong.
	 * @return \WP_Error
	 */
	private static function bad_field( string $field, string $problem ): \WP_Error {
		return new \WP_Error(
			'doublescale_invalid_field',
			$field . ' ' . $problem,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * A generic save failure.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_Error
	 */
	private static function failed(): \WP_Error {
		return new \WP_Error(
			'doublescale_automation_not_saved',
			__( 'The automation draft could not be saved.', 'doublescale' ),
			array( 'status' => 500 )
		);
	}
}
