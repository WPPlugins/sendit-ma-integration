<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Classe Sendit_MA_Orders
 *
 * Règles communes à tout ce qui expédie une commande : quelle adresse,
 * quel district, quel téléphone, quel montant encaisser, et si la commande
 * relève vraiment de Sendit. Avant la 2.2.6, chacune de ces décisions était
 * prise à un endroit différent, et presque toujours à partir de l'adresse de
 * FACTURATION : un client qui faisait livrer ailleurs voyait son colis partir
 * vers l'adresse du payeur.
 */
class Sendit_MA_Orders {

    /**
     * Durée de vie d'un verrou, en secondes. Couvre largement un appel API
     * (15 s de délai maximum) ; un verrou plus vieux est considéré comme
     * abandonné par un processus interrompu et peut être repris.
     */
    const LOCK_TTL = 120;

    /**
     * Méthodes de retrait en boutique : la commande ne part jamais chez Sendit.
     */
    const PICKUP_METHODS = array( 'local_pickup', 'pickup_location' );

    /* -------------------------------------------------------------------
     * CLÉS API
     * ------------------------------------------------------------------- */

    /**
     * Clés API en vigueur.
     *
     * Les constantes SENDIT_MA_PUBLIC_KEY et SENDIT_MA_SECRET_KEY, définies
     * dans wp-config.php, priment sur les réglages : une boutique peut ainsi
     * garder ses clés hors de la base de données (et donc hors des
     * sauvegardes et des exports SQL).
     *
     * @return array{public_key: string, secret_key: string}
     */
    public static function keys() {
        $public = defined( 'SENDIT_MA_PUBLIC_KEY' ) ? (string) SENDIT_MA_PUBLIC_KEY : (string) get_option( 'sendit_public_key', '' );
        $secret = defined( 'SENDIT_MA_SECRET_KEY' ) ? (string) SENDIT_MA_SECRET_KEY : (string) get_option( 'sendit_secret_key', '' );
        return array(
            'public_key' => trim( $public ),
            'secret_key' => trim( $secret ),
        );
    }

    /**
     * Empreinte du compte Sendit connecté (jamais les clés elles-mêmes).
     *
     * Enregistrée sur chaque commande expédiée : si le marchand change de
     * compte, on sait quels colis appartiennent à l'ancien.
     *
     * @param array|null $keys Clés à utiliser, ou null pour les clés en vigueur.
     * @return string Chaîne vide si les clés sont incomplètes.
     */
    public static function account_fingerprint( $keys = null ) {
        $keys = is_array( $keys ) ? $keys : self::keys();
        if ( empty( $keys['public_key'] ) || empty( $keys['secret_key'] ) ) {
            return '';
        }
        return hash( 'sha256', $keys['public_key'] . '|' . $keys['secret_key'] );
    }

    /* -------------------------------------------------------------------
     * DISTRICTS
     * ------------------------------------------------------------------- */

    /**
     * @return array<int, string> id => nom du district.
     */
    public static function districts() {
        $list = get_option( 'sendit_ma_all_districts_list', array() );
        return is_array( $list ) ? $list : array();
    }

    /**
     * La boutique s'affiche-t-elle en arabe (ar, ary, arq…) ?
     */
    public static function arabic_store() {
        $locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
        return 0 === strpos( (string) $locale, 'ar' );
    }

    /**
     * Libellé d'un district dans la liste du checkout.
     *
     * Sur une boutique en arabe : le nom arabe fourni par Sendit, suivi du
     * nom latin entre parenthèses (le client peut chercher dans les deux
     * écritures, et l'adresse reste lisible par le livreur). Sinon, le nom
     * Sendit tel quel. La valeur enregistrée, elle, ne change pas.
     */
    public static function district_label( $id, $name ) {
        if ( ! self::arabic_store() ) {
            return (string) $name;
        }
        static $arabic = null;
        if ( null === $arabic ) {
            $arabic = get_option( 'sendit_ma_districts_arabic_list', array() );
            $arabic = is_array( $arabic ) ? $arabic : array();
        }
        return isset( $arabic[ $id ] ) && '' !== $arabic[ $id ] ? $arabic[ $id ] . ' (' . $name . ')' : (string) $name;
    }

