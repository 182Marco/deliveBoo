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
- `CD_ENABLED` di Foodsy resta spento finché il server non scarica le release (il `cd-release` parte solo su push a `main`, non ha `workflow_dispatch`).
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
3. Impostare `CD_ENABLED=true` e fare un push di prova su `main` (o attendere il prossimo): approvare la run di `cd-release` in `production`, poi verificare che il server installi il digest pubblicato.
