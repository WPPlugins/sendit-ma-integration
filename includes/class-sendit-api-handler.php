<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Class to handle Sendit.ma API interactions
 */
class Sendit_API_Handler {

    /**
     * Origine de l'API Sendit. Sert aussi à vérifier que les URL renvoyées
     * par l'API (étiquettes PDF) pointent bien vers Sendit avant redirection.
     */
    const API_HOST_URL = 'https://app.sendit.ma';

    /**
     * Statuts d'un colis qui n'existe plus pour Sendit : un colis dans l'un
     * de ces états ne compte pas comme « déjà créé » pour la commande.
     */
    const DEAD_STATUSES = array( 'CANCELED', 'CANCELLED', 'REJECTED', 'RETURNED', 'DELETED' );

    private $base_url = 'https://app.sendit.ma/api/v1';
    private $auth_url = 'https://app.sendit.ma/api/v1/login';
    private $deliveries_url = 'https://app.sendit.ma/api/v1/deliveries';
    private $districts_url = 'https://app.sendit.ma/api/v1/districts';
    private $labels_url = 'https://app.sendit.ma/api/v1/deliveries/getlabels';

    /**
     * Jeton d'accès Sendit.
     *
     * Le jeton mis en cache est rattaché au compte qui l'a obtenu. Avant la
     * 2.2.6 il ne l'était pas : après un changement de clés, la boutique
     * continuait jusqu'à 55 minutes à créer ses colis sur l'ANCIEN compte.
     *
     * @param array $test_keys Clés non enregistrées à utiliser (test de connexion).
     * @return string|array Jeton, ou ['error' => true, 'message' => ...].
     */
    public function get_bearer_token( $test_keys = [] ) {
        $keys    = ! empty( $test_keys ) ? $test_keys : Sendit_MA_Orders::keys();
        $account = Sendit_MA_Orders::account_fingerprint( $keys );
        if ( empty( $test_keys ) ) {
            $cached = get_transient( 'sendit_ma_access_token' );
            if ( is_array( $cached ) && isset( $cached['token'], $cached['account'] ) && '' !== $account && hash_equals( (string) $cached['account'], $account ) ) {
                return $cached['token'];
            }
        }
        $public_key = $keys['public_key'] ?? '';
        $secret_key = $keys['secret_key'] ?? '';
        if ( empty( $public_key ) || empty( $secret_key ) ) {
            return ['error' => true, 'message' => __( 'Les clés API sont manquantes.', 'sendit-ma-integration' )];
        }
        $response = wp_remote_post( $this->auth_url, array(
            'method'    => 'POST',
            'headers'   => array( 'Content-Type' => 'application/json; charset=utf-8' ),
            'body'      => wp_json_encode( array( 'public_key' => $public_key, 'secret_key' => $secret_key ) ),
            'data_format' => 'body',
            'timeout'   => 15,
        ) );
        if ( is_wp_error( $response ) ) {
            $error_message = __( 'Erreur de connexion WordPress (Timeout ou DNS) : ', 'sendit-ma-integration' ) . $response->get_error_message();
            return ['error' => true, 'message' => $error_message];
        }
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        $http_code = wp_remote_retrieve_response_code( $response );
        if ( $http_code === 200 && isset( $data['data']['token'] ) ) {
            $token = $data['data']['token'];
            if ( empty( $test_keys ) ) {
                set_transient( 'sendit_ma_access_token', array( 'token' => $token, 'account' => $account ), 55 * 60 );
            }
            return $token;
        }
        $error_message = ( is_array( $data ) && ! empty( $data['message'] ) && is_string( $data['message'] ) )
            ? $data['message']
            : __( 'Erreur d\'authentification inconnue. Vérifiez vos clés et l\'API.', 'sendit-ma-integration' );
        /* translators: %s is the HTTP status code returned by the Sendit.ma API. */
        return ['error' => true, 'message' => sprintf( __( 'Échec (HTTP %s): ', 'sendit-ma-integration' ), $http_code ) . $error_message];
    }

