<?php //phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * SEOPress PRO Options AI.
 *
 * @package SEOPress PRO
 * @subpackage Options
 */

defined( 'ABSPATH' ) || exit( 'Please don&rsquo;t call the plugin directly. Thanks :)' );

/**
 * Post meta set on an upload whose image metadata waits for its sub-sizes.
 *
 * Holds the time of the upload and the values the fields had then: see
 * seopress_ai_alt_text_upload().
 *
 * @since 10.5.1
 */
const SEOPRESS_AI_IMAGE_META_PENDING = '_seopress_ai_image_meta_pending';

/**
 * How long an upload waits for its sub-sizes, in seconds.
 *
 * Sizes sent by the editor come within minutes of the upload. Sizes made
 * later than this (a thumbnail regeneration, an upload abandoned half way
 * and resumed) do not start a generation nobody is waiting for.
 *
 * @since 10.5.1
 */
const SEOPRESS_AI_IMAGE_META_PENDING_TTL = DAY_IN_SECONDS;

/**
 * The image metadata fields to generate on upload, or none.
 *
 * Empty when the generation on upload must not run for this attachment: the
 * setting is off, the user's role may not use AI, the file is not an image
 * or is one the provider cannot read (an SVG, for one), the upload comes
 * from Gravity Forms, or every field is disabled.
 *
 * @since 10.5.1
 *
 * @param int $post_id The attachment ID.
 *
 * @return string[] Field names: `alt_text`, `caption`, `description`.
 */
