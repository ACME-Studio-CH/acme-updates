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
 * Sul server i file sono cifrati: li apre solo un sito con una licenza attiva. La licenza è una per sito,
 * vale per tutti i prodotti e si inserisce in Impostazioni > Licenza ACME (o con la costante ACME_LICENZA).
 * Senza licenza, o con una licenza revocata, si fermano solo gli aggiornamenti: il prodotto continua a funzionare.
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

		/** Indirizzo dei dati di un prodotto, dal nome neutro della sua cartella sul server. */
		public static function indirizzo( $canale ) {
			return 'https://updates.acmestudio.ch/p/' . $canale . '/dati.bin';
		}

		/**
		 * Indirizzo segnaposto da dare a WordPress al posto di quello vero. Se il prodotto è spento la verifica
		 * non è caricata: WordPress prova a scaricare il segnaposto e si ferma, senza installare nulla.
		 */
		public static function pacchetto( $tipo, $slug ) {
			return "acme-firma:$tipo/$slug";
		}

		/** Codice della licenza di questo sito, vuoto se manca. */
		public static function licenza() {
			$codice = defined( 'ACME_LICENZA' ) ? ACME_LICENZA : get_site_option( 'acme_licenza', '' );
			return is_string( $codice ) ? $codice : '';
		}

		/** Dominio di questo sito, o della rete: minuscolo, senza www e senza porta. */
		public static function dominio() {
			$home = is_multisite() ? 'https://' . get_network()->domain : (string) get_option( 'home' );
			return self::pulisci_dominio( (string) parse_url( $home, PHP_URL_HOST ) );
		}

		/**
		 * Domini che la licenza deve coprire: quello pubblico e, se diverso, quello della bacheca.
		 * Così non basta cambiare per un momento l'indirizzo del sito nelle impostazioni.
		 */
		private static function domini() {
			$bacheca = is_multisite() ? '' : self::pulisci_dominio( (string) parse_url( (string) get_option( 'siteurl' ), PHP_URL_HOST ) );
			return array_unique( array_filter( array( self::dominio(), $bacheca ) ) );
		}

		/** Stessa forma del dominio nel sito e nella Action, anche per i nomi con accenti. */
		public static function pulisci_dominio( $dominio ) {
			$dominio = trim( $dominio, " \t\r\n." );
			if ( preg_match( '/[^\x00-\x7f]/', $dominio ) && function_exists( 'idn_to_ascii' ) ) {
				$dominio = (string) idn_to_ascii( $dominio, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			}
			return (string) preg_replace( '/\Awww\./', '', strtolower( $dominio ) );
		}

		/** Il dominio e quelli da cui dipende: dev.esempio.ch vale anche come esempio.ch, mai come ch. */
		public static function domini_coperti( $dominio ) {
			$parti  = explode( '.', $dominio );
			$domini = array();
			while ( count( $parti ) > 1 ) {
				$domini[] = implode( '.', $parti );
				array_shift( $parti );
			}
			return $domini ? $domini : array( $dominio );
		}

		/**
		 * Chiave che apre la busta della licenza, o null se il codice è sbagliato (ha 4 cifre di controllo).
		 * Dipende dal dominio: lo stesso codice su un altro sito non apre nulla.
		 */
		public static function chiave_licenza( $codice, $dominio ) {
			$cifre = preg_replace( '/\AACME-|[\s-]/', '', strtoupper( trim( (string) $codice ) ) );
			if ( ! preg_match( '/\A[0-9A-F]{36}\z/', (string) $cifre ) ) {
				return null;
			}
			$segreto = substr( $cifre, 0, 32 );
			if ( strtoupper( substr( hash( 'sha256', "acme-licenza-v1/$segreto" ), 0, 4 ) ) !== substr( $cifre, 32 ) ) {
				return null;
			}
			return hash_hkdf( 'sha256', hex2bin( $segreto ), 32, "acme-licenza-busta-v1/$dominio" );
		}

		/** Apre un file cifrato. False se la chiave è sbagliata o il file è alterato. */
		public static function apri( $dati, $chiave ) {
			if ( ! is_string( $chiave ) || 32 !== strlen( $chiave ) || ! is_string( $dati ) || strlen( $dati ) < 40
				|| ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
				return false;
			}
			try {
				return sodium_crypto_secretbox_open( substr( $dati, 24 ), substr( $dati, 0, 24 ), $chiave );
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		/** Cerca in chiavi.bin la busta che si apre con questa chiave. Restituisce la chiave del canale o null. */
		public static function busta( $buste, $chiave ) {
			$buste = is_string( $buste ) ? $buste : '';
			for ( $i = 0; $i + 72 <= strlen( $buste ); $i += 72 ) {
				$canale = self::apri( substr( $buste, $i, 72 ), $chiave );
				if ( is_string( $canale ) && 32 === strlen( $canale ) ) {
					return $canale;
				}
			}
			return null;
		}

		/** Dati dell'aggiornamento dal file cifrato, ripuliti, o null. La firma non è ancora controllata. */
		public static function dati( $risposta, $canale, $url ) {
			$testo = self::apri( $risposta, $canale );
			$info  = false === $testo ? null : json_decode( $testo, true );
			if ( ! is_array( $info ) || ! is_string( $info['version'] ?? null ) || ! is_string( $info['download_url'] ?? null ) || ! is_string( $info['chiave'] ?? null ) ) {
				return null;
			}
			// Lo zip sta sempre nella cartella del prodotto, con un nome casuale.
			$cartella = dirname( $url ) . '/';
			if ( 0 !== strpos( $info['download_url'], $cartella ) || ! preg_match( '/\A[0-9a-f]{32}\.bin\z/', substr( $info['download_url'], strlen( $cartella ) ) ) ) {
				return null;
			}
			// La firma non copre questi campi e WordPress ne mostra alcuni senza ripulirli.
			$pulito = array_intersect_key( $info, array_flip( array( 'version', 'download_url', 'sha256', 'signatures', 'chiave' ) ) );
			foreach ( array( 'requires', 'tested', 'requires_php' ) as $campo ) {
				$valore           = $info[ $campo ] ?? '';
				$pulito[ $campo ] = is_string( $valore ) && preg_match( '/\A\d+(\.\d+){0,2}\z/', $valore ) ? $valore : '';
			}
			$data                   = $info['last_updated'] ?? '';
			$pulito['last_updated'] = is_string( $data ) && preg_match( '/\A\d{4}-\d\d-\d\d( \d\d:\d\d:\d\d)?\z/', $data ) ? $data : '';
			$pulito['homepage']     = is_string( $info['homepage'] ?? null ) ? esc_url_raw( $info['homepage'], array( 'https' ) ) : '';
			$pulito['sections']     = array();
			foreach ( is_array( $info['sections'] ?? null ) ? $info['sections'] : array() as $nome => $html ) {
				if ( is_string( $html ) ) {
					$pulito['sections'][ sanitize_key( $nome ) ] = wp_kses_post( $html );
				}
			}
			return $pulito;
		}

		/**
		 * Legge i dati dell'aggiornamento, non ancora verificati, o null.
		 * Tiene in memoria il risultato per 12 ore, o per 1 ora se non c'è nulla da leggere.
		 */
		public static function leggi( $url, $memoria, $subito = false ) {
			if ( '' === (string) $url || null === self::chiave_licenza( self::licenza(), self::dominio() ) ) {
				return null;
			}
			$info = $subito ? false : get_site_transient( $memoria );
			if ( ! is_array( $info ) ) {
				$canale = self::canale( $url );
				$info   = is_string( $canale ) ? self::dati( self::scarica_testo( $url ), $canale, $url ) : null;
				$info   = $info ? $info : array();
				set_site_transient( $memoria, $info, $info ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
			}
			return $info ? $info : null;
		}

		/** Chiave del canale aperta con la licenza del sito. Null se la licenza non è attiva, false se il server non risponde. */
		private static function canale( $url ) {
			// Se il server è fermo lo prova un prodotto solo, non tutti: ogni attesa blocca la bacheca.
			if ( get_site_transient( 'acme_server_fermo' ) ) {
				return false;
			}
			$buste = self::scarica_testo( dirname( $url, 2 ) . '/chiavi.bin' );
			if ( null === $buste ) {
				set_site_transient( 'acme_server_fermo', 1, 5 * MINUTE_IN_SECONDS );
				return false;
			}
			$canale = null;
			foreach ( self::domini() as $da_coprire ) {
				$canale = null;
				foreach ( self::domini_coperti( $da_coprire ) as $dominio ) {
					$canale = $canale ?? self::busta( $buste, self::chiave_licenza( self::licenza(), $dominio ) );
				}
				if ( null === $canale ) {
					break;
				}
			}
			set_site_transient( 'acme_licenza_stato', $canale ? 'attiva' : 'non_attiva', DAY_IN_SECONDS );
			return $canale;
		}

		private static function scarica_testo( $url ) {
			$risposta = wp_remote_get( $url, array( 'timeout' => 8, 'limit_response_size' => 2 * MB_IN_BYTES ) );
			return is_wp_error( $risposta ) || 200 !== (int) wp_remote_retrieve_response_code( $risposta ) ? null : wp_remote_retrieve_body( $risposta );
		}

		/**
		 * Collega la verifica a WordPress.
		 *
		 * @param array $p tipo (plugin|theme), nome, slug, id (file del plugin o cartella del tema), versione
		 *                 installata, chiavi pubbliche, memoria (nome del transient dei dati),
		 *                 leggi (funzione: dati non verificati; true per rileggerli dal server).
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
			$svuota = function () use ( $p ) {
				delete_site_transient( $p['memoria'] );
			};
			add_action( 'upgrader_process_complete', $svuota );
			add_action( 'acme_licenza_cambiata', $svuota );
			self::pagina_licenza();
		}

		/**
		 * Scarica e controlla lo zip prima che WordPress lo apra.
		 * Restituisce il file verificato, un errore, oppure la risposta ricevuta se il pacchetto non è nostro.
		 */
		public static function scarica( array $p, $risposta, $pacchetto, array $extra ) {
			$nostro = isset( $extra[ $p['tipo'] ] ) && $p['id'] === $extra[ $p['tipo'] ];
			if ( ! $nostro && self::pacchetto( $p['tipo'], $p['slug'] ) !== $pacchetto ) {
				return $risposta;
			}
			if ( is_wp_error( $risposta ) ) {
				return $risposta;
			}
			$info = call_user_func( $p['leggi'], true );
			if ( ! is_array( $info ) || ! $info ) {
				return new WP_Error( 'acme_firma', $p['nome'] . ': aggiornamento non disponibile. Il server non risponde oppure la licenza di questo sito non è attiva: controlla in Impostazioni > Licenza ACME.' );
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
			$zip    = self::apri( file_get_contents( $file ), base64_decode( (string) ( $info['chiave'] ?? '' ), true ) );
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

		/* ---------- Licenza del sito ---------- */

		/** Pagina unica per tutti i prodotti ACME: la registra il primo che si carica. In una rete vale per tutti i siti e la vede solo chi gestisce la rete. */
		private static function pagina_licenza() {
			if ( has_filter( 'acme_licenza_pagina' ) ) {
				return;
			}
			add_filter( 'acme_licenza_pagina', '__return_true' );
			add_action(
				'admin_menu',
				function () {
					add_submenu_page( 'options-general.php', 'Licenza ACME', 'Licenza ACME', self::permesso(), 'acme-licenza', array( __CLASS__, 'mostra_licenza' ) );
				}
			);
			add_action( 'admin_post_acme_licenza', array( __CLASS__, 'salva_licenza' ) );
			add_action( 'admin_notices', array( __CLASS__, 'avviso_licenza' ) );
			add_action( 'network_admin_notices', array( __CLASS__, 'avviso_licenza' ) );
		}

		private static function permesso() {
			return is_multisite() ? 'manage_network_options' : 'manage_options';
		}

		private static function indirizzo_pagina( $esito = '' ) {
			$url = admin_url( 'options-general.php?page=acme-licenza' );
			return '' === $esito ? $url : add_query_arg( 'esito', $esito, $url );
		}

		public static function salva_licenza() {
			if ( ! current_user_can( self::permesso() ) ) {
				wp_die( 'Non hai il permesso di cambiare la licenza.', '', array( 'response' => 403 ) );
			}
			check_admin_referer( 'acme_licenza' );
			$codice = isset( $_POST['licenza'] ) && is_string( $_POST['licenza'] ) ? sanitize_text_field( wp_unslash( $_POST['licenza'] ) ) : '';
			if ( isset( $_POST['togli'] ) ) {
				delete_site_option( 'acme_licenza' );
				$esito = 'tolta';
			} elseif ( null === self::chiave_licenza( $codice, self::dominio() ) ) {
				wp_safe_redirect( self::indirizzo_pagina( 'errata' ) );
				exit;
			} else {
				update_site_option( 'acme_licenza', strtoupper( $codice ) );
				$esito = 'salvata';
			}
			// Il prossimo controllo riparte da zero con la licenza nuova.
			do_action( 'acme_licenza_cambiata' );
			foreach ( array( 'acme_licenza_stato', 'acme_server_fermo', 'update_plugins', 'update_themes' ) as $nome ) {
				delete_site_transient( $nome );
			}
			wp_safe_redirect( self::indirizzo_pagina( $esito ) );
			exit;
		}

		public static function mostra_licenza() {
			$codice = self::licenza();
			$fissa  = defined( 'ACME_LICENZA' );
			$valida = null !== self::chiave_licenza( $codice, self::dominio() );
			if ( '' === $codice ) {
				$stato = 'Nessuna licenza inserita. I prodotti ACME funzionano, ma non ricevono aggiornamenti.';
			} elseif ( ! $valida ) {
				$stato = 'Il codice in wp-config.php non è corretto. I prodotti ACME funzionano, ma non ricevono aggiornamenti.';
			} else {
				$canale = self::canale( self::indirizzo( '0' ) );
				$stato  = is_string( $canale ) ? 'Licenza attiva: il sito riceve gli aggiornamenti.'
					: ( null === $canale ? 'Licenza non attiva per ' . implode( ' e ', self::domini() ) . '. I prodotti ACME funzionano, ma non ricevono aggiornamenti. Se il sito ha cambiato dominio, comunica quello nuovo ad ACME Studio.'
						: 'Il server degli aggiornamenti non risponde: lo stato della licenza non è verificabile adesso. Riprova più tardi.' );
			}
			$esiti = array(
				'salvata' => array( 'success', 'Licenza salvata.' ),
				'tolta'   => array( 'success', 'Licenza tolta da questo sito.' ),
				'errata'  => array( 'error', 'Il codice non è corretto e non è stato salvato. Copialo di nuovo per intero, compreso ACME all\'inizio.' ),
			);
			$esito = isset( $_GET['esito'] ) && is_string( $_GET['esito'] ) ? sanitize_key( $_GET['esito'] ) : '';
			echo '<div class="wrap"><h1>Licenza ACME</h1>';
			if ( isset( $esiti[ $esito ] ) ) {
				echo '<div class="notice notice-' . esc_attr( $esiti[ $esito ][0] ) . '" role="status"><p>' . esc_html( $esiti[ $esito ][1] ) . '</p></div>';
			}
			echo '<p>Una sola licenza per sito, valida per tutti i plugin e il tema ACME. Serve solo a ricevere gli aggiornamenti.</p>';
			echo '<p><strong>Dominio:</strong> ' . esc_html( implode( ' e ', self::domini() ) ) . '. La licenza vale per il dominio indicato da ACME Studio e per i suoi sottodomini.</p>';
			echo '<p><strong>Stato:</strong> ' . esc_html( $stato ) . '</p>';
			if ( $fissa ) {
				echo '<p>La licenza è impostata in <code>wp-config.php</code> con la costante <code>ACME_LICENZA</code> e si cambia lì.</p></div>';
				return;
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="acme_licenza">';
			wp_nonce_field( 'acme_licenza' );
			echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="acme-licenza">Codice della licenza</label></th><td>';
			echo '<input type="text" class="regular-text code" id="acme-licenza" name="licenza" autocomplete="off" spellcheck="false" aria-describedby="acme-licenza-aiuto" placeholder="ACME-">';
			echo '<p class="description" id="acme-licenza-aiuto">' . ( '' === $codice ? 'Te lo dà ACME Studio.' : 'Licenza salvata: finisce con <code>' . esc_html( substr( $codice, -4 ) ) . '</code>. Inserisci un codice solo per sostituirla.' ) . '</p></td></tr></table><p>';
			submit_button( 'Salva licenza', 'primary', 'salva', false );
			if ( '' !== $codice ) {
				echo ' ';
				submit_button( 'Togli licenza', 'secondary', 'togli', false );
			}
			echo '</p></form></div>';
		}

		/** Avviso in Plugin, Temi e Aggiornamenti se la licenza manca o non è più attiva. */
		public static function avviso_licenza() {
			$schermo = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $schermo || ! in_array( preg_replace( '/-network\z/', '', $schermo->base ), array( 'plugins', 'themes', 'update-core' ), true ) || ! current_user_can( self::permesso() ) ) {
				return;
			}
			if ( null === self::chiave_licenza( self::licenza(), self::dominio() ) ) {
				$testo = 'i plugin e il tema ACME non ricevono aggiornamenti perché manca la licenza di questo sito.';
			} elseif ( 'non_attiva' === get_site_transient( 'acme_licenza_stato' ) ) {
				$testo = 'i plugin e il tema ACME non ricevono aggiornamenti perché la licenza non è attiva per questo dominio.';
			} else {
				return;
			}
			echo '<div class="notice notice-warning"><p><strong>Licenza ACME:</strong> ' . esc_html( $testo ) . ' <a href="' . esc_url( self::indirizzo_pagina() ) . '">Apri Licenza ACME</a></p></div>';
		}
	}
}
