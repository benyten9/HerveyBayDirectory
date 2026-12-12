<?php

/**
 * PMPro Trigger for Membership Expiring Soon
 *
 * Fires a set number of days before a membership's end date, allowing
 * proactive notifications.
 *
 * @since 1.0.0
 *
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Pro\Modules\Automations\Triggers\Pmpro;

use DoubleScale\Modules\Automations\Abstracts\Trigger;
use DoubleScale\Modules\Automations\Models\AutomationModel;
use WP_User;

/**
 * Membership Expiring Soon Trigger
 */
class MembershipExpiringSoon extends Trigger
{

	/**
	 * Default number of days before the end date (PMPro's own warning email uses 7).
	 */
	const DEFAULT_DAYS = 7;

	/**
	 * User meta prefix that records the end date an automation already fired for.
	 */
	const FIRED_META_PREFIX = '_doublescale_pmpro_expiring_';

	/**
	 * Trigger Name
	 *
	 * @var string
	 */
	public $name = 'Membership Expiring Soon';

	/**
	 * Trigger Slug
	 *
	 * @var string
	 */
	public $slug = 'pmpro_membership_expiring_soon';

	/**
	 * Trigger Description
	 *
	 * @var string
	 */
	public $description = 'This trigger will be fired a set number of days before a membership expires in Paid Memberships Pro.';

	/**
	 * Source
	 *
	 * @var string
	 */
	public $source = 'pmpro';

	/**
	 * Group
	 *
	 * @var string
	 */
	public $group = 'pmpro';

	/**
	 * Tasks instance
	 *
	 * @var \DoubleScale\Core\Tasks|null
	 */
	private $tasks = null;

	/**
	 * Load Hooks
	 *
	 * PMPro's pmpro_membership_pre_membership_expiry runs at expiry (right
	 * before the level is removed), not before it, so an hourly check of end
	 * dates against each automation's "days before" setting is used instead.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function load_hooks()
	{
		if (! class_exists('\DoubleScale\Core\Tasks')) {
			return;
		}

		$this->tasks = new \DoubleScale\Core\Tasks('doublescale_pmpro_expiring');
		$this->tasks->register_callback('check_expiring_memberships', array($this, 'check_expiring_memberships'));

		\add_action('init', array($this, 'schedule_expiring_checker'));
	}

	/**
	 * Schedule the hourly check.
	 *
	 * @return void
	 */
	public function schedule_expiring_checker()
	{
		if (! $this->tasks || ! defined('PMPRO_VERSION')) {
			return;
		}

		if ($this->tasks->get_next_timestamp('check_expiring_memberships') === false) {
			$this->tasks->schedule_recurring(time(), \HOUR_IN_SECONDS, 'check_expiring_memberships');
		}
	}

	/**
	 * Fire the trigger for memberships whose end date is within each
	 * automation's "days before" window. Each automation fires once per
	 * user, level and end date (a renewal with a new end date fires again).
	 *
	 * Action Scheduler calls this with its own argument (a task meta id), so
	 * the clock is not taken from the arguments: see run_check().
	 *
	 * @return void
	 */
	public function check_expiring_memberships()
	{
		$this->run_check((int) current_time('timestamp')); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
	}

	/**
	 * Run the check against a given site-local timestamp.
	 *
	 * @param int $now Site-local timestamp (PMPro compares end dates with site-local time).
	 * @return void
	 */
	public function run_check($now)
	{
		global $wpdb;

		if (! defined('PMPRO_VERSION') || empty($wpdb->pmpro_memberships_users)) {
			return;
		}

		$automations = AutomationModel::get_automations_by_trigger($this->slug);
		if (empty($automations)) {
			return;
		}

		$now     = (int) $now;
		$now_sql = gmdate('Y-m-d H:i:s', $now);

		foreach ($automations as $automation) {
			$days       = self::days_setting($automation);
			$window_sql = gmdate('Y-m-d H:i:s', $now + ($days * \DAY_IN_SECONDS));

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, membership_id, enddate FROM {$wpdb->pmpro_memberships_users}
					WHERE status = 'active' AND enddate IS NOT NULL AND enddate <> '0000-00-00 00:00:00'
					AND enddate > %s AND enddate <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$now_sql,
					$window_sql
				)
			);

