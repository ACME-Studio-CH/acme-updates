<?php
/**
 * Test della firma degli aggiornamenti, senza WordPress: php tests/firma.php
 * File identico in tutte le repo (originale in acme-updates, firma/test-firma.php).
 * Usa chiavi create al momento, mai quelle vere.
 */

define( 'ABSPATH', __DIR__ );

class WP_Error {
	public $code;
	public function __construct( $code = '', $message = '' ) {
		$this->code = $code;
	}
}
function is_wp_error( $v ) {
	return $v instanceof WP_Error;
}
function wp_delete_file( $f ) {
	unlink( $f );
}
function download_url( $url, $timeout = 300 ) {
	$f = tempnam( sys_get_temp_dir(), 'acme' );
	file_put_contents( $f, $GLOBALS['t_server'][ $url ] ?? '' );
	$GLOBALS['t_scaricati'][] = $f;
	return $f;
}

$radice = dirname( __DIR__ );
$trova  = function ( $nome ) use ( $radice ) {
	foreach ( array( 'includes', 'inc', 'firma' ) as $c ) {
		if ( is_file( "$radice/$c/$nome" ) ) {
			return "$radice/$c/$nome";
		}
	}
	exit( "Manca $nome\n" );
};
$classe   = $trova( 'class-acme-firma.php' );
$chiavi_f = $trova( 'chiavi-firma.php' );
$firma_f  = is_file( "$radice/bin/firma.php" ) ? "$radice/bin/firma.php" : "$radice/firma/firma.php";
require $classe;

$t_errori = 0;
$t_fatti  = 0;
function t_firma( $nome, $ok ) {
	$GLOBALS['t_fatti']++;
	if ( ! $ok ) {
		$GLOBALS['t_errori']++;
		echo "ERRORE firma: $nome\n";
	}
}

$vecchia = str_repeat( 'a', 32 );
$nuova   = str_repeat( 'b', 32 );
$pub     = function ( $seme ) {
	return base64_encode( sodium_crypto_sign_publickey( sodium_crypto_sign_seed_keypair( $seme ) ) );
};
$crea    = function ( $zip, $versione = '1.2.0', $slug = 'prova', $tipo = 'plugin', $semi = null ) use ( $vecchia ) {
	$sha  = hash( 'sha256', $zip );
	$info = array( 'version' => $versione, 'download_url' => 'https://u.test/prova/p.zip', 'sha256' => $sha, 'signatures' => array() );
	foreach ( $semi ? $semi : array( $vecchia ) as $s ) {
		$info['signatures'][] = base64_encode( sodium_crypto_sign_detached( ACME_Firma_V1::messaggio( $tipo, $slug, $versione, $sha ), sodium_crypto_sign_secretkey( sodium_crypto_sign_seed_keypair( $s ) ) ) );
	}
	return $info;
};
$ok      = function ( $info, $chiavi = null ) use ( $pub, $vecchia ) {
	return ACME_Firma_V1::valida( $info, 'plugin', 'prova', null === $chiavi ? array( $pub( $vecchia ) ) : $chiavi );
};

/* Firma */
$buono = $crea( 'zip' );
t_firma( 'valida', $ok( $buono ) );
t_firma( 'nessuna chiave pubblica', ! $ok( $buono, array() ) );
t_firma( 'chiave di altri', ! $ok( $buono, array( $pub( $nuova ) ) ) );
t_firma( 'chiave pubblica malformata', ! $ok( $buono, array( 'x', '', null ) ) );
t_firma( 'senza firme', ! $ok( array_diff_key( $buono, array( 'signatures' => 1 ) ) ) );
t_firma( 'firme vuote', ! $ok( array( 'signatures' => array() ) + $buono ) );
t_firma( 'firme malformate', ! $ok( array( 'signatures' => array( '', 'zz', null, array() ) ) + $buono ) );
t_firma( 'versione cambiata', ! $ok( array( 'version' => '9.0.0' ) + $buono ) );
t_firma( 'versione con riga in più', ! $ok( array( 'version' => "1.2.0\n" ) + $buono ) );
t_firma( 'hash cambiato', ! $ok( array( 'sha256' => hash( 'sha256', 'altro' ) ) + $buono ) );
t_firma( 'altro prodotto', ! $ok( $crea( 'zip', '1.2.0', 'altro' ) ) );
t_firma( 'altro tipo', ! $ok( $crea( 'zip', '1.2.0', 'prova', 'theme' ) ) );
t_firma( 'non è un elenco', ! $ok( null ) && ! $ok( 'x' ) );

/* Cambio di chiave: doppia firma accettata da chi ha solo la vecchia e da chi ha solo la nuova */
$doppia = $crea( 'zip', '1.2.0', 'prova', 'plugin', array( $vecchia, $nuova ) );
t_firma( 'doppia firma, sito con chiave vecchia', $ok( $doppia ) );
t_firma( 'doppia firma, sito con chiave nuova', $ok( $doppia, array( $pub( $nuova ) ) ) );

