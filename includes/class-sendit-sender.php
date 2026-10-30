<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Classe Sendit_MA_Sender
 *
 * Seul chemin par lequel une commande devient un colis Sendit : envoi
 * manuel, en masse, automatique ou programmé passent tous par send().
 *
 * Deux protections contre les colis en double, absentes de la 2.2.5 :
 *
 *  1. Un verrou par commande. Deux requêtes simultanées (double clic, envoi
 *     en masse qui croise un envoi automatique) ne peuvent plus créer
 *     chacune un colis.
 *
 *  2. Un marqueur « envoi en cours » enregistré AVANT l'appel à Sendit. Si
 *     la réponse se perd (délai dépassé, coupure réseau, PHP interrompu),
 *     le colis a peut-être été créé quand même. La 2.2.5 n'en gardait aucune
 *     trace : le marchand recliquait et Sendit créait un second colis. Le
 *     prochain essai commence maintenant par chercher le colis chez Sendit,
 *     et ne recrée qu'une fois son absence confirmée.
 */
class Sendit_MA_Sender {

    /**
     * Crée le colis Sendit de la commande.
     *
     * @param WC_Order $order   Commande.
     * @param string   $context 'manual', 'bulk' ou 'auto' (préfixe des notes).
     * @return string|WP_Error Code du colis, ou erreur.
     */
    public static function send( $order, $context = 'manual' ) {
        if ( ! $order instanceof WC_Order ) {
            return new WP_Error( 'invalid_order', __( 'Commande invalide.', 'sendit-ma-integration' ) );
        }
        $order_id = $order->get_id();
        $lock     = Sendit_MA_Orders::lock( 'order-' . $order_id );
        if ( ! $lock ) {
            return new WP_Error( 'sendit_busy', __( 'Un envoi Sendit est déjà en cours pour cette commande. Patientez quelques secondes.', 'sendit-ma-integration' ) );
        }

        try {
            $order = Sendit_MA_Orders::fresh_order( $order_id );
            if ( ! $order ) {
                return new WP_Error( 'invalid_order', __( 'Commande invalide.', 'sendit-ma-integration' ) );
            }
            $existing = (string) $order->get_meta( '_sendit_ma_reference', true );
            if ( '' !== $existing ) {
                return new WP_Error( 'sendit_already_sent', sprintf(
                    /* translators: %s: Sendit parcel code. */
                    __( 'Cette commande a déjà été envoyée à Sendit (code : %s).', 'sendit-ma-integration' ),
                    $existing
                ) );
            }

            $api     = new Sendit_API_Handler();
            $payload = $api->build_delivery_payload( $order );
            if ( is_wp_error( $payload ) ) {
                self::note_failure( $order, $context, $payload );
                return $payload;
            }

            // Un essai précédent est resté sans réponse : le colis existe
            // peut-être déjà.
            $state = (string) $order->get_meta( '_sendit_ma_creation_state', true );
            if ( in_array( $state, array( 'sending', 'unknown' ), true ) ) {
                $reference = (string) $order->get_meta( '_sendit_ma_sent_reference', true );
                $phone     = (string) $order->get_meta( '_sendit_ma_sent_phone', true );
                $found     = $api->find_delivery_by_reference(
                    '' !== $reference ? $reference : $payload['reference'],
                    '' !== $phone ? $phone : $payload['phone']
                );
                if ( $found['delivery'] ) {
                    $code = (string) $found['delivery']['code'];
                    self::attach( $order, $code );
                    $order->add_order_note( self::prefix( $context ) . sprintf(
                        /* translators: %s: Sendit parcel code. */
                        __( '✔ Le précédent envoi avait bien créé le colis chez Sendit : code %s rattaché à la commande, aucun nouveau colis créé.', 'sendit-ma-integration' ),
                        $code
                    ) );
                    return $code;
                }
                if ( ! $found['complete'] ) {
                    $error = new WP_Error( 'sendit_lookup_failed', __( 'Le précédent envoi de cette commande est resté sans réponse de Sendit, et la vérification chez Sendit n\'a pas abouti. Réessayez dans quelques minutes. Si le colis apparaît dans votre espace Sendit, saisissez son code dans le panneau Sendit de la commande.', 'sendit-ma-integration' ) );
                    self::note_failure( $order, $context, $error );
                    return $error;
                }
                // Absence confirmée chez Sendit : on peut créer.
            }

            $order->update_meta_data( '_sendit_ma_creation_state', 'sending' );
            $order->update_meta_data( '_sendit_ma_sent_reference', $payload['reference'] );
            $order->update_meta_data( '_sendit_ma_sent_phone', $payload['phone'] );
            $order->update_meta_data( '_sendit_ma_sent_at', time() );
            $order->save();

            $result = $api->create_delivery( $order, $payload );

            $order = Sendit_MA_Orders::fresh_order( $order_id );
            if ( is_wp_error( $result ) ) {
                if ( 'sendit_uncertain' === $result->get_error_code() ) {
                    $order->update_meta_data( '_sendit_ma_creation_state', 'unknown' );
                    $result = new WP_Error(
                        'sendit_uncertain',
                        $result->get_error_message() . ' ' . __( 'Le colis a peut-être été créé : le prochain envoi vérifiera d\'abord chez Sendit, sans créer de doublon.', 'sendit-ma-integration' ),
                        $result->get_error_data()
                    );
                } else {
                    self::clear_attempt( $order );
                }
                $order->save();
                self::note_failure( $order, $context, $result );
                return $result;
            }

            $code = (string) $result['code'];
            self::attach( $order, $code );
            $order->add_order_note( self::prefix( $context ) . sprintf(
                /* translators: 1: Sendit parcel code, 2: amount collected on delivery. */
                __( '✔ Livraison Sendit créée avec le code %1$s. Montant à encaisser : %2$s MAD.', 'sendit-ma-integration' ),
                $code,
                wc_format_decimal( $payload['amount'], 2 )
            ) );
            return $code;
        } finally {
            Sendit_MA_Orders::unlock( $lock );
        }
    }

