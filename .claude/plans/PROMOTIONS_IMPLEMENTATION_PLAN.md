# Piano: sistema promozioni Foodsy + dati demo sempre attuali

> **Stato del piano**: revisione 7 (2026-11-30). Integra D1–D5, il criterio degli ordini programmati, il sistema dati demo
> (§9), le decisioni infrastrutturali (MySQL, Docker unico, Northflank → Fly.io → Hetzner, GitHub Actions giornaliero), la
> **prova tecnica dell'hosting** (step 1b, §9.19: verificata in locale, **bloccata** su Northflank finché l'account non viene
> creato dal proprietario), l'aggiornamento dei dati in locale (§9.18) e l'**obbligo di documentazione** con audit finale
> (§16). L'implementazione parte **solo** dopo l'approvazione esplicita (§15).

> **Come riprendere**: leggi prima **Stato**. Ogni step completato è `[x]` con data e note; uno step iniziato
> e non finito resta `[ ]` con «in corso: …». Si lavora in ordine, uno step alla volta, e questo file si
> aggiorna **prima** di passare allo step successivo. Mai segnare `[x]` senza aver eseguito la verifica
> indicata nello step (§13). Branch di partenza: `feat/saved`; consigliati `feat/demo-data` (fase A) e
> `feat/promotions` (fasi B–D).

## Stato

> Legenda: **[x] completato** (fatto e verificato) · **[~] verificato solo in prova** (misurato in un ambiente isolato, nulla
> di implementato nel repository) · **[!] bloccato** (serve un intervento del proprietario) · **[ ] da fare**.
> Step corrente: **20 — sito: borsa, checkout, ricevuta, «I miei ordini»** (fase C; lo step 19 ha già il menu con `at` e le
> etichette in `utils/deals.js`). Lo step 9 è
> chiuso: il cron giornaliero gira su GitHub Actions contro Northflank. Il 2026-12-02 il proprietario ha approvato la prova su Northflank: le
> risorse **restano accese e generano costi a listino** (~11,5–11,9 $/mese, copertura dei 20 $ non confermata). Riepilogo
> cloud e comandi: `.claude/plans/NORTHFLANK_RESUME_CONTEXT.md`.

**Analisi e piano**
- [x] 0a. Analisi del codice e prima stesura — 2026-11-30
- [x] 0b. Approfondimenti: segmenti misurati, ordini programmati, statistiche, verifica UX — 2026-11-30
- [x] 0c. Decisioni D1–D5, conferma `served_at`, progetto del sistema dati demo — 2026-11-30
- [x] 0d. Conservazione 36 mesi, aggregati, controllo spazio — 2026-11-30
- [x] 0e. Revisione 5: MySQL, GitHub Actions, visitatori, test temporali, installazione e deploy — 2026-11-30
- [x] 0f. Revisione 6: ricerca hosting gratuiti, Docker, risveglio dalla landing, frequenze ridotte — 2026-11-30
- [x] 0g. **Revisione 7**: generazione giornaliera decisa (§9.8), aggiornamento in locale (§9.18), prova tecnica (§9.19),
  obbligo di documentazione e audit finale (§16), registro con stati distinti — 2026-11-30
- [x] 1. Piano in root + memoria — 2026-11-30

**Fase 0 — Fattibilità dell'hosting**
- [~] 1b-locale. Immagine di produzione e MySQL isolati con i limiti di Northflank `nf-compute-20`: build, migration, seed,
  tempi e memoria misurati (§9.19) — 2026-11-30. Nessun file del repository modificato.
- [~] 1b-northflank-lettura. Account del proprietario collegato alla CLI (`northflank` 0.16.0, contesto `foodsy`, team
  `marco182s-team`) e ispezione **in sola lettura** del progetto `default` completata — 2026-11-30 (risultati in §9.19,
  «Ispezione del progetto Northflank»). Nessuna risorsa creata o modificata.
- [~] 1b-northflank-costi. Analisi dei costi della configurazione definitiva (MySQL 8.4.11, `nf-compute-20`, 6 GB NVMe, TLS,
  privato + servizio Laravel `nf-compute-20` pubblico sulla porta 80) **in sola lettura** con CLI/API e documentazione
  ufficiale — 2026-11-30 (evidenze in §9.19, «Analisi dei costi della configurazione definitiva»). Stima a listino
  ~11,50–11,90 $/mese; copertura dei 20 $ del Sandbox **non verificata**.
- [~] 1b-northflank-supporto. Nessuna risposta del supporto: il 2026-12-02 il proprietario approva comunque la prova e la
  cancellazione della cache Docker del Codespace.
- [x] 1b-northflank-prova. — 2026-12-02. Creati nel progetto `default`: addon `foodsy-mysql` (MySQL 8.4.11, `nf-compute-20`,
  6 GB NVMe, TLS, privato), secret group `foodsy-env` (variabili di produzione + alias `DB_*` dall'addon, `APP_KEY` generata
  senza stamparla), servizio combinato `foodsy-web` (`nf-compute-20`, porta 80 pubblica, build dal `Dockerfile` di `main` su
  Northflank con CI disattivata: nessuna build automatica ai push). Al posto dell'immagine su GHCR (il token del Codespace non
  può pubblicare pacchetti) la build la fa Northflank dal repository già collegato. Esito e misure in §9.19 «Prova su
  Northflank». Nota: il `README`/`Dockerfile` non cambiano finché lo step 9 non definisce `deploy.yml`.
- [ ] 1b-fly. Non necessario: Northflank ha superato la prova.

**Fase A — Dati demo sempre attuali**
- [x] 2. Migration `demo_state`, colonne `demo_key`, `users.last_login_at`; `Timeline`, `DemoGuard`, `DemoRows`, `DemoLock`, `config/demo_data.php`
  — 2026-12-02, branch `feat/demo-data`. Anche `DemoState` (chiave → JSON) e il listener `RecordLastLogin`. `history_months = 35`
  conta il mese d'installazione (as-of 2026-11-23 → epoch 2024-01-01, come `owner_history.from`). Verifica: `TimelineTest`,
  `DemoGuardTest`, `DemoRowsTest` (proprietà, legacy, lock, last_login_at) 24 verdi; `migrate` → `rollback --step=3` → `migrate`
  su SQLite temporaneo; suite completa 430 PHP + 458 JS verdi, `route:list` ok, `npm run build` ok. DB di sviluppo **non**
  migrato (si farà allo step 26). Doc: mappa (FILES, `demo_state` in DB_TABLES/DB_ALONE), AGENTS (trappola «Dati demo»),
  README («Dati demo sempre attuali») aggiornati.
- [x] 3. Seeder relativi al tempo + profilo `public`: via le date assolute, scrittura di `demo_key`, test esistenti adeguati
  — 2026-12-02. `Support\SeedTime` (giorno d'installazione = timeline di `demo_state`, altrimenti `SEED_AS_OF`, vuoto = oggi;
  `phpunit.xml` lo fissa a 2026-11-23); `OrderHistorySeeder::from()/to()` (22 mesi prima del mese d'installazione → 2 giorni
  prima), `DemoOwnerHistorySeeder` con `owner_history.months` (35; test 3), `STORIES` in mesi prima dell'installazione,
  rincari per anni prima dell'anno d'installazione; vacanze di Mario come regola annuale (primo lunedì dal 28 luglio, 14
  giorni: riproduce le date di prima); `ReviewsSeeder` limitato al giorno d'installazione e ai soli ordini con `demo_key`;
  `SavedSeeder` relativo. `App\Demo\DemoKeys` = formule uniche delle chiavi (riusate da adopt allo step 4), scritte da tutti i
  seeder di `users`, `restaurants`, `plates`, `orders` (2021 = `legacy:`), `reviews`. Profilo `public` in `config/seeding.php`.
  Verifica: `SeededDemoKeysTest` (5) + suite 435 PHP / 458 JS verdi, `route:list` ok. Seed in SQLite temporaneo con as-of
  2026-11-23: **`full` identico a §1.1** (184.780 ordini 2021-01-03 → 2026-11-23, 30.996 clienti, Romiti 174.569 su 33 locali,
  Mario 271, 144.000 recensioni, 261 ristoranti, 6.528 piatti, 0 righe senza `demo_key`, 208 MB, 466 s con Xdebug attivo);
  **`public`** 60.999 ordini, 10.617 clienti, Romiti 57.847 (minimo 35 ordini al mese per locale), Mario 250, 47.652
  recensioni, 208 ristoranti, 5.389 piatti, 76 MB. Doc: mappa (SeedTime, DemoKeys, test, seeder e config), AGENTS (regole
  seeder e `SEED_AS_OF`), README (profilo `public`, date relative) aggiornati; `.claude/plans/PIANO_DATASET.md` da allineare allo step 25.
- [x] 4. `foodsy:demo:install` (esplicito, protetto, idempotente) e `foodsy:demo:adopt` (DB esistente, non distruttivo)
  — 2026-12-02. `DemoInstall` (marcatore installing → seeder → installed, lock, ripresa con profilo e giorno del marcatore,
  rifiuti di §9.15), `DemoAdopt` + `App\Demo\Adoption` (riconosce le righe seminate con le stesse chiavi di `DemoKeys`, scrive
  solo `demo_key` dove è null, `--dry-run`, mai in production, limite = mezzanotte UTC dopo il giorno d'installazione perché
  lo storico di Romiti chiude il giorno in UTC). Seeder storici con `data()` statico (Users, Restaurants, Plates). Verifica:
  `DemoInstallTest` (7: installazione = seed dello stesso giorno, rilancio senza effetti, ripresa dopo interruzione, rifiuti,
  lock), `DemoAdoptTest` (3: chiavi identiche a un'installazione, righe dei visitatori e ordini reali anche di Mario non marcati,
  dry-run, rifiuti); la riproducibilità (`DemoInstallReproducibilityTest` del piano) è dentro `DemoInstallTest`; suite 445 PHP
  verdi, `route:list` ok. Verifica sul caso reale (SQLite temporaneo): seed `full` con as-of
  2026-11-23 (233 s con Xdebug spento), tutte le `demo_key` azzerate, `adopt --as-of=2026-11-23 --profile=full` in 39 s → marcate
  31.057 utenti, 261 ristoranti, 6.528 piatti, 184.780 ordini, 144.000 recensioni, **impronte delle chiavi identiche** a quelle
  scritte dai seeder in tutte e cinque le tabelle. Doc: mappa (comandi in FILES e CMDS, Adoption, test), AGENTS (comandi e regola
  install/adopt), README (sezione dati demo) aggiornati.
- [x] 5. Generatore di continuità `App\Demo\Continuation` (ordini, clienti, recensioni, persona Mario)
  — 2026-12-02. Unità (ristorante demo, giorno di Zurigo) con `Rng("live:<ristorante>:<data>")`; domanda dei seeder (livello
  finale delle storie di Romiti con stagione e giorno della settimana, `VOLUME` degli altri), memoria scorrevole di 180 giorni
  dei clienti per locale (ritorno 75 %, peso = ordini × 0,8^mesi dall'ultimo), nuovi dai bacini sintetici con account alla
  prima apparizione, solo piatti e ristoranti demo; persona Mario con la routine di `CustomerProfilesSeeder` e un locale di
  Romiti «adottato» ogni anno; stati, consegne, recensioni (40 min–48 h dopo la consegna, 90 % Romiti / 45 % altri) e risposte
  (Romiti 1–3 giorni) come funzioni pure di riga e momento; chiusura degli ordini dei seeder rimasti «in corso»; voti
  ricalcolati con `RestaurantRating::refresh`. Orizzonte `horizon:orders`, chiavi `live:…`. Scostamenti dal §9.5: popolarità dei
  piatti fissa per piatto (non dagli ultimi 90 giorni, per restare indipendente da quando gira); recensioni inappropriate con
  probabilità 1/90 nei locali 0, 5, 10… di Romiti invece di «ogni ~60 giorni»; niente unicità dei testi per locale.
  Verifica: `DemoContinuationTest` (5: una corsa = corse giornaliere + orarie del giorno corrente; pause e recupero a blocchi di
  4 giorni; niente nel futuro né due volte; ogni locale di Romiti vende e Mario ordina; righe dei visitatori mai usate) — livello
  L2 del §11.2 (DST e 29/2 restano allo step 24); suite 450 PHP verdi. Misura sul profilo `public` (SQLite, as-of 2026-11-23,
  install 90 s in locale): 9 giorni generati in **3,2 s** (527 ordini, 19 clienti nuovi, 372 recensioni, 29 ordini chiusi),
  seconda corsa 0,2 s senza scritture; Romiti 58,8 ordini/giorno contro 66,6 nello storico di novembre, altri 4,1 contro 3,7;
  86,5 % degli ordini consegnati di clienti registrati recensiti; 81 % di clienti di ritorno; Mario 1 ordine in 9 giorni (atteso
  ~3, nella variabilità). Comandi `refresh`/`status` allo step 6. Doc: mappa (Continuation, test), AGENTS (regola sul
  generatore), README aggiornati.
- [x] 6. `foodsy:demo:refresh`, `foodsy:demo:maintain`, `foodsy:demo:status`, invarianti
  — 2026-12-02. `DemoRefresh` (guardia + lock, lock occupato = exit 0, `--max-days`, tetto `max_run_seconds`, errore = giorno
  annullato e run fallito), `DemoMaintain` (per ora solo invarianti, `--dry-run`), `DemoStatus` (`--json`, exit 1 se non è una
  demo installata, generazione ferma da più di `stale_after_days`, ultimo run fallito o invariante rotta), `App\Demo\RunLog`
  (`run:<compito>` + `run_history` di 200), `App\Demo\Invariants` (vendite del gruppo Romiti ieri e l'altro ieri, ogni locale
  negli ultimi 14 giorni, clienti abituali e inattivi, Mario abituale/abbandonato/mai provato, recensione senza risposta in 7
  giorni, inappropriata in 90, nessun ordine demo nel futuro, ordini negli ultimi 30 giorni). Soglie scelte per non dare falsi
  allarmi nei giorni tranquilli (il §9.5 chiedeva ordini negli ultimi 3 giorni per ogni locale: con il profilo `public` un
  locale su 33 resterebbe spesso a zero per caso). Segmenti e campagne si aggiungono con i loro step. Verifica:
  `DemoCommandsTest` (6), `DemoOwnershipTest` (parte refresh: due anni di refresh + manutenzione mensili; tutto ciò che
  hanno scritto le persone resta identico, tranne `reviews.is_current` che è derivato da `RestaurantRating`), suite 458 PHP
  verdi. **Su Northflank** (commit `f333862`): `status`, `refresh`, `maintain` funzionano; l'invariante `no_future` ha trovato
  52 ordini dopo l'istante dell'installazione: i seeder riempivano l'intero giorno d'installazione. Corretto alla radice:
  `Timeline::forInstall()` e `SEED_AS_OF` vuoto ora valgono **ieri** (ultimo giorno completo) e oggi lo scrive `refresh`
  (test `testWithoutADayTheHistoryEndsYesterdayAndNothingIsInTheFuture`); sull'istanza di Northflank i 52 ordini diventano
  passati entro le 00:59 di Zurigo del 3/12. Doc: mappa (comandi, Invariants, RunLog, test, CMDS), AGENTS, README aggiornati.
- [x] 7. Conservazione: aggregati (`stats_monthly`, `promotion_stats`), verifica e congelamento, potatura ordinata, spazio MySQL
  — 2026-12-03, branch `feat/demo-data`. Migration `create_stats_monthly_and_promotion_stats_tables`; `App\Demo\MonthlyStats`
  (calcolo dal dettaglio con le definizioni di `OrderMetrics`/`RestaurantMetrics`, upsert, verifica con `checksum`
  ordini:somma, congelamento), `App\Demo\Pruning` (blocchi da 1.000: recensioni demo → `order_plate` → ordini demo, poi voti dei
  locali toccati), `App\Demo\DatabaseSize` (information_schema / SQLite, `size_history`, soglie, ANALYZE), `maintain` con
  l'ordine fisso del §9.12, `status` con aggregati e spazio; letture oltre la finestra in `App\Analytics\Archive` (totali,
  serie mensili, ristoranti/zone/cucine, clienti del mese, voti e minuti di consegna mensili) + avviso
  `platform.charts.archivedNote` in statistiche partner e backoffice. **Scostamenti dal §9.12**: (a) mesi **UTC**, non di
  Zurigo (`Timeline::retentionStart` cambiato): le statistiche raggruppano per mese UTC, così un mese è tutto dettaglio o tutto
  aggregato in ogni grafico; (b) tre ambiti per mese (`scope_key` `r:<id>`, `o:<id>`, `all`, UNIQUE con `month`) invece di una
  riga per ristorante: i clienti distinti di un gruppo o della piattaforma non si sommano dai locali; (c) `pruned_at`: un mese
  congelato e verificato viene potato anche in una corsa successiva (ripresa dopo il limite di tempo), mai prima del
  congelamento; un mese che non si verifica ferma il congelamento da lì in poi; (d) le colonne sconti/promo di
  `stats_monthly` (`discount_total`, `promo_orders`, `promo_value`) si aggiungono allo step 10 con `orders.discount`;
  `promotion_stats` esiste già vuota. Verifica: `StatsMonthlyTest` (4: righe = metriche del dettaglio nei tre ambiti, seconda
  manutenzione identica e mese corrente escluso, statistiche identiche dopo congelamento e potatura, avviso nella pagina),
  `DemoPruneTest` (4: solo righe demo dei mesi congelati, `PRAGMA foreign_key_check` vuoto, ordini/recensioni delle persone e
  2021 intatti, verifica fallita = stop dal mese guasto, ripresa dopo il limite di tempo, `--dry-run` senza scritture),
  `DemoOwnershipTest` completo (due anni: potati i mesi fino al 2025-10, dati delle persone identici), `DemoCommandsTest`
  (status con aggregati e soglia di spazio); suite 467 PHP + 458 JS verdi, `route:list` ok, `npm run build` ok. Misure sul
  MySQL di sviluppo (seed `full`, **sola lettura**, container usa-e-getta): DB **268 MB** (orders 106 MB con indici,
  order_plate 80, reviews 49, users 12); aggregati di **71 mesi → 6.433 righe in 12,7 s**. Doc: mappa (FILES, DB_TABLES/
  DB_ALONE, CMDS), AGENTS (trappola «Dati demo», riga Statistiche, comando), README, `.env.example` (`DEMO_DB_WARN_MB`/`DEMO_DB_MAX_MB`).
