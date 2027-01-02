# Deploy di Foodsy sul server Hetzner (runbook)

Stato: **in produzione dal 2026-12-08** (Hetzner, cutover da Northflank completato): vedi «Stato reale» e «Cutover» in fondo.
Le sezioni «Stato dei pezzi», «Decisioni», «Passi manuali» descrivono il percorso seguito e sono superate dove contraddicono quelle. Database: **MySQL 8.4** su Hetzner,
come su Northflank (decisione del proprietario). SQLite non è più la proposta: resta solo nei test del codice.
Fonte del piano: `DEPLOYMENT_HETZNER_PLAN.md` (sezioni 2–4, 16, 17); audit e stato: `DEPLOYMENT_HETZNER_AUDIT_2026-12-06.md`.

## Come funziona

1. **CI** (`.github/workflows/ci.yml`): PHPUnit, Vitest, audit delle dipendenze, gitleaks, build dell'immagine con smoke
   test, test degli script di deploy e del compose MySQL. Non usa segreti e non si collega al server.
2. **Release** (`.github/workflows/cd-release.yml`): parte solo se la CI di `main` è verde, `CD_ENABLED=true`, e dopo
   l'approvazione dell'environment `production` (revisori obbligatori, da creare su GitHub). Pubblica su GHCR l'immagine
   dell'applicazione per digest e l'immagine di rilascio (manifest, compose, script).
3. **VM** (`deploy/scripts/pull_release.sh`): legge la release in sola lettura, avvia il compose con il digest, aspetta
   il controllo di salute. Se fallisce torna al digest precedente (solo il codice, mai i dati). Il server non riceve
   connessioni dalla CI.

**Decisione (in vigore dal 2026-12-08):** il timer `foodsy-release.timer` controlla il manifest ogni 5 minuti e distribuisce
la release approvata. Con il digest già installato non ricrea nulla. Stato: installato, abilitato e attivo. La prima
release è partita con `foodsy-release.service` dopo l'approvazione; il timer non sostituisce l'approvazione manuale.

## Stato dei pezzi

| Pezzo | Dove | Verificato |
|---|---|---|
| Compose di produzione (MySQL 8.4, digest, tetto dei worker Apache) | `docker-compose.prod.yml` | 36 test (`deploy/scripts/tests/test_foodsy_mysql.py`); stack di prova con questo compose: migrazioni, backup, ripristino, carico (vedi `DEPLOYMENT_HETZNER_RESOURCES_2026-12-06.md`) |
| Immagine MySQL 8.4 | `mysql:8.4@sha256:dda33f32…` | digest verificato nel registro, uguale all'immagine locale dello stack di prova |
| Preflight (sola lettura, nessun valore stampato) | `deploy/scripts/preflight.sh` | test con directory temporanee |
| Directory del Volume (dry run di default) | `deploy/scripts/prepare_dirs.sh` | test |
| Backup logico prima delle migrazioni | `deploy/scripts/mysql_backup.sh` | test con `docker` finto |
| Script di pull e rollback | `deploy/scripts/pull_release.sh` | su Linux (CI) 18/18; su Mac con bash 3.2 falliscono 8 test già su `main` (non è il codice) |
| Release | `.github/workflows/cd-release.yml` | **eseguita** il 2026-12-08: `2e219a6` (run 48106776032) e `b1f7147` (run 48108516300), entrambe `success` dopo l'approvazione di `production` |
| Lint degli script | shellcheck in CI | **non eseguito in locale** (shellcheck non installato) |

## Memoria dell'app Foodsy (misurata)

Apache gira in `prefork`. Con il default (150 worker) il container da 512 MiB è andato in OOM con 120 richieste
concorrenti. Il compose imposta `MaxRequestWorkers 40` e `MaxConnectionsPerChild 500` con un `config` inline (non nel
`Dockerfile`, per non cambiare la build che usa Northflank). Con questa impostazione, 3000 richieste a concorrenza 150
sulla home (con query) danno 0 errori, picco osservato di circa 230 MiB. Dettagli e numeri: rapporto risorse.

## Decisioni ancora aperte (proprietario)

- **Revisore dell'environment `production`**: configurato (`182Marco`). Ogni release aspetta l'approvazione.
- **Timer automatico**: deciso e attivo (`foodsy-release.timer`, vedi sopra). Non sostituisce l'approvazione.
- **Dominio**: risolto. `https://foodsy.37-27-199-103.sslip.io` (host condiviso con NetflixScout, `EDGE_FOODSY_HOST`), nessun dominio acquistato.
- **Visibilità GHCR pubblica** di `foodsy` e `foodsy-release`: dopo il primo push, Package settings → Public.
- **Variabili di Northflank**: superate dal cutover. Northflank è in pausa (rollback), il suo secret `foodsy-env` resta da salvare prima della dismissione. Su Hetzner il cron è `foodsy-cron.timer` (vedi «Cutover»).
- **TLS verso MySQL**: su Northflank l'addon ha TLS; qui il traffico MySQL resta nella rete Docker privata `foodsy_net`,
  senza porte pubblicate. Accettabile per questo progetto, da confermare.

## Layout sul server