/* Installazione */
$prova = function ( $info, $zip, $extra = array( 'plugin' => 'prova/prova.php' ), $pacchetto = 'https://u.test/prova/p.zip', $risposta = false ) use ( $pub, $vecchia ) {
	$GLOBALS['t_server']    = array( 'https://u.test/prova/p.zip' => $zip );
	$GLOBALS['t_scaricati'] = array();
	$p                      = array(
		'tipo'     => 'plugin',
		'nome'     => 'Prova',
		'slug'     => 'prova',
		'id'       => 'prova/prova.php',
		'versione' => '1.1.0',
		'chiavi'   => array( $pub( $vecchia ) ),
		'url'      => function () {
			return 'https://u.test/prova/info.json';
		},
		'leggi'    => function () use ( $info ) {
			return $info;
		},
	);
	return ACME_Firma_V1::scarica( $p, $risposta, $pacchetto, $extra );
};
$codice = function ( $r ) {
	return is_wp_error( $r ) ? $r->code : $r;
};

$f = $prova( $buono, 'zip' );
t_firma( 'installa lo zip firmato', is_string( $f ) && 'zip' === file_get_contents( $f ) );
is_string( $f ) && unlink( $f );
t_firma( 'rifiuta lo zip alterato', 'acme_firma_zip' === $codice( $prova( $buono, 'zip cattivo' ) ) );
t_firma( 'cancella lo zip alterato', ! file_exists( $t_scaricati[0] ) );
t_firma( 'rifiuta senza firma', 'acme_firma' === $codice( $prova( array( 'signatures' => array() ) + $buono, 'zip' ) ) && ! $t_scaricati );
t_firma( 'rifiuta se il server non risponde', 'acme_firma' === $codice( $prova( null, 'zip' ) ) );
t_firma( 'rifiuta la stessa versione', 'acme_firma_versione' === $codice( $prova( $crea( 'zip', '1.1.0' ), 'zip' ) ) );
t_firma( 'rifiuta una versione vecchia firmata', 'acme_firma_versione' === $codice( $prova( $crea( 'zip', '1.0.0' ), 'zip' ) ) );
t_firma( 'controlla anche un pacchetto da un altro indirizzo', 'acme_firma' === $codice( $prova( null, 'zip', array( 'plugin' => 'prova/prova.php' ), 'https://altro.test/x.zip' ) ) );
t_firma( 'controlla anche una risposta già data da altri', 'acme_firma' === $codice( $prova( null, 'zip', array( 'plugin' => 'prova/prova.php' ), 'https://u.test/prova/p.zip', '/tmp/x.zip' ) ) );
t_firma( 'controlla dall\'indirizzo anche senza nome del plugin', 'acme_firma' === $codice( $prova( null, 'zip', array() ) ) );
t_firma( 'non tocca gli altri plugin', false === $prova( null, 'zip', array( 'plugin' => 'altro/altro.php' ), 'https://downloads.wordpress.org/altro.zip' ) );
t_firma( 'non tocca lo zip caricato a mano', false === $prova( null, 'zip', array( 'type' => 'plugin' ), '/tmp/caricato.zip' ) );

/* Chiavi pubblicate: solo chiavi valide */
foreach ( require $chiavi_f as $c ) {
	t_firma( 'chiave pubblica in chiavi-firma.php', 32 === strlen( (string) base64_decode( $c, true ) ) );
}

/* Programma che firma */
$dir = sys_get_temp_dir() . '/acme-firma-' . getmypid();
mkdir( $dir );
file_put_contents( "$dir/p.zip", 'zip' );
file_put_contents( "$dir/chiavi.php", '<?php return ' . var_export( array( $pub( $vecchia ) ), true ) . ';' );
$firma = function ( $segreto ) use ( $dir, $firma_f, $classe ) {
	file_put_contents( "$dir/info.json", '{"version":"1.2.0"}' );
	putenv( 'UPDATES_SIGNING_KEY=' . $segreto );
	$cmd = array_map( 'escapeshellarg', array( PHP_BINARY, $firma_f, 'plugin', 'prova', "$dir/p.zip", "$dir/info.json", $classe, "$dir/chiavi.php" ) );
	exec( implode( ' ', $cmd ) . ' 2>&1', $righe, $esito );
	putenv( 'UPDATES_SIGNING_KEY' );
	return array( $esito, implode( "\n", $righe ), json_decode( file_get_contents( "$dir/info.json" ), true ) );
};
$r = $firma( base64_encode( $vecchia ) );
t_firma( 'programma: firma accettata', 0 === $r[0] && $ok( $r[2] ) );
t_firma( 'programma: non mostra la chiave', false === strpos( $r[1], base64_encode( $vecchia ) ) );
$r = $firma( base64_encode( $vecchia ) . "\n" . base64_encode( $nuova ) );
t_firma( 'programma: due chiavi, due firme', 0 === $r[0] && 2 === count( $r[2]['signatures'] ) );
$r = $firma( base64_encode( $nuova ) );
t_firma( 'programma: chiave diversa da quella pubblica', 1 === $r[0] && ! isset( $r[2]['signatures'] ) );
t_firma( 'programma: senza chiave', 1 === $firma( '' )[0] );
t_firma( 'programma: chiave malformata', 1 === $firma( 'abc' )[0] );
array_map( 'unlink', glob( "$dir/*" ) );
rmdir( $dir );

echo $t_errori ? "Firma: $t_errori errori su $t_fatti controlli\n" : "Firma: tutto bene, $t_fatti controlli\n";
exit( $t_errori ? 1 : 0 );