    /**
     * Statuts Sendit dans lesquels le colis n'a pas encore été ramassé, et
     * peut donc être modifié depuis la commande.
     */
    const EDITABLE_STATUSES = array( 'PENDING', 'TO_PREPARE' );

    /**
     * Met à jour le colis Sendit déjà créé pour la commande : destinataire,
     * téléphone, adresse, district, montant, note et produits sont renvoyés
     * tels qu'ils sont aujourd'hui sur la commande.
     *
     * Refusé une fois le colis ramassé : il se gère alors depuis l'espace
     * Sendit.
     *
     * @return string|WP_Error Code du colis, ou erreur.
     */
    public static function update( $order, $context = 'manual' ) {
        if ( ! $order instanceof WC_Order ) {
            return new WP_Error( 'invalid_order', __( 'Commande invalide.', 'sendit-ma-integration' ) );
        }
        $order_id = $order->get_id();
        $lock     = Sendit_MA_Orders::lock( 'order-' . $order_id );
        if ( ! $lock ) {
            return new WP_Error( 'sendit_busy', __( 'Un envoi Sendit est déjà en cours pour cette commande. Patientez quelques secondes.', 'sendit-ma-integration' ) );
        }

        try {
            $order = Sendit_MA_Orders::fresh_order( $order_id );
            $code  = $order ? (string) $order->get_meta( '_sendit_ma_reference', true ) : '';
            if ( '' === $code ) {
                return new WP_Error( 'sendit_not_sent', __( 'Cette commande n\'a pas encore de colis Sendit.', 'sendit-ma-integration' ) );
            }
            if ( self::belongs_to_other_account( $order ) ) {
                $error = self::other_account_error();
                self::note_failure( $order, $context, $error );
                return $error;
            }

            $api     = new Sendit_API_Handler();
            $payload = $api->build_delivery_payload( $order );
            if ( is_wp_error( $payload ) ) {
                self::note_failure( $order, $context, $payload );
                return $payload;
            }

            $current = $api->get_delivery( $code );
            if ( is_wp_error( $current ) ) {
                self::note_failure( $order, $context, $current );
                return $current;
            }
            $status = strtoupper( (string) ( $current['status'] ?? '' ) );
            if ( ! in_array( $status, self::EDITABLE_STATUSES, true ) ) {
                $labels = class_exists( 'Sendit_MA_Webhook_Handler' ) ? Sendit_MA_Webhook_Handler::get_sendit_status_labels() : array();
                $error  = new WP_Error( 'sendit_not_editable', sprintf(
                    /* translators: 1: Sendit parcel code, 2: Sendit status. */
                    __( 'Le colis %1$s ne peut plus être modifié depuis WooCommerce (statut Sendit : %2$s). Modifiez-le depuis votre espace Sendit.', 'sendit-ma-integration' ),
                    $code,
                    $labels[ $status ] ?? ( '' !== $status ? $status : '—' )
                ) );
                self::note_failure( $order, $context, $error );
                return $error;
            }

            $result = $api->update_delivery( $code, $payload );
            if ( is_wp_error( $result ) ) {
                self::note_failure( $order, $context, $result );
                return $result;
            }

            $order->add_order_note( self::prefix( $context ) . sprintf(
                /* translators: 1: Sendit parcel code, 2: amount collected on delivery. */
                __( '✔ Colis Sendit %1$s mis à jour avec les informations actuelles de la commande. Montant à encaisser : %2$s MAD. Si l\'étiquette était déjà imprimée, réimprimez-la.', 'sendit-ma-integration' ),
                $code,
                wc_format_decimal( $payload['amount'], 2 )
            ) );
            return $code;
        } finally {
            Sendit_MA_Orders::unlock( $lock );
        }
    }