function seopress_ai_upload_image_meta_fields( $post_id ) {
	// Restrict automatic generation to allowed roles (Advanced > Security).
	if ( function_exists( 'seopress_ai_generation_check' ) && ! seopress_ai_generation_check( null, 'upload_files', 'upload' ) ) {
		return array();
	}

	$option_pro = seopress_pro_get_service( 'OptionPro' );

	if ( $option_pro->getAIOpenaiAltText() !== '1' ) {
		return array();
	}

	if ( empty( $post_id ) ) {
		return array();
	}

	if ( false === wp_attachment_is_image( $post_id ) ) {
		return array();
	}

	// A type the provider cannot read has nothing to generate, so nothing to
	// log either: the entry would replace a real provider error in the panel.
	if ( ! seopress_pro_get_service( 'Completions' )->is_supported_image_mime_type( get_post_mime_type( $post_id ), seopress_ai_upload_provider() ) ) {
		return array();
	}

	// Check if the upload is from a Gravity Forms request.
	if ( isset( $_POST['gform_submit'] ) || isset( $_POST['gform_unique_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return array();
	}

	// Build the list of fields to generate from the per-field options. A null
	// value means the option was never saved (legacy install): default to
	// enabled so existing sites keep generating all three fields. An empty
	// string means the user explicitly disabled that field.
	$field_flags = array(
		'alt_text'    => $option_pro->getAIGenFieldAltText(),
		'caption'     => $option_pro->getAIGenFieldCaption(),
		'description' => $option_pro->getAIGenFieldDescription(),
	);

	$fields = array();
	foreach ( $field_flags as $field => $flag ) {
		if ( null === $flag || '1' === $flag ) {
			$fields[] = $field;
		}
	}

	return $fields;
}

/**
 * The provider the generation on upload uses.
 *
 * @since 10.5.1
 *
 * @return string
 */
function seopress_ai_upload_provider() {
	$provider = seopress_pro_get_service( 'OptionPro' )->getAIProvider();

	return ! empty( $provider ) ? (string) $provider : 'openai';
}

/**
 * The current values of the image metadata fields of an attachment.
 *
 * @since 10.5.1
 *
 * @param int $post_id The attachment ID.
 *
 * @return string[] Keyed by field name.
 */
function seopress_ai_upload_image_meta_values( $post_id ) {
	$post = get_post( $post_id );

	return array(
		'alt_text'    => (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true ),
		'caption'     => $post ? (string) $post->post_excerpt : '',
		'description' => $post ? (string) $post->post_content : '',
	);
}

/**
 * Generate the image metadata of an upload, and log why when it fails.
 *
 * A failure on upload has no screen to be shown on, so it used to go
 * nowhere. It is written to the AI error panel with the attachment ID,
 * unless the provider answered with an error: that one is already logged
 * with its response, which says more (wp-seopress-pro#2121).
 *
 * Every field passed is written, whatever it holds.
 *
 * @since 10.5.1
 *
 * @param int      $post_id The attachment ID.
 * @param string[] $fields  The fields to generate.
 *
 * @return void
 */
function seopress_ai_generate_upload_image_meta( $post_id, $fields ) {
	$completions = seopress_pro_get_service( 'Completions' );
	$language    = function_exists( 'seopress_get_current_lang' ) ? seopress_get_current_lang() : get_locale();
	$logged      = get_transient( $completions::ERROR_LOG_TRANSIENT );

	// generateImgAltText generates and saves only the requested fields.
	$result = $completions->generateImgAltText( $post_id, 'image_meta', $language, true, null, $fields );

	if ( ! is_array( $result ) || ! empty( $result['success'] ) || get_transient( $completions::ERROR_LOG_TRANSIENT ) !== $logged ) {
		return;
	}

	$completions->logApiError(
		array(
			'provider'      => seopress_ai_upload_provider(),
			'response_code' => 0,
			'error_code'    => 'seopress_ai_upload_image_meta',
			'response_body' => sprintf(
				/* translators: 1: attachment ID, 2: reason the generation failed */
				__( 'The image metadata of attachment %1$d could not be generated on upload: %2$s', 'wp-seopress-pro' ),
				(int) $post_id,
				isset( $result['message'] ) ? wp_strip_all_tags( (string) $result['message'] ) : ''
			),
			'request_body'  => '',
			'timestamp'     => current_time( 'mysql' ),
		)
	);
}

/**
 * Generate image metadata (alt text, caption, description) when sending an image to WP
 *
 * `add_attachment` fires before WordPress creates the scaled copy and the
 * sub-sizes. An original over the image size cap is sent as its largest
 * generated size, so it waits for them: see
 * seopress_ai_alt_text_after_subsizes().
 *
 * The values the fields hold now are kept with the wait. They were set
 * during the upload (by the free plugin from the file name, or by WordPress
 * from the IPTC data), and an image under the cap gets the generated values
 * over them, so an image over the cap does too.
 *
 * @param string $post_ID The post ID.
 *
 * @return void
 */
function seopress_ai_alt_text_upload( $post_ID ) {
	$fields = seopress_ai_upload_image_meta_fields( $post_ID );

	if ( empty( $fields ) ) {
		return;
	}

	if ( ! seopress_pro_get_service( 'Completions' )->hasImageUnderSizeLimit( $post_ID ) ) {
		update_post_meta(
			$post_ID,
			SEOPRESS_AI_IMAGE_META_PENDING,
			array(
				'time'   => time(),
				'values' => seopress_ai_upload_image_meta_values( $post_ID ),
			)
		);

		return;
	}

	seopress_ai_generate_upload_image_meta( $post_ID, $fields );
}
add_action( 'add_attachment', 'seopress_ai_alt_text_upload', 20 );

/**
 * Generate the image metadata of an upload that waited for its sub-sizes.
 *
 * Runs on `wp_generate_attachment_metadata`, which fires once the sizes are
 * made: with context `create` when the server makes them, or `update` when
 * the editor sends them in a later request (client side media processing,
 * WordPress 7.1). The generation runs as soon as a file under the cap
 * exists, which may be the scaled copy alone when the sub-sizes are turned
 * off, or when there are sizes at all. Otherwise it keeps waiting, since the
 * sizes may still come in that later request, for a day at most.
 *
 * The sizes are in `$metadata`, which is not always saved yet when the
 * filter runs: the finalize request saves it after the filter. It is saved
 * before the provider is called, so a slow provider or a request stopped by
 * `max_execution_time` does not lose the sizes.
 *
 * A field changed since the upload is kept, since the upload and the sizes
 * may be minutes apart and the user may have typed it in the meantime.
 *
 * @since 10.5.1
 *
 * @param array $metadata      The attachment metadata.
 * @param int   $attachment_id The attachment ID.
 *
 * @return array The metadata, unchanged.
 */
function seopress_ai_alt_text_after_subsizes( $metadata, $attachment_id ) {
	$attachment_id = (int) $attachment_id;
	$pending       = get_post_meta( $attachment_id, SEOPRESS_AI_IMAGE_META_PENDING, true );

	if ( empty( $pending ) || ! is_array( $metadata ) ) {
		return $metadata;
	}

	if ( ! is_array( $pending ) || empty( $pending['time'] ) || (int) $pending['time'] < time() - SEOPRESS_AI_IMAGE_META_PENDING_TTL ) {
		delete_post_meta( $attachment_id, SEOPRESS_AI_IMAGE_META_PENDING );

		return $metadata;
	}

	$current_metadata = static function ( $data, $id ) use ( $attachment_id, $metadata ) {
		return (int) $id === $attachment_id ? $metadata : $data;
	};

	add_filter( 'wp_get_attachment_metadata', $current_metadata, 10, 2 );
	$has_file_under_cap = seopress_pro_get_service( 'Completions' )->hasImageUnderSizeLimit( $attachment_id );
	remove_filter( 'wp_get_attachment_metadata', $current_metadata, 10 );

	// Nothing fits yet, and the editor may still send the sizes. With sizes
	// and none under the cap, the generation runs and logs why it failed.
	if ( ! $has_file_under_cap && empty( $metadata['sizes'] ) ) {
		return $metadata;
	}

	delete_post_meta( $attachment_id, SEOPRESS_AI_IMAGE_META_PENDING );

	$at_upload = isset( $pending['values'] ) && is_array( $pending['values'] ) ? $pending['values'] : array();
	$now       = seopress_ai_upload_image_meta_values( $attachment_id );
	$fields    = array();

	foreach ( seopress_ai_upload_image_meta_fields( $attachment_id ) as $field ) {
		$was = isset( $at_upload[ $field ] ) ? (string) $at_upload[ $field ] : '';

		if ( '' === $now[ $field ] || $was === $now[ $field ] ) {
			$fields[] = $field;
		}
	}

	if ( empty( $fields ) ) {
		return $metadata;
	}

	update_post_meta( $attachment_id, '_wp_attachment_metadata', $metadata );

	seopress_ai_generate_upload_image_meta( $attachment_id, $fields );

	return $metadata;
}
add_filter( 'wp_generate_attachment_metadata', 'seopress_ai_alt_text_after_subsizes', 100, 2 );

/**
 * Add AI button to media modal
 *
 * @param array  $form_fields The form fields.
 * @param object $post The post.
 *
 * @return array $form_fields
 */
function seopress_ai_alt_text_media_modal( $form_fields, $post ) {
	// Hide the media-modal AI button for roles not allowed to use AI.
	if ( function_exists( 'seopress_ai_generation_check' ) && ! seopress_ai_generation_check( isset( $post->ID ) ? (int) $post->ID : null, 'edit_post', 'image_meta' ) ) {
		return $form_fields;
	}

	$language = function_exists( 'seopress_get_current_lang' ) ? seopress_get_current_lang() : get_locale();

	$form_fields['seopress_ai_generate_image_meta'] = array(
		'label' => esc_html__( 'AI', 'wp-seopress-pro' ),
		'input' => 'html',
		'html'  => sprintf(
			'<div id="seopress-ai-generate-image-meta" style="display:flex;align-items:center;gap:8px;">
				<span class="spinner" style="float:none;margin:0;"></span>
				<button
					class="seopress-ai-generate-image-meta seopress-ai-icon-button"
					type="button"
					title="%s"
					style="border:none;background:transparent;padding:6px 12px;min-width:auto;cursor:pointer;transition:background-color 0.2s ease-in-out, border-radius 0.2s ease-in-out;"
					onmouseover="this.style.backgroundColor=\'#f0f0f1\';this.style.borderRadius=\'4px\';this.querySelector(\'svg\').style.transform=\'rotate(-15deg) scale(1.1)\';"
					onmouseout="this.style.backgroundColor=\'transparent\';this.style.borderRadius=\'0\';this.querySelector(\'svg\').style.transform=\'rotate(0deg) scale(1)\';"
					onclick="SEOPRESSMedia.generateImageMeta(%d, \'%s\')"
				>
					<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:block;transition:transform 0.2s ease-in-out;">
						<path d="m21.64 3.64-1.28-1.28a1.21 1.21 0 0 0-1.72 0L2.36 18.64a1.21 1.21 0 0 0 0 1.72l1.28 1.28a1.2 1.2 0 0 0 1.72 0L21.64 5.36a1.2 1.2 0 0 0 0-1.72"/><path d="m14 7 3 3"/><path d="M5 6v4"/><path d="M19 14v4"/><path d="M10 2v2"/><path d="M7 8H3"/><path d="M21 16h-4"/><path d="M11 3H9"/>
					</svg>
				</button>
				<span style="font-size:12px;color:#646970;">%s</span>
				<a href="%s" style="font-size:12px;color:#646970;">%s</a>
				<div class="seopress-error" style="display:none;color:#d63638;font-size:12px;"></div>
			</div>',
			esc_attr__( 'Generate alt text, caption, and description with AI', 'wp-seopress-pro' ),
			(int) $post->ID,
			(string) $language,
			esc_html__( 'Alt, Caption, Description', 'wp-seopress-pro' ),
			esc_url( admin_url( 'admin.php?page=seopress-pro-page#tab=tab_seopress_ai' ) ),
			esc_html__( 'Configure AI', 'wp-seopress-pro' )
		),
	);
	return $form_fields;
}
add_filter( 'attachment_fields_to_edit', 'seopress_ai_alt_text_media_modal', 10, 2 );

/**
 * Whether the SEOPress image metadata generation can run for the current user.
 *
 * True when the user passes the AI role gate (Advanced > Security) and the
 * selected AI provider has an API key (SEOPress settings, wp-config.php
 * constant or WordPress connector) and can read images with the selected model.
 *
 * SEOPress Credits are also refused when the cached balance is empty or the
 * subscription is not active. Nothing here calls a provider, so a key that
 * expired is only found out when generating.
 *
 * @since 10.5.0
 *
 * @param int|null $post_id The attachment ID, if any.
 *
 * @return bool
 */
function seopress_ai_image_meta_is_available( $post_id = null ) {
	if ( function_exists( 'seopress_ai_generation_check' ) ) {
		$base_cap = null !== $post_id ? 'edit_post' : 'upload_files';
		if ( ! seopress_ai_generation_check( null !== $post_id ? (int) $post_id : null, $base_cap, 'image_meta' ) ) {
			return false;
		}
	}

	$provider = seopress_pro_get_service( 'OptionPro' )->getAIProvider();
	if ( empty( $provider ) ) {
		$provider = 'openai';
	}

	$usage = seopress_pro_get_service( 'Usage' );

	if ( '' === (string) $usage->getLicenseKey( $provider ) ) {
		return false;
	}

	if ( 'seopress' === strtolower( $provider ) && $usage->creditsBalanceRefusesGeneration() ) {
		return false;
	}

	return seopress_pro_get_service( 'Completions' )->supportsMultimodal( $provider );
}

/**
 * Whether to hide the alt text controls added by the WordPress AI plugin.
 *
 * The AI plugin (Alt Text Generation experiment) adds its own "Alt Text"
 * Generate / Regenerate button to the media modal and the attachment edit
 * screen. When SEOPress can generate the image metadata itself, both sets of
 * controls end up on the same screen. SEOPress keeps its per-field buttons,
 * which also cover the caption and the description.
 *
 * @since 10.5.0
 *
 * @param int|null $post_id The attachment ID, if any.
 *
 * @return bool
 */
function seopress_ai_should_hide_wp_ai_alt_text( $post_id = null ) {
	// The keys removed below are generic: only touch them when they are the AI plugin's.
	// The class is an experiment today, a stable feature moves to `Features` (Image Generation did).
	$is_ai_plugin = class_exists( 'WordPress\\AI\\Experiments\\Alt_Text_Generation\\Alt_Text_Generation' )
		|| class_exists( 'WordPress\\AI\\Features\\Alt_Text_Generation\\Alt_Text_Generation' );

	$hide = $is_ai_plugin && seopress_ai_image_meta_is_available( $post_id );

	/**
	 * Filter whether SEOPress hides the alt text controls of the WordPress AI plugin:
	 * the button in the media modal and on the attachment edit screen, and the bulk
	 * action of the Media Library.
	 *
	 * Return false to keep them next to the SEOPress ones.
	 *
	 * @since 10.5.0
	 *
	 * @param bool     $hide    Whether to hide the WordPress AI alt text button.
	 * @param int|null $post_id The attachment ID, if any.
	 */
	return (bool) apply_filters( 'seopress_ai_hide_wp_ai_alt_text', $hide, $post_id );
}

/**
 * Remove the WordPress AI plugin's alt text field from the media modal.
 *
 * @since 10.5.0
 *
 * @param array        $form_fields The attachment form fields.
 * @param WP_Post|null $post        The attachment.
 *
 * @return array
 */
function seopress_ai_remove_wp_ai_alt_text_field( $form_fields, $post ) {
	if ( ! is_array( $form_fields ) || ! isset( $form_fields['ai_alt_text'] ) ) {
		return $form_fields;
	}

	if ( seopress_ai_should_hide_wp_ai_alt_text( isset( $post->ID ) ? (int) $post->ID : null ) ) {
		unset( $form_fields['ai_alt_text'] );
	}

	return $form_fields;
}
add_filter( 'attachment_fields_to_edit', 'seopress_ai_remove_wp_ai_alt_text_field', 20, 2 );

/**
 * Remove the WordPress AI plugin's "Alt Text" meta box from the attachment edit screen.
 *
 * @since 10.5.0
 *
 * @param WP_Post $post The attachment.
 *
 * @return void
 */
function seopress_ai_remove_wp_ai_alt_text_meta_box( $post ) {
	if ( ! function_exists( 'remove_meta_box' ) ) {
		return;
	}

	if ( seopress_ai_should_hide_wp_ai_alt_text( isset( $post->ID ) ? (int) $post->ID : null ) ) {
		remove_meta_box( 'ai_alt_text_generation', 'attachment', 'advanced' );
	}
}
add_action( 'add_meta_boxes_attachment', 'seopress_ai_remove_wp_ai_alt_text_meta_box', 20 );

/**
 * Remove the WordPress AI plugin's "Generate Alt Text" bulk action from the Media Library.
 *
 * It stays when the SEOPress "Generate alt text with AI" bulk action is not in
 * the list (role gate, `seopress_bulk_actions` filter): nothing would replace it.
 *
 * @since 10.5.0
 *
 * @param array $actions The bulk actions.
 *
 * @return array
 */
function seopress_ai_remove_wp_ai_alt_text_bulk_action( $actions ) {
	if ( ! is_array( $actions ) || ! isset( $actions['wpai_generate_alt_text'], $actions['seopress_ai_alt_only'] ) ) {
		return $actions;
	}

	if ( seopress_ai_should_hide_wp_ai_alt_text() ) {
		unset( $actions['wpai_generate_alt_text'] );
	}

	return $actions;
}
add_filter( 'bulk_actions-upload', 'seopress_ai_remove_wp_ai_alt_text_bulk_action', 20 );

/**
 * Gate the metabox AI generation buttons by user role (Advanced > Security).
 *
 * Hooks the free plugin's OPTIONS.AI localization flag so the icons are hidden
 * for roles not allowed to use AI. The server-side endpoints enforce the same
 * gate, so this only removes the UI affordance.
 *
 * @param bool     $enabled Whether AI buttons are enabled.
 * @param int|null $post_id The current post ID, if any.
 *
 * @return bool
 */
function seopress_ai_metabox_options_ai( $enabled, $post_id = null ) {
	if ( ! $enabled ) {
		return $enabled;
	}

	if ( ! function_exists( 'seopress_ai_generation_check' ) ) {
		return $enabled;
	}

	return seopress_ai_generation_check( $post_id ? (int) $post_id : null, $post_id ? 'edit_post' : 'edit_posts', 'metabox' );
}
add_filter( 'seopress_metabox_options_ai', 'seopress_ai_metabox_options_ai', 10, 2 );

/**
 * Automatically generate the meta title and/or meta description with AI when a
 * post is published, only for the fields the user left empty.
 *
 * Hooked on `wp_after_insert_post`, which fires once the post meta from the
 * request has been persisted (Block editor / REST and Classic editor alike),
 * so the "is this field empty?" check reflects what the user submitted.
 *
 * Generation is restricted to the transition INTO the published status (a new
 * post published, or draft/pending -> publish). Saving an already-published
 * post never re-triggers a generation, so a single AI call happens at most once
 * per publish, and a failed generation is not retried on every subsequent edit.
 *
 * The heavy lifting (provider selection, language resolution, prompt building,
 * saving) is delegated to the shared Completions service with autosave = true,
 * so this behaves exactly like the metabox / bulk generation, minus the click.
 *
 * @param int           $post_id           The post ID.
 * @param \WP_Post      $post              The post object.
 * @param bool          $update            Whether this is an update to an existing post.
 * @param \WP_Post|null $post_before       The post before the save, or null for a new post.
 * @param bool          $bypass_role_check Skip the interactive AI role gate. Used for the
 *                                         WP-Cron scheduled-publish path, where there is no
 *                                         current user and the action is authorized by the
 *                                         site-wide setting rather than a logged-in editor.
 *
 * @return void
 */
function seopress_ai_auto_generate_metas( $post_id, $post = null, $update = false, $post_before = null, $bypass_role_check = false ) {
	if ( ! $post instanceof WP_Post ) {
		$post = get_post( $post_id );
	}
	if ( ! $post instanceof WP_Post ) {
		return;
	}

	$post_id = (int) $post->ID;

	// Only generate for published content.
	if ( 'publish' !== $post->post_status ) {
		return;
	}

	// Only on the transition into publish: if the post was already published
	// before this save, do not regenerate on later edits.
	if ( $post_before instanceof WP_Post && 'publish' === $post_before->post_status ) {
		return;
	}

	// Never act on revisions or autosaves.
	if ( wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
		return;
	}

	// Read the feature settings; bail early when nothing is enabled.
	$option_pro = seopress_pro_get_service( 'OptionPro' );
	$gen_title  = '1' === $option_pro->getAIAutoGenTitle();
	$gen_desc   = '1' === $option_pro->getAIAutoGenDesc();
	if ( ! $gen_title && ! $gen_desc ) {
		return;
	}

	// Only for public, SEO-relevant post types (excludes attachments and
	// internal CPTs). We deliberately do not run the `seopress_metaboxe_seo`
	// filter here: its callbacks assume an editor page context with a set
	// global `$post`, which is not the case during init / save / REST.
	$post_types = seopress_get_service( 'WordPressData' )->getPostTypes();
	if ( empty( $post_types ) || ! array_key_exists( $post->post_type, (array) $post_types ) ) {
		return;
	}

	// Respect the AI role restrictions (Advanced > Security). Skipped for the
	// WP-Cron scheduled-publish path, where there is no current user to check
	// and the action is authorized by the site-wide setting.
	if ( ! $bypass_role_check && function_exists( 'seopress_ai_generation_check' ) && ! seopress_ai_generation_check( $post_id, 'edit_post', 'auto_publish' ) ) {
		return;
	}

	// Only generate the fields the user actually left empty.
	$need_title = $gen_title && '' === trim( (string) get_post_meta( $post_id, '_seopress_titles_title', true ) );
	$need_desc  = $gen_desc && '' === trim( (string) get_post_meta( $post_id, '_seopress_titles_desc', true ) );
	if ( ! $need_title && ! $need_desc ) {
		return;
	}

	// Map the empty fields to the Completions $meta argument.
	if ( $need_title && $need_desc ) {
		$meta = '';
	} elseif ( $need_title ) {
		$meta = 'title';
	} else {
		$meta = 'desc';
	}

	$language = function_exists( 'seopress_get_current_lang' ) ? seopress_get_current_lang() : get_locale();

	// autosave = true writes _seopress_titles_title / _seopress_titles_desc directly.
	seopress_pro_get_service( 'Completions' )->generateTitlesDesc( $post_id, $meta, $language, true );
}
add_action( 'wp_after_insert_post', 'seopress_ai_auto_generate_metas', 20, 4 );

/**
 * Cover scheduled posts going live via WP-Cron.
 *
 * A scheduled post is published by `wp_publish_post()`, which fires the
 * `future_to_publish` transition but NOT `wp_after_insert_post`, so the main
 * handler would miss it. We only act under WP-Cron: an editor-driven
 * `future -> publish` also fires this transition, but is already handled by
 * `wp_after_insert_post` once the request meta is saved, so restricting to cron
 * avoids generating twice (and avoids the block-editor meta-timing issue).
 *
 * @param \WP_Post $post The post being published.
 *
 * @return void
 */
function seopress_ai_auto_generate_metas_scheduled( $post ) {
	if ( ! wp_doing_cron() ) {
		return;
	}

	if ( $post instanceof WP_Post ) {
		// No current user under cron: bypass the interactive role gate.
		seopress_ai_auto_generate_metas( $post->ID, $post, true, null, true );
	}
}
add_action( 'future_to_publish', 'seopress_ai_auto_generate_metas_scheduled', 20, 1 );
