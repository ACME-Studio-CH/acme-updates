<?php
/**
 * Firma un rilascio: aggiunge sha256 e signatures a info.json.
 *
 * Uso: php bin/firma.php <plugin|theme> <slug> <file.zip> <info.json> <class-acme-firma.php> <chiavi-firma.php>
 * La chiave privata si legge solo dalla variabile d'ambiente UPDATES_SIGNING_KEY (base64 di 32 byte),
 * mai da un argomento. Durante un cambio di chiave il secret contiene due righe: una firma per ogni riga.
 * Alla fine rilegge il risultato con lo stesso codice e le stesse chiavi pubbliche che vanno sui siti.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

function firma_errore( $testo ) {
	fwrite( STDERR, "::error::$testo\n" );
	exit( 1 );
}

if ( 7 !== $argc ) {
	firma_errore( 'Uso: firma.php <plugin|theme> <slug> <zip> <info.json> <classe> <chiavi pubbliche>' );
}
list( , $tipo, $slug, $zip, $json, $classe, $pubbliche ) = $argv;
if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
	firma_errore( 'Manca l\'estensione PHP sodium.' );
}

define( 'ABSPATH', __DIR__ );
require $classe;
$chiavi = require $pubbliche;

$righe = preg_split( '/\s+/', trim( (string) getenv( 'UPDATES_SIGNING_KEY' ) ), -1, PREG_SPLIT_NO_EMPTY );
if ( ! $righe ) {
	firma_errore( 'Secret UPDATES_SIGNING_KEY mancante: senza firma non si rilascia.' );
}

$info = json_decode( (string) file_get_contents( $json ), true );
if ( ! is_array( $info ) || empty( $info['version'] ) || ! is_file( $zip ) ) {
	firma_errore( 'info.json o zip non validi.' );
}
$info['sha256']     = hash_file( 'sha256', $zip );
$info['signatures'] = array();
$messaggio          = ACME_Firma_V1::messaggio( $tipo, $slug, $info['version'], $info['sha256'] );
foreach ( $righe as $riga ) {
	$seme = base64_decode( $riga, true );
	if ( false === $seme || 32 !== strlen( $seme ) ) {
		firma_errore( 'UPDATES_SIGNING_KEY non è nel formato atteso (base64 di 32 byte).' );
	}
	$coppia               = sodium_crypto_sign_seed_keypair( $seme );
	$info['signatures'][] = base64_encode( sodium_crypto_sign_detached( $messaggio, sodium_crypto_sign_secretkey( $coppia ) ) );
}

if ( ! ACME_Firma_V1::valida( $info, $tipo, $slug, $chiavi ) ) {
	firma_errore( 'La firma non corrisponde alle chiavi pubbliche in ' . basename( $pubbliche ) . ': i siti la rifiuterebbero.' );
}
file_put_contents( $json, json_encode( $info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
echo "Firmato: $slug {$info['version']} {$info['sha256']}\n";
