<?php
/**
 * Canale riservato: solo chi ha già il prodotto installato può leggere gli aggiornamenti.
 *
 * Uso:
 *   php bin/riserva.php chiave <slug> <file chiave-lettura.php da creare nello zip>
 *   php bin/riserva.php cifra <slug> <file.zip> <info.json firmato> <cartella di uscita> <indirizzo base>
 *
 * Le chiavi di lettura si ricavano da UPDATES_SIGNING_KEY con HKDF, una per prodotto: non servono altri secret
 * e dalla chiave di lettura non si può risalire a quella di firma. Non vanno mai in Git.
 * Durante un cambio di chiave (due righe nel secret) si pubblica per entrambe; lo zip contiene la più nuova, l'ultima.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

function riserva_errore( $testo ) {
	fwrite( STDERR, "::error::$testo\n" );
	exit( 1 );
}

/** Nome neutro della cartella e chiave di lettura per ogni riga del secret. */
function riserva_canali( $slug ) {
	$canali = array();
	foreach ( preg_split( '/\s+/', trim( (string) getenv( 'UPDATES_SIGNING_KEY' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $riga ) {
		$seme = base64_decode( $riga, true );
		if ( false === $seme || 32 !== strlen( $seme ) ) {
			riserva_errore( 'UPDATES_SIGNING_KEY non è nel formato atteso (base64 di 32 byte).' );
		}
		$canali[] = array(
			'id'     => bin2hex( hash_hkdf( 'sha256', $seme, 16, "acme-canale-nome-v1/$slug" ) ),
			'chiave' => hash_hkdf( 'sha256', $seme, 32, "acme-canale-lettura-v1/$slug" ),
		);
	}
	if ( ! $canali ) {
		riserva_errore( 'Secret UPDATES_SIGNING_KEY mancante.' );
	}
	return $canali;
}

function riserva_cifra( $testo, $chiave ) {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return $nonce . sodium_crypto_secretbox( $testo, $nonce, $chiave );
}

function riserva_scrivi( $file, $testo ) {
	if ( strlen( $testo ) !== file_put_contents( $file, $testo ) ) {
		riserva_errore( 'Non riesco a scrivere ' . basename( $file ) );
	}
}

$comando = $argv[1] ?? '';
if ( 'chiave' === $comando && 4 === $argc ) {
	$canali = riserva_canali( $argv[2] );
	$canale = end( $canali );
	riserva_scrivi(
		$argv[3],
		"<?php\n// Chiave di sola lettura degli aggiornamenti, aggiunta dal rilascio. Non pubblicarla.\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\nreturn "
		. var_export( array( 'id' => $canale['id'], 'chiave' => base64_encode( $canale['chiave'] ) ), true ) . ";\n"
	);
} elseif ( 'cifra' === $comando && 7 === $argc ) {
	list( , , $slug, $zip, $json, $uscita, $base ) = $argv;
	$dati = file_get_contents( $zip );
	$info = json_decode( (string) file_get_contents( $json ), true );
	if ( ! $dati || empty( $info['signatures'] ) || hash( 'sha256', $dati ) !== $info['sha256'] ) {
		riserva_errore( 'Lo zip non è quello firmato in info.json.' );
	}
	foreach ( riserva_canali( $slug ) as $canale ) {
		$cartella = "$uscita/{$canale['id']}";
		if ( ! is_dir( $cartella ) && ! mkdir( $cartella, 0755, true ) ) {
			riserva_errore( 'Non riesco a creare la cartella di uscita.' );
		}
		$nome                 = bin2hex( random_bytes( 16 ) ) . '.bin';
		$info['download_url'] = "$base/{$canale['id']}/$nome";
		riserva_scrivi( "$cartella/$nome", riserva_cifra( $dati, $canale['chiave'] ) );
		riserva_scrivi( "$cartella/dati.bin", riserva_cifra( json_encode( $info ), $canale['chiave'] ) );
	}
} else {
	riserva_errore( 'Uso: riserva.php chiave <slug> <file> | cifra <slug> <zip> <info.json> <uscita> <base>' );
}