- `/srv/foodsy/.env` (600): configurazione Laravel (`APP_KEY`, `APP_URL`, mail, `PAYMENT_DRIVER`). Non contiene
  credenziali di database: quelle sono in `db.env` e `deploy.env`.
- `/srv/foodsy/db.env` (600): `MYSQL_ROOT_PASSWORD` e `MYSQL_PASSWORD`, letti solo dal container `db`.
- `/srv/foodsy/deploy.env` (600): `APP_IMAGE` (la scrive lo script, con il digest) e `DB_PASSWORD` (uguale a
  `MYSQL_PASSWORD`, interpolata da compose: la password root non arriva mai al container dell'applicazione).
- `/srv/foodsy/docker-compose.prod.yml`, `pull_release.sh`, `release_manifest.py`: copiati dalla release.
- `/srv/data/foodsy/mysql` (datadir MySQL, inizializzata dall'immagine al primo avvio), `/srv/data/foodsy/storage`
  (immagini caricate, uid 33), `/srv/data/foodsy/backups` (dump e checksum). Sono sul Volume, montato dall'host prima di Docker.

## Passi manuali, in ordine (storico)

Tutti eseguiti tra il 2026-12-07 e il 2026-12-08, salvo dove indicato (il DNS non è servito: il nome è sslip, vedi «Cutover»).

1. **GitHub, repository `deliveBoo`**: Settings → Environments → `production` → *Required reviewers* (te stesso).
   `CD_ENABLED` resta assente finché il server non è pronto.
2. **DNS**: un record `A` per il nome di Foodsy verso `37.27.199.103`. Verifica con `dig +short <nome>` prima dell'edge.
3. **Server, una volta**:
   - Copia `deploy/scripts/preflight.sh`, `prepare_dirs.sh` e `mysql_backup.sh` in `/srv/foodsy/scripts/` (700, root):
     `pull_release.sh` non le installa, sono copiate a mano dal repository, alla versione approvata.
   - `/srv/foodsy/scripts/prepare_dirs.sh` (dry run), poi `--apply` se la lista è giusta. Mai prima che il Volume sia montato.
   - `/srv/foodsy/.env`: da `.env.example`, con `APP_KEY` generata fuori dal server (`php artisan key:generate --show`) e
     incollata a mano; `APP_ENV=production`, `APP_DEBUG=false`, `MAIL_MAILER=log`, `PAYMENT_DRIVER` secondo la decisione.
   - `/srv/foodsy/db.env`: due password casuali diverse (`openssl rand -base64 24`), **mai stampate**; 600.
   - `/srv/foodsy/deploy.env`: solo `DB_PASSWORD=<uguale a MYSQL_PASSWORD>` (600). `APP_IMAGE` la scrive lo script.
   - `deploy/scripts/preflight.sh`: deve dire `preflight ok` (permessi, lunghezze, uguaglianza delle password per hash
     senza stamparle, digest, directory, uid di `storage`).
4. **Edge**: il Caddy di NetflixScout (`deploy/edge/`) va esteso con il sito di Foodsy (`Caddyfile.shared`,
   `EDGE_FOODSY_HOST`). Questo tocca anche NetflixScout: va fatto con il proprietario presente.
5. **Prima release**: procedura «Release da `main`» in fondo a questo file (lancio dal branch `main`, approvazione,
   `systemctl start foodsy-release.service`). Il database non è più vuoto: il dump Northflank è già importato.
6. **Database, una volta, dopo un backup** (già eseguito: 47 migrazioni applicate, 0 pendenti; non ripetere senza
   aver verificato lo stato con `migrate:status`):
   ```bash
   /srv/foodsy/scripts/mysql_backup.sh         # dump del database (vuoto alla prima volta): prova la procedura
   docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env \
     exec app php artisan migrate --force
   ```
   Nessun `migrate:fresh`, nessun `db:seed` e nessun `foodsy:demo:install` sul server senza una decisione separata.
   Il demo (dati, utenti di prova, cron) è un passo diverso e non è stato deciso.
7. **Verifica**: `curl -fsS https://<nome>/` e una pagina che legge il database (da scegliere).

## Backup e ripristino

- **Prima di ogni migrazione**: `mysql_backup.sh`. Scrive `backups/foodsy-<UTC>.sql.gz` e `.sha256`, controlla gzip e la
  riga finale di `mysqldump`, non sovrascrive e non cancella niente. La password root non passa mai dalla riga di comando
  dell'host (viene espansa dentro il container).
- **Retention**: decisione del proprietario. Lo script non cancella nulla.
- **Ripristino**: non automatico. Con l'applicazione ferma (`docker compose ... stop app`) si importa il dump in un database
  nuovo, si verifica, poi si riavvia. Da provare su una copia prima di un uso reale.

## Rollback

- **Codice, automatico**: se il controllo di salute fallisce, `pull_release.sh` torna al digest precedente
  (`/srv/foodsy/previous/`). Non tocca MySQL né lo storage.
- **Codice, a mano**: rimetti in `deploy.env` il digest voluto, poi
  `docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env up -d --wait`.
- **Schema**: una migrazione non si annulla con il codice. Se una migrazione è sbagliata, il rimedio è il backup del passo 6
  e il ripristino. Per questo il backup va fatto **sempre** prima di `migrate`.
- **Il primo deploy non ha rollback automatico**: se fallisce, lo script si ferma e il container resta com'è (vedi il log).

## Incidente del 19 dicembre 2026 e correzioni (branch `fix/release-deploy-reliability`)

**Sintomi (dal journal e da `systemctl`, forniti dal proprietario)**: il 19 dicembre `foodsy-release.service` ha scaricato la
release, ha tentato di ricreare `foodsy-app-1` e Docker ha risposto `removal of container ... is already in progress`; il
rollback ha fallito con `container is marked for removal and cannot be started`; il servizio è finito in errore e
`foodsy-release.timer` risulta inattivo dal 19 dicembre alle 10:37:11 UTC. Il 21 dicembre la release #41 (`4283ff5`, con la
Fee Platform) è stata pubblicata ma la produzione è rimasta sull'immagine precedente (`b4b4025`).

**Prove (nel repository)**
- `pull_release.sh` prima delle correzioni lanciava `up --wait` **una sola volta** e, se falliva per qualunque motivo (anche per
  una gara di rimozione e non per un controllo di salute), passava subito al rollback con un secondo `up` immediato: due `up`
  ravvicinati sullo stesso container in rimozione. Nessun controllo dello stato del container, nessuna attesa, nessun nuovo tentativo.
- Se anche il rollback falliva, `deploy.env` restava sull'immagine precedente con `FAILED_APP=<nuova>`: dal giro successivo
  lo script diceva «già fallita, non ritentata» e usciva **senza controllare l'applicazione**, che poteva restare ferma. Con
  il digest già installato faceva lo stesso («already running»). Nessun automatismo riparava un container non sano.
- Il blocco `flock` copre `pull_release.sh`, `foodsy_cron.sh` e `foodsy_agent_prune.sh` (stesso file `/run/foodsy-release.lock`),
  ma **non** i comandi `docker compose` lanciati a mano: niente poteva impedirne la sovrapposizione con il timer.
- Un `SIGTERM` (stop dell'unit, `TimeoutStartSec`) uccideva lo script senza eseguire il `trap EXIT`, lasciando `deploy.env` e il
  compose già sostituiti (provato in test).
- Nel repository **nessun** file, script o unit ferma o disabilita `foodsy-release.timer`; l'unica riga che lo menziona è la
  nota del cutover («fermato durante l'import e riattivato»). Il timer usava `OnUnitActiveSec` + `Persistent=true`
  (quest'ultimo non ha effetto sui timer monotonici) e il servizio aveva `Requires=docker.service`.

**Deduzioni (non provate)**
- Causa più probabile della gara: un comando Docker manuale (o di un'altra sessione) in corso sullo stesso container nel
  momento in cui il timer ha lanciato il deploy. Il journal non dice chi ha avviato la rimozione.
- Il timer fermato alle 10:37:11, lo stesso minuto del fallimento, è coerente con uno `systemctl stop` manuale per
  «mettere in sicurezza» il server, non con un effetto del servizio: un'unit oneshot fallita non ferma un timer.
- Il container ricreato alle 10:40 è coerente con un `up` manuale successivo.

**Informazioni mancanti (da leggere sul server, sola lettura)**: `journalctl -u foodsy-release.service --since "2026-12-19" -o short-iso`;
`journalctl _COMM=systemctl --since "2026-12-19 10:30" --until "2026-12-19 10:45"` (chi ha fermato il timer);
`journalctl -u docker --since "2026-12-19 10:30" --until "2026-12-19 10:45"`; `last -x | head`; `systemctl is-enabled foodsy-release.timer`;
`cat /srv/foodsy/last_release.status` (dopo l'installazione delle correzioni); se NetflixScout ha un deploy che gira sullo stesso Docker alle 10:3x.

### Cosa cambia

| File | Correzione |
|---|---|
| `scripts/pull_release.sh` | prima di ogni `up` attende i container in rimozione (`removing`; un `dead` dell'**app** si toglie senza `-f`, mai il database) e ritenta `up` (3 volte) **solo** se Docker segnala una rimozione in corso, mai per un controllo di salute fallito; con il digest già installato (o già fallito) verifica che l'app giri, non sia `unhealthy` e usi l'immagine dichiarata in `deploy.env`, e se no la riporta su; `trap` su `EXIT`/`TERM`/`INT`/`HUP`: un errore imprevisto dopo la sostituzione dei file rimette `deploy.env` e compose precedenti (senza segnare la release come fallita); errore di `pull`/`create`/`cp` con messaggio chiaro e nessuna modifica; `diagnostics` (stati dei container, mai variabili né log applicativi) a ogni fallimento; `last_release.status` (`deployed`, `rolled-back`, `rollback-failed`, `fetch-failed`, `healed`, `heal-failed`, `error`); pausa con `/srv/foodsy/MAINTENANCE` |
| `scripts/foodsy_compose.sh` | nuovo: modo di lanciare a mano un `compose` che cambia lo stato; stesso lock del rilascio, tenuto fino alla fine del comando (attesa fino a `FOODSY_LOCK_WAIT`, 600 s); senza lock `ps`, `logs`, `config`, `exec`…; rifiuta `down`, `rm -f/-v`, `--remove-orphans` e `stop/kill/pause` senza `MAINTENANCE` |
| `host/foodsy-release.timer` | `OnCalendar=*:0/5` (orologio, non dipende dall'esito del giro prima) + `OnBootSec=2min` + `Persistent=true` (recupera dopo un fermo) + `StartLimitIntervalSec=0` |
| `host/foodsy-release.service` | `Wants=` al posto di `Requires=docker.service` (un riavvio di Docker non uccide più il deploy a metà), `StartLimitIntervalSec=0`, `Restart=no`, `SyslogIdentifier`, `TimeoutStartSec=1200` (caso peggiore dello script: 2 × 470 s = 940 s; un test lo ricalcola) |
| `scripts/install_release_units.sh` | nuovo: installa o ripara script e unit, `daemon-reload`, `enable --now` del timer e verifica `enabled`+`active`; a secco senza `--apply`; non tocca `deploy.env`, `.env`, container, volumi, database |
| `scripts/pg_monitor.sh` | segnala FAIL (ogni 10 minuti nel journal di `foodsy-pgmonitor.service`) se `foodsy-release.timer`, `foodsy-cron.timer` o `foodsy-pgbackup.timer` non sono abilitati e attivi, o se `MAINTENANCE` esiste da più di 6 ore |

Un errore temporaneo (rete, GHCR, rollback riuscito) lascia l'unit in `failed` e il timer attivo: parte al giro dopo. Il timer si
ferma solo se lo ferma una persona; per non toccarlo mai, **mettere in pausa** con `touch /srv/foodsy/MAINTENANCE` e riprendere con `rm`.
Limiti: lo script non può impedire un `docker` lanciato a mano senza `foodsy_compose.sh`; non protegge da un riavvio di Docker o dal deploy di
NetflixScout che toccasse la rete esterna `edge` o i container di Foodsy (non verificabile da qui); il test usa un Docker finto,
non riproduce il demone vero.

### Installare le correzioni su Hetzner (una volta, dopo il merge)

Nessun container viene fermato o ricreato da questi passi e nessun dato PostgreSQL viene toccato (l'unico accesso al database è il dump del
punto 2). Le correzioni **non** si installano da sole: `pull_release.sh` e le unit sul server sono copie a mano, e finché non le sostituisci
vale ancora la vecchia logica. Per questo la release `4283ff5` si avvia **solo dopo** il punto 4.

1. Stato prima (sola lettura):
   `systemctl is-enabled foodsy-release.timer; systemctl is-active foodsy-release.timer; systemctl status foodsy-release.service --no-pager | head -20`
   `docker ps --format '{{.Names}} {{.Status}}' | grep foodsy`
   `grep -E '^(APP_IMAGE|COMMIT|FAILED_APP)=' /srv/foodsy/deploy.env`  (mai `DB_PASSWORD`)
   `docker inspect -f '{{.State.StartedAt}}' foodsy-pg-1`  e i conteggi di `users`, `orders`, `restaurants` (annotarli).
2. Backup: `sudo /srv/foodsy/scripts/pg_backup.sh`, poi `ls -l /srv/data/foodsy/backups | tail -3` e controllare il `.sha256`.
3. Codice approvato, **committato e senza modifiche locali**, in un checkout fuori da `/srv/foodsy` (per esempio `/root/foodsy-src`):
   `git clone https://github.com/182Marco/deliveBoo.git /root/foodsy-src` (la prima volta) oppure `git -C /root/foodsy-src fetch origin && git -C /root/foodsy-src checkout --detach <SHA di main>`.
   Annotare `git -C /root/foodsy-src rev-parse HEAD`: è il commit che la CI ha provato.
4. `cd /root/foodsy-src/deploy/scripts && sudo ./install_release_units.sh` (a secco: stampa cosa farebbe), poi `sudo ./install_release_units.sh --apply`.
   Con `--apply`: prende il lock di rilascio (aspetta un deploy in corso, fino a 15 minuti, e non sostituisce mai lo script sotto un deploy),
   rifiuta un checkout con modifiche locali in `deploy/` (`FOODSY_REQUIRE_CLEAN=0` per forzare: sconsigliato), copia **prima** gli script e poi le unit,
   confronta ogni file installato con l'originale, fa `daemon-reload`, `enable` e `restart` del timer e fallisce se il timer non è `enabled` e `active`.
5. Controlli: `systemctl list-timers foodsy-release.timer --no-pager`; `systemctl cat foodsy-release.timer | grep OnCalendar` (deve dire `*:0/5`);
   `sha256sum /srv/foodsy/pull_release.sh /root/foodsy-src/deploy/scripts/pull_release.sh` (uguali).
6. Rilascio: aspettare il prossimo giro del timer (entro 5 minuti) oppure `sudo systemctl start foodsy-release.service`;
   `journalctl -u foodsy-release.service -n 40 --no-pager` e `cat /srv/foodsy/last_release.status` (`result=deployed`).
   Poi le verifiche del punto 7 di «Release da `main`» e `sudo /srv/foodsy/foodsy_compose.sh exec -T app php artisan migrate:status`.
   Se ci sono migrazioni pendenti: nuovo `pg_backup.sh`, poi `sudo /srv/foodsy/foodsy_compose.sh exec -T app php artisan migrate --force`.
   Mai `migrate:fresh`, `db:seed`, `foodsy:demo:install`, `--overwrite-fees`, `down`, `-v`.
7. Copiare anche l'allarme: `sudo install -m 755 /root/foodsy-src/deploy/scripts/pg_monitor.sh /srv/foodsy/scripts/pg_monitor.sh`.
   Prova: `sudo /srv/foodsy/scripts/pg_monitor.sh` deve mostrare `ok    timer: foodsy-release.timer enabled and active`.

**Ripristino rapido del solo timer** (se risulta fermo o disabilitato): `sudo systemctl enable --now foodsy-release.timer`
e `systemctl list-timers foodsy-release.timer`. Un timer fermo **non** si deve usare per mettere in pausa i deploy: usare `touch /srv/foodsy/MAINTENANCE`.

**Operazioni manuali su Foodsy**: `sudo /srv/foodsy/foodsy_compose.sh up -d --wait` (mai `docker compose` diretto per `up`, `restart`, `rm`, `stop`).
`ps`, `logs`, `config`, `exec` (anche `migrate:status`, `psql`, `php -v`) non aspettano il lock. `stop`, `kill`, `pause` sono rifiutati se non esiste
`/srv/foodsy/MAINTENANCE`, perché `pull_release.sh` riporterebbe su l'app al giro dopo. Manutenzione lunga (ripristino di un backup, ecc.):
`touch /srv/foodsy/MAINTENANCE`, lavorare, `rm /srv/foodsy/MAINTENANCE`.
**Cosa può ancora aggirare il lock** (non c'è modo tecnico di impedirlo): `docker compose`/`docker rm|stop|restart|kill` lanciati direttamente,
`systemctl restart docker`, un altro progetto Compose o un deploy di NetflixScout che tocchi la rete `edge` o i container `foodsy-*`, e il demone Docker stesso
(`restart: unless-stopped`). Per questo l'app non sana viene riportata su da `pull_release.sh` e `pg_monitor.sh` segnala un timer fermo.

**Se un deploy fallisce**: `journalctl -u foodsy-release.service -n 100`; `cat /srv/foodsy/last_release.status`; la riga `diagnostics` elenca i container e il loro stato.
Con `rolled-back` l'app è sul digest precedente e la release fallita non viene ritentata fino a una nuova release. Con `rollback-failed` o `heal-failed`
l'app non è sana: il giro successivo ci riprova da solo (stessa immagine, nessun dato toccato); se resta così, `sudo /srv/foodsy/foodsy_compose.sh up -d --wait`
dopo aver letto il journal. Mai `down`, `-v`, `migrate:fresh`, `db:seed`.

## Vincoli che lo script rispetta (e i test verificano)

- Nessun `down`, nessun `-v`, nessuna cancellazione di cartelle, nessun `docker system prune`, nessuna password sulla riga
  di comando di `mysqldump`.
- Il digest va sempre fissato, mai un tag mutabile; un manifest non valido non cambia nulla.
- Un digest già fallito non viene ritentato in automatico.
- Un solo rilascio alla volta (`flock` sul file `/run/foodsy-release.lock`, condiviso con cron, potatura e `foodsy_compose.sh`).
- Nessun segreto stampato: i controlli confrontano hash.

## Stato reale e passi aggiornati (2026-12-08)

Questa sezione supera i passi 3–7 sopra dove sono in conflitto.

- **Già fatto sul server**: layout e directory (`/srv/foodsy`, `/srv/data/foodsy`), `.env`, `db.env`, `deploy.env` (600), Caddy condiviso con NetflixScout (`Caddyfile.shared`), MySQL 8.4 dal dump Northflank (28 tabelle, conteggi verificati il 2026-12-07). Migrazioni: `php artisan migrate:status` mostra 47 applicate e 0 pendenti: **il passo 6 (`migrate --force`) non è necessario ora**, e non va eseguito senza verificare prima lo stato.
- **Installato il 2026-12-08; timer abilitato e attivo dal 2026-12-08 16:10 UTC** (dopo il primo deploy verificato): `/srv/foodsy/pull_release.sh` (755), `/srv/foodsy/release_manifest.py` (644, il validatore, installato a mano: la release non lo sostituisce più), `/srv/foodsy/previous/` (700), `foodsy-release.{service,timer}` in `/etc/systemd/system`. Test a secco: `systemctl start foodsy-release.service` senza release fallisce con «not found» e non modifica `deploy.env`, `docker-compose.prod.yml`, `app` né `db`.
- **Login GHCR**: già presente sul server per NetflixScout (token `read:packages`, file 600). Il pull di `foodsy-release:prod` non è ancora verificabile: la release non è mai stata pubblicata.
- **Rollback**: al primo deploy esistono già `deploy.env` e `docker-compose.prod.yml` (il backup è quello attuale: `APP_IMAGE=foodsy:hetzner-a0529d8`), quindi il ramo di ripristino automatico ha un target. Il README precedente diceva il contrario.
- **Trigger manuale**: `cd-release.yml` accetta `workflow_dispatch` **solo dal branch `main`** (`github.ref == refs/heads/main`).
  Da ogni altro branch il run termina nel job `refuse-branch`: nessun ambiente, nessuna approvazione richiesta, nessuna
  build, nessun login GHCR, nessun push. Il job `release` richiede comunque la CI verde per lo SHA e l'approvazione di
  `production`.

### Release da `main` (procedura unica)

Una release si pubblica solo dal branch `main`. Lanciare il workflow da un branch di lavoro non pubblica nulla.

1. Il codice da rilasciare è su `main`, con una run `CI` verde per il suo SHA. Il merge di una PR su `main` richiede l'ok
   del proprietario.
2. Nel repository `182Marco/deliveBoo`: `CD_ENABLED=true` (già attivo e definitivo: vedi il punto 8).
3. Actions → `cd-release` → *Run workflow* → branch **`main`** (`refs/heads/main`).
4. Nella pagina del run controllare che lo SHA sia l'HEAD di `main`. Il job `release` si ferma in attesa dell'approvazione
   dell'environment `production` (revisore `182Marco`): approvare solo se lo SHA è quello voluto.
5. A run finito: `ghcr.io/182marco/foodsy:sha-<SHA>` e `ghcr.io/182marco/foodsy-release:prod` (più il tag `sha-` del
   bundle) devono esistere; il digest in `release.json` è quello pubblicato dal run.
6. Sul server: `sudo systemctl start foodsy-release.service` (non il timer). Log: `journalctl -u foodsy-release.service`.
7. Verifiche (controllo applicativo e di database: `/api/types`, NON `/api/ping`, che non esiste):
   - `https://foodsy.37-27-199-103.sslip.io/` 200 e `https://foodsy.37-27-199-103.sslip.io/api/types` 200 con JSON;
   - `docker inspect -f '{{.State.Health.Status}}' foodsy-app-1 foodsy-db-1` healthy;
   - `StartedAt` di `foodsy-db-1` annotato prima e dopo. Una ricreazione del `db` è possibile (vedi la sezione seguente):
     il controllo vero è che i conteggi restino uguali, non che il container sia lo stesso;
   - conteggi di `users`, `orders`, `restaurants` uguali alla baseline; `migrate:status` con 0 pendenti.
   Solo dopo il successo: `systemctl enable --now foodsy-release.timer`. Un controllo immediato deve dire «already running».

### Ricreazione del container MySQL (`foodsy-db-1`)

- Compose ricrea un servizio quando cambia la sua configurazione, incluso il contenuto di un `env_file`. Il servizio `db`
  usa `/srv/foodsy/db.env`: se quel file cambia (per esempio dopo una rotazione della password), la `up` successiva
  ricrea `db`. È successo al primo deploy Foodsy del 2026-12-08 (`Recreate` / `Recreated`, dato intatto).
- Il dato non si perde: il datadir è un bind mount (`/srv/data/foodsy/mysql`) e MySQL non reinizializza una directory
  esistente. `MYSQL_PASSWORD` serve solo alla prima inizializzazione.
- Prima di ogni `up` che può toccare `db`: backup con `mysql_backup.sh`, `StartedAt` annotato, conteggi annotati. Dopo:
  stessi conteggi e `healthy`. Se il `db` deve restare fermo, non cambiare `db.env` nella stessa operazione.
8. `CD_ENABLED` resta **`true`** (decisione del proprietario, 2026-12-08): ogni push su `main` con CI verde genera una
   release che aspetta l'approvazione di `production`. Non disattivarlo dopo il primo deploy.

### Segreti

- Il valore di `DB_PASSWORD` in `deploy.env` è stato stampato per errore in una sessione di diagnostica del 2026-12-08. **Ruotato il 2026-12-08 (esito in CI_CD_PROGRESS.md)**: solo la password dell'utente `foodsy`, con `ALTER USER`; backup logico prima; ricreato `app` con `--no-deps`; verifiche superate. Il valore vecchio non è più valido e nessun file lo contiene più. Il `db` non è stato ricreato dalla rotazione, ma lo è stato dal deploy successivo (vedi «Ricreazione del container MySQL»).

### Procedura di rotazione (da riusare)

Principio: MySQL legge `MYSQL_PASSWORD` solo all'inizializzazione del datadir. Cambiare il file **non** cambia la password: serve `ALTER USER`. Quindi, nell'ordine: (1) backup logico nuovo, (2) copia dei due env file in `previous/rotation-<UTC>` (700), (3) `ALTER USER 'foodsy'@'%'` con il valore passato via stdin, (4) riscrittura atomica della sola riga password in `db.env` e `deploy.env`, (5) `docker compose ... up -d --no-deps --wait app` (questo comando non tocca `db`; ma il **prossimo** `up` senza `--no-deps` ricrea `db` perché `db.env` è cambiato), (6) verifiche: `SELECT 1` dell'app, `/api/types` 200 con JSON, conteggi uguali alla baseline. Annotare `StartedAt` di `db` anche se non si prevede una ricreazione. Se un passo dopo (3) fallisce: ripristino dei file e della vecchia password, poi ricreazione di `app`.
Nota: `MYSQL_PASSWORD` in `db.env` resta letto dal container `db` solo all'inizializzazione; con il datadir esistente non ha effetto, quindi il disallineamento tra file e container non è pericoloso. La rotazione di `MYSQL_ROOT_PASSWORD` non è stata fatta: non risultava esposta.

## Cutover Northflank → Hetzner (2026-12-08, completato)

- **Pubblico**: `https://foodsy.37-27-199-103.sslip.io` (200). Il sito `code.run` di Northflank è in pausa e risponde 503, senza redirect.
- **Freeze**: workflow `demo-cron.yml` disattivato (ultimo run riuscito 2026-12-08 03:28 UTC); servizio `foodsy-web` su Northflank in pausa.
- **Dump finale**: `foodsy-northflank-FINAL-20261208T171702Z.sql.gz` (sha256 `9dedc82f…`, 28 tabelle), preso dopo il freeze con `mysqldump --single-transaction --skip-lock-tables` (l'utente non ha `RELOAD`). Copia sul server in `/srv/data/foodsy/backups/` e sul Mac.
- **Backup di sicurezza Hetzner** prima dell'import: `pre-cutover-hetzner-20261208T171901Z.sql.gz` (28 tabelle), sul server e sul Mac.
- **Import**: app fermata, database `foodsy` ricreato vuoto (utf8mb4), dump importato nel database `foodsy`. Il timer di release è stato fermato durante l'import e riattivato.
- **Verifica**: `COUNT(*)` di tutte le 28 tabelle identico tra Northflank (sola lettura) e Hetzner. Principali: `users` 10.580, `orders` 60.120, `restaurants` 208, `reviews` 46.556. Migrazioni 47 applicate, 0 pendenti. Pagine `/`, `/login`, `/register`, `/data/charts`, `/data/map` a 200 senza errori SQL.
- **Cron**: `foodsy-cron.timer` installato e attivo sull'host (04:23 Europe/Zurich). Prossimo run 2026-12-09 03:23 UTC. Northflank: nessun cron pianificato.
- **Workflow Northflank disattivati**: `deploy.yml`, `demo-install.yml`, `demo-cron.yml` (non possono più deployare o scrivere su Northflank per errore).
- **Non verificato**: login con account reale e ordini end-to-end (non fatti per non scrivere nel database di produzione); carico simultaneo.
- **Dismissione Northflank**: dopo il 2026-12-15, se Foodsy è stabile. Il secret `foodsy-env` va salvato prima, senza stamparlo; poi si eliminano `foodsy-mysql` e `foodsy-web`. Dettagli in `INFRASTRUCTURE_COST_AUDIT_2026-12-08.md`.

## Dati demo: cron giornaliero (aggiunto 2026-12-17)

Il lavoro che tiene i dati demo sempre attuali (`foodsy:cron`: nuovi giorni di ordini, recensioni, aggregati mensili,
potatura oltre i 36 mesi, pulizia visitatori) su Hetzner è un **timer systemd**, non GitHub Actions (`demo-cron.yml` è
obsoleto e non ha più la pianificazione). Il job salta da solo se è in corso un rilascio e recupera i giorni persi.

**Attenzione:** il cutover del 2026-12-08 dice che un `foodsy-cron.timer` è **già installato** sul server, ma i suoi file non
erano nel repository. I file `deploy/host/foodsy-cron.*` e `deploy/scripts/foodsy_cron.sh` lo versionano: prima di installarli
confronta con quello in uso (`systemctl cat foodsy-cron.service foodsy-cron.timer`) e controlla `DEMO_DATA_REFRESH` in `/srv/foodsy/.env`.

Installazione (se il timer non c'è o va sostituito; sul server, **dopo** un backup):
```bash
sudo install -d -m 700 /srv/foodsy/scripts
sudo install -m 755 foodsy_cron.sh /srv/foodsy/scripts/foodsy_cron.sh      # da deploy/scripts/, alla versione approvata
sudo install -m 644 foodsy-cron.service foodsy-cron.timer /etc/systemd/system/   # da deploy/host/
sudo systemctl daemon-reload && sudo systemctl enable --now foodsy-cron.timer
```
In `/srv/foodsy/.env`: `DEMO_DATA_REFRESH=true`, `DEMO_INSTANCE=true`, `DEMO_VISITOR_CLEANUP=true` (e, se vuoi un tetto allo
spazio, `DEMO_DB_WARN_MB` / `DEMO_DB_MAX_MB`). Poi `docker compose … up -d` per rileggerlo.
Controlli: `systemctl list-timers foodsy-cron.timer`, `journalctl -u foodsy-cron.service -n 50`,
`docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env exec -T app php artisan foodsy:demo:status`.
Mai `foodsy:demo:install` (il marcatore c'è già), mai `migrate:fresh` o `db:seed`.

## PostgreSQL 16 (in produzione dal 2026-12-18; MySQL rimosso lo stesso giorno)
Migrazione eseguita con `switch_to_postgres.sh` (prova generale su dati reali: 329.502 righe copiate e verificate riga per riga, fermo ~40 s), poi `decommission_mysql.sh`. Gli script di migrazione e di rimozione non servono più e non stanno più nel repository (storia git: commit `ea8eea0`, storia e prove in `.claude/plans/PIANO_POSTGRES.md`). Il rollback a MySQL non è più possibile: l'unica copia MySQL è il dump finale `foodsy-mysql-FINAL-20261218T155640Z.sql.gz` (in `/srv/data/foodsy/backups/` e in `/root/foodsy-final-backups/` sul disco di sistema).

| Cosa | Dove |
|---|---|
| Database | servizio `pg` del compose (postgres:16 per digest, rete privata, dati in `/srv/data/foodsy/postgres`), ruoli `foodsy_admin` (backup) e `foodsy` (app); segreti in `/srv/foodsy/pg.env` (600) e `DB_PASSWORD` di `deploy.env` |
| Backup | `pg_backup.sh [--prune-days N]`, timer `foodsy-pgbackup.timer` ogni giorno 02:30 UTC, potatura a 30 giorni (mai gli ultimi 3); `pg_dump -Fc` + `.sha256` |
| Prova di ripristino | `pg_restore_check.sh [file] [--compare-live]`: ripristina in un database di prova chiuso a tutti tranne il superuser, conta le righe, confronta col vivo, fallisce se una vista dell'assistente finisce a un ruolo che ignora la RLS |
| Controllo | `pg_monitor.sh`, timer `foodsy-pgmonitor.timer` ogni 10 minuti |
| Ripristino d'emergenza | `pg_restore_live.sh FILE [--apply]`: vedi «Ripristino sicuro» qui sotto. **Mai `pg_restore --no-owner`** su un database che l'app userà; da MySQL solo con il dump finale e `foodsy:db:copy` (strumento ancora nel codice) |
| Cron demo | `foodsy-cron.timer` (03:23 UTC) → `foodsy_cron.sh` → `foodsy:cron` (invariato) |

### Ripristino sicuro (2027-01-02)

**Perché non basta `pg_restore`.** Le viste `agent.*` sono sicure solo se appartengono ai ruoli `agent_pub`, `agent_own`, `agent_biz`: la RLS si applica
al proprietario della vista. Con `--no-owner` passano al superuser, che la ignora, e un ospite legge tutti gli ordini e gli account (riprodotto in
`AgentClusterTest`). Inoltre un dump **non** contiene le impostazioni del ruolo `foodsy_agent` per quel database (sola lettura, timeout, file temporanei).

```bash
sudo /srv/foodsy/scripts/pg_restore_live.sh /srv/data/foodsy/backups/foodsy-pg-<UTC>.dump            # a secco: controlla e stampa i passi
sudo /srv/foodsy/scripts/pg_restore_live.sh /srv/data/foodsy/backups/foodsy-pg-<UTC>.dump --apply
```
Passi, nell'ordine: checksum · lock del rilascio, `MAINTENANCE`, stop dell'app · ruoli · restore **con i proprietari** in un database nuovo · scambio dei nomi
in una sola transazione (il vecchio resta come `foodsy_before_<UTC>`) · `pg_agent_roles.sh` (impostazioni e revoche) · migration più recenti del dump ·
`foodsy:agent:install --skip-roles` · `foodsy:agent:check` · solo ora l'app riparte (`start`, stesso container) e svuota la sua cache.

Se un passo fallisce **il sito resta chiuso** e `MAINTENANCE` resta al suo posto: l'errore dice dove si è fermato. Corretta la causa:
```bash
cd /srv/foodsy/scripts && export FOODSY_APP_STOPPED=1 && ./pg_agent_roles.sh --apply
run() { docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env run --rm --no-deps -T app php artisan "$@"; }
run migrate --force && run foodsy:agent:install --skip-roles && run foodsy:agent:check     # solo se l'ultimo esce con 0:
rm /srv/foodsy/MAINTENANCE && ./foodsy_compose.sh start app
```
Per tornare al database di prima (app ferma): `ALTER DATABASE foodsy RENAME TO foodsy_failed; ALTER DATABASE foodsy_before_<UTC> RENAME TO foodsy;`, poi gli
stessi comandi. Il vecchio database contiene dati personali: va eliminato a mano quando non serve più.

### Protezioni dell'assistente AI: valgono per un database, non per il cluster

Impostazioni e revoche su `pg_catalog` vanno applicate in **ogni** database: le applica `pg_agent_roles.sh --apply` (superuser), che alla fine verifica e fallisce se
qualcosa è rimasto aperto. La migration `2027_01_02_000000` si ferma con un errore se il database non è protetto. `foodsy:agent:check` usa le stesse definizioni
(`App\Agent\Provision\Roles`) e legge i privilegi effettivi, `PUBLIC` compreso; finché trova un problema l'assistente risponde 503.

`foodsy_agent` non può più collegarsi a `postgres` e `template1`. Il privilegio veniva da `PUBLIC`: gli altri ruoli con login lo conservano con un grant esplicito;
un ruolo creato **dopo** va autorizzato a mano, se gli serve.

**Una volta, dopo il rilascio di questa versione**: il nuovo controllo è più severo, quindi l'assistente resta spento (503, il resto del sito funziona) finché non si esegue:
```bash
sudo /srv/foodsy/scripts/pg_backup.sh
sudo /srv/foodsy/scripts/pg_agent_roles.sh --apply      # script aggiornati da deploy/scripts/: si copiano a mano, con lib_foodsy.sh
docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env exec -T app php artisan migrate --force
docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env exec -T app php artisan foodsy:agent:check
```
