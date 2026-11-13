<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Classe Sendit_WooCommerce_Hooks
 * Gère tous les hooks WooCommerce.
 */
class Sendit_WooCommerce_Hooks {

    /**
     * Version de la bibliothèque Select2 embarquée dans assets/vendor/select2.
     *
     * Sert de suffixe de cache aux fichiers mis en file. À mettre à jour EN
     * MÊME TEMPS que les fichiers : laisser l'ancienne valeur ferait resservir
     * l'ancienne version depuis le cache des navigateurs déjà venus sur le site.
     */
    const SELECT2_VERSION = '4.1.0';

    /**
     * Constructeur
     */
    public function __construct() {
        // 2. Bouton d'action manuelle ("Envoyer à Sendit.ma")
        add_filter( 'woocommerce_order_actions', array( $this, 'add_order_action' ), 10, 2 );
        add_action( 'woocommerce_order_action_sendit_ma_create_delivery', array( $this, 'process_order_action' ) );

        // 2.b NOUVEAU : Envoi automatique à Sendit lors d'un changement de statut
        // (compatible app mobile WooCommerce / REST API / changements manuels).
        add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_auto_send_to_sendit' ), 20, 4 );

        // 3. Options sur la page produit (CONSERVÉ)
        add_action( 'woocommerce_product_options_general_product_data', array( $this, 'product_custom_fields' ) );
        add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_custom_fields' ) );
        add_action( 'save_post_product', array( $this, 'forget_marked_products' ) );
        add_action( 'deleted_post', array( $this, 'forget_marked_products' ) );

        // 4. Champs du checkout (CONSERVÉ - checkout classique [woocommerce_checkout])
        add_filter( 'woocommerce_checkout_fields', array( $this, 'override_checkout_city_field' ) );
        add_filter( 'woocommerce_checkout_get_value', array( $this, 'legacy_city_value' ), 10, 2 );
        add_action( 'woocommerce_checkout_create_order', array( $this, 'save_checkout_district_field' ), 10, 2 );
        add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic_checkout' ), 20, 2 );

        // 4.d Le district remplace région et code postal, pour le Maroc
        // seulement : une adresse à l'étranger garde tous ses champs.
        add_filter( 'woocommerce_get_country_locale', array( $this, 'morocco_address_locale' ), 20 );

        // 4.b NOUVEAU : Compatibilité Block Checkout (WooCommerce 8.9+)
        // Enregistre un champ « ville Sendit » dans le bloc d'adresse via l'API officielle
        // woocommerce_register_additional_checkout_field, et synchronise sa valeur avec
        // billing_city + _sendit_district_id pour que le reste du plugin fonctionne sans
        // modification (frais de livraison, create_delivery, étiquettes, webhooks).
        add_action( 'woocommerce_init', array( $this, 'register_sendit_district_block_field' ) );
        add_action( 'woocommerce_set_additional_field_value', array( $this, 'sync_sendit_district_to_object' ), 10, 4 );
        add_filter( 'woocommerce_get_default_value_for_sendit/district', array( $this, 'get_sendit_district_default_value' ), 10, 3 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_block_checkout' ), 20, 2 );

        // 4.c NOUVEAU : Sendit refuse un colis sans téléphone (HTTP 422). Le
        // checkout en blocs laisse ce champ optionnel par défaut, ce qui permet
        // d'enregistrer une commande impossible à expédier. On force donc
        // l'option WooCommerce correspondante, sauf si l'admin le désactive.
        add_filter( 'option_woocommerce_checkout_phone_field', array( $this, 'force_phone_field_required' ) );
        add_filter( 'default_option_woocommerce_checkout_phone_field', array( $this, 'force_phone_field_required' ) );

        // 5. Assets du checkout : Select2 embarqué + CSS/JS du champ district.
        // Une seule inscription couvre le checkout shortcode ET le checkout en blocs
        // (voir enqueue_checkout_assets pour le détail des deux cas).
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_assets' ) );

        // 5.c NOUVEAU : Avant le calcul des frais de livraison, on injecte l'ID du
        // district Sendit (stocké comme champ additionnel) dans destination.city, car
        // c'est ce que la méthode de livraison Sendit_Shipping_Method utilise comme clé
        // de prix. Sans ça, le Block Checkout n'affiche aucune option d'expédition.
        add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'inject_sendit_district_into_packages' ), 20 );
        
