<?php
/**
 * Plugin Name:       Sendit.ma for WooCommerce
 * Plugin URI:        https://plugins.sendit.ma/woocommerce
 * Description:       Automatise la création des livraisons via l'API Sendit.ma et gère les mises à jour de statut par Webhook.
 * Version:           2.2.5
 * Author:            sendit.ma
 * Author URI:        https://www.sendit.ma
 * License:           GPL2
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sendit-ma-integration
 * Domain Path:       /languages
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 6.0
 * WC tested up to:   11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Définir les constantes du plugin
 */
define( 'SENDIT_MA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SENDIT_MA_PLUGIN_FILE', __FILE__ );
define( 'SENDIT_MA_VERSION', '2.2.5' );


/**
 * Déclarer la compatibilité avec les fonctionnalités WooCommerce.
 *
 * Le plugin utilise exclusivement l'API CRUD des commandes (wc_get_order,
 * wc_get_orders, $order->get_meta()) et enregistre les hooks des deux écrans
 * de commandes (legacy « shop_order » + HPOS « wc-orders »). Il est donc
 * compatible avec le stockage haute performance des commandes (HPOS), activé
 * par défaut sur les nouvelles boutiques depuis WooCommerce 8.2.
 *
 * Sans cette déclaration, WooCommerce affiche le plugin comme « incompatible »
 * dans les réglages avancés, même si le code fonctionne correctement.
 */
add_action( 'before_woocommerce_init', function() {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'cart_checkout_blocks',
            __FILE__,
            true
        );
    }
} );


/*
 * Les traductions ne sont plus chargées à la main.
 *
 * Depuis WordPress 4.6, le chargement se fait automatiquement à la première
 * chaîne traduite, à partir de l'en-tête « Domain Path » ci-dessus et du
 * dossier /languages du plugin — appeler load_plugin_textdomain() ferait
 * double emploi, et le faire trop tôt empêche le chargement différé.
 */


/**
 * Journalise un message de diagnostic, uniquement en mode débogage.
 *
 * Les échecs de synchronisation et les webhooks rejetés doivent laisser une
 * trace exploitable, mais une boutique en production ne doit rien écrire dans
 * le journal PHP : l'appel n'a donc lieu que si WP_DEBUG est actif.
 *
 * @param string $message Message à journaliser, sans donnée personnelle.
 */
function sendit_ma_log( $message ) {
    if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
        return;
    }
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic volontaire, limité au mode débogage.
    error_log( '[Sendit.ma] ' . $message );
}


/**
 * Fonction principale qui charge le plugin
 */
function sendit_ma_run_plugin() {

    // 1. Vérifier si WooCommerce est actif
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', function() {
            // MODIFIÉ : Chaîne traduisible
            echo '<div class="error"><p><strong>' . esc_html__( 'Intégration Sendit.ma :', 'sendit-ma-integration' ) . '</strong> ' . esc_html__( 'Ce plugin nécessite l\'activation de WooCommerce.', 'sendit-ma-integration' ) . '</p></div>';
        });
        return;
    }

    // 2. Charger tous les fichiers de classe nécessaires
    require_once SENDIT_MA_PLUGIN_DIR . 'includes/class-sendit-api-handler.php';
    require_once SENDIT_MA_PLUGIN_DIR . 'includes/class-sendit-webhook-handler.php';
    require_once SENDIT_MA_PLUGIN_DIR . 'includes/class-sendit-admin-settings.php';
    require_once SENDIT_MA_PLUGIN_DIR . 'includes/class-sendit-woocommerce-hooks.php';
    require_once SENDIT_MA_PLUGIN_DIR . 'includes/class-sendit-shipping-method.php';


    // 3. Initialiser les classes (Démarrer le plugin)
    new Sendit_Admin_Settings();
    new Sendit_WooCommerce_Hooks();

    // 4. Enregistrer le point de terminaison (endpoint) du Webhook
    add_action( 'woocommerce_api_sendit_ma_webhook', array( 'Sendit_MA_Webhook_Handler', 'handle_webhook' ) );
}
// Mettre la priorité à 10 pour s'assurer que le textdomain est chargé avant
add_action( 'plugins_loaded', 'sendit_ma_run_plugin', 10 );


