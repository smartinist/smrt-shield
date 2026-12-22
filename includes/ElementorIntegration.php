<?php
namespace SmrtShield;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ElementorIntegration extends Protection {

    private static $instance = null;

    private const MATH_DISABLE_SETTING = 'smrt_shield_disable_math_challenge';

    /**
     * Gets the singleton instance.
     */
    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor.
     */
    private function __construct() {
        // Register controls for the form widget under "Additional Options" (section_form_options)
        add_action( 'elementor/element/form/section_form_options/before_section_end', [ $this, 'add_form_controls' ], 10, 2 );

        // Hook into form rendering to inject hidden fields
        add_filter( 'elementor/widget/render_content', [ $this, 'render_hidden_fields' ], 10, 2 );

        // Hook into form validation to check honeypot and timestamp
        add_action( 'elementor_pro/forms/validation', [ $this, 'validate_form' ], 10, 2 );

        // Refresh cached challenges locally on each browser page load.
        $this->register_refresh();

        if ( defined( 'ELEMENTOR_VERSION' ) && defined( 'ELEMENTOR_PRO_VERSION' )
            && version_compare( ELEMENTOR_VERSION, '4.4.0', '>=' )
            && version_compare( ELEMENTOR_PRO_VERSION, '4.4.0', '>=' ) ) {
            new AtomicFormIntegration( $this );
        }

        $this->maybe_clear_elementor_cache_after_update();
    }

    /**
     * Adds the Smrt-Shield toggle to Elementor Form options.
     *
     * @param \Elementor\Widget_Base $widget The form widget instance.
     * @param array                  $args   Arguments.
     */
    public function add_form_controls( $widget, $args ) {
        $widget->add_control(
            'smrt_shield_enable',
            [
                'label'        => esc_html__( 'Smrt-Shield aktivieren', 'smrt-shield' ),
                'type'         => \Elementor\Controls_Manager::SWITCHER,
                'label_on'     => esc_html__( 'Ja', 'smrt-shield' ),
                'label_off'    => esc_html__( 'Nein', 'smrt-shield' ),
                'return_value' => 'yes',
                'default'      => '',
                'description'  => esc_html__( 'Aktiviert den unsichtbaren Spam-Schutz (Honeypot & Zeitmessung) für dieses Formular.', 'smrt-shield' ),
                'separator'    => 'before',
            ]
        );

        $widget->add_control(
            self::MATH_DISABLE_SETTING,
            [
                'label'        => esc_html__( 'Rechenaufgabe deaktivieren', 'smrt-shield' ),
                'type'         => \Elementor\Controls_Manager::SWITCHER,
                'label_on'     => esc_html__( 'Ja', 'smrt-shield' ),
                'label_off'    => esc_html__( 'Nein', 'smrt-shield' ),
                'return_value' => 'yes',
                'default'      => '',
                'description'  => esc_html__( 'Deaktiviert nur die sichtbare Rechenaufgabe. Alle anderen Smrt-Shield-Prüfungen bleiben aktiv.', 'smrt-shield' ),
                'condition'    => [
                    'smrt_shield_enable' => 'yes',
                ],
            ]
        );
    }

    /**
     * Injects the honeypot and timestamp fields into the form.
     *
     * @param string                 $content
     * @param \Elementor\Widget_Base $widget
     * @return string
     */
    public function render_hidden_fields( $content, $widget ) {
        if ( 'form' !== $widget->get_name() ) {
            return $content;
        }

        $settings = $widget->get_active_settings();

        if ( empty( $settings['smrt_shield_enable'] ) || 'yes' !== $settings['smrt_shield_enable'] ) {
            return $content;
        }

        $instance = sanitize_key( $widget->get_id() );
        [ $hidden_html, $math_html ] = $this->render_protection( $instance, 'yes' === ( $settings[ self::MATH_DISABLE_SETTING ] ?? '' ) );

        if ( '' !== $math_html ) {
            $content = $this->inject_before_submit_button( $content, $math_html );
        }

        return str_replace( '</form>', $hidden_html . '</form>', $content );
    }

