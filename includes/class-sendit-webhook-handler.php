<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Classe Sendit_MA_Webhook_Handler
 *
 * Gère la réception des mises à jour de statut depuis Sendit.ma.
 *
 * Stratégie de mapping :
 *  - Les statuts INTERMÉDIAIRES (TO_PREPARE, PICKEDUP, TRANSIT, etc.) ne
 *    déclenchent PAS de changement de statut WooCommerce. Ils ajoutent
 *    seulement une note de commande horodatée et mettent à jour la méta
 *    _sendit_ma_last_status (visible dans la metabox Sendit).
 *    Raison : changer le statut WC envoie souvent un email client et
 *    pollue les emails/exports/rapports avec 8+ transitions par commande.
 *  - Les statuts TERMINAUX (DELIVERED, CANCELED, REJECTED) changent le
 *    statut WC vers completed / cancelled / failed.
 *  - Les statuts PROBLÈMES (UNREACHABLE, POSTPONED, NEW_DESTINATION)
 *    passent la commande en "on-hold" pour signaler à l'équipe boutique
 *    qu'une intervention est nécessaire.
 */
class Sendit_MA_Webhook_Handler {

    /**
     * Récupère (ou génère) le token secret du webhook propre à ce site.
     */
    public static function get_webhook_token() {
        $token = get_option( 'sendit_ma_webhook_token', '' );
        if ( empty( $token ) ) {
            $token = wp_generate_password( 32, false, false );
            update_option( 'sendit_ma_webhook_token', $token, false );
        }
        return $token;
    }

    /**
     * Liste officielle des statuts Sendit.ma (issue de GET /all-status-deliveries).
     * Utilisée pour afficher un libellé lisible dans les notes de commande.
     */
    public static function get_sendit_status_labels() {
        return array(
            'PENDING'         => 'En attente',
            'TO_PREPARE'      => 'À préparer',
            'NEW_DESTINATION' => 'À changer',
            'TO_PICKUP'       => 'Ramassage en cours',
            'PICKEDUP'        => 'Ramassé',
            'WAREHOUSE'       => 'Entrepôt',
            'TRANSIT'         => 'En transit',
            'DISTRIBUTED'     => 'Distribué',
            'UNREACHABLE'     => 'Injoignable',
            'POSTPONED'       => 'Reporté',
            'DELIVERING'      => 'En cours de livraison',
            'DELIVERED'       => 'Livré',
            'CANCELED'        => 'Annulé',
            'REJECTED'        => 'Refusé',
        );
    }