    /**
     * Appel authentifié à l'API Sendit.
     *
     * Un 401/403 sur un jeton en cache signifie le plus souvent que Sendit
     * l'a invalidé : on en redemande un et on rejoue l'appel une fois. Une
     * requête refusée pour authentification n'a rien créé, la rejouer est
     * donc sans risque, y compris pour une création de colis.
     *
     * @return array{code: int, data: mixed, error: WP_Error|null, headers: mixed}
     */
    private function request( $method, $url, $body = null, $timeout = 15 ) {
        $result = array( 'code' => 0, 'data' => null, 'error' => null, 'headers' => array() );
        for ( $attempt = 0; $attempt < 2; $attempt++ ) {
            $token = $this->get_bearer_token();
            if ( is_array( $token ) ) {
                $result['error'] = new WP_Error( 'token_error', $token['message'] );
                return $result;
            }
            $args = array(
                'method'  => $method,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                ),
                'timeout' => $timeout,
            );
            if ( null !== $body ) {
                $args['headers']['Content-Type'] = 'application/json';
                $args['body']                    = wp_json_encode( $body );
            }
            $response = wp_remote_request( $url, $args );
            if ( is_wp_error( $response ) ) {
                $result['error'] = $response;
                return $result;
            }
            $result['code']    = (int) wp_remote_retrieve_response_code( $response );
            $result['data']    = json_decode( wp_remote_retrieve_body( $response ), true );
            $result['headers'] = wp_remote_retrieve_headers( $response );
            if ( 0 === $attempt && in_array( $result['code'], array( 401, 403 ), true ) ) {
                delete_transient( 'sendit_ma_access_token' );
                continue;
            }
            return $result;
        }
        return $result;
    }

    /**
     * Construit une erreur d'API lisible par le marchand.
     *
     * Le message et les erreurs de validation renvoyés par Sendit sont gardés
     * (ce sont eux qui disent quoi corriger : « Le champ téléphone est
     * obligatoire. »). Le corps brut ne l'est plus : sur une panne, c'était
     * une page HTML entière qui finissait dans les notes de commande.
     */
    private static function api_error( $code, $http_code, $data, $fallback, $extra = array() ) {
        $message = ( is_array( $data ) && ! empty( $data['message'] ) && is_string( $data['message'] ) ) ? $data['message'] : $fallback;
        $details = array();
        if ( is_array( $data ) && ! empty( $data['errors'] ) && is_array( $data['errors'] ) ) {
            array_walk_recursive( $data['errors'], function ( $value ) use ( &$details ) {
                if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
                    $details[] = trim( (string) $value );
                }
            } );
        }
        /* translators: %s is the HTTP status code returned by the Sendit.ma API. */
        $text = sprintf( __( 'Échec (HTTP %s): ', 'sendit-ma-integration' ), $http_code ) . $message;
        if ( $details ) {
            $text .= __( ' Détails: ', 'sendit-ma-integration' ) . implode( ' ', array_unique( $details ) );
        }
        $text = wp_strip_all_tags( $text );
        if ( strlen( $text ) > 500 ) {
            $text = substr( $text, 0, 500 ) . '…';
        }
        return new WP_Error( $code, $text, array_merge( array( 'http_status' => (int) $http_code ), $extra ) );
    }

    /**
     * Lignes d'une réponse de liste Sendit.
     *
     * GET /deliveries mélange les lignes (clés 0, 1, 2…) avec des clés
     * annexes comme « packaging_fee » : seules les entrées numériques qui
     * sont des tableaux sont des colis.
     */
    private static function rows( $data ) {
        $list = ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) ? $data['data'] : array();
        if ( isset( $list['data'] ) && is_array( $list['data'] ) ) {
            $list = $list['data'];
        }
        $rows = array();
        foreach ( $list as $key => $row ) {
            if ( is_int( $key ) && is_array( $row ) ) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * Statut d'un colis, quelle que soit sa forme (chaîne ou objet).
     */
    public static function delivery_status( $delivery ) {
        $status = is_array( $delivery ) ? ( $delivery['status'] ?? '' ) : '';
        if ( is_array( $status ) ) {
            $status = $status['code'] ?? '';
        }
        return is_string( $status ) ? strtoupper( trim( $status ) ) : '';
    }

    /**
     * Sauvegarde maintenant aussi les prix des districts.
     *
     * @param array $test_keys Optionnel : ['public_key' => '...', 'secret_key' => '...']
     *                         pour utiliser des clés non encore sauvegardées (1ère synchro).
     */
    public function sync_all_districts( $test_keys = [] ) {
        $token_result = $this->get_bearer_token( $test_keys );
        if ( is_array( $token_result ) ) {
            sendit_ma_log( 'Sync: Cannot fetch districts, token failure: ' . $token_result['message'] );
            return ['error' => true, 'message' => $token_result['message']];
        }
        $token = $token_result;
        $current_page = 1;
        $last_page = 1;

        $all_districts = [];
        $pickup_districts = [];
        $districts_prices = [];
        $arabic_names = [];

        do {
            $url = add_query_arg( 'page', $current_page, $this->districts_url );
            $response = wp_remote_get( $url, array(
                'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
                'timeout' => 25,
            ) );
            if ( is_wp_error( $response ) ) {
                $error_msg = $response->get_error_message();
                sendit_ma_log( 'Sync: Error during paginated fetch: ' . $error_msg );
                return ['error' => true, 'message' => __( 'Erreur de connexion: ', 'sendit-ma-integration' ) . $error_msg];
            }
            $body = wp_remote_retrieve_body( $response );
            $data = json_decode( $body, true );
            if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
                sendit_ma_log( 'Sync: Invalid API response - no data field found' );
                return ['error' => true, 'message' => __( 'Réponse API invalide - aucune donnée trouvée.', 'sendit-ma-integration' )];
            }
            $last_page = (int) ( $data['last_page'] ?? $current_page );

            foreach ( $data['data'] as $district ) {
                if ( ! is_array( $district ) || empty( $district['id'] ) || ! isset( $district['name'] ) ) {
                    continue;
                }
                $all_districts[ $district['id'] ] = $district['name'];
                $districts_prices[ $district['id'] ] = $district['price'] ?? 0;
                // Nom arabe, affiché au checkout des boutiques en arabe. Sendit
                // le rembourre parfois de tatweel (U+0640), et pour quelques
                // districts il n'est qu'une translittération latine : on ne
                // garde que les noms réellement écrits en arabe.
                $arabic = isset( $district['arabic_name'] ) && is_string( $district['arabic_name'] )
                    ? trim( preg_replace( '/\s+/u', ' ', str_replace( "\u{0640}", '', $district['arabic_name'] ) ) )
                    : '';
                if ( '' !== $arabic && preg_match( '/\p{Arabic}/u', $arabic ) ) {
                    $arabic_names[ $district['id'] ] = $arabic;
                }
                // Ramassage : les districts marqués pickup_district, plus tous
                // ceux de Casablanca. Le drapeau ne marque à Casablanca que
                // « Autres quartiers », alors que l'application Sendit propose
                // (et l'API accepte) chaque quartier de la ville.
                $pickup = ( isset( $district['pickup_district'] ) && 1 == $district['pickup_district'] )
                    || 'Casablanca' === ( $district['ville'] ?? '' );
                if ( $pickup ) {
                    $pickup_districts[ $district['id'] ] = $district['name'];
                }
            }
            $current_page++;
        } while ( $current_page <= $last_page && $current_page <= 50 );

        if ( ! empty( $all_districts ) ) {
            self::save_list_option( 'sendit_ma_all_districts_list', $all_districts );
            self::save_list_option( 'sendit_ma_pickup_districts_list', $pickup_districts );
            self::save_list_option( 'sendit_ma_districts_prices_list', $districts_prices );
            self::save_list_option( 'sendit_ma_districts_arabic_list', $arabic_names );
            return ['error' => false, 'message' => __( 'Synchronisation réussie.', 'sendit-ma-integration' )];
        }
        return ['error' => true, 'message' => __( 'Aucun district trouvé.', 'sendit-ma-integration' )];
    }


    /**
     * Enregistre une des listes de districts SANS autoload.
     *
     * Ces trois listes pèsent ~22 Ko au total et ne servent qu'au checkout et
     * à l'administration. Autoloadées, WordPress les désérialisait à CHAQUE
     * page vue du site, pour chaque visiteur — sur la boutique de test elles
     * représentaient 36 % de toutes les options autoloadées.
     *
     * Subtilité : update_option() sort immédiatement si la nouvelle valeur est
     * identique à l'ancienne, et ne corrige donc PAS l'autoload d'une option
     * déjà en base (cas de toute boutique mise à jour depuis une version
     * précédente, où la liste ne change pas d'une synchro à l'autre). Il faut
     * donc forcer l'autoload séparément.
     *
     * @param string $name  Nom de l'option.
     * @param mixed  $value Valeur à enregistrer.
     */
    private static function save_list_option( $name, $value ) {
        update_option( $name, $value, false );

        if ( function_exists( 'wp_set_option_autoload' ) ) {
            // WordPress 6.4+
            wp_set_option_autoload( $name, false );
            return;
        }

        // Repli pour WordPress < 6.4 : recréer l'option avec autoload = no.
        global $wpdb;
        if ( isset( $wpdb ) ) {
            $wpdb->update(
                $wpdb->options,
                array( 'autoload' => 'no' ),
                array( 'option_name' => $name )
            );
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( $name, 'options' );
        }
    }

    /**
     * Prépare la demande de création de colis, sans rien envoyer.
     *
     * Toutes les vérifications qui ne demandent pas Sendit sont faites ici,
     * pour refuser tout de suite et clairement ce que l'API refuserait de
     * toute façon (ou, pire, accepterait à tort).
     *
     * @return array|WP_Error
     */
    public function build_delivery_payload( $order ) {
        $districts = Sendit_MA_Orders::districts();
        if ( empty( $districts ) ) {
            return new WP_Error( 'districts_missing', __( 'La liste des villes Sendit n\'est pas synchronisée. Enregistrez vos clés API dans WooCommerce → Sendit.ma.', 'sendit-ma-integration' ) );
        }

        $allowed = Sendit_MA_Orders::can_send( $order );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }
        $destination = Sendit_MA_Orders::destination( $order );

        // Sendit encaisse en dirhams. Une commande en euros enverrait « 50 »
        // et Sendit réclamerait 50 MAD au client. Un montant saisi à la main
        // sur la commande est, lui, en MAD.
        $currency = strtoupper( (string) $order->get_currency() );
        if ( '' !== $currency && 'MAD' !== $currency && ! is_numeric( $order->get_meta( '_sendit_ma_cod_amount', true ) ) ) {
            return new WP_Error( 'sendit_currency', sprintf(
                /* translators: %s: order currency code, e.g. EUR. */
                __( 'La commande est en %s, alors que Sendit encaisse en dirhams (MAD). Indiquez le montant à encaisser en MAD dans le panneau Sendit de la commande.', 'sendit-ma-integration' ),
                $currency
            ) );
        }

        $delivery_district_id = Sendit_MA_Orders::order_district( $order );
        if ( empty( $delivery_district_id ) ) {
            return new WP_Error( 'delivery_id_missing', sprintf(
                /* translators: %s: the delivery city written on the order. */
                __( 'Ville de livraison « %s » introuvable ou ambiguë dans la liste Sendit. Choisissez le district dans le panneau Sendit de la commande.', 'sendit-ma-integration' ),
                '' !== $destination['city'] ? $destination['city'] : '—'
            ) );
        }

        $pickup_district_id = absint( get_option( 'sendit_default_pickup_district_id' ) );
        if ( empty( $pickup_district_id ) ) {
            return new WP_Error( 'pickup_id_missing', __( 'ID de district de ramassage introuvable.', 'sendit-ma-integration' ) );
        }

        $customer_phone = Sendit_MA_Orders::phone( $destination['phone'] );
        if ( '' === $customer_phone ) {
            return new WP_Error( 'sendit_phone', sprintf(
                /* translators: %s: the phone number written on the order. */
                __( 'Numéro de téléphone marocain manquant ou invalide (« %s »). Corrigez-le dans l\'adresse de la commande.', 'sendit-ma-integration' ),
                '' !== $destination['phone'] ? $destination['phone'] : '—'
            ) );
        }

        $city = '' !== $destination['city'] ? $destination['city'] : $districts[ $delivery_district_id ];
        $street = trim( $destination['address_1'] . ( '' !== $destination['address_2'] ? ' ' . $destination['address_2'] : '' ) );
        $customer_address = '' !== $street ? $street . ', ' . $city : $city;

        // Note laissée par le client au checkout (« Notes de commande »), en
        // tête : c'est elle que le livreur doit lire. Jusqu'à la 2.2.9 seule
        // la référence de la commande était envoyée.
        $store_name   = get_bloginfo('name');
        $comment_note = __( 'Commande ', 'sendit-ma-integration' ) . $store_name . "\n#" . $order->get_order_number();
        // Sendit tronque le commentaire à 500 caractères sans prévenir : la
        // note est raccourcie pour que la référence reste lisible.
        $customer_note = trim( wp_strip_all_tags( (string) $order->get_customer_note() ) );
        if ( '' !== $customer_note ) {
            $room = 500 - mb_strlen( $comment_note ) - 1;
            if ( mb_strlen( $customer_note ) > $room ) {
                $customer_note = rtrim( mb_substr( $customer_note, 0, $room - 1 ) ) . '…';
            }
            $comment_note = $customer_note . "\n" . $comment_note;
        }

        return array(
            'reference'          => (string) $order->get_order_number(),
            'name'               => $destination['name'],
            'amount'             => Sendit_MA_Orders::collection_amount( $order ),
            'phone'              => $customer_phone,
            'address'            => $customer_address,
            'pickup_district_id' => $pickup_district_id,
            'district_id'        => (int) $delivery_district_id,
            'comment'            => $comment_note,
            'allow_try'          => self::resolve_order_flag( $order, '_sendit_ma_allow_try_order',  'sendit_ma_default_allow_try' ),
            'allow_open'         => self::resolve_order_flag( $order, '_sendit_ma_allow_open_order', 'sendit_ma_default_allow_open' ),
            'products'           => $this->get_order_products_string( $order ),
        );
    }

    /**
     * Crée le colis chez Sendit.
     *
     * L'issue est classée, parce que la suite en dépend :
     *  - succès : les données du colis (dont son code) ;
     *  - « sendit_uncertain » : délai dépassé, erreur réseau ou serveur. Le
     *    colis a PEUT-ÊTRE été créé ; il ne faut surtout pas en recréer un
     *    sans avoir vérifié chez Sendit ;
     *  - « sendit_rate_limited » : Sendit a refusé de traiter la demande pour
     *    l'instant (HTTP 429), rien n'a été créé ;
     *  - toute autre erreur : refus définitif, rien n'a été créé.
     *
     * @param WC_Order   $order   Commande.
     * @param array|null $payload Demande déjà préparée par build_delivery_payload().
     * @return array|WP_Error
     */
    public function create_delivery( $order, $payload = null ) {
        if ( null === $payload ) {
            $payload = $this->build_delivery_payload( $order );
        }
        if ( is_wp_error( $payload ) ) {
            return $payload;
        }

        $result = $this->request( 'POST', $this->deliveries_url, $payload );
        $data   = $result['data'];

        if ( $result['error'] ) {
            if ( 'token_error' === $result['error']->get_error_code() ) {
                return $result['error'];
            }
            return new WP_Error( 'sendit_uncertain', __( 'Pas de réponse de Sendit : ', 'sendit-ma-integration' ) . $result['error']->get_error_message() );
        }
        if ( 200 === $result['code'] && is_array( $data ) && ! empty( $data['success'] ) && ! empty( $data['data']['code'] ) && is_string( $data['data']['code'] ) ) {
            return $data['data'];
        }
        if ( 429 === $result['code'] ) {
            $retry_after = is_object( $result['headers'] ) || is_array( $result['headers'] ) ? (int) ( $result['headers']['retry-after'] ?? 0 ) : 0;
            return self::api_error( 'sendit_rate_limited', 429, $data, __( 'Trop de demandes envoyées à Sendit, réessayez dans quelques minutes.', 'sendit-ma-integration' ), array( 'retry_after' => $retry_after ) );
        }
        $refused = 200 === $result['code'] && is_array( $data ) && isset( $data['success'] ) && false === $data['success'];
        if ( ! $refused && ( 0 === $result['code'] || $result['code'] >= 500 || 200 === $result['code'] ) ) {
            // 200 sans code de colis : la demande a été acceptée mais on ne
            // sait pas ce qu'elle a produit.
            return self::api_error( 'sendit_uncertain', $result['code'], $data, __( 'Réponse inattendue de Sendit.', 'sendit-ma-integration' ) );
        }
        return self::api_error( 'api_fail', $result['code'], $data, __( 'Erreur inconnue.', 'sendit-ma-integration' ) );
    }

    /**
     * Cherche chez Sendit un colis déjà créé pour cette commande.
     *
     * La recherche de Sendit porte sur le code, le nom et le téléphone, pas
     * sur la référence : on cherche donc par téléphone, et on ne retient que
     * la ligne dont la référence est EXACTEMENT celle de la commande. Un colis
     * annulé ou retourné ne compte pas.
     *
     * @return array{delivery: array|null, complete: bool} « complete » vaut
     *         false si la recherche n'a pas pu aller au bout : l'absence de
     *         résultat ne prouve alors rien.
     */
    public function find_delivery_by_reference( $reference, $phone ) {
        $reference = trim( (string) $reference );
        $phone     = Sendit_MA_Orders::phone( $phone );
        if ( '' === $reference || '' === $phone ) {
            return array( 'delivery' => null, 'complete' => false );
        }
        for ( $page = 1; $page <= 3; $page++ ) {
            $result = $this->request( 'GET', add_query_arg( array( 'querystring' => $phone, 'page' => $page ), $this->deliveries_url ) );
            if ( $result['error'] || 200 !== $result['code'] || ! is_array( $result['data'] ) ) {
                return array( 'delivery' => null, 'complete' => false );
            }
            foreach ( self::rows( $result['data'] ) as $row ) {
                if ( empty( $row['code'] ) || ! isset( $row['reference'] ) || trim( (string) $row['reference'] ) !== $reference ) {
                    continue;
                }
                if ( in_array( self::delivery_status( $row ), self::DEAD_STATUSES, true ) ) {
                    continue;
                }
                return array( 'delivery' => $row, 'complete' => true );
            }
            $last_page = (int) ( $result['data']['last_page'] ?? 1 );
            if ( $page >= $last_page ) {
                return array( 'delivery' => null, 'complete' => true );
            }
        }
        // Plus de 3 pages de colis pour ce numéro : on ne conclut rien.
        return array( 'delivery' => null, 'complete' => false );
    }

    /**
     * NOUVEAU : Résout la valeur (1/0) d'un drapeau de colis.
     *
     * Si la méta de la commande vaut 'yes' ou 'no', elle prime.
     * Sinon, on retombe sur l'option globale (par défaut 'yes' = 1).
     */
    public static function resolve_order_flag( $order, $meta_key, $option_key ) {
        $meta = $order ? $order->get_meta( $meta_key ) : '';
        if ( $meta === 'yes' ) { return 1; }
        if ( $meta === 'no' )  { return 0; }

        // La valeur de repli doit correspondre à celle affichée dans les
        // réglages, sinon l'écran d'administration annonce une valeur et l'API
        // en reçoit une autre. C'était le cas de l'essayage : les réglages
        // affichaient « Non » alors que 1 (Oui) partait chez Sendit sur une
        // installation neuve.
        $fallbacks = array(
            'sendit_ma_default_allow_try'  => 'no',
            'sendit_ma_default_allow_open' => 'yes',
        );
        $fallback = isset( $fallbacks[ $option_key ] ) ? $fallbacks[ $option_key ] : 'yes';

        $global = get_option( $option_key, $fallback );
        return ( $global === 'no' ) ? 0 : 1;
    }

    /**
     * NOUVEAU : Récupère les détails d'un colis Sendit par code.
     *
     * @return array|WP_Error
     */
    public function get_delivery( $code ) {
        $code = is_scalar( $code ) ? sanitize_text_field( (string) $code ) : '';
        if ( empty( $code ) ) {
            return new WP_Error( 'no_code', __( 'Code de colis manquant.', 'sendit-ma-integration' ) );
        }
        $result = $this->request( 'GET', $this->deliveries_url . '/' . rawurlencode( $code ) );
        if ( $result['error'] ) {
            return $result['error'];
        }
        $data = $result['data'];
        if ( 200 === $result['code'] && is_array( $data ) && ! empty( $data['success'] ) && isset( $data['data'] ) && is_array( $data['data'] ) ) {
            return $data['data'];
        }
        return self::api_error( 'api_fail', $result['code'], $data, __( 'Erreur inconnue lors de la récupération du colis.', 'sendit-ma-integration' ) );
    }

    /**
     * NOUVEAU : Met à jour les drapeaux allow_try / allow_open d'un colis Sendit existant.
     *
     * On lit d'abord les détails du colis pour ne renvoyer que des valeurs cohérentes
     * (district_id, name, phone, address, amount, etc.) afin d'éviter toute corruption
     * en cas d'API qui exigerait un PUT complet.
     *
     * @param string   $code Code de colis Sendit (ex: DXXXXXXX).
     * @param int|null $allow_try  1, 0 ou null pour ne pas changer.
     * @param int|null $allow_open 1, 0 ou null pour ne pas changer.
     * @return array|WP_Error
     */
    public function update_delivery_options( $code, $allow_try = null, $allow_open = null ) {
        if ( $allow_try === null && $allow_open === null ) {
            return new WP_Error( 'no_change', __( 'Aucune modification demandée.', 'sendit-ma-integration' ) );
        }
        $current = $this->get_delivery( $code );
        if ( is_wp_error( $current ) ) {
            return $current;
        }

        $district_id = $current['district']['id'] ?? null;
        $payload = array(
            'district_id' => $district_id ? intval( $district_id ) : null,
            'name'        => $current['name']      ?? '',
            'amount'      => isset( $current['amount'] ) ? floatval( $current['amount'] ) : 0,
            'address'     => $current['address']   ?? '',
            'phone'       => $current['phone']     ?? '',
            'comment'     => $current['comment']   ?? '',
            'reference'   => $current['reference'] ?? '',
            'allow_try'   => ( $allow_try  !== null ) ? intval( $allow_try )  : intval( $current['allow_try']  ?? 0 ),
            'allow_open'  => ( $allow_open !== null ) ? intval( $allow_open ) : intval( $current['allow_open'] ?? 0 ),
        );
        // Filtrer les clés nulles pour ne pas envoyer "district_id": null
        $payload = array_filter( $payload, function( $v ) { return $v !== null; } );

        return $this->update_delivery( $code, $payload );
    }

    /**
     * Remplace les informations d'un colis Sendit existant (PUT).
     *
     * @param string $code    Code de colis Sendit.
     * @param array  $payload Champs du colis, au format de build_delivery_payload().
     * @return array|WP_Error Données du colis mis à jour, ou erreur.
     */
    public function update_delivery( $code, $payload ) {
        $result = $this->request( 'PUT', $this->deliveries_url . '/' . rawurlencode( $code ), $payload );
        if ( $result['error'] ) {
            return $result['error'];
        }
        $data = $result['data'];
        if ( 200 === $result['code'] && is_array( $data ) && ! empty( $data['success'] ) ) {
            return $data['data'] ?? array();
        }
        return self::api_error( 'api_fail', $result['code'], $data, __( 'Erreur inconnue lors de la mise à jour du colis.', 'sendit-ma-integration' ) );
    }

    /**
     * Construit la chaîne "products" envoyée à Sendit pour la commande.
     *
     * Format produit : "<Nom> [(Attr1: Val1, Attr2: Val2)] x<Qté>"
     * Plusieurs produits sont séparés par " | ".
     *
     * Exemples :
     *   "T-shirt Logo (Taille: M, Couleur: Noir) x2"
     *   "T-shirt Logo (Taille: M) x2 | Casquette x1"
     *
     * Décrit ce qui est réellement dans le colis : le nom tel qu'il a été
     * acheté (et non le nom actuel du produit, qui a pu changer depuis), la
     * quantité moins ce qui a été remboursé, et sans les articles virtuels
     * (carte cadeau, téléchargement) qui ne voyagent pas.
     *
     * Gère :
     *  - les variations (taille, couleur, etc.) via get_formatted_meta_data() ;
     *  - les produits personnalisés (méta du produit ajoutée par d'autres plugins) ;
     *  - les quantités multiples ;
     *  - les caractères spéciaux qui pourraient casser le parsing côté Sendit
     *    (les séparateurs ":", ";", "|" sont retirés des libellés).
     */
    private function get_order_products_string( $order ) {
        $products_array = array();

        foreach ( $order->get_items() as $item_id => $item ) {
            $qty = (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $item_id );
            if ( $qty <= 0 ) {
                continue;
            }
            $product = $item->get_product();
            if ( $product && ! $product->needs_shipping() ) {
                continue;
            }

            // Une variation porte déjà ses attributs dans son nom
            // (« T-shirt - M ») ET dans ses métas : on garde le nom du parent
            // pour ne pas les écrire deux fois.
            $name = $item->get_name();
            if ( $product && $product->is_type( 'variation' ) ) {
                $parent = wc_get_product( $product->get_parent_id() );
                if ( $parent && 0 === strpos( $name, $parent->get_name() ) ) {
                    $name = $parent->get_name();
                }
            }
            $name = $this->clean_product_token( $name );
            if ( '' === $name ) {
                continue;
            }

            $qty = max( 1, (int) round( $qty ) );

            // Récupère les attributs visibles (ex. Taille, Couleur) + métas
            // personnalisées exposées par d'autres extensions.
            $attributes_pairs = array();
            if ( method_exists( $item, 'get_formatted_meta_data' ) ) {
                $meta_data = $item->get_formatted_meta_data( '_', true );
                foreach ( $meta_data as $meta ) {
                    $label = isset( $meta->display_key )   ? wp_strip_all_tags( $meta->display_key )   : '';
                    $value = isset( $meta->display_value ) ? wp_strip_all_tags( $meta->display_value ) : '';
                    $label = $this->clean_product_token( $label );
                    $value = $this->clean_product_token( $value );
                    if ( '' === $label || '' === $value ) {
                        continue;
                    }
                    $attributes_pairs[] = $label . ': ' . $value;
                }
            }

            $entry = $name;
            if ( ! empty( $attributes_pairs ) ) {
                $entry .= ' (' . implode( ', ', $attributes_pairs ) . ')';
            }
            $entry .= ' x' . $qty;

            $products_array[] = $entry;
        }

        return implode( ' | ', $products_array );
    }

    /**
     * Nettoie une chaîne destinée à figurer dans la liste "products" :
     * supprime les retours à la ligne et les séparateurs réservés.
     */
    private function clean_product_token( $value ) {
        $value = (string) $value;
        $value = preg_replace( '/\s+/u', ' ', $value );
        $value = str_replace( array( '|', ';', ':' ), array( '/', ',', ' -' ), $value );
        return trim( $value );
    }

    public function get_labels_pdf_url( $reference_codes = [] ) {
        if ( empty( $reference_codes ) ) {
            return new WP_Error('no_codes', __( 'Aucune référence à imprimer.', 'sendit-ma-integration' ));
        }
        $payload = array(
            'codesToPrint' => implode( ',', $reference_codes ),
            'printFormat'  => 1,
        );
        $result = $this->request( 'POST', $this->labels_url, $payload, 20 );
        if ( $result['error'] ) {
            return $result['error'];
        }
        $data      = $result['data'];
        $http_code = $result['code'];

        // Sendit renvoie l'URL du PDF dans une clé qui peut varier selon les
        // versions de l'API (data.fileUrl, data.url, data.file_url, data.pdf,
        // data.link, ou directement à la racine). On tente toutes les variantes
        // connues avant de déclarer un échec.
        if ( $http_code === 200 ) {
            $candidates = array();
            if ( is_array( $data ) ) {
                if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
                    $candidates[] = $data['data']['fileUrl']  ?? null;
                    $candidates[] = $data['data']['file_url'] ?? null;
                    $candidates[] = $data['data']['url']      ?? null;
                    $candidates[] = $data['data']['pdf']      ?? null;
                    $candidates[] = $data['data']['link']     ?? null;
                    $candidates[] = $data['data']['path']     ?? null;
                }
                // Parfois data EST directement une chaîne URL.
                if ( isset( $data['data'] ) && is_string( $data['data'] ) ) {
                    $candidates[] = $data['data'];
                }
                $candidates[] = $data['fileUrl']  ?? null;
                $candidates[] = $data['file_url'] ?? null;
                $candidates[] = $data['url']      ?? null;
            }
            foreach ( $candidates as $candidate ) {
                if ( is_string( $candidate ) && filter_var( $candidate, FILTER_VALIDATE_URL ) && self::is_sendit_url( $candidate ) ) {
                    return $candidate;
                }
            }
        }

        return self::api_error( 'api_error', $http_code, $data, __( 'Erreur inconnue lors de la génération des étiquettes.', 'sendit-ma-integration' ) );
    }

    /**
     * L'URL pointe-t-elle bien vers Sendit (HTTPS, hôte de l'API) ?
     */
    public static function is_sendit_url( $url ) {
        $parts    = wp_parse_url( (string) $url );
        $expected = wp_parse_url( self::API_HOST_URL, PHP_URL_HOST );
        return is_array( $parts )
            && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
            && strtolower( (string) ( $parts['host'] ?? '' ) ) === strtolower( (string) $expected );
    }

} // FIN DE LA CLASSE
