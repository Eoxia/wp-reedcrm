<?php
/**
 * Gravity Forms Integration for ReedCRM
 *
 * @package ReedCRM
 */

namespace ReedCRM;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Gravity Forms Integration Class
 */
class Integrator {

    /**
     * Initialize hooks
     */
    public static function init_hooks() {
        add_filter( 'gform_entry_list_columns', [ __CLASS__, 'add_easycrm_column' ] );
        add_filter( 'gform_entries_column_filter', [ __CLASS__, 'populate_easycrm_column' ], 10, 4 );
        add_filter( 'gform_entry_list_bulk_actions', [ __CLASS__, 'add_bulk_action' ], 10, 2 );
        add_action( 'gform_entry_list_action', [ __CLASS__, 'handle_bulk_action' ], 10, 3 );
        add_action( 'admin_init', [ __CLASS__, 'remove_wpshop_integration' ] );

        // Add form settings using modern API
        add_filter( 'gform_form_settings_fields', [ __CLASS__, 'add_form_settings_fields' ], 10, 2 );

        add_action( 'gform_field_advanced_settings', [ __CLASS__, 'reedcrm_advanced_settings'], 10, 2 );
        //Action to inject supporting script to the form editor page
        add_action( 'gform_editor_js', [ __CLASS__, 'editor_script'] );
    }

