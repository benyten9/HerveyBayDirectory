<?php

namespace DoubleScale\Modules\Automations\Triggers\Project;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Modules\Automations\Abstracts\TriggerPro;
use DoubleScale\Modules\Automations\Services\TriggersManager;

/**
 * Tag removed from project (definition only; DoubleScale Pro runs it).
 */
class ProjectTagsRemoved extends TriggerPro {

	public $name = 'Tag removed from project';

	public $slug = 'project_tag_removed';

	public $description = 'Fires when selected tags are removed from a project, once for each project. Projects without a client contact cannot enroll.';

	public $attributes = array();

	public $source = 'projects';

	public $group = 'project';
}

TriggersManager::instance()->register( new ProjectTagsRemoved() );
