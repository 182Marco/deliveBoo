# CI/CD — checkpoint Foodsy (repository `deliveBoo`)

Ultimo aggiornamento: 2026-12-08 (dopo la prima release automatica verificata). Ambito: Foodsy su Hetzner (MySQL 8.4),
release pull-based da GHCR. NetflixScout è descritto nel suo repository (`deploy/RUNBOOK.md`).

## Stato verificato

| Voce | Stato | Verificato |
|---|---|---|
| Branch di default | `main` a `e4a65b3` (merge della PR #47) | `git`, GitHub |
| CI su `main` | verde (PHPUnit, Vitest, audit, gitleaks, build Docker e smoke test, test degli script di deploy, shellcheck) | run `48100282902`, `success` |
| Release di `e4a65b3` | `cd-release` run `48100604411`, `workflow_dispatch` da `main`, approvata in `production` da `182Marco`, `success` | GitHub |
| `CD_ENABLED` | **`true`** (repository `182Marco/deliveBoo`): attivazione definitiva | `gh variable get` |
| Immagine applicativa | `ghcr.io/182marco/foodsy@sha256:857390d2a194a42c27661503450c3e8e51ed27d6f9f7fe25957d469b525a279f`, tag `sha-e4a65b3fd27e8883ad271097c22ff79e2274cbfd` | GHCR, digest uguale nel manifest |
| Bundle di rilascio | `ghcr.io/182marco/foodsy-release:prod` (digest `067c01a7…`), tag `sha-e4a65b3…` | GHCR, `release.json` letto dall'immagine |
| Script e compose sul server | identici al bundle (hash `sha256`) | server |
| Timer | `foodsy-release.timer` **abilitato e attivo**, ogni 5 minuti | `systemctl` |
| Idempotenza | seconda esecuzione e prima del timer: `already running … nothing to do`, nessun container riavviato | journal |

Deploy eseguito con `systemctl start foodsy-release.service` alle 16:09 UTC (`release e4a65b3… is healthy`).

## Verifiche sui dati e sui servizi (2026-12-08, dopo il deploy)

- MySQL: 10.579 utenti, 60.063 ordini, 208 ristoranti, invariati rispetto alla baseline. Stesso bind mount
  `/srv/data/foodsy/mysql`. Migrazioni: eseguite, nessuna pendente. Nessuna migrazione o seed è stato lanciato dal deploy.
- Backup: `/srv/data/foodsy/backups/foodsy-20261208T153448Z.sql.gz` con checksum `OK`, permessi 600. Il dump Northflank
  originale `northflank-import.sql.gz` è intatto.
- Pubblico: `https://foodsy.37-27-199-103.sslip.io/` risponde 200. Le API reali leggono il database: `/api/types` e
  `/api/restaurantsTopRated` rispondono 200 con JSON.
- Container: `foodsy-app-1` e `foodsy-db-1` healthy.

## Correzioni a questo documento

- **`/api/ping` NON è un health check.** Non esiste alcuna rotta con quel nome: la richiesta cade sul fallback della SPA e
  risponde 200 con HTML, anche se il database è spento. Non va usato come controllo. Il controllo applicativo e di
  database è **`/api/types`** (JSON letto dal database). Decisione del proprietario, 2026-12-08: nessuna nuova rotta health
  e nessuna release applicativa per questo.
- **L'healthcheck dell'immagine** (`Dockerfile`) controlla solo `/`, cioè la SPA. «healthy» non prova il database: la
  prova è `/api/types` più `migrate:status`.
- **MySQL può essere ricreato dal deploy.** Durante il primo deploy `foodsy-db-1` è stato ricreato (`Recreate` /
  `Recreated`), con il dato intatto. Causa più probabile, **non verificata direttamente**: la rotazione della password del
  2026-12-08 (15:34 UTC) ha modificato `db.env`, che è un `env_file` del servizio `db`; alla `up` successiva Compose vede la
  configurazione cambiata e ricrea il container. Il datadir sta su bind mount, quindi il dato non è toccato; la password
  in `MYSQL_PASSWORD` serve solo all'inizializzazione, quindi la ricreazione non l'ha cambiata. La regola «il deploy non
  ricrea MySQL» è stata quindi **falsa**: la verifica corretta è `StartedAt`, conteggi e backup, non il solo nome.

## Decisioni

- **Release solo da `main`.** `cd-release.yml` rifiuta ogni `workflow_dispatch` da un altro branch nel job
  `refuse-branch` (nessun environment, nessun permesso `packages`), prima di build, login GHCR o push. Il job `release`
  richiede `refs/heads/main`. Il trigger automatico parte solo da un `CI` completato con successo su `main`.
- **Approvazione manuale** dell'environment `production` (revisore `182Marco`): ogni release aspetta questa approvazione.
- **`CD_ENABLED=true` è definitivo**: ogni push su `main` con CI verde genera una release in attesa di approvazione.
  Non va disattivato dopo il primo deploy.
- **Timer attivo**: il server controlla il manifest ogni 5 minuti; con digest già installato non ricrea nulla.
- Northflank resta un fallback: non dismesso, non modificato da questo lavoro.

## Test e controlli eseguiti

- `python3 -m unittest discover -s deploy/scripts/tests`: `OK` (2 skip) in un container Linux con Python 3.12 e PyYAML
  6.0.2 (replica del job CI). Su macOS restano fallimenti noti in `test_pull_release`, perché manca `flock` e `stat` è BSD.
- `deploy/scripts/tests/test_cd_release_workflow.py`: 17 test, valutano la condizione di ogni job con i contesti GitHub ed
  eseguono lo script di rifiuto.
- shellcheck sui quattro script della CI: `OK`. actionlint sui workflow: nessun errore.

## Rollback

- **Codice, automatico**: se un deploy non è sano, `pull_release.sh` torna al digest precedente salvato in
  `/srv/foodsy/previous/` (`deploy.env` e `docker-compose.prod.yml` prima della release). Non tocca MySQL né lo storage.
- **Codice, a mano**: ripristinare in `deploy.env` il digest voluto, poi
  `docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env up -d --wait`.
- **Dati**: nessuna migrazione è stata eseguita. Un ripristino del database usa il backup con checksum sopra, con l'app
  ferma; non è automatico.

## Problemi residui

1. Il controllo pubblico di salute è `/api/types`, non un health check dedicato. Una rotta `/api/health` che verifichi il
   database richiederebbe una release applicativa: rimandata per decisione.
2. La ricreazione di `db` non era prevista dal runbook. Può ripetersi a ogni modifica di `db.env` o della configurazione del
   servizio `db`: va trattata come operazione con backup, conteggi e `StartedAt` annotati (vedi `deploy/README.md`,
   «Ricreazione del container MySQL»).
3. `CI_CD_IMPLEMENTATION_PLAN.md` non esiste nel repository: questo file è il riferimento di stato.
4. Pacchetto `foodsy` su GHCR: oltre alle versioni taggate ci sono versioni senza tag (attestazioni di buildx). Non
   bloccante; da ripulire con una policy di retention, non ora.

## Riferimenti

- Runbook: `deploy/README.md` (procedura «Release da `main`»).
- Workflow: `.github/workflows/cd-release.yml`, `ci.yml`.
- Script di deploy: `deploy/scripts/pull_release.sh`, `deploy/scripts/release_manifest.py`.
