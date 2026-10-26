/**
 * Sendit.ma — page de réglages (WooCommerce → Sendit.ma).
 *
 * Extrait d'un bloc <script> inline. Les URL, jetons de sécurité et libellés
 * traduits arrivent maintenant par wp_localize_script dans l'objet global
 * senditAdmin : ils étaient auparavant interpolés directement dans le
 * JavaScript, sans échappement adapté au contexte.
 */
/* global jQuery, senditAdmin, postboxes, pagenow */
jQuery( function ( $ ) {
	'use strict';

	var S = window.senditAdmin || {};
	var i18n = S.i18n || {};

	// Liste de villes de ramassage recherchable.
	if ( $.fn.select2 ) {
		$( '#sendit_default_pickup_district_id' ).select2();
	}
	if ( typeof postboxes !== 'undefined' && typeof pagenow !== 'undefined' ) {
		postboxes.add_postbox_toggles( pagenow );
	}

	/**
	 * Récupère les clés saisies dans le formulaire.
	 *
	 * Elles sont envoyées avec la requête pour permettre un test ou une
	 * première synchronisation SANS avoir à enregistrer les réglages d'abord.
	 */
	function currentKeys() {
		return {
			public_key: $( '#sendit_public_key' ).val(),
			secret_key: $( '#sendit_secret_key' ).val()
		};
	}

	function errorFrom( response, fallback ) {
		if ( response && response.data && response.data.message ) {
			return response.data.message;
		}
		return fallback;
	}

	// ------------------------------------------------------------------
	// Test de connexion à l'API
	// ------------------------------------------------------------------
	$( '#sendit-api-test-button' ).on( 'click', function ( e ) {
		e.preventDefault();

		var $message = $( '#sendit-test-message' );
		var $button  = $( this );
		var keys     = currentKeys();

		$message.text( i18n.connecting || '' ).css( 'color', '#007cba' );
		$button.prop( 'disabled', true );
		$( '#sendit-sync-message' ).text( '' );

		$.ajax( {
			url: S.ajaxUrl,
			type: 'POST',
			data: {
				action: 'sendit_ma_test_api',
				security: S.nonceTest,
				public_key: keys.public_key,
				secret_key: keys.secret_key
			},
			success: function ( response ) {
				if ( response && response.success ) {
					$message.text( response.data.message ).css( 'color', 'green' );
				} else {
					$message
						.text( errorFrom( response, i18n.connectionFailed ) )
						.css( 'color', 'red' );
				}
			},
			error: function () {
				$message.text( i18n.ajaxError || '' ).css( 'color', 'red' );
			},
			complete: function () {
				$button.prop( 'disabled', false );
			}
		} );
	} );

	// ------------------------------------------------------------------
	// Synchronisation de la liste des villes
	// ------------------------------------------------------------------
	$( '#sendit-sync-districts-button' ).on( 'click', function ( e ) {
		e.preventDefault();

		var $message = $( '#sendit-sync-message' );
		var $button  = $( this );
		var keys     = currentKeys();

		$message.text( i18n.syncing || '' ).css( 'color', '#007cba' );
		$button.prop( 'disabled', true );
		$( '#sendit-test-message' ).text( '' );

		$.ajax( {
			url: S.ajaxUrl,
			type: 'POST',
			data: {
				action: 'sendit_ma_sync_districts',
				security: S.nonceSync,
				public_key: keys.public_key,
				secret_key: keys.secret_key
			},
			success: function ( response ) {
				if ( response && response.success ) {
					$message
						.text( response.data.message + ' ' + ( i18n.reloading || '' ) )
						.css( 'color', 'green' );
					// La page se recharge pour peupler la liste des villes de
					// ramassage, qui est rendue côté serveur.
					window.setTimeout( function () {
						window.location.reload();
					}, 2000 );
				} else {
					$message
						.text( errorFrom( response, i18n.connectionFailed ) )
						.css( 'color', 'red' );
					$button.prop( 'disabled', false );
				}
			},
			error: function () {
				$message.text( i18n.ajaxError || '' ).css( 'color', 'red' );
				$button.prop( 'disabled', false );
			}
		} );
	} );

	// ------------------------------------------------------------------
	// Confirmation des actions qui ne se défont pas (nouvelle URL webhook)
	// ------------------------------------------------------------------
	$( '.sendit-confirm' ).on( 'click', function ( e ) {
		if ( ! window.confirm( $( this ).data( 'confirm' ) ) ) {
			e.preventDefault();
		}
	} );

	// ------------------------------------------------------------------
	// Copie de l'URL du webhook
	// ------------------------------------------------------------------
	$( '#sendit-copy-webhook-button' ).on( 'click', function ( e ) {
		e.preventDefault();

		var $field  = $( '#sendit-webhook-url-field' );
		var $button = $( this );

		function confirmCopied() {
			$button.find( '.dashicons' )
				.removeClass( 'dashicons-admin-page' )
				.addClass( 'dashicons-yes-alt' );
			$button.prop( 'disabled', true );
			window.setTimeout( function () {
				$button.find( '.dashicons' )
					.removeClass( 'dashicons-yes-alt' )
					.addClass( 'dashicons-admin-page' );
				$button.prop( 'disabled', false );
			}, 2000 );
		}

		function legacyCopy() {
			$field.trigger( 'select' );
			try {
				document.execCommand( 'copy' );
			} catch ( err ) {}
			confirmCopied();
		}

		// navigator.clipboard n'existe qu'en contexte sécurisé (HTTPS ou
		// localhost) : beaucoup d'administrations tournent encore en HTTP.
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( $field.val() ).then( confirmCopied, legacyCopy );
		} else {
			legacyCopy();
		}
	} );
} );
