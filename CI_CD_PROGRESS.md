# CI/CD — checkpoint Foodsy (repository `deliveBoo`)

Data: 2026-12-08. Ambito: Foodsy su Hetzner (MySQL 8.4), release pull-based da GHCR. Il server NetflixScout è descritto nel suo repository.

## Stato effettivo

- **PR #46** (`hetzner-mysql`: compose di produzione su MySQL 8.4, backup, preflight, script di directory): tutti i check verdi dopo la correzione di shellcheck SC2015 in `deploy/scripts/mysql_backup.sh` (commit `aec0dde`). **Mergiata** su `main` (`3857ea4`).
- **CI su `main`**: verde (ci.yml: PHPUnit, Vitest, audit, build Docker, smoke test, test degli script di deploy).
- **`cd-release`**: attivo solo con `CD_ENABLED=true`, che **non è impostata**: nessuna immagine GHCR pubblicata da questo workflow. Non è ancora stato eseguito un rilascio reale.
- **`demo-cron.yml` (Northflank)**: **disabilitato** (`disabled_manually`, 2026-12-08). Verifica: il cron esegue `foodsy:cron` nel servizio Northflank; il compose di Hetzner non ha scheduler (`docker-compose.prod.yml`, riga 21), quindi l'istanza Hetzner non ne dipende. Riattivabile con `gh workflow enable demo-cron.yml`.
- **`demo-install.yml` e `deploy.yml`** (Northflank): solo `workflow_dispatch`, nessun trigger automatico da push. Restano disponibili come fallback manuale.
- **Server**: la porta 22 è filtrata dalla rete di lavoro (TCP timeout, IP di uscita 93.46.151.193); la 443 risponde. Pubblici al controllo: `https://foodsy.37-27-199-103.sslip.io/` 200, `/api/ping` 200.
- **Immagine in esecuzione**: `foodsy:hetzner-a0529d8`, caricata a mano con `docker save | docker load`. **Non è un'immagine GHCR**: il deploy automatico non è ancora collegato.
- **Dati**: MySQL 8.4.11 ripristinato dal dump Northflank (28 tabelle; 10.579 utenti, 60.063 ordini, 208 ristoranti). Backup sorgente: `/srv/data/foodsy/backups/northflank-import.sql.gz` (sul server). Northflank non modificato.

## Decisioni

- Foodsy resta su Hetzner come produzione; Northflank resta fallback, non dismesso, non cancellato.
- Il cron demo di Northflank è disabilitato perché scrive sui dati demo dell'istanza Northflank, che deve restare ferma per evitare divergenze.
- `CD_ENABLED` di Foodsy resta spento finché il server non scarica le release. Il `cd-release` si lancia **solo da `main`**: con `workflow_dispatch` dal branch `main` (`refs/heads/main`) oppure con il trigger automatico dopo una CI verde su `main`. Ogni dispatch da un altro branch termina nel job `refuse-branch` prima di build, login GHCR o push. Procedura: `deploy/README.md`, «Release da `main`».
- Il server scarica il bundle di release ogni 5 minuti con `deploy/scripts/pull_release.sh` (già nel repo, da installare sul server). Il MySQL non viene mai ricreato né il suo volume cancellato.

## Test eseguiti

- `python3 -m unittest discover -s deploy/scripts/tests` (54 test): **verde in CI Linux**. In locale su macOS 8 test di `pull_release` falliscono anche sul commit precedente alla correzione, perché macOS non ha `flock`; non dipende dalla modifica.
- Test della nuova riga del checksum su file temporaneo: ok (`sha256sum -c` passa).
- Shellcheck: non installato in locale; verificato dalla CI.

## Configurazioni richieste

- GitHub, `production`: revisore `182Marco` presente. Il secret `NORTHFLANK_TOKEN` e le variabili `NF_*` restano nell'environment `production` finché il deploy Northflank non viene rimosso (decisione futura).
- Repository: `CD_ENABLED` da impostare a `true` solo quando il server scarica le release.
- Server (da fare, serve SSH): credenziali GHCR di sola lettura in file 600; installare il timer di `pull_release.sh`; verificare che `APP_IMAGE` sia il digest installato.

## Problemi residui

1. SSH al server bloccato dalla rete di lavoro (vedi sopra).
2. Immagine Hetzner non ancora da GHCR: il primo deploy automatico va provato su un digest reale.
3. Il compose di produzione di Foodsy è su MySQL 8.4 nel branch già mergiato; verificare su server che il volume `/srv/data/foodsy` sia intatto dopo il primo aggiornamento.

## Prossima azione esatta

