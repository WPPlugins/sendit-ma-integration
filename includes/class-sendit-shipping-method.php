<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Classe de Méthode de Livraison Sendit.ma
 */
class Sendit_Shipping_Method extends WC_Shipping_Method {

    /**
     * Constructeur
     */
    public function __construct( $instance_id = 0 ) {
        $this->id                 = 'sendit_ma_shipping';
        $this->instance_id        = absint( $instance_id );
        $this->method_title       = __( 'Sendit.ma Shipping', 'sendit-ma-integration' );
        $this->method_description = __( 'Calcule les frais de livraison dynamiquement en fonction du district Sendit.ma.', 'sendit-ma-integration' );
        $this->supports           = array(
            'shipping-zones',
            'instance-settings',
            'instance-settings-modal',
        );

        // Initialiser les champs de formulaire
        $this->init_form_fields();

        // Initialiser les réglages
        $this->init_settings();
        
        // Définir les propriétés
        $this->title = $this->get_option( 'title', __( 'Livraison', 'sendit-ma-integration' ) ); // C'est le titre que le client verra

        // Sauvegarder les réglages
        add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
    }

    /**
     * Définit les champs de réglages de l'instance (ex: dans la zone de livraison)
     */
    public function init_form_fields() {
        $this->instance_form_fields = array(
            'title' => array(
                'title'       => __( 'Titre de la méthode', 'sendit-ma-integration' ),
                'type'        => 'text',
                'description' => __( 'C\'est le titre que le client verra au checkout.', 'sendit-ma-integration' ),
                'default'     => __( 'Livraison', 'sendit-ma-integration' ),
                'desc_tip'    => true,
            ),
            // Livraison offerte par le marchand, toujours assurée par Sendit :
            // la commande reste une commande Sendit (envoi automatique,
            // étiquettes, suivi), seul le client ne paie pas les frais.
            'free_min_amount' => array(
                'title'       => __( 'Livraison offerte à partir de (MAD)', 'sendit-ma-integration' ),
                'type'        => 'price',
                'description' => __( 'Montant du panier à partir duquel la livraison Sendit est gratuite pour le client. Laissez vide pour toujours facturer le tarif Sendit.', 'sendit-ma-integration' ),
                'default'     => '',
                'placeholder' => '',
                'desc_tip'    => true,
            ),
            'free_title' => array(
                'title'       => __( 'Titre quand la livraison est offerte', 'sendit-ma-integration' ),
                'type'        => 'text',
                'default'     => __( 'Livraison gratuite', 'sendit-ma-integration' ),
                'desc_tip'    => true,
                'description' => __( 'C\'est le titre que le client verra au checkout.', 'sendit-ma-integration' ),
            ),
        );
    }

    /**
     * Vérifie si le panier contient un produit nécessitant les frais Sendit.
     * (Logique mise à jour avec stratégie globale)
     */
    private function cart_requires_sendit_fee( $package ) {
        
        // 1. Vérifier la stratégie globale (NOUVEAU)
        $strategy = get_option( 'sendit_shipping_strategy', 'per_product' );

        if ( 'force_all' === $strategy ) {
            return true; // Sendit est forcé pour tous, on affiche le tarif.
        }

        if ( 'disable_all' === $strategy ) {
            return false; // Sendit est désactivé globalement.
        }

        // 2. Logique par produit (Legacy)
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
     * Fonction principale de calcul des frais.
     */
    public function calculate_shipping( $package = array() ) {
        
        // 1. Vérifier si le panier nécessite les frais Sendit.ma
        if ( ! $this->cart_requires_sendit_fee( $package ) ) {
            return;
        }

        // Sendit ne livre qu'au Maroc.
        if ( ! Sendit_MA_Orders::is_morocco( $package['destination']['country'] ?? '' ) ) {
            return;
        }

        // 2. Obtenir le district sélectionné : son nom (checkout classique,
        // depuis la 2.2.6) ou son identifiant (checkout en blocs, commandes
        // et adresses enregistrées par les versions précédentes).
        $district_id = Sendit_MA_Orders::district_from_value( $package['destination']['city'] ?? '' );

        if ( empty( $district_id ) ) {
            return;
        }

        // 3. Obtenir le prix.
        //
        // IMPORTANT : si le district n'est pas dans la liste des tarifs, on ne
        // propose AUCUN tarif. Auparavant un district inconnu retombait sur 0,
        // ce qui affichait « Livraison : 0 MAD » — donc une livraison gratuite
        // involontaire, puisque hide_other_shipping_methods() masque par
        // ailleurs toutes les autres méthodes. Cas réels : un district retiré
        // côté Sendit, une adresse client enregistrée avec un ancien ID, ou une
        // liste de villes pas encore synchronisée.
        //
        // isset() (et non empty()) : un district réellement à 0 MAD reste valide.
        $prices_list = get_option( 'sendit_ma_districts_prices_list', array() );
        if ( ! isset( $prices_list[ $district_id ] ) ) {
            return;
        }
        $fee   = $prices_list[ $district_id ];
        $label = $this->title;

        // Livraison offerte au-delà d'un montant de panier (TTC, remises
        // déduites, frais de livraison exclus).
        $threshold = $this->get_option( 'free_min_amount', '' );
        if ( '' !== $threshold && is_numeric( $threshold ) && (float) $threshold >= 0 ) {
            $total = 0.0;
            foreach ( (array) ( $package['contents'] ?? array() ) as $item ) {
                $total += (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 );
            }
            if ( $total >= (float) $threshold ) {
                $fee   = 0;
                $label = $this->get_option( 'free_title', __( 'Livraison gratuite', 'sendit-ma-integration' ) );
            }
        }

        // 4. Ajouter le tarif
        $this->add_rate( array(
            'id'    => $this->get_rate_id(),
            'label' => $label,
            'cost'  => $fee,
        ) );
    }
}