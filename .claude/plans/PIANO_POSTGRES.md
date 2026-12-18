# Piano migrazione MySQL → PostgreSQL, fase A (file di ripresa)

Obiettivo: codice compatibile con PostgreSQL, MySQL (e SQLite nei test) restano funzionanti. Nessuna modifica ai dati MySQL esistenti, niente agente AI né RLS, nessuna modifica funzionale.
Aggiornare questo file a ogni step (spunta + note). Su una sessione pulita: leggere «Stato», riprendere dal primo step non spuntato.

## Ambiente di lavoro (PHP non è sull'host: tutto via Docker)
- Stack isolato: progetto compose `foodsy-pg` (rete `foodsy-pg_default`, volumi `foodsy-pg-src`, `foodsy-pg-vendor`, `foodsy-pg_pg_data`); non tocca i container `foodsy-*` attivi né il MySQL del progetto normale.
- PG su: `docker compose -p foodsy-pg --profile pg up -d pg` (immagine `deliveboo-php84` da `docker compose -p foodsy-pg --profile pg build app`).
- **Comandi: `.claude/plans/pg.sh <comando>`**: copia i sorgenti nel volume locale (il bind mount è ~100x più lento su macOS: `composer install` non finiva) e lancia il comando contro il PG isolato. `PGDB=nome` sceglie il database, `DB_CONNECTION=mysql|sqlite` e `NOSYNC=1` per varianti. Prima volta: `.claude/plans/pg.sh composer install --no-interaction`.
  - es. `.claude/plans/pg.sh php artisan migrate:fresh --seed --force`, `.claude/plans/pg.sh php artisan test`
- Pulizia totale: `docker compose -p foodsy-pg --profile pg down -v; docker volume rm foodsy-pg-src foodsy-pg-vendor`.

## Stato
- [x] 1 Ambiente (Dockerfile pdo_pgsql, compose servizio `pg` profilo `pg`, .env.example, pg.sh) — verificato: pdo_pgsql presente, composer install ok
- [x] 2 SqlBuckets (ramo pgsql, `match` sul driver) — scritto; verificato solo via suite su PG (step 8)
- [x] 3 DatabaseSize (measure/analyze pgsql) — scritto; da verificare con `foodsy:demo:maintain`/test (step 9)
- [x] 4 customer_lastName nel SQL grezzo — `App\Database\Dialect::column()` in Tables/RestaurantMetrics
- [x] 5 Ricerche case-insensitive (`Dialect::like()` = ilike su PG in Tables e Platform/UserController) + email `citext` (migration 2026_12_18_020000)
- [x] 6 Migration 2026_12_18_020000_postgres_money_and_email_types (prezzi numeric + citext, solo pgsql) — migrate:fresh su PG ok
- [x] 7 `App\Database\Sequences::sync()` chiamata a fine DatabaseSeeder — verificato: orders_id_seq = max(id) dopo seed (da aggiungere anche a demo:install/adopt)
- [x] 8 Altri dialetti emersi dalla suite su PG
- [x] 9 foodsy:cron su PG — `foodsy:cron --all` su DB seminato (test) con adopt: refresh 25 giorni, aggregati, congelamento, campagne, invarianti, size ok; visitors e maintain --dry-run ok; potatura e visitatori reali coperti da DemoPruneTest/VisitorCleanupTest (verdi su PG)
- [x] 10 CI: job `php-tests-pgsql` in ci.yml (YAML valido; NON eseguito su GitHub, equivalente locale = suite su PG)
- [x] 11 Verifica finale: PG 612 passed/2 skipped; SQLite 613 passed/1 skipped; MySQL 8.0 isolato 611 passed/2 skipped/1 failed (CartTest `logged in account has its own cart`: `'3' !== 3`, fallisce uguale su HEAD senza le mie modifiche = preesistente)
- [x] 12 Documentazione (AGENTS.md, README, dev/mappa.html)

## Note e problemi aperti
- migrate:fresh su PG: ok dopo UNA modifica a migration storica (2026_12_01_000000: `case when is_main then 0 else 1 end` → `then false else true`: letterale boolean valido su MySQL/SQLite/PG, nessun effetto sui DB già migrati).
- migrate:fresh --seed (SEED_PROFILE=test, SEED_AS_OF=2026-11-23) su PG: ok in 15 s. Usare `env SEED_PROFILE=test SEED_AS_OF=2026-11-23` davanti al comando in pg.sh (il default è full: >10 min).
- Aperto: restaurants.name / plates.name / ingredients.name unique restano case-sensitive su PG (MySQL no).
- Prossimo: suite phpunit su PG (`PGDB=foodsy_test .claude/plans/pg.sh php artisan test`; creare prima il DB: `docker exec foodsy-pg-pg-1 createdb -U foodsy foodsy_test`).

## Avanzamento 2026-12-18 (sessione 1)
- Suite su PG (`APP_ENV=testing PGDB=foodsy_test NOSYNC=1 .claude/plans/pg.sh php artisan test`): **612 passed, 2 skipped, 0 failed** (410 s). Suite SQLite (`DB_CONNECTION=sqlite PGDB=:memory:`): 613 passed, 1 skipped.
- Incompatibilità risolte nel codice: SqlBuckets, DatabaseSize, customer_lastName (Dialect::column), ilike (Dialect::like), COALESCE(bigint, varchar) (Dialect::text) in Campaigns/PromotionMetrics, GROUP BY di costante in MonthlyStats (`constant`), ordine implicito del riordino (CartService::reorder `orderBy order_plate.id`), prezzi numeric + citext (migration nuova), sequenze.
- Bug preesistente trovato (non solo PG): `promotions.name` è varchar(80) ma validazione `max:150` e troncamenti a 150 → su MySQL strict e PG errore. Corretto a 80 (StorePromotionRequest, PromotionController).
- Test adattati (non il comportamento): DatabaseSeederTest (`visible = true`), PRAGMA/trigger solo SQLite (`assertForeignKeysIntact`, trigger plpgsql per PG), emptyDatabase con savepoint, fingerprint Continuation per email, orderBy espliciti in VisitorCleanupTest, ordine nomi senza punteggiatura su PG (TablesTabTest), CartTest::concurrent creation saltato su PG (serve una seconda connessione).
- [x] 8 completato (suite verde su PG).
- Prossimo: step 9 (`foodsy:cron --all` su PG), step 10 (CI), step 11 (MySQL isolato), step 12 (docs/mappa).

