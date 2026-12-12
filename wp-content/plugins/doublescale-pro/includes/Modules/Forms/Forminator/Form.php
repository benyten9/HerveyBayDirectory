<?php

/**
 * Class Forminator Form
 * This class is responsible for handling the integration of forminator
 *
 * @since 1.0.0
 *
 * @package DoubleScale\Pro\Pro
 */

namespace DoubleScale\Pro\Modules\Forms\Forminator;

use Forminator_API;
use DoubleScale\Modules\Forms\Abstracts\Form as Abstracts_Form;

/**
 * Forminator class
 */
class Form extends Abstracts_Form {

	/**
	 * Slug
	 *
	 * @var string
	 */
	public $slug = 'forminator';

	/**
	 * Name
	 *
	 * @var string
	 */
	public $name = 'Forminator';

	/**
	 * Description
	 *
	 * @var string
	 */
	public $description = 'This will trigger when a form is submitted';

	/**
	 * Load Hooks
	 */
	public function load_hooks() {
		// Use the hook that fires BEFORE setting fields to database
		// This hook provides direct access to entry object with entry_id and field_data_array
		add_action( 'forminator_custom_form_submit_before_set_fields', array( $this, 'process' ), 10, 3 );
		// Ajax Get Fields
		add_action( "wp_ajax_doublescale_{$this->slug}_get_fields", array( $this, 'ajax_get_fields' ) );
		// Ajax Get Form Select Options
		add_action( "wp_ajax_doublescale_{$this->slug}_get_form_select_options", array( $this, 'ajax_get_form_select_options' ) );
	}




	/**
	 * Is Enabled
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return doublescale_is_plugin_active( 'forminator/forminator.php' );
	}

	/**
	 * Get Fields
	 *
	 * @since 1.0.0
	 *
	 * @param string $form_id
	 *
	 * @return array
	 */
	public function get_fields( $form_id ) {
		$form_fields = Forminator_API::get_form_fields( $form_id );

		if ( empty( $form_fields ) || is_wp_error( $form_fields ) ) {
			return array();
		}

		return self::fields_for_mapping( $form_fields );
	}

