# Firma degli aggiornamenti

I siti installano un aggiornamento automatico solo se è firmato con la chiave di ACME Studio. Chi entrasse nel server degli aggiornamenti, o rubasse il token di pubblicazione, non potrebbe far installare un suo pacchetto.

**Base legale:** misura tecnica adeguata al rischio, art. 8 nLPD e art. 3 OPDa.

## Una volta sola

1. Scarica [`genera-chiave.html`](genera-chiave.html) e aprilo **dal tuo computer** con Safari, Chrome o Firefox aggiornati. Non usarlo da un indirizzo web: se il server fosse violato, la pagina potrebbe essere stata cambiata.
2. Premi **Crea la chiave** e salva la **chiave privata** nel gestore di password. È la copia di riserva.
3. In ogni repo che pubblica aggiornamenti: **Settings > Secrets and variables > Actions > New repository secret**, nome `UPDATES_SIGNING_KEY`, valore la chiave privata.
   - [acme-consent-wp](https://github.com/ACME-Studio-CH/acme-consent-wp/settings/secrets/actions/new)
   - [acme-seo-wp](https://github.com/ACME-Studio-CH/acme-seo-wp/settings/secrets/actions/new)
   - [acme-elementor-suite-wp](https://github.com/ACME-Studio-CH/acme-elementor-suite-wp/settings/secrets/actions/new)
   - [acme-content-types-wp](https://github.com/ACME-Studio-CH/acme-content-types-wp/settings/secrets/actions/new)
   - [acme-superadmin-mcp-wp](https://github.com/ACME-Studio-CH/acme-superadmin-mcp-wp/settings/secrets/actions/new)
   - [acme-wp-theme](https://github.com/ACME-Studio-CH/acme-wp-theme/settings/secrets/actions/new)
4. La **chiave pubblica** va in `chiavi-firma.php` di ogni prodotto: `return array( 'CHIAVE_PUBBLICA' );`. Si può mandare in chat.

La chiave privata non va mai in chat, email, commit, file del progetto o issue.

## A ogni rilascio

È automatico. Il tag `vX.Y.Z` avvia la GitHub Action del prodotto, che crea lo zip, lo firma, controlla la firma con la chiave pubblica che va sui siti e pubblica. Se il secret manca o non corrisponde, il rilascio si ferma prima di pubblicare.

I siti con una versione precedente alla firma vanno aggiornati una volta a mano con lo zip: la versione vecchia non controlla nulla.

## Che cosa controlla il sito

Prima di proporre l'aggiornamento, e di nuovo prima di aprire lo zip scaricato:

- firma Ed25519 valida, con una delle chiavi pubbliche nel prodotto installato;
- stesso tipo, stesso prodotto e versione più recente di quella installata;
- SHA-256 dello zip uguale a quello firmato.

Se qualcosa non torna non installa nulla e mostra un avviso. Lo zip caricato a mano dalla bacheca non passa da questo controllo.

## Cambiare chiave

1. Crea la nuova chiave. Nei prodotti metti **tutte e due** le chiavi pubbliche in `chiavi-firma.php`.
2. Nei secret metti **due righe**: la chiave vecchia e la nuova. Ogni rilascio avrà due firme, quindi lo accettano sia i siti fermi alla chiave vecchia sia quelli già passati.
3. Quando tutti i siti hanno una versione con la chiave nuova, togli la vecchia dal secret e da `chiavi-firma.php`.

**Chiave rubata:** sostituiscila subito nei secret e in `chiavi-firma.php` solo con la nuova, e aggiorna i siti **a mano** con lo zip. Finché un sito ha la chiave vecchia, si fida di chi l'ha rubata: con l'accesso al server potrebbe proporgli un pacchetto.

**Chiave persa:** i siti rifiutano gli aggiornamenti firmati con una chiave nuova. Servono lo zip a mano e una chiave nuova.

## Che cosa non copre

- Chi può modificare il codice o le Action nelle repo dei prodotti può far firmare ciò che vuole: servono verifica in due passaggi su GitHub e pochi accessi.
- Chi controlla il server può nascondere un aggiornamento, ma non sostituirlo.

## File

| File | A cosa serve |
|---|---|
| `class-acme-firma.php` | verifica sul sito, identico in tutti i prodotti (`includes/` o `inc/`) |
| `chiavi-firma.php` | elenco delle chiavi pubbliche, uguale in tutti i prodotti |
| `firma.php` | firma durante il rilascio (`bin/firma.php`) |
| `test-firma.php` | test (`tests/firma.php`) |
| `genera-chiave.html` | crea la coppia di chiavi nel browser, senza connessioni |

Se cambia il comportamento di `class-acme-firma.php`, cambia anche il nome della classe (`V2`) e si aggiorna in tutti i prodotti.