## Fase B (2026-12-18, sessione 2): migrazione completa, produzione inclusa
Branch di lavoro: `postgres-migration` (pushato; CI GitHub **verde** incluso job PostgreSQL 16, run 50292790877). Non toccare `main` senza OK (ogni push su main genera una release che aspetta l'approvazione di `production`).
Server: `ssh -i ~/.ssh/netflixscout_hetzner root@37.27.199.103` (condiviso con NetflixScout). Solo letture finora. Stato prod rilevato (2026-12-18): MySQL 8.4.13 `foodsy-db-1`, 60.784 ordini, 10.454 utenti, datadir 485 MB, backup 48 MB in `/srv/data/foodsy/backups`, volume `/srv/data` 9.8 GB (4.1 GB liberi), RAM 3.8 GB (1.9 GB liberi), nessun duplicato email case-insensitive, nessuna data zero. Immagini MySQL sul server ~2×1.1 GB (`mysql:8.4` + una `mysql:<none>`).
- [x] B1 Build Docker di produzione con pdo_pgsql: `docker build .` ok (964 MB), `php -m` ha pdo_pgsql, container Apache contro PG: `/`, `/api/types`, `/api/restaurants` 200.
- [x] B2 CI GitHub PG verde.
- [x] B3 Copia dati: `App\Database\Copier` + `php artisan foodsy:db:copy` (connessioni `copy_mysql`/`copy_pgsql`, variabili `COPY_*`). Copia in una transazione sul target, sorgente in snapshot read-only, verifica a righe (digest canonici, somme decimali, sequenze). Provata MySQL→PG e PG→MySQL (rollback), la verifica rileva modifiche di 1 centesimo e di 1 carattere.
- [x] B4 Seed full su PG (`foodsy_full`, 184.121 ordini, seed 68 min di OwnerHistory in Docker su Mac) + `foodsy:demo:adopt` + `foodsy:cron --all` (refresh 123 s, maintain 30 s: aggregati 71 mesi, congelamento 35 mesi, potatura, campagne, visitors): tutto ok. Unica invariante rossa `mario` (0 lapsed): **identica su MySQL** con lo stesso seed (non dipende da PG). Nota: i due seed (MySQL e PG) non danno ordini identici dal 2025-02 in poi (stessi totali, mesi leggermente diversi): dipendenza da un ordine non garantito in qualche query del seeder; innocuo per la migrazione (si copiano i dati, non si rigenerano), da indagare a parte.
- [x] B5 Rehearsal a scala (870.540 righe, 184k ordini, harness locale = script di produzione veri): `rehearse` 142 s, `apply` completo (downtime ~156 s), backup PG + restore check (31 tabelle, conteggi identici), monitor verde, rollback `fast` 15 s, rollback `full` (copia inversa verificata; riga solo-PG ritrovata in MySQL), rollback automatico su errore (6 s), persistenza al restart di PG. Bug trovati e corretti dalla prova: ordinamento chiavi testuali (collation), TRUNCATE in transazione su MySQL, transazione unica troppo grande per MySQL 1 GiB (SIGKILL), ERR trap non ereditato nelle funzioni (ora trap EXIT).
- [x] B6 (scritto e testato in locale: 83 test Python, shellcheck pulito; NON eseguito in produzione) compose prod dual (db MySQL + pg profilo `pg`), script: pg_backup / pg_restore_check / pg_monitor / switch_to_postgres / rollback_to_mysql / decommission_mysql (solo preparato), preflight, prepare_dirs, test Python
- [x] B7 vedi B5
- [x] B8 runbook in deploy/README.md, AGENTS.md, dev/mappa.html. Resta: push, CI, autorizzazioni del proprietario.
Helper locali (non nel repo): /tmp/cp.sh (COPY_* → foodsy-pg-mysql/foodsy_src → foodsy_mig), container `foodsy-pg-mysql` (mysql:8.4 di prova, rete foodsy-pg_default).

### Note operative Fase B (aggiornate)
- Il seed full col `memory_limit` di default di PHP (128M) fallisce in `DemoOwnerHistorySeeder` («Allowed memory size exhausted»): lanciarlo con `php -d memory_limit=-1 artisan db:seed` (vale anche per MySQL, non è un problema di PG: verificare nel rehearsal).
- Script prod: `deploy/scripts/{lib_foodsy,pg_backup,pg_restore_check,pg_monitor,switch_to_postgres,rollback_to_mysql,decommission_mysql}.sh`, unit in `deploy/host/foodsy-pg{backup,monitor}.{service,timer}`, runbook in `deploy/README.md` («Migrazione a PostgreSQL 16»).
- Prova generale locale: container `foodsy-harness` (ubuntu + docker CLI/compose, socket montato, `/srv` locale) esegue gli script di produzione con `FOODSY_PROJECT=rehearsal`, `FOODSY_SYSTEMCTL` finto e `/srv/{foodsy,data/foodsy}` creati in locale (solo sviluppo: i file stanno in scratchpad).
