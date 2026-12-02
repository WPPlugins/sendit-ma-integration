<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Classe Sendit_Admin_Settings
 *
 * Gère toute la logique de l'interface d'administration.
 */
class Sendit_Admin_Settings {

    /**
     * Constructeur
     */
    public function __construct() {
        // Ajouter la page de réglages au menu admin
        add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
        
        // Initialiser les réglages (enregistrer les champs)
        add_action( 'admin_init', array( $this, 'settings_init' ) );
        
        // Hooks AJAX pour les boutons de test et de synchronisation
        add_action( 'wp_ajax_sendit_ma_test_api', array( $this, 'ajax_test_api_callback' ) );
        add_action( 'wp_ajax_sendit_ma_sync_districts', array( $this, 'ajax_sync_districts_callback' ) );

        // Synchronisation automatique après l'enregistrement des réglages.
        add_action( 'admin_init', array( $this, 'maybe_auto_sync_districts' ), 20 );
        add_action( 'admin_notices', array( $this, 'render_auto_sync_notice' ) );

        // options.php exige manage_options par défaut : on lui donne la même
        // capacité qu'à la page, sinon l'enregistrement serait refusé.
        add_filter( 'option_page_capability_sendit_ma_integration_settings', array( __CLASS__, 'capability' ) );
    }

    /**
     * Capacité requise pour les réglages Sendit : page, enregistrement, test
     * des clés, synchronisation des villes et nouveau jeton de webhook.
     *
     * manage_woocommerce, comme les réglages Livraison et Paiements de
     * WooCommerce : le gérant de la boutique branche son propre compte Sendit
     * sans être administrateur du site (cas des réseaux multisite). Le filtre
     * « sendit_ma_settings_capability » permet de la restreindre, par exemple
     * à 'manage_options'.
     *
     * @return string
     */
    public static function capability() {
        $capability = apply_filters( 'sendit_ma_settings_capability', 'manage_woocommerce' );
        return ( is_string( $capability ) && '' !== $capability ) ? $capability : 'manage_options';
    }

    /* -------------------------------------------------------------------
     * SYNCHRONISATION AUTOMATIQUE DES VILLES
     * ------------------------------------------------------------------- */

    /**
     * Empreinte des clés API en cours, pour détecter un changement de compte.
     *
     * Les clés elles-mêmes ne sont jamais stockées ailleurs que dans leur
     * propre option : on n'en conserve qu'un condensé.
     */
    private static function keys_fingerprint() {
        $keys = Sendit_MA_Orders::keys();
        if ( '' === $keys['public_key'] || '' === $keys['secret_key'] ) {
            return '';
        }
        return md5( $keys['public_key'] . '|' . $keys['secret_key'] );
    }

    /**
     * Synchronise la liste des villes juste après un enregistrement des
     * réglages, sans que le marchand ait à cliquer sur un second bouton.
     *
     * La synchronisation n'est relancée que si elle sert à quelque chose :
     * des clés viennent d'être saisies ou modifiées, ou la liste est vide.
     * Enregistrer à nouveau les mêmes réglages ne déclenche donc pas un
     * appel réseau de plusieurs secondes à chaque fois.
     */
    public function maybe_auto_sync_districts() {
        if ( ! is_admin() || ! current_user_can( self::capability() ) ) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Simple lecture de contexte ; l'enregistrement lui-même a déjà été validé par options.php.
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Idem.
        $saved = isset( $_GET['settings-updated'] );
        if ( 'sendit-ma-settings' !== $page || ! $saved ) {
            return;
        }

        $fingerprint = self::keys_fingerprint();
        if ( '' === $fingerprint ) {
            return; // Clés incomplètes : rien à synchroniser.
        }

        $keys_changed = ( get_option( 'sendit_ma_keys_fingerprint' ) !== $fingerprint );
        $list_empty   = ! get_option( 'sendit_ma_all_districts_list' );
        if ( ! $keys_changed && ! $list_empty ) {
            return;
        }

        if ( ! class_exists( 'Sendit_API_Handler' ) ) {
            require_once SENDIT_MA_PLUGIN_DIR . 'includes/class-sendit-api-handler.php';
        }
        $handler = new Sendit_API_Handler();
        $result  = $handler->sync_all_districts();

        // L'empreinte n'est enregistrée qu'en cas de succès : sur des clés
        // invalides, le prochain enregistrement réessaiera au lieu de
        // considérer la boutique comme synchronisée.
        if ( empty( $result['error'] ) ) {
            update_option( 'sendit_ma_keys_fingerprint', $fingerprint, false );
            $count = count( (array) get_option( 'sendit_ma_all_districts_list', array() ) );
            set_transient( 'sendit_ma_auto_sync_notice', array(
                'type'  => 'success',
                /* translators: %d is the number of cities retrieved from Sendit.ma. */
                'text'  => sprintf( __( 'Liste des villes synchronisée automatiquement : %d villes disponibles.', 'sendit-ma-integration' ), $count ),
            ), MINUTE_IN_SECONDS );
            return;
        }

        set_transient( 'sendit_ma_auto_sync_notice', array(
            'type' => 'error',
            /* translators: %s is the error message returned by the Sendit.ma API. */
            'text' => sprintf( __( 'Réglages enregistrés, mais la synchronisation des villes a échoué : %s', 'sendit-ma-integration' ), $result['message'] ),
        ), MINUTE_IN_SECONDS );
    }

