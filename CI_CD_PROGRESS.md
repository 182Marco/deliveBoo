# CI/CD — checkpoint Foodsy (repository `deliveBoo`)

Ultimo aggiornamento: 2026-12-08, 16:41 UTC, dopo la release `2e219a6` approvata e distribuita. Ambito: Foodsy su Hetzner
(MySQL 8.4), release pull-based da GHCR. NetflixScout è descritto nel suo repository (`deploy/RUNBOOK.md`).

## Stato verificato

| Voce | Stato | Verificato come |
|---|---|---|
| Branch `main` | `2e219a6` (merge PR #48, solo documentazione) | GitHub |
| CI su `main` | `success` su `2e219a6` | run GitHub |
| Release in produzione | commit `2e219a66d6042671c99e352ed1bb76b0f7076a6b` | `release.json` nel bundle |
| Run di release | `48106776032` (automatico da `main`), approvato in `production` da `182Marco`, `success` | GitHub |
| Digest app | `ghcr.io/182marco/foodsy@sha256:890200f43a8cdc283475fdabf9b751d7f718b4dcd2498275252dbf9bac1dc8d0` | uguale in: manifest `app`, `APP_IMAGE` installato, container `foodsy-app-1`, tag `sha-2e219a6` |
| Digest bundle | `ghcr.io/182marco/foodsy-release@sha256:bb7b5621d97a710470e3b3ebee1974b45972ef07e07a0aacb3ab1c312e210643` (tag `prod`) | `docker inspect` dopo il pull |
| Database | `mysql:8.4@sha256:dda33f32…` invariato, healthy | `docker inspect` |
| `CD_ENABLED` | **`true`** (repository `182Marco/deliveBoo`), definitivo | `gh variable get` |
| Timer | `foodsy-release.timer` abilitato e attivo, ogni 5 minuti | `systemctl` |
| Idempotenza | run successivo: `already running … nothing to do`, nessun riavvio | journal |

Deploy di `2e219a6`: `systemctl start foodsy-release.service` alle 16:35 UTC, `release 2e219a6… is healthy`. Il timer
aveva letto il tag prima del push della release (16:32:41): per questo il deploy è stato lanciato a mano.

## Verifiche dopo il deploy (2026-12-08, 16:36 UTC)

- **Container:** `foodsy-app-1` healthy, ricreato alle 16:35:14 con il nuovo digest. `foodsy-db-1` healthy con `StartedAt`
  16:09:29, **invariato**: in questo deploy MySQL non è stato ricreato.
- **HTTP pubblico:** `/` 200 `text/html`; `/api/types` 200 JSON; `/api/restaurantsTopRated` 200 JSON.
- **Database:** `users` 10.579, `orders` 60.063, `restaurants` 208, `migrations` 47 (stessi valori della migrazione). App →
  DB: `SELECT 1` riuscito. Migrazioni: 47 applicate, 0 pendenti. Nessun seed o comando distruttivo eseguito.
- **Volumi e backup:** bind mount `/srv/data/foodsy/mysql` intatto; backup `foodsy-20261208T153448Z.sql.gz` con checksum
  `OK` (600); dump originale `northflank-import.sql.gz` intatto.
- **Rollback baseline:** `/srv/foodsy/previous/` (700) contiene `deploy.env` (600) e `docker-compose.prod.yml` (644) della
  release precedente `e4a65b3` (digest `857390d2…`). Il file residuo della rotazione password del 15:34 non c'è più.

## Correzioni a questo documento

- **`/api/ping` NON è un health check.** Non esiste alcuna rotta con quel nome: la richiesta cade sul fallback della SPA
  e risponde 200 con HTML, anche se il database è spento. Il controllo applicativo e di database è **`/api/types`**
  (JSON letto dal database). Decisione del proprietario: nessuna rotta health dedicata e nessuna release per questo.
- **L'healthcheck dell'immagine** (`Dockerfile`) controlla solo `/`: «healthy» non prova il database. La prova è
  `/api/types` più `migrate:status`.
- **MySQL può essere ricreato dal deploy.** Il primo deploy del 2026-12-08 ha ricreato `foodsy-db-1` (dato intatto). Causa
  più probabile, **non verificata direttamente**: la rotazione della password (15:34 UTC) ha cambiato `db.env`, un
  `env_file` del servizio `db`, e la `up` successiva ha visto la configurazione cambiata. Il deploy di `2e219a6` non l'ha
  ricreato, perché `db.env` non è cambiato. Il controllo corretto è `StartedAt`, conteggi e backup, non solo il nome.

## Decisioni

- **Release solo da `main`.** `cd-release.yml` rifiuta ogni `workflow_dispatch` da altro branch nel job `refuse-branch`,
  prima di build, login GHCR o push. Il job `release` richiede `refs/heads/main`. Il trigger automatico parte solo da una
  `CI` completata con successo su `main`.
- **Approvazione manuale** dell'environment `production` (revisore `182Marco`): ogni release aspetta questa approvazione.
- **`CD_ENABLED=true` è definitivo**: ogni push su `main` con CI verde genera una release in attesa di approvazione. La CI
  di Foodsy non ha filtri sui percorsi, quindi anche una modifica solo documentale su `main` ne avvia una.
- **Timer attivo:** il server controlla il manifest ogni 5 minuti; con digest già installato non ricrea nulla.
- Northflank resta un fallback: non dismesso, non modificato.

## Test e controlli

- `python3 -m unittest discover -s deploy/scripts/tests`: `OK` in un container Linux con Python 3.12 (replica della CI).
  Su macOS restano fallimenti noti in `test_pull_release` (manca `flock`, `stat` è BSD).
- `deploy/scripts/tests/test_cd_release_workflow.py`: 21 test. Valutano la condizione di ogni job con i contesti GitHub,
  eseguono lo script di rifiuto e controllano la coerenza della documentazione (niente `/api/ping` come controllo positivo,
  niente invito a disattivare `CD_ENABLED`, sezione sulla ricreazione di MySQL).
- shellcheck sugli script della CI: `OK`. actionlint sui workflow: nessun errore.

## Rollback

- **Automatico:** se un deploy non è sano, `pull_release.sh` ripristina `previous/` (digest `857390d2…`, release
  `e4a65b3`). Non tocca MySQL né i volumi.
- **Manuale:** ripristinare in `deploy.env` il digest voluto, poi
  `docker compose -p foodsy -f /srv/foodsy/docker-compose.prod.yml --env-file /srv/foodsy/deploy.env up -d --wait`.
- **Dati:** nessuna migrazione distruttiva. Un ripristino del database usa il backup con checksum, con l'app ferma; non è
  automatico.

## Problemi residui

1. **Controllo di salute:** `/api/types` è il controllo di database, ma non c'è una rotta health dedicata. Una rotta che
   verifichi il database richiederebbe una release applicativa: rimandata per decisione.
2. **Ricreazione di `db`:** non prevista dal runbook originale. Può ripetersi a ogni modifica di `db.env` o della
   configurazione del servizio `db`: va trattata come operazione con backup e conteggi annotati (`deploy/README.md`,
   «Ricreazione del container MySQL»).
3. **Ogni merge su `main` genera una release da approvare**, anche documentale. Per evitarlo in futuro si può aggiungere a
   `ci.yml` un `paths-ignore` per i `.md`: decisione da prendere.
4. **`CI_CD_IMPLEMENTATION_PLAN.md`** non esiste in nessuno dei due repository: questo file è il riferimento di stato.
5. **Pacchetto `foodsy` su GHCR:** ci sono versioni senza tag (attestazioni buildx). Non bloccante; da ripulire con una
   policy di retention.
6. **Non verificato:** la visibilità dei pacchetti GHCR per il server (il pull usa credenziali di sola lettura).

## Riferimenti

- Runbook: `deploy/README.md`, sezione «Release da `main`».
- Workflow: `.github/workflows/cd-release.yml`, `ci.yml`.
- Script: `deploy/scripts/pull_release.sh`, `deploy/scripts/release_manifest.py`.