    /**
     * Forme comparable d'un nom de ville.
     *
     * Les accents sont repliés et non supprimés : « Sabaâ Aïyoun » et
     * « Sabaa Aiyoun » doivent se rejoindre. Le tatweel arabe (U+0640), qui
     * rembourre certains noms côté Sendit, est retiré.
     */
    public static function fold( $value ) {
        $value = str_replace( "\u{0640}", '', (string) $value );
        $value = strtolower( remove_accents( $value ) );
        $value = preg_replace( '/["\'`\x{2019}]/u', '', $value );
        $value = preg_replace( '/\s+/u', ' ', $value );
        return trim( (string) $value );
    }

    /**
     * Résout un district à partir d'un identifiant ou d'un nom de ville.
     *
     * Refuse de deviner. La 2.2.5 retenait la première correspondance
     * partielle : « Azrou » partait vers Azrou « Région d'Agadir » plutôt que
     * vers Azrou « Région de Fès-Meknès », à 500 km de là. Une ville ambiguë
     * renvoie maintenant 0, et le marchand choisit le district sur la
     * commande.
     *
     * Seule exception : un nom de ville nu qui couvre plusieurs quartiers au
     * même tarif (« Casablanca » → « Casablanca - Maarif », …). Sendit route
     * alors le colis sur l'adresse, n'importe lequel de ces districts convient,
     * et on prend le plus petit identifiant pour rester déterministe.
     *
     * @param mixed $value Identifiant numérique ou nom.
     * @return int Identifiant du district, 0 si introuvable ou ambigu.
     */
    public static function district_from_value( $value ) {
        if ( ! is_scalar( $value ) ) {
            return 0;
        }
        $value = trim( (string) $value );
        if ( '' === $value ) {
            return 0;
        }
        $districts = self::districts();
        if ( ctype_digit( $value ) ) {
            return isset( $districts[ (int) $value ] ) ? (int) $value : 0;
        }
        foreach ( $districts as $id => $name ) {
            if ( $name === $value ) {
                return (int) $id;
            }
        }

        $needle   = self::fold( $value );
        $exact    = array();
        $quarters = array();
        foreach ( $districts as $id => $name ) {
            $folded = self::fold( $name );
            if ( $folded === $needle ) {
                $exact[] = (int) $id;
            } elseif ( 0 === strpos( $folded, $needle . ' - ' ) ) {
                $quarters[] = (int) $id;
            }
        }
        if ( 1 === count( $exact ) ) {
            return $exact[0];
        }
        if ( empty( $exact ) && ! empty( $quarters ) ) {
            $prices = get_option( 'sendit_ma_districts_prices_list', array() );
            $seen   = array();
            foreach ( $quarters as $id ) {
                $seen[ (string) ( $prices[ $id ] ?? '' ) ] = true;
            }
            if ( 1 === count( $seen ) ) {
                sort( $quarters );
                return $quarters[0];
            }
        }
        return 0;
    }

    /**
     * District de la commande, pour l'adresse où le colis doit réellement
     * aller.
     *
     * Ordre de priorité : le district choisi sur la commande ou au checkout
     * pour cette adresse, puis le champ « Ville / District » du checkout en
     * blocs, puis le nom de la ville.
     */
    public static function order_district( $order ) {
        $destination = self::destination( $order );
        $districts   = self::districts();

        $saved       = (int) $order->get_meta( '_sendit_district_id', true );
        $saved_group = (string) $order->get_meta( '_sendit_ma_district_group', true );
        if ( $saved && isset( $districts[ $saved ] ) ) {
            if ( 'admin' === $saved_group || $saved_group === $destination['group'] ) {
                return $saved;
            }
            // Commande antérieure à la 2.2.6 : l'identifiant enregistré venait
            // toujours de la ville de facturation. Il ne vaut pour la livraison
            // que si les deux adresses sont dans la même ville.
            if ( '' === $saved_group
                && ( 'billing' === $destination['group']
                    || self::fold( $order->get_shipping_city() ) === self::fold( $order->get_billing_city() ) ) ) {
                return $saved;
            }
        }

        $field = $order->get_meta( '_wc_' . $destination['group'] . '/sendit/district', true );
        if ( is_scalar( $field ) && isset( $districts[ (int) $field ] ) ) {
            return (int) $field;
        }

        return self::district_from_value( $destination['city'] );
    }