	/**
	 * Name parts of a Forminator Name field: setting key => [ answer key, default label ].
	 *
	 * With "multiple names" on, Forminator answers a Name field with one entry
	 * per part (`first-name`, `last-name`…), so each part is offered for
	 * mapping on its own, like the parts of an address.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function name_parts() {
		return array(
			'prefix' => array( 'prefix', __( 'Prefix', 'doublescale' ) ),
			'fname'  => array( 'first-name', __( 'First Name', 'doublescale' ) ),
			'mname'  => array( 'middle-name', __( 'Middle Name', 'doublescale' ) ),
			'lname'  => array( 'last-name', __( 'Last Name', 'doublescale' ) ),
		);
	}

	/**
	 * Whether a Forminator field setting is switched on ("true", true or 1).
	 *
	 * @param array  $raw Field settings.
	 * @param string $key Setting key.
	 * @return bool
	 */
	private static function setting_on( $raw, $key ) {
		return isset( $raw[ $key ] ) && filter_var( $raw[ $key ], FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * The fields a form offers for mapping, from Forminator's field models.
	 *
	 * Addresses and split names are offered part by part; a split Name field
	 * is also offered whole, as the full name.
	 *
	 * @param array $form_fields Forminator field models (element_id, type, field_label, raw).
	 * @return array
	 */
	public static function fields_for_mapping( $form_fields ) {
		$fields = array();

		$address_fields = array(
			'street_address',
			'city',
			'country',
			'line',
			'state',
			'zip',
		);

		foreach ( $form_fields as $field ) {
			// Forminator_Form_Field_Model serves `raw` through __get() and has no
			// __isset(), so isset()/?? always say it is missing: read it directly.
			$raw = ( property_exists( $field, 'raw' ) || method_exists( $field, '__get' ) ) ? $field->raw : array();
			$raw = is_array( $raw ) ? $raw : array();

			if ( 'group' === $field->type ) {
				continue;
			}
			if ( 'address' === $field->type ) {
				foreach ( $address_fields as $address_field ) {
					$address_field_id   = 'line' === $address_field ? $field->element_id . '_address_line' : $field->element_id . '_' . $address_field;
					$address_field_slug = 'street_address' === $address_field ? $address_field : "address_{$address_field}";
					if ( isset( $raw[ $address_field_slug ] ) && 'true' === $raw[ $address_field_slug ] ) {
						$fields[ $address_field_id ] = $raw[ "{$address_field_slug}_label" ] ?? $address_field;
					}
				}
				continue;
			}

			$fields[ $field->element_id ] = array(
				'label' => $field->field_label,
				'type'  => $field->type,
			);

			if ( 'name' === $field->type && self::setting_on( $raw, 'multiple_name' ) ) {
				$name_label = '' !== trim( (string) $field->field_label ) ? (string) $field->field_label : __( 'Name', 'doublescale' );
				foreach ( self::name_parts() as $setting => list( $part, $default_label ) ) {
					if ( ! self::setting_on( $raw, $setting ) ) {
						continue;
					}
					$part_label = isset( $raw[ "{$setting}_label" ] ) && '' !== trim( (string) $raw[ "{$setting}_label" ] ) ? (string) $raw[ "{$setting}_label" ] : $default_label;

					$fields[ $field->element_id . '_' . $part ] = array(
						/* translators: 1: the form's Name field label, 2: a name part such as "First Name" */
						'label' => sprintf( __( '%1$s: %2$s', 'doublescale' ), $name_label, $part_label ),
						'type'  => 'text',
					);
				}
			}
		}

		return $fields;
	}

	/**
	 * Ajax Get Fields
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_get_fields() {
		 // Check nonce.
		check_ajax_referer( 'doublescale-admin', 'nonce' );

		$form_id = isset( $_POST['form_id'] ) ? sanitize_text_field( $_POST['form_id'] ) : '';

		if ( empty( $form_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid form ID', 'doublescale') ) );
		}

		$fields = $this->get_fields( $form_id );

		wp_send_json_success( $fields );
	}

	/**
	 * Ajax Get Form Select Options
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_get_form_select_options() {
		// Check nonce.
		check_ajax_referer( 'doublescale-admin', 'nonce' );

		// Every published form. With no arguments the API returns only the
		// ten newest forms of any status, so older forms were missing and
		// drafts (which take no submissions) filled the list.
		$forms   = Forminator_API::get_forms( null, 1, -1, 'publish' );
		$options = array();

		if ( empty( $forms ) || is_wp_error( $forms ) ) {
			wp_send_json_error( array( 'message' => __( 'No forms found', 'doublescale') ) );
		}

		foreach ( $forms as $form ) {
			$options[ $form->id ] = self::form_title( $form );
		}

		wp_send_json_success( $options );
	}

	/**
	 * Process
	 *
	 * @since 1.0.0
	 *
	 * @param \Forminator_Form_Entry_Model $entry Entry object
	 * @param int                          $form_id Form ID
	 * @param array                        $field_data_array Field data array
	 *
	 * @return void
	 */
	public function process( $entry, $form_id, $field_data_array ) {
		// Spam, "save and continue" drafts and abandoned partial saves also pass
		// through this hook: none of them is a submission.
		if ( ! self::is_submitted( $entry ) ) {
			return;
		}

		try {
			$data               = $this->get_default_data();
			$data['form_id']    = $form_id;
			$data['entry_id']   = $entry->entry_id; // Get entry ID from entry object
			$data['fields']     = $this->get_fields( $form_id );
			$data['form_title'] = self::form_title( Forminator_API::get_form( $form_id ) );

			$data['entry'] = array(
				'fields' => $this->prepare_form_fields( $field_data_array ),
			);

			if ( $this->is_form_active( $form_id ) ) {
				$this->process_form( $data );
			}

			$this->process_automations( $data );
		} catch ( \Exception $e ) {
			// Log error but don't break the form submission
			doublescale_get_logger()->error(
				__( 'Error processing Forminator form', 'doublescale'),
				array(
					'code'     => 'forminator_process_error',
					'form_id'  => $form_id,
					'entry_id' => isset( $entry->entry_id ) ? $entry->entry_id : null,
					'error'    => array(
						'message' => $e->getMessage(),
						'code'    => $e->getCode(),
					),
				)
			);
		}
	}

	/**
	 * Whether a Forminator entry is a real submission (not spam, a draft or an
	 * abandoned partial save), from the flags Forminator sets on the entry.
	 *
	 * @param object $entry Forminator_Form_Entry_Model.
	 * @return bool
	 */
	public static function is_submitted( $entry ) {
		if ( ! is_object( $entry ) ) {
			return false;
		}
		if ( ! empty( $entry->is_spam ) || ! empty( $entry->draft_id ) ) {
			return false;
		}
		$status = isset( $entry->status ) ? (string) $entry->status : '';

		return ! in_array( $status, array( 'spam', 'draft', 'abandoned' ), true );
	}

	/**
	 * Prepare Form Fields
	 *
	 * @since 1.0.0
	 *
	 * @param array $fields
	 *
	 * @return array
	 */
	public function prepare_form_fields( $fields ) {
		$prepared_fields = array();
		$address_fields  = array(
			'street_address',
			'city',
			'country',
			'address_line',
			'state',
			'zip',
		);

		foreach ( $fields as $field ) {
			if ( ! isset( $field['field_type'] ) ) {
				continue;
			}
			if ( 'address' === $field['field_type'] ) {
				foreach ( $address_fields as $address_field ) {
					if ( isset( $field['value'][ $address_field ] ) ) {
						$address_field_id                     = $field['name'] . '_' . $address_field;
						$prepared_fields[ $address_field_id ] = $field['value'][ $address_field ];
					}
				}
				continue;
			}

			if ( 'name' === $field['field_type'] && is_array( $field['value'] ) ) {
				// A split name: each part on its own, the whole as the full name.
				$parts = array();
				foreach ( self::name_parts() as list( $part ) ) {
					$value = isset( $field['value'][ $part ] ) ? trim( (string) $field['value'][ $part ] ) : '';

					$prepared_fields[ $field['name'] . '_' . $part ] = $value;
					if ( '' !== $value ) {
						$parts[] = $value;
					}
				}
				$prepared_fields[ $field['name'] ] = implode( ' ', $parts );
				continue;
			}

			$prepared_fields[ $field['name'] ] = $field['value'];
		}

		return $prepared_fields;
	}

	/**
	 * The title a Forminator form shows in its own screens. The model's
	 * `name` is the post slug ("contact-us"); the title is in the settings.
	 *
	 * @param object|\WP_Error $form Forminator form model.
	 * @return string
	 */
	private static function form_title( $form ) {
		if ( ! is_object( $form ) || is_wp_error( $form ) ) {
			return '';
		}

		$settings = isset( $form->settings ) && is_array( $form->settings ) ? $form->settings : array();
		$title    = isset( $settings['formName'] ) ? trim( (string) $settings['formName'] ) : '';

		return '' !== $title ? $title : (string) $form->name;
	}
}
