<?php
/**
 * Nettoyage à la suppression du plugin.
 *
 * Exécuté par WordPress uniquement lors d'une véritable SUPPRESSION du plugin
 * (pas lors d'une simple désactivation). On efface tout ce que le plugin a
 * écrit en base, y compris les clés API : les laisser derrière soi signifiait
 * qu'un identifiant Sendit restait stocké indéfiniment dans wp_options après
 * la désinstallation.
 *
 * Les métadonnées de commandes (_sendit_ma_reference, statuts…) sont
 * volontairement CONSERVÉES : ce sont des données d'expédition historiques
 * appartenant à la boutique, et les supprimer effacerait la trace des colis
 * réellement envoyés.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$sendit_ma_options = array(
    'sendit_public_key',
    'sendit_secret_key',
    'sendit_default_pickup_district_id',
    'sendit_shipping_strategy',
    'sendit_ma_all_districts_list',
    'sendit_ma_pickup_districts_list',
    'sendit_ma_districts_prices_list',
    'sendit_ma_districts_arabic_list',
    'sendit_ma_default_allow_try',
    'sendit_ma_default_allow_open',
    'sendit_ma_auto_send_statuses',
    'sendit_ma_force_phone_required',
    'sendit_ma_webhook_token',
    'sendit_ma_webhook_previous',
    'sendit_ma_keys_fingerprint',
    'sendit_ma_other_methods',
    'sendit_ma_data_version',
    'sendit_ma_upgrade_cursor',
);

foreach ( $sendit_ma_options as $sendit_ma_option ) {
    delete_option( $sendit_ma_option );
}

delete_transient( 'sendit_ma_access_token' );
delete_transient( 'sendit_ma_auto_sync_notice' );
delete_transient( 'sendit_ma_marked_products' );
wp_clear_scheduled_hook( 'sendit_ma_refresh_districts' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
    as_unschedule_all_actions( 'sendit_ma_send_order', null, 'sendit-ma' );
}

// Transients d'erreurs d'actions en masse (un par utilisateur).
global $wpdb;
$wpdb->query(
    "DELETE FROM {$wpdb->options}
     WHERE option_name LIKE '_transient_sendit_bulk_%'
        OR option_name LIKE '_transient_timeout_sendit_bulk_%'
        OR option_name LIKE 'sendit\_ma\_lock\_%'"
);
