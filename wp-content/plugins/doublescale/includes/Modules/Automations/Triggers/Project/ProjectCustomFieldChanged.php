<?php

namespace DoubleScale\Modules\Automations\Triggers\Project;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Modules\Automations\Abstracts\TriggerPro;
use DoubleScale\Modules\Automations\Services\TriggersManager;

/**
 * Project custom field changed (definition only; DoubleScale Pro runs it).
 */
class ProjectCustomFieldChanged extends TriggerPro {

	public $name = 'Project custom field changed';

	public $slug = 'project_custom_field_changed';

	public $description = 'Fires when a project custom field gets a new value, once for each project: from the project page, Claude, the REST API or another automation. Pick the field, and optionally the value it must change to. Projects without a client contact cannot enroll.';

	public $attributes = array();

	public $source = 'projects';

	public $group = 'project';
}

TriggersManager::instance()->register( new ProjectCustomFieldChanged() );
