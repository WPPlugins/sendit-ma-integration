<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Classe Sendit_MA_Jobs
 *
 * Envois exécutés en arrière-plan par Action Scheduler, la file de tâches
 * fournie avec WooCommerce.
 *
 * En 2.2.5, l'envoi automatique se faisait au beau milieu de la requête qui
 * changeait le statut — souvent celle du CLIENT qui validait sa commande : il
 * attendait la réponse de Sendit (jusqu'à 15 s), et une panne de Sendit se
 * voyait au checkout. L'envoi part maintenant juste après, dans sa propre
 * requête, et une réponse « trop de demandes » ou restée sans réponse est
 * retentée plus tard au lieu d'être perdue.
 */
class Sendit_MA_Jobs {

    const HOOK         = 'sendit_ma_send_order';
    const GROUP        = 'sendit-ma';
    const MAX_ATTEMPTS = 4;

    public static function init() {
        add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 1 );
    }

    public static function available() {
        return function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_single_action' ) && function_exists( 'as_next_scheduled_action' );
    }

    /**
     * Programme l'envoi d'une commande.
     *
     * @param int    $order_id Commande.
     * @param string $context  'auto' ou 'bulk'.
     * @param int    $delay    Délai avant exécution, en secondes.
     * @param int    $attempt  Numéro de tentative (0 pour la première).
     * @return bool true si l'envoi est programmé (ou l'était déjà).
     */
    public static function queue( $order_id, $context = 'auto', $delay = 0, $attempt = 0 ) {
        if ( ! self::available() ) {
            return false;
        }
        $args = array( (int) $order_id );
        if ( 0 === $attempt && false !== as_next_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
            return true; // Déjà dans la file : une seule tâche par commande.
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return false;
        }
        $order->update_meta_data( '_sendit_ma_job', array(
            'context' => $context,
            'attempt' => (int) $attempt,
        ) );
        $order->save();

        $action_id = $delay > 0
            ? as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP )
            : as_enqueue_async_action( self::HOOK, $args, self::GROUP );
        return (bool) $action_id;
    }

    /**
     * Exécute un envoi programmé.
     *
     * La situation a pu changer depuis la programmation : commande déjà
     * envoyée à la main, annulée, ou ne relevant plus de Sendit. Tout est
     * revérifié avant d'appeler l'API.
     */
    public static function run( $order_id ) {
        $order = Sendit_MA_Orders::fresh_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $job     = $order->get_meta( '_sendit_ma_job', true );
        $job     = is_array( $job ) ? $job : array();
        $context = in_array( $job['context'] ?? '', array( 'auto', 'bulk' ), true ) ? $job['context'] : 'auto';
        $attempt = (int) ( $job['attempt'] ?? 0 );

        $finished = in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded', 'trash', 'checkout-draft' ), true );
        if ( '' !== (string) $order->get_meta( '_sendit_ma_reference', true ) || $finished
            || ( 'auto' === $context && ! Sendit_MA_Orders::auto_send_applies( $order ) ) ) {
            self::forget( $order );
            return;
        }

        $result = Sendit_MA_Sender::send( $order, $context );
        $order  = Sendit_MA_Orders::fresh_order( $order_id );
        if ( ! $order ) {
            return;
        }
        if ( ! is_wp_error( $result ) ) {
            self::forget( $order );
            return;
        }

        $retryable = in_array( $result->get_error_code(), array( 'sendit_busy', 'sendit_rate_limited', 'sendit_uncertain', 'sendit_lookup_failed', 'token_error' ), true );
        if ( $retryable && $attempt + 1 < self::MAX_ATTEMPTS ) {
            $data  = (array) $result->get_error_data();
            $delay = max( 300 * ( 1 << $attempt ), (int) ( $data['retry_after'] ?? 0 ) );
            if ( self::queue( $order_id, $context, $delay, $attempt + 1 ) ) {
                $order = Sendit_MA_Orders::fresh_order( $order_id );
                $order->add_order_note( Sendit_MA_Sender::prefix( $context ) . sprintf(
                    /* translators: %d: delay in minutes. */
                    __( 'Nouvelle tentative d\'envoi à Sendit programmée dans %d minute(s).', 'sendit-ma-integration' ),
                    (int) ceil( $delay / 60 )
                ) );
                return;
            }
        }
        self::forget( $order );
    }

    private static function forget( $order ) {
        if ( $order->get_meta( '_sendit_ma_job', true ) ) {
            $order->delete_meta_data( '_sendit_ma_job' );
            $order->save();
        }
    }

    /**
     * Retire toutes les tâches Sendit de la file (désactivation, suppression).
     */
    public static function clear() {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::HOOK, null, self::GROUP );
        }
    }
}
