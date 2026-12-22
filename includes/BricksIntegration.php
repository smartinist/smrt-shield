<?php
namespace SmrtShield;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Integration for native Bricks forms. Settings are read from the saved element. */
final class BricksIntegration extends Protection {
    private const CONTROL = 'smrtShieldMode';

    public function __construct() {
        $this->register_refresh();
        add_filter( 'bricks/elements/form/controls', [ $this, 'controls' ] );
        add_filter( 'bricks/frontend/render_element', [ $this, 'render' ], 5, 2 );
        add_filter( 'bricks/form/validate', [ $this, 'validate' ], 10, 2 );
    }

    public function controls( $controls ) {
        $controls[ self::CONTROL ] = [
            'tab' => 'content',
            'type' => 'select',
            'label' => 'SMRT-Shield',
            'options' => [
                'off' => __( 'Aus', 'smrt-shield' ),
                'silent' => __( 'Unsichtbarer Schutz', 'smrt-shield' ),
                'math' => __( 'Schutz mit Rechenaufgabe', 'smrt-shield' ),
            ],
            'placeholder' => __( 'Aus', 'smrt-shield' ),
            'description' => __( 'Prüft Zeitstempel, Spam-Falle und Inhalte vor den Formularaktionen.', 'smrt-shield' ),
        ];
        return $controls;
    }

    private function mode( $settings ) {
        $mode = $settings[ self::CONTROL ] ?? 'off';
        return in_array( $mode, [ 'math', 'silent' ], true ) ? $mode : 'off';
    }

    protected function math_classes() {
        return [
            'group'  => 'form-group smrt-shield-math',
            'label'  => 'smrt-shield-question',
            'input'  => 'smrt-shield-answer',
            'hint'   => 'smrt-shield-hint',
        ];
    }

    public function render( $html, $element ) {
        if ( 'form' !== $element->name || false === strpos( $html, '</form>' ) || false !== strpos( $html, 'data-smrt-shield-form' ) ) {
            return $html;
        }
        $mode = $this->mode( $element->settings );
        if ( 'off' === $mode ) {
            return $html;
        }
        $id = 'bricks-' . sanitize_key( $element->id );
        [ $hidden, $math ] = $this->render_protection( $id, 'silent' === $mode );
        // Multiple instances of the same form may occur in a query loop.
        $uid = wp_unique_id( 'shield-' );
        $fields = str_replace( [ 'smrt-math-answer-', 'smrt-organization-url-' ], [ $uid . '-math-', $uid . '-url-' ], $math . $hidden );
        $at = strrpos( $html, '</form>' );
        if ( preg_match( '~<div\b[^>]*\bclass=["\x27][^"\x27]*\bsubmit-button-wrapper\b[^"\x27]*["\x27][^>]*>~i', $html, $match, PREG_OFFSET_CAPTURE ) ) {
            $at = $match[0][1];
        }
        return substr_replace( $html, $fields, $at, 0 );
    }

    public function validate( $errors, $form ) {
        $settings = $form->get_settings();
        $mode = $this->mode( $settings );
        if ( 'off' === $mode ) {
            return $errors;
        }
        $id = 'bricks-' . sanitize_key( $form->get_id() );
        $fields = $form->get_fields();
        $values = [];
        foreach ( $settings['fields'] ?? [] as $field ) {
            if ( empty( $field['id'] ) || ! in_array( $field['type'] ?? 'text', [ 'text', 'textarea', 'email', 'tel', 'url', 'number' ], true ) ) {
                continue;
            }
            $values[] = $fields[ 'form-field-' . $field['id'] ] ?? '';
        }
        $failure = $this->check_submission( $id, 'silent' === $mode, $values, $_POST );
        if ( $failure ) {
            Logger::log( $id, $failure[0] );
            $errors = (array) $errors;
            $errors[] = 'Rechenaufgabe falsch beantwortet' === $failure[0]
                ? __( 'Bitte prüfen Sie das Ergebnis der Rechenaufgabe.', 'smrt-shield' )
                : __( 'Die Prüfung ist fehlgeschlagen. Bitte warten Sie kurz oder laden Sie die Seite neu.', 'smrt-shield' );
        }
        return $errors;
    }
}