    /**
     * Point d'entrée principal pour le webhook.
     */
    public static function handle_webhook() {

        // 1. AUTHENTIFICATION : vérifier le token partagé.
        $expected_token = self::get_webhook_token();
        $received_token = '';
        // Requête serveur à serveur émise par Sendit : elle ne peut pas porter
        // de nonce WordPress, qui est lié à une session utilisateur. Elle est
        // authentifiée par le jeton partagé comparé ci-dessous en temps
        // constant, et rejetée sinon.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Webhook authentifié par jeton partagé.
        if ( isset( $_GET['token'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Idem.
            $received_token = sanitize_text_field( wp_unslash( $_GET['token'] ) );
        } elseif ( isset( $_SERVER['HTTP_X_SENDIT_TOKEN'] ) ) {
            $received_token = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SENDIT_TOKEN'] ) );
        }
        if ( ! hash_equals( $expected_token, $received_token ) ) {
            sendit_ma_log( 'Webhook: Token invalide ou manquant. Requête rejetée.' );
            wp_send_json_error( array( 'message' => __( 'Token d\'authentification invalide.', 'sendit-ma-integration' ) ), 401 );
            return;
        }

        $raw_data = file_get_contents( 'php://input' );
        $data     = json_decode( $raw_data, true );

        if ( empty( $data ) || ! isset( $data['reference'] ) || ! isset( $data['status'] ) ) {
            sendit_ma_log( 'Webhook: Données invalides ou manquantes reçues.' );
            wp_send_json_error( array( 'message' => __( 'Données de webhook invalides ou manquantes.', 'sendit-ma-integration' ) ), 400 );
            return;
        }

        $reference     = sanitize_text_field( $data['reference'] );
        $sendit_status = strtoupper( sanitize_text_field( $data['status'] ) );

        // 2. RÉSOLUTION DE LA COMMANDE : code Sendit (meta) en priorité, puis ID WC en fallback.
        $order = self::find_order_by_sendit_reference( $reference );
        if ( ! $order ) {
            $order = wc_get_order( $reference );
        }
        if ( ! $order ) {
            sendit_ma_log( 'Webhook: Commande WooCommerce non trouvée pour la référence : ' . $reference );
            wp_send_json_error( array( 'message' => __( 'Commande WooCommerce non trouvée.', 'sendit-ma-integration' ) ), 404 );
            return;
        }

        // 3. Anti-doublon : si Sendit renvoie deux fois le même statut d'affilée, on ignore.
        $previous_status = $order->get_meta( '_sendit_ma_last_status', true );
        if ( $previous_status === $sendit_status ) {
            wp_send_json_success( array( 'message' => __( 'Webhook reçu, statut déjà connu.', 'sendit-ma-integration' ) ), 200 );
            return;
        }

        // Toujours mettre à jour la dernière info connue + horodatage (utile pour la metabox).
        $order->update_meta_data( '_sendit_ma_last_status', $sendit_status );
        $order->update_meta_data( '_sendit_ma_last_status_time', current_time( 'mysql' ) );

        // 4. Décider de la transition WC à appliquer (ou non).
        $labels       = self::get_sendit_status_labels();
        $human_label  = isset( $labels[ $sendit_status ] ) ? $labels[ $sendit_status ] : $sendit_status;
        $wc_status    = self::map_sendit_status_to_wc( $sendit_status );

        if ( $wc_status === null ) {
            // Statut intermédiaire : pas de changement WC, juste une note + meta.
            $order->add_order_note( sprintf(
                /* translators: 1: human Sendit label, 2: Sendit code */
                __( 'Sendit.ma : %1$s (%2$s).', 'sendit-ma-integration' ),
                $human_label,
                $sendit_status
            ) );
            $order->save();
            wp_send_json_success( array( 'message' => __( 'Note ajoutée, statut WC inchangé.', 'sendit-ma-integration' ) ), 200 );
            return;
        }

        // Statut terminal ou de problème : changer le statut WC si différent.
        if ( $order->get_status() !== $wc_status ) {
            $order->update_status( $wc_status, sprintf(
                /* translators: 1: human Sendit label, 2: Sendit code */
                __( 'Sendit.ma : %1$s (%2$s).', 'sendit-ma-integration' ),
                $human_label,
                $sendit_status
            ) );
        } else {
            // Même statut WC déjà en place : on ajoute juste une note de traçabilité.
            $order->add_order_note( sprintf(
                /* translators: 1: Sendit delivery status label, 2: Sendit parcel code. */
                __( 'Sendit.ma : %1$s (%2$s) — statut WooCommerce déjà à jour.', 'sendit-ma-integration' ),
                $human_label,
                $sendit_status
            ) );
            $order->save();
        }

        wp_send_json_success( array( 'message' => __( 'Statut traité avec succès.', 'sendit-ma-integration' ) ), 200 );
    }

    /**
     * Mapping Sendit -> WooCommerce.
     * Retourne :
     *  - une string (slug WC sans préfixe wc-) pour les statuts qui DOIVENT
     *    changer le statut WC ;
     *  - null pour les statuts intermédiaires qui ne doivent PAS changer
     *    le statut WC (le handler ajoutera juste une note).
     */
    private static function map_sendit_status_to_wc( $sendit_status ) {
        $sendit_status = strtoupper( $sendit_status );

        // Codes officiels (issus de GET /all-status-deliveries).
        $mapping = array(
            // --- Intermédiaires : suivi seulement (note + meta), pas de changement WC ---
            'PENDING'      => null, // En attente côté Sendit (juste créé)
            'TO_PREPARE'   => null, // À préparer
            'TO_PICKUP'    => null, // Ramassage en cours
            'PICKEDUP'     => null, // Ramassé
            'WAREHOUSE'    => null, // Entrepôt
            'TRANSIT'      => null, // En transit
            'DISTRIBUTED'  => null, // Distribué (en agence locale)
            'DELIVERING'   => null, // En cours de livraison

            // --- Problèmes : intervention nécessaire -> on-hold ---
            'NEW_DESTINATION' => 'on-hold', // À changer (adresse à corriger)
            'UNREACHABLE'     => 'on-hold', // Client injoignable
            'POSTPONED'       => 'on-hold', // Livraison reportée

            // --- Terminaux ---
            'DELIVERED' => 'completed', // Livré
            'CANCELED'  => 'cancelled', // Annulé
            'REJECTED'  => 'failed',    // Refusé par le destinataire
        );

        // Si le code n'est pas connu, on retourne null (sera traité comme un
        // statut intermédiaire : note ajoutée mais pas de transition WC).
        return array_key_exists( $sendit_status, $mapping ) ? $mapping[ $sendit_status ] : null;
    }

    /**
     * Recherche une commande WooCommerce par son code Sendit (méta _sendit_ma_reference).
     * Compatible HPOS via wc_get_orders().
     */
    private static function find_order_by_sendit_reference( $reference ) {
        if ( empty( $reference ) || ! function_exists( 'wc_get_orders' ) ) {
            return null;
        }
        $orders = wc_get_orders( array(
            'limit'        => 1,
            'meta_key'     => '_sendit_ma_reference',
            'meta_value'   => $reference,
            'meta_compare' => '=',
            'return'       => 'objects',
        ) );
        if ( ! empty( $orders ) && $orders[0] instanceof WC_Order ) {
            return $orders[0];
        }
        return null;
    }
}
