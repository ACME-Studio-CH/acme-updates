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

È automatico. Il tag `vX.Y.Z` avvia la GitHub Action del prodotto, che crea lo zip, lo firma, controlla la firma con la chiave pubblica che va sui siti, lo cifra e lo pubblica. Se il secret manca o non corrisponde, il rilascio si ferma prima di pubblicare.

I siti con una versione precedente alla firma vanno aggiornati una volta a mano con lo zip: la versione vecchia non controlla nulla.

## Che cosa controlla il sito

Prima di proporre l'aggiornamento, e di nuovo prima di aprire lo zip scaricato:

- firma Ed25519 valida, con una delle chiavi pubbliche nel prodotto installato;
- stesso tipo, stesso prodotto e versione più recente di quella installata;
- SHA-256 dello zip uguale a quello firmato.

Se qualcosa non torna non installa nulla e mostra un avviso. Lo zip caricato a mano dalla bacheca non passa da questo controllo.

## Licenze

Il server è pubblico, quindi i file sono cifrati (XSalsa20-Poly1305) e hanno nomi casuali. Li apre solo un sito con una **licenza attiva** per il suo dominio: una per sito, valida per tutti i prodotti, inserita una volta in Impostazioni > Licenza ACME.

- `chiavi.bin` contiene una busta per ogni dominio con licenza attiva, in ordine casuale e con riempitivi: non si vede quante sono né di chi.
- Revocare cambia la chiave del canale e toglie la busta di quel sito. Gli altri continuano senza fare nulla.
- Licenza assente, revocata o server fermo: si fermano solo gli aggiornamenti, mai il prodotto o il sito.
- L'elenco con i nomi è cifrato e sta solo in una repo privata, nel ramo `licenze`. Da lì si creano e revocano le licenze (Action **Licenze**).
- Nelle richieste al server non c'è la licenza né il nome del sito.

Limiti:

- Chi avesse sia il token di pubblicazione sia una licenza revocata potrebbe annullare la revoca, rimettendo sul server i file vecchi. Non potrebbe far installare nulla. Token rubato: cambialo e lancia **Rinnova**.
- Se la Action **Licenze** finisce in rosso, la revoca non è completa: rilanciala con **Rinnova**. Lancia una esecuzione alla volta e aspetta che finisca: GitHub ne tiene in coda una sola e annulla le altre. Una esecuzione annullata va rifatta.
- In una rete di siti WordPress serve una licenza sola; i prodotti vanno attivati per tutta la rete, altrimenti non si aggiornano.
- Un sito revocato tiene la versione che ha già, e chi ha accesso ai suoi file può averne una copia. Perde i rilasci successivi.
- La licenza vale solo per i domini indicati e i loro sottodomini (`esempio.ch` copre `*.esempio.ch`, quindi anche la versione di prova; non dare una licenza a un dominio condiviso da più clienti, come quello provvisorio di un hosting, ma al sottodominio del cliente): il dominio entra nel calcolo della chiave, quindi un codice copiato altrove non apre nulla. Se l'indirizzo del sito e quello di WordPress (Impostazioni > Generali) hanno domini diversi, la licenza deve coprirli tutti e due. Chi amministra il sito può comunque fingere un altro dominio, modificando il PHP o tutti e due gli indirizzi nel database: il legame scoraggia la copia del codice, non la rende impossibile. Il rimedio è la revoca.
- Se un sito cambia dominio, si ferma solo la ricerca di aggiornamenti: Action **Licenze**, **Cambia domini**. Il codice resta lo stesso.
- Un sito revocato può restare senza il correttivo di un difetto di sicurezza: se è di un cliente, avvisalo prima.

**Dati personali:** come nome usa il dominio, non una persona. Il registro è comunque cifrato (art. 8 nLPD, art. 3 OPDa).

## Cambiare chiave

1. Crea la nuova chiave. Nei prodotti metti **tutte e due** le chiavi pubbliche in `chiavi-firma.php`.
2. Nei secret metti **due righe**: la chiave vecchia e la nuova. Ogni rilascio avrà due firme, quindi lo accettano sia i siti fermi alla chiave vecchia sia quelli già passati.
3. Lancia la Action **Licenze** con **Rinnova**: registro e buste passano alla chiave nuova. Le licenze dei siti restano valide.
4. Quando tutti i siti hanno una versione con la chiave nuova, togli la vecchia dal secret e da `chiavi-firma.php` e lancia di nuovo **Rinnova**.

L'ordine delle righe conta: la nuova va per ultima.

**Chiave rubata:** prima fai i passi 2 e 3, poi sostituiscila nei secret e in `chiavi-firma.php` solo con la nuova, e aggiorna i siti **a mano** con lo zip. Finché un sito ha la chiave vecchia, si fida di chi l'ha rubata: con l'accesso al server potrebbe proporgli un pacchetto.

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
| `riserva.php` | cifra i file, crea e revoca le licenze (`bin/riserva.php`) |
| `test-firma.php` | test (`tests/firma.php`) |
| `genera-chiave.html` | crea la coppia di chiavi nel browser, senza connessioni |

Se cambia il comportamento di `class-acme-firma.php`, cambia anche il nome della classe (`V2`) e si aggiorna in tutti i prodotti.
