<?php

/**
 * Class Form
 * This class is responsible for handling the integration of forms
 *
 * @since 1.0.0
 *
 * @package DoubleScale\Modules\Forms
 */


namespace DoubleScale\Modules\Forms\Abstracts;

defined( 'ABSPATH' ) || exit;

use Exception;
use DoubleScale\Modules\Activities\Models\ActivityModel;
use DoubleScale\Modules\Contacts\Models\ContactModel;
use DoubleScale\Modules\Contacts\Services\LeadRouter;
use DoubleScale\Modules\Forms\Models\FormModel;
use DoubleScale\Modules\Forms\Models\FormSubmissionModel;
use DoubleScale\Core\Fields\ContactFields;
use DoubleScale\Modules\Automations\Models\AutomationModel;
use DoubleScale\Core\PluginKernel;
use DoubleScale\Modules\Automations\Services\RulesManager;

/**
 * Form class
 */
abstract class Form {

	/**
	 * "Find existing contacts by": the email alone; phone and WhatsApp count only when the
	 * submission has no email. The default, also for connections saved before the setting.
	 */
	const MATCH_EMAIL = 'email';

	/**
	 * "Find existing contacts by": the email, then the phone, then the WhatsApp number.
	 */
	const MATCH_EMAIL_OR_PHONE = 'email_or_phone';

	/**
	 * Email statuses a form may move to "subscribed". Anything else (unsubscribed, bounced,
	 * complained, spam, blocked, or already subscribed) is never changed by a form.
	 */
	const UPGRADABLE_EMAIL_STATUSES = array( '', 'unverified', 'pending' );

	/**
	 * Slug
	 *
	 * @var string
	 */
	public $slug;

	/**
	 * Name
	 *
	 * @var string
	 */
	public $name;

	/**
	 * Description
	 *
	 * @var string
	 */
	public $description;

	/**
	 * Form Data
	 *
	 * @var FormModel
	 */
	protected $form_data = array();

	/**
	 * Entry
	 *
	 * @var array
	 */
	protected $submission = array();


	/**
	 * Is PRO only
	 *
	 * @var bool
	 */
	public $is_pro = false;

	/**
	 * Platform category: wordpress plugin or external saas form builder.
	 *
	 * @var string
	 */
	public $platform = 'wordpress';

	/**
	 * Load Hooks
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	abstract public function load_hooks();

	/**
	 * Get forms
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_forms() {
		return $this->forms;
	}

	/**
	 * Get form
	 *
	 * @since 1.0.0
	 *
	 * @param string $id
	 * @return array
	 */
	public function get_form( $id ) {
		return isset( $this->forms[ $id ] ) ? $this->forms[ $id ] : null;
	}

	/**
	 * Get form fields
	 *
	 * @since 1.0.0
	 *
	 * @param string $form_id
	 *
	 * @return array
	 */
	abstract public function get_fields( $form_id);

	/**
	 * Register merge tags
	 *
	 * @since 1.0.0
	 *
	 * @param string $form_id
	 *
	 * @return void
	 */
	public function register_merge_tags_for_form( $form_id, array $new_fields = array() ) {
		if ( ! $this->is_enabled() ) {
			return;
		}

		$fields = ! empty( $new_fields ) ? $new_fields : $this->get_fields( $form_id );

		if ( empty( $fields ) ) {
			return;
		}

		if ( ! class_exists( 'DoubleScale\Pro\Modules\Forms\MergeTags\Forms\DynamicFieldsRegistration' ) ) {
			return;
		}

		new \DoubleScale\Pro\Modules\Forms\MergeTags\Forms\DynamicFieldsRegistration( $fields, $this->slug );
	}

	/**
	 * Register field rules for form
	 *
	 * @since 1.0.0
	 *
	 * @param string $form_id
	 *
	 * @return void
	 */
	public function register_field_rules_for_form( $form_id, array $new_fields = array() ): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		$fields = ! empty( $new_fields ) ? $new_fields : $this->get_fields( $form_id );

		if ( empty( $fields ) ) {
			return;
		}