    /**
     * Rattache à la commande un colis déjà créé chez Sendit, saisi à la main
     * par le marchand.
     *
     * Le colis doit appartenir à cette commande : même référence, ou même
     * téléphone de destinataire. Une faute de frappe dans le code ne peut
     * donc pas lier la commande au colis d'un autre client.
     *
     * @return string|WP_Error Code rattaché, ou erreur.
     */
    public static function attach_existing( $order, $code ) {
        $code = strtoupper( trim( (string) $code ) );
        if ( ! preg_match( '/^[A-Z0-9][A-Z0-9_-]{2,63}$/', $code ) ) {
            return new WP_Error( 'sendit_bad_code', __( 'Code de colis invalide.', 'sendit-ma-integration' ) );
        }
        $order_id = $order->get_id();
        $lock     = Sendit_MA_Orders::lock( 'order-' . $order_id );
        if ( ! $lock ) {
            return new WP_Error( 'sendit_busy', __( 'Un envoi Sendit est déjà en cours pour cette commande. Patientez quelques secondes.', 'sendit-ma-integration' ) );
        }
        try {
            $order = Sendit_MA_Orders::fresh_order( $order_id );
            $existing = (string) $order->get_meta( '_sendit_ma_reference', true );
            if ( '' !== $existing ) {
                return $existing === $code ? $code : new WP_Error( 'sendit_already_sent', sprintf(
                    /* translators: %s: Sendit parcel code. */
                    __( 'Cette commande a déjà été envoyée à Sendit (code : %s).', 'sendit-ma-integration' ),
                    $existing
                ) );
            }
            $others = wc_get_orders( array(
                'limit'      => 1,
                'meta_key'   => '_sendit_ma_reference', // phpcs:ignore WordPress.DB.SlowDBQuery -- Recherche ponctuelle, déclenchée à la main.
                'meta_value' => $code, // phpcs:ignore WordPress.DB.SlowDBQuery -- Idem.
                'return'     => 'ids',
            ) );
            if ( ! empty( $others ) ) {
                return new WP_Error( 'sendit_code_taken', sprintf(
                    /* translators: %s: order number. */
                    __( 'Ce colis est déjà rattaché à la commande #%s.', 'sendit-ma-integration' ),
                    wc_get_order( $others[0] ) ? wc_get_order( $others[0] )->get_order_number() : $others[0]
                ) );
            }

            $delivery = ( new Sendit_API_Handler() )->get_delivery( $code );
            if ( is_wp_error( $delivery ) ) {
                return $delivery;
            }
            $references = array_filter( array( (string) $order->get_order_number(), (string) $order->get_meta( '_sendit_ma_sent_reference', true ) ) );
            $phones     = array_filter( array(
                Sendit_MA_Orders::phone( Sendit_MA_Orders::destination( $order )['phone'] ),
                Sendit_MA_Orders::phone( $order->get_meta( '_sendit_ma_sent_phone', true ) ),
            ) );
            $same_reference = in_array( trim( (string) ( $delivery['reference'] ?? '' ) ), $references, true );
            $same_phone     = in_array( Sendit_MA_Orders::phone( $delivery['phone'] ?? '' ), $phones, true );
            if ( ! $same_reference && ! $same_phone ) {
                return new WP_Error( 'sendit_not_this_order', sprintf(
                    /* translators: 1: Sendit parcel code, 2: order number. */
                    __( 'Le colis %1$s ne correspond pas à la commande #%2$s (ni la référence, ni le téléphone).', 'sendit-ma-integration' ),
                    $code,
                    $order->get_order_number()
                ) );
            }

            self::attach( $order, $code );
            $order->add_order_note( sprintf(
                /* translators: %s: Sendit parcel code. */
                __( '✔ Colis Sendit existant rattaché à la main : %s.', 'sendit-ma-integration' ),
                $code
            ) );
            return $code;
        } finally {
            Sendit_MA_Orders::unlock( $lock );
        }
    }