        // 6. Actions d'étiquettes (HPOS Compatible) (CONSERVÉ)
        if ( is_admin() ) {
            add_filter( 'bulk_actions-edit-shop_order', array( $this, 'add_bulk_print_label_action' ), 20 );
            add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle_bulk_print_label_action' ), 10, 3 );
            add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_order_label_column' ), 20 );
            add_action( 'manage_shop_order_posts_custom_column', array( $this, 'populate_order_label_column' ), 10, 2 );

            add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'add_bulk_print_label_action' ), 20 );
            add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_bulk_print_label_action' ), 10, 3 );
            add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_order_label_column' ), 20 );
            
            add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'populate_order_label_column_hpos' ), 10, 2 );

            add_action( 'admin_action_sendit_ma_print_single_label', array( $this, 'handle_single_print_label_action' ) );
            add_action( 'admin_action_sendit_ma_send_single', array( $this, 'handle_single_send_to_sendit_action' ) );
            add_action( 'admin_notices', array( $this, 'show_bulk_print_link' ) );

            // NOUVEAU : Actions en masse pour les options de colis (allow_try / allow_open).
            add_filter( 'bulk_actions-edit-shop_order',            array( $this, 'add_bulk_options_actions' ), 25 );
            add_filter( 'handle_bulk_actions-edit-shop_order',     array( $this, 'handle_bulk_options_actions' ), 10, 3 );
            add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'add_bulk_options_actions' ), 25 );
            add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_bulk_options_actions' ), 10, 3 );
            add_action( 'admin_notices', array( $this, 'show_bulk_options_notice' ) );

            // NOUVEAU : Action en masse pour ENVOYER les commandes à Sendit.
            add_filter( 'bulk_actions-edit-shop_order',                    array( $this, 'add_bulk_send_to_sendit_action' ), 30 );
            add_filter( 'handle_bulk_actions-edit-shop_order',             array( $this, 'handle_bulk_send_to_sendit_action' ), 10, 3 );
            add_filter( 'bulk_actions-woocommerce_page_wc-orders',         array( $this, 'add_bulk_send_to_sendit_action' ), 30 );
            add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders',  array( $this, 'handle_bulk_send_to_sendit_action' ), 10, 3 );
            add_action( 'admin_notices', array( $this, 'show_bulk_send_notice' ) );
            add_action( 'admin_notices', array( $this, 'show_single_label_error_notice' ) );
        }

        // 7. Boîte d'options sur la page de Commande (CONSERVÉ)
        add_action( 'add_meta_boxes_shop_order', array( $this, 'add_sendit_meta_box_classic' ), 10, 1 ); // Classic
        add_action( 'add_meta_boxes_woocommerce_page_wc-orders', array( $this, 'add_sendit_meta_box_hpos' ), 10, 1 ); // HPOS
        // Priorité 50 : après l'enregistrement des adresses par WooCommerce
        // (priorité 40), qui écraserait sinon la ville alignée sur le district.
        // 45 : après l'adresse (WooCommerce, 40) et avant les actions de
        // commande (50), pour qu'une mise à jour du colis lancée dans le même
        // enregistrement reçoive le district choisi ici.
        add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_sendit_options_meta_box' ), 45, 1 );

        // 8. Filtre final pour cacher les autres méthodes
        add_filter( 'woocommerce_package_rates', array( $this, 'hide_other_shipping_methods' ), 101, 2 );
    }

    /* -------------------------------------------------------------------
     * Helper
     * ------------------------------------------------------------------- */
    
    /**
     * Helper modifié pour inclure la stratégie globale
     */
    private function cart_requires_sendit_fee( $package ) {
        
        // 1. Vérifier la stratégie globale
        $strategy = get_option( 'sendit_shipping_strategy', 'per_product' );

        if ( 'force_all' === $strategy ) {
            return true; // Sendit est activé pour tout le monde, tout le temps.
        }

        if ( 'disable_all' === $strategy ) {
            return false; // Sendit est désactivé, on laisse la place aux autres méthodes.
        }

        // 2. Si on est en mode "Par Produit", on garde l'ancienne logique
        if ( ! isset( $package['contents'] ) ) {
            return false;
        }

        foreach ( $package['contents'] as $item ) {
            $product_id = $item['product_id'];
            $calculate = get_post_meta( $product_id, '_sendit_ma_calculate_shipping_fee', true );

            if ( $calculate === 'yes' ) {
                return true; // Un seul produit suffit
            }
        }
        return false;
    }

    /**
     * Le checkout affiché doit-il être adapté à Sendit (sélecteur de district,
     * téléphone obligatoire, champs région/code postal masqués au Maroc) ?
     *
     * Non si Sendit est désactivé dans les réglages, si la liste des villes
     * n'est pas synchronisée, ou si le panier ne contient aucun produit
     * concerné. La 2.2.5 modifiait le checkout dans tous les cas, y compris
     * avec « Désactiver Sendit » : le formulaire ne revenait jamais à son état
     * d'origine.
     */
    private function sendit_checkout_applies() {
        $strategy = get_option( 'sendit_shipping_strategy', 'per_product' );
        if ( 'disable_all' === $strategy || empty( Sendit_MA_Orders::districts() ) ) {
            return false;
        }
        if ( 'force_all' === $strategy ) {
            return true;
        }
        if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
            return false;
        }
        return $this->cart_requires_sendit_fee( array( 'contents' => WC()->cart->get_cart() ) );
    }


    /* -------------------------------------------------------------------
     * 2. ACTIONS MANUELLES SUR LA COMMANDE
     * ------------------------------------------------------------------- */

    public function add_order_action( $actions, $order = null ) {
        $actions['sendit_ma_create_delivery'] = ( $order instanceof WC_Order && '' !== (string) $order->get_meta( '_sendit_ma_reference', true ) )
            ? __( 'Mettre à jour le colis Sendit.ma', 'sendit-ma-integration' )
            : __( 'Envoyer à Sendit.ma', 'sendit-ma-integration' );
        return $actions;
    }

    /**
     * Action « Envoyer à Sendit.ma » du menu d'actions de la commande.
     *
     * Sur une commande déjà envoyée, elle met à jour le colis existant avec
     * les informations actuelles de la commande (2.2.10) ; elle n'en crée
     * jamais un second.
     *
     * Elle s'exécute à l'enregistrement de la commande, après la sauvegarde
     * de l'adresse et du panneau Sendit : le colis reçoit donc les
     * modifications faites dans le même enregistrement.
     */
    public function process_order_action( $order ) {
        $result = '' !== (string) $order->get_meta( '_sendit_ma_reference', true )
            ? Sendit_MA_Sender::update( $order, 'manual' )
            : $this->create_sendit_delivery_for_order( $order, 'manual' );
        if ( is_wp_error( $result ) && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
            WC_Admin_Meta_Boxes::add_error( __( 'Sendit.ma :', 'sendit-ma-integration' ) . ' ' . $result->get_error_message() );
        }
    }

    /**
     * NOUVEAU : Déclenche la création du colis Sendit lorsque la commande passe
     * à un statut configuré dans les réglages.
     *
     * L'envoi est programmé en arrière-plan plutôt qu'exécuté ici : ce hook
     * tourne souvent pendant la validation de la commande par le client.
     *
     * @param int      $order_id
     * @param string   $old_status
     * @param string   $new_status (sans le préfixe wc-)
     * @param WC_Order $order
     */
    public function maybe_auto_send_to_sendit( $order_id, $old_status, $new_status, $order ) {
        if ( ! $order instanceof WC_Order ) {
            $order = wc_get_order( $order_id );
        }
        if ( ! $order ) {
            return;
        }

        $trigger_statuses = get_option( 'sendit_ma_auto_send_statuses', array() );
        if ( ! is_array( $trigger_statuses ) || empty( $trigger_statuses ) ) {
            return; // Auto-envoi désactivé : seul l'envoi manuel est utilisé.
        }
        // Filet de sécurité : ne déclencher que sur les statuts encore autorisés
        // par la configuration courante, même si la base contient des valeurs
        // héritées d'une version précédente.
        $allowed_triggers = class_exists( 'Sendit_Admin_Settings' )
            ? Sendit_Admin_Settings::get_auto_send_allowed_statuses()
            : array( 'pending', 'processing', 'on-hold' );
        $trigger_statuses = array_intersect( $trigger_statuses, $allowed_triggers );
        if ( empty( $trigger_statuses ) || ! in_array( $new_status, $trigger_statuses, true ) ) {
            return;
        }

        // Anti-doublon : commande déjà envoyée.
        $existing_ref = $order->get_meta( '_sendit_ma_reference', true );
        if ( ! empty( $existing_ref ) ) {
            return;
        }

        // Retrait en boutique, commande virtuelle, livraison à l'étranger ou
        // par un autre transporteur : rien à envoyer à Sendit.
        if ( ! Sendit_MA_Orders::auto_send_applies( $order ) ) {
            return;
        }

        if ( Sendit_MA_Jobs::queue( $order->get_id(), 'auto' ) ) {
            return;
        }
        // File de tâches indisponible : envoi immédiat, comme avant.
        $this->create_sendit_delivery_for_order( $order, 'auto' );
    }

    /**
     * Logique partagée de création d'un colis Sendit (manuel, en masse ou
     * automatique). Le verrou, l'anti-doublon et les notes de commande vivent
     * dans Sendit_MA_Sender, commun à tous les chemins d'envoi.
     *
     * @return string|WP_Error Code du colis, ou erreur.
     */
    private function create_sendit_delivery_for_order( $order, $context = 'manual' ) {
        return Sendit_MA_Sender::send( $order, $context );
    }

    /* -------------------------------------------------------------------
     * 3. CHAMPS PERSONNALISÉS PRODUITS
     * ------------------------------------------------------------------- */

    public function product_custom_fields() {
        echo '<div class="options_group">';
        woocommerce_wp_checkbox( array(
            'id'            => '_sendit_ma_calculate_shipping_fee',
            'label'         => __( 'Activer les frais de livraison Sendit.ma', 'sendit-ma-integration' ),
            'description'   => __( 'Si coché, la méthode de livraison Sendit.ma sera proposée pour ce produit.', 'sendit-ma-integration' ),
            'desc_tip'      => true,
        ) );
        echo '</div>';
    }
    
    public function save_product_custom_fields( $post_id ) {
        // WooCommerce vérifie déjà ce nonce avant de déclencher le hook ; on le
        // revérifie pour que la case ne puisse pas être basculée par une requête
        // forgée qui atteindrait ce point par un autre chemin.
        $nonce = isset( $_POST['woocommerce_meta_nonce'] )
            ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) )
            : '';
        if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) ) {
            return;
        }

        $product = wc_get_product( $post_id );
        if ( ! $product ) {
            return;
        }
        $calculate_fee = isset( $_POST['_sendit_ma_calculate_shipping_fee'] ) ? 'yes' : 'no';
        $product->update_meta_data( '_sendit_ma_calculate_shipping_fee', $calculate_fee );
        $product->save();
        $this->forget_marked_products();
    }

    /**
     * Identifiants des produits cochés « frais Sendit » et de leurs
     * variations : le checkout en blocs n'affiche le champ district que pour
     * un panier qui en contient un (mode « Par produit »).
     *
     * @return int[]
     */
    private function marked_product_ids() {
        $ids = get_transient( 'sendit_ma_marked_products' );
        if ( is_array( $ids ) ) {
            return $ids;
        }
        $parents = get_posts( array(
            'post_type'   => 'product',
            'post_status' => 'any',
            'fields'      => 'ids',
            'numberposts' => -1,
            'meta_key'    => '_sendit_ma_calculate_shipping_fee', // phpcs:ignore WordPress.DB.SlowDBQuery -- Résultat mis en cache, recalculé seulement après l'enregistrement d'un produit.
            'meta_value'  => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery -- Idem.
        ) );
        $children = $parents ? get_posts( array(
            'post_type'       => 'product_variation',
            'post_status'     => 'any',
            'fields'          => 'ids',
            'numberposts'     => -1,
            'post_parent__in' => $parents,
        ) ) : array();
        $ids = array_values( array_unique( array_map( 'intval', array_merge( $parents, $children ) ) ) );
        set_transient( 'sendit_ma_marked_products', $ids, DAY_IN_SECONDS );
        return $ids;
    }

    public function forget_marked_products() {
        delete_transient( 'sendit_ma_marked_products' );
    }


    /* -------------------------------------------------------------------
     * 4. MODIFICATION DU CHECKOUT
     * ------------------------------------------------------------------- */

    /**
     * Remplace la ville par la liste des districts Sendit, pour l'adresse de
     * facturation ET l'adresse de livraison.
     *
     * Changements de la 2.2.6 :
     *  - l'adresse de livraison a aussi son sélecteur : un client qui fait
     *    livrer ailleurs choisit le district de la bonne adresse ;
     *  - la valeur enregistrée est le NOM de la ville, pas l'identifiant
     *    Sendit. WooCommerce mémorise la ville dans le compte du client : avec
     *    l'identifiant, un client fidèle retrouvait « 46 » comme ville une fois
     *    le plugin désactivé ;
     *  - société, complément d'adresse, région et code postal ne sont plus
     *    supprimés : région et code postal sont seulement masqués pour une
     *    adresse au Maroc (voir morocco_address_locale), les autres champs
     *    restent tels que la boutique les a configurés ;
     *  - rien n'est modifié quand Sendit ne s'applique pas au panier.
     */
    public function override_checkout_city_field( $fields ) {
        if ( ! $this->sendit_checkout_applies() ) {
            return $fields;
        }
        $options = array( '' => __( '--- Sélectionnez votre ville/quartier ---', 'sendit-ma-integration' ) );
        foreach ( Sendit_MA_Orders::districts() as $id => $name ) {
            $options[ $name ] = Sendit_MA_Orders::district_label( $id, $name );
        }
        foreach ( array( 'billing', 'shipping' ) as $group ) {
            $key = $group . '_city';
            if ( ! isset( $fields[ $group ][ $key ] ) ) {
                continue;
            }
            // Largeur et classes du champ ville d'origine conservées : un
            // éditeur de champs (WooCommerce → Checkout Fields) peut l'avoir
            // placé en « Left » ou « Right ». La 2.2.9 imposait la pleine largeur.
            $class = array_values( array_filter( (array) ( $fields[ $group ][ $key ]['class'] ?? array() ), 'is_string' ) );
            if ( ! array_intersect( $class, array( 'form-row-first', 'form-row-last', 'form-row-wide' ) ) ) {
                $class[] = 'form-row-wide';
            }
            if ( ! in_array( 'address-field', $class, true ) ) {
                $class[] = 'address-field';
            }
            $fields[ $group ][ $key ] = array_merge( $fields[ $group ][ $key ], array(
                'label'       => __( 'Ville / District de Livraison', 'sendit-ma-integration' ),
                'placeholder' => __( 'Recherchez ou sélectionnez un district...', 'sendit-ma-integration' ),
                'required'    => true,
                'class'       => $class,
                // input_class cible le <select> lui-même ; 'class' ne s'applique
                // qu'au <p> qui l'entoure. C'est cette classe que notre JS
                // utilise pour reconnaître le champ à rendre recherchable.
                'input_class' => array_merge( array_filter( (array) ( $fields[ $group ][ $key ]['input_class'] ?? array() ), 'is_string' ), array( 'sendit-district-select' ) ),
                'type'        => 'select',
                'options'     => $options,
                'priority'    => $fields[ $group ][ $key ]['priority'] ?? 80,
            ) );
        }
        if ( isset( $fields['billing']['billing_phone'] ) && 'no' !== get_option( 'sendit_ma_force_phone_required', 'yes' ) ) {
            $fields['billing']['billing_phone']['required'] = true;
        }
        return $fields;
    }

    /**
     * Valeur initiale de la ville au checkout classique.
     *
     * Jusqu'à la 2.2.5, la ville enregistrée dans le compte client était
     * l'identifiant du district (« 46 »). On le traduit en nom pour qu'il
     * corresponde à une entrée de la liste.
     */
    public function legacy_city_value( $value, $input ) {
        if ( null !== $value || ! in_array( $input, array( 'billing_city', 'shipping_city' ), true ) || ! function_exists( 'WC' ) || ! WC()->customer ) {
            return $value;
        }
        $getter  = 'get_' . $input;
        $current = (string) WC()->customer->$getter();
        $names   = Sendit_MA_Orders::districts();
        if ( ctype_digit( $current ) && isset( $names[ (int) $current ] ) ) {
            return $names[ (int) $current ];
        }
        return $value;
    }

    /**
     * Mémorise sur la commande le district de l'adresse de LIVRAISON.
     */
    public function save_checkout_district_field( $order, $data ) {
        $this->remember_destination_district( $order );
    }

    /**
     * Enregistre _sendit_district_id pour l'adresse où le colis doit aller.
     *
     * @param WC_Order $order Commande dont les adresses sont déjà renseignées.
     * @return int District retenu, 0 si aucun.
     */
    private function remember_destination_district( $order ) {
        $destination = Sendit_MA_Orders::destination( $order );
        if ( ! Sendit_MA_Orders::is_morocco( $destination['country'] ) ) {
            return 0;
        }
        $order->update_meta_data( '_sendit_ma_district_group', $destination['group'] );
        $order->delete_meta_data( '_sendit_district_id' );
        $district = Sendit_MA_Orders::order_district( $order );
        if ( $district ) {
            $order->update_meta_data( '_sendit_district_id', $district );
        }
        return $district;
    }

    /**
     * La commande en cours de validation partira-t-elle avec Sendit ?
     *
     * @param string[] $product_ids Produits du panier.
     * @param string[] $rate_ids    Tarifs de livraison choisis (« sendit_ma_shipping:3 »).
     */
    private function checkout_uses_sendit( $product_ids, $rate_ids ) {
        if ( ! Sendit_MA_Orders::strategy_covers( $product_ids ) ) {
            return false;
        }
        foreach ( (array) $rate_ids as $rate_id ) {
            if ( in_array( strtok( (string) $rate_id, ':' ), Sendit_MA_Orders::sendit_method_ids(), true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Refuse au checkout classique une commande que Sendit ne pourra pas
     * livrer : téléphone non marocain ou district introuvable. Sans cela, le
     * marchand ne découvrait le problème qu'au moment de l'envoi.
     */
    public function validate_classic_checkout( $data, $errors ) {
        if ( ! is_array( $data ) || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->cart->needs_shipping() ) {
            return;
        }
        $product_ids = array();
        foreach ( WC()->cart->get_cart() as $item ) {
            $product_ids[] = ! empty( $item['variation_id'] ) ? $item['variation_id'] : $item['product_id'];
        }
        if ( ! $this->checkout_uses_sendit( $product_ids, $data['shipping_method'] ?? array() ) ) {
            return;
        }
        $group = ! empty( $data['ship_to_different_address'] ) ? 'shipping' : 'billing';
        if ( ! Sendit_MA_Orders::is_morocco( $data[ $group . '_country' ] ?? '' ) ) {
            return;
        }
        if ( ! Sendit_MA_Orders::district_from_value( $data[ $group . '_city' ] ?? '' ) ) {
            $errors->add( 'sendit_district', __( 'Sélectionnez votre ville / district de livraison dans la liste.', 'sendit-ma-integration' ) );
        }
        $phone = ! empty( $data[ $group . '_phone' ] ) ? $data[ $group . '_phone' ] : ( $data['billing_phone'] ?? '' );
        if ( '' === Sendit_MA_Orders::phone( $phone ) ) {
            $errors->add( 'sendit_phone', __( 'Indiquez un numéro de téléphone marocain valide (par exemple 06 12 34 56 78) : le livreur en a besoin.', 'sendit-ma-integration' ) );
        }
    }

    /**
     * Même contrôle pour le checkout en blocs, au moment de la commande, et
     * mémorisation du district de l'adresse de livraison.
     *
     * Hook : woocommerce_store_api_checkout_update_order_from_request
     */
    public function validate_block_checkout( $order, $request ) {
        if ( ! $order instanceof WC_Order || 'POST' !== $request->get_method() ) {
            return;
        }
        $district = $this->remember_destination_district( $order );

        $product_ids = array();
        foreach ( $order->get_items() as $item ) {
            $product_ids[] = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
        }
        $rate_ids = array();
        foreach ( $order->get_shipping_methods() as $method ) {
            $rate_ids[] = $method->get_method_id();
        }
        if ( ! Sendit_MA_Orders::has_physical_items( $order ) || ! Sendit_MA_Orders::is_morocco( Sendit_MA_Orders::destination( $order )['country'] )
            || ! $this->checkout_uses_sendit( $product_ids, $rate_ids )
            || ! class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
            return;
        }
        if ( ! $district ) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'sendit_district', esc_html__( 'Sélectionnez votre ville / district de livraison dans la liste.', 'sendit-ma-integration' ), 400 );
        }
        if ( '' === Sendit_MA_Orders::phone( Sendit_MA_Orders::destination( $order )['phone'] ) ) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'sendit_phone', esc_html__( 'Indiquez un numéro de téléphone marocain valide (par exemple 06 12 34 56 78) : le livreur en a besoin.', 'sendit-ma-integration' ), 400 );
        }
    }

    /**
     * Adapte les champs d'adresse marocains quand Sendit s'applique.
     *
     * Le district Sendit porte déjà la destination : région et code postal
     * deviennent facultatifs et sont masqués, et sur le checkout en blocs la
     * ville native l'est aussi (le champ district la remplit). Seul le Maroc
     * est concerné. La 2.2.5 masquait ces champs par CSS pour TOUTES les
     * adresses : un client livré en France ne pouvait plus saisir sa ville.
     */
    public function morocco_address_locale( $locale ) {
        if ( ! is_array( $locale ) || ! $this->sendit_checkout_applies() ) {
            return $locale;
        }
        $morocco = isset( $locale['MA'] ) && is_array( $locale['MA'] ) ? $locale['MA'] : array();
        $hidden  = array( 'state', 'postcode' );
        if ( $this->is_block_checkout_context() ) {
            $hidden[] = 'city';
        }
        foreach ( $hidden as $field ) {
            $current           = isset( $morocco[ $field ] ) && is_array( $morocco[ $field ] ) ? $morocco[ $field ] : array();
            $morocco[ $field ] = array_merge( $current, array( 'required' => false, 'hidden' => true ) );
        }
        $locale['MA'] = $morocco;
        return $locale;
    }

    /**
     * La requête sert-elle le checkout en blocs (la page, ou l'API Store
     * qu'elle appelle) plutôt que le checkout classique ?
     */
    private function is_block_checkout_context() {
        $uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '';
        if ( false !== strpos( $uri, '/wc/store/' ) ) {
            return true;
        }
        if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
            return false; // wc-ajax du checkout classique, ou autre API.
        }
        $post = did_action( 'wp' ) ? get_post() : null;
        if ( $post instanceof WP_Post && has_shortcode( (string) $post->post_content, 'woocommerce_checkout' ) ) {
            return false;
        }
        if ( $post instanceof WP_Post && has_block( 'woocommerce/checkout', $post ) ) {
            return true;
        }
        $page = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;
        return $page > 0 && has_block( 'woocommerce/checkout', $page );
    }

    /* -------------------------------------------------------------------
     * 5. ASSETS DU CHECKOUT (SELECT2 + CSS/JS)
     * ------------------------------------------------------------------- */

    /**
     * Charge les assets du checkout : Select2 (embarqué) + notre CSS/JS.
     *
     * Fonctionne pour les DEUX checkouts :
     *
     *  - Checkout shortcode : WooCommerce met déjà selectWoo (sa copie de
     *    Select2) en file, on se contente de le réutiliser.
     *  - Checkout en blocs : WooCommerce *enregistre* selectWoo mais le
     *    retire ensuite de la page. Un wp_enqueue_script( 'selectWoo' ) y est
     *    donc silencieusement annulé, et le script inline qui y était rattaché
     *    disparaissait avec lui — le champ restait une liste brute de plusieurs
     *    centaines de villes, sans recherche. On charge donc notre propre copie
     *    embarquée de Select2 sous un handle qui nous appartient.
     *
     * Aucun CDN externe n'est utilisé : tout est servi depuis le plugin.
     */
    /**
     * La page de commande utilise-t-elle le bloc Checkout (et non le shortcode) ?
     *
     * @return bool
     */
    private function is_block_checkout() {
        if ( ! function_exists( 'has_block' ) ) {
            return false;
        }

        // On inspecte la page RÉELLEMENT affichée, pas celle configurée dans
        // les réglages WooCommerce : une boutique peut très bien avoir une page
        // de commande en blocs déclarée et servir ailleurs un checkout
        // shortcode. Se fier à wc_get_page_id() chargeait alors les deux copies
        // de Select2 en même temps, et elles se neutralisaient.
        $post = get_post();
        if ( $post instanceof WP_Post ) {
            if ( has_shortcode( (string) $post->post_content, 'woocommerce_checkout' ) ) {
                return false;
            }
            if ( has_block( 'woocommerce/checkout', $post ) ) {
                return true;
            }
        }

        // Bloc rendu depuis un template de thème (FSE) : rien dans le contenu
        // de la page ne le trahit. On suppose le bloc, c'est le cas par défaut
        // de WooCommerce depuis la version 8.3.
        return true;
    }

    public function enqueue_checkout_assets() {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! $this->sendit_checkout_applies() ) {
            return;
        }

        $base = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/';
        $ver  = defined( 'SENDIT_MA_VERSION' ) ? SENDIT_MA_VERSION : false;

        // Select2 : sur le checkout SHORTCODE, WooCommerce imprime selectWoo de
        // façon fiable (wc-enhanced-select), on le réutilise. Sur le checkout en
        // BLOCS on ne s'y fie pas : WooCommerce y retire ses scripts historiques,
        // et si un jour il les désenregistrait complètement, notre script serait
        // purement et simplement ignoré (dépendance non satisfaite) — le champ
        // redeviendrait une liste brute de plusieurs centaines de villes sans
        // que rien ne le signale. Sur les blocs, on charge donc toujours notre
        // propre copie embarquée.
        $reuse_woo_select2 = ! $this->is_block_checkout() && wp_script_is( 'selectWoo', 'enqueued' );

        if ( $reuse_woo_select2 ) {
            $select2_handle = 'selectWoo';
            $select2_style  = 'select2';
            wp_enqueue_style( 'select2' );
        } else {
            $select2_handle = 'sendit-select2';
            $select2_style  = 'sendit-select2';
            wp_enqueue_style(
                'sendit-select2',
                $base . 'vendor/select2/select2.min.css',
                array(),
                self::SELECT2_VERSION
            );
            wp_enqueue_script(
                'sendit-select2',
                $base . 'vendor/select2/select2.min.js',
                array( 'jquery' ),
                self::SELECT2_VERSION,
                true
            );
        }

        wp_enqueue_style(
            'sendit-checkout',
            $base . 'css/sendit-checkout.css',
            array( $select2_style ),
            $ver
        );

        wp_enqueue_script(
            'sendit-checkout',
            $base . 'js/sendit-checkout.js',
            array( 'jquery', $select2_handle ),
            $ver,
            true
        );

        // Les libellés traduits passent par localize plutôt que par une
        // interpolation dans le JS : une apostrophe dans une traduction
        // cassait auparavant le script du checkout.
        wp_localize_script( 'sendit-checkout', 'senditCheckout', array(
            'label'       => __( 'Ville / District de Livraison', 'sendit-ma-integration' ),
            'placeholder' => __( 'Recherchez ou sélectionnez un district...', 'sendit-ma-integration' ),
            'noResults'   => __( 'Aucun résultat trouvé', 'sendit-ma-integration' ),
            'searching'   => __( 'Recherche…', 'sendit-ma-integration' ),
            'cityLabel'   => __( 'Ville', 'sendit-ma-integration' ),
        ) );
    }


    /* -------------------------------------------------------------------
     * 5.b NOUVEAU : COMPATIBILITÉ BLOCK CHECKOUT (WC 8.9+)
     * ------------------------------------------------------------------- */

    /**
     * Enregistre un champ « district Sendit » de type select dans le Block Checkout.
     *
     * Utilise l'API officielle woocommerce_register_additional_checkout_field
     * (introduite dans WooCommerce 8.9). Le champ apparaît dans la section adresse
     * (billing + shipping) du Checkout block. La fonction n'est appelable qu'une
     * seule fois par requête, donc on garde un flag statique.
     */
    public function register_sendit_district_block_field() {
        if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            return; // WooCommerce trop ancien - on retombe sur le checkout classique.
        }
        static $registered = false;
        if ( $registered ) {
            return;
        }
        $registered = true;

        $strategy = get_option( 'sendit_shipping_strategy', 'per_product' );
        if ( 'disable_all' === $strategy ) {
            return; // Sendit désactivé : le checkout reste celui de WooCommerce.
        }

        $districts = Sendit_MA_Orders::districts();
        if ( empty( $districts ) ) {
            return; // Pas de districts synchronisés - rien à proposer.
        }

        // L'API attend [ ['value'=>..., 'label'=>...], ... ].
        $options = array();
        foreach ( $districts as $id => $name ) {
            $options[] = array(
                'value' => (string) $id,
                'label' => Sendit_MA_Orders::district_label( $id, $name ),
            );
        }

        $field = array(
            'id'            => 'sendit/district',
            'label'         => __( 'Ville / District de Livraison', 'sendit-ma-integration' ),
            'optionalLabel' => __( 'Ville / District de Livraison', 'sendit-ma-integration' ),
            'placeholder'   => __( 'Sélectionnez votre ville/quartier', 'sendit-ma-integration' ),
            'location'      => 'address',
            'type'          => 'select',
            'required'      => true,
            'options'       => $options,
        );

        // WooCommerce 9.9+ sait n'afficher un champ que sous conditions :
        // adresse au Maroc, panier à expédier (pas un retrait en boutique) et,
        // en mode « Par produit », contenant un produit Sendit. Avant, le
        // champ s'imposait à toutes les adresses, y compris à l'étranger.
        if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9', '>=' ) ) {
            $cart = array(
                'needs_shipping'     => array( 'const' => true ),
                'prefers_collection' => array( 'const' => false ),
            );
            if ( 'per_product' === $strategy ) {
                $marked = $this->marked_product_ids();
                if ( empty( $marked ) ) {
                    return; // Aucun produit Sendit : le champ ne servirait jamais.
                }
                $cart['items'] = array( 'contains' => array( 'enum' => $marked ) );
            }
            $applies = array(
                'type'       => 'object',
                'properties' => array(
                    'cart'     => array(
                        'type'       => 'object',
                        'properties' => $cart,
                        'required'   => array_keys( $cart ),
                    ),
                    'customer' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'address' => array(
                                'type'       => 'object',
                                'properties' => array( 'country' => array( 'const' => 'MA' ) ),
                                'required'   => array( 'country' ),
                            ),
                        ),
                        'required'   => array( 'address' ),
                    ),
                ),
                'required'   => array( 'cart', 'customer' ),
            );
            $field['required'] = $applies;
            $field['hidden']   = array(
                'type' => 'object',
                'not'  => $applies,
            );
        }

        woocommerce_register_additional_checkout_field( $field );
    }

    /**
     * Synchronise la valeur du champ Sendit additionnel avec billing/shipping_city
     * et la méta _sendit_district_id sur l'objet WC (commande ou client).
     *
     * Hook : woocommerce_set_additional_field_value
     *
     * @param string                       $key       Clé du champ (ex. "sendit/district").
     * @param string                       $value     Valeur soumise (ID du district).
     * @param string                       $group     "billing" | "shipping" | "other".
     * @param WC_Order|WC_Customer|object  $wc_object Objet sur lequel écrire.
     */
    public function sync_sendit_district_to_object( $key, $value, $group, $wc_object ) {
        if ( 'sendit/district' !== $key || empty( $value ) ) {
            return;
        }
        if ( ! is_object( $wc_object ) ) {
            return;
        }

        $districts     = Sendit_MA_Orders::districts();
        $district_id   = is_scalar( $value ) ? intval( $value ) : 0;
        $district_name = isset( $districts[ $district_id ] ) ? $districts[ $district_id ] : '';

        if ( '' === $district_name || ! in_array( $group, array( 'billing', 'shipping' ), true ) ) {
            return; // Valeur invalide - on ne corrompt pas l'adresse.
        }

        // Une adresse à l'étranger garde la ville saisie par le client.
        $country_getter = 'get_' . $group . '_country';
        if ( method_exists( $wc_object, $country_getter ) ) {
            $country = (string) $wc_object->$country_getter();
            if ( ! Sendit_MA_Orders::is_morocco( $country ) ) {
                return;
            }
        }

        // Met à jour la ville du groupe correspondant (billing OU shipping).
        // Le district de la commande est retenu à la validation (voir
        // validate_block_checkout), d'après l'adresse où le colis doit aller :
        // la 2.2.5 retenait toujours celui de la facturation.
        $setter = 'set_' . $group . '_city';
        if ( method_exists( $wc_object, $setter ) ) {
            $wc_object->$setter( $district_name );
        }
    }

    /**
     * Pré-remplit le champ Sendit pour les clients qui repassent commande,
     * en lisant la méta _sendit_district_id précédemment enregistrée.
     *
     * Hook : woocommerce_get_default_value_for_sendit/district
     */
    public function get_sendit_district_default_value( $value, $group, $wc_object ) {
        if ( ! empty( $value ) ) {
            return $value;
        }
        if ( ! is_object( $wc_object ) || ! method_exists( $wc_object, 'get_meta' ) ) {
            return $value;
        }
        // Ville déjà connue pour cette adresse, puis district mémorisé par
        // les versions précédentes (qui ne retenaient que la facturation).
        $getter   = 'get_' . $group . '_city';
        $existing = method_exists( $wc_object, $getter ) ? Sendit_MA_Orders::district_from_value( $wc_object->$getter() ) : 0;
        if ( ! $existing && 'billing' === $group ) {
            $existing = (int) $wc_object->get_meta( '_sendit_district_id' );
        }
        return $existing ? (string) $existing : $value;
    }

    /**
     * Force le champ téléphone à « required » au checkout.
     *
     * Sendit rejette toute création de colis sans téléphone :
     *   HTTP 422 — « Le champ téléphone est obligatoire. »
     *
     * Le checkout classique est déjà couvert par override_checkout_city_field(),
     * mais le checkout en blocs lit l'option woocommerce_checkout_phone_field,
     * dont la valeur par défaut est « optional ». Un client pouvait donc
     * finaliser une commande sans téléphone, et le marchand ne le découvrait
     * qu'au moment d'envoyer le colis.
     *
     * Hooks : option_woocommerce_checkout_phone_field
     *         default_option_woocommerce_checkout_phone_field
     *
     * @param string $value Valeur enregistrée ('required'|'optional'|'hidden').
     * @return string
     */
    public function force_phone_field_required( $value ) {
        if ( 'no' === get_option( 'sendit_ma_force_phone_required', 'yes' ) ) {
            return $value;
        }
        // Dans l'administration (éditeur de la page Commande, personnalisateur)
        // et dans l'API des réglages, on rend la valeur réellement enregistrée.
        // Sinon l'éditeur affiche « obligatoire », et le premier enregistrement
        // de la page l'écrit en base : le téléphone restait obligatoire même
        // après la désactivation du plugin.
        if ( is_admin() || $this->is_settings_rest_request() ) {
            return $value;
        }
        // Sendit désactivé, ou panier sans produit Sendit : on ne touche à rien.
        if ( ! $this->sendit_checkout_applies() ) {
            return $value;
        }
        return 'required';
    }

    /**
     * Requête de l'éditeur de blocs (API REST du cœur, dont /wp/v2/settings),
     * par opposition à l'API Store du checkout (/wc/store/).
     */
    private function is_settings_rest_request() {
        $uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '';
        return false !== strpos( $uri, '/wp/v2/' );
    }

    /**
     * Injecte l'ID du district Sendit (depuis le champ additionnel du Block Checkout)
     * dans destination.city de chaque package, pour que Sendit_Shipping_Method puisse
     * calculer le tarif (la méthode utilise destination.city comme clé numérique).
     *
     * Sur le checkout classique, billing_city contient déjà l'ID (option value du
     * select) avant la création de commande, donc cette injection est sans effet.
     * Sur le Block Checkout, billing_city contient un texte libre (ou rien) et l'ID
     * vit dans la méta additionnelle _wc_billing/sendit/district du customer.
     *
     * Hook : woocommerce_cart_shipping_packages
     */
    public function inject_sendit_district_into_packages( $packages ) {
        if ( empty( $packages ) || ! function_exists( 'WC' ) || ! WC()->customer ) {
            return $packages;
        }

        $customer = WC()->customer;

        // Privilégier la clé "shipping" si une adresse de livraison distincte est utilisée,
        // sinon retomber sur "billing".
        $shipping_district = $customer->get_meta( '_wc_shipping/sendit/district' );
        $billing_district  = $customer->get_meta( '_wc_billing/sendit/district' );

        foreach ( $packages as $i => $package ) {
            $current_city = $package['destination']['city'] ?? '';

            // Sendit ne livre qu'au Maroc : une adresse à l'étranger garde sa
            // ville et sa région telles quelles.
            if ( ! Sendit_MA_Orders::is_morocco( $package['destination']['country'] ?? '' ) ) {
                continue;
            }

            // Si destination.city désigne déjà un district (nom choisi au
            // checkout classique, identifiant d'une commande admin), ne rien
            // changer.
            if ( Sendit_MA_Orders::district_from_value( $current_city ) ) {
                continue;
            }

            $district_id = $shipping_district ?: $billing_district;
            if ( $district_id ) {
                $packages[ $i ]['destination']['city'] = (string) intval( $district_id );

                // Sur le Block Checkout, WooCommerce considère une adresse
                // marocaine "incomplète" si state est vide (le Maroc a une
                // liste d'États/régions définie). Cela empêche l'affichage
                // des options de livraison. On force un state non-vide par
                // défaut pour débloquer le calcul des tarifs.
                $current_state = $package['destination']['state'] ?? '';
                if ( '' === $current_state ) {
                    // 'CAS' = Casablanca-Settat (code WC pour le Maroc).
                    // Valeur arbitraire mais valide : on a déjà l'adresse
                    // précise via le district Sendit.
                    $packages[ $i ]['destination']['state'] = 'CAS';
                }
            }
        }

        return $packages;
    }

    /* -------------------------------------------------------------------
     * 6. GESTION DES ACTIONS (ÉTIQUETTES)
     * ------------------------------------------------------------------- */

    public function add_bulk_print_label_action( $bulk_actions ) {
        $bulk_actions['sendit_ma_print_labels'] = __( 'Imprimer les étiquettes Sendit.ma', 'sendit-ma-integration' );
        return $bulk_actions;
    }

    public function handle_bulk_print_label_action( $redirect_to, $action, $order_ids ) {
        if ( $action !== 'sendit_ma_print_labels' ) {
            return $redirect_to;
        }
        // WordPress valide le nonce de l'action groupée avant d'arriver ici,
        // mais pas les droits : sans ce contrôle, un utilisateur sans droit
        // sur les commandes pourrait faire générer des étiquettes et obtenir
        // l'URL des PDF correspondants.
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            return $redirect_to;
        }
        // Nettoyer les anciens paramètres d'autres actions Sendit pour éviter
        // l'affichage simultané d'avis non liés (ex. « 0 envoyées » après un
        // précédent envoi en masse alors que l'utilisateur ne fait qu'imprimer).
        $redirect_to = remove_query_arg(
            array( 'sendit_bulk_sent', 'sendit_bulk_skipped', 'sendit_bulk_errors', 'sendit_bulk_queued',
                   'sendit_bulk_options_updated', 'sendit_bulk_options_synced', 'sendit_bulk_options_errors',
                   'sendit_label_error', 'sendit_label_success', 'sendit_pdf_url' ),
            $redirect_to
        );
        $api_handler = new Sendit_API_Handler();
        $reference_codes = [];
        $other_account   = 0;

        foreach ( $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $reference = $order->get_meta( '_sendit_ma_reference', true );
                if ( ! empty( $reference ) ) {
                    // Un colis d'un ancien compte Sendit ferait échouer tout
                    // le lot : on l'écarte et on le signale.
                    if ( Sendit_MA_Sender::belongs_to_other_account( $order ) ) {
                        $other_account++;
                        continue;
                    }
                    $reference_codes[] = $reference;
                }
            }
        }

        if ( empty( $reference_codes ) && $other_account ) {
            return add_query_arg( 'sendit_label_error', rawurlencode( Sendit_MA_Sender::other_account_error()->get_error_message() ), $redirect_to );
        }

        if ( empty( $reference_codes ) ) {
            // La notice doit voyager dans l'URL : WordPress redirige juste après
            // ce filtre, donc un add_action( 'admin_notices' ) serait perdu.
            return add_query_arg(
                'sendit_label_error',
                rawurlencode( __( 'Impossible d\'imprimer : aucune des commandes sélectionnées n\'a de référence Sendit.ma. Envoyez-les d\'abord à Sendit.', 'sendit-ma-integration' ) ),
                $redirect_to
            );
        }
        $pdf_url = $api_handler->get_labels_pdf_url( $reference_codes );
        if ( is_wp_error( $pdf_url ) ) {
            return add_query_arg(
                'sendit_label_error',
                rawurlencode( __( 'Erreur de l\'API Sendit.ma : ', 'sendit-ma-integration' ) . $pdf_url->get_error_message() ),
                $redirect_to
            );
        }
        
        $redirect_to = add_query_arg( 'sendit_pdf_url', urlencode( $pdf_url ), $redirect_to );
        return $redirect_to;
    }

    public function show_bulk_print_link() {
        if ( function_exists('get_current_screen') ) {
            $screen = get_current_screen();
            if ( $screen && ($screen->id === 'edit-shop_order' || $screen->id === 'woocommerce_page_wc-orders') ) {
                if ( ! empty( $_GET['sendit_pdf_url'] ) ) {
                    // L'URL vient d'un aller-retour de redirection : on la
                    // déslashe et on la valide avant de la rendre cliquable.
                    $pdf_url = esc_url_raw( urldecode( sanitize_text_field( wp_unslash( $_GET['sendit_pdf_url'] ) ) ) );

                    // N'importe qui peut construire ce lien : sans ce contrôle,
                    // un lien piégé envoyé à un administrateur affichait un
                    // bouton « Télécharger les étiquettes » vers un autre site.
                    if ( ! Sendit_API_Handler::is_sendit_url( $pdf_url ) ) {
                        return;
                    }

                    echo '<div class="notice notice-success is-dismissible" style="display:flex; justify-content: space-between; align-items: center;">';
                    echo '  <p style="margin: 0;">' . esc_html__( 'Le PDF des étiquettes a été généré avec succès.', 'sendit-ma-integration' ) . '</p>';
                    echo '  <a href="' . esc_url( $pdf_url ) . '" target="_blank" class="button button-primary" style="margin-left: 15px;">' . esc_html__( 'Télécharger les étiquettes', 'sendit-ma-integration' ) . '</a>';
                    echo '</div>';
                }
            }
        }
    }


    public function add_order_label_column( $columns ) {
        $reordered_columns = [];
        $status_key = isset( $columns['status'] ) ? 'status' : 'order_status';
        foreach ( $columns as $key => $value ) {
            $reordered_columns[$key] = $value;
            if ( $key === $status_key ) {
                $reordered_columns['sendit_ma_label'] = __( 'Étiquette Sendit.ma', 'sendit-ma-integration' );
            }
        }
        if ( !isset($reordered_columns['sendit_ma_label']) ) {
             $reordered_columns['sendit_ma_label'] = __( 'Étiquette Sendit.ma', 'sendit-ma-integration' );
        }
        return $reordered_columns;
    }

    public function populate_order_label_column( $column, $order_id ) {
        if ( $column === 'sendit_ma_label' ) {
            $reference = get_post_meta( $order_id, '_sendit_ma_reference', true );
            if ( ! empty( $reference ) ) {
                $print_url = wp_nonce_url(
                    add_query_arg( array( 'action' => 'sendit_ma_print_single_label', 'order_id' => $order_id ), admin_url( 'admin.php' ) ),
                    'sendit_ma_print_single_' . $order_id
                );
                echo '<a href="' . esc_url( $print_url ) . '" class="button" target="_blank" title="' . esc_attr__( 'Imprimer l\'étiquette', 'sendit-ma-integration' ) . '">' . esc_html__( 'Télécharger', 'sendit-ma-integration' ) . '</a>';
            } else {
                echo '—';
            }
        }
    }

    public function populate_order_label_column_hpos( $column, $order ) {
        
        if ( $column === 'sendit_ma_label' ) {
            $order_id = $order->get_id(); 
            $reference = $order->get_meta( '_sendit_ma_reference', true ); 
            
            if ( ! empty( $reference ) ) {
                $print_url = wp_nonce_url(
                    add_query_arg( array( 'action' => 'sendit_ma_print_single_label', 'order_id' => $order_id ), admin_url( 'admin.php' ) ),
                    'sendit_ma_print_single_' . $order_id
                );
                echo '<a href="' . esc_url( $print_url ) . '" class="button" target="_blank" title="' . esc_attr__( 'Imprimer l\'étiquette', 'sendit-ma-integration' ) . '">' . esc_html__( 'Télécharger', 'sendit-ma-integration' ) . '</a>';
            } else {
                echo '—';
            }
        }
    }

    public function handle_single_print_label_action() {
        $referer = wp_get_referer();
        if ( ! $referer ) {
            $referer = admin_url( 'admin.php?page=wc-orders' );
        }

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            $this->redirect_with_label_error( $referer, __( 'Permission refusée.', 'sendit-ma-integration' ) );
        }
        $order_id = isset( $_GET['order_id'] ) ? intval( $_GET['order_id'] ) : 0;

        if ( ! $order_id || ! check_admin_referer( 'sendit_ma_print_single_' . $order_id ) ) {
            $this->redirect_with_label_error( $referer, __( 'Lien invalide ou expiré.', 'sendit-ma-integration' ) );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
             $this->redirect_with_label_error( $referer, __( 'Commande non trouvée.', 'sendit-ma-integration' ) );
        }
        $reference = $order->get_meta( '_sendit_ma_reference', true );

        if ( empty( $reference ) ) {
            $this->redirect_with_label_error(
                $referer,
                sprintf(
                    /* translators: %s: order number */
                    __( 'La commande #%s n\'a pas encore été envoyée à Sendit.ma. Envoyez-la d\'abord depuis la commande ou via l\'action en masse « Envoyer à Sendit ».', 'sendit-ma-integration' ),
                    $order->get_order_number()
                )
            );
        }
        if ( Sendit_MA_Sender::belongs_to_other_account( $order ) ) {
            $this->redirect_with_label_error( $referer, Sendit_MA_Sender::other_account_error()->get_error_message() );
        }
        $api_handler = new Sendit_API_Handler();
        $pdf_url = $api_handler->get_labels_pdf_url( array( $reference ) );
        if ( is_wp_error( $pdf_url ) ) {
            $this->redirect_with_label_error(
                $referer,
                __( 'Erreur de l\'API Sendit.ma : ', 'sendit-ma-integration' ) . $pdf_url->get_error_message()
            );
        }
        // Le PDF est servi par Sendit, donc hors du domaine de la boutique.
        // wp_safe_redirect() refuserait l'hôte externe : on autorise le seul
        // domaine Sendit, le temps de cette redirection. Une réponse d'API
        // pointant ailleurs est traitée comme une erreur plutot que suivie.
        $pdf_host      = wp_parse_url( $pdf_url, PHP_URL_HOST );
        $expected_host = wp_parse_url( Sendit_API_Handler::API_HOST_URL, PHP_URL_HOST );
        if ( ! $pdf_host || strtolower( $pdf_host ) !== strtolower( $expected_host ) ) {
            $this->redirect_with_label_error(
                $referer,
                __( 'Sendit.ma a renvoyé une adresse de PDF inattendue. Étiquettes non téléchargées.', 'sendit-ma-integration' )
            );
        }
        $allow_pdf_host = static function ( $hosts ) use ( $pdf_host ) {
            $hosts[] = $pdf_host;
            return $hosts;
        };
        add_filter( 'allowed_redirect_hosts', $allow_pdf_host );
        wp_safe_redirect( $pdf_url );
        remove_filter( 'allowed_redirect_hosts', $allow_pdf_host );
        exit;
    }

    /**
     * Redirige vers l'URL fournie en y ajoutant un message d'erreur affiché par show_single_label_error_notice().
     */
    private function redirect_with_label_error( $url, $message ) {
        $url = remove_query_arg( array( 'sendit_label_error', 'sendit_label_success' ), $url );
        wp_safe_redirect( add_query_arg( 'sendit_label_error', rawurlencode( $message ), $url ) );
        exit;
    }

    /**
     * Affiche le message d'erreur passé via ?sendit_label_error=... dans l'admin orders.
     */
    public function show_single_label_error_notice() {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return;
        }
        $screen = get_current_screen();
        if ( ! $screen ) {
            return;
        }

        // Succès (ex. envoi manuel réussi) -> notice verte.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Affichage seul, après redirection ; la valeur est décodée puis assainie.
        if ( ! empty( $_GET['sendit_label_success'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Idem.
            $raw = sanitize_text_field( wp_unslash( $_GET['sendit_label_success'] ) );
            $msg = sanitize_text_field( rawurldecode( $raw ) );
            if ( '' !== $msg ) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Sendit.ma :', 'sendit-ma-integration' ) . '</strong> ' . esc_html( $msg ) . '</p></div>';
            }
        }

        // Erreur -> notice rouge.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Affichage seul, après redirection ; la valeur est décodée puis assainie.
        if ( ! empty( $_GET['sendit_label_error'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Idem.
            $raw = sanitize_text_field( wp_unslash( $_GET['sendit_label_error'] ) );
            $msg = sanitize_text_field( rawurldecode( $raw ) );
            if ( '' !== $msg ) {
                echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__( 'Sendit.ma :', 'sendit-ma-integration' ) . '</strong> ' . esc_html( $msg ) . '</p></div>';
            }
        }
    }

    /* -------------------------------------------------------------------
     * 6.b ACTIONS EN MASSE : OPTIONS DE COLIS (allow_try / allow_open)
     * ------------------------------------------------------------------- */

    /**
     * Ajoute les 4 actions en masse pour modifier les options des colis.
     */
    public function add_bulk_options_actions( $bulk_actions ) {
        $bulk_actions['sendit_ma_allow_try_yes']  = __( 'Sendit : Activer l\'essayage', 'sendit-ma-integration' );
        $bulk_actions['sendit_ma_allow_try_no']   = __( 'Sendit : Désactiver l\'essayage', 'sendit-ma-integration' );
        $bulk_actions['sendit_ma_allow_open_yes'] = __( 'Sendit : Activer l\'ouverture', 'sendit-ma-integration' );
        $bulk_actions['sendit_ma_allow_open_no']  = __( 'Sendit : Désactiver l\'ouverture', 'sendit-ma-integration' );
        return $bulk_actions;
    }

    /**
     * Traite les 4 actions en masse.
     *
     * Met à jour la méta locale puis, si la commande a un code Sendit,
     * pousse la modification vers l'API Sendit (PUT /deliveries/{code}).
     */
    public function handle_bulk_options_actions( $redirect_to, $action, $order_ids ) {
        $map = array(
            'sendit_ma_allow_try_yes'  => array( 'meta' => '_sendit_ma_allow_try_order',  'value' => 'yes', 'flag' => 'try'  ),
            'sendit_ma_allow_try_no'   => array( 'meta' => '_sendit_ma_allow_try_order',  'value' => 'no',  'flag' => 'try'  ),
            'sendit_ma_allow_open_yes' => array( 'meta' => '_sendit_ma_allow_open_order', 'value' => 'yes', 'flag' => 'open' ),
            'sendit_ma_allow_open_no'  => array( 'meta' => '_sendit_ma_allow_open_order', 'value' => 'no',  'flag' => 'open' ),
        );
        if ( ! isset( $map[ $action ] ) ) {
            return $redirect_to;
        }
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            return $redirect_to;
        }

        $config = $map[ $action ];
        $api_handler = new Sendit_API_Handler();

        $updated_local = 0;
        $synced_remote = 0;
        $errors        = array();

        foreach ( (array) $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                continue;
            }

            // Commande pas encore envoyée : l'option sera transmise à la
            // création du colis.
            $sendit_code = $order->get_meta( '_sendit_ma_reference', true );
            if ( empty( $sendit_code ) ) {
                $order->update_meta_data( $config['meta'], $config['value'] );
                $order->save();
                $updated_local++;
                continue;
            }

            // Colis déjà créé : la commande ne change qu'une fois Sendit
            // d'accord. Avant, elle affichait la nouvelle valeur même quand
            // la mise à jour avait échoué chez Sendit.
            if ( Sendit_MA_Sender::belongs_to_other_account( $order ) ) {
                $errors[] = sprintf( '#%s : %s', $order->get_order_number(), Sendit_MA_Sender::other_account_error()->get_error_message() );
                continue;
            }

            $allow_try  = ( $config['flag'] === 'try' )
                ? ( $config['value'] === 'yes' ? 1 : 0 )
                : null;
            $allow_open = ( $config['flag'] === 'open' )
                ? ( $config['value'] === 'yes' ? 1 : 0 )
                : null;

            $result = $api_handler->update_delivery_options( $sendit_code, $allow_try, $allow_open );

            if ( is_wp_error( $result ) ) {
                $errors[] = sprintf( '#%s : %s', $order->get_order_number(), $result->get_error_message() );
                $order->add_order_note( __( '❌ Sendit.ma : échec de la mise à jour en masse : ', 'sendit-ma-integration' ) . $result->get_error_message() );
                $order->save();
            } else {
                $synced_remote++;
                $updated_local++;
                $order->update_meta_data( $config['meta'], $config['value'] );
                $order->add_order_note( sprintf(
                    /* translators: 1: parcel option name, 2: the value it was set to. */
                    __( '✔ Sendit.ma : option mise à jour en masse (%1$s = %2$s).', 'sendit-ma-integration' ),
                    ( $config['flag'] === 'try' ) ? 'allow_try' : 'allow_open',
                    $config['value']
                ) );
                $order->save();
            }
        }

        $redirect_to = add_query_arg( array(
            'sendit_bulk_options_updated' => $updated_local,
            'sendit_bulk_options_synced'  => $synced_remote,
            'sendit_bulk_options_errors'  => count( $errors ),
        ), $redirect_to );

        if ( ! empty( $errors ) ) {
            // Stockage transient court pour afficher les détails sans surcharger l'URL.
            set_transient( 'sendit_bulk_options_errors_' . get_current_user_id(), $errors, 60 );
        }

        return $redirect_to;
    }

    /**
     * Affiche le résultat d'une action en masse "options de colis".
     */
    public function show_bulk_options_notice() {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return;
        }
        $screen = get_current_screen();
        if ( ! $screen || ( $screen->id !== 'edit-shop_order' && $screen->id !== 'woocommerce_page_wc-orders' ) ) {
            return;
        }
        if ( ! isset( $_GET['sendit_bulk_options_updated'] ) ) {
            return;
        }

        $updated = intval( $_GET['sendit_bulk_options_updated'] );
        $synced  = intval( $_GET['sendit_bulk_options_synced'] ?? 0 );
        $errors  = intval( $_GET['sendit_bulk_options_errors'] ?? 0 );

        $class = ( $errors > 0 ) ? 'notice-warning' : 'notice-success';
        echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>';
        echo esc_html( sprintf(
            /* translators: 1: number of orders, 2: number synced to Sendit, 3: number of errors */
            __( 'Sendit.ma : %1$d commande(s) mise(s) à jour, %2$d colis synchronisé(s) avec Sendit, %3$d erreur(s).', 'sendit-ma-integration' ),
            $updated, $synced, $errors
        ) );
        echo '</p>';

        if ( $errors > 0 ) {
            $details = get_transient( 'sendit_bulk_options_errors_' . get_current_user_id() );
            if ( is_array( $details ) && ! empty( $details ) ) {
                echo '<details><summary>' . esc_html__( 'Voir les détails des erreurs', 'sendit-ma-integration' ) . '</summary><ul style="margin-left:20px;list-style:disc;">';
                foreach ( $details as $msg ) {
                    echo '<li>' . esc_html( $msg ) . '</li>';
                }
                echo '</ul></details>';
                delete_transient( 'sendit_bulk_options_errors_' . get_current_user_id() );
            }
        }
        echo '</div>';
    }

    /* -------------------------------------------------------------------
     * 7. BOÎTE D'OPTIONS SUR LA PAGE DE COMMANDE
     * ------------------------------------------------------------------- */

    public function add_sendit_meta_box_classic( $post ) {
        add_meta_box(
            'sendit_ma_order_options',
            __( 'Options de Livraison Sendit.ma', 'sendit-ma-integration' ),
            array( $this, 'render_sendit_options_meta_box_content' ),
            'shop_order', 'side', 'default'
        );
    }

    public function add_sendit_meta_box_hpos( $order ) {
        add_meta_box(
            'sendit_ma_order_options',
            __( 'Options de Livraison Sendit.ma', 'sendit-ma-integration' ),
            array( $this, 'render_sendit_options_meta_box_content' ),
            'woocommerce_page_wc-orders', 'side', 'default'
        );
    }

    public function render_sendit_options_meta_box_content( $post_or_order_object ) {
        $order_id = 0;
        if ( $post_or_order_object instanceof WP_Post ) {
            $order_id = $post_or_order_object->ID;
        } 
        elseif ( $post_or_order_object instanceof WC_Order ) {
            $order_id = $post_or_order_object->get_id();
        }
        if ( ! $order_id ) {
            echo esc_html__( 'Erreur : Impossible de trouver l\'ID de la commande.', 'sendit-ma-integration' );
            return;
        }
        
        $order = wc_get_order($order_id);
        if (!$order) {
             echo esc_html__( 'Erreur : Impossible de charger la commande.', 'sendit-ma-integration' );
            return;
        }

        wp_nonce_field( 'sendit_ma_save_order_options', 'sendit_ma_nonce' );

        // NOUVEAU : Sélecteur de district Sendit modifiable depuis la commande.
        // Il présélectionne le district que l'envoi utilisera réellement,
        // celui de l'adresse de LIVRAISON.
        $all_districts        = Sendit_MA_Orders::districts();
        $current_district_id  = Sendit_MA_Orders::order_district( $order );

        if ( ! empty( $all_districts ) ) {
            echo '<p><label for="sendit_ma_district_id"><strong>' . esc_html__( 'District Sendit :', 'sendit-ma-integration' ) . '</strong></label><br />';
            // Ordre alphabétique sans tenir compte des accents, et liste
            // filtrable : WooCommerce charge déjà selectWoo sur l'écran de
            // commande et l'applique à la classe wc-enhanced-select.
            uasort( $all_districts, static function ( $a, $b ) {
                return strnatcasecmp( remove_accents( (string) $a ), remove_accents( (string) $b ) );
            } );
            echo '<select id="sendit_ma_district_id" name="sendit_ma_district_id" class="wc-enhanced-select" style="width:100%;" data-placeholder="' . esc_attr__( 'Rechercher une ville Sendit…', 'sendit-ma-integration' ) . '" data-allow_clear="true">';
            echo '<option value="">' . esc_html__( '— Aucun —', 'sendit-ma-integration' ) . '</option>';
            foreach ( $all_districts as $id => $name ) {
                printf(
                    '<option value="%1$d" %2$s>%3$s</option>',
                    intval( $id ),
                    selected( $current_district_id, intval( $id ), false ),
                    esc_html( $name )
                );
            }
            echo '</select>';
            echo '<small style="display:block;color:#666;margin-top:4px;">' . esc_html__( 'Modifie le district utilisé par Sendit pour l\'adresse de livraison, et la ville de cette adresse.', 'sendit-ma-integration' ) . '</small>';
            echo '</p>';
        } else {
            echo '<p><em>' . esc_html__( 'Aucun district synchronisé. Synchronisez la liste depuis les réglages Sendit.', 'sendit-ma-integration' ) . '</em></p>';
        }

        // NOUVEAU : Bouton « Envoyer à Sendit » directement depuis la commande.
        $sendit_code_inline = $order->get_meta( '_sendit_ma_reference', true );
        if ( empty( $sendit_code_inline ) ) {
            $state = (string) $order->get_meta( '_sendit_ma_creation_state', true );
            if ( in_array( $state, array( 'sending', 'unknown' ), true ) ) {
                echo '<p style="padding:6px;background:#fcf9e8;border-left:3px solid #dba617;font-size:12px;">' . esc_html__( 'Le dernier envoi est resté sans réponse de Sendit. Le prochain envoi vérifiera d\'abord chez Sendit si le colis existe, pour ne pas le créer deux fois.', 'sendit-ma-integration' ) . '</p>';
            }
            if ( $order->get_meta( '_sendit_ma_job', true ) ) {
                echo '<p style="padding:6px;background:#f0f6fc;border-left:3px solid #2271b1;font-size:12px;">' . esc_html__( 'Envoi à Sendit programmé en arrière-plan.', 'sendit-ma-integration' ) . '</p>';
            }

            $this->render_cod_amount_field( $order );

            $send_url = wp_nonce_url(
                add_query_arg( array( 'action' => 'sendit_ma_send_single', 'order_id' => $order_id ), admin_url( 'admin.php' ) ),
                'sendit_ma_send_single_' . $order_id
            );
            echo '<p><a href="' . esc_url( $send_url ) . '" class="button button-primary" style="width:100%;text-align:center;">' . esc_html__( '🚚 Envoyer à Sendit.ma', 'sendit-ma-integration' ) . '</a></p>';

            // Colis créé depuis l'espace Sendit, ou envoi resté sans réponse :
            // le marchand peut rattacher un colis existant au lieu d'en créer un.
            echo '<details style="margin-bottom:10px;"><summary>' . esc_html__( 'Rattacher un colis existant', 'sendit-ma-integration' ) . '</summary>';
            echo '<p><label for="sendit_ma_attach_code">' . esc_html__( 'Code du colis (vérifié auprès de Sendit) :', 'sendit-ma-integration' ) . '</label><br />';
            echo '<input type="text" id="sendit_ma_attach_code" name="sendit_ma_attach_code" maxlength="64" style="width:100%;" autocomplete="off" /></p>';
            echo '<small style="display:block;color:#666;">' . esc_html__( 'Enregistrez la commande pour rattacher le colis. Sa référence ou son téléphone doit correspondre à cette commande.', 'sendit-ma-integration' ) . '</small>';
            echo '</details>';
        } else {
            echo '<p style="padding:6px;background:#e7f5ea;border-left:3px solid #46b450;"><strong>' . esc_html__( 'Code Sendit :', 'sendit-ma-integration' ) . '</strong> ' . esc_html( $sendit_code_inline ) . '</p>';
            echo '<p><small style="color:#666;">' . esc_html__( 'Commande modifiée avant le ramassage ? Choisissez « Mettre à jour le colis Sendit.ma » dans les actions de la commande, puis enregistrez.', 'sendit-ma-integration' ) . '</small></p>';

            // Le montant reste modifiable après l'envoi : « Mettre à jour le
            // colis » le reprend. Masqué jusqu'à la 2.2.10, un montant corrigé
            // après l'envoi ne pouvait pas être enregistré et la mise à jour
            // renvoyait le total de la commande.
            $this->render_cod_amount_field( $order, true );

            // NOUVEAU : Affichage du dernier statut connu côté Sendit (mis à jour
            // par le webhook). Utile pour voir le suivi sans devoir relire les notes.
            $last_status      = $order->get_meta( '_sendit_ma_last_status', true );
            $last_status_time = $order->get_meta( '_sendit_ma_last_status_time', true );
            if ( ! empty( $last_status ) && class_exists( 'Sendit_MA_Webhook_Handler' ) ) {
                $labels = Sendit_MA_Webhook_Handler::get_sendit_status_labels();
                $human  = isset( $labels[ $last_status ] ) ? $labels[ $last_status ] : $last_status;
                echo '<p style="padding:6px;background:#f0f6fc;border-left:3px solid #2271b1;font-size:12px;">';
                echo '<strong>' . esc_html__( 'Dernier statut Sendit :', 'sendit-ma-integration' ) . '</strong> ';
                echo esc_html( $human ) . ' <code style="font-size:11px;">' . esc_html( $last_status ) . '</code>';
                if ( ! empty( $last_status_time ) ) {
                    echo '<br /><small style="color:#666;">' . esc_html( $last_status_time ) . '</small>';
                }
                echo '</p>';
            }
        }

        $allow_try  = $order->get_meta( '_sendit_ma_allow_try_order',  true );
        $allow_open = $order->get_meta( '_sendit_ma_allow_open_order', true );

        // Le libellé « Par défaut (…) » doit annoncer la valeur réellement
        // envoyée à Sendit. Il était calculé avec un repli « Oui » pour
        // l'essayage, alors que l'envoi retombe sur « Non » : tant que les
        // réglages n'avaient pas été enregistrés, la commande affichait
        // « Par défaut (Oui) » et Sendit recevait « Non ».
        $default_try  = Sendit_API_Handler::resolve_order_flag( null, '', 'sendit_ma_default_allow_try' );
        $default_open = Sendit_API_Handler::resolve_order_flag( null, '', 'sendit_ma_default_allow_open' );

        $default_try_label  = $default_try  ? __( 'Oui', 'sendit-ma-integration' ) : __( 'Non', 'sendit-ma-integration' );
        $default_open_label = $default_open ? __( 'Oui', 'sendit-ma-integration' ) : __( 'Non', 'sendit-ma-integration' );

        echo '<p>' . esc_html__( 'Surchargez ici les options par défaut définies dans les réglages Sendit.ma.', 'sendit-ma-integration' ) . '</p>';

        echo '<p><label for="sendit_ma_allow_try_order"><strong>' . esc_html__( 'Autoriser l\'essayage :', 'sendit-ma-integration' ) . '</strong></label><br />';
        echo '<select id="sendit_ma_allow_try_order" name="sendit_ma_allow_try_order" style="width:100%;">';
        /* translators: %s is the default value configured in the plugin settings. */
        echo '<option value=""    ' . selected( $allow_try, '',    false ) . '>' . sprintf( esc_html__( 'Par défaut (%s)', 'sendit-ma-integration' ), esc_html( $default_try_label ) ) . '</option>';
        echo '<option value="yes" ' . selected( $allow_try, 'yes', false ) . '>' . esc_html__( 'Oui', 'sendit-ma-integration' ) . '</option>';
        echo '<option value="no"  ' . selected( $allow_try, 'no',  false ) . '>' . esc_html__( 'Non', 'sendit-ma-integration' ) . '</option>';
        echo '</select></p>';

        echo '<p><label for="sendit_ma_allow_open_order"><strong>' . esc_html__( 'Autoriser l\'ouverture :', 'sendit-ma-integration' ) . '</strong></label><br />';
        echo '<select id="sendit_ma_allow_open_order" name="sendit_ma_allow_open_order" style="width:100%;">';
        /* translators: %s is the default value configured in the plugin settings. */
        echo '<option value=""    ' . selected( $allow_open, '',    false ) . '>' . sprintf( esc_html__( 'Par défaut (%s)', 'sendit-ma-integration' ), esc_html( $default_open_label ) ) . '</option>';
        echo '<option value="yes" ' . selected( $allow_open, 'yes', false ) . '>' . esc_html__( 'Oui', 'sendit-ma-integration' ) . '</option>';
        echo '<option value="no"  ' . selected( $allow_open, 'no',  false ) . '>' . esc_html__( 'Non', 'sendit-ma-integration' ) . '</option>';
        echo '</select></p>';

        $sendit_code = $order->get_meta( '_sendit_ma_reference', true );
        if ( ! empty( $sendit_code ) ) {
            echo '<p><label><input type="checkbox" name="sendit_ma_sync_options_now" value="1" /> ' . esc_html__( 'Synchroniser ces options avec Sendit après enregistrement', 'sendit-ma-integration' ) . '</label></p>';
        }
    }

    /**
     * Montant à encaisser : calculé, ou saisi à la main (acompte, paiement
     * partiel, virement déjà reçu, commande en devise étrangère…).
     *
     * @param WC_Order $order
     * @param bool     $sent Le colis existe déjà : la saisie servira à « Mettre à jour le colis ».
     */
    private function render_cod_amount_field( $order, $sent = false ) {
        $override = $order->get_meta( '_sendit_ma_cod_amount', true );
        $computed = is_numeric( $override ) ? null : Sendit_MA_Orders::collection_amount( $order );
        if ( null === $computed ) {
            $why = __( 'saisi à la main', 'sendit-ma-integration' );
        } elseif ( Sendit_MA_Orders::is_prepaid( $order ) ) {
            $why = __( 'commande déjà payée en ligne', 'sendit-ma-integration' );
        } elseif ( (float) $order->get_total_refunded() > 0 ) {
            $why = __( 'total moins les remboursements', 'sendit-ma-integration' );
        } else {
            $why = __( 'total de la commande', 'sendit-ma-integration' );
        }
        echo '<p><label for="sendit_ma_cod_amount"><strong>' . esc_html__( 'Montant à encaisser (MAD) :', 'sendit-ma-integration' ) . '</strong></label><br />';
        printf(
            '<input type="number" min="0" step="0.01" id="sendit_ma_cod_amount" name="sendit_ma_cod_amount" value="%1$s" placeholder="%2$s" style="width:100%%;" />',
            esc_attr( is_numeric( $override ) ? wc_format_decimal( $override, 2 ) : '' ),
            esc_attr( wc_format_decimal( (float) $computed, 2 ) )
        );
        /* translators: %s: where the amount comes from, e.g. "total de la commande". */
        $help = sprintf( __( 'Vide = automatique (%s).', 'sendit-ma-integration' ), $why );
        if ( $sent ) {
            $help .= ' ' . __( 'Repris par « Mettre à jour le colis Sendit.ma ».', 'sendit-ma-integration' );
        }
        echo '<small style="display:block;color:#666;margin-top:4px;">' . esc_html( $help ) . '</small></p>';
    }

    public function save_sendit_options_meta_box( $order_id ) {
        if ( ! isset( $_POST['sendit_ma_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sendit_ma_nonce'] ) ), 'sendit_ma_save_order_options' ) ) {
            return;
        }
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( ! current_user_can( 'edit_shop_order', $order_id ) ) {
             return;
        }
        $order = wc_get_order( $order_id );
        if (!$order) {
            return;
        }

        $changed = false;

        // NOUVEAU : Sauvegarde du district modifiable.
        if ( isset( $_POST['sendit_ma_district_id'] ) ) {
            $new_district_id = intval( $_POST['sendit_ma_district_id'] );
            $all_districts   = Sendit_MA_Orders::districts();
            if ( $new_district_id > 0 && isset( $all_districts[ $new_district_id ] ) ) {
                // N'enregistrer que si le marchand a réellement changé le
                // district : le sélecteur est soumis à chaque mise à jour de
                // la commande, et figer ici le district calculé empêcherait
                // une correction ultérieure de l'adresse de le mettre à jour.
                if ( $new_district_id !== Sendit_MA_Orders::order_district( $order ) ) {
                    $order->update_meta_data( '_sendit_district_id', $new_district_id );
                    $order->update_meta_data( '_sendit_ma_district_group', 'admin' );
                    // Aligne la ville de l'adresse où le colis doit aller.
                    $setter = 'set_' . Sendit_MA_Orders::destination( $order )['group'] . '_city';
                    $order->$setter( $all_districts[ $new_district_id ] );
                    $changed = true;
                }
            } elseif ( $new_district_id === 0 ) {
                $order->delete_meta_data( '_sendit_district_id' );
                $order->delete_meta_data( '_sendit_ma_district_group' );
                $changed = true;
            }
        }

        // Montant à encaisser saisi à la main (vide = calcul automatique).
        if ( isset( $_POST['sendit_ma_cod_amount'] ) ) {
            $amount = sanitize_text_field( wp_unslash( $_POST['sendit_ma_cod_amount'] ) );
            $amount = str_replace( ',', '.', trim( $amount ) );
            if ( '' === $amount ) {
                $order->delete_meta_data( '_sendit_ma_cod_amount' );
            } elseif ( is_numeric( $amount ) && (float) $amount >= 0 ) {
                $order->update_meta_data( '_sendit_ma_cod_amount', wc_format_decimal( $amount, 2 ) );
            }
            $changed = true;
        }

        if ( isset( $_POST['sendit_ma_allow_try_order'] ) ) {
            $value = sanitize_text_field( wp_unslash( $_POST['sendit_ma_allow_try_order'] ) );
            if ( ! in_array( $value, array( '', 'yes', 'no' ), true ) ) {
                $value = '';
            }
            $order->update_meta_data( '_sendit_ma_allow_try_order', $value );
            $changed = true;
        }
        if ( isset( $_POST['sendit_ma_allow_open_order'] ) ) {
            $value = sanitize_text_field( wp_unslash( $_POST['sendit_ma_allow_open_order'] ) );
            if ( ! in_array( $value, array( '', 'yes', 'no' ), true ) ) {
                $value = '';
            }
            $order->update_meta_data( '_sendit_ma_allow_open_order', $value );
            $changed = true;
        }

        if ( $changed ) {
            $order->save();
        }

        // Rattachement d'un colis existant, saisi par son code.
        $attach_code = isset( $_POST['sendit_ma_attach_code'] ) ? sanitize_text_field( wp_unslash( $_POST['sendit_ma_attach_code'] ) ) : '';
        if ( '' !== $attach_code && empty( $order->get_meta( '_sendit_ma_reference', true ) ) ) {
            $attached = Sendit_MA_Sender::attach_existing( $order, $attach_code );
            if ( is_wp_error( $attached ) && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
                WC_Admin_Meta_Boxes::add_error( __( 'Sendit.ma :', 'sendit-ma-integration' ) . ' ' . $attached->get_error_message() );
            }
            $order = wc_get_order( $order_id );
        }

        // Synchronisation optionnelle vers Sendit pour les colis déjà créés.
        if ( $changed && ! empty( $_POST['sendit_ma_sync_options_now'] ) ) {
            $sendit_code = $order->get_meta( '_sendit_ma_reference', true );
            if ( ! empty( $sendit_code ) ) {
                $allow_try  = Sendit_API_Handler::resolve_order_flag( $order, '_sendit_ma_allow_try_order',  'sendit_ma_default_allow_try' );
                $allow_open = Sendit_API_Handler::resolve_order_flag( $order, '_sendit_ma_allow_open_order', 'sendit_ma_default_allow_open' );

                $api_handler = new Sendit_API_Handler();
                $result = Sendit_MA_Sender::belongs_to_other_account( $order )
                    ? Sendit_MA_Sender::other_account_error()
                    : $api_handler->update_delivery_options( $sendit_code, $allow_try, $allow_open );

                if ( is_wp_error( $result ) ) {
                    $order->add_order_note( __( '❌ Sendit.ma : échec de la mise à jour des options du colis : ', 'sendit-ma-integration' ) . $result->get_error_message() );
                } else {
                    $order->add_order_note( sprintf(
                        /* translators: 1: whether the customer may try the item on, 2: whether the customer may open the parcel. */
                        __( '✔ Sendit.ma : options du colis mises à jour (essayage=%1$s, ouverture=%2$s).', 'sendit-ma-integration' ),
                        $allow_try  ? __( 'Oui', 'sendit-ma-integration' ) : __( 'Non', 'sendit-ma-integration' ),
                        $allow_open ? __( 'Oui', 'sendit-ma-integration' ) : __( 'Non', 'sendit-ma-integration' )
                    ) );
                }
                $order->save();
            }
        }
    }

    /* -------------------------------------------------------------------
     * 8. FILTRE DE MÉTHODE DE LIVRAISON
     * ------------------------------------------------------------------- */
    
    /**
     * Filtre les tarifs de livraison pour n'afficher que "Sendit" ou "Autres".
     *
     * Quand Sendit s'applique au panier, les autres transporteurs payants
     * sont masqués (sauf si les réglages demandent de les garder), mais plus
     * la livraison gratuite ni le retrait en boutique. La 2.2.5 ne laissait
     * que le tarif Sendit : impossible d'offrir la livraison, même au-delà du
     * seuil configuré dans WooCommerce. Quand la livraison gratuite est
     * disponible, c'est elle qui remplace le tarif Sendit payant ; la commande
     * est quand même livrée par Sendit.
     *
     * Une livraison hors du Maroc n'est jamais filtrée : Sendit n'y livre pas,
     * et la 2.2.5 y supprimait toutes les méthodes, si bien qu'un client à
     * l'étranger n'avait plus aucune option de livraison.
     */
    public function hide_other_shipping_methods( $rates, $package ) {
        if ( ! is_array( $rates ) ) {
            return $rates;
        }
        $country = $package['destination']['country'] ?? '';

        // 1. Vérifier si le panier nécessite les frais Sendit.ma
        // (Cette fonction vérifie maintenant la stratégie globale)
        if ( ! Sendit_MA_Orders::is_morocco( $country ) || ! $this->cart_requires_sendit_fee( $package ) ) {
            // NON, garder TOUS les tarifs SAUF Sendit
            foreach ( $rates as $rate_id => $rate ) {
                if ( 'sendit_ma_shipping' === $rate->get_method_id() ) {
                    unset( $rates[ $rate_id ] );
                }
            }
            return $rates;
        }

        $has_free   = false;
        foreach ( $rates as $rate ) {
            if ( 'free_shipping' === $rate->get_method_id() ) {
                $has_free = true;
                break;
            }
        }
        $show_other = 'show' === get_option( 'sendit_ma_other_methods', 'hide' );

        $kept = array();
        foreach ( $rates as $rate_id => $rate ) {
            $method = $rate->get_method_id();
            if ( 'sendit_ma_shipping' === $method ) {
                if ( ! $has_free ) {
                    $kept[ $rate_id ] = $rate;
                }
            } elseif ( 'free_shipping' === $method || in_array( $method, Sendit_MA_Orders::PICKUP_METHODS, true ) || $show_other ) {
                $kept[ $rate_id ] = $rate;
            }
        }
        return $kept;
    }

    /* -------------------------------------------------------------------
     * 9. NOUVEAU : ACTION EN MASSE — ENVOYER À SENDIT
     * ------------------------------------------------------------------- */

    /**
     * Ajoute l'action « Sendit : Envoyer à Sendit » au menu d'actions en masse.
     */
    public function add_bulk_send_to_sendit_action( $bulk_actions ) {
        $bulk_actions['sendit_ma_send_to_sendit'] = __( 'Sendit : Envoyer à Sendit', 'sendit-ma-integration' );
        return $bulk_actions;
    }

    /**
     * Traite l'envoi en masse vers l'API Sendit.
     *
     * Pour chaque commande :
     *  - skip si elle a déjà un _sendit_ma_reference (anti-doublon),
     *  - sinon appelle create_sendit_delivery_for_order() qui crée le colis et
     *    enregistre la référence + une note de commande.
     */
    public function handle_bulk_send_to_sendit_action( $redirect_to, $action, $order_ids ) {
        if ( $action !== 'sendit_ma_send_to_sendit' ) {
            return $redirect_to;
        }
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            return $redirect_to;
        }
        // Nettoyage des anciens paramètres d'autres actions Sendit.
        $redirect_to = remove_query_arg(
            array( 'sendit_pdf_url', 'sendit_label_error', 'sendit_label_success',
                   'sendit_bulk_options_updated', 'sendit_bulk_options_synced', 'sendit_bulk_options_errors' ),
            $redirect_to
        );

        $sent    = 0;
        $skipped = 0;
        $queued  = 0;
        $errors  = array();
        $started = microtime( true );

        foreach ( (array) $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                continue;
            }

            // Skip si déjà envoyée.
            if ( ! empty( $order->get_meta( '_sendit_ma_reference', true ) ) ) {
                $skipped++;
                continue;
            }

            // Une sélection de plusieurs dizaines de commandes dépassait le
            // temps d'exécution PHP de la plupart des hébergeurs (30 s) :
            // la requête était coupée au milieu, en laissant des envois sans
            // réponse. Passé 20 s, le reste est confié à la file de tâches.
            if ( microtime( true ) - $started > 20 && Sendit_MA_Jobs::queue( $order->get_id(), 'bulk' ) ) {
                $queued++;
                continue;
            }

            $result = $this->create_sendit_delivery_for_order( $order, 'bulk' );
            if ( is_wp_error( $result ) ) {
                if ( 'sendit_already_sent' === $result->get_error_code() ) {
                    $skipped++;
                    continue;
                }
                $errors[] = sprintf( '#%s : %s', $order->get_order_number(), $result->get_error_message() );
            } else {
                $sent++;
            }
        }

        $redirect_to = add_query_arg( array(
            'sendit_bulk_sent'    => $sent,
            'sendit_bulk_skipped' => $skipped,
            'sendit_bulk_errors'  => count( $errors ),
            'sendit_bulk_queued'  => $queued,
        ), $redirect_to );

        if ( ! empty( $errors ) ) {
            set_transient( 'sendit_bulk_send_errors_' . get_current_user_id(), $errors, 60 );
        }
        return $redirect_to;
    }

    /**
     * Affiche le résultat de l'action « Envoyer à Sendit » en masse.
     */
    public function show_bulk_send_notice() {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return;
        }
        $screen = get_current_screen();
        if ( ! $screen || ( $screen->id !== 'edit-shop_order' && $screen->id !== 'woocommerce_page_wc-orders' ) ) {
            return;
        }
        if ( ! isset( $_GET['sendit_bulk_sent'] ) ) {
            return;
        }
        $sent    = intval( $_GET['sendit_bulk_sent'] );
        $skipped = intval( $_GET['sendit_bulk_skipped'] ?? 0 );
        $errors  = intval( $_GET['sendit_bulk_errors'] ?? 0 );

        $class = ( $errors > 0 ) ? 'notice-warning' : 'notice-success';
        echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>';
        echo esc_html( sprintf(
            /* translators: 1: sent, 2: skipped, 3: errors */
            __( 'Sendit.ma : %1$d commande(s) envoyée(s), %2$d ignorée(s) (déjà envoyée(s)), %3$d erreur(s).', 'sendit-ma-integration' ),
            $sent, $skipped, $errors
        ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Compteur affiché après la redirection de l'action groupée, réduit à un entier.
        $queued = intval( $_GET['sendit_bulk_queued'] ?? 0 );
        if ( $queued > 0 ) {
            echo ' ' . esc_html( sprintf(
                /* translators: %d: number of orders sent in the background. */
                __( '%d autre(s) commande(s) partent en arrière-plan dans quelques instants (voir les notes de commande).', 'sendit-ma-integration' ),
                $queued
            ) );
        }
        echo '</p>';

        if ( $errors > 0 ) {
            $details = get_transient( 'sendit_bulk_send_errors_' . get_current_user_id() );
            if ( is_array( $details ) && ! empty( $details ) ) {
                echo '<details><summary>' . esc_html__( 'Voir les détails des erreurs', 'sendit-ma-integration' ) . '</summary><ul style="margin-left:20px;list-style:disc;">';
                foreach ( $details as $msg ) {
                    echo '<li>' . esc_html( $msg ) . '</li>';
                }
                echo '</ul></details>';
                delete_transient( 'sendit_bulk_send_errors_' . get_current_user_id() );
            }
        }
        echo '</div>';
    }

    /* -------------------------------------------------------------------
     * 11. NOUVEAU : ENVOI MANUEL D'UNE COMMANDE DEPUIS LA PAGE DE COMMANDE
     * ------------------------------------------------------------------- */

    /**
     * Handler du lien "Envoyer à Sendit" affiché dans la metabox de la commande.
     *
     * Hook : admin_action_sendit_ma_send_single (ajouté ci-dessous via add_action).
     */
    public function handle_single_send_to_sendit_action() {
        $referer = wp_get_referer();
        if ( ! $referer ) {
            $referer = admin_url( 'admin.php?page=wc-orders' );
        }
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_safe_redirect( add_query_arg( 'sendit_label_error', rawurlencode( __( 'Permission refusée.', 'sendit-ma-integration' ) ), $referer ) );
            exit;
        }
        $order_id = isset( $_GET['order_id'] ) ? intval( $_GET['order_id'] ) : 0;
        if ( ! $order_id || ! check_admin_referer( 'sendit_ma_send_single_' . $order_id ) ) {
            wp_safe_redirect( add_query_arg( 'sendit_label_error', rawurlencode( __( 'Lien invalide ou expiré.', 'sendit-ma-integration' ) ), $referer ) );
            exit;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_safe_redirect( add_query_arg( 'sendit_label_error', rawurlencode( __( 'Commande non trouvée.', 'sendit-ma-integration' ) ), $referer ) );
            exit;
        }
        if ( ! empty( $order->get_meta( '_sendit_ma_reference', true ) ) ) {
            wp_safe_redirect( add_query_arg( 'sendit_label_error', rawurlencode( __( 'Cette commande a déjà été envoyée à Sendit.', 'sendit-ma-integration' ) ), $referer ) );
            exit;
        }

        $result = $this->create_sendit_delivery_for_order( $order, 'manual' );
        if ( is_wp_error( $result ) ) {
            wp_safe_redirect( add_query_arg( 'sendit_label_error', rawurlencode( $result->get_error_message() ), $referer ) );
            exit;
        }

        wp_safe_redirect( add_query_arg( 'sendit_label_success', rawurlencode( sprintf(
            /* translators: %s: sendit code */
            __( 'Commande envoyée à Sendit avec succès (code : %s).', 'sendit-ma-integration' ),
            $result
        ) ), $referer ) );
        exit;
    }

} // Fin de la classe