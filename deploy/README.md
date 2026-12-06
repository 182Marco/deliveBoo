# Deploy di Foodsy sul server Hetzner (runbook)

Stato: **pronto, non attivato**. La CD resta spenta finché il proprietario non approva la prima release e non imposta
`CD_ENABLED=true`. Fonte del piano: `DEPLOYMENT_HETZNER_PLAN.md` (sezioni 2–4, 16) e `DEPLOYMENT_HETZNER_NEXT_SESSION.md`.

## Come funziona

1. **CI** (`.github/workflows/ci.yml`): PHPUnit, Vitest, audit delle dipendenze, gitleaks, build dell'immagine con smoke
   test, test degli script di deploy. Non usa segreti e non si collega al server.
2. **Release** (`.github/workflows/cd-release.yml`): parte solo se la CI di `main` è verde, `CD_ENABLED=true`, e dopo
   l'approvazione nell'environment `production`. Pubblica su GHCR l'immagine dell'applicazione (per digest) e l'immagine
   di rilascio, che contiene solo `release.json` (commit + digest), il compose di produzione e gli script.
3. **VM** (`deploy/scripts/pull_release.sh`, lanciato ogni 5 minuti dal timer `foodsy-release.timer`): scarica l'immagine
   di rilascio **in sola lettura**, legge il digest, se è nuovo avvia il compose con quel digest e aspetta il
   controllo di salute dell'immagine (`up --wait`). Se fallisce torna al digest precedente (solo il **codice**) e segna
   il digest fallito, che non viene ritentato finché non arriva una release nuova.

Il server non riceve connessioni dalla CI (nessun SSH). Nessuna migrazione, seed o `migrate:fresh` parte in automatico.

## Stato di ogni pezzo

| Pezzo | Dove | Verificato |
|---|---|---|
| CI su branch | `.github/workflows/ci.yml` | vedi esito in fondo al runbook |
| Script di pull e rollback | `deploy/scripts/pull_release.sh` | 10 test con `docker` finto (`deploy/scripts/tests/`), shellcheck |
| Manifest | `deploy/scripts/release_manifest.py` | 8 test (solo digest, solo commit SHA) |
| Compose di produzione | `docker-compose.prod.yml` | `docker compose config` con un file `.env` segnaposto |
| Units systemd | `deploy/host/foodsy-release.{service,timer}` | solo sintassi, non installate |
| Release | `.github/workflows/cd-release.yml` | **non eseguita** (serve approvazione e `CD_ENABLED`) |

## Decisioni ancora aperte (proprietario)

- **P3, SQLite come database**: il compose lo usa perché è la proposta del piano, non decisa. Con SQLite il file deve
  stare sul Volume e l'utente `www-data` (uid 33) deve poterlo scrivere.
- **P1, dominio**: serve un nome host per Foodsy (`EDGE_FOODSY_HOST`), diverso da quello di NetflixScout.
- **Visibilità dei pacchetti GHCR**: vedi sotto, passo 2.
- **Approvazione**: l'environment `production` deve richiedere il proprietario come revisore.

## Passi manuali, in ordine

Questi passi non li fa nessuna automazione. Ogni passo richiede il tuo ok esplicito.

1. **GitHub, repository `deliveBoo`**
   - Settings → Environments → `production`: aggiungi te stesso come *required reviewer*.
   - Settings → Variables: `CD_ENABLED` resta assente finché il server non è pronto (poi `true`).
   - Dopo il primo push di `foodsy` e `foodsy-release`: Packages → imposta la visibilità **public** per entrambi.
     Il server scarica senza token, come deciso. Se preferisci i pacchetti privati, serve un token GitHub di sola lettura
     (`read:packages`) sul server con `docker login ghcr.io`: sconsigliato per questa demo.
2. **DNS**: un record `A` per il nome di Foodsy verso `37.27.199.103`. Verifica con `dig +short <nome>` prima di
   avviare l'edge: Caddy ottiene il certificato con HTTP-01 sulla porta 80 e fallisce se il nome non punta lì.
3. **Server (una volta)**
   - Crea le cartelle: `/srv/foodsy` (600 per `.env` e `deploy.env`), `/srv/data/foodsy/database`,
     `/srv/data/foodsy/storage`. Proprietà: `chown -R 33:33` su database e storage (uid di `www-data`).
   - `/srv/foodsy/.env`: copia da `.env.example` con `APP_KEY` generata con `php artisan key:generate --show` **fuori**
     dal server e incollata a mano; `APP_URL=https://<nome>`, `APP_NAME=Foodsy`, `MAIL_MAILER=log` finché non c'è un
     mittente vero, nessuna chiave di pagamento. 600, mai nel repository.
   - `/srv/foodsy/deploy.env`: **vuoto**, permessi 600. Non scrivere `APP_IMAGE` a mano: la scrive lo script con il digest
     della release che installa. Un `APP_IMAGE` scritto a mano farebbe credere allo script che la release sia già in
     esecuzione.
   - Database: `touch /srv/data/foodsy/database/database.sqlite` e `chown 33:33` (vedi sopra).
   - Copia `pull_release.sh` e `release_manifest.py` (dal branch `main` o dalla release) in `/srv/foodsy/` con
     permessi 755; installa `deploy/host/foodsy-release.{service,timer}` in `/etc/systemd/system/`.
     Il compose lo scrive lo script dalla release. **Non abilitare il timer** finché i passi 4–5 non sono fatti.
4. **Database (una volta, dopo un backup del Volume)**: il primo avvio crea solo il file vuoto; le tabelle e i dati
   li crea un passo manuale, non lo script:
   ```bash
   docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env \
     exec app php artisan migrate --force
   ```
   Nessun `migrate:fresh`, nessun `db:seed` e nessun `foodsy:demo:install` sul server senza una decisione separata.
5. **Edge**: il Caddy di NetflixScout (`deploy/edge/`) va esteso con il sito di Foodsy (`Caddyfile.shared`, con
   `EDGE_FOODSY_HOST`). Questo modifica anche NetflixScout: va fatto con il proprietario presente. Il servizio di Foodsy
   si raggiunge come `foodsy-app:80` sulla rete `edge`.
6. **Prima release**: il job `cd-release` (approvato) pubblica le immagini; il timer le prende entro 5 minuti, oppure
   a mano: `sudo /srv/foodsy/pull_release.sh`. Se il controllo di salute fallisce al primo deploy non c'è un rollback:
   lo script si ferma con un messaggio e il container resta com'è (vedi il log). Poi abilita il timer.

## Rollback

- Automatico: se il controllo di salute fallisce, lo script torna al digest precedente (`/srv/foodsy/previous/`).
- A mano, verso una release precedente: rimetti in `deploy.env` il digest voluto, poi
  `docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env up -d --wait`.
- I **dati non si toccano mai** nel rollback: database e storage restano dove sono.
- Un backup del database prima delle migrazioni va fatto a mano (copia del file SQLite con il servizio fermo).

## Vincoli che lo script rispetta (e i test verificano)

- Nessun `down`, nessun `-v`, nessuna cancellazione di cartelle, nessun `docker system prune`.
- Il digest va sempre fissato, mai un tag mutabile; un manifest non valido non cambia nulla.
- Un digest già fallito non viene ritentato in automatico.
- Un solo rilascio alla volta (`flock`).

## Esito dei controlli

Vedi `DEPLOYMENT_HETZNER_NEXT_SESSION.md` §27 per lo stato aggiornato con i risultati della CI sul branch.
