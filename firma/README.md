# Firma degli aggiornamenti

I siti installano un aggiornamento automatico solo se è firmato con la chiave di ACME Studio. Chi entrasse nel server degli aggiornamenti, o rubasse il token di pubblicazione, non potrebbe far installare un suo pacchetto.

**Base legale:** misura tecnica adeguata al rischio, art. 8 nLPD e art. 3 OPDa.

## Una volta sola

1. Scarica [`genera-chiave.html`](genera-chiave.html) e aprilo **dal tuo computer** con Safari, Chrome o Firefox aggiornati. Non usarlo da un indirizzo web: se il server fosse violato, la pagina potrebbe essere stata cambiata.
2. Premi **Crea la chiave** e salva la **chiave privata** nel gestore di password. È la copia di riserva.
3. In ogni repo che pubblica aggiornamenti: **Settings > Secrets and variables > Actions > New repository secret**, nome `UPDATES_SIGNING_KEY`, valore la chiave privata.
4. La **chiave pubblica** va in `chiavi-firma.php` di ogni prodotto: `return array( 'CHIAVE_PUBBLICA' );`. Si può mandare in chat.

La chiave privata non va mai in chat, email, commit, file del progetto o issue.

## A ogni rilascio

È automatico. Il tag `vX.Y.Z` avvia la GitHub Action del prodotto, che crea lo zip, lo firma, lo cifra, controlla la firma con la chiave pubblica che va sui siti e pubblica. Se il secret manca o non corrisponde, il rilascio si ferma prima di pubblicare.

I siti con una versione precedente alla firma vanno aggiornati una volta a mano con lo zip: la versione vecchia non controlla nulla.

## Che cosa controlla il sito

Prima di proporre l'aggiornamento, e di nuovo prima di aprire lo zip scaricato:

- firma Ed25519 valida, con una delle chiavi pubbliche nel prodotto installato;
- stesso tipo, stesso prodotto e versione più recente di quella installata;
- SHA-256 dello zip uguale a quello firmato.

Se qualcosa non torna non installa nulla e mostra un avviso. Lo zip caricato a mano dalla bacheca non passa da questo controllo.

## Download riservati

Il server è pubblico, quindi i file sono cifrati (XSalsa20-Poly1305) e hanno nomi neutri. La chiave di lettura è diversa per ogni prodotto e si ricava da `UPDATES_SIGNING_KEY` (HKDF): non serve un altro secret, e da quella di lettura non si risale a quella di firma. Il rilascio la mette nello zip (`chiave-lettura.php`), mai in Git.

- Il primo zip va preso dalla release su GitHub e installato a mano. Uno zip fatto sul proprio computer non si aggiorna da solo.
- Le repo dei prodotti devono restare **private**: lo zip della release contiene la chiave di lettura.
- Chi ha accesso ai file di un sito può ricavare la chiave e leggere le versioni successive di quel prodotto. Non può pubblicarne.
- Non si può escludere un solo sito. Per farlo: togliere il prodotto da quel sito, oppure chiave nuova **senza** doppia riga nel secret e zip a mano sugli altri siti.

## Cambiare chiave

1. Crea la nuova chiave. Nei prodotti metti **tutte e due** le chiavi pubbliche in `chiavi-firma.php`.
2. Nei secret metti **due righe**: la chiave vecchia e la nuova. Ogni rilascio avrà due firme, quindi lo accettano sia i siti fermi alla chiave vecchia sia quelli già passati.
3. Quando tutti i siti hanno una versione con la chiave nuova, togli la vecchia dal secret e da `chiavi-firma.php`, e cancella da `p/` le cartelle che non si aggiornano più.

L'ordine delle righe conta: la nuova va per ultima, perché è quella che entra negli zip.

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
| `riserva.php` | crea la chiave di lettura e cifra i file (`bin/riserva.php`) |
| `test-firma.php` | test (`tests/firma.php`) |
| `genera-chiave.html` | crea la coppia di chiavi nel browser, senza connessioni |

Se cambia il comportamento di `class-acme-firma.php`, cambia anche il nome della classe (`V2`) e si aggiorna in tutti i prodotti.
