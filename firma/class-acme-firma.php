<?php
/**
 * Verifica della firma degli aggiornamenti ACME (Ed25519).
 *
 * File identico in tutti i plugin ACME e nel tema. L'originale è nella repo acme-updates, cartella firma/.
 * Più prodotti sullo stesso sito condividono la prima copia caricata: se cambia il comportamento,
 * cambia anche il nome della classe (V2, V3...), così una copia vecchia non decide per una nuova.
 *
 * La firma copre tipo, slug, versione e SHA-256 dello zip: un pacchetto alterato, di un altro
 * prodotto o di una versione precedente viene rifiutato. Le chiavi pubbliche le passa ogni
 * prodotto (chiavi-firma.php). Senza chiavi o senza firma valida non si installa nulla.
 *
 * Sul server i file sono cifrati: li apre solo la chiave di lettura che il rilascio mette nello zip
 * (chiave-lettura.php, mai in Git). Senza quel file il prodotto non cerca aggiornamenti.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ACME_Firma_V1', false ) ) {

	final class ACME_Firma_V1 {

		/** Testo esatto che viene firmato. */
		public static function messaggio( $tipo, $slug, $versione, $sha256 ) {
			return "acme-aggiornamento-v1\n$tipo\n$slug\n$versione\n$sha256\n";
		}

		/**
		 * True se info.json ha almeno una firma valida, fatta con una delle chiavi pubbliche indicate.
		 */
		public static function valida( $info, $tipo, $slug, $chiavi ) {
			if ( ! is_array( $info ) || ! is_array( $chiavi ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
				return false;
			}
			$versione = $info['version'] ?? null;
			$sha256   = $info['sha256'] ?? null;
			$firme    = $info['signatures'] ?? null;
			if ( ! is_string( $versione ) || ! preg_match( '/\A\d+(\.\d+){1,3}([.-][0-9A-Za-z.]+)?\z/', $versione )
				|| ! is_string( $sha256 ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $sha256 )
				|| ! is_array( $firme ) || count( $firme ) > 5 ) {
				return false;
			}
			$messaggio = self::messaggio( $tipo, $slug, $versione, $sha256 );
			foreach ( $firme as $firma ) {
				$firma = is_string( $firma ) ? base64_decode( $firma, true ) : false;
				if ( false === $firma || 64 !== strlen( $firma ) ) {
					continue;
				}
				foreach ( $chiavi as $chiave ) {
					$chiave = is_string( $chiave ) ? base64_decode( $chiave, true ) : false;
					if ( false === $chiave || 32 !== strlen( $chiave ) ) {
						continue;
					}
					try {
						if ( sodium_crypto_sign_verify_detached( $firma, $messaggio, $chiave ) ) {
							return true;
						}
					} catch ( \Throwable $e ) {
						continue;
					}
				}
			}
			return false;
		}

		/** Chiave di lettura aggiunta dal rilascio, o null se lo zip non viene da un rilascio. */
		public static function lettura( $file ) {
			$canale = is_file( $file ) ? require $file : null;
			if ( ! is_array( $canale ) || ! preg_match( '/\A[0-9a-f]{32}\z/', (string) ( $canale['id'] ?? '' ) ) ) {
				return null;
			}
			$canale['chiave'] = base64_decode( (string) ( $canale['chiave'] ?? '' ), true );
			return is_string( $canale['chiave'] ) && 32 === strlen( $canale['chiave'] ) ? $canale : null;
		}

		/** Indirizzo dei dati del prodotto, vuoto senza chiave di lettura. */
		public static function indirizzo( $lettura ) {
			return $lettura ? 'https://updates.acmestudio.ch/p/' . $lettura['id'] . '/dati.bin' : '';
		}

		/** Apre un file cifrato del server. False se la chiave è sbagliata o il file è alterato. */
		public static function apri( $dati, $lettura ) {
			if ( ! $lettura || ! is_string( $dati ) || strlen( $dati ) < 40 || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
				return false;
			}
			try {
				return sodium_crypto_secretbox_open( substr( $dati, 24 ), substr( $dati, 0, 24 ), $lettura['chiave'] );
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		/** Dati dell'aggiornamento dalla risposta del server, o null. La firma non è ancora controllata. */
		public static function dati( $risposta, $lettura ) {
			$testo = self::apri( $risposta, $lettura );
			$info  = false === $testo ? null : json_decode( $testo, true );
			return is_array( $info ) && ! empty( $info['version'] ) && ! empty( $info['download_url'] ) ? $info : null;
		}

		/**
		 * Collega la verifica a WordPress.
		 *
		 * @param array $p tipo (plugin|theme), nome, slug, id (file del plugin o cartella del tema), versione
		 *                 installata, chiavi pubbliche, lettura (chiave di lettura o null),
		 *                 url (funzione: indirizzo dei dati), leggi (funzione: dati non verificati;
		 *                 true per rileggerli dal server).
		 */
		public static function proteggi( array $p ) {
			// Priorità alta: la verifica decide per ultima.
			add_filter(
				'upgrader_pre_download',
				function ( $risposta, $pacchetto, $upgrader = null, $extra = array() ) use ( $p ) {
					return self::scarica( $p, $risposta, $pacchetto, is_array( $extra ) ? $extra : array() );
				},
				PHP_INT_MAX,
				4
			);
			add_action(
				'admin_notices',
				function () use ( $p ) {
					self::avviso( $p );
				}
			);
		}

		/**
		 * Scarica e controlla lo zip prima che WordPress lo apra.
		 * Restituisce il file verificato, un errore, oppure la risposta ricevuta se il pacchetto non è nostro.
		 */
		public static function scarica( array $p, $risposta, $pacchetto, array $extra ) {
			$nostro = isset( $extra[ $p['tipo'] ] ) && $p['id'] === $extra[ $p['tipo'] ];
			$url    = (string) call_user_func( $p['url'] );
			if ( ! $nostro && ( '' === $url || 0 !== stripos( (string) $pacchetto, dirname( $url ) . '/' ) ) ) {
				return $risposta;
			}
			if ( is_wp_error( $risposta ) ) {
				return $risposta;
			}
			$info = call_user_func( $p['leggi'], true );
			if ( ! is_array( $info ) || ! $info ) {
				return new WP_Error( 'acme_firma', $p['nome'] . ': il server degli aggiornamenti non risponde, non è possibile controllare la firma. Riprova più tardi.' );
			}
			if ( ! self::valida( $info, $p['tipo'], $p['slug'], $p['chiavi'] ) ) {
				return new WP_Error( 'acme_firma', $p['nome'] . ': aggiornamento rifiutato, la firma manca o non è valida. Non è stato installato nulla.' );
			}
			if ( ! version_compare( $info['version'], $p['versione'], '>' ) ) {
				return new WP_Error( 'acme_firma_versione', $p['nome'] . ': aggiornamento rifiutato, la versione proposta non è più recente di quella installata.' );
			}
			$file = download_url( (string) ( $info['download_url'] ?? '' ), 300 );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$zip    = self::apri( file_get_contents( $file ), $p['lettura'] );
			$sha256 = is_string( $zip ) && strlen( $zip ) === file_put_contents( $file, $zip ) ? hash_file( 'sha256', $file ) : false;
			if ( ! is_string( $sha256 ) || ! hash_equals( $info['sha256'], $sha256 ) ) {
				wp_delete_file( $file );
				return new WP_Error( 'acme_firma_zip', $p['nome'] . ': aggiornamento rifiutato, il file scaricato non è quello firmato. Non è stato installato nulla.' );
			}
			return $file;
		}

		/** Avviso in Plugin, Temi e Aggiornamenti se il server propone una versione nuova senza firma valida. */
		private static function avviso( array $p ) {
			$schermo = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $schermo || ! in_array( $schermo->base, array( 'plugins', 'themes', 'update-core' ), true )
				|| ! current_user_can( 'theme' === $p['tipo'] ? 'update_themes' : 'update_plugins' ) ) {
				return;
			}
			$info = call_user_func( $p['leggi'], false );
			if ( ! is_array( $info ) || ! is_string( $info['version'] ?? null ) || ! version_compare( $info['version'], $p['versione'], '>' )
				|| self::valida( $info, $p['tipo'], $p['slug'], $p['chiavi'] ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p><strong>' . esc_html( $p['nome'] ) . ':</strong> sul server c\'è un aggiornamento senza firma valida e non viene installato. Non caricarlo a mano: avvisa ACME Studio.</p></div>';
		}
	}
}