    /**
     * Affiche le résultat de la synchronisation automatique.
     */
    public function render_auto_sync_notice() {
        // L'avis ne concerne que la page de réglages Sendit : l'afficher
        // ailleurs dans l'administration reviendrait à s'inviter sur des
        // écrans qui n'ont rien à voir avec le plugin.
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || 'woocommerce_page_sendit-ma-settings' !== $screen->id ) {
            return;
        }

        $notice = get_transient( 'sendit_ma_auto_sync_notice' );
        if ( ! $notice || ! is_array( $notice ) ) {
            return;
        }
        delete_transient( 'sendit_ma_auto_sync_notice' );

        $class = ( 'error' === $notice['type'] ) ? 'notice-error' : 'notice-success';
        printf(
            '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
            esc_attr( $class ),
            esc_html( $notice['text'] )
        );
    }

    /* -------------------------------------------------------------------
     * GESTION DE LA PAGE DE RÉGLAGES (ADMIN MENU)
     * ------------------------------------------------------------------- */

    public function add_menu_page() {
        // Enregistrer notre page
        $hook = add_submenu_page(
            'woocommerce',
            __( 'Réglages Sendit.ma', 'sendit-ma-integration' ),
            'Sendit.ma',
            self::capability(),
            'sendit-ma-settings', 
            array( $this, 'render_settings_page_content' )
        );
        
        // Ajouter un hook pour charger notre CSS uniquement sur cette page
        add_action( 'load-' . $hook, array( $this, 'enqueue_admin_styles' ) );
    }
    
    public function enqueue_admin_styles() {
        // Les assets sont mis en file depuis admin_enqueue_scripts, le hook
        // prévu pour cela : il garantit que les dépendances déclarées
        // (jQuery, postbox, selectWoo) sont résolues et chargées avant nous.
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_settings_assets' ) );

        // Comportement des « postbox » de WordPress.
        wp_enqueue_script( 'common' );
        wp_enqueue_script( 'wp-lists' );
    }


    /**
     * Enregistre les sections et les champs de la page de réglages.
     */
    public function settings_init() {
        // Enregistrer les options existantes
        register_setting( 'sendit_ma_integration_settings', 'sendit_public_key', [
            'sanitize_callback' => array( $this, 'sanitize_api_key' ),
            'default'           => '',
        ] );
        register_setting( 'sendit_ma_integration_settings', 'sendit_secret_key', [
            'sanitize_callback' => array( $this, 'sanitize_secret_key' ),
            'default'           => '',
        ] );

        // Autres méthodes de livraison quand Sendit s'applique au panier.
        register_setting( 'sendit_ma_integration_settings', 'sendit_ma_other_methods', [
            'sanitize_callback' => array( $this, 'sanitize_other_methods' ),
            'default'           => 'hide',
        ] );
        register_setting( 'sendit_ma_integration_settings', 'sendit_default_pickup_district_id', [
            'sanitize_callback' => array( $this, 'sanitize_district_id' ),
            'default'           => 0,
        ] );

        // NOUVEAU : Enregistrer l'option de stratégie
        register_setting( 'sendit_ma_integration_settings', 'sendit_shipping_strategy', [
            'sanitize_callback' => array( $this, 'sanitize_shipping_strategy' ),
            'default'           => 'per_product',
        ] );

        // NOUVEAU : Valeurs par défaut pour les options de colis (allow_try / allow_open)
        register_setting( 'sendit_ma_integration_settings', 'sendit_ma_default_allow_try', [
            'sanitize_callback' => array( $this, 'sanitize_yes_no' ),
            'default'           => 'no',
        ] );
        register_setting( 'sendit_ma_integration_settings', 'sendit_ma_default_allow_open', [
            'sanitize_callback' => array( $this, 'sanitize_yes_no' ),
            'default'           => 'yes',
        ] );

        // NOUVEAU : Rendre le téléphone obligatoire au checkout.
        register_setting( 'sendit_ma_integration_settings', 'sendit_ma_force_phone_required', [
            'sanitize_callback' => array( $this, 'sanitize_yes_no' ),
            'default'           => 'yes',
        ] );

        // NOUVEAU : Statuts de commande qui déclenchent l'envoi automatique à Sendit
        register_setting( 'sendit_ma_integration_settings', 'sendit_ma_auto_send_statuses', [
            'sanitize_callback' => array( $this, 'sanitize_status_list' ),
            'default'           => array(),
        ] );

        // Section 1: Clés API
        add_settings_section(
            'sendit_ma_section_developers', 
            __( 'Configuration de l\'API', 'sendit-ma-integration' ), 
            array( $this, 'render_section_developers_cb' ),
            'sendit-ma-settings' 
        );

        // Champ: Public Key
        add_settings_field('sendit_public_key_field', __( 'Public Key (Clé Publique)', 'sendit-ma-integration' ), array( $this, 'render_text_element_cb' ), 'sendit-ma-settings', 'sendit_ma_section_developers', ['label_for' => 'sendit_public_key', 'option_name' => 'sendit_public_key', 'type' => 'text']);
        
        // Champ: Secret Key
        add_settings_field('sendit_secret_key_field', __( 'Secret Key (Clé Secrète)', 'sendit-ma-integration' ), array( $this, 'render_text_element_cb' ), 'sendit-ma-settings', 'sendit_ma_section_developers', ['label_for' => 'sendit_secret_key', 'option_name' => 'sendit_secret_key', 'type' => 'password']);

        // NOUVEAU CHAMP : Stratégie d'activation
        add_settings_field(
            'sendit_shipping_strategy_field',
            __( 'Mode d\'activation Sendit', 'sendit-ma-integration' ),
            array( $this, 'render_shipping_strategy_cb' ),
            'sendit-ma-settings',
            'sendit_ma_section_developers'
        );

        add_settings_field(
            'sendit_ma_other_methods_field',
            __( 'Autres méthodes de livraison', 'sendit-ma-integration' ),
            array( $this, 'render_other_methods_cb' ),
            'sendit-ma-settings',
            'sendit_ma_section_developers'
        );

        // Champ: District de Ramassage
        add_settings_field(
            'sendit_default_pickup_district_id_field', 
            __( 'District de Ramassage par Défaut', 'sendit-ma-integration' ), 
            array( $this, 'render_dynamic_pickup_select_cb' ),
            'sendit-ma-settings', 
            'sendit_ma_section_developers', 
            [
                'label_for' => 'sendit_default_pickup_district_id', 
                'option_name' => 'sendit_default_pickup_district_id', 
                'description' => __( 'Choisissez votre district de ramassage. (Liste chargée depuis l\'API)', 'sendit-ma-integration' ),
            ]
        );

        // NOUVEAU : Section Options par défaut des colis
        add_settings_section(
            'sendit_ma_section_defaults',
            __( 'Options par défaut des colis', 'sendit-ma-integration' ),
            array( $this, 'render_section_defaults_cb' ),
            'sendit-ma-settings'
        );

        add_settings_field(
            'sendit_ma_default_allow_try_field',
            __( 'Autoriser l\'essayage par défaut', 'sendit-ma-integration' ),
            array( $this, 'render_yes_no_select_cb' ),
            'sendit-ma-settings',
            'sendit_ma_section_defaults',
            [
                'label_for'   => 'sendit_ma_default_allow_try',
                'option_name' => 'sendit_ma_default_allow_try',
                'default'     => 'no',
                'description' => __( 'Valeur appliquée à toutes les nouvelles commandes. Peut être surchargée individuellement sur chaque commande.', 'sendit-ma-integration' ),
            ]
        );

        add_settings_field(
            'sendit_ma_default_allow_open_field',
            __( 'Autoriser l\'ouverture par défaut', 'sendit-ma-integration' ),
            array( $this, 'render_yes_no_select_cb' ),
            'sendit-ma-settings',
            'sendit_ma_section_defaults',
            [
                'label_for'   => 'sendit_ma_default_allow_open',
                'option_name' => 'sendit_ma_default_allow_open',
                'default'     => 'yes',
                'description' => __( 'Valeur appliquée à toutes les nouvelles commandes. Peut être surchargée individuellement sur chaque commande.', 'sendit-ma-integration' ),
            ]
        );

        // NOUVEAU : Section Automatisation
        add_settings_section(
            'sendit_ma_section_automation',
            __( 'Automatisation', 'sendit-ma-integration' ),
            array( $this, 'render_section_automation_cb' ),
            'sendit-ma-settings'
        );

        add_settings_field(
            'sendit_ma_force_phone_required_field',
            __( 'Téléphone obligatoire au checkout', 'sendit-ma-integration' ),
            array( $this, 'render_yes_no_select_cb' ),
            'sendit-ma-settings',
            'sendit_ma_section_automation',
            [
                'label_for'   => 'sendit_ma_force_phone_required',
                'option_name' => 'sendit_ma_force_phone_required',
                'default'     => 'yes',
                'description' => __( 'Sendit refuse tout colis sans numéro de téléphone. Le checkout en blocs de WooCommerce laisse ce champ optionnel par défaut : une commande peut alors être passée sans téléphone, et son envoi à Sendit échouera systématiquement. Laissez sur « Oui » sauf si vous n\'utilisez Sendit que pour une partie de vos produits.', 'sendit-ma-integration' ),
            ]
        );

        add_settings_field(
            'sendit_ma_auto_send_statuses_field',
            __( 'Envoyer automatiquement à Sendit lors du passage au statut', 'sendit-ma-integration' ),
            array( $this, 'render_auto_send_statuses_cb' ),
            'sendit-ma-settings',
            'sendit_ma_section_automation'
        );
    }

    /**
     * Sanitisation simple yes/no.
     */
    public function sanitize_yes_no( $value ) {
        // Comparaison stricte : une valeur non scalaire (tableau imbriqué
        // envoyé à la main dans la requête) ne vaut jamais 'yes' et retombe
        // donc sur 'no' sans jamais atteindre une fonction de chaîne.
        return ( 'yes' === $value ) ? 'yes' : 'no';
    }

    /**
     * Sanitise l'identifiant du district de ramassage.
     *
     * Remplace intval() : appelé directement comme sanitize_callback, intval()
     * reçoit sans broncher un tableau et renvoie 1, ce qui désignerait un
     * district arbitraire. Toute valeur non scalaire est ramenée à 0, c'est
     * à dire « aucun district choisi ».
     */
    public function sanitize_district_id( $value ) {
        return is_scalar( $value ) ? absint( $value ) : 0;
    }

    /**
     * Sanitise une clé API Sendit.
     *
     * Les clés sont des jetons opaques : on retire les espaces de bord et tout
     * caractère de contrôle, sans rien supposer d'autre sur leur format.
     */
    public function sanitize_api_key( $value ) {
        // sanitize_text_field() attend une chaîne : lui passer un tableau
        // déclenche une erreur PHP 8. Une clé API n'est jamais un tableau, on
        // traite donc ce cas comme une absence de clé.
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        return trim( sanitize_text_field( (string) $value ) );
    }

    /**
     * Sanitise la clé secrète.
     *
     * La clé enregistrée n'est plus réaffichée dans la page (elle figurait
     * en clair dans le code HTML, même dans un champ masqué) : un champ laissé
     * vide signifie donc « garder la clé actuelle ».
     */
    public function sanitize_secret_key( $value ) {
        $value = $this->sanitize_api_key( $value );
        if ( '' === $value ) {
            return (string) get_option( 'sendit_secret_key', '' );
        }
        return $value;
    }

    public function sanitize_other_methods( $value ) {
        return ( 'show' === $value ) ? 'show' : 'hide';
    }

    /**
     * Sanitise la stratégie d'application des frais Sendit.
     *
     * Toute valeur inconnue retombe sur 'per_product', le mode le moins
     * intrusif : Sendit ne s'applique qu'aux produits explicitement cochés.
     */
    public function sanitize_shipping_strategy( $value ) {
        if ( ! is_scalar( $value ) ) {
            return 'per_product';
        }
        $allowed = array( 'per_product', 'force_all', 'disable_all' );
        return in_array( $value, $allowed, true ) ? $value : 'per_product';
    }

    /**
     * Sanitise la liste de statuts WooCommerce (slugs sans préfixe wc-) qui
     * déclenchent l'envoi automatique vers Sendit. Un seul statut autorisé.
     *
     * Le statut 'completed' est volontairement exclu : il est utilisé en interne
     * comme équivalent du statut Sendit "DELIVERED" reçu via webhook, le mapper
     * comme déclencheur entrerait donc en conflit avec le suivi de livraison.
     */
    public function sanitize_status_list( $value ) {
        if ( ! is_array( $value ) ) {
            return array();
        }
        $allowed = self::get_auto_send_allowed_statuses();
        foreach ( $value as $slug ) {
            // Le contenu du tableau vient de la requête : rien ne garantit que
            // ses entrées soient des chaînes. Une entrée imbriquée atteindrait
            // sanitize_key() sous forme de tableau, et strtolower() lèverait
            // une TypeError fatale à l'enregistrement des réglages.
            if ( ! is_scalar( $slug ) ) {
                continue;
            }
            $slug = sanitize_key( (string) $slug );
            if ( $slug === '' ) {
                continue; // Ignore le marqueur de champ caché (état "Désactivé").
            }
            if ( in_array( $slug, $allowed, true ) ) {
                return array( $slug ); // Un seul déclencheur autorisé.
            }
        }
        return array();
    }

    /**
     * Liste des statuts WooCommerce autorisés comme déclencheurs d'envoi
     * automatique vers Sendit. Source unique de vérité pour l'admin et le hook.
     *
     * @return string[]
     */
    public static function get_auto_send_allowed_statuses() {
        return array( 'pending', 'processing', 'on-hold' );
    }

    /* -------------------------------------------------------------------
     * RENDU DES CHAMPS (CALLBACKS DE RENDU)
     * ------------------------------------------------------------------- */

    /**
     * Charge les assets de la page de réglages.
     *
     * Le CSS et le JavaScript vivaient auparavant en ligne dans le HTML de la
     * page. Les sortir dans des fichiers permet leur mise en cache, et surtout
     * de passer les URL, jetons et libellés traduits par wp_localize_script :
     * ils étaient jusqu'ici interpolés directement dans le script, sans
     * échappement adapté au contexte JavaScript.
     */
    public function enqueue_settings_assets() {
        $base = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/';
        $ver  = defined( 'SENDIT_MA_VERSION' ) ? SENDIT_MA_VERSION : false;

        wp_enqueue_style( 'sendit-admin', $base . 'css/sendit-admin.css', array(), $ver );

        wp_enqueue_script(
            'sendit-admin',
            $base . 'js/sendit-admin.js',
            array( 'jquery', 'postbox', 'selectWoo' ),
            $ver,
            true
        );

        wp_localize_script( 'sendit-admin', 'senditAdmin', array(
            'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
            'nonceTest' => wp_create_nonce( 'sendit_ma_api_test_nonce' ),
            'nonceSync' => wp_create_nonce( 'sendit_ma_sync_nonce' ),
            'i18n'      => array(
                'connecting'       => __( 'Connexion en cours...', 'sendit-ma-integration' ),
                'syncing'          => __( 'Synchronisation en cours...', 'sendit-ma-integration' ),
                'reloading'        => __( 'La page va se recharger...', 'sendit-ma-integration' ),
                'connectionFailed' => __( 'Échec de la connexion.', 'sendit-ma-integration' ),
                'ajaxError'        => __( 'Erreur de requête AJAX. Vérifiez la console du navigateur.', 'sendit-ma-integration' ),
            ),
        ) );
    }


    /**
     * Affiche le contenu HTML de la page de réglages
     */
    public function render_settings_page_content() {
        if ( ! current_user_can( self::capability() ) ) {
            return;
        }
        
        wp_enqueue_script( 'wc-enhanced-select' );
        wp_enqueue_style( 'woocommerce_admin_styles' );

        // L'URL du webhook inclut un token secret propre à ce site pour
        // empêcher qu'un tiers connaissant la structure d'URL puisse modifier
        // les statuts des commandes. Le token est généré à la demande.
        $webhook_token = Sendit_MA_Webhook_Handler::get_webhook_token();
        $webhook_url   = add_query_arg(
            array(
                'wc-api' => 'sendit_ma_webhook',
                'token'  => $webhook_token,
            ),
            get_home_url( null, 'index.php', 'https' )
        );
        
        $logo_url = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/logo.png';

        if ( isset( $_GET['settings-updated'] ) ) {
            settings_errors( 'sendit_messages' );
        }
        ?>
        <div class="wrap" id="sendit-settings-page">
            
            <div class="sendit-header">
                <img src="<?php echo esc_url( $logo_url ); ?>" alt="Sendit.ma" width="250" height="69" />
                <h1><?php esc_html_e( 'Réglages', 'sendit-ma-integration' ); ?></h1>
            </div>

            <div class="sendit-content-wrap">

                <div class="sendit-main-content">
                    <div class="sendit-form-container">
                        <form action="options.php" method="post" id="sendit-settings-form">
                            <?php
                            settings_fields( 'sendit_ma_integration_settings' );
                            do_settings_sections( 'sendit-ma-settings' );
                            ?>
                            
                            <hr>
                            <h2><?php esc_html_e( 'Actions', 'sendit-ma-integration' ); ?></h2>
                            <p><?php esc_html_e( 'La liste des villes est synchronisée automatiquement à l\'enregistrement de vos clés, puis une fois par semaine. Ces boutons ne servent qu\'à vérifier la connexion ou à forcer une mise à jour immédiate.', 'sendit-ma-integration' ); ?></p>
                            
                            <p>
                                <button type="button" class="button" id="sendit-api-test-button"><?php esc_html_e( 'Tester l\'API', 'sendit-ma-integration' ); ?></button>
                                <button type="button" class="button-primary" id="sendit-sync-districts-button" style="margin-left: 10px;"><?php esc_html_e( 'Forcer la synchronisation des villes', 'sendit-ma-integration' ); ?></button>
                            </p>
                            <p class="sendit-action-status">
                                <span id="sendit-test-message"></span>
                                <span id="sendit-sync-message"></span>
                            </p>
                            
                            <hr style="margin-top: 20px;">
                            <p class="submit">
                                <?php submit_button( __( 'Sauvegarder les changements', 'sendit-ma-integration' ), 'primary', 'submit', false ); ?>
                            </p>
                        </form>
                    </div>
                </div>

                <div class="sendit-sidebar-content">
                    <div id="postbox-container-1" class="postbox-container">
                        
                        <div class="postbox">
                            <h2><?php esc_html_e( 'Webhook de Statut Sendit.ma', 'sendit-ma-integration' ); ?></h2>
                            <div class="inside">
                                <p><?php esc_html_e( 'Copiez cette URL dans la section Webhook de votre plateforme Sendit.ma.', 'sendit-ma-integration' ); ?></p>
                                <div class="sendit-input-group">
                                    <input type="text" value="<?php echo esc_url( $webhook_url ); ?>" id="sendit-webhook-url-field" class="sendit-webhook-url" readonly="readonly" />
                                    <button type="button" class="button button-secondary" id="sendit-copy-webhook-button" title="<?php esc_attr_e( 'Copier dans le presse-papiers', 'sendit-ma-integration' ); ?>">
                                        <span class="dashicons dashicons-admin-page"></span>
                                    </button>
                                </div>
                                <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Simple affichage après redirection. ?>
                                <?php if ( isset( $_GET['sendit_webhook_rotated'] ) ) : ?>
                                    <p style="color:#00a32a;"><strong><?php esc_html_e( 'Nouvelle URL générée. Collez-la maintenant dans votre compte Sendit : l\'ancienne cessera de fonctionner dans 15 minutes.', 'sendit-ma-integration' ); ?></strong></p>
                                <?php endif; ?>
                                <p class="description"><?php esc_html_e( 'Cette URL contient un secret. Si elle a été partagée par erreur, générez-en une nouvelle.', 'sendit-ma-integration' ); ?></p>
                                <p>
                                    <a class="button sendit-confirm" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sendit_ma_rotate_webhook' ), 'sendit_ma_rotate_webhook' ) ); ?>" data-confirm="<?php esc_attr_e( 'Générer une nouvelle URL ? Il faudra la coller dans votre compte Sendit.', 'sendit-ma-integration' ); ?>"><?php esc_html_e( 'Générer une nouvelle URL', 'sendit-ma-integration' ); ?></a>
                                </p>
                            </div>
                        </div>

                    </div>
                </div> 
            </div> 
        </div> 

        <?php
    }

    /**
     * Affiche la description de la section API.
     */
    public function render_section_developers_cb( $args ) {
        ?>
        <p id="<?php echo esc_attr( $args['id'] ); ?>">
            <?php esc_html_e( 'Veuillez entrer vos clés API Sendit.ma. Le Ville de Ramassage est obligatoire pour toute livraison.', 'sendit-ma-integration' ); ?>
        </p>
        <?php
    }

    /**
     * NOUVEAU : Description de la section Automatisation.
     */
    public function render_section_automation_cb( $args ) {
        ?>
        <p id="<?php echo esc_attr( $args['id'] ); ?>">
            <?php esc_html_e( 'Permet de créer automatiquement le colis Sendit dès qu\'une commande passe à l\'un des statuts cochés. Pratique notamment depuis l\'application mobile WooCommerce où les actions personnalisées ne sont pas disponibles.', 'sendit-ma-integration' ); ?>
            <?php esc_html_e( 'L\'envoi part en arrière-plan quelques secondes plus tard, et ne concerne que les commandes livrées au Maroc par Sendit ou en livraison gratuite (pas les retraits en boutique ni les autres transporteurs).', 'sendit-ma-integration' ); ?>
        </p>
        <?php
    }

    /**
     * NOUVEAU : Rendu de la liste de boutons radio pour le statut déclencheur.
     *
     * Restreint à 'completed' ou 'on-hold' (ou désactivé) pour éviter les
     * Rend la liste des statuts qui déclenchent l'envoi automatique vers Sendit.
     *
     * Sélection unique (boutons radio) avec une option « Désactivé » par défaut.
     * Le statut 'completed' n'est pas proposé car il est réservé au statut
     * "DELIVERED" remonté par le webhook Sendit.
     */
    public function render_auto_send_statuses_cb() {
        $selected = get_option( 'sendit_ma_auto_send_statuses', array() );
        if ( ! is_array( $selected ) ) {
            $selected = array();
        }
        $allowed = self::get_auto_send_allowed_statuses();
        $current = '';
        foreach ( $selected as $slug ) {
            if ( in_array( $slug, $allowed, true ) ) {
                $current = $slug;
                break;
            }
        }

        $statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
        if ( empty( $statuses ) ) {
            esc_html_e( 'WooCommerce n\'est pas actif.', 'sendit-ma-integration' );
            return;
        }

        // Map slug => libellé WooCommerce, en respectant l'ordre de la whitelist.
        $options = array();
        foreach ( $allowed as $slug ) {
            $key = 'wc-' . $slug;
            if ( isset( $statuses[ $key ] ) ) {
                $options[ $slug ] = $statuses[ $key ];
            }
        }

        echo '<fieldset>';
        // Marqueur caché : garantit la présence de la clé dans $_POST même si
        // l'utilisateur sélectionne « Désactivé » (valeur vide).
        echo '<input type="hidden" name="sendit_ma_auto_send_statuses[]" value="" />';

        // Option « Désactivé » (envoi 100% manuel).
        printf(
            '<label style="display:block;margin-bottom:6px;"><input type="radio" name="sendit_ma_auto_send_statuses[]" value="" %1$s /> %2$s</label>',
            checked( $current, '', false ),
            esc_html__( 'Désactivé (envoi 100% manuel — recommandé)', 'sendit-ma-integration' )
        );

        foreach ( $options as $slug => $label ) {
            printf(
                '<label style="display:block;margin-bottom:6px;"><input type="radio" name="sendit_ma_auto_send_statuses[]" value="%1$s" %2$s /> %3$s</label>',
                esc_attr( $slug ),
                checked( $current, $slug, false ),
                esc_html( $label )
            );
        }
        echo '</fieldset>';
        echo '<p class="description">' . esc_html__( 'Sélectionnez le statut qui doit déclencher la création automatique du colis Sendit. À utiliser avec précaution.', 'sendit-ma-integration' ) . '</p>';
    }

    /**
     * NOUVEAU : Description de la section "Options par défaut des colis".
     */
    public function render_section_defaults_cb( $args ) {
        ?>
        <p id="<?php echo esc_attr( $args['id'] ); ?>">
            <?php esc_html_e( 'Ces valeurs sont envoyées à Sendit pour toutes les nouvelles commandes. Vous pouvez les surcharger commande par commande, ou en masse via la liste des commandes.', 'sendit-ma-integration' ); ?>
        </p>
        <?php
    }

    /**
     * NOUVEAU : Rendu d'un select Oui/Non générique pour les options par défaut.
     */
    public function render_yes_no_select_cb( $args ) {
        $option_name = $args['option_name'];
        $default     = $args['default'] ?? 'yes';
        $description = $args['description'] ?? '';
        $value       = get_option( $option_name, $default );
        if ( $value !== 'yes' && $value !== 'no' ) {
            $value = $default;
        }
        ?>
        <select id="<?php echo esc_attr( $option_name ); ?>" name="<?php echo esc_attr( $option_name ); ?>">
            <option value="yes" <?php selected( $value, 'yes' ); ?>><?php esc_html_e( 'Oui', 'sendit-ma-integration' ); ?></option>
            <option value="no"  <?php selected( $value, 'no' ); ?>><?php esc_html_e( 'Non', 'sendit-ma-integration' ); ?></option>
        </select>
        <?php if ( ! empty( $description ) ) : ?>
            <p class="description"><?php echo esc_html( $description ); ?></p>
        <?php endif; ?>
        <?php
    }

    /**
     * NOUVEAU : Rendu du select pour la stratégie
     */
    public function render_shipping_strategy_cb() {
        $strategy = get_option( 'sendit_shipping_strategy', 'per_product' );
        ?>
        <select name="sendit_shipping_strategy" id="sendit_shipping_strategy">
            <option value="per_product" <?php selected( $strategy, 'per_product' ); ?>>
                <?php esc_html_e( 'Par Produit (Selon la case à cocher)', 'sendit-ma-integration' ); ?>
            </option>
            <option value="force_all" <?php selected( $strategy, 'force_all' ); ?>>
                <?php esc_html_e( 'Forcer Sendit pour TOUS les produits', 'sendit-ma-integration' ); ?>
            </option>
            <option value="disable_all" <?php selected( $strategy, 'disable_all' ); ?>>
                <?php esc_html_e( 'Désactiver Sendit (Utiliser Standard/Gratuit)', 'sendit-ma-integration' ); ?>
            </option>
        </select>
        <p class="description">
            <?php esc_html_e( 'Définit si Sendit s\'applique globalement ou produit par produit.', 'sendit-ma-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Rendu du choix des autres méthodes de livraison.
     */
    public function render_other_methods_cb() {
        $value = get_option( 'sendit_ma_other_methods', 'hide' );
        ?>
        <select name="sendit_ma_other_methods" id="sendit_ma_other_methods">
            <option value="hide" <?php selected( $value, 'hide' ); ?>>
                <?php esc_html_e( 'Masquer les autres transporteurs payants', 'sendit-ma-integration' ); ?>
            </option>
            <option value="show" <?php selected( $value, 'show' ); ?>>
                <?php esc_html_e( 'Les proposer à côté de Sendit', 'sendit-ma-integration' ); ?>
            </option>
        </select>
        <p class="description">
            <?php esc_html_e( 'Quand Sendit s\'applique au panier. La livraison gratuite et le retrait en boutique de WooCommerce restent toujours proposés ; quand la livraison gratuite est disponible, elle remplace le tarif Sendit et la commande est quand même livrée par Sendit.', 'sendit-ma-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Affiche le champ <select> pour le district de ramassage DYNAMIQUEMENT.
     */
    public function render_dynamic_pickup_select_cb( $args ) {
        $option_name = $args['option_name'];
        $current_value = get_option( $option_name );
        
        $pickup_districts = get_option( 'sendit_ma_pickup_districts_list', [] ); 

        ?>
        <select 
            id="<?php echo esc_attr( $option_name ); ?>" 
            name="<?php echo esc_attr( $option_name ); ?>" 
            style="width: 350px;"
            data-placeholder="<?php esc_attr_e( 'Sélectionnez un District', 'sendit-ma-integration' ); ?>"
        >
            <option value="">-- <?php esc_html_e( 'Sélectionnez un District', 'sendit-ma-integration' ); ?> --</option>
            <?php if ( empty( $pickup_districts ) ) : ?>
                <option value="" disabled><?php esc_html_e( 'Veuillez d\'abord "Synchroniser la liste des villes".', 'sendit-ma-integration' ); ?></option>
            <?php else : ?>
                <?php foreach ( $pickup_districts as $id => $name ) : ?>
                    <option value="<?php echo esc_attr( $id ); ?>" <?php selected( $current_value, $id ); ?>>
                        <?php echo esc_html( $name ); ?>
                    </option>
                <?php endforeach; ?>
            <?php endif; ?>
        </select>
        <p class="description">
            <?php echo esc_html( $args['description'] ); ?>
            <?php if ( empty( $pickup_districts ) ) : ?>
                <strong style="color: red; display: block; margin-top: 5px;">
                    <?php esc_html_e( 'Liste vide. Saisissez vos clés API puis enregistrez : la liste des villes sera récupérée automatiquement.', 'sendit-ma-integration' ); ?>
                </strong>
            <?php endif; ?>
        </p>
        <?php
    }

    /**
     * Affiche un champ <input> (text ou password).
     */
    public function render_text_element_cb( $args ) {
        $option_name = $args['option_name'];
        $type = $args['type'] ?? 'text';
        $description = $args['description'] ?? '';

        // Clés définies dans wp-config.php : elles priment, le champ n'est
        // qu'informatif.
        $constants = array(
            'sendit_public_key' => 'SENDIT_MA_PUBLIC_KEY',
            'sendit_secret_key' => 'SENDIT_MA_SECRET_KEY',
        );
        if ( isset( $constants[ $option_name ] ) && defined( $constants[ $option_name ] ) ) {
            printf(
                '<input type="text" id="%1$s" class="regular-text" value="%2$s" disabled="disabled" /><p class="description">%3$s</p>',
                esc_attr( $option_name ),
                esc_attr( 'sendit_secret_key' === $option_name ? '••••••••••••' : (string) constant( $constants[ $option_name ] ) ),
                /* translators: %s: PHP constant name. */
                esc_html( sprintf( __( 'Définie dans wp-config.php (%s).', 'sendit-ma-integration' ), $constants[ $option_name ] ) )
            );
            return;
        }

        // La clé secrète enregistrée n'est jamais renvoyée au navigateur.
        $is_secret   = ( 'sendit_secret_key' === $option_name );
        $value       = $is_secret ? '' : get_option( $option_name );
        $placeholder = ( $is_secret && '' !== (string) get_option( $option_name ) )
            ? __( 'Enregistrée — laissez vide pour la conserver', 'sendit-ma-integration' )
            : '';
        ?>
        <input
            type="<?php echo esc_attr( $type ); ?>"
            id="<?php echo esc_attr( $option_name ); ?>"
            name="<?php echo esc_attr( $option_name ); ?>"
            value="<?php echo esc_attr( $value ); ?>"
            placeholder="<?php echo esc_attr( $placeholder ); ?>"
            class="regular-text"
            autocomplete="<?php echo $is_secret ? 'new-password' : 'off'; ?>"
        />
        <?php if ( ! empty( $description ) ) : ?>
            <p class="description"><?php echo esc_html( $description ); ?></p>
        <?php endif; ?>
        <?php
    }

    /* -------------------------------------------------------------------
     * CALLBACKS AJAX
     * ------------------------------------------------------------------- */

    /**
     * Clés à tester : celles du formulaire, complétées par les clés en
     * vigueur. Le champ de la clé secrète est vide quand une clé est déjà
     * enregistrée (elle n'est plus réaffichée), et les clés définies dans
     * wp-config.php priment toujours sur le formulaire.
     *
     * Appelée uniquement depuis les callbacks AJAX ci-dessous, après
     * check_ajax_referer().
     */
    private static function posted_keys() {
        $current = Sendit_MA_Orders::keys();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce vérifié par l'appelant.
        $public = isset( $_POST['public_key'] ) ? sanitize_text_field( wp_unslash( $_POST['public_key'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Idem.
        $secret = isset( $_POST['secret_key'] ) ? sanitize_text_field( wp_unslash( $_POST['secret_key'] ) ) : '';
        if ( defined( 'SENDIT_MA_PUBLIC_KEY' ) || '' === trim( $public ) ) {
            $public = $current['public_key'];
        }
        if ( defined( 'SENDIT_MA_SECRET_KEY' ) || '' === trim( $secret ) ) {
            $secret = $current['secret_key'];
        }
        return array(
            'public_key' => trim( $public ),
            'secret_key' => trim( $secret ),
        );
    }

    /**
     * Handle de l'AJAX pour tester la connexion API.
     */
    public function ajax_test_api_callback() {
        check_ajax_referer( 'sendit_ma_api_test_nonce', 'security' );

        // Le nonce seul ne suffit pas : ce point d'entrée interroge l'API avec
        // les clés de la boutique, il doit être réservé aux administrateurs.
        if ( ! current_user_can( self::capability() ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission refusée.', 'sendit-ma-integration' ) ) );
            return;
        }

        $keys       = self::posted_keys();
        $public_key = $keys['public_key'];
        $secret_key = $keys['secret_key'];

        if ( empty( $public_key ) || empty( $secret_key ) ) {
            wp_send_json_error( array( 'message' => __( 'Les clés API ne peuvent pas être vides.', 'sendit-ma-integration' ) ) );
            return;
        }

        $api_handler = new Sendit_API_Handler();
        $token_result = $api_handler->get_bearer_token( ['public_key' => $public_key, 'secret_key' => $secret_key] );

        if ( is_string($token_result) ) {
            wp_send_json_success( array( 'message' => __( '✅ Connexion API Sendit.ma réussie !', 'sendit-ma-integration' ) ) );
        } else {
            $errorMessage = $token_result['message'] ?? __( 'Échec de la connexion API Sendit.ma.', 'sendit-ma-integration' );
            wp_send_json_error( array( 'message' => $errorMessage ) );
        }
    }
    
    /**
     * Handle de l'AJAX pour synchroniser tous les districts (paginé).
     */
    public function ajax_sync_districts_callback() {
        check_ajax_referer( 'sendit_ma_sync_nonce', 'security' );
        if ( ! current_user_can( self::capability() ) ) {
            wp_send_json_error( ['message' => __( 'Permission refusée.', 'sendit-ma-integration' )] );
            return;
        }

        // Permet la synchronisation à la 1ère fois sans avoir à "Sauvegarder les changements" :
        // si le formulaire envoie des clés, on les utilise en priorité.
        $test_keys = [];
        $posted    = self::posted_keys();
        $posted_public = $posted['public_key'];
        $posted_secret = $posted['secret_key'];
        if ( ! empty( $posted_public ) && ! empty( $posted_secret ) ) {
            $test_keys = [
                'public_key' => $posted_public,
                'secret_key' => $posted_secret,
            ];
            // On purge le token mis en cache pour forcer une nouvelle authentification
            // avec les clés fraîchement saisies (au cas où elles différeraient des clés enregistrées).
            delete_transient( 'sendit_ma_access_token' );
        }

        $api_handler = new Sendit_API_Handler();
        $result = $api_handler->sync_all_districts( $test_keys );
        
        if ( is_array( $result ) && isset( $result['error'] ) ) {
            if ( $result['error'] ) {
                wp_send_json_error( ['message' => $result['message']] );
            } else {
                wp_send_json_success( ['message' => $result['message']] );
            }
        } else {
            // Fallback pour compatibilité (au cas où)
            wp_send_json_error( ['message' => __( 'Échec de la synchronisation.', 'sendit-ma-integration' )] );
        }
    }

} // Fin de la classe Sendit_Admin_Settings