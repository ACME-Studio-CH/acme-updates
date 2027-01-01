# ACME Updates

Server statico degli aggiornamenti dei plugin WordPress di ACME Studio, pubblicato con GitHub Pages su **https://updates.acmestudio.ch**.

I pacchetti sono in `p/`, cifrati e con nomi neutri. Li apre solo un sito che ha già il prodotto installato.

**Non modificare a mano**: i file arrivano dalla GitHub Action di rilascio di ogni plugin (tag `vX.Y.Z`), che usa il secret `UPDATES_DEPLOY_TOKEN` con permesso di scrittura solo su questa repo.

La repo è pubblica perché GitHub Pages lo richiede sul piano gratuito: contiene solo pacchetti cifrati, nessuna credenziale e nessun nome di prodotto.

## Firma

Ogni pacchetto è anche firmato e i siti rifiutano quelli senza firma valida. Chiavi, rilasci e cambio di chiave: [firma/README.md](firma/README.md).

## Configurazione

- Settings > Pages: Deploy from a branch, `main`, `/ (root)`, custom domain `updates.acmestudio.ch`, Enforce HTTPS.
- DNS di acmestudio.ch: `updates` CNAME `acme-studio-ch.github.io`.