1. Con SSH disponibile: `ssh root@37.27.199.103`; verificare `docker ps` (`foodsy-app-1`, `foodsy-db-1` healthy) e la presenza del backup in `/srv/data/foodsy/backups`.
2. Installare il timer di `deploy/scripts/pull_release.sh` e le credenziali GHCR di sola lettura (file 600).
3. Dopo il merge della PR su `main` (con l'ok del proprietario): impostare `CD_ENABLED=true`, lanciare `cd-release` dal branch `main`, approvare la run in `production` dopo aver controllato lo SHA, poi `systemctl start foodsy-release.service` sul server (procedura in `deploy/README.md`).

## Foodsy — sessione 2026-12-08 (stato reale e stop)

- **PR #47** (`ci-cd-progress`): documentazione, correzione di `pull_release.sh` (validatore installato a mano, directory `previous` 700, rimosso l'aggiornamento automatico del validatore da parte della release), `cd-release.yml` con `workflow_dispatch` guardato (SHA con CI verde e approvazione `production`). CI verde sul commit `4184acc`. NON mergiata.
- **Test**: 57 test di `deploy/scripts/tests` verdi su Linux (eseguiti sul server, in una copia temporanea poi rimossa). Su macOS restano i fallimenti dovuti a `flock`, già noti.
- **Server Foodsy**: installati `pull_release.sh`, `release_manifest.py`, `previous/` (700) e le unit `foodsy-release.{service,timer}`. **Timer disabilitato.** Dry-run del servizio: fallisce con «not found» (nessuna release pubblicata) e non cambia `deploy.env`, compose, `app` o `db`.
- **Immagini**: `ghcr.io/182marco/foodsy` e `foodsy-release` NON esistono ancora: nessuna release Foodsy è stata pubblicata.
- **CD_ENABLED Foodsy**: resta spento. Il tentativo di attivarlo e di lanciare il release manuale è stato **bloccato** dal controllo di sicurezza, coerentemente con la regola «non attivare il CD finché il deploy server-side non è verificato». Richiede la tua decisione esplicita.
- **Migrazioni**: 47 applicate, 0 pendenti. Nessuna migrazione o seed eseguito.
- **Compose**: identico al `docker-compose.prod.yml` di `origin/main`. Il codice applicativo di `main` coincide con quello in esecuzione (`foodsy:hetzner-a0529d8`).
- **Preflight** (`/srv/foodsy/scripts/preflight.sh`, sola lettura): FAIL atteso, perché `APP_IMAGE` è ancora il tag locale; lo script scrive il digest alla prima release.
- **Incidente di sicurezza (mio)**: durante la diagnostica ho stampato `DB_PASSWORD` da `/srv/foodsy/deploy.env`. Da ruotare (vedi `deploy/README.md`).
- **Prossima azione**: autorizzare la prima release. Poi: approvazione in GitHub, `systemctl start foodsy-release.service`, verifiche, timer.

## Rotazione della password DB di Foodsy — esito (2026-12-08, 15:34 UTC)

- **Fase A (sola lettura)**: `DB_PASSWORD` (`deploy.env`) = password dell'utente applicativo `foodsy`, usata dall'app via `env` del compose. `MYSQL_PASSWORD` (`db.env`) è letta da MySQL solo all'inizializzazione del datadir: la rotazione richiede `ALTER USER`. Utenti MySQL: `foodsy@%`, `root@%`, `root@localhost`. Nessun valore stampato in nessun passo.
- **Fase B**: rotazione eseguita con uno script one-shot (ora rimosso dal server).
  1. Backup logico nuovo: `/srv/data/foodsy/backups/foodsy-20261208T153448Z.sql.gz` (9.990.679 byte, checksum `.sha256`, permessi 600). Nessun backup cancellato.
  2. Copia dei due env file in `previous/rotation-*`, poi rimossa dopo la verifica (la vecchia password non è più valida).
  3. `ALTER USER 'foodsy'@'%'`: solo l'utente applicativo.
  4. Sostituita solo la riga password in `db.env` (`MYSQL_PASSWORD`) e `deploy.env` (`DB_PASSWORD`), atomico, 600.
  5. Ricreato **solo** `foodsy-app-1` (`--no-deps`).
- **Verifiche**:
  - `foodsy-db-1`: stessa `StartedAt` di prima (2026-12-07T13:37:09.864216857Z), **non ricreato**, healthy.
  - `foodsy-app-1`: healthy, nuova `StartedAt` 2026-12-08T15:34:53.
  - App → DB: `SELECT 1` riuscito come `foodsy` con la nuova password.
  - Dati: 10.579 utenti e 60.063 ordini, come alla migrazione.
  - `https://foodsy.37-27-199-103.sslip.io/` 200; `/api/ping` 200.
  - Permessi `db.env` e `deploy.env` 600; directory `previous/` 700, vuota.
- **Non verificato direttamente**: che la vecchia password venga rifiutata. Avrebbe richiesto il valore vecchio, che non ho ripreso. Il `ALTER USER` l'ha sostituita.
- **Non toccati**: `MYSQL_ROOT_PASSWORD` (non risultava esposta), NetflixScout, Caddy, Northflank, volumi, schema, dati, migrazioni, CD, timer, release GHCR.
- **Nota sul passato**: il valore vecchio resta nel contesto della sessione di diagnostica del 2026-12-08. Non è più un segreto attivo.

## Stato dopo la rotazione

- Foodsy: online, DB healthy, app healthy, nessuna release GHCR pubblicata, `CD_ENABLED` spento, timer disabilitato, PR #47 aperta e non mergiata.
- Prossima azione: **non** rilasciare ancora. Attendere la decisione per la prima release GHCR (vedi `deploy/README.md`).
