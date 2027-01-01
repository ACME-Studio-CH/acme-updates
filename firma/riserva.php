<?php
/**
 * Canale riservato: gli aggiornamenti li legge solo un sito con una licenza attiva.
 *
 * Uso:
 *   php bin/riserva.php pubblica <cartella del prodotto> <file.zip> <info.json firmato> <cartella p> <indirizzo base>
 *   php bin/riserva.php licenza <crea|domini|revoca|elenco> <registro.bin> <riepilogo.md>
 *     LICENZA_SITO: dominio del sito. LICENZA_DOMINI: altri domini (crea) o elenco completo nuovo (domini)
 *   php bin/riserva.php canale <registro.bin> <cartella p>
 *
 * Com'è fatto:
 *   chiavi.bin          buste da 72 byte, una per dominio di ogni licenza attiva più riempitivi casuali: dentro c'è la chiave del canale
 *   <prodotto>/dati.bin dati firmati e chiave dello zip, cifrati con la chiave del canale
 *   <prodotto>/*.bin    lo zip, cifrato con una chiave casuale diversa a ogni rilascio
 *   registro.bin        elenco delle licenze, cifrato. Sta solo in una repo privata, mai sul server
 * Ogni modifica alle licenze cambia la chiave del canale: senza la sua busta un sito revocato non legge più.
 * Gli altri siti non si toccano. Vale anche per Crea, così una revoca interrotta a metà si completa da sola.
 *
 * Le chiavi di ACME Studio si ricavano da UPDATES_SIGNING_KEY con HKDF: non servono altri secret.
 * Durante un cambio di chiave il secret ha due righe e valgono tutte e due; il registro si scrive con l'ultima.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

function riserva_errore( $testo ) {
	fwrite( STDERR, "::error::$testo\n" );
	exit( 1 );
}

/** Una chiave per ogni riga del secret, per l'uso indicato. */
function riserva_maestre( $uso ) {
	$chiavi = array();
	foreach ( preg_split( '/\s+/', trim( (string) getenv( 'UPDATES_SIGNING_KEY' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $riga ) {
		$seme = base64_decode( $riga, true );
		if ( false === $seme || 32 !== strlen( $seme ) ) {
			riserva_errore( 'UPDATES_SIGNING_KEY non è nel formato atteso (base64 di 32 byte).' );
		}
		$chiavi[] = hash_hkdf( 'sha256', $seme, 32, $uso );
	}
	if ( ! $chiavi ) {
		riserva_errore( 'Secret UPDATES_SIGNING_KEY mancante.' );
	}
	return $chiavi;
}

function riserva_cifra( $testo, $chiave ) {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return $nonce . sodium_crypto_secretbox( $testo, $nonce, $chiave );
}

function riserva_scrivi( $file, $testo ) {
	if ( ! is_dir( dirname( $file ) ) && ! mkdir( dirname( $file ), 0755, true ) || strlen( $testo ) !== file_put_contents( $file, $testo ) ) {
		riserva_errore( 'Non riesco a scrivere ' . basename( $file ) );
	}
}

function riserva_json( $dati ) {
	return json_encode( $dati, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
}

/** Chiave del canale in uso, o null se il server è ancora vuoto. Si ferma se c'è ma non si apre. */
function riserva_canale( $p ) {
	if ( ! is_file( "$p/chiavi.bin" ) ) {
		if ( glob( "$p/*/dati.bin" ) ) {
			riserva_errore( 'Manca chiavi.bin ma ci sono già prodotti pubblicati: ripristinalo dalla storia della repo.' );
		}
		return null;
	}
	foreach ( riserva_maestre( 'acme-canale-maestro-v1' ) as $maestra ) {
		$canale = ACME_Firma_V1::busta( file_get_contents( "$p/chiavi.bin" ), $maestra );
		if ( $canale ) {
			return $canale;
		}
	}
	riserva_errore( 'UPDATES_SIGNING_KEY non apre chiavi.bin: il secret è diverso da quello usato per le licenze.' );
}

/** Scrive le buste in ordine casuale e con riempitivi, così non si vede quante licenze ci sono. */
function riserva_buste( $p, $canale, array $licenze ) {
	$buste = array();
	foreach ( riserva_maestre( 'acme-canale-maestro-v1' ) as $maestra ) {
		$buste[] = riserva_cifra( $canale, $maestra );
	}
	foreach ( $licenze as $licenza ) {
		if ( empty( $licenza['revocata'] ) ) {
			foreach ( $licenza['domini'] as $dominio ) {
				$buste[] = riserva_cifra( $canale, ACME_Firma_V1::chiave_licenza( $licenza['codice'], $dominio ) );
			}
		}
	}
	while ( count( $buste ) % 64 ) {
		$buste[] = random_bytes( 72 );
	}
	for ( $i = count( $buste ) - 1; $i > 0; $i-- ) {
		$j           = random_int( 0, $i );
		$t           = $buste[ $i ];
		$buste[ $i ] = $buste[ $j ];
		$buste[ $j ] = $t;
	}
	riserva_scrivi( "$p/chiavi.bin", implode( '', $buste ) );
}

/** Ogni dominio comprende i suoi sottodomini: *.esempio.ch ed esempio.ch sono la stessa cosa. Elenco di domini ripuliti da un testo separato da virgole o spazi. Accetta anche indirizzi completi. */
function riserva_domini( $testo ) {
	$domini = array();
	foreach ( preg_split( '/[\s,;]+/', $testo, -1, PREG_SPLIT_NO_EMPTY ) as $d ) {
		$d = ACME_Firma_V1::pulisci_dominio( (string) preg_replace( '#\A[a-z]+://|\A\*\.|[/:].*\z#i', '', $d ) );
		if ( strlen( $d ) > 253 || ! preg_match( '/\A([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]\z/', $d ) ) {
			riserva_errore( 'Un dominio non è scritto bene. Esempio corretto: esempio.ch, esempio.com' );
		}
		$domini[] = $d;
	}
	return array_values( array_unique( $domini ) );
}

function riserva_registro( $file ) {
	$maestre = riserva_maestre( 'acme-registro-licenze-v1' );
	if ( ! is_file( $file ) ) {
		return array();
	}
	foreach ( $maestre as $maestra ) {
		$testo = ACME_Firma_V1::apri( file_get_contents( $file ), $maestra );
		if ( false !== $testo ) {
			return json_decode( $testo, true, 16, JSON_THROW_ON_ERROR );
		}
	}
	riserva_errore( 'UPDATES_SIGNING_KEY non apre il registro delle licenze.' );
}

if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
	riserva_errore( 'Manca l\'estensione PHP sodium.' );
}
define( 'ABSPATH', __DIR__ );
foreach ( array( '/../includes', '/../inc', '' ) as $c ) {
	if ( is_file( __DIR__ . "$c/class-acme-firma.php" ) ) {
		require __DIR__ . "$c/class-acme-firma.php";
		break;
	}
}

$comando = $argv[1] ?? '';
if ( 'pubblica' === $comando && 7 === $argc ) {
	list( , , $id, $zip, $json, $p, $base ) = $argv;
	$dati = file_get_contents( $zip );
	$info = json_decode( (string) file_get_contents( $json ), true );
	if ( ! preg_match( '/\A[0-9a-f]{32}\z/', $id ) ) {
		riserva_errore( 'Nome della cartella del prodotto non valido.' );
	}
	if ( ! $dati || empty( $info['signatures'] ) || hash( 'sha256', $dati ) !== $info['sha256'] ) {
		riserva_errore( 'Lo zip non è quello firmato in info.json.' );
	}
	$canale = riserva_canale( $p );
	if ( ! $canale ) {
		$canale = random_bytes( 32 );
		riserva_buste( $p, $canale, array() );
	}
	array_map( 'unlink', glob( "$p/$id/*.bin" ) );
	$chiave               = random_bytes( 32 );
	$nome                 = bin2hex( random_bytes( 16 ) ) . '.bin';
	$info['download_url'] = "$base/$id/$nome";
	$info['chiave']       = base64_encode( $chiave );
	riserva_scrivi( "$p/$id/$nome", riserva_cifra( $dati, $chiave ) );
	riserva_scrivi( "$p/$id/dati.bin", riserva_cifra( riserva_json( $info ), $canale ) );
} elseif ( 'licenza' === $comando && 5 === $argc ) {
	list( , , $azione, $file, $riepilogo ) = $argv;
	$licenze = riserva_registro( $file );
	$sito    = riserva_domini( (string) getenv( 'LICENZA_SITO' ) );
	$altri   = riserva_domini( (string) getenv( 'LICENZA_DOMINI' ) );
	// A quale licenza attiva appartiene ogni dominio
	$di = array();
	foreach ( $licenze as $i => $licenza ) {
		foreach ( empty( $licenza['revocata'] ) ? $licenza['domini'] : array() as $d ) {
			$di[ $d ] = $i;
		}
	}
	if ( 'elenco' !== $azione && 1 !== count( $sito ) ) {
		riserva_errore( 'Scrivi un solo dominio nel campo del sito, per esempio esempio.ch. Gli altri vanno nel campo dei domini.' );
	}
	$attiva = $sito ? $di[ $sito[0] ] ?? null : null;
	if ( 'crea' === $azione ) {
		$domini = array_values( array_unique( array_merge( $sito, $altri ) ) );
		if ( array_intersect_key( $di, array_flip( $domini ) ) ) {
			riserva_errore( 'Uno di questi domini ha già una licenza attiva. Usa Cambia domini, oppure revocala e creane una nuova.' );
		}
		$segreto   = strtoupper( bin2hex( random_bytes( 16 ) ) );
		$cifre     = $segreto . strtoupper( substr( hash( 'sha256', "acme-licenza-v1/$segreto" ), 0, 4 ) );
		$codice    = 'ACME-' . implode( '-', str_split( $cifre, 6 ) );
		$licenze[] = array( 'domini' => $domini, 'codice' => $codice, 'creata' => gmdate( 'Y-m-d' ) );
		$testo     = "## Licenza per {$sito[0]}\n\n```\n$codice\n```\n\nVale solo su: " . implode( ', ', $domini ) . ", sottodomini compresi.\n\nNel sito: **Impostazioni > Licenza ACME**, incolla il codice e salva. Vale per tutti i prodotti ACME.\n";
	} elseif ( 'domini' === $azione ) {
		if ( null === $attiva ) {
			riserva_errore( 'Nessuna licenza attiva per questo dominio. Usa Elenco per vedere quelle esistenti.' );
		}
		if ( ! $altri ) {
			riserva_errore( 'Scrivi nel campo dei domini l\'elenco completo di quelli nuovi.' );
		}
		foreach ( $altri as $d ) {
			if ( ( $di[ $d ] ?? $attiva ) !== $attiva ) {
				riserva_errore( 'Uno di questi domini ha già un\'altra licenza attiva.' );
			}
		}
		$licenze[ $attiva ]['domini'] = $altri;
		$testo                        = '## Domini aggiornati' . "\n\nLa licenza ora vale solo su: " . implode( ', ', $altri ) . ", sottodomini compresi.\n\nIl codice resta lo stesso: nel sito non c'è nulla da cambiare.\n";
	} elseif ( 'revoca' === $azione ) {
		if ( null === $attiva ) {
			riserva_errore( 'Nessuna licenza attiva per questo dominio. Usa Elenco per vedere quelle esistenti.' );
		}
		unset( $licenze[ $attiva ]['codice'] );
		$licenze[ $attiva ]['revocata'] = gmdate( 'Y-m-d' );
		$testo                          = "## Licenza di {$sito[0]} revocata\n\nIl sito continua a funzionare, ma non riceve più aggiornamenti. Gli altri siti non cambiano.\n";
	} elseif ( 'elenco' === $azione ) {
		$testo = "## Licenze\n\n| Domini | Creata | Stato |\n|---|---|---|\n";
		foreach ( $licenze as $licenza ) {
			$testo .= "| " . implode( ', ', $licenza['domini'] ) . " | {$licenza['creata']} | " . ( empty( $licenza['revocata'] ) ? 'attiva' : "revocata il {$licenza['revocata']}" ) . " |\n";
		}
		$testo .= $licenze ? '' : "\nNessuna licenza.\n";
	} else {
		riserva_errore( 'Azione sconosciuta.' );
	}
	$maestre = riserva_maestre( 'acme-registro-licenze-v1' );
	riserva_scrivi( $file, riserva_cifra( riserva_json( array_values( $licenze ) ), end( $maestre ) ) );
	riserva_scrivi( $riepilogo, $testo );
} elseif ( 'canale' === $comando && 4 === $argc ) {
	list( , , $file, $p ) = $argv;
	$licenze = riserva_registro( $file );
	$vecchio = riserva_canale( $p );
	$canale  = random_bytes( 32 );
	foreach ( $vecchio ? glob( "$p/*/dati.bin" ) : array() as $dati ) {
		$testo = ACME_Firma_V1::apri( file_get_contents( $dati ), $vecchio );
		if ( false === $testo ) {
			riserva_errore( 'Non riesco ad aprire i dati di un prodotto già pubblicato.' );
		}
		riserva_scrivi( $dati, riserva_cifra( $testo, $canale ) );
	}
	riserva_buste( $p, $canale, $licenze );
} else {
	riserva_errore( 'Uso: riserva.php pubblica | licenza | canale (vedi inizio del file)' );
}
