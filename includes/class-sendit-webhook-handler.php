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
 *  - Les statuts TERMINAUX (DELIVERED, CANCELED, REJECTED, RETURNED)
 *    changent le statut WC vers completed / cancelled / failed.
 *  - Les statuts PROBLÈMES (UNREACHABLE, POSTPONED, NEW_DESTINATION)
 *    passent la commande en "on-hold" pour signaler à l'équipe boutique
 *    qu'une intervention est nécessaire. Quand le colis repart ensuite
 *    (TRANSIT, DELIVERING…), la commande retrouve son statut d'avant.
 */
class Sendit_MA_Webhook_Handler {

    /**
     * Taille maximale acceptée pour le corps d'une notification : une mise à
     * jour de statut tient en quelques centaines d'octets.
     */
    const MAX_BODY_BYTES = 65536;

    /**
     * Durée pendant laquelle l'ancienne URL reste acceptée après un
     * renouvellement du secret, le temps de coller la nouvelle chez Sendit.
     */
    const ROTATION_GRACE = 15 * MINUTE_IN_SECONDS;

    /**
     * Statuts après lesquels le colis n'évolue plus.
     */
    const FINAL_STATUSES = array( 'DELIVERED', 'CANCELED', 'REJECTED', 'RETURNED' );

    /**
     * Statuts qui signifient que le colis avance de nouveau normalement.
     */
    const MOVING_STATUSES = array( 'TOPICKUP', 'PICKEDUP', 'WAREHOUSE', 'TRANSIT', 'DISTRIBUTED', 'DELIVERING' );

    /**
     * Vrai pendant que le webhook change lui-même le statut d'une commande.
     *
     * @var bool
     */
    private static $applying = false;

