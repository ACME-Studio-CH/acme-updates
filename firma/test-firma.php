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
	file_put_contents( $f, t_cifra( $GLOBALS['t_server'][ $url ] ?? '' ) );
	$GLOBALS['t_scaricati'][] = $f;
	return $f;
}

/* Il minimo di WordPress per leggere dal server finto */
define( 'HOUR_IN_SECONDS', 3600 );
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MB_IN_BYTES', 1048576 );
$t_opzioni = array();
$t_web     = array();
$t_visite  = array();
function is_multisite() {
	return false;
}
function get_option( $n ) {
	return 'home' === $n ? $GLOBALS['t_home'] : ( 'siteurl' === $n ? ( $GLOBALS['t_bacheca'] ?? $GLOBALS['t_home'] ) : false );
}
$t_home = 'https://uno.ch';
function get_site_option( $n, $d = false ) {
	return $GLOBALS['t_opzioni'][ $n ] ?? $d;
}
function get_site_transient( $n ) {
	return $GLOBALS['t_opzioni'][ "_t_$n" ] ?? false;
}
function set_site_transient( $n, $v, $s = 0 ) {
	$GLOBALS['t_opzioni'][ "_t_$n" ] = $v;
}
function wp_remote_get( $url, $a = array() ) {
	$GLOBALS['t_visite'][] = $url;
	return $GLOBALS['t_web'][ $url ] ?? new WP_Error( 'rete' );
}
function wp_remote_retrieve_response_code( $r ) {
	return 200;
}
function wp_remote_retrieve_body( $r ) {
	return $r;
}
function esc_url_raw( $u, $p = null ) {
	return 0 === strpos( $u, 'https://' ) ? $u : '';
}
function wp_kses_post( $t ) {
	return strip_tags( $t, '<p><ul><li><h4>' );
}
function sanitize_key( $t ) {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $t ) );
}