- [x] 8. Pulizia dei dati dei visitatori (`foodsy:demo:visitors`, 90 giorni)
  — 2026-12-03, branch `feat/demo-data`. `App\Demo\VisitorCleanup` + comando `foodsy:demo:visitors [--dry-run]` + passo 0 di
  `maintain` (prima degli aggregati, saltato con motivo se `DemoGuard::VISITORS` lo nega), `visitors` tra i run di `status`,
  `visitor_max_users` (200) e `visitor_max_orders` (5.000) in `config/demo_data.php`. Ordine di §9.14 in una transazione
  (recensioni → `order_plate` → ordini → preferiti, carrelli → pivot dei piatti e piatti, cancellati davvero → orari, cucine,
  `stats_monthly` dei locali, ristoranti → utenti e `password_resets`), poi voti dei locali toccati; gli aggregati dei mesi aperti
  li ricalcola il passo 1 di `maintain`. **Scostamenti**: (a) i passi 1–2 di §9.14 (promozioni e utilizzi) si aggiungono allo
  step 10 con le tabelle; (b) controllo preliminare = tutti gli account demo con `demo_key` e più utenti marcati che visitatori
  da eliminare (il piano chiedeva «almeno quelli attesi dal profilo», che non sono registrati da nessuna parte); (c) un piatto
  ancora su un ordine che resta non si elimina (`order_plate` lo perderebbe per cascade); (d) un ristorante dove la simulazione
  ha ordini o piatti demo non si elimina mai, e un visitatore che lo possiede non è considerato visitatore. Verifica:
  `VisitorCleanupTest` (6: inattivo 96 giorni eliminato con tutto, `PRAGMA foreign_key_check` vuoto; attivo 88 giorni e login
  recente conservati; ordini, recensioni, piatti e preferiti vecchi degli account demo e ordini vecchi degli ospiti eliminati,
  account demo e admin intatti, voto ricalcolato; nessuna riga con `demo_key` toccata; `--dry-run`; limite = stop senza
  cancellare e `status` rosso; `demo_key` mancanti = stop; spenta senza `DEMO_INSTANCE`/`DEMO_VISITOR_CLEANUP`, dentro `maintain`
  solo sull'istanza demo); suite 473 PHP verdi, `route:list` ok (nessuna modifica JS). Doc: mappa (FILES, CMDS), AGENTS, README.
- [x] 9. GitHub Actions (`demo-cron.yml` giornaliero, `deploy.yml`, `demo-install.yml`), deploy Docker sul provider,
  `/api/ping` + snippet della landing **solo se il provider sospende l'app**, test temporali di base
  — 2026-12-03, branch `feat/demo-data`. **Parte nel repository fatta e verificata** (495 test PHP, 458 JS, build, route:list):
  `foodsy:cron` (`DemoCron`: compiti dovuti da `RunLog` in giorni di Zurigo, `refresh` ogni `generate_every_days`, `prune` =
  verifica/congelamento/potatura/ANALYZE/spazio ogni `maintenance_every_days`, il resto della manutenzione e la potatura dei
  carrelli a ogni run, `--all`; 3 tentativi di connessione da `cron_retry_seconds`; demo non installata, migration pendenti o
  lock occupato = exit 0; compito fallito = exit 1), `DemoRefresh::generate` e `DemoMaintain::perform($weekly)` estratti per
  essere chiamati sotto il lock del cron; `foodsy:demo:lock acquire|release|status`; `Schedule::command('foodsy:cron')` alle
  04:23 di Zurigo in `routes/console.php`; `status` segnala un cron senza successo da più di 36 h e mostra `cron`/`prune`;
  card «Dati demo» (`App\Demo\Freshness` + `<x-platform.demo-data>`, nel layout `platform` su Mappe e Grafici, rossa oltre
  `stale_after_days`); workflow `demo-cron.yml`, `deploy.yml`, `demo-install.yml` + `.github/scripts/nf-artisan.sh`
  (Artisan dentro il servizio con exit code) e `nf-wait-rollout.sh`; `Dockerfile` con `$PORT` e solo Apache all'avvio;
  `render.yaml` rimosso. Test: `DemoCronTest`, `CronDueTasksTest`, `DemoLockTest`, `WorkflowConfigTest`,
  `DemoDataCardTest`, `DemoCalendarTest` (L1 di §11.2: 2.922 giorni, ore dei cambi d'ora, finestra dei 36 mesi).
  **Scostamenti**: (a) `PingTest`/`/api/ping`/CORS/landing **non fatti**: Northflank non sospende il servizio (§9.17 li
  prevede solo in quel caso); il controllo del deploy usa `php artisan about` dentro il container invece di `/api/ping?ready=1`;
  (b) il MySQL di Northflank è privato: i workflow non usano PHP sul runner ma la CLI di Northflank (`northflank exec`), con
  secret `NORTHFLANK_TOKEN` e variabili `NF_PROJECT`, `NF_SERVICE`, `NF_ADDON` nell'environment `production`; (c) servizio
  combinato: il codice nuovo parte qualche secondo **prima** della migration (lacuna documentata in `deploy.yml`; si chiude
  con un job di migration separato sulla stessa build, che è una risorsa Northflank nuova); (d) il primo deploy con
  `deploy.yml` trova sul servizio il commit `a9f1809` senza `foodsy:demo:lock`: quel deploy va fatto a mano (build + migrate).
  **Prova su Northflank (2026-12-03, approvata dal proprietario)**, eseguita da Codespace con gli stessi script dei workflow:
  `nf-artisan.sh` restituisce l'exit code di Artisan (0 e 1 verificati); backup dell'addon `before-step-9` (completato in
  ~1 min; la CLI vuole `--input '{"name": …}'`); build del commit `b1bdcbb` (un servizio combinato costruisce solo da uno
  **sha**, non da un branch: corretto in `deploy.yml`); `nf-wait-rollout.sh` (legge `deployedSHA` e
  `status.deployment.status` con `jq`) → `foodsy:demo:lock acquire` → `migrate --force` (`stats_monthly` in 1 s) → `release`.
  Primo `foodsy:cron` (con `env DEMO_DATA_REFRESH=true`, perché nel secret group l'interruttore è ancora spento): 53,6 s, 1 giorno
  generato, 31 ordini chiusi, 71 mesi aggregati (3.667 righe), 35 mesi congelati (2021-01 … 2023-11, solo `legacy`), nulla da
  potare, DB 119 MB, invarianti tutte ok; secondo run: solo manutenzione quotidiana, 43,7 s; `status` exit 0. Sito: home 1,5 s
  (prima richiesta dopo il rilascio), `/api/restaurants` 0,09 s. Job di migration separato **valutato e non creato**: la
  finestra del servizio combinato è di pochi secondi e le migration sono solo additive; si riconsidera se una migration
  dovesse rompere il codice vecchio.
  **Resta al proprietario** (operazioni negate a Claude dal sistema di permessi):
  1. nel secret group `foodsy-env`: `DEMO_DATA_REFRESH=true` e `DEMO_VISITOR_CLEANUP=true` (oggi `false`);
  2. su GitHub, environment `demo-cron` (senza revisori) e `production` (revisore = proprietario), ognuno con secret
     `NORTHFLANK_TOKEN` (meglio un token di **team** con un ruolo API limitato al progetto `default`: servizi exec/build/read,
     backup degli addon) e variabili `NF_PROJECT=default`, `NF_SERVICE=foodsy-web`, `NF_ADDON=foodsy-mysql`;
  3. portare `.github/` su `main`: GitHub esegue `schedule` e `workflow_dispatch` solo per i workflow del branch di default.
  Fatto questo: un run manuale di `demo-cron.yml` dalla scheda Actions e lo step passa a `[x]`.
  **Primo run su GitHub fallito (2026-12-03, run 47108494809, `main` @ `b589e6d`)**: «No CLI context present». Causa
  verificata: nel job `NF_TOKEN`, `NF_PROJECT` e `NF_SERVICE` erano **vuoti** (nel log un secret presente compare come `***`):
  l'environment `demo-cron` esiste ma non ha secret e variabili (o sono stati messi altrove, per esempio nell'environment
  `foodsy-web` creato dalla build di Northflank). La sintassi del login è corretta (provata con un token valido in una HOME
  isolata: contesto salvato in `$HOME/.northflank/config.json`, che gli step dello stesso job condividono: niente HOME o
  shell unica da impostare). Difetto nostro: la CLI 0.16.0 esce con **0** anche quando il login fallisce, quindi l'errore
  compariva solo allo step dopo. Correzione: `.github/scripts/nf-login.sh` (valori vuoti → errore che nomina l'environment;
  login; controllo del contesto salvato; lettura del servizio), usato dai tre workflow; il token arriva solo a quello step.
  Provato in locale nei 4 casi (vuoti, token finto, token valido, servizio inesistente); `WorkflowConfigTest` lo verifica.
  **Da sistemare su GitHub**: secret `NORTHFLANK_TOKEN` e variabili `NF_*` dentro gli environment `demo-cron` e `production`;
  `production` oggi **non ha revisori** (0 regole): `deploy.yml` partirebbe senza approvazione.
  **Secondo run fallito (2026-12-03, run 47115230878, `main`)**: «Choose the project to use … User force closed the prompt».
  Causa verificata: il token ora arriva (`NF_TOKEN: ***`), ma `NF_PROJECT` e `NF_SERVICE` sono ancora **vuoti** nel job; la CLI
  riceve `--project ""` e chiede il progetto (riprodotto in locale con stdin chiuso: stesso messaggio; con `--project default
  --service foodsy-web` `exec` non chiede nulla, provato il 2026-12-03). `default` è l'ID corretto (appId
  `/marco182s-team/default/foodsy-web`). Probabile origine: `NF_*` creati come **secret** invece che come **variabili**
  (`vars.*` legge solo la scheda Variables), oppure fuori dall'environment `demo-cron`. Su `main` manca ancora `nf-login.sh`, che
  avrebbe fermato il job allo step di login con l'elenco dei valori vuoti. Permessi del token RBAC «Harness project
  automation» non verificabili da qui: servono, nel progetto `default`, lettura dei servizi e **Command exec** sui servizi
  (cron e install), più avvio delle build e backup degli addon (deploy); nessun privilegio Owner.
  Correzione minima proposta: (1) variabili `NF_PROJECT`, `NF_SERVICE`, `NF_ADDON` nella scheda **Variables**
  dell'environment; (2) portare `1a9da0d` (`nf-login.sh`) su `main`; (3) in `nf-artisan.sh` stesso controllo dei valori vuoti e
  `< /dev/null` sull'`exec`, così un prompt fallisce subito invece di aspettare.
  **Correzione 3 applicata** (2026-12-03, su approvazione, solo `feat/demo-data`): `nf-artisan.sh` si ferma con
  `${NF_PROJECT:?}`/`${NF_SERVICE:?}` **prima** di chiamare la CLI e chiude lo stdin dell'`exec` (`< /dev/null`); il token non
  arriva mai a questo script. Test `WorkflowConfigTest::testTheExecScriptIsNeverInteractive`; prova locale con una CLI finta
  nel PATH (valori vuoti o assenti → exit 1 e CLI mai chiamata; valori presenti → stdin chiuso anche se il chiamante scrive,
  exit code di Artisan restituito, nessun secret nell'output). Suite PHP: 497 passati, 1 saltato. Nessuna operazione su
  Northflank, cron reale non eseguito. Restano al proprietario i punti 1 (variabili nella scheda Variables) e 2 (`main`).
  **Portati su `main` (2026-12-03)**: `1a9da0d` (login verificato), `61e69d2` (solo documenti: diagnosi del prompt, base di
  testo del successivo) e `ceae8a6` (`nf-artisan.sh` non interattivo), più questo aggiornamento; push in **fast-forward**,
  nessun cherry-pick, nessun duplicato. Nota: quei tre commit erano stati creati per errore sul `main` locale (il branch
  corrente era passato a `main` dopo il fast-forward da `feat/demo-data`) e i push di `feat/demo-data` non li includevano:
  fino a questo push non esistevano su GitHub. `feat/demo-data` riallineato allo stesso commit. Controlli sull'albero
  pushato: PHP 497 passati (1 saltato), JS 458, build, `route:list`, `bash -n` sugli script, diff senza token o stringhe simili
  a credenziali. Nessuna operazione su Northflank, cron reale non eseguito. Resta al proprietario: variabili `NF_*` nella scheda
  **Variables** degli environment, poi un run manuale di `demo-cron.yml`.
  **Run 47123838595 (2026-12-03, `main`) verde ma senza lavoro**: login ok, `exec` ok (il token RBAC ha Command exec), poi
  «Nothing to do: Demo data is switched off (DEMO_DATA_REFRESH=false)». Lo step resta `[!]` finché il proprietario non mette
  `DEMO_DATA_REFRESH=true` (e `DEMO_VISITOR_CLEANUP=true`) nel secret group `foodsy-env` e un nuovo run stampa «Cron done».
  **Chiuso il 2026-12-03**: interruttori accesi dal proprietario; run 47130510474 (`main`, 1 min 8 s) → «Due: daily upkeep»,
  pulizia visitatori attiva (0 righe), 59 mesi aggregati, invarianti tutte ok, «Cron done in 42.7 s». Proposta accettata e
  applicata: con `APP_ENV=production` e `DEMO_INSTANCE=true` un `DEMO_DATA_REFRESH=false` fa uscire `foodsy:cron` con **exit 1**
  (job rosso + email di GitHub) invece di un verde senza lavoro (`DemoCronTest::testSwitchedOffIsAnErrorOnlyOnThePublicDemo`).
  Da osservare (L5 di §11.2): i run pianificati delle 03:23 UTC dei prossimi giorni e il controllo a 7 giorni (step 27).

**Fase B — Promozioni** (in corso)
- [x] 10. Migration e modelli delle promozioni, `config/promotions.php`
  — 2026-12-03, branch `feat/demo-data`. Migration `2026_12_04_000000_create_promotions_tables` (`promotions`,
  `promotion_targets`, `promotion_redemptions`, colonne e indici di §3, `demo_key` UNIQUE sulle due tabelle principali) e
  `2026_12_04_010000_add_discount_to_orders_and_order_plate`; provate anche su MySQL 8.0 usa e getta (su, `rollback --step=2`, su).
  Modelli `App\Promotion` (costanti di tipo, ambito, destinatari, stato; `status`, contatori, `activated_at`, `demo_key` non
  fillable; soft delete; `isLocked()`), `App\PromotionTarget`, `App\PromotionRedemption` (nulla fillable); relazioni
  `Restaurant::promotions()`, `Order::redemptions()`, pivot `order_plate` con `discount`/`promotion_id`; cast di
  `orders.subtotal`/`discount`. `config/promotions.php` con le soglie di §4.2. **Sistema dati demo**: `DemoRows::PROMOTION_TABLES`
  (promozioni e utilizzi demo passano dalla stessa porta; separate da `TABLES` perché i seeder non le riempiono: le campagne
  demo arrivano allo step 22); `Pruning` cancella gli utilizzi demo prima degli ordini; `VisitorCleanup` completa i passi 1–2 di
  §9.14 rinviati dallo step 8 (utilizzi → target e promozioni → resto; una promozione con utilizzi demo o di ordini che restano
  non si cancella; attività di un visitatore e dei locali orfani include le promozioni modificate; contatori ricalcolati per le
  promozioni che restano). Verifica: `PromotionModelTest` (5), `VisitorCleanupTest` (+1), `DemoPruneTest` (utilizzo demo potato);
  suite PHP 504 passati (1 saltato), JS 458, build, `route:list`. **Scostamenti**: `Promotion::state()` e lo scope `liveAt`
  passano allo step 11 con `PromotionSchedule` (sono la stessa regola di calendario). **Northflank**: il prossimo deploy porta due
  migration additive (nessun effetto sui dati esistenti).
- [x] 11. Motore `PromotionEngine` + `PromotionSchedule` + `OpeningSchedule::servedAt` + test
  — 2026-12-03, branch `feat/demo-data`. `OpeningSchedule::departure($chosen, $now)` = la regola che stava in
  `Api\OrderController::departure()` (stesso comportamento, il controller ora la chiama) e `OpeningSchedule::servedAt()`
  (partenza o adesso; `false` = scelta rifiutata, che la borsa sostituirà con la partenza predefinita). `App\Promotions\`:
  `PromotionSchedule` (date semiaperte UTC, giorni e fascia in ora di Zurigo, fascia oltre mezzanotte = giorno d'inizio),
  `Customer` (segmenti, null = ospite; utilizzi per promo), `Quote` (centesimi interi, `toArray()` in euro, prezzo unitario
  netto × quantità = totale di riga), `PromotionEngine::quote()` con le regole 1–8 di §2.3 e i suggerimenti `min_subtotal`,
  `min_items`, `login`, `expires_before_departure`. Su `Promotion`: `state($now)` (`scheduled`/`live`/`expired`/`exhausted`,
  scaduta prima di esaurita), `isExhausted()`, scope `liveAt($momento)` (date, contatori e budget in SQL; giorni e ore in PHP
  con `PromotionSchedule`). Verifica: `PromotionEngineTest` (11), `PromotionScheduleTest` (5, con i giorni del cambio d'ora),
  `ServedAtTest` (4), `OpeningScheduleTest` invariato e verde. **Scelte**: (a) il motore riceve i segmenti già calcolati
  (`Customer`): `Audience` è lo step 12; (b) le promo `amount_off` valgono solo sull'ordine e `special_price` solo sui piatti
  (combinazioni diverse ignorate dal motore; il form dello step 17 non le permetterà); (c) il limite per cliente degli ospiti
  (per email) si controlla al pagamento (step 13): nel preventivo l'email non c'è; (d) suggerimento `login` solo agli ospiti,
  mai a un cliente fuori segmento (non gli si rivela il segmento).
- [x] 12. Segmenti `Audience` + comando `foodsy:segment-examples` + test sui dati
  — 2026-12-03, branch `feat/demo-data`. `App\Promotions\Audience`: `profiles()` (una query aggregata per cliente del
  locale: ordini pagati non annullati fino ad adesso, ultimo ordine, ordini e spesa in centesimi per finestra; solo account
  `customer` non bannati), `matches()` con le regole di §4.2 (`config/promotions.php`), `params()` (default + `audience_params`,
  solo chiavi note, interi ≥ 0), `spendCutoff()` (percentili sulla spesa dei clienti del locale nella finestra, lista ordinata in
  cache `promotions:spend:r…:w…:<ora UTC>` per `platform.cache_seconds`), `customer()` → `Customer` (segmenti con le regole di
  default, utilizzi `paid` per promo, verifica con gli override di una promo; ospiti, ristoratori, admin e bannati = ospite),
  `members()`/`reach()` (conteggi per segmento; `new` = account cliente attivi senza ordini pagati nel locale). `Customer::belongsTo`
  accetta i parametri della promo e `PromotionEngine` gli passa `audience_params`. Comando `foodsy:segment-examples [slug]
  [--customer=] [--limit=3]` in sola lettura (esempi solo tra gli account sintetici con `demo_key`, mai visitatori né account
  demo di `config/demo.php`, che hanno password proprie; la password non viene stampata). Verifica: `AudienceTest` (7), suite
  PHP 531 passati (1 saltato), JS 458, `route:list`, build. **Misure** (SQLite temporaneo, seed con as-of = ieri 2026-12-02,
  adesso = 2026-12-03, 33 locali di Romiti, min / tipico per locale):
  `full` (3 min 12 s di seed) → new ~29.000 · regular **101** / ~135 · frequent **24** / ~43 · occasional **71** / ~135 ·
  lapsed **180** / ~250 · top_spenders **53** / ~90 · low_spenders **133** / ~225 (soglie a Seefeld ≥ €59,50 e ≤ €29,50);
  `public` (1 min 25 s) → new ~10.000 · regular **32** · frequent **5** · occasional **13** · lapsed **67** · top **17** ·
  low **41**: ogni segmento popolato in ogni locale con le soglie di §4.2 anche sul profilo pubblico, nessuna modifica alle
  soglie. Comando: 7 s per i 33 locali del `full`; `Audience::customer()` 186 ms a cache fredda e 85 ms con le soglie in cache
  su SQLite (vedi note). Mario: `full` copre new, regular, occasional, lapsed, low_spenders; `public` new, occasional, lapsed,
  low_spenders (**manca `regular`**, vedi note). **Scelte**: i limiti per cliente degli ospiti (per email) restano allo step 13;
  le invarianti di `App\Demo\Invariants` (`customer_mix`, `mario`) non sono ancora riscritte su `Audience` (vedi note).
- [x] 13. Ordine: `Api\OrderController`, utilizzi, `expected_total` + test
  — 2026-12-03, branch `feat/demo-data`. `Api\OrderController@store`: `served_at` = partenza (`departure()`, o adesso),
  `Audience::customer($user, $locale, $now, $email)`, poi **nella transazione dell'ordine** `Redemptions::locked()` (promo attive
  del locale con `lockForUpdate` + target) e utilizzi del cliente riletti (`Customer::withUsed`), `PromotionEngine::quote()`;
  `expected_total` (facoltativo, `numeric`) diverso da `Quote::total()` → 200 `{errors: {total: [api.order.totalChanged]}, quote}`,
  transazione senza scritture e nessun addebito. Ordine: `price` = totale addebitato, `subtotal`, `discount`; righe con
  `discount` (sconto di riga) e `promotion_id`; risposta con `subtotal`/`discount`. `App\Promotions\Redemptions`: `reserve`
  (un utilizzo `pending` per promo applicata, `discount`, `eligible_subtotal` = valore su cui ha agito, `served_at`, email in
  minuscolo), `confirm` dopo `PAID` (sotto lock: `paid`, `first_order` = nessun altro ordine pagato nel locale per account o
  email senza maiuscole, `redemptions_count`/`discount_total` incrementati in SQL; un errore qui non trasforma l'ordine pagato in
  errore), `release` su `FAILED` (utilizzi cancellati); gateway irraggiungibile = ordine e utilizzi restano `pending`.
  `usedBy()` = utilizzi `paid` + `pending` recenti per account **o** email dell'ospite (decisione (c) dello step 11).
  **Prenotazioni in attesa**: i contatori contano solo `paid` (§3), quindi `locked()` aggiunge in memoria gli utilizzi `pending`
  creati negli ultimi `promotions.pending_hold_minutes` (15, config nuova): due pagamenti contemporanei non si dividono l'ultimo
  utilizzo né l'ultimo euro di budget, e un pagamento interrotto smette di bloccare dopo 15 minuti. `Quote::applied` ha anche
  `eligible` (centesimi, non esposto in `toArray()`). Stringa `api.order.totalChanged` nelle 5 lingue. Verifica:
  `PromotionOrderTest` (7), test di pagamento, carrello, riordino e personalizzazione invariati; suite PHP 538 passati
  (1 saltato), JS 458, `route:list`, build. **Non fatto qui** (step 20): il checkout non manda ancora `expected_total` e non
  mostra lo sconto; finché la borsa non mostra i prezzi scontati (step 14 e 20) un ordine con una promo attiva viene addebitato
  **meno** di quanto la borsa mostra, mai di più.
- [x] 14. Carrello: `pricing`, parametro `at`, preventivo + test
  — 2026-12-03, branch `feat/demo-data`. `App\Promotions\Pricing::quote($locale, $righe, $user, $at)`: promo attive del
  locale, segmenti con `Audience::customer` (solo se c'è almeno una promo attiva: la borsa è chiesta a ogni clic),
  `served_at` = `OpeningSchedule::servedAt` sull'`at` chiesto, con un orario rifiutato o non leggibile = partenza predefinita
  (mai un errore, §2.2 regola 1). `CartService::snapshot($cart, ?User, $at)` (prima `bool $forUser`) aggiunge `pricing` =
  `Quote::toArray()` con le righe identificate da `plate_id:options_key` come `items[].line`; `cart.total` resta il listino
  (il sito lo usa fino allo step 20). Tutte le rotte `/api/cart*` leggono `at` da query o body. `POST /api/cart/quote`
  `{lines, at}` → `{pricing}` fuori dal gruppo `cart.token` (funziona con `CART_SERVER=false`), stesso throttle `cart`, 422
  `not_on_menu` / `invalid_options`. **`promoEnded`**: migration `add_promotions_to_carts_table` (`carts.promotions` json = id
  applicati all'ultimo prezzo); `CartService::endedPromotions()` dà la notice una volta per ogni promo uscita dalla borsa che
  è in pausa, eliminata, scaduta, esaurita o non ancora iniziata (una promo uscita per una soglia non raggiunta ha la sua `hint`,
  una fuori fascia per la partenza scelta nessun messaggio). Verifica: `PromotionCartTest` (6: `pricing`, `at` in body e query e
  rifiutato, **borsa = preventivo = ordine** con `expected_total`, preventivo del carrello locale, segmenti e `login`,
  `promoEnded` una volta); `CartTest` aggiornato (`pricing: null` nel carrello vuoto); suite PHP 544 passati (1 saltato), JS 458,
  `route:list` (rotta nuova), build, migration `migrate`/`rollback` su SQLite. **Scostamenti**: il ricalcolo al cambio di
  partenza e i getter `cartPricing`/`cartDiscount`/`cartHints` sono lato sito (step 20). **DB di sviluppo e Northflank**: una
  migration additiva in più (allo step 26 e al prossimo deploy).
- [x] 15. Menu, catalogo e `GET /api/deals` + test
  — 2026-12-03, branch `feat/demo-data`. `App\Promotions\Deals` = unica regola dell'«offerta usabile» fuori dalla borsa:
  `liveAt(adesso)` (date, limiti, budget) + `PromotionSchedule::matches` sulla partenza predefinita del locale **se è oggi**
  (Zurigo) + destinatari (`all` o segmento del cliente, via `Audience` solo se una promo ha segmento o limite per cliente) +
  utilizzi per cliente non finiti. `forRestaurants()` (migliore per locale: «per te», percentuale equivalente, id),
  `home()` (una card per locale, ristoratori bannati esclusi, ordine «per te» → valida adesso → percentuale → `rating_score`
  → id, `promotions.deals_limit`), `ofRestaurant()` (tutte le promo in corso con `locked`, `for_you`, `applies` alla partenza
  chiesta; quelle già usate al massimo dal cliente sono nascoste). Dati strutturati (`kind`, `scope`, `value`, `percent`
  equivalente, condizioni, target, calendario, `ends_today`, `now`): l'etichetta la scrive il sito (step 19). Percentuale
  equivalente: `amount_off` sul minimo d'ordine o su `promotions.deals_reference_subtotal` (30 €, config nuova);
  `special_price` = risparmio migliore tra i suoi piatti. `PromotionEngine::platePrices()` = prezzo promo di una porzione
  semplice per piatto con le stesse regole di `quote()` senza le condizioni sulla borsa (`conditional` lo dice); le promo
  d'ordine non cambiano mai il prezzo di un piatto. `restaurantsMenu/{slug}?at=`: `promotions`, `served_at`, `promo` per piatto
  (null senza promo; calcolato solo se il locale ne ha). `deal` sulle card di `restaurantsTopRated`, `restaurantsSearch`,
  `restaurants/{ids}`. `GET /api/deals` (`Api\DealController`, `throttle:60,1,deals`). Verifica: `PromotionMenuTest` (6),
  `DealsTest` (5); suite PHP 555 passati (1 saltato), JS 458, `route:list`, build. **Rinviato**: `subtotal`/`discount` in
  `GET /api/me/orders` passano allo step 20 con «I miei ordini». **Da misurare allo step 19**: tempo di `/api/deals` e degli
  elenchi con molte promo demo (step 22); se serve, cache breve per gli ospiti.

**Fase C — Interfacce**
- [x] 16. Area partner: elenco e azioni + test
  — 2026-12-03, branch `feat/demo-data`. Rotte nel gruppo `admin`: `GET promotions/{slug}` (`admin.promotions.index`),
  `POST promotions/{id}/activate|pause|resume|duplicate`, `DELETE promotions/{id}` (`throttle:30,1,promotions`, contatore
  proprio). `PromotionPolicy@manage` (proprietario del locale **e** non bannato) registrata in `AppServiceProvider`; violazioni →
  `admin/notYours/promotion`. `Admin\PromotionController`: elenco con stato derivato (`Promotion::state(now)`), ordine «attive →
  programmate → in pausa → bozze → esaurite → scadute», chip per stato con conteggi (`all`, `live`, `scheduled`, `paused`,
  `draft`, `ended` = scadute + esaurite; filtro sconosciuto = tutte), paginazione 10, KPI di ogni card da `promotion_redemptions`
  `paid` + `orders.price` (utilizzi, sconti concessi, valore ordini; mai dai contatori), «Già usata: regole bloccate» se ha
  utilizzi. Azioni: attiva (bozza → attiva, `activated_at` solo alla prima attivazione), pausa (attiva → in pausa), riattiva;
  uno stato inatteso (doppio clic, pagina vecchia) non cambia nulla; attivare/riattivare rispetta `max_live_per_restaurant`
  contando le attive in corso o programmate, sotto `lockForUpdate` sul ristorante (errore `flash.tooMany`). Duplica = bozza con
  gli stessi campi fillable e target (non i piatti eliminati), senza contatori, utilizzi né `demo_key`, nome «… (copy)» tagliato
  a 80 caratteri. Elimina con `deleteConfirm`: soft se ha utilizzi (restano negli storici), altrimenti definitiva (i target in
  cascata). `App\Promotions\PromotionSummary` (`parts()`/`sentence()`): frase deterministica nelle 5 lingue (sconto e prodotti;
  destinatari, giorni con intervalli «Mon–Fri», fascia, date in ora di Zurigo con `ends_at` escluso = «fino al» giorno prima,
  condizioni, limiti; categorie nell'ordine di `Plate::COURSES`, piatti per nome fino a due poi contati). Bottone «Promotions»
  (icona nuova `tag`) nella scheda del locale; badge nuovi `ui-badge--outline` (in pausa) e `ui-badge--muted` (concluse) in
  `ui.css` al posto di «light» (bianco su card bianca); stili `adm-promo-*` in `admin.css`; gruppo `partner.promotions` e
  `partner.notYours.promotion` in `strings.json` (etichette dei segmenti `audience.*` e giorni `days.*` riusabili dal form).
  Verifica: `PromotionAdminTest` (9: proprietà, policy con ban, azioni, limite, duplica, elimina soft/definitiva, stati, filtri,
  ordine, KPI, frase in EN e IT), `RoutesTest` (+6 rotte); suite PHP 564 passati (1 saltato), JS 458, `route:list`, build;
  prova visiva su SQLite temporaneo (seed `test` + 5 promo) a 1280 e 390 px, nessun overflow orizzontale.
  **Scostamenti**: il bottone «Nuova promozione», lo stato vuoto con i preset e «Modifica» arrivano con lo step 17 (le rotte
  `create`/`edit` non esistono ancora): oggi lo stato vuoto è solo un messaggio. Doc: mappa (controller, policy, summary, viste,
  test), AGENTS (riga Promozioni), README (funzioni del ristoratore) aggiornati.
- [x] 17. Area partner: form rapido + endpoint `reach`
  — 2026-12-03, branch `feat/demo-data`. **Rotte** (gruppo `admin`): `GET promotions/create/{slug}[?preset=]`,
  `POST promotions/store/{slug}`, `GET promotions/edit/{id}`, `PUT promotions/{id}` (`throttle:30,1,promotions`),
  `GET promotions/reach/{slug}` (`throttle:60,1,promotion-reach`); le rotte `create/edit/reach` stanno **prima** di
  `promotions/{slug}`. **`App\Promotions\PromotionForm`**: campi del form (`kind`, `value`, `target` ∈ menu/courses/plates/order,
  `courses[]`, `plates[]`, `exclude[]`, `audience`, `audience_params[]`, `starts_on`/`ends_on` = giorni di Zurigo con «fino al»
  compreso → `ends_at` = mezzanotte di Zurigo del giorno dopo, `weekdays[]` 0 = lunedì → maschera, `time_from`/`time_to`, condizioni,
  limiti, `name`), `DEFAULTS` (= default lato server), `PRESETS` (7 idee: `menu20`, `happyHour` 18–20, `welcome` −€5 min €20 nuovi
  1/cliente, `winback` −15% inattivi 1/cliente, `frequent` −10%, `special` prezzo speciale senza valore, `lunch` lun–ven 11–15
  −15%), `FROZEN`, `fromPromotion()`, `attributes()`, `targets()` (esclusioni solo se il target non è «piatti» e mai su una
  categoria inclusa), `toModel()` (riepilogo server di un form non salvato). **`StorePromotionRequest`**: autorizza con la policy
  (fallita = vista `admin/notYours/promotion`, non 403), `prepareForValidation` riempie i campi mancanti coi default (target e
  valore di default seguono il tipo; con `_form=1` le liste assenti sono vuote e `stackable` falso), su una promo usata
  sostituisce i campi `FROZEN` con quelli salvati e non li rivalida; regole: % 1–`max_percent`, € 0,5–1000 **solo** con target
  `order` e `min_subtotal` > valore (chiude in parte il problema del totale zero, vedi note), prezzo speciale 0,5–9999 **solo** con
  `plates` e sotto il prezzo di ogni piatto scelto, categorie tra quelle del menu, piatti del locale non eliminati, parametri del
  solo segmento scelto (`prohibited` gli altri, `share` 1–99), `ends_on ≥ starts_on`, `ends_on` passato vietato con «Attiva»,
  almeno un giorno, ore entrambe e diverse, `intent` draft/activate/save. **Controller**: `store`/`update` in transazione;
  «Attiva» passa da `activateIfRoom` (lock sul ristorante + `Promotion::liveCount`, spostato sul modello e usato anche da
  pausa/riattiva); oltre il limite la promo resta bozza con flash `created` + `promotionError`; nome vuoto = titolo del riepilogo
  (80 caratteri); una promo usata aggiorna solo nome, `ends_at`, `max_redemptions`, `max_per_customer`, `budget`; `update` di una
  bozza con `activate` la attiva, di una attiva/in pausa mantiene lo stato. `reach`: `Audience::members(…, 0)` → `{segments:
  {seg: {count, cutoff (€ o null)}}}`; con `?audience=&params[...]` ricalcola i parametri di un segmento; i conteggi di default
  in cache `promotions:reach:r{id}:<ora UTC>` per `platform.cache_seconds`; non proprietario = 403 JSON. **Vista**
  `admin/promotions/form`: idee (solo in creazione; senza JS sono link `?preset=`), tipo e valore, «Su cosa» con chip categorie
  e piatti con ricerca e prezzo scontato accanto; `<details>` Per chi (card dei segmenti con conteggio e soglia, parametri del
  solo segmento scelto, gli altri `disabled`), Quando (date, chip giorni + Tutti/Feriali/Weekend, Tutto il giorno/Pranzo/Cena/
  Sera tardi + ore), Condizioni (minimi, chip esclusioni + «Escludi bevande», cumulabile), Limiti; ogni titolo mostra il valore
  corrente; sezioni aperte se non di default o con errori; promo usata = fieldset `disabled` + avviso con «Duplica». Riepilogo:
  colonna 20rem sticky da 900 px, sotto barra sticky in basso con sola frase + bottoni (dettagli, anteprima e avvisi nascosti,
  classe `adm-promo-aside-extra`). Bottoni: bozza/nuova = «Salva bozza» + «Attiva» (primario), attiva/in pausa = «Salva».
  **JS**: `jsBack/promotionForm.js` (in `vite.config.js`) + `jsBack/promotionSummary.js` puro (stessa frase del PHP, valori delle
  sezioni, anteprima con sconto in centesimi half-up, avvisi: altre promo attive/programmate, segmento a 0 clienti, sconto ≥ 50 %).
  Elenco: bottone «Nuova promozione», stato vuoto con le 7 idee, «Modifica» su ogni card. Stringhe: `partner.promotions.form.*`
  e `flash.created`/`saved`. Verifica: `PromotionFormTest` (7), `tests/js/promotionSummary.spec.js` (2, stesse frasi del PHP in
  EN e IT), `RoutesTest` (+5); suite PHP 571 passati (1 saltato), JS 460, `route:list`, build; prova con Chromium su SQLite
  temporaneo (seed `test`): idea → «Attiva» funziona a 1280 e 390 px, nessun overflow, nessun errore in console. Doc: mappa
  (controller, request, form, JS, test), AGENTS (riga Promozioni), README aggiornati.
- [x] 18. Verifica UX §6.4 (numeri annotati)
  — 2026-12-03, branch `feat/demo-data`. Misura con Playwright (Chromium) a 1280 e 390 px su SQLite temporaneo (seed `test`),
  locale `the-garage` (ha la portata pizza), partendo dall'hub del locale; numeri e decisioni nella nota «verifica UX, step 18».
  **Modifiche**: (1) S1 non rispettava «1 cambio pagina» → le 7 idee sono anche nell'elenco (`admin/promotions/partials/ideas`,
  `<details>` aperto se il locale non ha promozioni) come card con la frase di `PromotionSummary` (`PromotionController::ideas()`),
  «Attiva» = `POST store` con `preset` + `intent=activate`, «Personalizza» = form compilato; il prezzo speciale (senza piatti)
  ha solo «Scegli i piatti». `StorePromotionRequest` accetta `preset` in creazione: default = quell'idea (i campi inviati
  vincono), nome di default = etichetta dell'idea (due idee sullo stesso menu restano distinguibili). (2) Sui telefoni la barra
  del riepilogo mostra anche gli avvisi importanti (0 clienti nel segmento, sconto ≥ 50 %); «altre promozioni attive» resta solo
  da 900 px (`warnings()` di `promotionSummary.js` ora restituisce `{ key, text }`). Stringhe `partner.promotions.ideas.*`.
  Verifica: `PromotionFormTest` (+1, idea in un clic), `promotionSummary.spec.js` aggiornato; suite PHP 572 passati (1 saltato),
  JS 460, `route:list`, `npm run build`; percorsi della mappa tutti esistenti. Doc: mappa (vista, partial, form), AGENTS (riga
  Promozioni: `preset`), README (idee nell'elenco) aggiornati.
- [x] 19. Sito: home «Offerte», card ristorante, pagina ristorante, card piatto
  — 2026-12-03, branch `feat/demo-data`. **Primitive** in `ui.css`: `ui-badge--deal` (paprika `--brand-strong` + testo chiaro,
  AA) e `ui-price--was` (barrato, `--ink-muted`). **Etichette** solo in `utils/deals.js` (`dealBadge` «−20%» / «€5 off» /
  «Special price», `dealTarget`, `dealConditions`, `dealWhen` con giorni `Intl` e ultimo giorno a Zurigo, `dealChip`,
  `weekdaysText`, `money`); stringhe `site.deals.*`. **Scostamento**: il bundle del sito non ha i nomi delle portate (stanno in
  `partner.plates.courses`, 29 × 5 lingue): `Deals::present` aggiunge `course_names` tradotti nella lingua della richiesta
  invece di duplicarli (`DealsTest` +1). **Home**: `components/DealsSection` subito dopo l'hero (`GET /api/deals`, `fetchDeals`
  in `api/catalog.js`): card 3:2 con badge, cuore, voto (o «New on Foodsy»), cosa, condizioni, chip «Per te» e «Finisce oggi» /
  «Dalle 18:00»; rail sotto i 1200 px (frecce da 900), 4 colonne da 1200; nascosta senza offerte. **Card ristorante**: badge su
  `TopRated` (in basso a sinistra, la posizione è in alto), `RestByTypes` (in alto a sinistra) e suggerimenti della ricerca.
  **Pagina ristorante**: `components/PromoStrip` sotto i fatti del locale (rail sui telefoni, griglia da 900 px): badge, cosa,
  condizioni, giorni e ore; `locked` ospite → «Accedi per sbloccare» apre `LoginPrompt` (nuova chiave `title` del prompt),
  `locked` cliente → «Riservata ad alcuni clienti», `applies` falso → «Non valida all'orario di partenza scelto» (card attenuata).
  `getMenuAndDetails` manda `at` = partenza della borsa se è di quel locale e `RestMenu` ricarica la pagina del menu quando la
  partenza cambia. **Card piatto**: badge dell'offerta nella posizione di «non disponibile» (che vince), prezzo barrato +
  prezzo `promo` dell'API (con testo per lettori di schermo «Prima …, ora …»), «Con condizioni» se `conditional`.
  `PlateCustomizer` non cambia qui (sconto sulla base: step 20 con la borsa). Verifica: `tests/js/deals.spec.js` (5), smoke
  delle rotte con offerte in home e nella pagina del locale (+1 test, home senza offerte nasconde la sezione), `DealsTest`,
  `PromotionMenuTest`; suite PHP 573 passati (1 saltato), JS 466, `route:list`, build. Prova con Chromium (seed `test` + 7
  promo di prova sul SQLite temporaneo) a 1280 e 390 px: nessun overflow, nessun errore in console; corretti durante la prova
  la striscia che usciva dal contenitore a 1280 px e «0.0 · 0 reviews» sulle card senza recensioni. Tempi locali (SQLite, 11
  promo attive): `/api/deals` ~0,17 s, `restaurantsTopRated` ~0,16 s, menu ~0,16 s, ricerca ~0,13 s: nessuna cache per ora
  (rimisurare su MySQL con le campagne dello step 22). **Lunghezza della home**: 6 sezioni, la rail delle cucine resta (la
  sezione Offerte sparisce quando non ci sono offerte); da rivedere con il copione demo dello step 27. Doc: mappa (DealsSection,
  PromoStrip, deals.js, spec, Home, RestMenu, Plate), AGENTS (riga Promozioni, primitive negli Stili), README (cliente, `/api/deals`)
  aggiornati.
- [ ] 20. Sito: borsa, checkout, ricevuta, «I miei ordini»
- [ ] 21. Risultati delle campagne (`PromotionMetrics`, anche oltre 36 mesi tramite aggregati), ordine partner, email

**Fase D — Campagne demo, verifica, deploy e documentazione** (nessuno step iniziato)
- [ ] 22. `App\Demo\Campaigns`: calendario, applicazione reversibile allo storico demo, continuità, aggregati delle campagne
- [ ] 23. Test JS + coerenza prezzi end-to-end
- [ ] 24. Suite temporale completa (§11.2): 8 anni simulati giorno per giorno + finestre orarie critiche
- [ ] 25. Documentazione delle fasi (controllo che ogni step abbia aggiornato `dev/mappa.html`, `AGENTS.md`, `README.md`, §16.1) + `dev/DATI_DEMO.md`
- [ ] 26. Adozione sul DB di sviluppo (`migrate` + `adopt` + `refresh` + campagne), senza ricrearlo
- [ ] 27. Verifica finale, primo deploy pubblico, controllo dopo 7 giorni e copione demo
- [ ] 28. **Audit documentale finale dell'intero repository** (§16.2): `dev/mappa.html`, `AGENTS.md`, `README.md` confrontati con
  il codice, discrepanze anche dei commit precedenti. **Il piano non è concluso finché questo step non è completato.**

**Decisioni che richiedono l'approvazione del proprietario**: elenco in §15.

## Problemi aperti / note di lavoro

- **2026-12-03 · verifica UX, step 18** (Playwright/Chromium, 1280 × 900 e 390 × 844, seed `test`, `the-garage`; interazioni =
  clic, tocco o campo compilato contati dall'hub del locale, incluso il clic su «Promotions»; il tempo è quello dell'automazione,
  non di una persona):

  | Scenario | Obiettivo | Misurato (1280 e 390 px uguali) | Esito |
  |---|---|---|---|
  | S1 idea «−20% su tutto il menu» | ≤ 3, 1 cambio pagina | elenco vuoto **2** (Promotions → Attiva), elenco con promo **3** (+ apri «Parti da un'idea»), 1 cambio pagina, ~1,2 s | ok (prima dello step: 2 cambi pagina) |
  | S2 «−10% sulle pizze» | ≤ 5 | **6** dall'hub = **5** dall'elenco (Nuova → 10 → Categorie → Pizza → Attiva), 2 cambi pagina, nessun campo avanzato | ok: il percorso atteso di §6.4 conta dall'elenco |
  | S3 articolata | ≤ 14, 0 cambi pagina nel form, nessuna modale | **13** (Promotions → apri idee → Personalizza «Riconquista» → Categorie → Pizza → Quando → Feriali → Cena → a 20:00 → fino al 31/12 → Condizioni → min 30 → Attiva); «1 per cliente» già dall'idea, che apre da sola Per chi e Limiti | ok |
  | S4 dall'elenco | 1–2 ciascuna | Modifica, Duplica, Pausa, Riattiva = **1** clic ciascuna | ok |

  Altri criteri: nessun overflow orizzontale; nessun errore in console; ogni sezione chiusa mostra il valore («Lapsed customers»,
  «Mon–Fri · 18:00–20:00 · until 31 Dec 2026», «min. order €30.00», «1 per customer»); il riepilogo cambia a ogni interazione;
  idee e chip raggiungibili con Tab (radio/checkbox dentro `label.ui-chip`, non `button aria-pressed`: scelta mantenuta, funziona
  anche senza JS). Screenshot (non versionati) in `/tmp/claude-1000/s/985454983100/scratchpad/pw/shots/` (elenco vuoto/pieno,
  form nuovo, S2, S3, barra a 390 px); script ripetibile `pw/ux.mjs <larghezza>` nello stesso scratchpad. Da rivedere più avanti:
  (1) nella card dell'elenco una promo con nome generato ripete la frase (titolo = riepilogo); dalle idee ora il nome è
  l'etichetta dell'idea, dal form vuoto resta la frase; (2) «Personalizza» non precompila il nome (il form usa la frase se vuoto);
  (3) i conteggi dei segmenti sul seed `test` sono quasi tutti 0 (`lapsed` 0, avviso visibile): misurarli sul `public`
  allo step 26.

- **2026-12-03 · totale zero, stato dopo lo step 17**: il form vieta € di sconto senza un ordine minimo maggiore e un prezzo
  speciale ≥ prezzo del piatto, quindi un'unica promo non porta più l'ordine a €0. Resta il caso **cumulabile**: righe scontate +
  € sull'ordine sullo stesso subtotale idoneo (es. −50 % sui piatti + −€15 con minimo €20 su €30) può arrivare a €0, e Braintree
  rifiuta €0. Da chiudere allo step 23 (coerenza prezzi): minimo addebitabile nel motore o nel controller.

- **2026-12-03 · azioni sulle promo demo (step 16)**: l'account demo Federico può mettere in pausa, duplicare o eliminare
  anche le promozioni con `demo_key` (le campagne dello step 22): sull'istanza pubblica un visitatore può quindi spegnere una
  campagna demo. Da decidere allo step 22 (ripristino dalle campagne a ogni `foodsy:cron`, o azioni negate sulle righe demo).

- **2026-12-03 · totale zero (step 13)**: una promo `amount_off` è limitata al subtotale idoneo e un `special_price` può
  valere 0, quindi un ordine può arrivare a €0,00; il gateway fake lo accetta, Braintree no. In parte chiuso allo step 17 (vedi «totale zero, stato dopo
  lo step 17»).

- **2026-12-03 · segmenti (step 12), da riprendere**: (1) sul profilo `public` Mario non è `regular` in nessun locale di
  Romiti (lo è nel `full`), mentre §4.4 lo prevede: l'invariante `mario` usa ancora la definizione approssimata «ultimo ordine
  ≤ 120 giorni» e passa. Da decidere con la rotazione dei locali della persona Mario (§9.5) se allineare l'invariante ad
  `Audience` e garantire `regular` anche sul `public`. (2) L'invariante «ogni segmento non vuoto in ogni locale di Romiti»
  (§9.5) non è ancora in `Invariants`: sul profilo `test` regular, frequent e lapsed sono vuoti alla data fissa dei test, quindi
  va tarata per profilo (o controllata solo su `full`/`public`). (3) Su SQLite senza statistiche la query del profilo di un solo
  cliente sceglie l'indice `status` invece di `(user_id, created_at)` (85 ms); su MySQL va misurata allo step 26: se lenta, un
  indice `(restaurant_id, user_id, created_at)` con una migration nuova.

- **2026-12-03 · limiti noti delle letture oltre i 36 mesi** (step 7): (1) dopo la potatura «clienti nuovi» nei mesi ancora in
  dettaglio conta il primo ordine **rimasto** nel DB: un cliente il cui primo ordine è stato potato torna «nuovo» (i mesi
  congelati restano esatti); (2) con filtro città o cucina i clienti di un mese congelato sono sconosciuti (0 nel grafico);
  (3) un mese congelato conta intero se il periodo lo tocca; (4) i clienti distinti dei KPI coprono solo il dettaglio. Oggi
  nessun effetto visibile: con 35 mesi di storico la prima potatura demo arriva ~12 mesi dopo l'installazione (prima vengono
  congelati solo i mesi del 2021, mai potati). Gli aggregati non accelerano ancora le statistiche a cache fredda (vedi sotto):
  per farlo servirebbe leggere da `stats_monthly` anche i mesi chiusi non congelati (decisione rinviata allo step 9).

- **2026-12-02 · statistiche lente a cache fredda su Northflank** (profilo `public`, 0,2 vCPU): `/admin/stats` del gruppo di
  33 locali 16,5 s e `/platform/charts` 10,6 s al primo caricamento, poi 0,3 s per 600 s (`platform.cache_seconds`). Per la
  demo dal vivo è troppo. Opzioni da decidere allo step 7 (aggregati) o 9 (cron): riscaldare le chiavi di cache principali
  alla fine di `foodsy:cron`, TTL più lungo sull'istanza demo (i dati cambiano una volta al giorno), letture da
  `stats_monthly` per i mesi chiusi. Più CPU costa (piano `nf-compute-50` ~12 $/mese).

- **2026-12-02 · disco del Codespace al 100 %** (~275 MB liberi su `/workspaces`): bastano per test e build, **non** per
  build Docker o seed `full`. Liberare spazio (es. `docker builder prune`, ~5,7 GB di cache) è una decisione del proprietario.

- **2026-11-30 · Northflank, analisi costi (sola lettura)**: progetto `default` vuoto in `europe-west`; MySQL 8.4.11 disponibile;
  `nf-compute-20` = 0,2 vCPU condivisa + 512 MB, **5,40 $/mese** per istanza (API); 6 GB NVMe ≈ 0,70 $/mese; totale stimato
  Laravel + MySQL + storage + traffico **~11,50–11,90 $/mese**; crediti dell'account **0 $**; i «fino a 20 $/mese di risorse
  gratuite» pubblicizzati non hanno un meccanismo documentato (sconto, quota, rinnovo, voci coperte); **non verificato** che
  MySQL gestito e storage siano coperti; gli alert di fatturazione sono solo notifiche, **nessun tetto di spesa** documentato.
  Inviata richiesta al supporto Northflank: **in attesa di risposta**. Nessuna risorsa creata, nessun upgrade, nessun addebito
  autorizzato; deploy bloccato.

- **2026-11-30 · prova 1b in locale** (dettagli §9.19): immagine di produzione costruita, migration e seed `test` riusciti
  nell'immagine `--no-dev`, app e MySQL entro i limiti di `nf-compute-20`; seed `full` non misurabile qui (disco del
  Codespace esaurito durante la prova, vedi sotto).
- **2026-11-30 · incidente disco del Codespace**: le build e il seed `full` di prova hanno riempito il disco (100 %,
  `/workspaces` compreso). Rimossi subito **solo** container, rete, volume e immagini creati dalla prova
  (`foodsy-ht-*`, `foodsy-hosting-test`, `composer:2`, `node:22-bookworm-slim`, `php:8.4-apache`) e le voci di cache di build
  del giorno; il volume di sviluppo `deliveboo_mysql_data` e le immagini preesistenti non sono stati toccati. Spazio libero dopo
  la pulizia: ~1,5 GB. La cache di build dei giorni precedenti (~5,7 GB, rigenerabile) resta: liberarla con
  `docker builder prune` è una decisione del proprietario. Regola per le prossime prove: controllare `df -h` prima, misurare il
  profilo `full` solo con almeno 5 GB liberi.
- **2026-11-30 · BuildKit nel Codespace**: la build con BuildKit fallisce per snapshot di cache mancanti («parent snapshot …
  not found»), anche con `--no-cache --pull`; con il builder classico (`DOCKER_BUILDKIT=0`) il `Dockerfile` si costruisce
  senza modifiche. È un problema dell'ambiente locale, non del progetto; i provider costruiscono con una cache pulita.

---

## 1. Analisi dello stato attuale (verificata sul codice il 2026-11-30)

**Stack**: Laravel 13 / PHP 8.4, modelli in `app/` (namespace `App\`), attributi `#[Fillable]`; sito Vue 3 Options
API + Vuex 4 (`resources/js/store.js`), componenti a cartella (`Nome.vue` + `Nome.logic.js` + `Nome.css`);
area partner in Blade (`resources/views/admin`, layout `layouts.app`, classi `adm-*` + primitive `ui-*`);
backoffice piattaforma `/platform` (solo admin). **CSS puro, non SCSS** (`tokens.css`, `ui.css`, `admin.css`),
nessun framework UI. Testi solo in `resources/js/utils/strings.json` (5 lingue).

**Tabelle rilevanti**
| Tabella | Cosa conta per le promozioni |
|---|---|
| `restaurants` | `user_id` = proprietario; `slug` pubblico; orari in `opening_hours` (ora di **Zurigo**, `weekday` 0 = lunedì) |
| `plates` | `restaurant_id`, `price DECIMAL(8,2)` con cast float, `course` (stringa da `Plate::COURSES`: **è la "categoria"**, non esiste tabella categorie; `Plate::DRINK_COURSES` = bevande), `availability`, stagionalità, soft delete |
| `types` / `restaurant_type` | cucine del **ristorante**, non categorie di piatto |
| `plate_extras`, `plate_ingredient.removable` | personalizzazione: `PlateOptions::unitPrice()` = prezzo piatto + extra |
| `carts` / `cart_items` | carrello server (`CartService` unico scrittore), **nessun prezzo salvato**; riga = piatto + `options_key` |
| `orders` | `price DECIMAL(10,2)` = importo addebitato, `status` (pending/paid/failed), `fulfillment_status`, `user_id` (solo clienti loggati), `customer_email`, `scheduled_for`; indici `(user_id, created_at)` e `(status, customer_email, created_at)` |
| `order_plate` | `quantity`, `unit_price` (prezzo pagato, extra inclusi), `options` JSON, `options_key` |

**Calcolo prezzi oggi**: unico punto autorevole `Api\OrderController@store` → `PlateOptions::for($plate,$opts)->unitPrice()`
× quantità, `round(…, 2)`, addebito con `PaymentGateway`, ordine `pending` creato **prima** dell'addebito. Il
carrello server espone `unit_price`/`line_total`/`total` in `CartService::snapshot()`; il sito somma le righe
(`linesTotal` in `utils/cart.js`, getter `cartAmount`) e mostra il totale in `OrderSummary` e sul bottone di
`Payment`. Non esistono costi di consegna né commissioni sull'ordine (la commissione è solo una stima in
`OrderMetrics`). `POST /api/orders` risponde **200 + `{errors}`**.

**Ordini programmati (comportamento reale, verificato)**: `.claude/plans/PIANO_PARTENZA_ORDINI.md` + `Api\OrderController::departure()`.
- La scelta della partenza vive **solo nello store del sito** (`departure = { slug, at }`, localStorage), non nel
  carrello server; arriva al server soltanto con `POST /api/orders` come `scheduled_for`.
- Il pagamento avviene **sempre subito**, al checkout; `orders.created_at` = momento del pagamento.
- `scheduled_for`: null = parte subito (locale aperto); senza scelta e locale chiuso = **prossima apertura**
  (anche un ordine «normale» alle 3 di notte diventa programmato); scelta valida = entro 7 giorni a locale aperto.
- Nessuna automazione dopo: `fulfillment_status = received`, nessun job alla partenza; l'area partner mostra solo
  «Parte il …» in elenco e dettaglio. Non esistono modifiche o annullamenti dell'ordine da parte del cliente.

**Ruoli/autorizzazioni**: `users.role` (customer/restaurateur/admin, non fillable), alias `role:` e `active`;
area partner = `role:restaurateur`; proprietà con `RestaurantPolicy`/`PlatePolicy` abilità `manage`
(`$user->cannot('manage', $model)` → vista `admin/notYours/*`). Test in `tests/Feature/Admin/OwnershipTest.php`.

**Backoffice ristoratore**: hub per locale `admin/restaurants/show.blade.php` (Menu / Ordini / Recensioni / Modifica);
liste in `ui-table`; form con `<x-field>`; JS Blade in `resources/js/jsBack/` registrato in `vite.config.js`;
dialoghi `hidden` + `deleteConfirm`; statistiche partner con `App\Analytics\*` (`Period::forPartner`, cache 600 s,
`<x-platform.kpi|chart-card>`).

**Frontend cliente**: card piatto `components/Plate`, pagina `pages/RestMenu` (`/api/restaurantsMenu/{slug}`),
home `pages/Home` (`TopRated`, `RestByTypes`), borsa `pages/Cart` + `OrderSummary` + `DepartureBox`/`DepartureModal`
+ `CartNotice`, checkout `pages/Payment`, ricevuta `pages/SuccessPage`, storico `pages/MyOrders`. Primitive:
`ui-badge` (+ `--brand`, `--saffron`, `--tomato`, `--basil`, `--light`), `ui-price`, `ui-notice`, `ui-chip`,
`ui-card`, `ui-rail`, `ui-modal--sheet`.

**Riutilizzabile**: `OpeningSchedule` (giorni 0 = lunedì, finestre oltre mezzanotte, fuso Zurigo), pattern
`RestaurantRating::write` (transazione + `lockForUpdate` + ricalcolo), `CartService::write`, `CartNotice`,
`PlateOptions`, `Period`/`OrderMetrics`/`ChartFormat`, `formatPrice`, `x-field`, `ui-table`, `DepartureModal`.

### 1.1 Dati di seed misurati (seed completo rigenerato in un SQLite temporaneo, 2026-11-30)

Il DB MySQL di sviluppo non era raggiungibile dall'ambiente di analisi: il seed `full` è stato rigenerato in un
file SQLite nello scratchpad (40 s), **senza toccare** il DB di sviluppo. Numeri principali:

- 184.780 ordini (2021-01-03 → **2026-11-23**, data fissa di fine dei seeder), 30.996 clienti registrati, tutti con ordini;
  167.051 ordini pagati hanno `user_id` (gli ospiti sono una minoranza).
- **Federico Romiti** (ristoratore demo): 33 locali, 174.569 ordini (163.563 di clienti registrati), 53.214 coppie
  cliente-locale, 1.022–2.215 clienti noti per locale. Generati da `DemoOwnerHistorySeeder` con clienti fedeli
  (retention 0,97) e occasionali (0,72–0,90) che **abbandonano** mese per mese: la base per «inattivi» esiste già.
- Ordini per coppia cliente-locale: 1 → 27.949 · 2 → 9.164 · 3–4 → 7.114 · 5–9 → 5.428 · 10–19 → 3.141 · 20+ → 418.
- Valore medio d'ordine per locale: da **€9,52 a €388,95** (fast food ↔ stellato): una soglia di spesa in euro
  uguale per tutti è impossibile (vedi §4).
- **Mario Rossi** (cliente demo, 271 ordini su 33 locali): presso i locali di Romiti ha 4 ordini a Burger Station
  Schwamendingen (ultimo 2026-11-20), 9 a Glattbrugg (ultimo 2026-07-16), 2 a Hottingen (ultimo 2026-07-05),
  1 a Seefeld (2026-06-28); negli altri 29 locali di Romiti non ha mai ordinato.
- **Deriva del tempo**: i seeder finiscono il 2026-11-23 (date assolute nel codice), il tempo reale avanza. Con le stesse regole, al
  2027-02-15 i clienti «frequenti» per locale passano da una media di 36 a **0**. Il problema non riguarda solo i
  segmenti: è risolto in modo generale dal sistema dati demo (§9), che mantiene i dati sempre al presente.


### 1.2 Dipendenze dal tempo nei seeder (inventario)

| Seeder | Dipendenza dal tempo | Problema nel tempo |
|---|---|---|
| `OrderHistorySeeder` | `FROM = '2025-01-01'`, `TO = '2026-11-21'`; ultimi giorni con stati «in corso» | lo storico si ferma; ordini «in preparazione» per sempre |
| `DemoOwnerHistorySeeder` | `TO = '2026-11-23'`; `owner_history.from = '2024-01-01'` (`config/seeding.php`); `STORIES` con date assolute (crisi dic 2025–feb 2026, declino da gen 2026, aumento prezzi mar 2026…); crescita `$t` calcolata sull'intervallo `from..to`; recensioni inappropriate «recenti» = ultimi 90 giorni prima di `TO`; ultime risposte del ristoratore lasciate vuote | tutto ciò che è «recente» invecchia: niente ordini di oggi, niente recensioni da moderare o a cui rispondere |
| `CustomerProfilesSeeder` | `HOLIDAYS` 2025 e 2026 assolute; usa `OrderHistorySeeder::FROM/TO`; `created_at` degli account = primo ordine | Mario smette di ordinare; dal 2027 nessuna vacanza |
| `ReviewsSeeder` | `Carbon::now()` come limite (`at()`) e ritardi relativi alla consegna | coerente solo se rigirato |
| `SavedSeeder` | `Carbon::now()` relativo | innocuo |
| `OrdersTableSeeder` | ordini storici 2021 del progetto originale (date fisse) | innocuo: è storia vecchia |
| catalogo (`Owners`, `CatalogRestaurants`, `Menus`, `PlateExtras`, `Ingredients`) | solo `now()` per i timestamp; stagionalità in **mesi** (1–12) | nessuno: è calendario, non data |

Test che usano le costanti: `CustomerProfilesSeederTest` (FROM/TO), `Seeders/DemoOwnerHistorySeederTest` (TO),
`Seeders/ReviewsSeederTest` e `UserRolesTest` (prefissi e liste di email). Documenti che citano le date: `AGENTS.md`
(«da gennaio 2024»), `.claude/plans/PIANO_DATASET.md`, `dev/mappa.html`.

Marcatori già esistenti utili a riconoscere i dati generati: `transaction_id` con prefisso `demo_` (OrderHistory) e
`hub-` (DemoOwnerHistory), email dei clienti sintetici calcolabili (`OrderHistorySeeder::customers()`,
`DemoOwnerHistorySeeder::customerEmails()`), account demo in `config/demo.php`. Non esiste però una marcatura
generale «riga gestita dai seeder».

### 1.3 Scheduler, database, Docker e deploy oggi
- `routes/console.php` pianifica solo `model:prune` dei carrelli (giornaliero); **nessun cron** è configurato; il repository
  non ha `.github/workflows`. Il repository GitHub `182Marco/deliveBoo` è **pubblico** (verificato con `gh repo view`).
- **Docker oggi**: due configurazioni già distinte e da tenere così:
  - `Dockerfile` (root) = **immagine di produzione**: stage Node 22 per `npm run build`, poi `php:8.4-apache` con `pdo_mysql`,
    `bcmath`, `gd`…, DocumentRoot `public/`, `composer install --no-dev`, `CMD apache2-foreground`; nessuna migration né seed
    all'avvio (giusto: le migration restano fuori dall'avvio del container);
  - `docker-compose.yml` + `docker/dev/Dockerfile` = **sviluppo** (codice montato, `artisan serve`, MySQL 8.0 con volume).
  L'immagine di produzione è già adatta a qualunque provider Docker: servono solo variabili d'ambiente (§9.16).