    /* -------------------------------------------------------------------
     * DESTINATAIRE
     * ------------------------------------------------------------------- */

    /**
     * Adresse à laquelle le colis doit être livré.
     *
     * L'adresse de livraison quand la commande en a une, celle de facturation
     * sinon (commande saisie dans l'admin, boutique « livrer uniquement à
     * l'adresse de facturation »). Le téléphone de livraison n'existe pas sur
     * tous les checkouts : à défaut, celui de facturation est utilisé.
     *
     * @return array{group: string, name: string, phone: string, address_1: string, address_2: string, city: string, country: string}
     */
    public static function destination( $order ) {
        $billing = $order->get_address( 'billing' );
        $group   = $order->has_shipping_address() ? 'shipping' : 'billing';
        $address = 'shipping' === $group ? $order->get_address( 'shipping' ) : $billing;

        $name = trim( ( $address['first_name'] ?? '' ) . ' ' . ( $address['last_name'] ?? '' ) );
        if ( '' === $name ) {
            $name = trim( ( $billing['first_name'] ?? '' ) . ' ' . ( $billing['last_name'] ?? '' ) );
        }
        $phone = (string) ( $address['phone'] ?? '' );
        if ( '' === self::phone( $phone ) && '' !== (string) ( $billing['phone'] ?? '' ) ) {
            $phone = (string) $billing['phone'];
        }
        $country = (string) ( $address['country'] ?? '' );
        if ( '' === $country ) {
            $country = (string) ( $billing['country'] ?? '' );
        }

        return array(
            'group'     => $group,
            'name'      => $name,
            'phone'     => $phone,
            'address_1' => trim( (string) ( $address['address_1'] ?? '' ) ),
            'address_2' => trim( (string) ( $address['address_2'] ?? '' ) ),
            'city'      => trim( (string) ( $address['city'] ?? '' ) ),
            'country'   => $country,
        );
    }

    /**
     * L'adresse est-elle au Maroc ?
     *
     * Un pays vide compte pour le Maroc : les checkouts qui retirent le champ
     * pays (Checkout Field Editor, formulaires COD…) enregistrent la commande
     * sans pays. Seul un pays étranger explicite est exclu.
     */
    public static function is_morocco( $country ) {
        return in_array( strtoupper( trim( (string) $country ) ), array( '', 'MA' ), true );
    }

    /**
     * Numéro marocain normalisé au format attendu par Sendit (0XXXXXXXXX).
     *
     * @return string Chaîne vide si le numéro n'est pas un numéro marocain.
     */
    public static function phone( $value ) {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $digits = preg_replace( '/\D+/', '', (string) $value );
        if ( 0 === strpos( $digits, '00212' ) ) {
            $digits = substr( $digits, 2 );
        }
        if ( 12 === strlen( $digits ) && 0 === strpos( $digits, '212' ) ) {
            $digits = '0' . substr( $digits, 3 );
        } elseif ( 13 === strlen( $digits ) && 0 === strpos( $digits, '2120' ) ) {
            $digits = substr( $digits, 3 ); // « +212 0612… » : le 0 a été gardé.
        } elseif ( 9 === strlen( $digits ) && preg_match( '/^[5-7]/', $digits ) ) {
            $digits = '0' . $digits;
        }
        return preg_match( '/^0[5-7][0-9]{8}$/', $digits ) ? $digits : '';
    }

    /* -------------------------------------------------------------------
     * MONTANT À ENCAISSER
     * ------------------------------------------------------------------- */