    /**
     * Validates the form submission against spam rules.
     *
     * @param \ElementorPro\Modules\Forms\Classes\Form_Record  $record
     * @param \ElementorPro\Modules\Forms\Classes\Ajax_Handler $ajax_handler
     */
    public function validate_form( $record, $ajax_handler ) {
        $smrt_shield_enable = $record->get_form_settings( 'smrt_shield_enable' );

        if ( empty( $smrt_shield_enable ) || 'yes' !== $smrt_shield_enable ) {
            return; // Shield is disabled for this form
        }

        $form_name = $record->get_form_settings( 'form_name' );
        $form_id_setting = $record->get_form_settings( 'id' );
        $form_id = ! empty( $form_name ) ? $form_name : $form_id_setting;
        $form_instance = sanitize_key( (string) $form_id_setting );

        $fields = $record->get( 'fields' );
        $values = is_array( $fields ) ? array_column( $fields, 'value' ) : null;
        $failure = $this->check_submission( $form_instance, 'yes' === $record->get_form_settings( self::MATH_DISABLE_SETTING ), $values, $_POST );

        if ( $failure ) {
            $this->block_spam( $ajax_handler, $form_id, ...$failure );
        }
    }

    /**
     * Places the challenge before Elementor's submit field so the visual and
     * keyboard order remains logical. Falls back to the end of the form if
     * Elementor's markup changes.
     *
     * @param string $content   Rendered form widget HTML.
     * @param string $math_html Challenge HTML.
     * @return string
     */
    private function inject_before_submit_button( $content, $math_html ) {
        $pattern = '/<div\b[^>]*class=(?:"[^"]*\belementor-field-type-submit\b[^"]*"|\'[^\']*\belementor-field-type-submit\b[^\']*\')[^>]*>/i';

        if ( preg_match_all( $pattern, $content, $matches, PREG_OFFSET_CAPTURE ) && ! empty( $matches[0] ) ) {
            $submit = end( $matches[0] );
            return substr_replace( $content, $math_html, $submit[1], 0 );
        }

        return str_replace( '</form>', $math_html . '</form>', $content );
    }

    /**
     * Elementor caches rendered widgets. Clear that cache once after an update
     * so existing forms immediately receive the new challenge markup.
     */
    private function maybe_clear_elementor_cache_after_update() {
        if ( SMRT_SHIELD_VERSION === get_option( 'smrt_shield_version', '' ) ) {
            return;
        }

        if (
            isset( \Elementor\Plugin::$instance->files_manager ) &&
            is_callable( [ \Elementor\Plugin::$instance->files_manager, 'clear_cache' ] )
        ) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }

        if ( function_exists( 'rocket_clean_domain' ) ) {
            rocket_clean_domain();
        }

        update_option( 'smrt_shield_version', SMRT_SHIELD_VERSION );
    }

    /**
     * Blocks the submission, logs the attempt, and returns a generic error.
     *
     * @param \ElementorPro\Modules\Forms\Classes\Ajax_Handler $ajax_handler
     * @param string $form_id
     * @param string $reason
     * @param string $honeypot_value
     */
    private function block_spam( $ajax_handler, $form_id, $reason, $honeypot_value ) {
        // Log to database
        Logger::log( $form_id, $reason, $honeypot_value );

        // Add a generic error message to block Elementor submission
        $error_message = 'Rechenaufgabe falsch beantwortet' === $reason
            ? esc_html__( 'Bitte lösen Sie die neue Rechenaufgabe. Falls keine neue Aufgabe erscheint, laden Sie die Seite neu.', 'smrt-shield' )
            : esc_html__( 'Ein Fehler ist aufgetreten. Bitte laden Sie die Seite neu und versuchen Sie es erneut.', 'smrt-shield' );
        
        // This adds an error to the internal errors array, preventing success actions (like emails)
        $ajax_handler->add_error( 'smrt_shield_error', $error_message );
        
        // Display generic message
        $ajax_handler->add_error_message( $error_message );
    }
}
