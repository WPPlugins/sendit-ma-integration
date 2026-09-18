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
        add_filter( 'woocommerce_order_actions', array( $this, 'add_order_action' ) );
        add_action( 'woocommerce_order_action_sendit_ma_create_delivery', array( $this, 'process_order_action' ) );

        // 2.b NOUVEAU : Envoi automatique à Sendit lors d'un changement de statut
        // (compatible app mobile WooCommerce / REST API / changements manuels).
        add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_auto_send_to_sendit' ), 20, 4 );

        // 3. Options sur la page produit (CONSERVÉ)
        add_action( 'woocommerce_product_options_general_product_data', array( $this, 'product_custom_fields' ) );
        add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_custom_fields' ) );
        
        // 4. Champs du checkout (CONSERVÉ - checkout classique [woocommerce_checkout])
        add_filter( 'woocommerce_checkout_fields', array( $this, 'override_checkout_city_field' ) );
        add_action( 'woocommerce_checkout_create_order', array( $this, 'save_checkout_district_field' ), 10, 2 );

        // 4.b NOUVEAU : Compatibilité Block Checkout (WooCommerce 8.9+)
        // Enregistre un champ « ville Sendit » dans le bloc d'adresse via l'API officielle
        // woocommerce_register_additional_checkout_field, et synchronise sa valeur avec
        // billing_city + _sendit_district_id pour que le reste du plugin fonctionne sans
        // modification (frais de livraison, create_delivery, étiquettes, webhooks).
        add_action( 'woocommerce_init', array( $this, 'register_sendit_district_block_field' ) );
        add_action( 'woocommerce_set_additional_field_value', array( $this, 'sync_sendit_district_to_object' ), 10, 4 );
        add_filter( 'woocommerce_get_default_value_for_sendit/district', array( $this, 'get_sendit_district_default_value' ), 10, 3 );
        add_filter( 'woocommerce_default_address_fields', array( $this, 'make_city_optional_for_blocks' ), 20 );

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
        add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_sendit_options_meta_box' ), 10, 1 );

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


    /* -------------------------------------------------------------------
     * 2. ACTIONS MANUELLES SUR LA COMMANDE
     * ------------------------------------------------------------------- */
     
    public function add_order_action( $actions ) {
        $actions['sendit_ma_create_delivery'] = __( 'Envoyer à Sendit.ma', 'sendit-ma-integration' );
        return $actions;
    }

    public function process_order_action( $order ) {
        $this->create_sendit_delivery_for_order( $order, 'manual' );
    }

    /**
     * NOUVEAU : Déclenche la création du colis Sendit lorsque la commande passe
     * à un statut configuré dans les réglages. Anti-doublon par méta.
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

        // Garde-fou supplémentaire pour éviter les double-déclenchements concurrents.
        $lock_key = '_sendit_ma_auto_send_lock';
        if ( $order->get_meta( $lock_key, true ) === '1' ) {
            return;
        }
        $order->update_meta_data( $lock_key, '1' );
        $order->save();

        $this->create_sendit_delivery_for_order( $order, 'auto' );

        // Libérer le verrou (la méta de référence sert d'anti-doublon pérenne).
        $order = wc_get_order( $order->get_id() );
        if ( $order ) {
            $order->delete_meta_data( $lock_key );
            $order->save();
        }
    }

    /**
     * NOUVEAU : Logique partagée de création d'un colis Sendit (manuel ou auto).
     */
    private function create_sendit_delivery_for_order( $order, $context = 'manual' ) {
        if ( ! $order instanceof WC_Order ) {
            return new WP_Error( 'invalid_order', __( 'Commande invalide.', 'sendit-ma-integration' ) );
        }
        $order_id = $order->get_id();
        $api_handler = new Sendit_API_Handler();
        $result = $api_handler->create_delivery( $order );
        $order_to_save = wc_get_order( $order_id );
        if ( ! $order_to_save ) {
            return new WP_Error( 'order_reload_failed', __( 'Impossible de recharger la commande.', 'sendit-ma-integration' ) );
        }

        $prefix = ( $context === 'auto' )
            ? __( '[Auto] ', 'sendit-ma-integration' )
            : ( ( $context === 'bulk' ) ? __( '[En masse] ', 'sendit-ma-integration' ) : '' );

        if ( is_wp_error( $result ) ) {
            $order_to_save->add_order_note( $prefix . __( '❌ Échec de l\'API Sendit.ma : ', 'sendit-ma-integration' ) . $result->get_error_message() );
            $order_to_save->save();
            return $result;
        }

        $sendit_code = $result['code'] ?? 'N/A';
        $order_to_save->add_order_note( $prefix . sprintf(
            /* translators: %s is the Sendit parcel tracking code. */
            __( '✔ Succès de l\'API Sendit.ma. Livraison créée avec le code Sendit: %s.', 'sendit-ma-integration' ),
            esc_html( $sendit_code )
        ) );
        $order_to_save->update_meta_data( '_sendit_ma_reference', $sendit_code );
        $order_to_save->save();
        return $sendit_code;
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
    }


    /* -------------------------------------------------------------------
     * 4. MODIFICATION DU CHECKOUT
     * ------------------------------------------------------------------- */

    public function override_checkout_city_field( $fields ) {
        $districts = get_option( 'sendit_ma_all_districts_list', [] );
        if ( ! empty( $districts ) ) {
            $options = [ '' => __( '--- Sélectionnez votre ville/quartier ---', 'sendit-ma-integration' ) ] + $districts;
            $fields['billing']['billing_city'] = array(
                'label'       => __( 'Ville / District de Livraison', 'sendit-ma-integration' ),
                'placeholder' => __( 'Recherchez ou sélectionnez un district...', 'sendit-ma-integration' ),
                'required'    => true,
                'class'       => array( 'form-row-wide', 'address-field', 'wc-enhanced-select' ),
                // input_class cible le <select> lui-même ; 'class' ne s'applique
                // qu'au <p> qui l'entoure. C'est cette classe que notre JS
                // utilise pour reconnaître le champ à rendre recherchable.
                'input_class' => array( 'sendit-district-select' ),
                'clear'       => true,
                'type'        => 'select',
                'options'     => $options,
                'priority'    => 80,
            );
        }
        if (isset($fields['billing']['billing_address_1'])) {
            $fields['billing']['billing_address_1']['label'] = __( 'Adresse', 'sendit-ma-integration' );
            $fields['billing']['billing_address_1']['placeholder'] = __( 'Votre adresse de livraison', 'sendit-ma-integration' );
        }
        if (isset($fields['billing']['billing_phone'])) {
            $fields['billing']['billing_phone']['required'] = true;
        }
        unset($fields['billing']['billing_company']);
        unset($fields['billing']['billing_state']);
        unset($fields['billing']['billing_address_2']);
        unset($fields['billing']['billing_postcode']);
        return $fields;
    }

    public function save_checkout_district_field( $order, $data ) {
        $district_id = ( is_array( $data ) && isset( $data['billing_city'] ) ) ? $data['billing_city'] : '';
        if ( ! empty( $district_id ) ) {
            $districts = get_option( 'sendit_ma_all_districts_list', [] );
            $district_name = $districts[ $district_id ] ?? 'N/A';
            $order->update_meta_data( '_sendit_district_id', $district_id );
            $order->set_billing_city( $district_name );
        }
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
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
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

        $districts = get_option( 'sendit_ma_all_districts_list', array() );
        if ( empty( $districts ) ) {
            return; // Pas de districts synchronisés - rien à proposer.
        }

        // L'API attend [ ['value'=>..., 'label'=>...], ... ].
        $options = array();
        foreach ( $districts as $id => $name ) {
            $options[] = array(
                'value' => (string) $id,
                'label' => (string) $name,
            );
        }

        woocommerce_register_additional_checkout_field( array(
            'id'            => 'sendit/district',
            'label'         => __( 'Ville / District de Livraison', 'sendit-ma-integration' ),
            'optionalLabel' => __( 'Ville / District de Livraison', 'sendit-ma-integration' ),
            'placeholder'   => __( 'Sélectionnez votre ville/quartier', 'sendit-ma-integration' ),
            'location'      => 'address',
            'type'          => 'select',
            'required'      => true,
            'options'       => $options,
        ) );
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

        $districts     = get_option( 'sendit_ma_all_districts_list', array() );
        $district_id   = intval( $value );
        $district_name = isset( $districts[ $district_id ] ) ? $districts[ $district_id ] : '';

        if ( '' === $district_name ) {
            return; // Valeur invalide - on ne corrompt pas l'adresse.
        }

        // Met à jour la ville du groupe correspondant (billing OU shipping).
        if ( 'billing' === $group && method_exists( $wc_object, 'set_billing_city' ) ) {
            $wc_object->set_billing_city( $district_name );
        } elseif ( 'shipping' === $group && method_exists( $wc_object, 'set_shipping_city' ) ) {
            $wc_object->set_shipping_city( $district_name );
        }

        // _sendit_district_id reflète la destination de livraison.
        // Le plugin utilise historiquement billing_city comme adresse de livraison,
        // donc on enregistre la méta lorsque le groupe 'billing' est synchronisé.
        if ( 'billing' === $group && method_exists( $wc_object, 'update_meta_data' ) ) {
            $wc_object->update_meta_data( '_sendit_district_id', $district_id );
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
        $existing = $wc_object->get_meta( '_sendit_district_id' );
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
        // Si Sendit est désactivé globalement, ne pas imposer le téléphone :
        // la boutique n'expédie alors pas via Sendit.
        if ( 'disable_all' === get_option( 'sendit_shipping_strategy', 'per_product' ) ) {
            return $value;
        }
        return 'required';
    }

    /**
     * Rend le champ « Ville » natif optionnel sur le Block Checkout, puisque la
     * vraie ville est désormais fournie par notre champ additionnel Sendit. On
     * masque aussi visuellement le champ via CSS (voir assets/css/sendit-checkout.css).
     *
     * Important : on ne touche pas à city sur le checkout CLASSIQUE car
     * override_checkout_city_field() le remplace déjà par le select Sendit.
     *
     * Hook : woocommerce_default_address_fields
     */
    public function make_city_optional_for_blocks( $fields ) {
        // On ne peut pas distinguer ici block vs classique de manière fiable, mais
        // sur le classique le champ est de toute façon remplacé par notre select
        // (donc 'required' n'a pas d'impact). On rend simplement city optionnel.
        if ( isset( $fields['city'] ) ) {
            $fields['city']['required'] = false;
        }
        if ( isset( $fields['postcode'] ) ) {
            $fields['postcode']['required'] = false;
        }
        // Le Maroc a une liste d'États/régions définie par WooCommerce, et le
        // Block Checkout refuse d'afficher les options de livraison tant que
        // l'adresse n'est pas considérée "complète" (state inclus). Comme notre
        // champ Sendit (district) remplace conceptuellement la ville/région,
        // on rend state optionnel pour débloquer le calcul des frais.
        if ( isset( $fields['state'] ) ) {
            $fields['state']['required'] = false;
        }
        return $fields;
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

            // Si destination.city est déjà un ID numérique valide (checkout classique
            // ou commande admin), ne rien changer.
            if ( is_numeric( $current_city ) && intval( $current_city ) > 0 ) {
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
            array( 'sendit_bulk_sent', 'sendit_bulk_skipped', 'sendit_bulk_errors',
                   'sendit_bulk_options_updated', 'sendit_bulk_options_synced', 'sendit_bulk_options_errors',
                   'sendit_label_error', 'sendit_label_success', 'sendit_pdf_url' ),
            $redirect_to
        );
        $api_handler = new Sendit_API_Handler();
        $reference_codes = [];

        foreach ( $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $reference = $order->get_meta( '_sendit_ma_reference', true );
                if ( ! empty( $reference ) ) {
                    $reference_codes[] = $reference;
                }
            }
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
                    $pdf_url = esc_url( urldecode( sanitize_text_field( wp_unslash( $_GET['sendit_pdf_url'] ) ) ) );
                    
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

            $order->update_meta_data( $config['meta'], $config['value'] );
            $order->save();
            $updated_local++;

            $sendit_code = $order->get_meta( '_sendit_ma_reference', true );
            if ( empty( $sendit_code ) ) {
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
        $all_districts        = get_option( 'sendit_ma_all_districts_list', array() );
        $current_district_id  = (int) $order->get_meta( '_sendit_district_id', true );
        if ( ! $current_district_id ) {
            // Fallback : si billing_city est numérique, on l'utilise.
            $billing_city = (string) $order->get_billing_city();
            if ( is_numeric( $billing_city ) ) {
                $current_district_id = intval( $billing_city );
            }
        }

        if ( ! empty( $all_districts ) ) {
            echo '<p><label for="sendit_ma_district_id"><strong>' . esc_html__( 'District Sendit :', 'sendit-ma-integration' ) . '</strong></label><br />';
            echo '<select id="sendit_ma_district_id" name="sendit_ma_district_id" style="width:100%;">';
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
            echo '<small style="display:block;color:#666;margin-top:4px;">' . esc_html__( 'Modifie le district utilisé par Sendit. Mettra aussi à jour la ville de facturation.', 'sendit-ma-integration' ) . '</small>';
            echo '</p>';
        } else {
            echo '<p><em>' . esc_html__( 'Aucun district synchronisé. Synchronisez la liste depuis les réglages Sendit.', 'sendit-ma-integration' ) . '</em></p>';
        }

        // NOUVEAU : Bouton « Envoyer à Sendit » directement depuis la commande.
        $sendit_code_inline = $order->get_meta( '_sendit_ma_reference', true );
        if ( empty( $sendit_code_inline ) ) {
            $send_url = wp_nonce_url(
                add_query_arg( array( 'action' => 'sendit_ma_send_single', 'order_id' => $order_id ), admin_url( 'admin.php' ) ),
                'sendit_ma_send_single_' . $order_id
            );
            echo '<p><a href="' . esc_url( $send_url ) . '" class="button button-primary" style="width:100%;text-align:center;">' . esc_html__( '🚚 Envoyer à Sendit.ma', 'sendit-ma-integration' ) . '</a></p>';
        } else {
            echo '<p style="padding:6px;background:#e7f5ea;border-left:3px solid #46b450;"><strong>' . esc_html__( 'Code Sendit :', 'sendit-ma-integration' ) . '</strong> ' . esc_html( $sendit_code_inline ) . '</p>';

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

        $default_try  = get_option( 'sendit_ma_default_allow_try',  'yes' );
        $default_open = get_option( 'sendit_ma_default_allow_open', 'yes' );

        $default_try_label  = ( $default_try  === 'yes' ) ? __( 'Oui', 'sendit-ma-integration' ) : __( 'Non', 'sendit-ma-integration' );
        $default_open_label = ( $default_open === 'yes' ) ? __( 'Oui', 'sendit-ma-integration' ) : __( 'Non', 'sendit-ma-integration' );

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
            $all_districts   = get_option( 'sendit_ma_all_districts_list', array() );
            if ( $new_district_id > 0 && isset( $all_districts[ $new_district_id ] ) ) {
                $order->update_meta_data( '_sendit_district_id', $new_district_id );
                // Aligne aussi billing_city pour rester cohérent avec le reste du plugin.
                $order->set_billing_city( $all_districts[ $new_district_id ] );
                $changed = true;
            } elseif ( $new_district_id === 0 ) {
                $order->delete_meta_data( '_sendit_district_id' );
                $changed = true;
            }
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

        // Synchronisation optionnelle vers Sendit pour les colis déjà créés.
        if ( $changed && ! empty( $_POST['sendit_ma_sync_options_now'] ) ) {
            $sendit_code = $order->get_meta( '_sendit_ma_reference', true );
            if ( ! empty( $sendit_code ) ) {
                $allow_try  = Sendit_API_Handler::resolve_order_flag( $order, '_sendit_ma_allow_try_order',  'sendit_ma_default_allow_try' );
                $allow_open = Sendit_API_Handler::resolve_order_flag( $order, '_sendit_ma_allow_open_order', 'sendit_ma_default_allow_open' );

                $api_handler = new Sendit_API_Handler();
                $result = $api_handler->update_delivery_options( $sendit_code, $allow_try, $allow_open );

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
     */
    public function hide_other_shipping_methods( $rates, $package ) {
        
        // 1. Vérifier si le panier nécessite les frais Sendit.ma
        // (Cette fonction vérifie maintenant la stratégie globale)
        if ( $this->cart_requires_sendit_fee( $package ) ) {
            
            // OUI, garder UNIQUEMENT le tarif Sendit
            $sendit_rate = null;
            foreach ( $rates as $rate_id => $rate ) {
                if ( 'sendit_ma_shipping' === $rate->get_method_id() ) {
                    $sendit_rate = $rate;
                    break;
                }
            }
            // Retourner un tableau avec seulement le tarif Sendit
            return ( $sendit_rate ) ? array( $sendit_rate->get_id() => $sendit_rate ) : array();

        } else {
            
            // NON, garder TOUS les tarifs SAUF Sendit
            foreach ( $rates as $rate_id => $rate ) {
                if ( 'sendit_ma_shipping' === $rate->get_method_id() ) {
                    unset( $rates[ $rate_id ] );
                }
            }
            return $rates;
        }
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
        $errors  = array();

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

            $result = $this->create_sendit_delivery_for_order( $order, 'bulk' );
            if ( is_wp_error( $result ) ) {
                $errors[] = sprintf( '#%s : %s', $order->get_order_number(), $result->get_error_message() );
            } else {
                $sent++;
            }
        }

        $redirect_to = add_query_arg( array(
            'sendit_bulk_sent'    => $sent,
            'sendit_bulk_skipped' => $skipped,
            'sendit_bulk_errors'  => count( $errors ),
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