    /**
     * Enregistre le colis sur la commande.
     */
    private static function attach( $order, $code ) {
        $order->update_meta_data( '_sendit_ma_reference', $code );
        $order->update_meta_data( '_sendit_ma_creation_state', 'created' );
        $order->update_meta_data( '_sendit_ma_account', Sendit_MA_Orders::account_fingerprint() );
        $order->delete_meta_data( '_sendit_ma_auto_send_lock' ); // Héritage de la 2.2.5.
        self::clear_attempt( $order, false );
        $order->save();
    }

    private static function clear_attempt( $order, $reset_state = true ) {
        if ( $reset_state ) {
            $order->delete_meta_data( '_sendit_ma_creation_state' );
        }
        $order->delete_meta_data( '_sendit_ma_sent_reference' );
        $order->delete_meta_data( '_sendit_ma_sent_phone' );
        $order->delete_meta_data( '_sendit_ma_sent_at' );
    }

    /**
     * Le colis de cette commande a-t-il été créé avec un autre compte Sendit
     * que celui connecté aujourd'hui ?
     *
     * Les commandes antérieures à la 2.2.6 n'ont pas d'empreinte : on ne
     * peut pas savoir, on ne bloque donc rien.
     */
    public static function belongs_to_other_account( $order ) {
        $account = (string) $order->get_meta( '_sendit_ma_account', true );
        $current = Sendit_MA_Orders::account_fingerprint();
        return '' !== $account && '' !== $current && ! hash_equals( $account, $current );
    }

    public static function other_account_error() {
        return new WP_Error( 'sendit_other_account', __( 'Ce colis a été créé avec un autre compte Sendit que celui connecté aujourd\'hui : gérez-le depuis ce compte.', 'sendit-ma-integration' ) );
    }

    public static function prefix( $context ) {
        if ( 'auto' === $context ) {
            return __( '[Auto] ', 'sendit-ma-integration' );
        }
        return ( 'bulk' === $context ) ? __( '[En masse] ', 'sendit-ma-integration' ) : '';
    }

    private static function note_failure( $order, $context, $error ) {
        $order->add_order_note( self::prefix( $context ) . __( '❌ Échec de l\'API Sendit.ma : ', 'sendit-ma-integration' ) . $error->get_error_message() );
    }
}
