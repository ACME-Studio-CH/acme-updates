<?php
/**
 * Chiavi pubbliche con cui si verificano gli aggiornamenti (Ed25519, 32 byte in base64).
 *
 * Qui vanno solo chiavi PUBBLICHE. Quella privata sta nel secret UPDATES_SIGNING_KEY e nella copia di riserva.
 * Finché l'elenco è vuoto nessun aggiornamento automatico viene accettato.
 * Cambio di chiave: vedi firma/README.md nella repo acme-updates.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'ox3v+jjWQVf2vvCwnun/uZPm+1w1BCnP0lXJprmPU6I=', // 2027-01
);