/**
 * Enregistrer la méthode de livraison auprès de WooCommerce
 */
function sendit_ma_register_shipping_method( $methods ) {
    $methods['sendit_ma_shipping'] = 'Sendit_Shipping_Method';
    return $methods;
}
add_filter( 'woocommerce_shipping_methods', 'sendit_ma_register_shipping_method' );


/**
 * Rafraîchissement automatique hebdomadaire de la liste des villes.
 *
 * Les tarifs Sendit changent sans prévenir côté transporteur. Sans ce
 * rafraîchissement, une boutique facture d'anciens tarifs jusqu'à ce que
 * quelqu'un pense à cliquer sur « Synchroniser » dans les réglages.
 */
function sendit_ma_schedule_district_refresh() {
    if ( ! wp_next_scheduled( 'sendit_ma_refresh_districts' ) ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', 'sendit_ma_refresh_districts' );
    }
}
add_action( 'sendit_ma_activate_tasks', 'sendit_ma_schedule_district_refresh' );

/*
 * Mettre à jour le plugin ne rejoue PAS le hook d'activation : une boutique
 * passée d'une version antérieure à celle qui a introduit le rafraîchissement
 * n'aurait jamais de tâche planifiée, et continuerait à facturer d'anciens
 * tarifs. On vérifie donc aussi à l'exécution ; wp_next_scheduled() rend
 * l'appel sans effet quand la tâche existe déjà.
 */
add_action( 'init', 'sendit_ma_schedule_district_refresh' );

function sendit_ma_do_district_refresh() {
    if ( ! get_option( 'sendit_public_key' ) || ! get_option( 'sendit_secret_key' ) ) {
        return; // Plugin pas encore configuré : rien à synchroniser.
    }
    if ( ! class_exists( 'Sendit_API_Handler' ) ) {
        require_once SENDIT_MA_PLUGIN_DIR . 'includes/class-sendit-api-handler.php';
    }
    $handler = new Sendit_API_Handler();
    $handler->sync_all_districts();
}
add_action( 'sendit_ma_refresh_districts', 'sendit_ma_do_district_refresh' );

/**
 * WordPress ne fournit pas de fréquence « weekly » par défaut avant 6.x
 * sur toutes les installations : on la déclare si elle manque.
 */
function sendit_ma_add_weekly_schedule( $schedules ) {
    if ( ! isset( $schedules['weekly'] ) ) {
        $schedules['weekly'] = array(
            'interval' => WEEK_IN_SECONDS,
            'display'  => __( 'Une fois par semaine', 'sendit-ma-integration' ),
        );
    }
    return $schedules;
}
add_filter( 'cron_schedules', 'sendit_ma_add_weekly_schedule' );


/**
 * Activation du plugin.
 */
function sendit_ma_activate() {
    do_action( 'sendit_ma_activate_tasks' );
}
register_activation_hook( __FILE__, 'sendit_ma_activate' );


/**
 * Désactivation du plugin.
 *
 * On purge le jeton d'accès et la tâche planifiée, mais on CONSERVE la liste
 * des villes et des tarifs : les supprimer obligeait à refaire une
 * synchronisation complète après chaque désactivation temporaire (par exemple
 * pour diagnostiquer un conflit de plugin). La suppression définitive est
 * gérée par uninstall.php.
 */
function sendit_ma_deactivate() {
    delete_transient( 'sendit_ma_access_token' );
    wp_clear_scheduled_hook( 'sendit_ma_refresh_districts' );
}
register_deactivation_hook( __FILE__, 'sendit_ma_deactivate' );