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

    private $base_url = 'https://app.sendit.ma/api/v1';
    private $auth_url = 'https://app.sendit.ma/api/v1/login';
    private $deliveries_url = 'https://app.sendit.ma/api/v1/deliveries';
    private $districts_url = 'https://app.sendit.ma/api/v1/districts';
    private $labels_url = 'https://app.sendit.ma/api/v1/deliveries/getlabels';

    public function get_bearer_token( $test_keys = [] ) {
        if ( empty( $test_keys ) ) {
            $token = get_transient( 'sendit_ma_access_token' );
            if ( $token ) {
                return $token;
            }
        }
        $public_key = ! empty( $test_keys ) ? $test_keys['public_key'] : get_option( 'sendit_public_key' );
        $secret_key = ! empty( $test_keys ) ? $test_keys['secret_key'] : get_option( 'sendit_secret_key' );
        if ( empty( $public_key ) || empty( $secret_key ) ) {
            // MODIFIÉ
            return ['error' => true, 'message' => __( 'Les clés API sont manquantes.', 'sendit-ma-integration' )];
        }
        $response = wp_remote_post( $this->auth_url, array(
            'method'    => 'POST',
            'headers'   => array( 'Content-Type' => 'application/json; charset=utf-8' ),
            'body'      => json_encode( array( 'public_key' => $public_key, 'secret_key' => $secret_key ) ),
            'data_format' => 'body',
            'timeout'   => 15,
        ) );
        if ( is_wp_error( $response ) ) {
            // MODIFIÉ
            $error_message = __( 'Erreur de connexion WordPress (Timeout ou DNS) : ', 'sendit-ma-integration' ) . $response->get_error_message();
            return ['error' => true, 'message' => $error_message];
        }
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        $http_code = wp_remote_retrieve_response_code( $response );
        if ( $http_code === 200 && isset( $data['data']['token'] ) ) {
            $token = $data['data']['token'];
            if ( empty( $test_keys ) ) {
                set_transient( 'sendit_ma_access_token', $token, 55 * 60 );
            }
            return $token;
        }
        // MODIFIÉ
        $error_message = $data['message'] ?? __( 'Erreur d\'authentification inconnue. Vérifiez vos clés et l\'API.', 'sendit-ma-integration' );
        /* translators: %s is the HTTP status code returned by the Sendit.ma API. */
        return ['error' => true, 'message' => sprintf( __( 'Échec (HTTP %s): ', 'sendit-ma-integration' ), $http_code ) . $error_message];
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
            if ( ! isset( $data['data'] ) ) {
                sendit_ma_log( 'Sync: Invalid API response - no data field found' );
                return ['error' => true, 'message' => __( 'Réponse API invalide - aucune donnée trouvée.', 'sendit-ma-integration' )];
            }
            $last_page = $data['last_page'] ?? $current_page;
            
            foreach ( $data['data'] as $district ) {
                $all_districts[ $district['id'] ] = $district['name'];
                $districts_prices[ $district['id'] ] = $district['price'] ?? 0;
                if ( isset($district['pickup_district']) && $district['pickup_district'] == 1 ) {
                    $pickup_districts[ $district['id'] ] = $district['name'];
                }
            }
            $current_page++;
        } while ( $current_page <= $last_page );
        
        if ( ! empty( $all_districts ) ) {
            self::save_list_option( 'sendit_ma_all_districts_list', $all_districts );
            self::save_list_option( 'sendit_ma_pickup_districts_list', $pickup_districts );
            self::save_list_option( 'sendit_ma_districts_prices_list', $districts_prices );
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

    public function create_delivery( $order ) {
        $token_result = $this->get_bearer_token();
        if ( is_array($token_result) ) {
            return new WP_Error('token_error', $token_result['message']);
        }
        $token = $token_result;

        $billing_address = $order->get_address( 'billing' );
        $customer_name = $billing_address['first_name'] . ' ' . $billing_address['last_name'];
        $customer_phone = self::sanitize_phone_number( $billing_address['phone'] );
        $customer_address = $billing_address['address_1'] . ', ' . $order->get_billing_city();
        $pickup_district_id = get_option( 'sendit_default_pickup_district_id' ); 
        $delivery_district_id = $order->get_meta( '_sendit_district_id' );

        // NOUVEAU : Fallback si la méta n'a pas été enregistrée par le checkout
        // (checkout Block, commande créée depuis l'admin, import, API REST, etc.).
        // On essaie de résoudre l'ID du district depuis billing_city :
        //   1) si billing_city est numérique et correspond à un district connu -> on l'utilise ;
        //   2) sinon on cherche une correspondance par nom (exacte, puis partielle).
        if ( empty( $delivery_district_id ) ) {
            $billing_city  = (string) $order->get_billing_city();
            $all_districts = get_option( 'sendit_ma_all_districts_list', array() );

            if ( is_numeric( $billing_city ) && isset( $all_districts[ intval( $billing_city ) ] ) ) {
                $delivery_district_id = intval( $billing_city );
                $order->update_meta_data( '_sendit_district_id', $delivery_district_id );
                $order->set_billing_city( $all_districts[ $delivery_district_id ] );
                $order->save();
            } elseif ( ! empty( $all_districts ) && $billing_city !== '' ) {
                $needle   = mb_strtolower( trim( $billing_city ) );
                $found_id = 0;
                // Recherche exacte (insensible à la casse).
                foreach ( $all_districts as $id => $name ) {
                    if ( mb_strtolower( $name ) === $needle ) {
                        $found_id = intval( $id );
                        break;
                    }
                }
                // Recherche partielle si rien trouvé.
                if ( ! $found_id ) {
                    foreach ( $all_districts as $id => $name ) {
                        if ( stripos( $name, $billing_city ) !== false ) {
                            $found_id = intval( $id );
                            break;
                        }
                    }
                }
                if ( $found_id ) {
                    $delivery_district_id = $found_id;
                    $order->update_meta_data( '_sendit_district_id', $delivery_district_id );
                    $order->save();
                }
            }
        }

        if ( empty( $delivery_district_id ) ) {
            // MODIFIÉ
            return new WP_Error('delivery_id_missing', __( 'ID de district de livraison non trouvé. Vérifiez que la ville de facturation correspond à un district Sendit synchronisé.', 'sendit-ma-integration' ));
        }
        if ( empty( $pickup_district_id ) ) {
            // MODIFIÉ
            return new WP_Error('pickup_id_missing', __( 'ID de district de ramassage introuvable.', 'sendit-ma-integration' ));
        }
        
        $amount = $order->get_total();

        $allow_try_value  = self::resolve_order_flag( $order, '_sendit_ma_allow_try_order',  'sendit_ma_default_allow_try' );
        $allow_open_value = self::resolve_order_flag( $order, '_sendit_ma_allow_open_order', 'sendit_ma_default_allow_open' );
        $store_name = get_bloginfo('name');
        // MODIFIÉ
        $comment_note = __( 'Commande ', 'sendit-ma-integration' ) . $store_name . "\n#" . $order->get_order_number(); 

        $payload = array(
            'reference'          => $order->get_order_number(),
            'name'               => $customer_name,
            'amount'             => floatval( $amount ),
            'phone'              => $customer_phone,
            'address'            => $customer_address,
            'pickup_district_id' => intval( $pickup_district_id ),
            'district_id'        => intval( $delivery_district_id ),
            'comment'            => $comment_note,
            'allow_try'          => $allow_try_value,
            'allow_open'         => $allow_open_value,
            'products'           => $this->get_order_products_string( $order ),
        );

        $response = wp_remote_post( $this->deliveries_url, array(
            'method'    => 'POST',
            'headers'   => array( 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token ),
            'body'      => json_encode( $payload ),
            'timeout'   => 15,
        ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        $http_code = wp_remote_retrieve_response_code( $response );

        if ( $http_code === 200 && isset($data['success']) && $data['success'] === true ) {
            return $data['data']; 
        } else {
            // MODIFIÉ
            $error_message = $data['message'] ?? __( 'Erreur inconnue.', 'sendit-ma-integration' );
            $error_details = (isset($data['errors'])) ? json_encode($data['errors']) : $body;
            /* translators: %s is the HTTP status code returned by the Sendit.ma API. */
            return new WP_Error('api_fail', sprintf( __( 'Échec (HTTP %s): ', 'sendit-ma-integration' ), $http_code ) . $error_message . __( ' Détails: ', 'sendit-ma-integration' ) . $error_details);
        }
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
        $code = sanitize_text_field( $code );
        if ( empty( $code ) ) {
            return new WP_Error( 'no_code', __( 'Code de colis manquant.', 'sendit-ma-integration' ) );
        }
        $token_result = $this->get_bearer_token();
        if ( is_array( $token_result ) ) {
            return new WP_Error( 'token_error', $token_result['message'] );
        }
        $token = $token_result;
        $response = wp_remote_get( $this->deliveries_url . '/' . rawurlencode( $code ), array(
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
            'timeout' => 15,
        ) );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        $http_code = wp_remote_retrieve_response_code( $response );
        if ( $http_code === 200 && isset( $data['success'] ) && $data['success'] === true && isset( $data['data'] ) ) {
            return $data['data'];
        }
        $error_message = $data['message'] ?? __( 'Erreur inconnue lors de la récupération du colis.', 'sendit-ma-integration' );
        /* translators: %s is the HTTP status code returned by the Sendit.ma API. */
        return new WP_Error( 'api_fail', sprintf( __( 'Échec (HTTP %s): ', 'sendit-ma-integration' ), $http_code ) . $error_message );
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
        $token_result = $this->get_bearer_token();
        if ( is_array( $token_result ) ) {
            return new WP_Error( 'token_error', $token_result['message'] );
        }
        $token = $token_result;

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

        $response = wp_remote_request( $this->deliveries_url . '/' . rawurlencode( $code ), array(
            'method'  => 'PUT',
            'headers' => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                'Accept'        => 'application/json',
            ),
            'body'    => json_encode( $payload ),
            'timeout' => 15,
        ) );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        $http_code = wp_remote_retrieve_response_code( $response );
        if ( $http_code === 200 && isset( $data['success'] ) && $data['success'] === true ) {
            return $data['data'] ?? array();
        }
        $error_message = $data['message'] ?? __( 'Erreur inconnue lors de la mise à jour du colis.', 'sendit-ma-integration' );
        $error_details = ( isset( $data['errors'] ) ) ? json_encode( $data['errors'] ) : $body;
        /* translators: %s is the HTTP status code returned by the Sendit.ma API. */
        return new WP_Error( 'api_fail', sprintf( __( 'Échec (HTTP %s): ', 'sendit-ma-integration' ), $http_code ) . $error_message . __( ' Détails: ', 'sendit-ma-integration' ) . $error_details );
    }

    private static function sanitize_phone_number( $phone ) {
        $clean_phone = preg_replace( '/[^0-9]/', '', $phone );
        if ( (substr( $clean_phone, 0, 3 ) === '212' ) && strlen( $clean_phone ) === 12 ) {
            $final_phone = '0' . substr( $clean_phone, 3 );
        }
        elseif ( substr( $clean_phone, 0, 1 ) === '0' && strlen( $clean_phone ) === 10 ) {
            $final_phone = $clean_phone;
        } 
        elseif ( ( substr( $clean_phone, 0, 1 ) === '6' || substr( $clean_phone, 0, 1 ) === '7' ) && strlen( $clean_phone ) === 9 ) {
             $final_phone = '0' . $clean_phone;
        }
        else {
            $final_phone = $clean_phone;
        }
        return ( strlen( $final_phone ) === 10 ) ? $final_phone : $clean_phone;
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
     * Gère :
     *  - les variations (taille, couleur, etc.) via get_formatted_meta_data() ;
     *  - les produits personnalisés (méta du produit ajoutée par d'autres plugins) ;
     *  - les quantités multiples ;
     *  - les caractères spéciaux qui pourraient casser le parsing côté Sendit
     *    (les séparateurs ":", ";", "|" sont retirés des libellés).
     */
    private function get_order_products_string( $order ) {
        $products_array = array();

        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            $name    = $product ? $product->get_name() : $item->get_name();
            $name    = $this->clean_product_token( $name );
            if ( '' === $name ) {
                continue;
            }

            $qty = max( 1, intval( $item->get_quantity() ) );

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
            // MODIFIÉ
            return new WP_Error('no_codes', __( 'Aucune référence à imprimer.', 'sendit-ma-integration' ));
        }
        $token_result = $this->get_bearer_token();
        if ( is_array($token_result) ) {
            return new WP_Error('token_error', $token_result['message']);
        }
        $token = $token_result;
        $codes_string = implode(',', $reference_codes);
        $payload = array(
            'codesToPrint' => $codes_string,
            'printFormat' => 1
        );
        $response = wp_remote_post( $this->labels_url, array(
            'method'    => 'POST',
            'headers'   => array( 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token ),
            'body'      => json_encode( $payload ),
            'timeout'   => 20,
        ) );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        $http_code = wp_remote_retrieve_response_code( $response );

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
                    // Parfois data EST directement une chaîne URL.
                    if ( is_string( $data['data'] ) ) {
                        $candidates[] = $data['data'];
                    }
                }
                $candidates[] = $data['fileUrl']  ?? null;
                $candidates[] = $data['file_url'] ?? null;
                $candidates[] = $data['url']      ?? null;
            }
            foreach ( $candidates as $candidate ) {
                if ( is_string( $candidate ) && filter_var( $candidate, FILTER_VALIDATE_URL ) ) {
                    return $candidate;
                }
            }
        }

        // Fallback : message d'erreur enrichi avec un extrait du corps brut pour
        // faciliter le debug côté admin.
        $error_message = '';
        if ( is_array( $data ) ) {
            $error_message = $data['message'] ?? '';
        }
        if ( '' === $error_message ) {
            $snippet = is_string( $body ) ? trim( wp_strip_all_tags( $body ) ) : '';
            if ( strlen( $snippet ) > 300 ) {
                $snippet = substr( $snippet, 0, 300 ) . '…';
            }
            $error_message = $snippet !== ''
                /* translators: %s is a short excerpt of the unexpected API response. */
                ? sprintf( __( 'Réponse inattendue de Sendit : %s', 'sendit-ma-integration' ), $snippet )
                : __( 'Erreur inconnue lors de la génération des étiquettes.', 'sendit-ma-integration' );
        }
        /* translators: %s is the HTTP status code returned by the Sendit.ma API. */
        return new WP_Error( 'api_error', sprintf( __( 'Échec (HTTP %s): ', 'sendit-ma-integration' ), $http_code ) . $error_message );
    }
    
} // FIN DE LA CLASSE