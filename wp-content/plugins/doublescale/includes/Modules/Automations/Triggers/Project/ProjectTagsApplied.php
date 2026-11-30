<?php

namespace DoubleScale\Modules\Automations\Triggers\Project;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Modules\Automations\Abstracts\TriggerPro;
use DoubleScale\Modules\Automations\Services\TriggersManager;

/**
 * Tag added to project (definition only; DoubleScale Pro runs it).
 */
class ProjectTagsApplied extends TriggerPro {

	public $name = 'Tag added to project';

	public $slug = 'project_tag_applied';

	public $description = 'Fires when selected tags are added to a project, once for each project. Add a tag to many projects at once from the Projects list to email the client of each project. Projects without a client contact cannot enroll.';

	public $attributes = array();

	public $source = 'projects';

	public $group = 'project';
}

TriggersManager::instance()->register( new ProjectTagsApplied() );