    /**
     * La commande a-t-elle déjà été payée en ligne ?
     *
     * Volontairement prudent : en cas de doute, la commande est considérée
     * comme à encaisser. Encaisser à tort se voit tout de suite (le client
     * refuse de payer deux fois) ; ne pas encaisser une commande en paiement
     * à la livraison est une perte silencieuse. Il faut donc un moyen de
     * paiement renseigné, qui ne ressemble pas à un paiement à la livraison,
     * ET une commande marquée payée par WooCommerce.
     */
    public static function is_prepaid( $order ) {
        $method   = (string) $order->get_payment_method();
        $prepaid  = '' !== $method
            && ! self::looks_like_cash_on_delivery( $method . ' ' . $order->get_payment_method_title() )
            && $order->is_paid();
        return (bool) apply_filters( 'sendit_ma_order_is_prepaid', $prepaid, $order );
    }

    private static function looks_like_cash_on_delivery( $label ) {
        $label = self::fold( $label );
        return (bool) preg_match( '/(^|[^a-z])cod([^a-z]|$)|cash|livraison|delivery|reception|عند الاستلام|عند التسليم/u', $label );
    }

    /**
     * Montant que Sendit doit encaisser à la livraison.
     *
     * Un montant saisi sur la commande prime. Sinon : rien pour une commande
     * payée en ligne, et le total moins les remboursements pour les autres.
     * La 2.2.5 envoyait toujours le total, si bien qu'un client ayant payé
     * par carte se voyait réclamer la somme une seconde fois.
     *
     * @return float
     */
    public static function collection_amount( $order ) {
        $override = $order->get_meta( '_sendit_ma_cod_amount', true );
        if ( is_numeric( $override ) ) {
            $amount = max( 0, (float) $override );
        } elseif ( self::is_prepaid( $order ) ) {
            $amount = 0.0;
        } else {
            $amount = max( 0, (float) $order->get_total() - (float) $order->get_total_refunded() );
        }
        return (float) apply_filters( 'sendit_ma_collection_amount', round( $amount, 2 ), $order );
    }

    /* -------------------------------------------------------------------
     * LA COMMANDE RELÈVE-T-ELLE DE SENDIT ?
     * ------------------------------------------------------------------- */

    /**
     * Au moins un article physique reste à livrer (hors lignes remboursées).
     */
    public static function has_physical_items( $order ) {
        foreach ( $order->get_items() as $item_id => $item ) {
            $quantity = (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $item_id );
            if ( $quantity <= 0 ) {
                continue;
            }
            $product = $item->get_product();
            if ( ! $product || $product->needs_shipping() ) {
                return true; // Produit supprimé depuis : on ne peut pas exclure qu'il soit physique.
            }
        }
        return false;
    }