- `render.yaml` (piano free, branch `master`, `APP_ENV=production`, **SQLite dentro l'immagine**, nessuna migration): obsoleto,
  da sostituire con la configurazione del provider scelto.
- **Database: MySQL** (decisione definitiva) in sviluppo e in esercizio; SQLite solo per la suite di test. Il codice è già
  pronto per MySQL; `config/database.php` legge già `MYSQL_ATTR_SSL_CA` per le connessioni TLS.
- **File su disco**: le foto dei dati demo sono URL esterni (Unsplash). Solo l'area partner permette di **caricare** immagini
  di ristoranti e piatti (`store('plates-imgs')`, `store('restaurants-imgs')` sul disco locale): sono dati dei visitatori.
  Su un container senza volume si perdono a ogni deploy; `FoodImage`/`<x-photo>` mostrano già il marchio come segnaposto.
  Scelta: nessuno storage persistente per i file (§9.16).
- **Sessioni e cache** su `file` (`.env.example`): su un container effimero le sessioni si perdono al riavvio → in esercizio
  `SESSION_DRIVER=cookie` (nessuna tabella nuova).
- **Nessuna rotta di health check**: `bootstrap/app.php` la esclude apposta perché ogni percorso sconosciuto deve arrivare alla
  catch-all della SPA. Serve una rotta API dedicata (§9.17).
- L'istanza pubblica è tecnicamente `production` ma i suoi dati sono **dimostrativi**: il criterio di sicurezza non può
  essere solo `APP_ENV` (§9.7). `config/demo.php` segue già questo schema.
- Foreign key rilevanti per le pulizie (verificate): `orders.restaurant_id` e `restaurants.user_id` sono `set null`
  (cancellare un ristorante **non** cancella i suoi ordini); `order_plate` è `cascade` sull'ordine e sul piatto;
  `reviews.order_id` `set null`; `plate_ingredient.ingredient_id` `restrict`; `saved_*`, `carts`, `opening_hours`, pivot di
  allergeni e diete `cascade`; `platform_audit_logs.actor_id` `set null`.

## 2. Architettura proposta (promozioni)

**Principio**: un solo motore server, puro e deterministico, `App\Promotions\PromotionEngine`, chiamato da menu,
offerte della home, carrello e ordine con lo stesso input. Il frontend **non calcola mai** uno sconto.

```
Promotion (regole, per ristorante) ───┐
Audience::profile(user, restaurant) ──┼─► PromotionEngine::quote(restaurant, lines, customer, servedAt) ─► Quote
righe (piatto, opzioni, qty) ──────────┘
usato da: restMunu (vetrina) · /api/deals (home) · CartService::snapshot (borsa) · OrderController (addebito) · App\Demo\Campaigns (storico demo)
```

`Quote` = `{ served_at, lines: [{line, unit_price, discount, promotion_id}], subtotal, discount, total,
applied: [{id, label, amount}], hints: [{id, code, params}] }`.

### 2.1 Perimetro (decisioni D1–D5 recepite)

| Area | In questa implementazione | Fuori (evoluzione futura) |
|---|---|---|
| Tipi | `percent` (% su piatti o sull'ordine), `amount_off` (€ sull'ordine), `special_price` (prezzo fisso per piatto) | **D5**: combo «A+B a €X» e «2×1» rinviati; il modello (`kind` + `promotion_targets`) li accoglie senza nuove tabelle |
| Prodotti | tutto il menu, categorie (`course`), piatti scelti, esclusioni | — |
| Destinatari | tutti + 7 segmenti (§4), solo clienti loggati per i segmenti | segmenti per ospiti, combinazioni AND |
| Condizioni | minimo d'ordine, minimo di piatti idonei, cumulabile sì/no | combinazioni di prodotti (= combo, D5) |
| Calendario | inizio/fine, giorni, una fascia oraria (anche oltre mezzanotte), ricorrenza settimanale | più fasce nella stessa promo |
| Limiti | utilizzi totali, budget, per cliente | — |
| Stato | salvato `draft`/`active`/`paused`; derivato `scheduled`/`live`/`expired`/`exhausted` | — |
| Home | **D1**: sezione «Offerte» (§7.1) | — |
| Storico | **D3**: campagne demo passate con utilizzi (§9.6), senza ricreare il DB | — |
| Account | **D4**: nessun account nuovo; esempi dai dati con `foodsy:segment-examples` (§4.4) | — |
| Coupon, fedeltà | esclusi | — |

### 2.2 Momento di riferimento: ordini programmati (**decisione confermata**)

Criterio: le condizioni **di calendario** (date, giorni, fascia oraria) si valutano sull'**orario di partenza
previsto** dell'ordine (`served_at`); la validazione definitiva e il blocco del prezzo avvengono **al pagamento**.

Coerenza con il comportamento reale (§1): Foodsy paga sempre subito e calcola già, lato server, una partenza reale per
ogni ordine (`OrderController::departure()`): subito se il locale è aperto, la prossima apertura se è chiuso, l'orario
scelto se valido. `served_at` è esattamente quel valore (adesso quando `scheduled_for` è null).

Regole:
1. **Il server non si fida del browser.** La partenza scelta (store `departure`, in localStorage) arriva come
   richiesta: `at` sulle rotte del carrello e del preventivo, `scheduled_for` su `POST /api/orders`. Il server la passa
   da `OpeningSchedule::servedAt($restaurant, $chosen, $now)` (estratto da `departure()`, unica regola): deve essere nel
   futuro, entro 7 giorni e a locale aperto, arrotondata al minuto. Nel carrello un valore non valido è **ignorato**
   (si usa la partenza predefinita, mai un errore); al pagamento un valore non valido dà `errors.scheduled_for`
   (comportamento attuale, nessun addebito); un orario già passato mentre si pagava = partenza predefinita.
2. Il motore riceve **solo** il `served_at` calcolato dal server. Calendario valutato su `served_at` (ora di Zurigo).
3. Al pagamento, sotto lock: promo `active` (non in pausa né eliminata), cliente nel segmento **adesso**, limiti e
   budget non esauriti. Il prezzo resta quello calcolato in quel momento; `served_at` è salvato nell'utilizzo.
4. Una promo che finisce prima della partenza non vale («valida fino al 31/12, l'ordine parte il 2/1»): la borsa lo
   spiega con una `hint`.

Alternative valutate e scartate: **pagamento** (contraddice lo scopo delle fasce: una happy hour 18–20 non varrebbe
per un ordine pagato alle 17:59 che parte alle 18:30; ordini notturni a locale chiuso valutati su un orario in cui non
si cucina); **ibrido** pagamento+partenza (difficile da spiegare, nessun vantaggio senza annullamenti).
Conseguenze nelle altre sezioni: parametro `at` (§5), ricalcolo della borsa al cambio di partenza e `hint` «programma»
(§7), test `ServedAtTest` (§11).

### 2.3 Regole di calcolo (deterministiche)

1. **Idoneità** di una promo per `served_at` (UTC → ora di Zurigo): `starts_at ≤ served_at < ends_at`, giorno nella
   maschera `weekdays`, ora nella fascia (`time_to ≤ time_from` = attraversa la mezzanotte, la sera conta per il giorno
   di inizio come in `opening_hours`); più, al momento del calcolo: stato `active`, limiti non esauriti, cliente nel segmento.
2. **Base dello sconto su piatto** = prezzo del piatto **senza extra** (gli extra restano a prezzo pieno, anche con il
   prezzo speciale): coerente tra `percent` e `special_price`.
3. **Promo su piatti**: per ogni riga **una sola** promo, quella con lo sconto maggiore (parità → `id` più basso).
   Sconto unitario = `round_half_up(base × pct / 100)` o `max(0, base − special_price)` in **centesimi interi**;
   sconto di riga = sconto unitario × quantità (prezzo unitario mostrato × qty = totale riga, sempre).
4. **Promo sull'ordine** (`amount_off`, o `percent` con `scope = order`): al massimo **una**, sul subtotale idoneo
   **dopo** gli sconti di riga; `amount_off` limitato al subtotale idoneo (mai totale < 0).
5. **Cumulabilità**: promo d'ordine e sconti di riga si sommano solo se tutte le promo coinvolte sono `stackable`;
   altrimenti il motore confronta le due alternative (solo righe / ordine + righe cumulabili) e applica quella con
   sconto totale maggiore. Mai più di una promo per riga.
6. **Condizioni** (`min_subtotal` sul subtotale lordo, `min_items` sulle porzioni idonee): non soddisfatte → promo non
   applicata + `hint` con quanto manca.
7. **Budget**: se lo sconto supera il budget residuo la promo **non** si applica (niente sconti "a metà").
8. Arrotondamento unico: interi in centesimi nel motore, `float` a 2 decimali solo in uscita.

### 2.4 Momento della verità e sicurezza
- Il checkout manda `expected_total` (il totale visto) e `scheduled_for`. `Api\OrderController` ricalcola; se diverso →
  `200 {errors: {total: [...]}, quote}` (formato attuale) e `Payment` ricarica la borsa e avvisa. Il client non
  manda mai id di promozioni né importi di sconto.
- Limiti e budget verificati **nella transazione** dell'ordine con `lockForUpdate` sulle promo coinvolte; gli utilizzi
  nascono `pending` con l'ordine, diventano `paid` dopo l'addebito, vengono **cancellati** se il pagamento fallisce.
- Segmenti calcolati dalla sessione (`$r->user()`, solo `role = customer`); ospiti, ristoratori e admin vedono solo promo `all`.
- Isolamento: il motore carica solo le promo del `restaurant_id` del carrello; i target piatto sono validati "stesso
  ristorante" in scrittura e ignorati in lettura se non lo sono (difesa doppia).
- **Regole congelate dopo il primo utilizzo**: una promo con utilizzi non cambia più tipo, valore, ambito, target,
  segmento né condizioni (si possono cambiare solo nome, fine, limiti e stato; per il resto «Duplica»). Così ogni
  utilizzo resta attribuito a regole note (necessario per statistiche affidabili, §8).

## 3. Database (nuove migration, mai modificare le esistenti)

### `promotions`
| Colonna | Tipo | Note |
|---|---|---|
| `id` | PK | |
| `restaurant_id` | FK `restaurants` cascade | isolamento; indice `(restaurant_id, status)` |
| `name` | string(80) | nome interno (generato dal riepilogo se vuoto) |
| `kind` | string(16) | `percent` · `amount_off` · `special_price` |
| `scope` | string(10) | `items` (piatti/categorie/tutto il menu) · `order` (sul totale) |
| `value` | decimal(8,2) | % (1–90), € di sconto o prezzo speciale |
| `audience` | string(12) | `all` · `new` · `regular` · `frequent` · `occasional` · `lapsed` · `top_spenders` · `low_spenders` |
| `audience_params` | json null | solo i parametri del segmento (§4), validati per tipo; null = default di `config/promotions.php` |
| `min_subtotal` | decimal(8,2) null | |
| `min_items` | unsigned tinyint null | |
| `stackable` | bool default false | |
| `starts_at`, `ends_at` | datetime null (UTC) | null = da subito / senza fine |
| `weekdays` | unsigned tinyint default 127 | maschera bit, bit 0 = lunedì (come `opening_hours`) |
| `time_from`, `time_to` | time null | ora di Zurigo, entrambe null = tutto il giorno |
| `max_redemptions` | unsigned int null | |
| `max_per_customer` | unsigned smallint null | |
| `budget` | decimal(10,2) null | € di sconto massimo complessivo |
| `redemptions_count` | unsigned int default 0 | contatore (solo utilizzi `paid`), scritto solo dal flusso ordine sotto lock |
| `discount_total` | decimal(10,2) default 0 | idem |
| `status` | string(10) default `draft` | **non fillable**: `draft` · `active` · `paused` |
| `activated_at` | datetime null | prima attivazione (durata reale della campagna nelle statistiche) |
| `timestamps`, `softDeletes` | | le promo eliminate restano negli storici |

Le regole sono **colonne tipizzate** (interrogabili, validabili, leggibili da un futuro agente); solo i parametri del
segmento sono JSON. Lo stato temporale **non si salva**: `Promotion::state($now)` e lo scope `Promotion::liveAt($moment)`
lo derivano (unica regola, come `Restaurant::openAt`). I contatori servono ai limiti sotto lock; le statistiche si
calcolano sempre da `promotion_redemptions` + `orders` (i contatori non sono la fonte delle statistiche).

### `promotion_targets`
`id`, `promotion_id` FK cascade, `plate_id` FK `plates` null (cascade), `course` string(20) null,
`excluded` bool default false; check applicativo «esattamente uno tra `plate_id` e `course`»; UNIQUE
`(promotion_id, plate_id, course, excluded)`. Nessuna riga inclusa con `scope = items` = tutto il menu.
Una tabella copre piatti, categorie, gruppi di piatti ed esclusioni; le categorie restano stringhe perché
`plates.course` è già validato contro `Plate::COURSES`.

### `promotion_redemptions` (fonte delle statistiche)
| Colonna | Note |
|---|---|
| `promotion_id` FK restrict, `order_id` FK cascade | UNIQUE `(promotion_id, order_id)` |
| `restaurant_id` FK | denormalizzato per query di periodo per locale senza join |
| `user_id` FK null `set null`, `customer_email` | limiti per cliente (account o email ospite) |
| `discount` decimal(10,2) | sconto attribuito a **questa** promo in quell'ordine |
| `eligible_subtotal` decimal(10,2) | valore delle righe/ordine su cui la promo ha agito (tasso di sconto reale) |
| `first_order` bool | primo ordine pagato del cliente in quel locale (scritto al pagamento: costoso da ricostruire dopo) |
| `served_at` datetime | momento di servizio usato per il calendario |
| `status` | `pending` / `paid` |
| `timestamps` | `created_at` = pagamento; indici `(promotion_id, status)`, `(restaurant_id, created_at)`, `(promotion_id, user_id)`, `(promotion_id, customer_email)` |

### Colonne nuove su tabelle esistenti
- `orders.subtotal` decimal(10,2) null (null = ordini storici, uguale a `price`), `orders.discount` decimal(10,2)
  default 0. `orders.price` resta l'**importo addebitato** → `OrderMetrics::GROSS` e le statistiche esistenti restano
  corrette (valore netto incassato). Non fillable: le scrive solo `Api\OrderController`.
- `order_plate.discount` decimal(10,2) default 0 e `order_plate.promotion_id` null (`set null`): ricevuta e storico
  mostrano lo sconto di riga anche se la promo cambia. `unit_price` resta il prezzo di listino pagato prima dello sconto.

### Relazioni
`Restaurant::promotions()` hasMany · `Promotion::restaurant()`, `targets()`, `redemptions()` · `Order::redemptions()`.
Cascate: ristorante eliminato → promo eliminate; piatto eliminato (soft) → target ignorato in lettura.


### Colonne per il sistema dati demo
`promotions.demo_key` e `promotion_redemptions.demo_key` (string 64, null, UNIQUE): null = creata da una persona o da
un ordine reale; valorizzata = gestita dal sistema dati demo (§9.3). Una promo creata da un ristoratore non viene mai
toccata dagli aggiornamenti automatici.

## 4. Segmenti clienti (`App\Promotions\Audience`) — misurati sui dati

### 4.1 Calcolo
Per **ristorante** e solo per clienti loggati (`orders.user_id`, indice `(user_id, created_at)`), sugli ordini `paid` non
annullati: profilo `{orders_total, orders_90, orders_180, last_order_at, spent_180}` con **una** query aggregata per
richiesta. Le soglie di spesa (percentili) sono per locale, da `Audience::spendCutoffs($restaurant)` con la cache delle
analisi. Le finestre partono sempre da **adesso**: nessuna data fittizia nel codice applicativo, perché il sistema dati
demo (§9) mantiene lo storico al presente.

### 4.2 Segmenti supportati e soglie (default in `config/promotions.php`, modificabili per promo)

Soglie scelte provando più varianti sui 33 locali di Romiti finché ogni segmento risultava popolato in **ogni**
locale (min = locale con meno clienti; misura al 2026-11-30):

| Segmento | Definizione default | Min / media per locale | Varianti scartate e perché |
|---|---|---|---|
| `new` Nuovi | 0 ordini pagati in questo locale | migliaia | — |
| `regular` Abituali | ≥ **4** ordini in totale **e** ultimo ≤ **90** giorni | 98 / 131 | ≥ 3 + 90 g: 116/156, troppo vicino agli occasionali |
| `frequent` Alta frequenza | ≥ **3** ordini negli ultimi **90** giorni | 15 / 36 | ≥ 3 in 60 g: min 4; ≥ 2 in 90 g: 63/97 (non è «alta») |
| `occasional` Bassa frequenza | 1–2 ordini negli ultimi **180** giorni **e** ultimo ≤ **60** giorni | 66 / 127 | senza «ultimo ≤ 60 g» si sovrappone agli inattivi |
| `lapsed` Inattivi | ≥ **2** ordini, ultimo tra **60** e **365** giorni fa | 202 / 264 | 1 solo ordine = di passaggio; oltre 365 g = rumore |
| `top_spenders` Spesa alta | spesa 180 g nel **20 %** più alto dei clienti del locale | ≈ 20 % degli attivi | soglia fissa €150: **0 clienti** in alcuni locali |
| `low_spenders` Spesa bassa | spesa 180 g nel **50 %** più basso | ≈ 50 % degli attivi | idem |

I segmenti sono **filtri**, non una partizione (il form mostra il numero stimato). Le fasce di spesa sono relative al
locale perché lo scontrino medio va da €9,52 a €388,95; il form mostra la soglia in euro corrispondente.
**Ospiti**: solo `all` («Accedi per sbloccare»). **Privacy**: il ristoratore vede solo numeri, mai nomi o contatti.

### 4.3 Il tempo dei segmenti
La versione precedente del piano prevedeva una data fissa `PROMOTIONS_SEGMENTS_AS_OF`: **eliminata**. Il problema
(dati che invecchiano) è generale e lo risolve il sistema dati demo (§9): ordini, clienti e recensioni demo avanzano con
il tempo reale, quindi abituali restano abituali e inattivi restano inattivi. Il test «viaggio nel tempo» (§11)
verifica le soglie di §4.2 a +1, +2 e +4 anni.

### 4.4 Esempi per ogni segmento (D4: nessun account nuovo)
- Backoffice: tutti i segmenti sono popolati in tutti i locali demo → nessun dato nuovo per mostrarli.
- Comando di sola lettura `php artisan foodsy:segment-examples {slug?} [--customer=email] [--limit=3]`: per un locale
  stampa conteggio ed email di esempio per segmento (account sintetici, password `foodsy-demo`); con `--customer`
  stampa il segmento di quel cliente in ogni locale del ristoratore demo (es. Mario). È lo strumento per scegliere
  chi usare nella demo e per verificare i segmenti dopo ogni aggiornamento.
- Mario Rossi oggi copre `new`, `regular`, `lapsed` presso Romiti; la sua continuità (§9.5) mantiene questa copertura
  nel tempo (rotazione dei locali), e un'invariante la controlla.
- **Nessun account aggiuntivo**: «frequente» e «spesa alta» si mostrano con i conteggi del backoffice e, lato sito,
  con gli account sintetici indicati dal comando. Un account nuovo servirebbe solo se la demo dovesse mostrare dal
  login rapido un cliente «frequente» senza cercare email: oggi non è necessario.

## 5. Backend (promozioni)

- Modelli `app/Promotion.php`, `app/PromotionTarget.php`, `app/PromotionRedemption.php`.
- `app/Promotions/`: `PromotionEngine`, `Quote`, `Audience`, `PromotionSchedule` (finestre giorni/ore/Zurigo come
  `OpeningSchedule`), `PromotionSummary` (frase deterministica nelle 5 lingue), `Redemptions` (prenota/conferma/rilascia
  sotto lock), `Deals` (offerte per la home).
- `OpeningSchedule::servedAt()` estratto da `OrderController::departure()` (stesso comportamento, test esistenti verdi).
- `config/promotions.php`: default dei segmenti (§4.2), `max_live_per_restaurant` (20), `max_percent` (90), `deals_limit` (10).
- `Api\OrderController@store`: `servedAt` → `PromotionEngine::quote`; `expected_total` opzionale (diverso →
  `errors.total` + `quote`); scrive `orders.subtotal/discount/price`, `order_plate.discount/promotion_id`; `reserve`
  nella transazione, `confirm` dopo `PAID` (contatori, `first_order`), `release` su `FAILED`.
- `CartService::snapshot($cart, $forUser, ?$at)` aggiunge `pricing`; tutte le rotte `/api/cart*` accettano `at`
  (validato da `servedAt`, non valido = predefinito). `POST /api/cart/quote` per `CART_SERVER=false`.
- `Api\RestaurantController@restMunu`: `promo` per piatto e `promotions` del locale (con `locked`); `deal` negli elenchi.
- `GET /api/deals` (`Api\DealController`, `throttle:60,1,deals`): offerte per la home (§7.1).
- `Api\MyOrdersController`: `subtotal`, `discount`.
- `App\Analytics\PromotionMetrics` (§8) e comando `foodsy:segment-examples`.

## 6. Backoffice (area partner) — velocità prima di tutto

### 6.1 Rotte e permessi
Gruppo `admin`, sintassi a slug come gli altri moduli: `GET promotions/{slug}` · `GET promotions/create/{slug}[?preset=]` ·
`POST promotions/store/{slug}` · `GET promotions/edit/{id}` · `PUT promotions/{id}` ·
`POST promotions/{id}/duplicate|pause|resume|activate` · `DELETE promotions/{id}` · `GET promotions/reach/{slug}` (JSON:
clienti stimati per segmento e soglie in euro dei percentili). `PromotionPolicy` (`manage` = proprietario non bannato),
registrata in `AppServiceProvider`; violazioni → `admin/notYours/promotion`. Bottone «Promozioni» nell'hub del locale.

### 6.2 Elenco
Card compatte: badge di stato derivato (Bozza grigio, Programmata saffron, Attiva olive, In pausa light,
Scaduta/Esaurita muted), riepilogo in una riga, KPI sintetici (utilizzi · sconti concessi · valore ordini), azioni
inline (Modifica, Duplica, Pausa/Riattiva, Elimina con `deleteConfirm`; soft se ha utilizzi). Filtro per stato con chip.
**Stato vuoto = i preset** (§6.3): il primo contatto è già il percorso rapido.

### 6.3 Form: un percorso rapido e un percorso completo sulla stessa pagina
Niente wizard: una pagina (`admin/promotions/create|edit` + `jsBack/promotionForm.js`) in due livelli.

**Livello 1 — sempre visibile, 3 campi essenziali, tutti con default**
1. **Preset** in cima (chip grandi): «−20% su tutto il menu», «Happy hour 18–20», «Benvenuto nuovi clienti −€5 (min €20)»,
   «Riconquista inattivi −15%», «Premia i frequenti −10%», «Prezzo speciale su un piatto», «Pranzo feriale −15%».
   Un clic compila **tutti** i campi (anche quelli avanzati) e aggiorna il riepilogo.
2. **Sconto**: segmented control (%, €, prezzo speciale) + un campo valore grande.
3. **Su cosa**: «Tutto il menu / Categorie / Piatti» (categorie = chip delle sole `course` presenti nel menu; piatti =
   elenco con ricerca istantanea, checkbox raggruppati per categoria, prezzo scontato in anteprima).
Default: −15 %, tutto il menu, tutti i clienti, da subito, senza fine, tutti i giorni, tutto il giorno, non cumulabile,
nessun limite, nome generato dal riepilogo.

**Livello 2 — sezioni espandibili sulla stessa pagina** (`<details>` con il valore attuale nel titolo, es.
«Per chi · Tutti i clienti», «Quando · Sempre», così si capisce cosa è impostato senza aprirle):
- **Per chi**: chip dei segmenti con descrizione breve, numero stimato («~131 clienti») e parametri modificabili inline
  («inattivi da [60] giorni»).
- **Quando**: date «da/fino a»; 7 chip giorni con scorciatoie «Tutti / Feriali / Weekend»; fascia oraria con preset
  «Tutto il giorno / Pranzo 11–15 / Cena 18–22 / Sera tardi».
- **Condizioni**: minimo d'ordine, minimo piatti, esclusioni (chip «Escludi bevande» = categorie `DRINK_COURSES`), cumulabile.
- **Limiti**: utilizzi totali, per cliente, budget.
Una sezione si apre da sola se un preset o una modifica ne cambia i valori (si vede cosa ha impostato il preset).

**Riepilogo live** (colonna destra ≥ 900 px, barra fissa in basso sotto i 900 px): frase completa, anteprima di una card
piatto con prezzo barrato, avvisi (sovrapposizione con un'altra promo attiva, segmento con 0 clienti, sconto ≥ 50 %).
Bottoni: «Salva bozza» (secondario) e «Attiva» (unico primario). La frase JS usa le stesse chiavi
`partner.promotions.*` di `PromotionSummary`; la verità resta il riepilogo server dopo il salvataggio.
Con promo già usata: i campi congelati (§2.4) sono in sola lettura con il link «Duplica per cambiare».

Validazione (`StorePromotionRequest`): range per tipo; `special_price` solo con piatti scelti; `amount_off` solo
`scope = order`; target dello stesso locale; `ends_at > starts_at`; `time_from ≠ time_to`; parametri segmento tipizzati;
`max_live_per_restaurant`; campi congelati. I campi non inviati prendono i default **lato server** (un POST con i soli
3 campi essenziali è valido).

### 6.4 Verifica esplicita della UX (parte dello step 18, risultati da annotare in «Problemi aperti / note»)
Misura su desktop 1280 px e telefono 390 px, conteggio di **interazioni** (clic, tocco o campo compilato) e di cambi pagina
partendo dall'hub del locale:

| Scenario | Obiettivo | Percorso atteso |
|---|---|---|
| S1 Promo comune da preset («−20% su tutto il menu») | ≤ **3** interazioni, 1 cambio pagina, < 10 s | Promozioni → preset → Attiva |
| S2 Promo semplice personalizzata («−10% sulle pizze») | ≤ **5** interazioni, nessun campo avanzato | Promozioni → Nuova → valore → Categorie → chip Pizza → Attiva |
| S3 Promo articolata («−15% sulle pizze per gli inattivi, lun–ven 18–20, min €30, 1 volta per cliente, fino al 31/12») | ≤ **14** interazioni, 0 cambi pagina, nessuna modale | preset «Riconquista inattivi» → categoria → «Feriali» → «Cena» (poi 18–20) → min €30 → per cliente 1 → data fine → Attiva |
| S4 Modifica, duplica, pausa/riattiva dall'elenco | 1–2 interazioni ciascuna | azioni inline |

Criteri da verificare oltre ai numeri: nessun campo obbligatorio nel livello 2; ogni sezione chiusa mostra il valore
corrente; il riepilogo cambia a ogni interazione; nessuna funzione raggiungibile solo da un'altra pagina; da tastiera
tutto raggiungibile (chip = `button` con `aria-pressed`). Strumenti: test Feature (POST minimo valido, preset → valori
attesi), prova manuale cronometrata con Playwright o a mano (già usato per `.claude/plans/PIANO_PARTENZA_ORDINI.md`), e il **copione
della demo** in §13 step 27. Se un obiettivo non è raggiunto si rivede il form prima di passare allo step 19.


## 7. Frontend cliente (design system «Mercato»)

Linguaggio visivo delle offerte: **badge paprika** `ui-badge ui-badge--deal` (nuovo modificatore: `--brand-strong` +
testo bianco, AA), prezzo originale barrato `ui-price ui-price--was` (`--ink-muted`), risparmi in borsa con `--olive`.
Nessuna libreria nuova; nuovi componenti solo dove serve (`DealsSection`, `PromoStrip`, `PromoHint`).

### 7.1 Home: sezione «Offerte» (D1)
Gerarchia attuale (`pages/Home/Home.vue`): Hero (`Jumbotron`) → rail cucine (`Content`) → «Guest favourites» su banda
verde (`TopRated`) → Esplora (filtro cucine + elenco paginato) → invito partner.
- **Posizione**: subito dopo l'hero. È il contenuto più legato al momento (cambia con ora e giorno) e più vicino
  all'azione; metterla tra la rail delle cucine e quella dei preferiti creerebbe tre rail di fila.
- **Contenuto** (`components/DealsSection`, dati da `GET /api/deals`): fino a 10 card. Ogni card: foto del locale 3:2 con
  `ui-badge--deal` («−20%»), nome e voto, riepilogo breve («Su tutte le pizze»), condizioni in una riga («min. €25»),
  chip di tempo (`ui-badge--saffron` «Finisce oggi», «Dalle 18:00», «Fino a dom»), chip «Per te» per le offerte di un
  segmento a cui il cliente loggato appartiene. Clic → pagina del ristorante, dove `PromoStrip` spiega tutto.
- **Quali offerte** («interessanti e applicabili»): solo promo valide per la partenza predefinita di quel locale (adesso
  o prossima apertura entro oggi), stato `live`, non esaurite, con destinatari `all` o un segmento del cliente loggato;
  le promo riservate a segmenti non idonei **non** compaiono in home (restano visibili, bloccate, nella pagina del locale).
  Ordine deterministico: «per te» prima, poi valide adesso, poi sconto percentuale equivalente maggiore, poi
  `rating_score`, poi id. Al massimo una card per ristorante (la migliore).
- **Layout**: `ui-section-head` con eyebrow + titolo + frecce come `TopRated`; `ui-rail` sotto i 1200 px, griglia a 4
  colonne da 1200 px; sfondo `--paper` (la banda verde resta ai preferiti). Sezione **nascosta** se non ci sono offerte.
- **Lunghezza della pagina**: la home passa da 5 a 6 sezioni. Se risultasse affollata, il candidato naturale a essere
  ridotto è la rail delle cucine (`Content`), che duplica il filtro cucine di «Esplora». Decisione rinviata alla prova
  visiva (step 19).

### 7.2 Altre schermate
| Dove | Cosa |
|---|---|
| Card ristorante (ricerca, tipi) | `ui-badge--deal` con la label breve del `deal` |
| Pagina ristorante | `PromoStrip` sotto l'hero: riepilogo, condizioni, giorni/ore; `locked` → «Accedi per sbloccare» (`LoginPrompt`); fuori fascia per la partenza scelta → «Valida 18–20» |
| Card piatto `Plate` | badge in alto a sinistra (precedenza a «non disponibile»), prezzo barrato + prezzo promo |
| `PlateCustomizer` | sconto sulla base, extra a prezzo pieno |
| Borsa `OrderSummary` | prezzo barrato per riga; Subtotale, righe promo (−€x, olive), Totale; `PromoHint` con la prima `hint` («Aggiungi €4,50 per −10%»; `schedule`: «Programma per le 18:00 e risparmi il 20%» → apre `DepartureModal`) |
| Checkout `Payment` | `OrderSummary` readonly; «Paga €totale» dal `pricing`; invia `expected_total` + `scheduled_for`; su `errors.total` ricarica la borsa + `ui-notice` |
| Ricevuta, «I miei ordini», email | subtotale, sconto, totale dallo storico |

**Store**: nessun calcolo. `cartAmount` = `serverCart.pricing.total` senza override in volo; con override `pricingPending`
e pagamento disabilitato fino alla conferma. Cambiare `departure` ricarica la borsa con il nuovo `at` (`api/cart.js`
aggiunge `at` a ogni chiamata). Getter `cartPricing`, `cartDiscount`, `cartHints`.
**Promo scadute/non applicabili**: notice `promoEnded`; condizioni mancanti → `hint`; non cumulabili → solo quella applicata.

## 8. Risultati e statistiche delle campagne (`App\Analytics\PromotionMetrics`)

Base: utilizzi `paid` di `promotion_redemptions` uniti a `orders` con la condizione `OrderMetrics::GROSS` (pagati e non
annullati). Gli annullati contano per i limiti, non per le statistiche. Cache con `Period::cacheKey()` (`partner:…`).
Mostrati come KPI nell'elenco e in una pagina «Risultati» per promo (`<x-platform.kpi>`, `<x-platform.chart-card>`).

| Indicatore | Definizione | Dato che lo rende affidabile |
|---|---|---|
| Utilizzi | ordini con la promo | `promotion_redemptions` (UNIQUE promo+ordine) |
| Clienti distinti | `COUNT(DISTINCT COALESCE(user_id, customer_email))` | colonne dell'utilizzo |
| Sconti concessi | `SUM(redemptions.discount)` | importo per promo |
| Valore degli ordini con la promo | `SUM(orders.subtotal)` lordo, `SUM(orders.price)` incassato | `orders.subtotal/discount/price` |
| Tasso di sconto effettivo | sconti / `eligible_subtotal` | `eligible_subtotal` |
| Scontrino medio con / senza promo | stesso locale e periodo, etichettato «descrittivo» | `orders.discount` |
| Nuovi clienti acquisiti | utilizzi con `first_order` | scritto al pagamento |
| Riacquisto | clienti con un altro ordine entro 30 giorni (solo utilizzi più vecchi di 30 giorni) | `orders` |
| Consumo budget / limiti | sconti / budget, utilizzi / massimo | colonne della promo |
| Distribuzione per giorno/ora | su `served_at`, ora di Zurigo | `served_at` |

**Non si dichiara** il fatturato incrementale (servirebbe un controfattuale: gruppo di controllo o test A/B): l'interfaccia
dice «valore degli ordini con la promo», mai «ricavo generato»; niente ROI né margini (costi dei piatti sconosciuti).
**Dati demo (D3)**: le campagne demo passate e attuali (§9.6) danno risultati già popolati; la continuità **non
simula un aumento delle vendite** durante le campagne (sarebbe un effetto inventato presentato come misura): le
statistiche mostrano solo ciò che è davvero calcolabile.

## 9. Sistema di aggiornamento dei dati demo (fase A, generale per tutto il progetto)

Obiettivo: un Foodsy installato oggi resta credibile tra 3–4 anni **senza toccare le date a mano**: ordini di oggi,
clienti abituali e inattivi, recensioni recenti da moderare e a cui rispondere, campagne in corso, statistiche con
periodi significativi. Il sistema lavora in background, aggiorna **solo** i dati che gestisce e non può agire su un
database che non è una demo.

### 9.1 Strategia: storico immutabile che avanza («rolling forward»)
| Alternativa | Pro | Contro | Esito |
|---|---|---|---|
| Ricreare tutto il DB periodicamente | semplice | cancella account, modifiche e contenuti degli utenti; lento; vietato dai requisiti | scartata |
| Spostare in avanti tutte le date (+Δ) | relazioni relative conservate «gratis» | con Δ non multiplo di 7 cambiano i giorni della settimana (orari di apertura, pranzi feriali); con Δ a settimane le **stagioni** scivolano (il picco di dicembre finisce a febbraio); riscrive dati già visti | scartata |
| Rigenerare a intervalli singoli insiemi isolati | utile per dati «di vetrina» | per lo storico ordini equivale a ricreare | usata solo per le **campagne demo** (§9.6) |
| **Continuità**: lo storico già scritto non cambia; ogni giorno (§9.8) si generano gli ordini (e le recensioni) dei giorni mancanti fino ad adesso, con calendario reale; oltre una finestra di conservazione i dati demo vecchi si potano | stagioni, giorni e orari veri; statistiche stabili come in un'attività reale; nessuna riscrittura del passato; dati degli utenti intatti | serve un generatore giornaliero e alcune invarianti per i casi «di vetrina» | **scelta** |

### 9.2 Riferimento temporale centralizzato (`App\Demo\Timeline`)
- `epoch`: inizio dello storico generato, scritto **una volta** all'installazione (primo giorno del mese, `as_of − history_months`).
  Non cambia mai: è il seme temporale che rende riproducibili i dati.
- `horizon` per flusso (`orders:<restaurant>`, `persona:mario`, `campaigns`…): fin dove i dati sono stati generati.
- Tutte le date dei seeder diventano **offset**: `Timeline::monthsFromEpoch(k)`, `Timeline::daysBeforeInstall(n)`, regole
  ricorrenti (vacanze di Mario = due settimane dal primo lunedì di agosto di ogni anno). Le `STORIES` di
  `DemoOwnerHistorySeeder` passano da date assolute a mesi prima dell'installazione (crisi = mesi −12…−10, declino da
  −11, aumento prezzi da −9, ecc.), così raccontano la stessa storia in ogni installazione.
- Il giorno è sempre quello di **Zurigo** (`Restaurant::TIMEZONE`); il DB resta in UTC.
- `foodsy:demo:install --as-of=2026-11-23` riproduce esattamente un'installazione fatta in quella data (test e
  confronti); senza opzione `as_of = oggi`.

### 9.3 Proprietà dei dati: chi può toccare cosa
Nuova colonna `demo_key` (string 64, null, UNIQUE) su `users`, `restaurants`, `plates`, `orders`, `reviews`, `promotions`,
`promotion_redemptions`. È insieme **marchio di proprietà** (null = non creata dalla simulazione né dai seeder) e
**chiave di idempotenza** (deterministica, es. `ord:<restaurant>:<yyyy-mm-dd>:<n>`, `rev:<order key>`, `cust:<pool key>`,
`camp:<restaurant>:<n>`, `seed:user:<email>`, `seed:plate:<slug>`): reinserire la stessa riga è impossibile
(`insertOrIgnore`). `install` e `adopt` marcano **tutto** ciò che scrivono i seeder, catalogo compreso: è ciò che permette
di riconoscere con certezza i dati dei visitatori (§9.14). Più la tabella `demo_state` (chiave → JSON) per epoch,
orizzonti, esiti, lock e storico delle esecuzioni.

| Categoria | Esempi | Chi li scrive | Cosa può fare l'aggiornamento automatico |
|---|---|---|---|
| Riferimento | allergeni, ingredienti, tag, cucine | seeder idempotenti | nulla |
| Catalogo demo | ristoranti, menu, piatti, extra, orari | seeder all'installazione | nulla (le modifiche dei ristoratori restano; i nuovi ordini usano il menu **attuale**) |
| Account demo | admin, Federico Romiti, Mario Rossi | `DemoAccountsSeeder` | nulla (mai credenziali, profilo, avatar) |
| Clienti sintetici | `users` con `demo_key` | generatori | creare quelli che compaiono per la prima volta; mai modificare né cancellare |
| Storico demo | `orders` (+ `order_plate`), `reviews`, campagne e utilizzi con `demo_key` | generatori | inserire; far avanzare lo stato di consegna degli ordini demo ancora «in corso»; aggiungere la risposta del ristoratore solo se la recensione non è mai stata toccata (`reply` null e `updated_at = created_at`); **potare** oltre la conservazione |
| Dati d'uso | ordini reali (`demo_key` null), account registrati, recensioni e risposte scritte da persone, promo create dai ristoratori, preferiti, carrelli, modifiche di menu, ban, audit | utenti | **mai** dalla simulazione; sull'istanza pubblica solo la pulizia dei visitatori dopo 90 giorni di inattività (§9.14) |
| Storico originale 2021 | ordini di `OrdersTableSeeder` | seeder | nulla (marcati `legacy:*`, esclusi dalla potatura) |

Regola tecnica: ogni `update`/`delete` del sistema passa da `App\Demo\DemoRows`, che aggiunge sempre
`whereNotNull('demo_key')` (e per la potatura `where created_at < limite`). Nessun `truncate`, `migrate:fresh`,
`db:wipe` né delete senza quella condizione: lo verifica un test (§11) e una ricerca nel codice (`grep`) nella checklist.
Gli ordini reali fatti in demo (anche da Mario) restano e contano nelle statistiche e nei segmenti: è il comportamento
corretto.

### 9.4 Comandi Artisan
| Comando | Cosa fa | Chi lo lancia |
|---|---|---|
| `foodsy:cron` | **unico punto d'ingresso pianificato**: prende il lock, controlla lo schema e lo stato `installed`, esegue i compiti **dovuti** (tabella di §9.8) e termina | `demo-cron.yml` una volta al giorno; a mano |
| `foodsy:demo:install [--profile=full|public|test] [--as-of=YYYY-MM-DD]` | ambiente **nuovo**, solo esplicito (§9.15); idempotente e riprendibile | `demo-install.yml` (manuale, con conferma); a mano in sviluppo |
| `foodsy:demo:adopt [--epoch=2024-01-01 --as-of=2026-11-23]` | DB **esistente** popolato dai seeder attuali: marca con `demo_key` le righe riconosciute; **non cancella né modifica altro**; rifiutato in production | a mano, una volta, sul DB di sviluppo |
| `foodsy:demo:refresh [--max-days=120]` | genera i giorni mancanti fino ad adesso (ordini, clienti, recensioni e risposte dovute), chiude gli ordini demo rimasti «in corso», ricalcola i voti dei locali toccati | dentro `foodsy:cron` quando dovuto; a mano |
| `foodsy:demo:maintain [--dry-run]` | campagne demo, aggregati (verifica + congelamento), invarianti, pulizia visitatori; **settimanale**: potatura oltre 36 mesi, `ANALYZE TABLE`, misura dello spazio | dentro `foodsy:cron`; a mano |
| `foodsy:demo:visitors [--dry-run]` | solo la pulizia dei dati dei visitatori (§9.14) | dentro `maintain`; a mano |
| `foodsy:demo:lock {acquire|release} [--wait=600] [--owner=…]` | prende/rilascia il lock condiviso (§9.8) | `deploy.yml`, `demo-install.yml` |
| `foodsy:demo:status [--json]` | epoch, orizzonti, ultimo run riuscito per ogni compito, ritardi, invarianti, spazio; **exit 1** se qualcosa non va | a mano, `demo-cron.yml` (passo finale) |
| `foodsy:segment-examples` | §4.4 | a mano |

Un solo comando pianificato invece di quattro workflow: la logica «cosa è dovuto» sta in un posto, i compiti condividono
lock, controlli e log, e un run saltato recupera tutto insieme. Il Laravel Scheduler non è usato nella demo pubblica;
`routes/console.php` lascia `Schedule::command('foodsy:cron')->dailyAt('04:23')` per chi usa `schedule:run` in locale.

### 9.5 Generatore di continuità (`App\Demo\Continuation`)
- **Unità** = (ristorante demo, giorno di Zurigo). `Rng("live:<nome ristorante>:<data>")`: il contenuto di un giorno dipende
  solo da configurazione, catalogo e dati **precedenti** a quel giorno → deterministico e indipendente da quando gira.
  Un run genera i giorni interi già trascorsi e, per il giorno in corso, solo le righe con orario ≤ adesso; il run
  successivo completa quel giorno (`demo_key` impedisce i doppioni). Test: «tutto in una volta» = «a pezzi».
- **Semplificazione per la UX** (generazione giornaliera, non in tempo reale, §9.8): non si simula lo scorrere in tempo reale degli stati.
  Gli ordini generati sono già `delivered` (o `failed`/annullati); solo quelli delle ultime 2 ore prima del run nascono
  `received`/`preparing`/`out_for_delivery` e il run giornaliero successivo li chiude. Le recensioni «dovute» si inseriscono
  insieme agli ordini, con la loro data corretta (consegna + ritardo) se già trascorsa.
- **Volume** del giorno: base del segmento del locale (le stesse costanti `BASE`/`VOLUME` dei seeder, mai derivata
  dallo storico, così non deriva verso zero o all'infinito) × stagione del mese × peso del giorno della settimana ×
  livello finale della «storia» del locale × rumore.
- **Clienti**: quota di ritorno stabile (0,75 come a regime nello storico); i clienti di ritorno sono quelli con ordini nel
  locale negli ultimi 180 giorni, pesati per frequenza (gli abituali restano abituali) e con abbandono naturale (peso che
  decresce con i mesi dall'ultimo ordine → gli inattivi restano inattivi); i nuovi dal bacino sintetico della città
  (chiavi deterministiche già usate dai seeder), creando l'account se il cliente del bacino è «registrato».
- **Piatti**: popolarità del locale negli ultimi 90 giorni, solo piatti **demo** (`demo_key` non null) ordinabili oggi, prezzi
  attuali (`PlateOptions`). I piatti creati dai visitatori non entrano mai negli ordini simulati, così la loro pulizia
  (§9.14) non tocca la simulazione.
- **Orari**: dentro gli orari di apertura (`OpeningSchedule`), picchi pranzo/cena come nei seeder.
- **Stati**: 3 % `failed`, 2 % annullati; consegna simulata dall'età dell'ordine (`received` → `preparing` →
  `out_for_delivery` → `delivered` con i minuti di preparazione del locale); la semplificazione per la UX qui sopra stabilisce quali nascono «in corso» e il run giornaliero li chiude.
- **Recensioni**: per gli ordini consegnati dei clienti registrati, con la probabilità del locale (≈ 90 % Romiti), stelle
  dalla qualità del locale, testi da `data/reviews.php` con `ReviewWriter`; inserite quando «dovute» (consegna + ritardo).
  Risposte del ristoratore demo dopo 1–3 giorni (gli ultimi giorni restano senza risposta, come oggi); una recensione
  inappropriata ricorrente ogni ~60 giorni per un locale su cinque (moderazione sempre dimostrabile). Voti ricalcolati
  con `RestaurantRating::write`.
- **Persona Mario** (`App\Demo\Personas\MarioRossi`): stessa routine di `CustomerProfilesSeeder` (pranzi feriali vicino
  all'ufficio, cene nel weekend vicino a casa, cucine stagionali, vacanze ad agosto) con una **rotazione annuale** dei
  locali di Romiti (ogni anno ne «adotta» uno e ne «lascia» uno), così ha sempre almeno un locale `regular`, uno
  `lapsed` e molti `new`.
- **Invarianti** (`App\Demo\Invariants`, controllate da `maintain`, riportate da `status`), tarate sulla frequenza ridotta:
  ordini demo negli **ultimi 3 giorni** per ogni locale di Romiti aperto in quei giorni; ogni segmento non vuoto in ogni
  locale di Romiti; Mario con `new`/`regular`/`lapsed`; ≥ 1 recensione senza risposta negli ultimi 7 giorni e ≥ 1
  inappropriata visibile negli ultimi 90 per Federico; campagne demo negli stati attesi (§9.6); nessun ordine demo nel
  futuro; statistiche degli ultimi 30 giorni non vuote. Gli ordini «in corso» non sono più un'invariante (esistono solo
  subito dopo una generazione). Riparazione solo dove è deterministica e limitata ai dati demo; altrimenti segnalazione.
- **Conservazione e aggregati**: §9.12. I clienti sintetici vengono da un bacino **finito** per città (chiavi
  deterministiche), quindi anche la tabella `users` ha un limite superiore.

### 9.6 Campagne demo e storico (D3, senza ricreare il DB)
- `App\Demo\Campaigns`: calendario deterministico per 6 locali vetrina di Romiti (tra cui Glattbrugg e Schwamendingen),
  definito sulla `Timeline`: una campagna ogni ~6 settimane per locale, tipi a rotazione (happy hour, riconquista
  inattivi, benvenuto nuovi, pranzo feriale, premia i frequenti), durata 3–4 settimane; in più una campagna «stagionale»
  per locale lasciata in pausa. Così in ogni momento ci sono campagne concluse con risultati, una in corso, una
  programmata e una in pausa, senza interventi manuali.
- **Applicazione allo storico** (installazione, adozione, nuove campagne): per gli ordini **demo** dentro la finestra di
  una campagna **demo**, il **motore reale** (`PromotionEngine`, segmenti calcolati sugli ordini precedenti) decide se si
  applica; se sì scrive `subtotal` (= prezzo originale), `discount`, nuovo `price`, `order_plate.discount` e l'utilizzo
  con `demo_key`. È **reversibile** (`foodsy:demo:campaigns --rollback`: `price = subtotal`, utilizzi demo eliminati) e
  non tocca ordini reali né promo create dai ristoratori.
- **Continuità**: gli ordini generati a ogni generazione passano dal motore con le campagne demo attive → gli utilizzi crescono
  nel tempo. Le promo create da una persona durante la demo vengono usate solo dagli ordini reali (proprietà dei dati).
- Sul DB di sviluppo esistente: `migrate` + `foodsy:demo:adopt` + `foodsy:demo:refresh` + applicazione campagne. Nessun
  `migrate:fresh`; modifiche solo a righe demo e reversibili.

### 9.7 Sicurezza e ambienti (difesa a più livelli)
1. **Interruttore**: `DEMO_DATA_REFRESH` (default `false`; `.env.example` di sviluppo lo mette a `true`).
2. **Marcatore nel DB**: `demo_state.install` esiste solo se il DB è stato creato da `demo:install` o adottato da
   `demo:adopt`. Un DB reale non lo ha mai → nessun comando di scrittura parte, qualunque sia la configurazione.
3. **Production**: con `APP_ENV=production` serve **anche** `DEMO_INSTANCE=true` (il deploy pubblico del portfolio è
   `production` ma è una demo, §1.3). `demo:install` rifiuta un DB con utenti; `demo:adopt` rifiuta in production.
4. **Operazioni distruttive** solo in `DemoRows` con `demo_key` e limite di data; mai comandi di reset.
5. `foodsy:cron` esegue la parte demo solo se 1, 2 e 3 sono soddisfatti e l'installazione risulta `installed`; **non
   installa mai** (l'installazione è solo esplicita, §9.15).
Test dedicati per ogni livello (§11).

### 9.8 Esecuzione con GitHub Actions: frequenze, recupero e continuità
GitHub Actions serve **solo** ad aggiornare i dati demo e a fare manutenzione: non tiene acceso il server, non ricostruisce
l'applicazione (nessuna build, nessun `npm`), non fa deploy pianificati.

**Frequenze** (intervalli massimi, non scadenze): un solo workflow `.github/workflows/demo-cron.yml` **una volta al giorno**
(`cron: '23 3 * * *'`, cioè 04:23 o 05:23 a Zurigo, lontano dall'inizio dell'ora) + `workflow_dispatch`. `foodsy:cron`
decide cosa è dovuto confrontando gli ultimi run riusciti salvati in `demo_state`:
| Compito | Quando è dovuto | Perché questa frequenza |
|---|---|---|
| Generazione incrementale (ordini, clienti nuovi, recensioni, risposte) | **ogni giorno** (`generate_every_days = 1`); 3 giorni è l'intervallo massimo tollerato: oltre, `status` segnala | il job parte comunque ogni giorno, quindi il numero di esecuzioni non cambia; ordini al massimo di un giorno prima, «di oggi» per chi visita al mattino, ordini «in corso» visibili ogni giorno; recupera da solo gli intervalli saltati || Campagne demo e validità delle promozioni | ogni giorno | lo stato delle promozioni è **derivato dalle date** a ogni richiesta (sempre esatto anche senza run); il run crea la campagna successiva del calendario demo e controlla gli stati attesi |
| Aggregati (`stats_monthly`, `promotion_stats`) e invarianti | ogni giorno | ricalcolo dei mesi aperti, economico |
| Chiusura degli ordini demo «in corso», pulizia carrelli, pulizia visitatori | ogni giorno | pochi record |
| Potatura oltre 36 mesi, `ANALYZE TABLE`, misura dello spazio | ultima ≥ 7 giorni | la retention è per **mesi interi**: una volta a settimana basta, il mese che esce viene potato entro 7 giorni |
Decisione (revisione 7): la tabella iniziale prevedeva la generazione ogni 3 giorni; generando ogni giorno il costo resta
identico (un run al giorno in entrambi i casi), il lavoro per run è minore (~1 giorno di dati invece di 3) e la demo è più
credibile. Nessuna complessità in più: è lo stesso parametro. Durata stimata di un run: 1–2 minuti.

**Workflow**
- `concurrency: { group: foodsy-demo-cron, cancel-in-progress: false }`, `timeout-minutes: 20`; il comando si ferma da solo
  dopo `max_run_seconds` (900) completando l'unità in corso, il resto al run successivo.
- Esecuzione: **PHP sul runner** (`shivammathur/setup-php` PHP 8.4 + cache di Composer, nessuna build) collegato a MySQL via
  TLS quando il provider espone il database (configurazione consigliata); oppure **comando eseguito dentro il container** con
  la CLI del provider o SSH quando il database è solo privato (alternative di §9.9). Stesso comando in entrambi i casi.
- **Secret** (environment `production`): `APP_KEY`, `DB_*`, `MYSQL_ATTR_SSL_CA` (o il token della CLI del provider / chiave SSH).
  Mai stampati (`APP_DEBUG=false`, `LOG_CHANNEL=stderr`); utente MySQL **senza permessi DDL** per il cron, un utente separato
  con DDL solo per `deploy.yml`.
- **Connessione**: 3 tentativi (5/15/45 s), poi exit 1 senza toccare nulla; nessun retry del workflow: il giorno dopo recupera.
- **Errori**: exit 1 → job rosso + email automatica di GitHub al proprietario; `demo_state.last_run` e `run_history`.
- **Log pubblici**: in un repository pubblico i log dei workflow sono visibili a tutti. Il comando stampa solo conteggi e
  durate, mai email, nomi, token o righe del database; nessun artefatto con dati.
- **Concorrenza**: `concurrency` copre solo lo stesso workflow; `App\Demo\DemoLock` (riga di `demo_state` con proprietario e
  scadenza, `UPDATE` atomico su MySQL) coordina cron, deploy, installazione ed esecuzioni manuali. Lock occupato → exit 0 con
  avviso; lock di un job morto scade dopo 30 minuti.
- **Run saltati o ritardati**: il lavoro dipende dall'orizzonte salvato, non dall'orario del run; ogni run recupera fino a
  120 giorni (oltre: continua al run successivo), senza duplicati grazie a `demo_key`. Nessun intervento manuale.
- **Versione del codice**: il cron usa il `HEAD` del branch di default; con migration non ancora applicate (deploy in corso)
  salta e riprova il giorno dopo.

**Condizioni di GitHub verificate** (documentazione ufficiale, 2026-11-30)
- Repository **pubblico** + runner standard → minuti gratuiti (un run al giorno è comunque trascurabile anche da privato).
- Gli eventi `schedule` possono essere **ritardati** nei momenti di carico e, sotto carico forte, alcuni job in coda
  **scartati** (soprattutto all'inizio dell'ora): coperti dal minuto 23 e dal recupero.
- Nei repository pubblici i workflow pianificati sono **disattivati automaticamente dopo 60 giorni senza attività nel
  repository**. Un workflow disattivato non parte più finché non viene riattivato.

**Continuità negli anni (soluzione sostenibile e conforme)**
Non esiste un modo garantito e conforme di impedire la disattivazione senza attività nel repository; non si usano commit
automatici «finti» né trucchi. La strategia è **rendere la disattivazione innocua e visibile**:
1. **Recupero automatico**: alla riattivazione (o al primo push) il run successivo rigenera tutto ciò che manca (fino a 120
   giorni per run, poi prosegue): nessun dato da sistemare a mano.
2. **Segnalazione**: il sito sa quando è avvenuto l'ultimo aggiornamento (`demo_state`). La card «Dati demo» nel backoffice
   `/platform` (solo admin) e `foodsy:demo:status` mostrano «Ultimo aggiornamento: N giorni fa» in rosso oltre 4 giorni; il
   README di sviluppo documenta il gesto di riattivazione (pulsante «Enable workflow» nella scheda Actions oppure
   `gh workflow enable demo-cron.yml`). Ogni attività normale sul repository (push, PR) azzera comunque il conteggio.
3. **Pianificatore di riserva sul provider** (solo se incluso gratuitamente, come i job cron del Developer Sandbox di
   Northflank, §9.9): un job settimanale che lancia lo **stesso** `foodsy:cron` sull'immagine dell'app. Grazie al lock e
   all'idempotenza i due pianificatori non si pestano i piedi; se GitHub si ferma, i dati continuano ad avanzare. È
   facoltativo e non sostituisce GitHub Actions come meccanismo principale.
4. Nessun ping periodico al server: il workflow non chiama mai l'app per tenerla sveglia.

### 9.9 Hosting: ricerca delle opzioni gratuite (fonti ufficiali verificate il 2026-11-30, IVA esclusa)

Requisiti: immagine Docker attuale, **MySQL vero** persistente, raggiungibile da GitHub Actions (direttamente o con la CLI del
provider), app pubblica, dati che sopravvivono a riavvii e deploy, nessuna scadenza incompatibile con anni di vita.

| # | Provider e servizi | Costo mensile effettivo | Docker | MySQL | Persistenza | Limiti principali | Criticità | Giudizio |
|---|---|---|---|---|---|---|---|---|
| 1 | **Northflank Developer Sandbox**: 1 servizio (build dal `Dockerfile` del repo) + 1 addon **MySQL** (+ fino a 2 job cron) | **0 €** fino a 20 $/mese di risorse a listino; **carta obbligatoria** «contro gli abusi» | build da Dockerfile, integrazione GitHub e CD inclusi | MySQL gestito, backup inclusi, accesso esterno con TLS e «public access» | disco persistente dell'addon | 2 servizi, 2 job, 1 addon; CPU/RAM «limitate» (non quantificate); disco a 0,117 $/GiB-mese conteggiato nei 20 $ | «non per applicazioni di produzione» (gli hobby project sono citati come uso previsto); non è scritto cosa succede oltre 20 $; nessuna politica di inattività trovata (termini non letti) | **migliore gratuita**: sempre accesa («no sleeping»), nessun server da gestire. Da confermare con la prova 1b |
| 2 | **Fly.io Free plan** (nuovo, novembre 2026): Machines + volume | **0 $** entro 5 $/mese di consumo **con carta** (senza carta: 1 $ valido 7 giorni); oltre 5 $ l'intero mese viene fatturato a listino | nativo; autostop e **avvio automatico alla richiesta HTTP** (~2 s per l'avvio della macchina) | MySQL **autogestito** su volume (immagine `mysql:8`) | volume persistente tra deploy e riavvii; un solo server, nessuna replica; snapshot giornalieri | max 3 Machines, volumi ≤ 5 GB; 256 MB = 2,19 $, 512 MB = 3,69 $, 1 GB = 6,70 $ al mese se sempre accese; macchine ferme pagano solo il rootfs (0,15 $/GB) | il proxy riavvia in automatico solo servizi HTTP (Flycast è solo HTTP): MySQL in una macchina separata deve restare **sempre acceso** (512 MB + volume ≈ 3,9 $, vicino al tetto); alternativa: MySQL **nello stesso container** dell'app (immagine diversa da quella attuale); piano appena introdotto | **seconda gratuita**, con risveglio dalla landing; più lavoro e margine sottile |
| 3 | **Google Cloud Always Free**: VM e2-micro + Docker Compose (app + MySQL) | 0 $ entro i limiti; **billing account e carta obbligatori**; costo dell'IPv4 esterno **non confermato** dalle pagine lette | Docker sul server | MySQL 8 nel container | disco 30 GB standard | 1 VM e2-micro (1 GB di RAM) solo in us-west1/us-central1/us-east1; **1 GB/mese** di traffico in uscita; limiti modificabili con 30 giorni di preavviso | 1 GB per MySQL + Apache è molto stretto; server da gestire; traffico in uscita minimo | possibile, sconsigliata come prima scelta |
| 4 | **Oracle Cloud Always Free**: VM + Docker Compose (o MySQL HeatWave free 50 GiB) | 0 €; carta obbligatoria | Docker sul server | MySQL nel container; HeatWave solo da rete privata | volume a blocchi | — | le VM Always Free **inattive** (CPU, rete e memoria sotto il 20 % al 95° percentile per 7 giorni) possono essere **recuperate** da Oracle: una demo poco visitata è proprio quel caso | sconsigliata per una demo di anni |
| 5 | Render free (app) + MySQL gratuito esterno | — | sì (sospensione dopo 15 min, risveglio ~1 min) | **nessun MySQL gratuito persistente disponibile**: Aiven free non accetta nuovi servizi dal 6/11/2026 e cancella i dati il 21/12/2026 | — | — | la parte database non è gratuita | esclusa come gratuita (con Aiven Developer = 5 $/mese) |
| 6 | Koyeb free | — | sì (1 istanza 512 MB, sospensione dopo 1 h) | solo PostgreSQL | — | — | niente MySQL | esclusa |
| 7 | Back4app Containers free | — | sì (256 MB, 0,25 CPU) | nessuno | — | — | niente MySQL, RAM insufficiente | esclusa |
| 8 | alwaysdata free | — | **no Docker** | **MariaDB** (non MySQL), 1 GB di disco totale | — | 256 MB RAM; vietato usare il piano solo come database | non soddisfa Docker né MySQL | esclusa |
| 9 | TiDB Cloud Starter, Railway | — | — | TiDB non è MySQL; Railway non ha piano gratuito (5 $ minimo) | — | — | — | escluse |

**Conclusione onesta**: una soluzione **completamente gratuita e senza carta di credito** con Docker e MySQL persistente **non
esiste** oggi tra i provider verificati. Esistono soluzioni **a costo zero con carta registrata** (1 e 2): la carta serve
contro gli abusi, l'uso resta dentro i limiti gratuiti.

**Gratuita consigliata — Northflank Developer Sandbox**: servizio dall'immagine `Dockerfile` attuale + addon MySQL con TLS e
accesso pubblico per GitHub Actions; sempre accesa, quindi nessuna attesa per i visitatori (la landing esegue comunque il
ping, innocuo). Rischi: le risorse gratuite non sono quantificate (CPU/RAM minime per Laravel + MySQL da misurare), le
condizioni possono cambiare, «non per produzione». Per questo lo **step 1b** è una prova pratica prima di ogni altro lavoro:
se il servizio non regge l'app con il profilo `public` (§9.16), si passa alla seconda gratuita.

**Seconda gratuita — Fly.io Free plan**: una sola Machine con app **e** MySQL nello stesso container (stage `fly` del
`Dockerfile`: aggiunge `mysql-server` e un piccolo supervisore) e un volume da 1–2 GB, autostop e avvio alla prima richiesta;
consumo stimato ben sotto 5 $ (macchina accesa solo durante le visite e i run del cron: GitHub la avvia con
`fly machine start` ed esegue `fly ssh console -C "php artisan foodsy:cron"`). Primo caricamento dopo l'inattività: avvio della
macchina + MySQL (~10–20 s, da misurare) → il risveglio dalla landing (§9.17) lo nasconde. Rischi: piano nuovo, superare 5 $
fa pagare l'intero mese, un solo volume senza replica (snapshot giornalieri).

**Economica e più affidabile — Hetzner Cloud CX23**: **5,99 €/mese** (2 vCPU, 4 GB, 40 GB, IPv4 incluso), **7,19 €** con i
backup del server (20 %); Docker Compose con l'immagine di produzione + `mysql:8.0` + Caddy (HTTPS); GitHub entra via SSH.
Sempre accesa, prestazioni migliori, server da aggiornare. Variante gestita: Render free + Aiven MySQL Developer = **5 $/mese**
(sospensione dell'app dopo 15 minuti, risveglio ~1 minuto).

**Sviluppo**: Docker Compose (MySQL) invariato; `php artisan foodsy:cron` a mano quando serve.

### 9.10 Riproducibilità
A parità di `epoch`/`as_of`, profilo, catalogo e configurazione: installazione identica (test di confronto); continuità
deterministica per giorno; risultato indipendente da come le esecuzioni sono distribuite nel tempo (test). Le uniche
fonti di variazione sono volute: ordini reali e modifiche dei ristoratori al menu (i nuovi ordini usano il menu attuale).

### 9.11 Parti del progetto da analizzare o rifattorizzare (fase A)
- `config/seeding.php`: `owner_history.from` → `history_months` (35); nuovo `config/demo_data.php` (retention 36 mesi,
  retention visitatori 90 giorni, soglie di spazio, `max_catchup_days`, `max_run_seconds`, ora della manutenzione).
- `OrderHistorySeeder` (FROM/TO, stati recenti), `DemoOwnerHistorySeeder` (TO, `STORIES`, crescita relativa a `to`, stati
  e recensioni «recenti»), `CustomerProfilesSeeder` (`HOLIDAYS`, FROM/TO), `ReviewsSeeder` (`now`), `SavedSeeder`, seeder del
  catalogo e degli account: date dalla `Timeline`, scrittura di `demo_key`.
- Estrarre dai seeder la **logica di domanda** (volume, clienti, piatti, orari) in `database/seeders/Support`, riusata da
  `App\Demo\Continuation`.
- `OrderMetrics`, `RestaurantMetrics`, `PromotionMetrics`: lettura degli aggregati per i mesi oltre il dettaglio (§9.12).
- Listener del login che aggiorna `users.last_login_at` (event discovery, come `MergeGuestCart`).
- `routes/console.php` (solo `foodsy:cron`), `.env.example`, `Dockerfile` (porta e log, stage `fly` solo se serve, §9.16),
  `docker-compose.prod.yml` + `Caddyfile` solo per l'alternativa Hetzner, rimozione di `render.yaml`; `routes/api.php` +
  `config/cors.php` per `/api/ping` (§9.17); nuovi `.github/workflows/demo-cron.yml`, `deploy.yml`, `demo-install.yml`.
- Test da adeguare: `CustomerProfilesSeederTest`, `Seeders/DemoOwnerHistorySeederTest`, `Seeders/ReviewsSeederTest`,
  `UserRolesTest`, `DatabaseSeederTest`.
- Documentazione: `AGENTS.md`, `README.md`, `.claude/plans/PIANO_DATASET.md`, `dev/mappa.html`, nuovo `dev/DATI_DEMO.md`.

### 9.12 Conservazione, aggregati e pulizia automatica

**Politica di retention** (`config/demo_data.php`, `retention_months = 36`): si conservano in dettaglio 36 mesi di
ordini, righe d'ordine, recensioni, campagne e utilizzi **dimostrativi**. Il limite è il primo giorno del mese di
`adesso − 36 mesi` (ora di Zurigo): si pota per mesi interi, così un mese è sempre o tutto dettagliato o tutto aggregato.

**Aggregati** (scritti solo da `maintain`, **nessuna foreign key verso ordini o promozioni**, quindi non possono sparire
con loro):
- `stats_monthly` — una riga per (`restaurant_id`, `month`), UNIQUE: `orders`, `gross_orders`, `gross_value`,
  `completed_value`, `cancelled`, `failed`, `customers` e `new_customers` (distinti **nel mese**), `reviews`, `rating_sum`,
  `discount_total`, `promo_orders`, `promo_value`, `delivered`, `delivery_minutes_sum` (per la media mensile), più
  `status` (`open` | `frozen`), `checksum` (conteggio e somma dei prezzi del dettaglio usato) e `frozen_at`.
  `restaurant_id` con `ON DELETE CASCADE` solo per i ristoranti dei visitatori, che vengono eliminati (§9.14); i ristoranti
  demo non si eliminano mai. Gli ordini senza ristorante (`set null`) finiscono nella riga con `restaurant_id` null.
- `promotion_stats` — una riga per campagna (UNIQUE `promotion_key`): `promotion_id` nullable **senza foreign key** e copia
  di nome, tipo, valore, ambito, destinatari, `restaurant_id`, inizio/fine; risultati: utilizzi, clienti, sconti, valore
  lordo e incassato, nuovi clienti, riacquisto; `status`, `checksum`, `frozen_at`.

**Ordine fisso di `maintain`** (ogni passo idempotente):
1. **Ricalcolo** dal dettaglio dei mesi chiusi non congelati (upsert sulla chiave UNIQUE: sostituisce i valori, non somma
   mai → una seconda esecuzione non duplica né altera).
2. **Verifica** dei mesi che stanno per uscire dalla finestra: si ricalcolano dal dettaglio e si confrontano con quanto
   salvato (valori e `checksum`); se diversi si riscrive e si ricontrolla; se ancora diversi la potatura di quel mese
   **si ferma** (errore in `status`).
3. **Congelamento**: `status = frozen`, `frozen_at`; un mese congelato non viene più ricalcolato.
4. **Potatura** solo dei mesi congelati e verificati nella **stessa** esecuzione, in quest'ordine: `promotion_redemptions`
   demo → `reviews` demo → `order_plate` → `orders` demo (mai `legacy:*`) → `promotions` demo finite e senza utilizzi
   (dopo aver congelato la loro riga di `promotion_stats`). Blocchi da 1.000 ordini in transazioni brevi.
5. Voti dei locali toccati, `ANALYZE TABLE`, misura dello spazio, invarianti.

**Mai potati**: utenti seminati, ordini e recensioni senza `demo_key` (la loro pulizia, solo per i visitatori, è §9.14),
catalogo e menu, preferiti, audit, ordini storici 2021, aggregati.

**Cosa resta consultabile oltre i 36 mesi** (dagli aggregati, granularità **mensile**): ordini, valore lordo e incassato,
annullati e falliti, scontrino medio, clienti e nuovi clienti **del mese**, recensioni e stelle medie del mese, tempo medio
di consegna del mese, sconti e ordini con promozione, risultati completi di ogni campagna; somme per gruppo di locali, città
e cucina (attributi del ristorante). **Richiedono il dettaglio** (solo ultimi 36 mesi): serie giornaliere e settimanali,
mappa giorno × ora, percentili dei tempi di consegna, classifica dei piatti, segmenti dei clienti, clienti distinti su più
mesi o più locali, clienti migliori, singoli ordini e recensioni. L'interfaccia lo dichiara («disponibile per gli ultimi 36 mesi»).

**Lettura**: dentro la finestra le analisi usano il dettaglio; per i mesi congelati solo `stats_monthly`/`promotion_stats`
(un ordine reale vecchio rimasto nel DB non viene contato due volte). Aggregati conservati senza limite (~1.200 righe l'anno).

### 9.13 Spazio occupato e manutenzione del database (MySQL)
- **Misura settimanale** (in `maintain`, `demo_state.size_history`, ultime 200 misure) da `information_schema.tables`:
  `data_length`, `index_length`, `data_free` e righe per `orders`, `order_plate`, `reviews`, `promotion_redemptions`, `users`,
  `stats_monthly`, totale del database. SQLite (test): `page_count × page_size`.
- **Soglie** (`config/demo_data.php`): avviso a `db_warn_mb`, errore a `db_max_mb`, fissate dopo la prova 1b in base allo
  spazio del provider (sui piani gratuiti il disco può contare nel credito mensile); crescita del dettaglio negli ultimi 90
  giorni oltre il 10 % a regime; `data_free` oltre il 30 % di una tabella. `status` restituisce exit 1 oltre le soglie di errore.
- **InnoDB dopo le cancellazioni**: le pagine liberate restano nel file della tabella e vengono **riusate** dai nuovi
  inserimenti, ma il file non si riduce. Potando ogni settimana circa una settimana di dati, a regime la dimensione si
  stabilizza; `ANALYZE TABLE` dopo la potatura; `OPTIMIZE TABLE` **solo manuale** (`dev/DATI_DEMO.md`).
- **Stima a regime**: profilo `full` ≈ 220.000 ordini demo in 36 mesi, qualche centinaio di MB con indici; profilo `public`
  (§9.16) circa un terzo. Da misurare nella prova 1b e allo step 7.

### 9.14 Dati creati dai visitatori della demo pubblica (retention 90 giorni)
**Come si distinguono** (vale solo su un'istanza demo: `DEMO_INSTANCE=true` + marcatore installato):
| Categoria | Come si riconosce |
|---|---|
| Simulazione e seeder | `demo_key` non null (utenti, ristoranti, piatti, ordini, recensioni, promozioni, utilizzi) |
| Account demo condivisi (admin, Federico, Mario) | `demo_key` + email di `config/demo.php`: **mai** eliminati |
| Account dei visitatori | `users.demo_key` null (registrati sul sito) |
| Dati creati dai visitatori **con** gli account demo o da ospiti | `demo_key` null su ordini, recensioni, promozioni, piatti, ristoranti; preferiti e carrelli creati dopo `install.installed_at` |
| Dati reali | non esistono su un'istanza demo; su un'istanza non demo la pulizia **non parte** (guardie) |

**Attività**: nuova colonna `users.last_login_at` (aggiornata dal listener del login). Ultima attività di un visitatore =
il più recente tra `created_at`, `last_login_at`, ultimo ordine, ultima recensione, ultima modifica a un suo ristorante,
piatto o promozione. Si elimina ciò che è **inattivo da più di 90 giorni**:
- account dei visitatori inattivi, con tutto ciò che possiedono;
- righe senza `demo_key` create con gli account demo o da ospiti, più vecchie di 90 giorni (ordini di prova pagati da
  Mario, promozioni create da Federico, piatti aggiunti ai locali demo, recensioni scritte da Mario).

**Ordine delle cancellazioni** (per ogni visitatore o gruppo, in una transazione; esplicito anche dove esiste un cascade):
1. `promotion_redemptions` degli ordini e delle promozioni da eliminare;
2. `promotion_targets` e `promotions` dei visitatori;
3. `reviews` scritte dai visitatori o su ordini/ristoranti dei visitatori;
4. `order_plate`, poi `orders` dei visitatori, degli ospiti e quelli senza `demo_key` degli account demo, e gli ordini dei
   ristoranti dei visitatori (`orders.restaurant_id` è `set null`: vanno eliminati prima del ristorante);
5. `saved_plates`, `saved_restaurants`; `cart_items`, `carts`;
6. pivot dei piatti (`plate_ingredient`, allergeni, diete, `plate_extras`) e `plates` dei visitatori (eliminazione definitiva);
7. `opening_hours`, `restaurant_type`, `restaurants` dei visitatori;
8. `users` dei visitatori (i log di audit restano con `actor_id` null); token di reset password della loro email.
Dopo: voti dei locali toccati e ricalcolo di `stats_monthly` dei mesi aperti coinvolti.

**Protezioni**: interruttore dedicato `DEMO_VISITOR_CLEANUP` (default `false`); guardie §9.7; **mai** righe con `demo_key`,
account demo, admin; `--dry-run` con elenco e conteggi; **limite per esecuzione** (es. 200 account o 5.000 ordini): se
superato la pulizia si ferma e `status` segnala (protegge da un marcatore mancante); controllo preliminare che gli utenti
seminati marcati siano almeno quelli attesi dal profilo (altrimenti stop); la simulazione non usa mai piatti né ristoranti
senza `demo_key`, quindi la pulizia non tocca i suoi dati.

**Limite noto**: le **modifiche** dei visitatori a righe della simulazione (es. un prezzo cambiato da Federico, una risposta
a una recensione demo, una recensione nascosta dall'admin demo) non vengono annullate: restano fino alla potatura a 36 mesi.
Un eventuale «ripristino del catalogo demo» è fuori da questo piano.

### 9.15 Sicurezza di installazione, adozione, cron e deploy
**Stati del database** (letti da `DemoGuard` all'avvio di ogni comando):
| Stato | Come si riconosce | Cosa è permesso |
|---|---|---|
| Schema assente o migration pendenti | `migrations` incompleta rispetto al codice | solo `deploy.yml` (migrate); cron = salta; install = rifiuta |
| Migrato e vuoto | nessun utente, nessun ordine, marcatore assente | solo `demo:install` esplicito |
| Installazione interrotta | `install.status = installing` | solo `demo:install` (riprende: seeder idempotenti, `insertOrIgnore`) |
| Installato | `install.status = installed` | cron, maintain, visitors, status |
| Popolato senza marcatore | utenti o ordini presenti, marcatore assente | **niente** in production; `adopt` esplicito solo fuori production |

**Primo popolamento** (`demo-install.yml`, solo `workflow_dispatch`): input di conferma da digitare
(`install foodsy demo`) + GitHub Environment `production` con **approvazione obbligatoria** del proprietario; prende il lock;
esegue `foodsy:demo:install`, che scrive subito `install.status = installing` e alla fine `installed`; rilanciato su un DB già
installato non fa nulla (exit 0). Il cron **non installa mai**, anche su un DB vuoto.

**Adozione** (`foodsy:demo:adopt`): solo a mano, fuori production, con `--epoch`/`--as-of` espliciti; marca e scrive il
marcatore, non cancella nulla.

**Cron**: lock → controllo schema → controllo stato `installed` → lavoro. Utente MySQL senza permessi DDL.

**Deploy** (`deploy.yml`, su push al branch di default dopo la CI verde o a mano):
1. prende il lock (`foodsy:demo:lock acquire --wait=600`: aspetta un cron in corso);
2. backup prima delle migration con lo strumento del **provider** (backup dell'addon MySQL di Northflank, snapshot del
   volume su Fly, backup del server su Hetzner). **Mai** dump del database come artefatto di GitHub: in un repository pubblico
   artefatti e log dei workflow sono leggibili da chiunque e il database contiene email e hash delle password dei visitatori;
3. `php artisan migrate --force` **una volta**, con l'utente che ha i permessi DDL (Fly: `release_command` del deploy, che
   gira una sola volta su una macchina temporanea prima del rilascio);
4. pubblica la nuova immagine (build dal `Dockerfile`): deploy automatico del provider **disattivato** e avviato dal workflow
   (API/CLI del provider), così l'ordine è sempre migration → codice;
5. controllo: `GET /api/ping?ready=1` fino a risposta 200;
6. rilascia il lock (anche in caso di errore, `if: always()`).
Le migration non girano mai nel cron, all'avvio del container o al risveglio di una macchina ferma.

**Migration compatibili all'indietro** («expand/contract»): un deploy aggiunge solo tabelle/colonne nullable o con default e
indici; il codice vecchio continua a funzionare con lo schema nuovo (vale anche per un cron partito un attimo prima); le
rimozioni o rinomine avvengono in un deploy **successivo**, quando nessun codice le usa più.

**Errori e rollback**: migration fallita → il deploy si ferma prima del codice (il sito continua con la versione precedente,
compatibile), lock rilasciato, si corregge con una migration successiva («forward fix»); codice difettoso → si ridistribuisce
il commit precedente (immagine precedente sul provider), lo schema resta (è compatibile); dati: backup del
provider o `mysqldump`; i dati demo si rigenerano comunque in modo deterministico, quelli dei visitatori dipendono dal backup.
Mai `migrate:fresh`, `migrate:rollback` o `db:wipe` sull'istanza pubblica (le guardie rifiutano i comandi demo; per i comandi
Laravel lo vieta la procedura in `dev/DATI_DEMO.md`).

### 9.16 Docker e deploy sul provider (modifiche limitate)
- **Un'immagine di produzione, la stessa ovunque**: il `Dockerfile` attuale resta l'immagine pubblicata (Northflank, Hetzner). Sviluppo invariato (`docker-compose.yml` + `docker/dev/Dockerfile`): sono due ruoli diversi già oggi e non vanno
  unificati. Modifiche indispensabili e piccole:
  - Apache in ascolto sulla porta indicata dal provider (`PORT`, default 80) con una riga `sed` in `ports.conf`;
  - log su stderr (`LOG_CHANNEL=stderr`) e `APP_DEBUG=false` dalle variabili d'ambiente;
  - nessun comando all'avvio oltre ad Apache (niente migrate né seed nel `CMD`);
  - solo per Fly (seconda gratuita): uno stage aggiuntivo `fly` nello stesso `Dockerfile` che aggiunge `mysql-server` e un
    supervisore; per Hetzner: `docker-compose.prod.yml` (immagine di produzione + `mysql:8.0` con volume + Caddy).
- **Variabili d'ambiente** (dal pannello del provider, mai nell'immagine): `APP_KEY`, `APP_URL`, `APP_ENV=production`,
  `DB_*`, `MYSQL_ATTR_SSL_CA`, `SESSION_DRIVER=cookie`, `CACHE_STORE=file`, `DEMO_INSTANCE`, `DEMO_ACCOUNTS`,
  `DEMO_DATA_REFRESH`, `DEMO_VISITOR_CLEANUP`, `LANDING_ORIGIN` (§9.17), `PAYMENT_DRIVER=fake`.
- **Storage dei file**: nessun volume per l'app. Le immagini caricate dai visitatori nell'area partner si perdono al deploy
  (segnaposto già gestito); sono comunque dati dei visitatori a 90 giorni. Alternativa futura, non necessaria: disco S3.
- **Build e deploy da GitHub**: il provider costruisce l'immagine dal `Dockerfile` del repository; l'avvio del deploy lo
  comanda `deploy.yml` (§9.15) per garantire migration una sola volta e prima del codice.
- **Profilo di seed `public`** (nuovo in `config/seeding.php`): stessa struttura del `full` (tutti i 33 locali di Romiti,
  Mario, segmenti, campagne) con volumi ridotti degli altri locali e del bacino clienti, pensato per la RAM e il disco dei
  piani gratuiti. Le soglie dei segmenti (§4.2) vanno ricontrollate con `foodsy:segment-examples` su questo profilo.
- **Prova di fattibilità (step 1b)**: deploy dell'immagine attuale e di MySQL sul provider scelto, `migrate` +
  `demo:install --profile=public` dal runner, misura di RAM, CPU, spazio, tempo di avvio e tempo di risposta delle pagine
  più pesanti (statistiche partner). Esito annotato in «Problemi aperti / note» prima della fase A.

### 9.17 Risveglio dalla landing page (solo se il provider sospende l'app)
Serve solo con provider che fermano l'app quando non riceve traffico (Fly, Render); con Northflank l'app è sempre accesa e la
stessa chiamata conferma soltanto che è pronta. Non è un keep-alive: parte **solo** quando una persona apre la landing.
- **Endpoint**: `GET /api/ping` in `routes/api.php` (prima della catch-all, che resta intatta), `Api\PingController`,
  `throttle:30,1,ping`. Risponde `204 No Content` senza toccare il database; con `?ready=1` esegue anche `SELECT 1` e
  risponde `200 {"ready": true}` oppure `503 {"ready": false}` (database non ancora pronto, es. MySQL in avvio). Intestazioni:
  `Cache-Control: no-store`; CORS consentito solo da `LANDING_ORIGIN` (`config/cors.php`, `paths: ['api/ping']`, solo `GET`,
  nessuna credenziale).
- **Landing** (sito portfolio esterno, snippet documentato in `dev/DATI_DEMO.md`): al caricamento, una sola volta per sessione
  del browser (`sessionStorage`), `fetch(PING + '?ready=1', { cache: 'no-store' })` con timeout di 10 s
  (`AbortController`). Se la risposta non è 200, nuovi tentativi a 3, 6, 12 e 24 s (al massimo ~60 s totali) **solo mentre
  la pagina è visibile** (`document.visibilityState`); poi smette. Facoltativo: un piccolo indicatore «Demo pronta» accanto
  al link. Il link a Foodsy funziona sempre, anche se il ping fallisce; nessun errore mostrato al visitatore.
- **Verifica**: con il provider scelto si misura il tempo tra il ping e la prima risposta 200 dopo un periodo di inattività;
  test PHP dell'endpoint (204, 200/503, CORS, throttle, nessuna sessione creata).

### 9.18 Aggiornamento dei dati in locale
- **Stesso comando della produzione**: `php artisan foodsy:cron`, lanciato **a mano** quando serve (dopo qualche giorno senza
  lavorare sul progetto, prima di una prova o di una registrazione). Esegue i compiti dovuti e recupera i giorni mancanti.
- **Database**: il MySQL locale di Docker Compose (`db`, volume `deliveboo_mysql_data`), con la configurazione del `.env`.
  In Docker: `docker compose exec app php artisan foodsy:cron`.
- **Niente GitHub Actions e niente cron locale**: il workflow aggiorna solo la demo pubblica; in locale non serve una
  pianificazione automatica (si valuterà solo per un'esigenza concreta futura). La voce `Schedule::command('foodsy:cron')`
  in `routes/console.php` resta disponibile per chi volesse usare `schedule:run`.
- **Prima volta sul DB di sviluppo esistente**: `php artisan migrate` → `php artisan foodsy:demo:adopt` (marca i dati
  esistenti, non cancella nulla) → `php artisan foodsy:cron`. Su un DB nuovo: `php artisan migrate` →
  `php artisan foodsy:demo:install` → `php artisan foodsy:cron`.
- **Comandi secondari** (stessa responsabilità, utili per prove mirate): `foodsy:demo:refresh` (solo generazione),
  `foodsy:demo:maintain [--dry-run]` (aggregati, campagne, invarianti, potatura), `foodsy:demo:visitors --dry-run`,
  `foodsy:demo:status` (stato e ritardi), `foodsy:segment-examples` (clienti di esempio per segmento),
  `foodsy:refresh-ratings` (esistente: ricalcolo dei voti). Prerequisito: `DEMO_DATA_REFRESH=true` nel `.env` locale.
- Verificato sul codice attuale: oggi non esiste ancora nessun comando `foodsy:demo:*` né `foodsy:cron`
  (`app/Console/Commands` contiene solo `MakeAdmin` e `RefreshRatings`); `foodsy:cron` è la responsabilità prevista dal piano.

### 9.19 Prova tecnica dell'hosting (step 1b) — risultati
**Cosa è stato verificato in locale** (2026-11-30, container isolati `foodsy-ht-*`, rete e volume dedicati, password casuali
fuori dal repository, tutto rimosso a fine prova; il DB di sviluppo non era in esecuzione e non è stato toccato):
| Verifica | Esito |
|---|---|
| Build del `Dockerfile` attuale | **riuscita** senza modifiche (builder classico; BuildKit locale guasto, vedi note); immagine **926 MB**, build ~3 min |
| Migration + seed `test` **dall'immagine di produzione** (`composer --no-dev`) | **riusciti** in 22 s: i seeder non richiedono dipendenze di sviluppo, quindi l'installazione demo può girare dall'immagine o dal runner |
| App con limiti `nf-compute-20` (0,2 vCPU, 512 MB) | memoria **52–59 MB** dopo le richieste di prova; avvio in pochi secondi |
| MySQL 8.0 con limiti `nf-compute-20` (buffer pool 128 MB, `performance_schema` spento) | **187 MB** con il profilo `test`, ~300 MB durante il seed `full` |
| Tempi a freddo / a caldo, profilo `test` | `/` 0,18 / 0,10 s; `/api/restaurantsTopRated` 0,02–0,08 s; menu 0,27 / 0,09 s; recensioni 0,19 s; `/login` 0,17 s; **login 1,35 s** (bcrypt con 0,2 vCPU); `/admin` 0,25 s; statistiche gruppo 0,30 s; statistiche di un locale 0,19 s |
| Seed `full` con MySQL a 0,2 vCPU | **non completato**: dopo 3 min 40 s si è fermato in `DemoOwnerHistorySeeder` perché il disco del **Codespace** era pieno (non per un limite di MySQL); i dati scritti fino a quel punto occupavano già oltre 1 GB |
| Persistenza dopo riavvio | non significativa in locale (volume Docker); da verificare sul provider |

**Conclusioni utili per il provider**
- Con il profilo `test` la coppia `nf-compute-20` (app) + `nf-compute-20` (MySQL) è ampiamente sufficiente.
- Il profilo `full` richiede **più di 1 GB** di disco e, con 0,2 vCPU e 128 MB di buffer pool, le statistiche del gruppo (sul DB di
  sviluppo già ~4–6 s a freddo con 512 MB di buffer e CPU piena) diventerebbero lente. Per la demo pubblica serve quindi il
  profilo **`public`** (§9.16) con meno dati, da dimensionare per stare sotto ~1 GB e sotto ~1 s a freddo per le statistiche.
- Il login a 1,35 s con 0,2 vCPU è accettabile per una demo.

**Costo effettivo stimato su Northflank** (tariffe ufficiali: 0,01667 $/vCPU-ora, 0,00833 $/GB-ora, disco 0,11657 $/GiB-mese,
traffico in uscita 0,06 $/GB; 730 ore al mese):
| Configurazione | App | MySQL | Disco | Totale/mese | Dentro i 20 $? |
|---|---|---|---|---|---|
| Minima (`nf-compute-20` + `nf-compute-20`, 2 GiB) | 5,48 $ | 5,48 $ | 0,23 $ | **~11,2 $** | sì |
| Più margine all'app (`nf-compute-50` + `nf-compute-20`) | 12,17 $ | 5,48 $ | 0,23 $ | **~17,9 $** | sì, con poco margine |
| Entrambi `nf-compute-50` | 12,17 $ | 12,17 $ | 0,23 $ | ~24,6 $ | **no** |
Traffico di una demo portfolio: pochi GB → centesimi. Build e backup: prezzo non indicato nelle pagine lette (da osservare
nella fattura del primo mese). Le pagine **non dicono** cosa succede oltre 20 $ (presumibilmente addebito sulla carta a fine
ciclo) né quali piani di calcolo sono selezionabili nel Sandbox («Limited»): sono i due punti da verificare nella console.

**Ispezione del progetto Northflank** (2026-11-30, sola lettura con la CLI collegata al team `marco182s-team`):
- progetto `default` («Default»), regione `europe-west`, creato il 2026-11-30: **vuoto** (nessun servizio, job, addon, secret,
  volume, dominio) → nessuna risorsa da preservare; è l'unico progetto del team;
- utilizzo di novembre 2026: 0 $; saldo crediti (`credit-balance`): 0 $ → i 20 $ del Sandbox non compaiono come credito
  prepagato, presumibilmente sono uno sconto in fattura (non verificabile in sola lettura);
- piani reali dall'API (`amountPerMonth`): `nf-compute-10` 0,1 vCPU/256 MB **2,70 $**, `nf-compute-20` 0,2 vCPU/512 MB **5,40 $**,
  `nf-compute-50` 0,5 vCPU/1 GB **12,00 $**, `nf-compute-100-1` 1 vCPU/1 GB 18,25 $;
- addon **MySQL**: versioni 9.7.2, 9.6.0, 8.4.x, 8.0.x; TLS, **accesso esterno**, backup con dump, import di dump disponibili;
  storage minimo **4096 MB** (default 6144), solo aumentabile; repliche 1–3;
- regioni disponibili anche `europe-west-zurich` (il progetto esistente resta in `europe-west`: non si crea un altro progetto);
- non verificabili in sola lettura: presenza del metodo di pagamento, piani selezionabili nel Sandbox, comportamento oltre 20 $
  (le API di team/organizzazione richiedono un token di organizzazione: 403).

**Configurazione proposta per la prova** (da approvare): servizio `foodsy-web` da `Dockerfile`, `nf-compute-20`, 1 istanza,
porta 80 pubblica; addon `foodsy-mysql` MySQL 8.0, `nf-compute-20`, 4096 MB, 1 replica, TLS e accesso esterno; secret group
con il collegamento all'addon. Costo: 5,40 + 5,40 + 0,47 (4 GiB) ≈ **11,3 $/mese** a listino, dentro i 20 $; traffico pochi
centesimi; build con il piano di build predefinito (minuti di build da osservare). Prova in lettura/scrittura solo con il seed
`test`; al termine si decide se mantenere le risorse o metterle in pausa.

**Verifiche sulla fatturazione e sulla build** (2026-11-30, documentazione ufficiale + API in sola lettura):
- i 20 $ del Sandbox **non** sono un credito: `credit-balance` = 0 (`grants` 0); meccanismo (sconto in fattura o tetto), rinnovo,
  durata e voci coperte **non dichiarati** dalle pagine ufficiali; nessuna fattura ancora emessa;
- protezioni: **alert di spesa via email** configurabili; soglia di fatturazione automatica (default 50 $, opzioni 50/100/250/500 $:
  fattura e addebito anticipati, **non un tetto**); nessun limite di spesa effettivo documentato; fatture non pagate → servizi in
  pausa dopo 7 giorni e **database e volumi cancellati**;
- build su Northflank: piano minimo `nf-compute-400-16` a 0,20 $/ora (~0,02 $ per build di 5 minuti); «build storage» senza prezzo;
- strategia scelta: immagine costruita da GitHub Actions e pubblicata **pubblica** su GHCR (storage e banda gratuiti per i pacchetti
  pubblici secondo la documentazione GitHub), servizio Northflank «deployment» da immagine esterna, nessun servizio di build;
- MySQL con TLS: su Northflank vale per tutte le connessioni, anche interne; Laravel legge già `MYSQL_ATTR_SSL_CA`: da verificare
  nella prova se basta il bundle di sistema dell'immagine;
- il profilo `public` non esiste ancora nel codice (step 3): la prova usa solo `SEED_PROFILE=test`, mai `full`.

**Analisi dei costi della configurazione definitiva** (2026-11-30, sola lettura; la configurazione è stata scelta dal proprietario)
- Configurazione: MySQL **8.4.11**, `nf-compute-20`, **6144 MB** NVMe, 1 replica, TLS attivo, accesso **privato**; servizio Laravel
  `nf-compute-20`, 1 replica, porta 80 pubblica.
- **Confermato da API/CLI**: versione 8.4.11 presente (9.7.2, 9.6.0, 8.4.11, 8.4.9, 8.0.46); 6144 MB tra le opzioni (è il default);
  `nf-compute-20` = 0,2 vCPU, 512 MB, `amountPerMonth` **5,40 $** (`amountPerHour` 0,008 arrotondato; in un mese di 31 giorni
  fino a ~5,58 $); fatture: nessuna; `credit-balance`: 0 $ (grants 0, customerBalance 0); uso di novembre 0 $; progetto vuoto;
  `/teams` → 403 (serve un token di organizzazione: il piano del team non è leggibile); nessuna validazione «a secco» disponibile.
- **Confermato dalla documentazione ufficiale**: «Up to $20/mo of resources on Northflank Cloud» / «free resources … across
  2 services, 2 jobs, and 1 database»; carta obbligatoria; tariffe 0,01667 $/vCPU-ora, 0,00833 $/GB-ora, disco 0,11657 $/GiB-mese,
  egress 0,06 $/GB (ingress gratuito), log e metriche 30 giorni inclusi; alert = notifiche email; soglia di fatturazione 50/100/250/500 $
  = fattura e addebito anticipati, non un tetto; nessun tetto di spesa documentato; fatture non pagate → pausa dopo 7 giorni e
  cancellazione di database e volumi; «non per produzione».
- **Non verificabile**: natura, rinnovo, durata e voci coperte dei 20 $; inclusione di MySQL gestito e storage; selezionabilità di
  `nf-compute-20` nel Sandbox; comportamento oltre i 20 $; prezzi di backup e build storage; costi espliciti di TLS, rete privata,
  porta pubblica (nessun prezzo separato pubblicato).
- Tabella: Laravel 5,40 $ · MySQL 5,40 $ · storage 6 GiB 0,70 $ · traffico ~0,06–0,30 $ · backup non pubblicato · build 0 $ con
  immagine da GHCR → **~11,50–11,90 $/mese a listino; costo effettivo 0 $ solo se i 20 $ coprono tutto (non confermato)**.

**Cosa manca per completare la prova su Northflank** (azioni del proprietario, nessun addebito previsto se si resta nei limiti):
1. Creare l'account Northflank e registrare un metodo di pagamento (obbligatorio anche per il Sandbox).
2. Creare un progetto Sandbox e, dalla console, verificare quali piani sono selezionabili per servizio e addon.
3. Creare un token API **con permessi limitati al progetto** e salvarlo come secret (mai nel repository), oppure collegare
   il repository GitHub dalla console.
Poi l'agente può: creare il servizio dal `Dockerfile` (branch dedicato senza modifiche funzionali), creare l'addon MySQL con
TLS e accesso pubblico, lanciare `migrate` + seed `test` dal runner di GitHub Actions in un workflow di **prova** manuale
(`workflow_dispatch`, environment protetto), misurare tempi e consumi, riavviare e ridistribuire per verificare la persistenza,
leggere il consumo stimato nella console. Se un piano richiesto non fosse disponibile gratis o il costo superasse i 20 $, la
prova si ferma e si passa a Fly.io (stesso elenco di azioni: account, carta, token).

#### Prova su Northflank (2026-12-02, risorse reali nel progetto `default`)
- **Risorse**: `foodsy-mysql` (MySQL 8.4.11, `nf-compute-20`, 6 GB NVMe, TLS, privato, regione `europe-west`), secret group
  `foodsy-env`, servizio combinato `foodsy-web` (`nf-compute-20`, `https://http--foodsy-web--b6btfvmxvjhv.code.run`).
- **Build**: Northflank dal `Dockerfile` di `main` (commit `d087035`), build plan predefinito `nf-compute-400-16`, ~2 minuti,
  BuildKit senza problemi. CI disattivata (`disabledCI`): nessuna build ai push; in futuro la comanda `deploy.yml`.
- **TLS obbligatorio**: MySQL ha `require_secure_transport=ON`; serve `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt`
  (certificato verificato con il bundle di sistema dell'immagine), messo nell'ambiente del servizio insieme ad `APP_URL`.
- **Migration + seed `test`** dentro il container: 48 s (197 ordini, 69 utenti, 21 ristoranti).
- **Memoria** del container app a riposo dopo il seed: ~191 MB su 512 MB; disco del container 4,9 GB, quasi vuoto.
- **Tempi** (da Codespace): home 0,06–0,07 s a caldo (1,4 s la prima richiesta), `/api/restaurants` 0,08 s, `/api/me` 0,10 s,
  `/api/cart` 0,38 s, `/login` 0,21 s, login del ristoratore demo 1,67 s (bcrypt su 0,2 vCPU), `/admin` 0,37 s,
  `/admin/stats` 0,39 s.
- **Profilo `public` installato** (2026-12-02, su approvazione del proprietario): push di `feat/demo-data`, servizio
  spostato su quel branch (CI sempre spenta), build del commit `a9f1809`, DB di prova svuotato (`db:wipe`: conteneva solo il
  seed `test` della prova), `migrate`, poi `foodsy:demo:install --profile=public` (as-of 2026-12-02, epoch 2024-02-01) in
  **2.194 s (~37 min)** su 0,2 vCPU: 10.565 utenti, 208 ristoranti, 5.389 piatti, 59.770 ordini, 46.333 recensioni.
  Picco di memoria del container **~201 MB** su 512 (a riposo ~55 MB); database **116,7 MB** (dati + indici) sui 6 GB.
  Un processo lanciato con `nohup`/`setsid` dentro `northflank exec` muore alla chiusura della sessione: i comandi lunghi
  vanno eseguiti tenendo aperta la sessione (`script -qfc 'northflank exec …'` in background dal Codespace o dal runner).
- **Tempi con il profilo `public`**: home 0,09 s (1,4 s la prima richiesta), `/api/restaurants` 0,05–0,07 s, menu di un locale
  0,2–0,47 s, login 1,4–1,6 s, `/admin` 0,41 s, `/admin/orders` 0,19 s; **`/admin/stats` del gruppo Romiti 16,5 s a cache
  fredda** (0,31 s dopo), **`/platform/charts` 10,6 s a cache fredda**. Vedi «Problemi aperti».
- **Da fare più avanti**: persistenza dopo `restart service` / nuovo deploy / `restart addon`; soglie `db_warn_mb`/`db_max_mb`.

## 10. Predisposizione per un futuro agente AI (nessuna infrastruttura oggi)

Già soddisfatto dal design: regole in colonne tipizzate ed enum stabili; `PromotionSummary` deterministica; regole
congelate dopo il primo utilizzo; `promotion_redemptions` + `orders.subtotal/discount` + `order_plate.discount`;
definizioni uniche in `PromotionMetrics`; `demo_key` distingue i dati dimostrativi da quelli reali (un agente non deve
confonderli). Un agente futuro leggerebbe con un utente DB read-only e potrebbe al massimo proporre **bozze**; `active`
lo imposta solo il controller su azione del ristoratore. Nessun endpoint né codice AI in questo piano.

## 11. Test

### 11.1 Dati demo (fase A)
- `TimelineTest`: epoch, offset, vacanze ricorrenti, giorni di Zurigo, `as_of`.
- `DemoGuardTest`: interruttore spento; DB senza marcatore; production senza `DEMO_INSTANCE`; ogni riga della tabella degli
  stati di §9.15 (migration pendenti, vuoto, `installing`, `installed`, popolato senza marcatore) → solo le azioni permesse.
- `DemoInstallTest`: installazione su DB vuoto; rilancio = nessuna modifica; interruzione simulata a metà + rilancio =
  stesso risultato di un'installazione completa; il cron su DB vuoto non installa.
- `DemoOwnershipTest`: dati d'uso (ordine reale vecchio e recente, account, recensione di un utente, risposta a una recensione
  demo, piatto modificato, promo del ristoratore, preferiti) intatti dopo `refresh` + `maintain` anche a distanza di anni.
- `DemoPruneTest`: ordine di cancellazione, nessuna violazione di foreign key (SQLite con `foreign_keys=ON` e MySQL nella CI),
  mesi interi, `--dry-run`, legacy esclusi, potatura bloccata se la verifica degli aggregati fallisce.
- `StatsMonthlyTest`: aggregati = metriche dal dettaglio per ogni mese chiuso; seconda esecuzione di `maintain` = righe e
  valori identici; dopo congelamento e potatura le serie mensili lette dalle analisi sono identiche a prima; nessun mese
  mancante o duplicato; `promotion_stats` sopravvive all'eliminazione della promozione.
- `VisitorCleanupTest`: visitatore inattivo 91 giorni eliminato con tutti i suoi dati nell'ordine di §9.14; attivo 89 giorni
  conservato; righe senza `demo_key` degli account demo oltre 90 giorni eliminate; nessuna riga con `demo_key` toccata;
  account demo e admin mai; limite per esecuzione → stop senza cancellare; spento su istanza non demo.
- `DemoLockTest`: lock occupato → cron esce con exit 0 senza lavoro; lock scaduto → ripreso; deploy che aspetta il cron;
  due processi `artisan` reali in parallelo su MySQL (CI) → uno solo lavora.
- `DemoCronTest`: manutenzione solo quando dovuta (anche con ora legale e avvio in ritardo); migration pendenti → salta;
  errore di connessione → 3 tentativi poi exit 1; errore a metà → unità annullata, orizzonte invariato, `failed`.
- `WorkflowConfigTest` (lettura dei file YAML): `demo-cron.yml` con un solo `schedule` giornaliero non all'inizio dell'ora,
  `concurrency`, `timeout-minutes`, nessun `migrate` né build; `migrate` una sola volta in `deploy.yml`, rilascio del lock con
  `if: always()`; conferma ed environment in `demo-install.yml`.
- `CronDueTasksTest`: con orologio controllato, `foodsy:cron` esegue la generazione solo ogni `generate_every_days`, i compiti
  giornalieri ogni giorno, la potatura ogni 7 giorni; dopo 10 giorni senza run recupera tutto in un solo run.
- `PingTest`: `/api/ping` 204 senza database, `?ready=1` 200/503, CORS solo da `LANDING_ORIGIN`, nessun cookie di sessione.
- `DemoInstallReproducibilityTest` e `DemoAdoptTest`.

### 11.2 Strategia temporale: cosa significavano i «420 cicli» e cosa si verifica davvero
**Chiarimento**: 8 anni sono 2.922 giorni (con i bisestili 2028 e 2032) e ~70.128 ore. I «≈ 420 cicli» della revisione
precedente erano **cicli settimanali** (8 × 52,2 ≈ 417): ogni ciclo spostava l'orologio di 7 giorni e generava 7 giorni in
una sola chiamata, poi una manutenzione. Coprivano quindi **tutti** i giorni simulati, ma con 417 invocazioni invece di
2.922 giornaliere o 70.128 orarie. Verificavano bene volumi a regime, potatura e aggregati; **non** verificavano il
comportamento orario (giorni generati a pezzi), i run saltati, la manutenzione quotidiana, il lock, né le ore di ora legale;
e nessun test PHPUnit può verificare la **frequenza reale** di GitHub Actions.

**Nuova strategia a livelli** (tempo controllato con `Carbon::setTestNow`, nessuna attesa reale):
| Livello | Cosa verifica | Come | Costo |
|---|---|---|---|
| L1 Calendario puro | giorni di Zurigo, mezzanotte, ora legale (es. 28/3/2027 e 31/10/2027: giorni di 23 e 25 ore), 29 febbraio 2028 e 2032, confini di mese per la retention | funzioni pure su **tutti** i 2.922 giorni e su tutte le ore dei giorni di cambio d'ora, senza DB | secondi |
| L2 Equivalenza dei run | «24 run orari al giorno» = «un run al giorno» = «run saltati e poi recupero» (stessi `demo_key` e stessi hash) | 4 finestre di 3 giorni (cambio d'ora di marzo e di ottobre, 29/2/2028, fine anno) × 24 run orari ≈ 300 run, più gli stessi giorni con run saltati e un recupero di 31 giorni | < 1 min |
| L3 Lunga durata | volumi stabili, potatura a 36 mesi, aggregati, invarianti, pulizia visitatori | **8 anni giorno per giorno**: 2.922 cicli `refresh` di un giorno + `maintain` (come in esercizio: manutenzione quotidiana), profilo `test` | da misurare (stima pochi minuti); se troppo lento, passi di 7 giorni **solo** per gli anni 2–7, tenendo giornalieri il primo anno, i confini dei 36 mesi e l'ultimo anno |
| L4 Concorrenza | lock e deploy | `DemoLockTest` (§11.1) con processi reali | secondi |
| L5 Frequenza reale | che il job giri davvero ogni giorno e generi ogni giorno | non è un test automatico: `run_history` in esercizio + `status` (ultimo run giornaliero < 36 h, ultima generazione < 3 giorni) + controllo 7 giorni dopo il primo deploy (step 27) | — |
Controlli di L3 a +1, +2, +3 (passaggio dei 36 mesi), +4, +6, +8 anni:
- ordini demo negli ultimi 3 giorni, segmenti di §4.2 non vuoti, Mario `new`/`regular`/`lapsed`, recensioni recenti
  senza risposta e da moderare, campagne negli stati attesi, nessun ordine nel futuro, nessun `demo_key` duplicato;
- **volumi limitati**: dopo i primi 36 mesi le righe di dettaglio demo restano in una banda di ±15 % attorno al valore a
  regime e il massimo sugli 8 anni non supera 1,2 × il valore al mese 36; `users` ≤ dimensione del bacino; `stats_monthly`
  cresce di una riga per locale e mese;
- **aggregati coerenti**: un registro tenuto dal test (totali generati per mese) coincide con `stats_monthly` per tutti gli
  8 anni; i totali annuali letti dalle analisi sono identici prima e dopo ogni potatura; `promotion_stats` invariato dopo
  l'eliminazione delle campagne.
L3 e L2 sono nel gruppo `time-travel`, escluso da `php artisan test` e lanciato a mano e nella CI notturna; nella suite di
default resta una versione corta (18 mesi, passi giornalieri).

### 11.3 Promozioni (fasi B–D)
- `PromotionEngineTest`, `PromotionScheduleTest` (DST, oltre mezzanotte), `ServedAtTest` (partenza immediata, prossima
  apertura, programmata in/fuori fascia, `at` manomesso o oltre 7 giorni, promo che scade prima della partenza, promo in
  pausa al pagamento), `AudienceTest`, `PromotionOrderTest`, `PromotionCartTest` (snapshot = preventivo = ordine),
  `PromotionMenuTest`, `DealsTest`, `PromotionMetricsTest` (anche su mesi aggregati), `Admin/PromotionOwnershipTest`,
  `Admin/PromotionCrudTest`, `DemoCampaignsTest` (applicazione e rollback solo su ordini demo, stati, `promotion_stats`).
- `LocaleTest`/`StringKeysTest` coprono le stringhe nuove.
- **JS (Vitest)**: getter di pricing, `at` in `api/cart.js`, ricalcolo al cambio di partenza, `OrderSummary`, `PromoHint`,
  `Plate`, `DealsSection`, `Payment` (`expected_total`, `errors.total`), avviso «dettaglio solo 36 mesi» nei grafici, smoke rotte.

**Casi limite**: promo che scade tra borsa e pagamento; partenza cambiata dopo aver visto lo sconto; piatto eliminato;
prezzo sotto il prezzo speciale; due schede sull'ultimo utilizzo; cambio d'ora legale; cron fermo per mesi (recupero a
blocchi); job interrotto a metà (lock scaduto, unità annullata); deploy durante un cron; menu svuotato da un ristoratore;
ristoratore bannato; mese a cavallo del limite di retention; visitatore che torna al giorno 89.

## 12. Installazione, aggiornamento e manutenzione

**Demo pubblica** (configurazione gratuita consigliata; per le alternative gli stessi passi con CLI del provider o SSH):
1. Prova di fattibilità (step 1b) superata.
2. Provider: servizio dal `Dockerfile` del repository (deploy automatico disattivato), addon MySQL con TLS e accesso esterno,
   due utenti MySQL (DDL per le migration, DML per app e cron), variabili d'ambiente di §9.16.
3. GitHub: environment `production` con approvazione obbligatoria e i secret di §9.8.
4. `deploy.yml` a mano → migration + primo deploy + `GET /api/ping?ready=1`.
5. `demo-install.yml` a mano → conferma + approvazione → popolamento con il profilo `public`.
6. Primo run di `demo-cron.yml` (anche a mano) → `foodsy:demo:status` verde; landing aggiornata con lo snippet di §9.17.
7. Dopo 7 giorni: almeno sei generazioni e sei manutenzioni giornaliere riuscite (`run_history`), tollerando un run saltato da GitHub.

**Sviluppo/prova**: `composer install && npm install && npm run build`; `.env` da `.env.example` (`DEMO_DATA_REFRESH=true`);
`php artisan migrate` → `php artisan foodsy:demo:install` (`--profile=test` per prove veloci); `php artisan foodsy:cron` quando
serve; `foodsy:demo:status`.

**DB di sviluppo esistente** (nessuna ricreazione): `php artisan migrate` → `foodsy:demo:adopt` → `foodsy:demo:refresh`
(recupera i giorni dal 2026-11-23) → campagne → `foodsy:demo:maintain` (primi aggregati) → `foodsy:demo:status`.

**Ambiente reale** (non demo): `DEMO_DATA_REFRESH=false`, nessun marcatore → nessun lavoro demo; `foodsy:cron` esegue solo
la pulizia dei carrelli.

**Manutenzione nel tempo** (`dev/DATI_DEMO.md`): principi (§9.1–9.3), frequenze e compiti dovuti (§9.8), retention e
aggregati (§9.12), visitatori (§9.14), deploy e rollback (§9.15), Docker e variabili (§9.16), snippet della landing (§9.17),
come leggere `status`, **come riattivare il workflow** se GitHub lo disattiva dopo 60 giorni senza attività, `OPTIMIZE TABLE`
manuale, come aggiungere un nuovo tipo di dato demo, cosa non fare (date assolute nei seeder, delete senza `DemoRows`, lavoro
demo nelle richieste HTTP, migration fuori da `deploy.yml`, ping periodici per tenere sveglio il server).

## 13. Sequenza degli step (dettaglio eseguibile)

**Fase 0 — fattibilità**
1b. Prova dell'hosting gratuito (§9.16; stato e risultati in §9.19): account del provider (Northflank; se non regge, Fly.io), servizio dall'immagine
    attuale, MySQL, `migrate` e `demo:install --profile=test` lanciati dal runner o in locale verso il database remoto (il
    comando `demo:install` non esiste ancora: per la prova si usano `migrate --seed` con `SEED_PROFILE=test`), misure di RAM,
    CPU, spazio, avvio e tempi delle pagine. Nessuna modifica al codice. Verifica: esito e numeri in «note»; decisione finale
    sul provider.

**Fase A — dati demo**
2. Migration `create_demo_state_table`, `add_demo_key_columns` (users, restaurants, plates, orders, reviews) e
   `add_last_login_at_to_users`; `Timeline`, `DemoGuard`, `DemoRows`, `DemoLock`, `config/demo_data.php`, `.env.example`,
   listener del login. Verifica: `TimelineTest`, `DemoGuardTest`, `migrate`/`rollback`.
3. Seeder relativi (§9.11). Verifica: seed `test` e `full` in SQLite temporaneo con `--as-of=2026-11-23` → ordini di
   grandezza di §1.1 (annotarli); test seeder verdi.
4. `foodsy:demo:install` (stati di §9.15), `foodsy:demo:adopt`. Verifica: `DemoInstallTest`, `DemoInstallReproducibilityTest`, `DemoAdoptTest`.
5. `App\Demo\Continuation` + persona Mario (solo piatti demo). Verifica: equivalenza dei run (L2 di §11.2).
6. `refresh`, `maintain` (senza potatura), `status`, invarianti, `run_history`. Verifica: `DemoOwnershipTest` (parte refresh).
7. `stats_monthly`, `promotion_stats` (tabella pronta, riempita in fase D), verifica + congelamento, potatura ordinata,
   spazio MySQL, letture delle analisi oltre la finestra. Verifica: `DemoPruneTest`, `StatsMonthlyTest`, `DemoOwnershipTest`
   completo; dimensione del seed `full` su MySQL annotata in «note».
8. `foodsy:demo:visitors` + passo in `maintain`. Verifica: `VisitorCleanupTest`.
9. `foodsy:cron` (compiti dovuti di §9.8), `foodsy:demo:lock`, `routes/console.php`, workflow `demo-cron.yml`, `deploy.yml`,
   `demo-install.yml`; piccole modifiche al `Dockerfile` (§9.16) e configurazione del provider; `GET /api/ping` + CORS +
   snippet della landing (§9.17); card «Dati demo» in `/platform`; rimozione di `render.yaml` obsoleto. Verifica:
   `DemoCronTest`, `CronDueTasksTest`, `DemoLockTest`, `WorkflowConfigTest`, `PingTest`, L1 di §11.2, prova del workflow sul
   database della prova 1b.

**Fase B — promozioni**
10. Migration promozioni (con `demo_key`) e `add_discount_to_orders_and_order_plate`; modelli; `config/promotions.php`.
11. `PromotionEngine`, `Quote`, `PromotionSchedule`, `OpeningSchedule::servedAt`. Verifica: engine, schedule, `ServedAtTest`.
12. `Audience` + `foodsy:segment-examples`. Verifica: `AudienceTest`; comando sul seed `full` (numeri in «note»).
13. Ordine + utilizzi + `expected_total`. Verifica: `PromotionOrderTest` + test pagamento.
14. Carrello (`pricing`, `at`, `quote`, `promoEnded`). Verifica: `PromotionCartTest` + test carrello/riordino.
15. `restMunu`, `deal`, `GET /api/deals`. Verifica: `PromotionMenuTest`, `DealsTest`.

**Fase C — interfacce**
16. Partner: rotte, `PromotionPolicy`, `Admin\PromotionController`, `PromotionSummary`, elenco, hub, `notYours`, stringhe.
17. Partner: form a due livelli, `StorePromotionRequest` (default lato server), preset, `jsBack/promotionForm.js`, `reach`.
18. **Verifica UX §6.4** (interazioni, tempi e screenshot 390/1280 px annotati qui).
19. Sito: `ui-badge--deal`, `ui-price--was`, `DealsSection` (§7.1), card ristorante, `PromoStrip`, `Plate`. Verifica:
    Vitest + prova visiva della home (decidere se ridurre la rail cucine).
20. Sito: store, `api/cart.js`, `OrderSummary`, `PromoHint`, `Payment`, `SuccessPage`, `MyOrders`. Verifica: Vitest + flusso
    con partenza programmata.
21. `PromotionMetrics` (dettaglio + `promotion_stats`), pagina «Risultati», KPI, ordine partner, email. Verifica: `PromotionMetricsTest`.

**Fase D — campagne demo e chiusura**
22. `App\Demo\Campaigns` (calendario, applicazione reversibile, continuità, `promotion_stats`, potatura delle campagne).
    Verifica: `DemoCampaignsTest`.
23. Test JS completi + coerenza (stessa borsa e partenza → stesso totale in snapshot, preventivo, ordine).
24. Suite temporale completa (§11.2, L2 + L3 a 8 anni con promozioni e offerte in home). Verifica: gruppo `time-travel`
    verde, durata annotata.25. Documentazione (§12) e `dev/mappa.html` (solo blocco DATI: comandi, tabelle `demo_state`, `stats_monthly`, `promotion_stats`).
26. DB di sviluppo: `migrate`, `adopt`, `refresh`, campagne, `maintain`; `status` verde; `segment-examples --customer=customer@foodsy.test`.
27. Verifica finale: `php artisan test`, `npm run test:js`, `route:list`, `npm run build`; primo deploy pubblico (§12) e
    controllo dopo 7 giorni (generazioni e manutenzioni giornaliere riuscite, `status` verde, risveglio dalla
    landing misurato). **Copione demo**: aprire la landing qualche secondo prima (risveglio); Federico → locale vetrina →
    Promozioni → preset → Attiva (< 10 s); profondità con «Quando» e «Limiti»; risultati di una campagna passata; Mario → home
    «Offerte» → locale → prezzi barrati → borsa con sconto e «programma per le 18:00» → pagamento → ricevuta → «I miei
    ordini»; Federico vede il nuovo utilizzo. Il locale «inattivo» per Mario si sceglie con `segment-examples`.

28. **Audit documentale finale** (§16.2). Verifica: script di controllo dei percorsi della mappa e di `AGENTS.md` senza errori,
    comandi di `README.md` eseguiti, nessuna contraddizione tra i tre file; elenco delle modifiche per documento nel registro.

## 14. Riepilogo

**Decisioni confermate**
- D1 sezione «Offerte» in home; D2 calendario delle promo su `served_at` validato dal server, prezzo bloccato al pagamento;
  D3 storico campagne demo reversibile senza ricreare il DB; D4 nessun account nuovo; D5 combo e 2×1 rinviati.
- **MySQL** unico database; **Docker** con l'immagine di produzione attuale; sviluppo invariato.
- **Hosting gratuito** come priorità (Northflank, poi Fly.io); alternativa economica Hetzner.
- **GitHub Actions** una volta al giorno, solo per i dati demo; generazione ogni giorno; niente keep-alive.
- Dati demo con storico immutabile che avanza, `Timeline`, `demo_key`; retention 36 mesi con aggregati; visitatori 90 giorni.
- Primo popolamento solo esplicito; migration solo in `deploy.yml`, una volta per deploy, compatibili all'indietro.

**Compiti e frequenze**: generazione ogni giorno (massimo tollerato 3 giorni); campagne, aggregati, invarianti, chiusura ordini, visitatori e carrelli
ogni giorno; potatura, `ANALYZE` e spazio ogni settimana; tutto nel run giornaliero, recupero fino a 120 giorni per run.

**Dati demo interessati**: utenti, catalogo, ordini e righe, recensioni e risposte simulate, voti, campagne e utilizzi demo,
attività di Mario, aggregati. **Dati preservati sempre**: account demo e seminati, catalogo demo, aggregati, storico 2021;
su un'istanza non demo **tutto**.

**Compromessi accettati per la UX**: ordini «recenti» di al massimo un giorno (tre se GitHub salta dei run); ordini «in corso» visibili solo nelle ore dopo il
run giornaliero; immagini caricate dai visitatori perse al deploy; con un provider che sospende l'app, primo caricamento lento se
la landing non è stata aperta prima.

**Sequenza aggiornata**: fase 0 (1b) → fase A (2–9) → fase B (10–15) → fase C (16–21) → fase D (22–27), dettagli in §13.

## 15. Architettura consigliata e decisioni da approvare

1. **Soluzione gratuita consigliata** — **Northflank Developer Sandbox**: un servizio costruito dal `Dockerfile` attuale + un
   addon **MySQL** gestito (TLS, accesso esterno per GitHub Actions, backup inclusi), sempre acceso. Costo **0 €** entro 20 $
   di risorse al mese; **richiede una carta** registrata. Da confermare con la prova 1b. Se la prova fallisce: **Fly.io Free
   plan** (0 $ entro 5 $/mese con carta), una Machine con app e MySQL nello stesso container, volume persistente, avvio alla
   prima richiesta. Nessuna soluzione gratuita **senza carta** soddisfa Docker + MySQL persistente.
2. **Alternativa economica** — **Hetzner Cloud CX23**: **5,99 €/mese** + IVA (7,19 € con i backup), sempre acceso, Docker
   Compose con l'immagine di produzione e MySQL, GitHub via SSH. Variante gestita: Render free + Aiven MySQL Developer, **5 $/mese**.
3. **Costi mensili verificati** — Northflank 0 € (tetto 20 $ di risorse; consumo stimato con le tariffe ufficiali 11,2 $
   per app e MySQL a 0,2 vCPU/512 MB, 17,9 $ con l'app a 0,5 vCPU/1 GB, §9.19), Fly.io 0 $ (tetto 5 $, oltre si paga l'intero mese:
   2,19 $/3,69 $/6,70 $ per macchine 256 MB/512 MB/1 GB sempre accese, volume 0,15 $/GB), Hetzner 5,99–7,19 €, Render + Aiven
   5 $; GitHub Actions 0 $ (repository pubblico).
4. **Docker e deploy** — stessa immagine di produzione su tutti i provider, sviluppo invariato; modifiche minime (porta,
   log, stage `fly` solo se serve); variabili dal pannello del provider; nessuno storage persistente per i file; `deploy.yml`:
   lock → backup → migrate una volta → deploy dell'immagine → `ping?ready=1` → rilascio; migration compatibili all'indietro.
5. **Risveglio dalla landing** — da implementare **solo se** il provider scelto sospende l'app (non serve con Northflank,
   sempre acceso; serve con Fly.io): `GET /api/ping` (204, `?ready=1` con controllo del database), CORS solo dalla landing; la
   landing lo chiama una volta per sessione con pochi tentativi solo mentre la pagina è visibile; il link funziona sempre;
   nessun ping periodico.
6. **Frequenze GitHub Actions** — un workflow giornaliero; dentro `foodsy:cron`: generazione **ogni giorno** (decisa in revisione 7:
   stesso numero di run, dati più freschi; 3 giorni restano il massimo tollerato), campagne/aggregati/invarianti/visitatori ogni giorno, potatura e
   spazio ogni settimana; recupero automatico dei run saltati.
7. **Continuità nel tempo** — recupero automatico senza interventi, indicatore «ultimo aggiornamento» nel backoffice e in
   `status`, procedura documentata di riattivazione del workflow dopo lo stop dei 60 giorni, pianificatore di riserva sul
   provider se gratuito (job cron di Northflank che lancia lo stesso comando, protetto dal lock).
8. **Compromessi e rischi residui** — condizioni dei piani gratuiti modificabili (Northflank «non per produzione», Fly piano
   nuovo, carta obbligatoria per entrambi); risorse gratuite di Northflank non quantificate (prova 1b); GitHub disattiva i
   workflow dopo 60 giorni senza attività (serve un gesto manuale, i dati poi si recuperano da soli); ritardi o run scartati
   da GitHub; ordini di al massimo un giorno (tre in caso di run saltati); immagini dei visitatori non persistenti.

Fonti (consultate il 2026-11-30): [Northflank — prezzi](https://northflank.com/pricing),
[Northflank — prezzi e piano gratuito](https://northflank.com/docs/v1/application/billing/pricing-on-northflank),
[Northflank — MySQL](https://northflank.com/docs/v1/application/databases-and-persistence/deploy-databases-on-northflank/deploy-mysql-on-northflank),
[Fly.io — Free plan](https://docs.fly.io/about/free-plan), [Fly.io — prezzi](https://docs.fly.io/about/pricing),
[Fly.io — autostop/autostart](https://docs.fly.io/launch/autostop-autostart), [Fly.io — Flycast](https://docs.fly.io/networking/flycast),
[Fly.io — volumi](https://docs.fly.io/volumes/overview),
[Google Cloud — Free Tier](https://docs.cloud.google.com/free/docs/free-cloud-features),
[Oracle — Always Free](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm),
[Render — FAQ](https://render.com/docs/faq), [Aiven — ritiro MySQL free](https://aiven.io/changelog/507f8b1b-dd8f-4841-ac4a-940ac492b688),
[Aiven — Developer tier](https://aiven.io/developer-tier-pg-mysql), [Koyeb — prezzi](https://www.koyeb.com/docs/faqs/pricing),
[Koyeb — scale-to-zero](https://www.koyeb.com/docs/run-and-scale/scale-to-zero),
[Back4app — Containers](https://www.back4app.com/pricing/container-as-a-service),
[alwaysdata — piani](https://help.alwaysdata.com/en/docs/admin-billing/billing/choose-its-paas/),
[alwaysdata — MariaDB](https://help.alwaysdata.com/en/docs/web-hosting/databases/mariadb/),
[Hetzner — Cloud](https://www.hetzner.com/cloud/cost-optimized/), [Hetzner — backup](https://docs.hetzner.com/cloud/billing/faq/),
[GitHub — eventi schedule](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows),
[GitHub — disattivazione dei workflow](https://docs.github.com/en/actions/using-workflows/disabling-and-enabling-a-workflow),
[GitHub Actions — fatturazione](https://docs.github.com/en/billing/concepts/product-billing/github-actions).

## 16. Documentazione: obbligo durante l'implementazione e audit finale

### 16.1 Regola permanente (vale per ogni step dalla fase A in poi)
Ogni modifica significativa al codice si chiude solo dopo aver valutato i tre documenti; lo step nel registro riporta
«Doc: mappa / AGENTS / README aggiornati» oppure «Doc: nessun impatto (motivo)». Ruoli distinti, senza copiarsi:
| File | Responsabilità | Si aggiorna quando |
|---|---|---|
| `dev/mappa.html` (il file citato come «mappa.html»; solo il blocco `DATI`, skill `project-map-3-tabs`) | **architettura reale** navigabile: file (`F(...)`), nodi e archi del grafo, tabelle e relazioni (`DB_TABLES`, `DB_LINKS`, `DB_RELS`), comandi (`CMDS`), link di avvio | nuove tabelle, colonne chiave, foreign key, modelli, servizi, controller, componenti, comandi Artisan, processi pianificati, flussi (GitHub Actions → `foodsy:cron` → MySQL; installazione demo; generazione; potatura; aggregati; motore promozioni; `/api/ping`), Docker e deploy |
| `AGENTS.md` | **regole operative stabili** per i coding agent: dove mettere cosa, trappole, vincoli | nuove convenzioni o vincoli: dati demo (`demo_key`, `DemoRows`, mai date assolute), migration compatibili all'indietro, solo `deploy.yml` migra, comandi da usare, regole di promozioni e statistiche, sicurezza dei log pubblici |
| `README.md` | **istruzioni pratiche** per sviluppatori e utilizzatori | requisiti, installazione locale, Docker, variabili d'ambiente, comandi Artisan importanti, aggiornamento dei dati demo (§9.18), test, pubblicazione e deploy |
Esempio richiesto: all'introduzione di `foodsy:cron` la mappa mostra a cosa serve, quali compiti coordina, quali servizi e
tabelle tocca, chi lo esegue in produzione (GitHub Actions) e come si lancia in locale (a mano, §9.18); `AGENTS.md` aggiunge la
regola «i dati demo si aggiornano solo con `foodsy:cron`, mai nelle richieste HTTP»; `README.md` aggiunge il comando nella
sezione di avvio locale. Mai segreti, credenziali o configurazioni private nei tre file.

### 16.2 Audit documentale finale (step 28, obbligatorio)
Alla fine di tutto il piano, non solo delle modifiche fatte qui:
1. **`dev/mappa.html`**: ogni percorso `F(...)` esiste; ogni file importante del repository ha una riga; tabelle e relazioni
   corrispondono alle migration (`DB_TABLES`/`DB_LINKS`/`DB_RELS` contro `database/migrations`); comandi (`CMDS`) contro
   `php artisan list`; nodi e flussi contro il codice; nessun riferimento a funzioni eliminate (es. sezione «Open now», carrello
   solo locale, `render.yaml` se rimosso). Controlli automatici: script nello scratchpad che estrae i percorsi dal blocco `DATI` e
   verifica che esistano; confronto delle tabelle con `php artisan db:show`/migration.
2. **`AGENTS.md`**: ogni comando funziona (`route:list`, `test`, `test:js`, `build`), ogni file e classe citati esistono (ricerca
   automatica dei percorsi tra backtick), nessuna regola in conflitto con il codice; aggiunta delle regole introdotte in commit
   passati e mai documentate; rimozione di quelle obsolete.
3. **`README.md`**: installazione da zero seguita alla lettera in un ambiente pulito (o Docker), variabili d'ambiente contro
   `.env.example`, comandi di test e deploy contro gli script reali (`composer.json`, `package.json`, workflow).
4. Coerenza incrociata: nessuna istruzione contraddittoria tra i tre file; ogni informazione sta in un solo posto e gli altri
   rimandano.
5. Registro: step 28 `[x]` con l'elenco **separato** delle modifiche a ciascuno dei tre documenti.