			foreach ((array) $rows as $row) {
				$meta_key = self::FIRED_META_PREFIX . (int) $automation->id . '_' . (int) $row->membership_id;
				if ((string) get_user_meta((int) $row->user_id, $meta_key, true) === (string) $row->enddate) {
					continue;
				}
				update_user_meta((int) $row->user_id, $meta_key, (string) $row->enddate);

				$this->membership_expiring_soon((int) $row->user_id, (int) $row->membership_id, (string) $row->enddate, (int) $automation->id);
			}
		}
	}

	/**
	 * Membership Expiring Soon
	 *
	 * @param int    $user_id       User ID.
	 * @param int    $membership_id Membership level ID about to expire.
	 * @param string $end_date      Membership end date.
	 * @param int    $automation_id Automation the window matched (0 = any).
	 */
	public function membership_expiring_soon($user_id, $membership_id, $end_date = '', $automation_id = 0)
	{
		$user = get_user_by('ID', $user_id);
		if (! $user instanceof WP_User) {
			return;
		}

		$level_name = '';
		if (function_exists('pmpro_getLevel')) {
			$level = pmpro_getLevel($membership_id);
			$level_name = $level ? $level->name : '';
		}

		$data = array(
			'email' => $user->user_email,
			'data'  => array(
				'membership_id'   => $membership_id,
				'membership_name' => $level_name,
				'user_id'         => $user_id,
				'end_date'        => $end_date,
			),
		);

		if ($automation_id > 0) {
			$data['automation_id'] = (int) $automation_id;
		}

		$this->process($data);
	}

	/**
	 * Days-before setting of an automation.
	 *
	 * @param AutomationModel $automation Automation.
	 * @return int
	 */
	private static function days_setting($automation)
	{
		$days = $automation->get_setting('days', self::DEFAULT_DAYS);
		if ('' === $days || null === $days || ! is_numeric($days)) {
			$days = self::DEFAULT_DAYS;
		}

		return max(0, min(365, (int) $days));
	}

	/**
	 * Is Processable
	 *
	 * @since 1.0.0
	 *
	 * @param AutomationModel $automation Automation Model.
	 * @param array            $args Arguments.
	 *
	 * @return bool
	 */
	public function is_processable(AutomationModel $automation, $args)
	{
		// The window is per automation: only the automation it matched runs.
		if (! empty($args['automation_id']) && (int) $automation->id !== (int) $args['automation_id']) {
			return false;
		}

		$membership_ids = $automation->get_setting('membership_ids', array());

		if (empty($membership_ids)) {
			return true;
		}

		$membership_id = $args['data']['membership_id'] ?? 0;

		return in_array($membership_id, $membership_ids); // phpcs:ignore
	}

	/**
	 * Get fields
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_fields()
	{
		return array(
			'days'           => array(
				'type'     => 'number',
				'label'    => __('Days before the membership ends', 'doublescale'),
				'required' => true,
				'default'  => self::DEFAULT_DAYS,
				'min'      => 0,
				'max'      => 365,
			),
			'membership_ids' => array(
				'type'    => 'multiselect',
				'label'   => __('Membership Levels (leave empty for all)', 'doublescale'),
				'options' => $this->get_membership_levels(),
			),
		);
	}

	/**
	 * Get attributes schema
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_attributes_schema()
	{
		return array(
			'type'       => 'object',
			'properties' => array(
				'days'           => array(
					'type'    => 'number',
					'default' => self::DEFAULT_DAYS,
				),
				'membership_ids' => array(
					'type'  => 'array',
					'items' => array(
						'type' => 'string',
					),
				),
			),
		);
	}

	/**
	 * Get PMPro membership levels
	 *
	 * @return array
	 */
	private function get_membership_levels()
	{
		if (! defined('PMPRO_VERSION') || ! function_exists('pmpro_getAllLevels')) {
			return array();
		}

		$levels  = pmpro_getAllLevels(true, true);
		$options = array();

		foreach ($levels as $level) {
			$options[ $level->id ] = $level->name;
		}

		return $options;
	}
}