    /**
     * La stratégie choisie dans les réglages couvre-t-elle ces produits ?
     *
     * @param int[] $product_ids Identifiants de produits (parents ou variations).
     */
    public static function strategy_covers( $product_ids ) {
        $strategy = get_option( 'sendit_shipping_strategy', 'per_product' );
        if ( 'force_all' === $strategy ) {
            return true;
        }
        if ( 'disable_all' === $strategy ) {
            return false;
        }
        foreach ( $product_ids as $product_id ) {
            $parent = wp_get_post_parent_id( $product_id );
            $id     = $parent ? $parent : $product_id;
            if ( 'yes' === get_post_meta( $id, '_sendit_ma_calculate_shipping_fee', true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Méthodes de livraison dont les commandes partent chez Sendit.
     *
     * La livraison gratuite de WooCommerce en fait partie : c'est le marchand
     * qui offre les frais, Sendit livre quand même.
     */
    public static function sendit_method_ids() {
        return (array) apply_filters( 'sendit_ma_auto_shipping_methods', array( 'sendit_ma_shipping', 'free_shipping' ) );
    }

    /**
     * @return string[] method_id des lignes d'expédition de la commande.
     */
    public static function order_method_ids( $order ) {
        $ids = array();
        foreach ( $order->get_shipping_methods() as $method ) {
            $ids[] = (string) $method->get_method_id();
        }
        return $ids;
    }

    /**
     * Peut-on envoyer cette commande à Sendit à la main ?
     *
     * Le marchand décide : on ne bloque que ce que Sendit ne peut de toute
     * façon pas livrer.
     *
     * @return true|WP_Error
     */
    public static function can_send( $order ) {
        if ( ! self::has_physical_items( $order ) ) {
            return new WP_Error( 'sendit_nothing_to_ship', __( 'Cette commande ne contient aucun produit à expédier.', 'sendit-ma-integration' ) );
        }
        $destination = self::destination( $order );
        if ( ! self::is_morocco( $destination['country'] ) ) {
            return new WP_Error( 'sendit_not_morocco', __( 'Sendit ne livre qu\'au Maroc : l\'adresse de livraison de cette commande est à l\'étranger.', 'sendit-ma-integration' ) );
        }
        return true;
    }

    /**
     * L'envoi AUTOMATIQUE doit-il concerner cette commande ?
     *
     * Plus strict que l'envoi manuel : la 2.2.5 envoyait toute commande qui
     * atteignait le statut choisi, y compris les retraits en boutique, les
     * commandes 100 % virtuelles et les livraisons à l'étranger.
     */
    public static function auto_send_applies( $order ) {
        if ( true !== self::can_send( $order ) ) {
            return false;
        }
        $methods = self::order_method_ids( $order );
        if ( array_intersect( $methods, self::PICKUP_METHODS ) ) {
            return false;
        }
        // Une commande sans ligne d'expédition (saisie dans l'admin) suit la
        // stratégie ; une commande livrée par un autre transporteur, non.
        if ( $methods && ! array_intersect( $methods, self::sendit_method_ids() ) ) {
            return false;
        }
        $product_ids = array();
        foreach ( $order->get_items() as $item ) {
            $product_ids[] = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
        }
        return self::strategy_covers( $product_ids );
    }

    /* -------------------------------------------------------------------
     * VERROUS
     * ------------------------------------------------------------------- */

    /**
     * Prend un verrou exclusif, ou échoue tout de suite s'il est tenu.
     *
     * Deux clics rapides, un envoi en masse qui croise un envoi automatique,
     * ou un webhook qui arrive pendant une création : avant la 2.2.6, rien
     * n'empêchait deux requêtes de créer chacune un colis pour la même
     * commande. INSERT IGNORE sur la clé unique option_name est atomique côté
     * MySQL : une seule requête peut gagner.
     *
     * @param string $name Nom logique du verrou (ex. « order-42 »).
     * @param int    $ttl  Durée de vie en secondes.
     * @return array|false Jeton à rendre à unlock(), ou false si déjà pris.
     */
    public static function lock( $name, $ttl = self::LOCK_TTL ) {
        global $wpdb;
        $key   = 'sendit_ma_lock_' . md5( (string) $name );
        $value = wp_generate_password( 20, false, false ) . '|' . ( time() + max( 10, (int) $ttl ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Écriture atomique volontaire : l'API Options ne sait pas « insérer seulement si absent ».
        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $key,
            $value
        ) );
        if ( 1 !== (int) $inserted ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lecture du verrou sans passer par le cache d'options.
            $current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
            $parts   = explode( '|', (string) $current );
            $expires = isset( $parts[1] ) ? (int) $parts[1] : 0;
            if ( null === $current || $expires > time() ) {
                return false;
            }
            // Verrou abandonné : on le reprend, mais seulement s'il n'a pas
            // été repris entre-temps par une autre requête.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remplacement conditionnel atomique.
            $taken = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $value,
                $key,
                $current
            ) );
            if ( 1 !== (int) $taken ) {
                return false;
            }
        }
        return array( $key, $value );
    }

    public static function unlock( $lock ) {
        if ( ! is_array( $lock ) || 2 !== count( $lock ) ) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Libère uniquement le verrou que l'on détient.
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            $lock[0],
            $lock[1]
        ) );
    }

    /**
     * Relit la commande depuis la base, sans la copie en mémoire d'une
     * requête concurrente.
     */
    public static function fresh_order( $order_id ) {
        if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
            try {
                wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
            } catch ( \Throwable $e ) {
                // Cache absent ou désactivé : la relecture se fait de toute façon.
            }
        }
        clean_post_cache( $order_id );
        return wc_get_order( $order_id );
    }
}