    /**
     * WPshop ships an older copy of this integration (same column, same "send_dolibarr" bulk action). Its handler
     * runs first, calls the old easycrm route and ends with a redirection and an exit: the handler of this plugin
     * never runs and nothing tells the user that the sending failed. Its hooks are removed so that only this plugin
     * handles the entries.
     *
     * The hooks are found by the class of their object: the Eoxia singleton keeps one instance for all its classes,
     * so GravityForms::g() can build a new object instead of returning the one that registered the hooks.
     */
    public static function remove_wpshop_integration() {
        global $wp_filter;

        if ( ! class_exists( 'wpshop\GravityForms', false ) ) {
            return;
        }

        foreach ( [ 'gform_entry_list_columns', 'gform_entries_column_filter', 'gform_entry_list_bulk_actions', 'gform_entry_list_action' ] as $hook ) {
            if ( empty( $wp_filter[ $hook ] ) ) {
                continue;
            }

            foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
                foreach ( $callbacks as $callback ) {
                    if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof \wpshop\GravityForms ) {
                        remove_filter( $hook, $callback['function'], $priority );
                    }
                }
            }
        }
    }

    /**
     * Add EasyCRM status column to entry list
     */
    public static function add_easycrm_column( $columns ) {
        $position = count( $columns ) - 1;

        return array_slice( $columns, 0, $position, true )
            + [ 'easycrm' => 'Ajout EasyCRM' ]
            + array_slice( $columns, $position, null, true );
    }

    /**
     * Populate EasyCRM status column
     */
    public static function populate_easycrm_column( $value, $form_id, $field_id, $entry ) {
        if ( $field_id === 'easycrm' ) {

            $dolibarr_url = API_Client::get_api_url();

            if ( ! empty( gform_get_meta( $entry['id'], 'easycrm_project_id' ) ) ) {
                return '<span><a href="' . esc_url( $dolibarr_url . '/projet/card.php?id=' . gform_get_meta( $entry['id'], 'easycrm_project_id' ) ) . '" style="color: #32CD32; font-weight: bold;" target="_blank">Importé <span class="dashicons dashicons-external"></span></a></span>';
            } else {
                return '<span style="color: #DC143C; font-weight: bold;">Non importé</span>';
            }
        }
        return $value;
    }

    /**
     * Add custom bulk action
     */
    public static function add_bulk_action( $actions, $form_id ) {
        return array_merge( [ 'send_dolibarr' => 'Envoyer dans Dolibarr' ], $actions );
    }

    /**
     * Handle bulk action execution
     */
    public static function handle_bulk_action( $action, $entries, $form_id ) {

        if ( $action === 'send_dolibarr' ) {

            $form   = \GFAPI::get_form( $form_id );

            $fields = [];

            foreach ( $form['fields'] as $field ) {
                if ( ! empty( $field->inputs ) ) {
                    foreach ( $field->inputs as $input ) {
                        $fields[ $input['id'] ] = $input['label'];
                    }
                } else {
                    $fields[ $field->id ] = $field->reedcrm_dolibarr_field ?? (!empty($field->adminLabel) ? $field->adminLabel : $field->label);
                }
            }

            $projects       = [];
            $success_count  = 0;
            $error_count    = 0;
            $errors         = [];

            foreach ( $entries as $entry_id ) {
                $entry     = \GFAPI::get_entry( $entry_id );

                $notes       = \GFAPI::get_notes( array( 'entry_id' => $entry_id ) );
                $description = '';
                foreach ( $notes as $note ) {
                    if (empty($note->user_id)) {
                        continue;
                    }
                    $description .= $note->user_name . ' (' . $note->date_created . "): " . $note->value . "<br>";
                }

                $projectId = gform_get_meta( $entry_id, 'easycrm_project_id' );

                // The API client leaves the reason of a failed call in this transient: cleared before each call so
                // that an entry never shows the error of the previous one.
                delete_transient( 'wps_request_error' );

                if ( ! empty( $projectId ) ) {
                    // Update projet existant
                    $result = API_Client::put(
                        'projects/' . $projectId,
                        [ 'date_start' => strtotime( $entry['date_created'] ) ]
                    );

                    if ( ! $result ) {
                        $error_count++;
                        $errors[] = "Entrée ID $entry_id : Erreur lors de la mise à jour du projet $projectId dans Dolibarr. " . self::get_request_error();
                    } else {
                        $success_count++;
                    }
                    continue;
                }

                // Nouveau projet
                $projects[ $entry_id ] = [];

                foreach ( $fields as $field_id => $field_label ) {
                    if ( isset( $entry[ $field_id ] ) ) {
                        $projects[ $entry_id ][ $field_label ] = $entry[ $field_id ];
                    }
                }

                $url  = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                        . '://' . $_SERVER['HTTP_HOST']
                        . strtok($_SERVER['REQUEST_URI'], '?');
                $query = [];
                parse_str($_SERVER['QUERY_STRING'], $query);
                $query['lid']  = $entry_id;
                $query['view'] = 'entry';


                $result = API_Client::post(
                    'reedcrm/createProject',
                    [
                        'title'           => $projects[ $entry_id ]['title'] ?? $projects[ $entry_id ]['Société'] ?? '',
                        'lastname'        => $projects[ $entry_id ]['lastname'] ?? $projects[ $entry_id ]['Nom'] ?? '',
                        'firstname'       => $projects[ $entry_id ]['firstname'] ?? $projects[ $entry_id ]['Prénom'] ?? '',
                        'email'           => $projects[ $entry_id ]['email'] ?? $projects[ $entry_id ]['E-mail'] ?? '',
                        'phone'           => $projects[ $entry_id ]['phone'] ?? $projects[ $entry_id ]['Téléphone'] ?? '',
                        'date_start'      => strtotime( $entry['date_created'] ),
                        'description'     => $projects[ $entry_id ]['description'] ?? $projects[ $entry_id ]['Commentaires'] ?? '',
                        'gravityform_url' => $url . '?' . http_build_query($query)
                    ]
                );

                if ( ! $result ) {
                    $error_count++;
                    $errors[] = "Entrée ID $entry_id : Erreur lors de l'envoi vers Dolibarr. " . self::get_request_error();
                } else {
                    $success_count++;
                    gform_delete_meta( $entry_id, 'easycrm_project_id' );
                    gform_update_meta( $entry_id, 'easycrm_project_id', $result->project_id );
                }
            }

            // Gravity Forms runs the bulk actions while it prints the entry list, after the page has started: a
            // redirection cannot be sent any more and an exit would cut the page. The result is printed where
            // Gravity Forms prints its own messages instead.
            self::print_bulk_result( $success_count, $errors );
        }
    }

    /**
     * Reason of the last failed call to Dolibarr, as left by the API client.
     *
     * @return string
     */
    private static function get_request_error() {
        $error = get_transient( 'wps_request_error' );

        return ! empty( $error ) ? 'Réponse de Dolibarr : ' . $error : 'Réponse de Dolibarr vide ou illisible.';
    }

    /**
     * Print the result of the "send to Dolibarr" bulk action above the entry list.
     *
     * @param int      $success_count Number of entries sent.
     * @param string[] $errors        One message per entry that failed.
     */
    private static function print_bulk_result( $success_count, $errors ) {
        if ( $success_count > 0 ) {
            echo '<div class="alert success"><p>' . esc_html( sprintf( '%d entrée(s) envoyée(s) dans Dolibarr.', $success_count ) ) . '</p></div>';
        }

        if ( ! empty( $errors ) ) {
            echo '<div class="alert error"><p>' . esc_html( sprintf( '%d entrée(s) en erreur :', count( $errors ) ) ) . '</p><ul>';
            foreach ( $errors as $error ) {
                echo '<li>' . esc_html( $error ) . '</li>';
            }
            echo '</ul></div>';
        }
    }

    /**
     * Add form settings for EasyCRM auto-sending using modern API
     */
    public static function add_form_settings_fields( $fields, $form ) {

        // Dolibarr resolves the "project" type itself, so the filter travels with the request: its answer drops
        // the MAP_ID map the type id used to be read from. A missing key, an unreachable instance or a user
        // without the right to read the categories all give nothing back, and the settings page still has to open.
        $res        = API_Client::get( 'categories?type=project&limit=0' );
        $categories = [];

        if ( is_array( $res ) ) {
            foreach ( $res as $category ) {
                if ( isset( $category->id, $category->label ) ) {
                    $categories[] = [
                        'label' => $category->label,
                        'value' => $category->id,
                    ];
                }
            }
        }

        $categories[] = [ 'label' => esc_html__( 'Sélectionnez une catégorie', 'reedcrm' ), 'value' => -1 ];

        $fields['reedcrm_settings'] = [
            'title'       => esc_html__( 'Paramètres ReedCRM', 'reedcrm' ),
            'description' => count( $categories ) > 1 ? '' : esc_html__( 'Aucune catégorie de projet n\'a pu être lue dans Dolibarr : vérifiez l\'URL, la clé API et les droits de l\'utilisateur API dans les réglages ReedCRM.', 'reedcrm' ),
            'fields'      => [
                [
                    'name'          => 'reedcrm_auto_send',
                    'type'          => 'checkbox',
                    'label'         => esc_html__( 'Envoi automatique vers Dolibarr', 'reedcrm' ),
                    'description'   => esc_html__( 'Activer l\'envoi automatique des entrées vers Dolibarr via cron', 'reedcrm' ),
                    'choices'       => [
                        [
                            'name'  => 'easycrm_auto_send',
                            'label' => esc_html__( 'Activer l\'envoi automatique', 'reedcrm' ),
                            'value' => '1'
                        ]
                    ],
                    'default_value' => '0'
                ],
                [
                    'name'        => 'reedcrm_categorie',
                    'type'        => 'select',
                    'label'       => esc_html__( 'Catégorie par défaut', 'reedcrm' ),
                    'description' => esc_html__( 'Choisissez la catégorie par défaut du projet dans Dolibarr', 'reedcrm' ),
                    'choices'     => $categories,
                    'default_value' => -1
                ]
            ]
        ];

        return $fields;
    }

    /**
     * Check if auto-send is enabled for a form
     */
    public static function is_auto_send_enabled( $form_id ) {
        $form = \GFAPI::get_form( $form_id );
        return isset( $form['reedcrm_auto_send'] ) && $form['reedcrm_auto_send'] === '1';
    }

    public static function reedcrm_advanced_settings( $position, $form_id ) {
        //create settings on position -1 (right after Field Label)
        if ( $position == -1 ) {
            ?>
            <li class="reedcrm_dolibarr_field_setting field_setting">
                <label class="section_label"><?= _e('Champ Dolibarr', 'reedcrm') ?></label>
                <select id="field_reedcrm_dolibarr_name_value" onchange="SetFieldProperty('reedcrm_dolibarr_field', this.value);">
                    <option value="">-- Sélectionnez --</option>
                    <option value="title"><?php _e("Titre", 'reedcrm'); ?></option>
                    <option value="lastname-firstname"><?php _e("Nom et Prénom", 'reedcrm'); ?></option>
                    <option value="lastname"><?php _e("Nom", 'reedcrm'); ?></option>
                    <option value="firstname"><?php _e("Prénom", 'reedcrm'); ?></option>
                    <option value="email"><?php _e("E-mail", 'reedcrm'); ?></option>
                    <option value="phone"><?php _e("Téléphone", 'reedcrm'); ?></option>
                </select>
            </li>
            <?php
        }
    }

    public static function editor_script(){
        ?>
        <script type='text/javascript'>
            jQuery(document).bind('gform_load_field_settings', function(event, field, form){
                jQuery('.reedcrm_dolibarr_field_setting select').val(field.reedcrm_dolibarr_field || '');
                jQuery('.reedcrm_dolibarr_field_setting').show();
            });
        </script>
        <?php
    }
}