		if ( ! class_exists( 'DoubleScale\Modules\Automations\Services\RulesManager' ) ) {
			return;
		}

		if ( ! class_exists( 'DoubleScale\Pro\Modules\Automations\Rules\Forms\FormFieldRule' ) ) {
			return;
		}

		$rules_manager = RulesManager::instance();

		foreach ( $fields as $field_id => $field_name ) {
			$rule = new \DoubleScale\Pro\Modules\Automations\Rules\Forms\FormFieldRule( $this, $form_id, $field_id, $field_name['label'] ?? '' );
			$rules_manager->register( $rule );
		}
	}


	/**
	 * Process form (async)
	 *
	 * Schedules form processing as a background task using Action Scheduler.
	 * This prevents form submission from crashing if CRM processing fails.
	 *
	 * @since 1.0.0
	 *
	 * @param array $data Form submission data
	 *
	 * @return void
	 */
	public function process_form( $data ) {
		$data['_form_settings'] = $this->form_data ? $this->form_data->toArray() : array();
		$data['_form_slug']     = $this->slug;

		PluginKernel::instance()->forms_tasks->enqueue_async( 'process_form', $data );
	}

	/**
	 * Process form synchronously
	 *
	 * Contains the actual form processing logic. Called by the async handler.
	 *
	 * @since 1.0.0
	 *
	 * @param array $data Form submission data
	 *
	 * @return void
	 */
	public function process_form_sync( $data ) {
		try {
			$this->submission = $data;
			$contact_fields   = $this->get_contact_data();
			$contact_data     = $contact_fields['fields'];
			$custom_fields    = $contact_fields['custom_fields'];
			$this->log_empty_mapped_email( $contact_data, $data );
			$lists            = $this->form_data->data['lists'] ?? array();
			$tags             = $this->form_data->data['tags'] ?? array();
			$update_existing  = $this->form_data->data['update_existing_contact'] ?? false;

			$contact_data['source'] = $this->slug;

			$make_as_subscriber = $this->form_data->data['mark_as_subscribed'] ?? false;
			if ( ! $make_as_subscriber ) {
				$contact_data['email_status'] = 'unverified';
			} else {
				$contact_data['email_status'] = 'subscribed';
			}

			// Empty answers leave the contact's values alone unless the
			// connection says otherwise, as in the automation path below.
			if ( ! ( $this->form_data->data['update_blank_fields'] ?? false ) ) {
				$contact_data = array_filter( $contact_data );
			}

			$resolved = $this->resolve_contact(
				$contact_data,
				(string) ( $this->form_data->data['match_contacts_by'] ?? self::MATCH_EMAIL ),
				(bool) $update_existing
			);
			$contact  = $resolved['contact'];

			if ( $resolved['existing'] && ! $update_existing ) {
				// The contact's fields stay as they are, but the connection's lists and tags
				// still apply (they used to be skipped for anyone already in the CRM).
				if ( ! empty( $lists ) ) {
					$contact->add_lists( $lists );
				}
				if ( ! empty( $tags ) ) {
					$contact->add_tags( $tags );
				}
				$this->save_form_submission( $data, $contact->id );
				return;
			}

			if ( ! empty( $lists ) ) {
				$contact->add_lists( $lists );
			}

			if ( ! empty( $tags ) ) {
				$contact->add_tags( $tags );
			}

			if ( ! empty( $custom_fields ) ) {
				$custom_fields_values = array();
				foreach ( $custom_fields as $key => $value ) {
					$custom_fields_values[ $key ] = array(
						'value'       => $value,
						'entity_type' => 'contact',
					);
				}

				$contact->custom_fields()->sync( $custom_fields_values );
			}

			$this->save_form_submission( $data, $contact->id );

			$enable_email_notification = $this->form_data->data['enable_email_notification'] ?? false;
			if ( ! $make_as_subscriber && $enable_email_notification && 'unverified' === $contact->email_status ) {
				$this->send_double_optin_email( $contact );
			}

			doublescale_get_logger()->info(
				__( 'Contact created successfully', 'doublescale'),
				array(
					'id'     => $contact->id,
					'email'  => $contact->email,
					'source' => $this->slug,
				)
			);
		} catch ( Exception $e ) {
			doublescale_get_logger()->error(
				__( 'Error creating contact', 'doublescale'),
				array(
					'code'  => 'error_creating_contact',
					'data'  => $data,
					'error' => array(
						'message' => $e->getMessage(),
						'code'    => $e->getCode(),
						'data'    => $e->getTrace(),
					),
				)
			);
		}
	}



	/**
	 * Find the contact a connected form submission belongs to, then update or create it.
	 *
	 * - Email is matched first. Phone, then WhatsApp, are matched only when the submission
	 *   has no email, or when the connection is set to "Email or phone".
	 * - A matched contact's email, phone and WhatsApp number are only filled when empty and
	 *   nobody else has them: a form never replaces them (a known phone number must not
	 *   rewrite someone's email). A different email sent with a matched phone is kept as a
	 *   note on the contact.
	 * - A form never re-subscribes an unsubscribed, bounced or blocked email, and never
	 *   moves a subscribed contact back to unverified.
	 * - A new contact never takes a phone or WhatsApp number that belongs to someone else;
	 *   it is created without it, with a note.
	 *
	 * @param array  $contact_data    Mapped contact fields (with email_status and source).
	 * @param string $match_by        self::MATCH_EMAIL or self::MATCH_EMAIL_OR_PHONE.
	 * @param bool   $update_existing Whether a matched contact gets the new answers.
	 * @return array{contact: ContactModel, existing: bool}
	 */
	protected function resolve_contact( array $contact_data, $match_by, $update_existing ) {
		$identifiers = array( 'email', 'phone', 'whatsapp_phone' );
		$normalized  = ContactModel::normalize_contact_data( $contact_data );
		$has_email   = ! empty( $normalized['email'] );
		$by_phone    = ! $has_email || self::MATCH_EMAIL_OR_PHONE === $match_by;

		$existing   = null;
		$matched_on = '';
		foreach ( $identifiers as $identifier ) {
			if ( empty( $normalized[ $identifier ] ) || ( 'email' !== $identifier && ! $by_phone ) ) {
				continue;
			}
			$existing = ContactModel::find_by_identifiers( array( $identifier => $normalized[ $identifier ] ) );
			if ( $existing ) {
				$matched_on = $identifier;
				break;
			}
		}

		if ( $existing ) {
			if ( $update_existing ) {
				$this->update_matched_contact( $existing, $normalized, $matched_on );
			}
			return array(
				'contact'  => $existing,
				'existing' => true,
			);
		}

		// A phone or WhatsApp number that already belongs to someone stays theirs.
		$kept_by = array();
		foreach ( array( 'phone', 'whatsapp_phone' ) as $identifier ) {
			if ( empty( $normalized[ $identifier ] ) ) {
				continue;
			}
			$owner = ContactModel::find_by_identifiers( array( $identifier => $normalized[ $identifier ] ) );
			if ( $owner ) {
				$kept_by[ $identifier ] = array( $normalized[ $identifier ], $owner );
				unset( $normalized[ $identifier ] );
			}
		}

		$contact = LeadRouter::with_context(
			'form',
			array(
				'form_id'  => $this->form_data->id ?? null,
				// Forms → this form → Assign to; none: the default rule.
				'owner_id' => (int) ( $this->form_data->data['owner_id'] ?? 0 ),
				'actor_id' => 0,
			),
			static function () use ( $normalized ) {
				return ContactModel::create( $normalized );
			}
		);

		foreach ( $kept_by as $identifier => $pair ) {
			list( $number, $owner ) = $pair;
			$this->add_matching_note(
				$contact,
				sprintf(
					/* translators: 1: "phone" or "WhatsApp number", 2: the number, 3: the other contact's name or email */
					__( 'The form was sent with the %1$s %2$s, which belongs to %3$s, so it was not saved on this contact.', 'doublescale' ),
					'phone' === $identifier ? __( 'phone', 'doublescale' ) : __( 'WhatsApp number', 'doublescale' ),
					$number,
					$this->contact_label( $owner )
				)
			);
		}

		return array(
			'contact'  => $contact,
			'existing' => false,
		);
	}

	/**
	 * Save a submission's answers on a matched contact, keeping its identifiers and its
	 * subscription choices.
	 *
	 * @param ContactModel $contact    Matched contact.
	 * @param array        $data       Normalized contact data.
	 * @param string       $matched_on The identifier that matched (email, phone, whatsapp_phone).
	 * @return void
	 */
	private function update_matched_contact( ContactModel $contact, array $data, $matched_on ) {
		$apply = array();

		foreach ( $data as $key => $value ) {
			if ( 'email_status' === $key ) {
				$current = (string) $contact->getAttribute( 'email_status' );
				if ( 'subscribed' === $value && in_array( $current, self::UPGRADABLE_EMAIL_STATUSES, true ) ) {
					$apply[ $key ] = $value;
				}
				continue;
			}

			if ( in_array( $key, array( 'email', 'phone', 'whatsapp_phone' ), true ) ) {
				if ( null === $value || '' === $value || '' !== (string) $contact->getAttribute( $key ) ) {
					continue;
				}
				if ( ContactModel::find_identifier_conflict( array( $key => $value ), (int) $contact->id ) ) {
					continue;
				}
			}

			if ( 'source' === $key && '' !== (string) $contact->getAttribute( 'source' ) ) {
				continue;
			}

			$apply[ $key ] = $value;
		}

		$stored_email = (string) $contact->getAttribute( 'email' );
		if ( 'email' !== $matched_on && ! empty( $data['email'] ) && '' !== $stored_email && $stored_email !== $data['email'] ) {
			$this->add_matching_note(
				$contact,
				sprintf(
					/* translators: 1: "phone" or "WhatsApp number", 2: the email sent with the form */
					__( 'The form matched this contact by %1$s and was sent with another email, %2$s. The saved email was kept.', 'doublescale' ),
					'phone' === $matched_on ? __( 'phone', 'doublescale' ) : __( 'WhatsApp number', 'doublescale' ),
					$data['email']
				)
			);
		}

		if ( empty( $apply ) ) {
			return;
		}

		$contact->fill( $apply );
		$contact->save();
	}

	/**
	 * Add a system note about how a submission was matched.
	 *
	 * @param ContactModel $contact Contact.
	 * @param string       $text    Note text.
	 * @return void
	 */
	private function add_matching_note( ContactModel $contact, $text ) {
		if ( ! class_exists( ActivityModel::class ) || ! doublescale_table_exists( 'activities' ) ) {
			return;
		}
		try {
			ActivityModel::create(
				array(
					'contact_id'    => $contact->id,
					'activity_type' => 'note',
					'data'          => array(
						/* translators: %s: form plugin name */
						'title' => sprintf( __( 'Form submission (%s)', 'doublescale' ), $this->name ?: $this->slug ),
						'type'  => 'system',
						'note'  => $text,
					),
					'user_id'       => null,
				)
			);
		} catch ( \Throwable $e ) {
			doublescale_get_logger()->warning(
				'Could not add a form matching note',
				array(
					'code'       => 'form_matching_note_failed',
					'contact_id' => $contact->id,
					'error'      => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * A short name for a contact in a note: full name, else email, else #id.
	 *
	 * @param ContactModel $contact Contact.
	 * @return string
	 */
	private function contact_label( ContactModel $contact ) {
		$name = trim( (string) $contact->first_name . ' ' . (string) $contact->last_name );
		if ( '' !== $name ) {
			return $name;
		}
		if ( '' !== (string) $contact->email ) {
			return (string) $contact->email;
		}
		return '#' . $contact->id;
	}

	/**
	 * Save form submission
	 *
	 * @since 1.0.0
	 *
	 * @param array $data Form submission data
	 * @param int   $contact_id Contact ID
	 */
	protected function save_form_submission( $data, $contact_id = null ) {
		// One submission, one record: a form connection and each "form submitted"
		// automation on the same form all reach this point for the same entry.
		$once_key = $this->submission_once_key( $data );
		if ( '' !== $once_key && get_transient( $once_key ) ) {
			return;
		}

		try {
			$submission_data = array(
				'form_id'           => $this->form_data->id ?? null,
				'contact_id'        => $contact_id,
				'external_entry_id' => $data['entry_id'] ?? null,
			);

			// Keep the answers too, so the submissions inbox and the contact's Forms tab can
			// show what was sent (labels saved alongside, in case the form changes later).
			$answers = $data['entry']['fields'] ?? null;
			if ( is_array( $answers ) && doublescale_table_exists( 'form_submissions' ) ) {
				$labels = array();
				foreach ( (array) ( $data['fields'] ?? array() ) as $key => $field ) {
					$labels[ $key ] = array(
						'label' => is_array( $field ) ? (string) ( $field['label'] ?? $key ) : (string) $field,
						'type'  => is_array( $field ) ? (string) ( $field['type'] ?? 'text' ) : 'text',
					);
				}
				$submission_data['status']  = 'complete';
				$submission_data['answers'] = array_map(
					static function ( $value ) {
						if ( is_scalar( $value ) || null === $value ) {
							return is_string( $value ) ? sanitize_textarea_field( $value ) : $value;
						}
						return is_array( $value ) ? array_map( static function ( $item ) {
							return is_scalar( $item ) ? sanitize_text_field( (string) $item ) : '';
						}, $value ) : '';
					},
					$answers
				);
				$submission_data['meta']    = array(
					'fields' => $labels,
					'source' => $this->slug,
				);
			}

			FormSubmissionModel::create( $submission_data );

			if ( '' !== $once_key ) {
				// The connection is handled in a background task, possibly in another
				// request, so the marker is a short-lived transient, not a static.
				set_transient( $once_key, 1, 15 * MINUTE_IN_SECONDS );
			}

			do_action( 'doublescale_form_submitted', $contact_id );
		} catch ( Exception $e ) {
			doublescale_get_logger()->error(
				__( 'Error saving form submission', 'doublescale'),
				array(
					'code'  => 'error_saving_form_submission',
					'data'  => $data,
					'error' => array(
						'message' => $e->getMessage(),
						'code'    => $e->getCode(),
					),
				)
			);
		}
	}

	/**
	 * The marker that says this submission is already saved: form plugin + form +
	 * entry id (or, for plugins without entry ids, the answers themselves).
	 *
	 * @param array $data Form submission data.
	 * @return string Transient name, or '' when the submission can't be told apart.
	 */
	protected function submission_once_key( $data ) {
		if ( ! is_array( $data ) || ! isset( $data['form_id'] ) || '' === (string) $data['form_id'] ) {
			return '';
		}

		$entry_id = isset( $data['entry_id'] ) && is_scalar( $data['entry_id'] ) ? (string) $data['entry_id'] : '';
		if ( '' === $entry_id ) {
			$answers = $data['entry']['fields'] ?? null;
			if ( ! is_array( $answers ) || empty( $answers ) ) {
				return '';
			}
			$entry_id = 'answers:' . md5( (string) wp_json_encode( $answers ) );
		}

		return 'doublescale_form_sub_' . md5( $this->slug . '|' . $this->get_form_id( (string) $data['form_id'] ) . '|' . $entry_id );
	}

	/**
	 * Get contact fields
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	/**
	 * Log when mapping produced no email so skipped fields are visible.
	 *
	 * @param array<string,mixed> $contact_data Mapped contact fields.
	 * @param array<string,mixed> $submission   Raw submission.
	 * @param int|null            $automation_id Automation id when mapping ran from a workflow.
	 * @param array<string,mixed>|null $mapped_fields Mapping used for this run.
	 * @return void
	 */
	protected function log_empty_mapped_email( $contact_data, $submission, $automation_id = null, $mapped_fields = null ) {
		$email = isset( $contact_data['email'] ) ? trim( (string) $contact_data['email'] ) : '';
		if ( '' !== $email ) {
			return;
		}

		$mapped = is_array( $mapped_fields ) ? $mapped_fields : array();
		if ( empty( $mapped ) && $this->form_data && isset( $this->form_data->data['mapped_fields'] ) && is_array( $this->form_data->data['mapped_fields'] ) ) {
			$mapped = $this->form_data->data['mapped_fields'];
		}

		doublescale_get_logger()->warning(
			__( 'Form mapping produced no email; contact may not be created', 'doublescale' ),
			array(
				'code'           => 'form_mapping_empty_email',
				'source'         => $this->slug,
				'automation_id'  => $automation_id,
				'mapped_fields'  => $mapped,
				'contact_keys'   => array_keys( $contact_data ),
				'answer_keys'    => array_keys( $submission['entry']['fields'] ?? array() ),
				'question_keys'  => array_keys( $submission['fields'] ?? array() ),
			)
		);
	}

	public function get_contact_data() {
		$mapped_fields = $this->form_data->data['mapped_fields'] ?? array();

		if ( empty( $mapped_fields ) ) {
			throw new Exception( 'No mapped fields found' );
		}

		$contact_data = $this->get_contact_fields( $mapped_fields );

		return $contact_data;
	}

	/**
	 * Get contact fields for form
	 *
	 * @since 1.0.0
	 *
	 * @param array $mapped_fields Mapped fields
	 *
	 * @return array
	 */
	public function get_contact_fields( $mapped_fields ) {
		$entry          = $this->submission['entry'] ?? array();
		$fields         = $this->submission['fields'] ?? array();
		$contact_fields = ContactFields::instance()->get_fields();

		$contact_data  = array();
		$custom_fields = array();

		foreach ( $mapped_fields as $form_field => $contact_field ) {

			if ( ! isset( $contact_fields[ $form_field ] ) ) {
				continue;
			}

			$raw_value = null;

			if ( $this->has_form_merge_tags( $contact_field ) ) {
				$raw_value = $this->resolve_form_merge_tags(
					$contact_field,
					$entry['fields'] ?? array()
				);
			} else {
				if ( ! isset( $entry['fields'][ $contact_field ] ) || ! isset( $fields[ $contact_field ] ) ) {
					continue;
				}
				$raw_value = $this->normalize_mapped_value( $entry['fields'][ $contact_field ], (string) $contact_field, $fields[ $contact_field ], $contact_fields[ $form_field ] );
			}

			if ( ! class_exists( $contact_fields[ $form_field ]['type'] ) ) {
				throw new Exception( 'Invalid field type' );
			}

			/** @var \DoubleScale\Core\Abstracts\FieldType $field_type */
			$field_type = new $contact_fields[ $form_field ]['type'](
				$contact_fields[ $form_field ]
			);

			$value = $field_type->sanitize_field( $raw_value );

			if ( $form_field === 'country' ) {
				$value = doublescale_get_country_code( $value );
			}

			$field_type->validate_value( $value );

			if ( ! $field_type->is_valid ) {
				continue;
			}

			if ( $contact_fields[ $form_field ]['is_custom'] ?? false ) {
				$custom_fields[ $form_field ] = $value;
			} else {
				$contact_data[ $form_field ] = $value;
			}
		}

		return array(
			'fields'        => $contact_data,
			'custom_fields' => $custom_fields,
		);
	}


	/**
	 * Translate a form answer into what the mapped contact field expects.
	 *
	 * Form plugins phrase some answers their own way (a consent block answers with its label, for
	 * instance). A form class overrides this for those; by default the answer is used as it is.
	 *
	 * @since 1.5.2
	 *
	 * @param mixed  $value           The answer as the form plugin reported it.
	 * @param string $source_field_id The form field's id.
	 * @param array  $source_field    The form field's definition (label, type).
	 * @param array  $target_field    The contact field's definition (name, type, is_custom).
	 * @return mixed
	 */
	protected function normalize_mapped_value( $value, $source_field_id, $source_field, $target_field ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- overridable hook.
		return $value;
	}

	/**
	 * Check if value contains form merge tags
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Value to check
	 *
	 * @return bool
	 */
	private function has_form_merge_tags( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		return preg_match( '/\{\{form:[^}]+\}\}/', $value ) === 1;
	}

	/**
	 * Resolve form merge tags in a value
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Value with merge tags
	 * @param array  $entry_fields Entry fields data
	 *
	 * @return string Resolved value
	 */
	private function resolve_form_merge_tags( $value, $entry_fields ) {

		$resolved_value = preg_replace_callback(
			'/\{\{form:([^}]+)\}\}/',
			function ( $matches ) use ( $entry_fields ) {
				$field_key = $matches[1];

				if ( isset( $entry_fields[ $field_key ] ) ) {
					$field_value = $entry_fields[ $field_key ];

					if ( is_array( $field_value ) ) {
						return implode( ', ', $field_value );
					}

					return (string) $field_value;
				}
				return '';
			},
			$value
		);

		return $resolved_value;
	}

	/**
	 * Get default form data
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_default_data() {
		return array();
	}

	/**
	 * Check if form is active
	 *
	 * @since 1.0.0
	 *
	 * @param string $form_id
	 *
	 * @return bool
	 */
	public function is_form_active( $form_id ) {
		try {
			if ( ! class_exists( 'DoubleScale\\Modules\\Forms\\Models\\FormModel' ) ) {
				return false;
			}
			$form            = FormModel::get_form_by_form_id( $this->get_form_id( $form_id ), $this->slug, 'active' );
			$this->form_data = $form;
			return true;
		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * Get form id
	 *
	 * @since 1.0.0
	 *
	 * @param string $form_id
	 *
	 * @return string
	 */
	public function get_form_id( $form_id ) {
		if ( strpos( $form_id, ':' ) !== false ) {
			$form_id = explode( ':', $form_id );
			$form_id = $form_id[1];
		}

		return $form_id;
	}

	/**
	 * Process automations
	 *
	 * @since 1.0.0
	 *
	 * @param array $args Arguments
	 *
	 * @return void
	 */
	public function process_automations( $args ) {
		
		try {
			$this->submission = $args;

			$automations = AutomationModel::get_automations_by_trigger( $this->slug );

			foreach ( $automations as $automation ) {
				if ( ! $this->is_processable( $automation, $args ) ) {
					continue;
				}

				$contact = $this->maybe_create_contact( $automation );
				if ( ! $contact ) {
					continue;
				}

				$data = array(
					'contact' => $contact,
					'data'    => $args,
				);

				PluginKernel::instance()->automations_tasks->enqueue_sync( 'process_automations', $automation, $data );
			}
		} catch ( Exception $e ) {
			doublescale_get_logger()->error(
				__( 'Error processing automations', 'doublescale'),
				array(
					'code'  => 'error_processing_automations',
					'data'  => $args,
					'error' => array(
						'message' => $e->getMessage(),
						'code'    => $e->getCode(),
						'data'    => $e->getTrace(),
					),
				)
			);
		}
	}

	/**
	 * Maybe create contact
	 *
	 * @since 1.0.0
	 *
	 * @param AutomationModel $automation Automation Model
	 *
	 * @return ContactModel
	 */
	public function maybe_create_contact( AutomationModel $automation ) {
		try {
			$mapped_fields          = $automation->get_setting( 'mapped_fields', array() );
			$contact_fields         = $this->get_contact_fields( $mapped_fields );
			$custom_fields          = $contact_fields['custom_fields'];
			$contact_data           = $contact_fields['fields'];
			$this->log_empty_mapped_email( $contact_data, $this->submission, $automation->id ?? null, $mapped_fields );
			$contact_data['source'] = $this->slug;
			$make_as_subscriber     = $automation->get_setting( 'mark_as_subscribed', false );
			$update_blank_fields    = $automation->get_setting( 'update_blank_fields', false );
			$update_existing        = $automation->get_setting( 'update_existing_contact', false );
			$lists                  = $automation->get_setting( 'lists', array() );
			$tags                   = $automation->get_setting( 'tags', array() );

			if ( ! $make_as_subscriber ) {
				$contact_data['email_status'] = 'unverified';
			} else {
				$contact_data['email_status'] = 'subscribed';
			}

			if ( ! $update_blank_fields ) {
				$contact_data = array_filter( $contact_data );
			}

			$resolved = $this->resolve_contact(
				$contact_data,
				(string) $automation->get_setting( 'match_contacts_by', self::MATCH_EMAIL ),
				(bool) $update_existing
			);
			$contact  = $resolved['contact'];

			if ( $resolved['existing'] && ! $update_existing ) {
				if ( ! empty( $lists ) ) {
					$contact->add_lists( $lists );
				}
				if ( ! empty( $tags ) ) {
					$contact->add_tags( $tags );
				}
				$this->save_form_submission( $this->submission, $contact->id );
				return $contact;
			}

			if ( ! empty( $lists ) ) {
				$contact->add_lists( $lists );
			}

			if ( ! empty( $tags ) ) {
				$contact->add_tags( $tags );
			}

			if ( ! empty( $custom_fields ) && class_exists( 'DoubleScale\Pro\Modules\CustomFields\Models\CustomFieldModel' ) ) {
				$custom_fields_values = array();
				foreach ( $custom_fields as $key => $value ) {
					$custom_fields_values[ $key ] = array(
						'value'       => $value,
						'entity_type' => 'contact',
					);
				}

				$contact->custom_fields()->syncWithoutDetaching( $custom_fields_values );
			}

			$this->save_form_submission( $this->submission, $contact->id );

			return $contact;
		} catch ( Exception $e ) {
			doublescale_get_logger()->error(
				__( 'Error creating contact', 'doublescale'),
				array(
					'code'  => 'error_creating_contact',
					'data'  => $contact_data ?? array(),
					'error' => array(
						'message' => $e->getMessage(),
						'code'    => $e->getCode(),
						'data'    => $e->getTrace(),
					),
				)
			);
			return null;
		}
	}

	/**
	 * Check if trigger should be processed
	 *
	 * @since 1.0.0
	 *
	 * @param AutomationModel $automation Automation Model
	 * @param array            $args Arguments
	 *
	 * @return bool
	 */
	public function is_processable( AutomationModel $automation, $args ) {
		$form_id            = $this->get_form_id( $args['form_id'] );
		$automation_form_id = $automation->get_setting( 'form_id' );

		return $form_id == $automation_form_id;
	}

	/**
	 * Get form options
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_form_options() {
		$options = array(
			'form_id' => array(
				'label'       => __( 'Form ID', 'doublescale'),
				'type'        => 'ajax_select',
				'ajax_action' => "doublescale_{$this->slug}_get_form_select_options",
			),
		);

		return $options;
	}

	/**
	 * Get form fields settings
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_form_fields_settings() {
		$settings = array(
			'action' => "doublescale_{$this->slug}_get_fields",
			'fields' => array(
				'form_id',
			),
		);

		return $settings;
	}

	/**
	 * Is Enabled
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return true;
	}

	/**
	 * Send double opt-in email to contact
	 *
	 * @since 1.0.0
	 *
	 * @param ContactModel $contact Contact Model.
	 *
	 * @return void
	 */
	protected function send_double_optin_email( $contact ) {
		\DoubleScale\Modules\Emails\Emails::send_double_optin_email( $contact );
	}

	/**
	 * Restore form data from serialized settings
	 *
	 * Used by async handler to restore form_data from the stored settings
	 * that were serialized when the async task was scheduled.
	 *
	 * @since 1.0.0
	 *
	 * @param array $settings Form settings array
	 *
	 * @return void
	 */
	public function restore_form_data( $settings ) {
		if ( empty( $settings ) ) {
			return;
		}

		$this->form_data = new FormModel( $settings );
	}
}
