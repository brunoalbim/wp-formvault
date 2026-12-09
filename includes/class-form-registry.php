<?php
/**
 * Registry for forms declared by themes and plugins.
 *
 * @package WPFormVault
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPFV_Form_Registry {
	/** @var array|null */
	private $forms = null;

	/**
	 * Return every registered and normalized form.
	 *
	 * @return array
	 */
	public function all() {
		if ( null !== $this->forms ) {
			return $this->forms;
		}

		/**
		 * Register code-based forms with WP FormVault.
		 *
		 * @param array $forms Forms keyed by a stable form identifier.
		 */
		$forms       = apply_filters( 'wpfv_registered_forms', array() );
		$this->forms = array();

		if ( ! is_array( $forms ) ) {
			return $this->forms;
		}

		foreach ( $forms as $form_id => $form ) {
			$form_id = sanitize_key( $form_id );
			if ( '' === $form_id || ! is_array( $form ) ) {
				continue;
			}

			$fields = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();
			$normalized = array(
				'id'                => $form_id,
				'name'              => isset( $form['name'] ) ? sanitize_text_field( $form['name'] ) : $form_id,
				'description'       => isset( $form['description'] ) ? sanitize_text_field( $form['description'] ) : '',
				'fields'            => $this->normalize_fields( $fields ),
				'defaults'          => isset( $form['defaults'] ) && is_array( $form['defaults'] ) ? $form['defaults'] : array(),
				'redirect_fragment' => isset( $form['redirect_fragment'] ) ? sanitize_title( $form['redirect_fragment'] ) : '',
			);
			$this->forms[ $form_id ] = $this->apply_corporate_email( $normalized );
		}

		return $this->forms;
	}

	/**
	 * Get one registered form.
	 *
	 * @param string $form_id Form identifier.
	 * @return array|null
	 */
	public function get( $form_id ) {
		$forms   = $this->all();
		$form_id = sanitize_key( $form_id );

		return isset( $forms[ $form_id ] ) ? $forms[ $form_id ] : null;
	}

	/**
	 * Apply the corporate e-mail requirement to the e-mail fields of a form.
	 *
	 * With "Exigir e-mail corporativo" enabled, each e-mail field uses its
	 * corporate label and placeholder; disabled, it keeps the base ones. The
	 * effective values are in `label` and `placeholder`, and the base ones in
	 * `base_label` and `base_placeholder`, so the panel, notifications and
	 * mappings always show the label the visitor saw.
	 *
	 * @param array $form Normalized form.
	 * @return array
	 */
	private function apply_corporate_email( $form ) {
		$settings  = WPFV_Settings::get_for_form( $form );
		$corporate = ! empty( $settings['validation']['email_block_enabled'] );

		$form['corporate_email'] = $corporate;
		foreach ( $form['fields'] as $field_id => $field ) {
			if ( 'email' !== $field['type'] ) {
				continue;
			}
			$form['fields'][ $field_id ]['base_label']       = $field['label'];
			$form['fields'][ $field_id ]['base_placeholder'] = $field['placeholder'];
			if ( $corporate ) {
				$form['fields'][ $field_id ]['label']       = $field['corporate_label'];
				$form['fields'][ $field_id ]['placeholder'] = $field['corporate_placeholder'];
			}
		}

		return $form;
	}

	/**
	 * Normalize field definitions.
	 *
	 * @param array $fields Field definitions.
	 * @return array
	 */
	private function normalize_fields( $fields ) {
		$normalized = array();
		$types      = array( 'text', 'textarea', 'email', 'tel', 'url', 'integer', 'checkbox', 'select', 'hidden', 'file' );

		foreach ( $fields as $field_id => $field ) {
			$field_id = sanitize_key( $field_id );
			if ( '' === $field_id || ! is_array( $field ) ) {
				continue;
			}

			$type = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : 'text';
			if ( ! in_array( $type, $types, true ) ) {
				$type = 'text';
			}

			$normalized[ $field_id ] = array(
				'label'    => isset( $field['label'] ) ? sanitize_text_field( $field['label'] ) : $field_id,
				'type'     => $type,
				'required' => ! empty( $field['required'] ),
				'options'  => isset( $field['options'] ) && is_array( $field['options'] ) ? array_map( 'sanitize_text_field', $field['options'] ) : array(),
				'placeholder' => isset( $field['placeholder'] ) ? sanitize_text_field( $field['placeholder'] ) : '',
			);
			if ( 'email' === $type ) {
				$normalized[ $field_id ]['corporate_label']       = isset( $field['corporate_label'] ) && '' !== trim( (string) $field['corporate_label'] ) ? sanitize_text_field( $field['corporate_label'] ) : __( 'E-mail corporativo', 'wp-formvault' );
				$normalized[ $field_id ]['corporate_placeholder'] = isset( $field['corporate_placeholder'] ) ? sanitize_text_field( $field['corporate_placeholder'] ) : $normalized[ $field_id ]['placeholder'];
			}
			if ( 'file' === $type ) {
				$normalized[ $field_id ]['accept']   = WPFV_Attachments::normalize_extensions( isset( $field['accept'] ) ? $field['accept'] : array() );
				$normalized[ $field_id ]['max_size'] = isset( $field['max_size'] ) && is_numeric( $field['max_size'] ) && $field['max_size'] > 0 ? (float) $field['max_size'] : WPFV_Attachments::DEFAULT_MAX_SIZE_MB;
			}
		}

		return $normalized;
	}
}