    public static function init() {
        add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'forget_hold_on_manual_change' ), 5, 4 );
        add_action( 'admin_post_sendit_ma_rotate_webhook', array( __CLASS__, 'handle_rotation' ) );
    }

    /**
     * Récupère (ou génère) le token secret du webhook propre à ce site.
     */
    public static function get_webhook_token() {
        $token = get_option( 'sendit_ma_webhook_token', '' );
        if ( empty( $token ) || ! is_string( $token ) ) {
            $token = wp_generate_password( 32, false, false );
            update_option( 'sendit_ma_webhook_token', $token, false );
        }
        return $token;
    }

    /**
     * Renouvelle le secret du webhook.
     *
     * Utile si l'URL a circulé (capture d'écran, ticket de support…) :
     * quiconque la connaît peut sinon modifier les statuts des commandes.
     * L'ancien secret reste accepté quelques minutes, sous forme d'empreinte
     * seulement, le temps de mettre à jour l'URL chez Sendit.
     */
    public static function rotate_webhook_token() {
        $old = get_option( 'sendit_ma_webhook_token', '' );
        if ( is_string( $old ) && '' !== $old ) {
            update_option( 'sendit_ma_webhook_previous', array(
                'hash'    => hash( 'sha256', $old ),
                'expires' => time() + self::ROTATION_GRACE,
            ), false );
        }
        $token = wp_generate_password( 32, false, false );
        update_option( 'sendit_ma_webhook_token', $token, false );
        return $token;
    }

    public static function handle_rotation() {
        if ( ! current_user_can( Sendit_Admin_Settings::capability() ) ) {
            wp_die( esc_html__( 'Permission refusée.', 'sendit-ma-integration' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'sendit_ma_rotate_webhook' );
        self::rotate_webhook_token();
        wp_safe_redirect( add_query_arg( array( 'page' => 'sendit-ma-settings', 'sendit_webhook_rotated' => 1 ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Le secret reçu est-il le secret actuel, ou le précédent encore dans
     * son délai de grâce ?
     */
    private static function token_is_valid( $received ) {
        if ( ! is_string( $received ) || '' === $received || strlen( $received ) > 128 ) {
            return false;
        }
        if ( hash_equals( self::get_webhook_token(), $received ) ) {
            return true;
        }
        $previous = get_option( 'sendit_ma_webhook_previous', array() );
        return is_array( $previous )
            && isset( $previous['hash'], $previous['expires'] )
            && (int) $previous['expires'] >= time()
            && hash_equals( (string) $previous['hash'], hash( 'sha256', $received ) );
    }

    /**
     * Liste officielle des statuts Sendit.ma (issue de GET /all-status-deliveries).
     * Utilisée pour afficher un libellé lisible dans les notes de commande.
     *
     * L'API renvoie TOPICKUP (sans tiret bas) alors que sa documentation
     * écrit TO_PICKUP, et RETURNED arrive par webhook sans figurer dans la
     * liste : les deux sont gérés.
     */
    public static function get_sendit_status_labels() {
        return array(
            'PENDING'         => 'En attente',
            'TO_PREPARE'      => 'À préparer',
            'NEW_DESTINATION' => 'À changer',
            'TOPICKUP'        => 'Ramassage en cours',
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
            'RETURNED'        => 'Retourné',
        );
    }

    /**
     * Une seule orthographe par état : Sendit et sa documentation divergent.
     */
    private static function canonical_status( $status ) {
        $status  = strtoupper( trim( (string) $status ) );
        $aliases = array(
            'TO_PICKUP'  => 'TOPICKUP',
            'PICKED_UP'  => 'PICKEDUP',
            'CANCELLED'  => 'CANCELED',
            'IN_TRANSIT' => 'TRANSIT',
            'RETOUR'     => 'RETURNED',
            'RETURN'     => 'RETURNED',
        );
        return $aliases[ $status ] ?? $status;
    }

    /**
     * Point d'entrée principal pour le webhook.
     */
    public static function handle_webhook() {

        // 1. AUTHENTIFICATION : vérifier le token partagé.
        $received_token = '';
        // Requête serveur à serveur émise par Sendit : elle ne peut pas porter
        // de nonce WordPress, qui est lié à une session utilisateur. Elle est
        // authentifiée par le jeton partagé comparé ci-dessous en temps
        // constant, et rejetée sinon.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Webhook authentifié par jeton partagé.
        if ( isset( $_GET['token'] ) && is_string( $_GET['token'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Idem.
            $received_token = sanitize_text_field( wp_unslash( $_GET['token'] ) );
        } elseif ( isset( $_SERVER['HTTP_X_SENDIT_TOKEN'] ) && is_string( $_SERVER['HTTP_X_SENDIT_TOKEN'] ) ) {
            $received_token = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SENDIT_TOKEN'] ) );
        }
        if ( ! self::token_is_valid( $received_token ) ) {
            sendit_ma_log( 'Webhook: Token invalide ou manquant. Requête rejetée.' );
            wp_send_json_error( array( 'message' => __( 'Token d\'authentification invalide.', 'sendit-ma-integration' ) ), 401 );
            return;
        }

        // 2. Corps borné : une notification légitime tient en quelques
        // centaines d'octets, inutile de lire davantage.
        if ( isset( $_SERVER['CONTENT_LENGTH'] ) && (int) $_SERVER['CONTENT_LENGTH'] > self::MAX_BODY_BYTES ) {
            wp_send_json_error( array( 'message' => __( 'Corps de webhook trop volumineux.', 'sendit-ma-integration' ) ), 413 );
            return;
        }
        $raw_data = file_get_contents( 'php://input', false, null, 0, self::MAX_BODY_BYTES + 1 );
        if ( ! is_string( $raw_data ) || strlen( $raw_data ) > self::MAX_BODY_BYTES ) {
            wp_send_json_error( array( 'message' => __( 'Corps de webhook trop volumineux.', 'sendit-ma-integration' ) ), 413 );
            return;
        }
        $data = self::parse_notification( $raw_data );

        if ( '' === $data['reference'] || '' === $data['status'] ) {
            sendit_ma_log( 'Webhook: Données invalides ou manquantes reçues.' );
            wp_send_json_error( array( 'message' => __( 'Données de webhook invalides ou manquantes.', 'sendit-ma-integration' ) ), 400 );
            return;
        }

        $reference     = $data['reference'];
        $sendit_status = self::canonical_status( $data['status'] );
        if ( '' === $reference || ! preg_match( '/^[A-Z][A-Z0-9_]{0,63}$/', $sendit_status ) ) {
            wp_send_json_error( array( 'message' => __( 'Données de webhook invalides ou manquantes.', 'sendit-ma-integration' ) ), 400 );
            return;
        }

        // 3. RÉSOLUTION DE LA COMMANDE : code Sendit (meta) en priorité, puis ID WC en fallback.
        $order = self::find_order_by_sendit_reference( $reference );
        if ( ! $order ) {
            $order = wc_get_order( $reference );
        }
        if ( ! $order ) {
            sendit_ma_log( 'Webhook: Commande WooCommerce non trouvée pour la référence : ' . $reference );
            wp_send_json_error( array( 'message' => __( 'Commande WooCommerce non trouvée.', 'sendit-ma-integration' ) ), 404 );
            return;
        }

        // Une notification à la fois par commande : deux statuts reçus en
        // même temps ne doivent pas s'écraser l'un l'autre. La seconde attend
        // quelques instants que la première ait fini.
        $lock = false;
        for ( $try = 0; $try < 10 && ! $lock; $try++ ) {
            $lock = Sendit_MA_Orders::lock( 'webhook-' . $order->get_id(), 30 );
            if ( ! $lock ) {
                usleep( 300000 );
            }
        }
        if ( ! $lock ) {
            wp_send_json_error( array( 'message' => __( 'Commande en cours de traitement, réessayez.', 'sendit-ma-integration' ) ), 409 );
            return;
        }
        try {
            $message = self::apply_status( Sendit_MA_Orders::fresh_order( $order->get_id() ), $sendit_status, $data );
        } finally {
            Sendit_MA_Orders::unlock( $lock );
        }
        wp_send_json_success( array( 'message' => $message ), 200 );
    }

    /**
     * Lit le code du colis et le nouveau statut dans ce que Sendit envoie.
     *
     * Sendit envoie le statut dans `newStatus` et le colis dans `code` :
     *   { event: 'delivery.status.update', code: 'DH23F40AAED',
     *     oldStatus: 'DELIVERING', newStatus: 'UNREACHABLE', ... }
     * Jusqu'à la 2.2.10, seuls `reference` et `status` étaient lus, si bien
     * que chaque notification réelle était refusée (400) et que les commandes
     * ne suivaient jamais leur colis. Les deux formes sont lues, ainsi qu'une
     * enveloppe `data`, un objet `delivery` et un envoi en formulaire.
     *
     * @return array{reference: string, status: string, event_id: string}
     */
    private static function parse_notification( $raw ) {
        $decoded = json_decode( (string) $raw, true );
        if ( ! is_array( $decoded ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Webhook authentifié par jeton partagé.
            $decoded = is_array( $_POST ) ? wp_unslash( $_POST ) : array();
        }
        $body     = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : $decoded;
        $delivery = isset( $body['delivery'] ) && is_array( $body['delivery'] ) ? $body['delivery'] : array();

        $pick = static function ( array $sources, array $keys ) {
            foreach ( $sources as $source ) {
                foreach ( $keys as $key ) {
                    if ( isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) && '' !== trim( (string) $source[ $key ] ) ) {
                        return sanitize_text_field( (string) $source[ $key ] );
                    }
                }
            }
            return '';
        };

        $event = $pick( array( $body ), array( 'event_id' ) );
        if ( '' === $event ) {
            // Pas d'identifiant d'événement chez Sendit : le colis, le statut et
            // l'heure de l'action en tiennent lieu pour écarter un renvoi.
            $at    = $pick( array( $body, $delivery ), array( 'lastActionAt' ) );
            $event = '' !== $at ? $pick( array( $body, $delivery ), array( 'code', 'reference' ) ) . '|' . $pick( array( $body, $delivery ), array( 'newStatus', 'status' ) ) . '|' . $at : '';
        }

        return array(
            'reference' => substr( $pick( array( $body, $delivery ), array( 'code', 'reference' ) ), 0, 64 ),
            'status'    => substr( $pick( array( $body, $delivery ), array( 'newStatus', 'status' ) ), 0, 64 ),
            'event_id'  => $event,
        );
    }

    /**
     * Applique un statut Sendit à la commande.
     *
     * @return string Message renvoyé à Sendit.
     */
    private static function apply_status( $order, $sendit_status, $data ) {
        // Anti-doublon : si Sendit renvoie deux fois le même statut d'affilée,
        // ou rejoue un événement déjà traité, on ignore.
        $previous_status = self::canonical_status( $order->get_meta( '_sendit_ma_last_status', true ) );
        if ( $previous_status === $sendit_status ) {
            return __( 'Webhook reçu, statut déjà connu.', 'sendit-ma-integration' );
        }
        $event_id = isset( $data['event_id'] ) && is_scalar( $data['event_id'] ) ? substr( (string) $data['event_id'], 0, 128 ) : '';
        $events   = $order->get_meta( '_sendit_ma_webhook_events', true );
        $events   = is_array( $events ) ? $events : array();
        if ( '' !== $event_id && in_array( hash( 'sha256', $event_id ), $events, true ) ) {
            return __( 'Webhook reçu, statut déjà connu.', 'sendit-ma-integration' );
        }

        // Toujours mettre à jour la dernière info connue + horodatage (utile pour la metabox).
        $order->update_meta_data( '_sendit_ma_last_status', $sendit_status );
        $order->update_meta_data( '_sendit_ma_last_status_time', current_time( 'mysql' ) );
        if ( '' !== $event_id ) {
            $events[] = hash( 'sha256', $event_id );
            $order->update_meta_data( '_sendit_ma_webhook_events', array_slice( $events, -30 ) );
        }

        // Décider de la transition WC à appliquer (ou non).
        $labels      = self::get_sendit_status_labels();
        $human_label = isset( $labels[ $sendit_status ] ) ? $labels[ $sendit_status ] : $sendit_status;
        $note        = sprintf(
            /* translators: 1: human Sendit label, 2: Sendit code */
            __( 'Sendit.ma : %1$s (%2$s).', 'sendit-ma-integration' ),
            $human_label,
            $sendit_status
        );
        $wc_status = self::map_sendit_status_to_wc( $sendit_status );

        // Un statut arrivé en retard (« Injoignable » après « Livré ») ne
        // doit pas faire reculer une commande terminée.
        if ( in_array( $previous_status, self::FINAL_STATUSES, true ) && ! in_array( $sendit_status, self::FINAL_STATUSES, true ) ) {
            $wc_status = null;
        }

        // Le colis repart après un incident : la commande, mise en attente
        // par ce webhook, retrouve son statut d'avant.
        $resume = false;
        $held   = (string) $order->get_meta( '_sendit_ma_hold_previous', true );
        if ( null === $wc_status && '' !== $held && 'on-hold' === $order->get_status()
            && in_array( $sendit_status, self::MOVING_STATUSES, true ) && wc_is_order_status( 'wc-' . $held ) ) {
            $wc_status = $held;
            $resume    = true;
        }

        if ( $wc_status === null || $order->get_status() === $wc_status ) {
            // Statut intermédiaire, ou statut WC déjà en place : note seule.
            $order->add_order_note( $order->get_status() === $wc_status
                ? sprintf(
                    /* translators: 1: Sendit delivery status label, 2: Sendit parcel code. */
                    __( 'Sendit.ma : %1$s (%2$s) — statut WooCommerce déjà à jour.', 'sendit-ma-integration' ),
                    $human_label,
                    $sendit_status
                )
                : $note );
            $order->save();
            return null === $wc_status ? __( 'Note ajoutée, statut WC inchangé.', 'sendit-ma-integration' ) : __( 'Statut traité avec succès.', 'sendit-ma-integration' );
        }

        if ( 'on-hold' === $wc_status ) {
            $order->update_meta_data( '_sendit_ma_hold_previous', $order->get_status() );
        } else {
            $order->delete_meta_data( '_sendit_ma_hold_previous' );
        }

        // Le retour au statut d'avant ne doit pas renvoyer au client l'email
        // « commande en cours de traitement » au milieu de sa livraison.
        $mute = static function () {
            return false;
        };
        if ( $resume ) {
            add_filter( 'woocommerce_email_enabled_customer_processing_order', $mute );
        }
        self::$applying = true;
        try {
            $order->update_status( $wc_status, $note );
        } finally {
            self::$applying = false;
            if ( $resume ) {
                remove_filter( 'woocommerce_email_enabled_customer_processing_order', $mute );
            }
        }
        return __( 'Statut traité avec succès.', 'sendit-ma-integration' );
    }

    /**
     * Un changement de statut fait par quelqu'un d'autre que le webhook
     * (le marchand, un autre plugin) annule le retour automatique au statut
     * d'avant l'incident : c'est désormais lui qui décide.
     */
    public static function forget_hold_on_manual_change( $order_id, $old_status, $new_status, $order ) {
        if ( self::$applying || ! $order instanceof WC_Order || ! $order->get_meta( '_sendit_ma_hold_previous', true ) ) {
            return;
        }
        $order->delete_meta_data( '_sendit_ma_hold_previous' );
        $order->save_meta_data();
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
        $sendit_status = self::canonical_status( $sendit_status );

        // Codes officiels (issus de GET /all-status-deliveries).
        $mapping = array(
            // --- Intermédiaires : suivi seulement (note + meta), pas de changement WC ---
            'PENDING'      => null, // En attente côté Sendit (juste créé)
            'TO_PREPARE'   => null, // À préparer
            'TOPICKUP'     => null, // Ramassage en cours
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
            'RETURNED'  => 'failed',    // Retourné à l'expéditeur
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
            'meta_key'     => '_sendit_ma_reference', // phpcs:ignore WordPress.DB.SlowDBQuery -- Une requête par notification.
            'meta_value'   => $reference, // phpcs:ignore WordPress.DB.SlowDBQuery -- Idem.
            'meta_compare' => '=',
            'return'       => 'objects',
        ) );
        if ( ! empty( $orders ) && $orders[0] instanceof WC_Order ) {
            return $orders[0];
        }
        return null;
    }
}