$t_chiave = str_repeat( 'k', 32 );
function t_cifra( $testo ) {
	$nonce = random_bytes( 24 );
	return $nonce . sodium_crypto_secretbox( $testo, $nonce, $GLOBALS['t_cifra_con'] ?? $GLOBALS['t_chiave'] );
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
	$info = array( 'version' => $versione, 'download_url' => 'https://u.test/prova/p.zip', 'sha256' => $sha, 'signatures' => array(), 'chiave' => base64_encode( $GLOBALS['t_chiave'] ) );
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
$prova = function ( $info, $zip, $extra = array( 'plugin' => 'prova/prova.php' ), $pacchetto = 'acme-firma:plugin/prova', $risposta = false ) use ( $pub, $vecchia ) {
	$GLOBALS['t_server']    = array( 'https://u.test/prova/p.zip' => $zip );
	$GLOBALS['t_scaricati'] = array();
	$p                      = array(
		'tipo'     => 'plugin',
		'nome'     => 'Prova',
		'slug'     => 'prova',
		'id'       => 'prova/prova.php',
		'versione' => '1.1.0',
		'chiavi'   => array( $pub( $vecchia ) ),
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
t_firma( 'controlla dal segnaposto anche senza nome del plugin', 'acme_firma' === $codice( $prova( null, 'zip', array() ) ) );
t_firma( 'non tocca gli altri plugin', false === $prova( null, 'zip', array( 'plugin' => 'altro/altro.php' ), 'https://downloads.wordpress.org/altro.zip' ) );
t_firma( 'non tocca lo zip caricato a mano', false === $prova( null, 'zip', array( 'type' => 'plugin' ), '/tmp/caricato.zip' ) );

$t_cifra_con = str_repeat( 'x', 32 );
t_firma( 'rifiuta uno zip cifrato con un\'altra chiave', 'acme_firma_zip' === $codice( $prova( $buono, 'zip' ) ) );
$t_cifra_con = null;

t_firma( 'a prodotto spento WordPress non ha un indirizzo da scaricare', ! preg_match( '!^(https?|ftp)://!i', ACME_Firma_V1::pacchetto( 'plugin', 'prova' ) ) );

/* Dati ripuliti */
$u_dati  = 'https://u.test/p/aa/dati.bin';
$sporco  = array(
	'download_url' => 'https://u.test/p/aa/' . str_repeat( 'a', 32 ) . '.bin',
	'name'         => '<script>x</script>',
	'requires_php' => '7.4<img src=x onerror=alert(1)>',
	'requires'     => '6.0',
	'homepage'     => 'javascript:alert(1)',
	'last_updated' => '2027-01-01 10:00:00',
	'sections'     => array( 'changelog' => '<p>ok</p><script>x</script>' ),
) + $buono;
$pulito  = ACME_Firma_V1::dati( t_cifra( json_encode( $sporco ) ), $t_chiave, $u_dati );
t_firma( 'dati: firma ancora valida', $ok( $pulito ) );
t_firma( 'dati: niente codice nei campi non firmati', ! isset( $pulito['name'] ) && '' === $pulito['requires_php'] && '6.0' === $pulito['requires'] && '' === $pulito['homepage'] && false === strpos( $pulito['sections']['changelog'], '<script' ) );
t_firma( 'dati: non legge in chiaro', null === ACME_Firma_V1::dati( json_encode( $sporco ), $t_chiave, $u_dati ) );
t_firma( 'dati: non legge con un\'altra chiave', null === ACME_Firma_V1::dati( t_cifra( json_encode( $sporco ) ), str_repeat( 'z', 32 ), $u_dati ) );
foreach ( array( 'https://altro.test/p/aa/' . str_repeat( 'a', 32 ) . '.bin', 'https://u.test/p/bb/' . str_repeat( 'a', 32 ) . '.bin', 'https://u.test/p/aa/../bb.bin' ) as $fuori ) {
	t_firma( "dati: rifiuta lo zip fuori dalla cartella ($fuori)", null === ACME_Firma_V1::dati( t_cifra( json_encode( array( 'download_url' => $fuori ) + $sporco ) ), $t_chiave, $u_dati ) );
}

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

/* Licenze: creazione, pubblicazione, lettura dal sito, revoca, cambio di chiave */
$riserva = dirname( $firma_f ) . '/riserva.php';
$esegui  = function ( $argomenti, $segreti, $sito = '', $domini = '' ) use ( $riserva ) {
	putenv( 'UPDATES_SIGNING_KEY=' . implode( "\n", array_map( 'base64_encode', $segreti ) ) );
	putenv( "LICENZA_SITO=$sito" );
	putenv( "LICENZA_DOMINI=$domini" );
	$righe = array();
	exec( implode( ' ', array_map( 'escapeshellarg', array_merge( array( PHP_BINARY, $riserva ), $argomenti ) ) ) . ' 2>&1', $righe, $esito );
	putenv( 'UPDATES_SIGNING_KEY' );
	$GLOBALS['t_uscita'] = implode( "\n", $righe );
	return 0 === $esito;
};
$reg     = "$dir/registro.bin";
$rie     = "$dir/riepilogo.md";
$id      = str_repeat( 'c', 32 );
$base    = 'https://u.test/p';
$licenza = function ( $sito, $segreti, $domini = '' ) use ( $esegui, $reg, $rie ) {
	$fatto = $esegui( array( 'licenza', 'crea', $reg, $rie ), $segreti, $sito, $domini );
	return $fatto && preg_match( '/ACME-[0-9A-F-]+/', file_get_contents( $rie ), $m ) ? $m[0] : null;
};
/* Che cosa vede un sito con questo codice */
$sito    = function ( $codice, $home = null ) use ( $dir, $id, $base ) {
	$GLOBALS['t_home']    = $home ?? ( $codice === $GLOBALS['due'] ? 'https://due.ch' : 'https://uno.ch' );
	$GLOBALS['t_opzioni'] = array( 'acme_licenza' => $codice );
	$GLOBALS['t_visite']  = array();
	$GLOBALS['t_web']     = array();
	foreach ( array_merge( glob( "$dir/p/*.bin" ), glob( "$dir/p/*/*.bin" ) ) as $f ) {
		$GLOBALS['t_web'][ $base . substr( $f, strlen( "$dir/p" ) ) ] = file_get_contents( $f );
	}
	return ACME_Firma_V1::leggi( "$base/$id/dati.bin", 'prova_info' );
};
$solo    = array( $vecchia );
$firma( base64_encode( $vecchia ) );
$pubblica = array( 'pubblica', $id, "$dir/p.zip", "$dir/info.json", "$dir/p", $base );
t_firma( 'licenze: si pubblica anche prima della prima licenza', $esegui( $pubblica, $solo ) );
$uno = $licenza( 'uno.ch', $solo );
t_firma( 'licenze: il codice non finisce nei messaggi della Action', $uno && '' === $t_uscita );
$due = $licenza( 'due.ch', $solo );
t_firma( 'licenze: codici diversi', $uno && $due && $uno !== $due );
t_firma( 'licenze: un solo codice attivo per sito', ! $esegui( array( 'licenza', 'crea', $reg, $rie ), $solo, 'UNO.ch' ) );
t_firma( 'licenze: rifiuta nomi strani', ! $esegui( array( 'licenza', 'crea', $reg, $rie ), $solo, "a|b\n# x" ) );
t_firma( 'licenze: registro illeggibile senza chiave', false === strpos( file_get_contents( $reg ), 'uno.ch' ) );
t_firma( 'licenze: aggiorna il server', $esegui( array( 'canale', $reg, "$dir/p" ), $solo ) );
t_firma( 'licenze: il numero di buste non dice quante sono', 64 * 72 === filesize( "$dir/p/chiavi.bin" ) );
$info = $sito( $uno );
t_firma( 'sito con licenza: dati firmati', $ok( $info ) && 'attiva' === $t_opzioni['_t_acme_licenza_stato'] );
t_firma( 'sito con licenza: zip leggibile', 'zip' === ACME_Firma_V1::apri( file_get_contents( "$dir/p/" . substr( $info['download_url'], strlen( "$base/" ) ) ), base64_decode( $info['chiave'] ) ) );
t_firma( 'sito con licenza: codice in minuscolo e con spazi', $ok( $sito( ' ' . strtolower( $uno ) . ' ' ) ) );
foreach ( array( 'https://www.uno.ch', 'http://UNO.ch:8080/blog', 'https://dev.uno.ch', 'https://a.b.uno.ch' ) as $h ) {
	t_firma( "dominio: vale anche $h", $ok( $sito( $uno, $h ) ) );
}
foreach ( array( 'https://due.ch', 'https://finto-uno.ch', 'https://uno.ch.altro.ch', 'https://ch', '' ) as $h ) {
	t_firma( "dominio: codice copiato su $h", null === $sito( $uno, $h ) && 'non_attiva' === $t_opzioni['_t_acme_licenza_stato'] );
}
$tre = $licenza( 'https://www.tre.ch/', $solo, '*.tre.com, tre.ch' );
$esegui( array( 'canale', $reg, "$dir/p" ), $solo );
t_firma( 'dominio: più domini con lo stesso codice', $ok( $sito( $tre, 'https://tre.ch' ) ) && $ok( $sito( $tre, 'https://dev.tre.com' ) ) );
t_firma( 'dominio: *.ch rifiutato', ! $licenza( '*.ch', $solo ) );
$sotto = $licenza( 'shop.sei.ch', $solo );
$esegui( array( 'canale', $reg, "$dir/p" ), $solo );
t_firma( 'dominio: la licenza di un sottodominio non vale per il dominio', $ok( $sito( $sotto, 'https://shop.sei.ch' ) ) && null === $sito( $sotto, 'https://sei.ch' ) );
t_firma( 'dominio: cambio senza codice nuovo', $esegui( array( 'licenza', 'domini', $reg, $rie ), $solo, 'tre.com', 'nuovo.ch' ) && $esegui( array( 'canale', $reg, "$dir/p" ), $solo ) && $ok( $sito( $tre, 'https://nuovo.ch' ) ) && null === $sito( $tre, 'https://tre.ch' ) );
t_firma( 'dominio: non si prende quello di un\'altra licenza', ! $esegui( array( 'licenza', 'domini', $reg, $rie ), $solo, 'nuovo.ch', 'nuovo.ch due.ch' ) && ! $licenza( 'quinto.ch', $solo, 'due.ch' ) );
$t_bacheca = 'https://altrove.ch/wp';
t_firma( 'dominio: cambiare solo l\'indirizzo pubblico non basta', null === $sito( $due, 'https://due.ch' ) && 'non_attiva' === $t_opzioni['_t_acme_licenza_stato'] );
$t_bacheca = 'https://wp.due.ch';
t_firma( 'dominio: bacheca su un altro indirizzo coperto', $ok( $sito( $due, 'https://due.ch' ) ) );
unset( $t_bacheca );
t_firma( 'dominio: cambio senza elenco nuovo rifiutato', ! $esegui( array( 'licenza', 'domini', $reg, $rie ), $solo, 'nuovo.ch' ) );
$sito( $due );
$t_web     = array();
$t_visite  = array();
$t_opzioni = array( 'acme_licenza' => $due );
ACME_Firma_V1::leggi( "$base/$id/dati.bin", 'prodotto_a' );
ACME_Firma_V1::leggi( "$base/$id/dati.bin", 'prodotto_b' );
t_firma( 'server fermo: aspetta un prodotto solo, non tutti', 1 === count( $t_visite ) );
t_firma( 'sito senza licenza: nessuna richiesta', null === $sito( '' ) && ! $t_visite );
$sbagliato = substr( $uno, 0, -1 ) . ( '0' === substr( $uno, -1 ) ? '1' : '0' );
t_firma( 'codice con un errore: riconosciuto subito', null === $sito( $sbagliato ) && ! $t_visite );
$vecchie_buste = file_get_contents( "$dir/p/chiavi.bin" );
t_firma( 'revoca: nome sconosciuto', ! $esegui( array( 'licenza', 'revoca', $reg, $rie ), $solo, 'tre.ch' ) );
t_firma( 'revoca: fatta', $esegui( array( 'licenza', 'revoca', $reg, $rie ), $solo, 'uno.ch' ) && $esegui( array( 'canale', $reg, "$dir/p" ), $solo ) );
t_firma( 'revoca: il sito revocato non legge più', null === $sito( $uno ) && 'non_attiva' === $t_opzioni['_t_acme_licenza_stato'] );
t_firma( 'revoca: l\'altro sito continua', $ok( $sito( $due ) ) );
$nuove_buste = file_get_contents( "$dir/p/chiavi.bin" );
file_put_contents( "$dir/p/chiavi.bin", $vecchie_buste );
t_firma( 'revoca: le buste vecchie non aprono i dati nuovi', null === $sito( $uno ) );
file_put_contents( "$dir/p/chiavi.bin", $nuove_buste );
t_firma( 'revoca interrotta: la completa la licenza successiva', $licenza( 'quattro.ch', $solo ) && $esegui( array( 'licenza', 'revoca', $reg, $rie ), $solo, 'quattro.ch' ) && $licenza( 'cinque.ch', $solo ) && $esegui( array( 'canale', $reg, "$dir/p" ), $solo ) && $nuove_buste !== file_get_contents( "$dir/p/chiavi.bin" ) );
$dopo = file_get_contents( "$dir/p/chiavi.bin" );
file_put_contents( "$dir/p/chiavi.bin", $nuove_buste );
t_firma( 'ogni modifica cambia la chiave del canale', null === $sito( $due ) );
file_put_contents( "$dir/p/chiavi.bin", $dopo );
t_firma( 'revoca: vale anche per i rilasci successivi', $esegui( $pubblica, $solo ) && null === $sito( $uno ) && $ok( $sito( $due ) ) );
t_firma( 'revoca: resta un solo zip per prodotto', 2 === count( glob( "$dir/p/$id/*.bin" ) ) );
$esegui( array( 'licenza', 'elenco', $reg, $rie ), $solo );
$elenco = file_get_contents( $rie );
t_firma( 'elenco: nomi e stato, senza codici', strpos( $elenco, 'uno.ch' ) && strpos( $elenco, 'revocata il' ) && strpos( $elenco, 'due.ch' ) && false === strpos( $elenco, 'ACME-' ) );
t_firma( 'chiave di firma diversa: si ferma', ! $esegui( $pubblica, array( $nuova ) ) && ! $esegui( array( 'licenza', 'elenco', $reg, $rie ), array( $nuova ) ) );
$tutte = array( $vecchia, $nuova );
t_firma( 'cambio di chiave: con due righe si rinnova tutto', $esegui( array( 'licenza', 'elenco', $reg, $rie ), $tutte ) && $esegui( array( 'canale', $reg, "$dir/p" ), $tutte ) );
t_firma( 'cambio di chiave: poi basta la nuova e le licenze restano', $esegui( array( 'canale', $reg, "$dir/p" ), array( $nuova ) ) && $ok( $sito( $due ) ) );
file_put_contents( "$dir/p.zip", 'altro' );
t_firma( 'pubblica: rifiuta uno zip non firmato', ! $esegui( $pubblica, array( $nuova ) ) );
t_firma( 'senza secret si ferma', ! $esegui( array( 'canale', $reg, "$dir/p" ), array() ) );
array_map( 'unlink', array_merge( glob( "$dir/p/$id/*" ), glob( "$dir/p/*.bin" ) ) );
rmdir( "$dir/p/$id" );
rmdir( "$dir/p" );
array_map( 'unlink', glob( "$dir/*" ) );
rmdir( $dir );

echo $t_errori ? "Firma: $t_errori errori su $t_fatti controlli\n" : "Firma: tutto bene, $t_fatti controlli\n";
exit( $t_errori ? 1 : 0 );
