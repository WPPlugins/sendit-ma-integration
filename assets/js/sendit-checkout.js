/**
 * Sendit.ma — rend le champ « Ville / District » recherchable au checkout.
 *
 * Chargé sur la page Checkout (bloc ET shortcode). Les libellés traduits
 * arrivent via wp_localize_script dans l'objet global senditCheckout, ce qui
 * évite d'interpoler des chaînes traduites directement dans du JavaScript
 * (une apostrophe dans une traduction cassait le script auparavant).
 */
( function () {
	'use strict';

	var L = window.senditCheckout || {};
	var SELECTORS = [
		'#billing-sendit-district',
		'#shipping-sendit-district',
		'select[name*="sendit/district"]',
		'#billing_city.sendit-district-select',
		'#shipping_city.sendit-district-select'
	];

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function hasSelect2() {
		return typeof window.jQuery !== 'undefined' &&
			typeof window.jQuery.fn.select2 === 'function';
	}

	/**
	 * Force React (Block Checkout) à enregistrer une valeur posée par Select2.
	 *
	 * Select2 écrit dans sel.value directement ; le composant contrôlé de
	 * WC Blocks n'écoute que les événements issus du setter natif. Sans ce
	 * passage par le setter du prototype, le panier ne recalcule jamais les
	 * frais de livraison.
	 */
	function notifyReact( sel ) {
		var setter = Object.getOwnPropertyDescriptor(
			window.HTMLSelectElement.prototype, 'value'
		).set;
		setter.call( sel, sel.value );
		sel.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		sel.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	/**
	 * Select2 est-il réellement attaché ET son habillage encore dans la page ?
	 *
	 * On ne peut pas se contenter d'un drapeau posé sur le <select> : React
	 * (WC Blocks) reconstruit le contenu de la ligne d'adresse à chaque
	 * changement d'adresse et détruit alors l'habillage injecté par Select2,
	 * tout en conservant le <select> d'origine — donc aussi notre drapeau.
	 * Le champ redevenait une liste brute de plusieurs centaines de villes,
	 * définitivement, puisque le drapeau interdisait toute réinitialisation.
	 */
	function isLive( sel ) {
		var inst = window.jQuery( sel ).data( 'select2' );
		if ( ! inst ) {
			return false;
		}
		var container = inst.$container && inst.$container[ 0 ];
		return !! ( container && document.body.contains( container ) );
	}

	function enhance( sel ) {
		if ( ! sel ) {
			return;
		}
		// Sans districts synchronisés, WooCommerce laisse un <input> texte à la
		// place du <select> : lire .options.length y lèverait une erreur et
		// interromprait tout le script.
		if ( sel.tagName !== 'SELECT' ) {
			return;
		}
		// WC Blocks remplit le <select> de façon asynchrone.
		if ( sel.options.length <= 1 ) {
			return;
		}
		if ( ! hasSelect2() ) {
			return;
		}
		if ( isLive( sel ) ) {
			return; // déjà opérationnel, rien à faire
		}
		// Habillage détruit par un rerender : on repart proprement.
		if ( window.jQuery( sel ).data( 'select2' ) ) {
			try {
				window.jQuery( sel ).select2( 'destroy' );
			} catch ( e ) {}
		}
		sel.dataset.senditS2Init = '1';

		// Checkout classique : le champ garde la largeur, le libellé et
		// l'apparence que WooCommerce et le thème donnent aux autres champs
		// (comme la liste des pays). Seul le checkout en blocs a besoin de
		// notre habillage.
		var classic = sel.classList.contains( 'sendit-district-select' );

		var row = classic ? null : sel.closest(
			'.wc-block-components-select-input, ' +
			'[id$="-sendit-district_field"], ' +
			'#billing_city_field, ' +
			'.wc-block-components-form-row, ' +
			'p.form-row'
		);
		if ( row ) {
			row.classList.add( 'sendit-district-row' );
			// Si React a remonté le <select>, retirer un ancien wrapper orphelin.
			Array.prototype.forEach.call(
				row.querySelectorAll( '.select2-container' ),
				function ( c ) { c.remove(); }
			);
		}

		// WC Blocks utilise un label flottant en position absolue qui se
		// superpose à la valeur choisie. On le masque (CSS) et on injecte
		// notre propre label classique au-dessus du champ.
		if ( row && ! row.querySelector( '.sendit-district-label' ) ) {
			var wcLabel = row.querySelector(
				'label.wc-blocks-components-select__label, label'
			);
			var text = wcLabel
				? wcLabel.textContent.replace( /\s*\*\s*$/, '' ).trim()
				: ( L.label || '' );
			var ourLabel = document.createElement( 'label' );
			ourLabel.className = 'sendit-district-label';
			ourLabel.setAttribute( 'for', sel.id );
			ourLabel.textContent = text;
			row.insertBefore( ourLabel, row.firstChild );
		}

		try {
			var $sel = window.jQuery( sel );

			$sel.select2( {
				placeholder: L.placeholder || '',
				allowClear: true,
				width: '100%',
				// Boutique en arabe : liste et recherche de droite à gauche.
				dir: document.documentElement.dir === 'rtl' ? 'rtl' : 'ltr',
				// Attaché au <body> pour ne pas être clippé par un parent
				// en flex/grid.
				dropdownParent: window.jQuery( document.body ),
				language: {
					noResults: function () { return L.noResults || 'No results'; },
					searching: function () { return L.searching || 'Searching…'; }
				}
			} );

			// Le style du menu déroulant est scopé par cette classe, pour ne pas
			// repeindre les autres Select2 du site (paiement, thème, plugins…).
			//
			// On l'ajoute à l'ouverture plutôt que via l'option dropdownCssClass :
			// cette option vit dans le module select2/compat/dropdownCss, absent
			// de la build légère que nous embarquons. La passer levait
			// « No select2/compat/dropdownCss » et faisait échouer TOUTE
			// l'initialisation — le champ restait une liste brute.
			$sel.on( 'select2:open', function () {
				if ( classic ) {
					return;
				}
				var dd = document.querySelector(
					'.select2-container--open .select2-dropdown'
				);
				if ( dd ) {
					dd.classList.add( 'sendit-select2-dropdown' );
				}
			} );

			$sel.on( 'select2:select select2:clear', function () {
				notifyReact( sel );
			} );
		} catch ( e ) {
			// Ne pas masquer l'erreur : une initialisation qui échoue en silence
			// laisse le client face à une liste de centaines de villes sans
			// recherche, sans aucun indice de la cause.
			if ( ! window.senditSelect2Warned && window.console && window.console.warn ) {
				window.senditSelect2Warned = true;
				window.console.warn( 'Sendit.ma : initialisation du champ ville impossible —', e );
			}
			// Permettre une nouvelle tentative au prochain scan.
			delete sel.dataset.senditS2Init;
		}
	}

	/**
	 * Checkout classique : la liste des districts ne vaut que pour une adresse
	 * au Maroc. Pour un autre pays, on la remplace par un champ texte libre
	 * (même nom, donc même valeur envoyée à WooCommerce), et inversement si le
	 * client revient au Maroc. Un seul des deux champs est actif à la fois :
	 * un champ désactivé n'est pas envoyé avec le formulaire.
	 */
	function syncClassicCity( group ) {
		var $ = window.jQuery;
		var $select = $( '#' + group + '_city.sendit-district-select' );
		if ( ! $select.length ) {
			return;
		}
		var $country = $( '#' + group + '_country' );
		var morocco = ! $country.length || ! $country.val() || $country.val() === 'MA';
		var $row = $select.closest( '.form-row' );
		var $text = $( '#' + group + '_city_sendit_text' );
		if ( ! $text.length ) {
			$text = $( '<input type="text" class="input-text" autocomplete="address-level2" />' )
				.attr( 'id', group + '_city_sendit_text' )
				.prop( 'disabled', true )
				.hide();
			// Après l'habillage Select2 s'il existe déjà, pour ne pas
			// s'intercaler entre le <select> et son habillage.
			var $wrapper = $select.parent();
			$wrapper.append( $text );
		}
		var $skin = $row.find( '.select2-container' );
		// Le libellé d'origine est mémorisé une fois : au changement de pays,
		// WooCommerce réécrit les libellés d'adresse selon le pays choisi.
		var $label = $row.find( 'label' ).first();
		if ( ! $row.data( 'senditLabel' ) ) {
			$row.data( 'senditLabel', $label.html() );
		}

		if ( morocco ) {
			// display vide : Select2 garde le <select> masqué par sa propre
			// classe, seul son habillage doit réapparaître.
			$select.prop( 'disabled', false ).attr( 'name', group + '_city' ).css( 'display', '' );
			$text.prop( 'disabled', true ).removeAttr( 'name' ).hide();
			$skin.show();
			if ( $label.html() !== $row.data( 'senditLabel' ) ) {
				$label.html( $row.data( 'senditLabel' ) );
			}
		} else {
			if ( ! $select.prop( 'disabled' ) ) {
				$select.prop( 'disabled', true ).removeAttr( 'name' );
				$text.prop( 'disabled', false ).attr( 'name', group + '_city' ).show();
			}
			$select.css( 'display', 'none' );
			$skin.hide();
		}
	}

	function scan() {
		SELECTORS.forEach( function ( s ) {
			Array.prototype.forEach.call( document.querySelectorAll( s ), enhance );
		} );
		if ( typeof window.jQuery !== 'undefined' ) {
			syncClassicCity( 'billing' );
			syncClassicCity( 'shipping' );
		}
	}

	ready( function () {
		scan();
		// WC Blocks remonte les champs à chaque changement d'adresse : on
		// re-scanne, mais de façon groupée pour ne pas travailler à chaque
		// mutation du DOM.
		var pending = null;
		var observer = new MutationObserver( function () {
			if ( pending ) {
				return;
			}
			pending = window.setTimeout( function () {
				pending = null;
				scan();
			}, 150 );
		} );
		observer.observe( document.body, { childList: true, subtree: true } );

		// Filet de sécurité : si un rerender survient sans mutation observable
		// sur document.body (ou pendant que l'observateur est débordé), une
		// vérification périodique légère remet le champ en état.
		window.setInterval( scan, 2000 );

		// Checkout shortcode : WooCommerce reconstruit le formulaire.
		if ( typeof window.jQuery !== 'undefined' ) {
			window.jQuery( document.body ).on( 'updated_checkout', scan );
			window.jQuery( document.body ).on( 'change', '#billing_country, #shipping_country', scan );
		}
	} );
} )();
