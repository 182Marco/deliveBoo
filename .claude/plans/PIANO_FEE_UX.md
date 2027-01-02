# Piano: riprogettazione dell'esperienza fee di piattaforma (v2)

Stato: **in implementazione su `main`** (documento operativo). Sostituisce il piano UX precedente. Il piano storico del modello fee resta in `PIANO_FEE_PIATTAFORMA.md`, che non viene modificato.

## 00. Decisioni definitive (approvate, non riaprire)

- **I1** Chiave `legacy` mantenuta nel DB e nel codice; nuova colonna `platform_fee_settings.commission_rate` (decimal 5,4, nullable; `NULL` = default di config). `FeeSchedule` è l'unica fonte del tasso.
- **I2** Il tetto vale per **tutti i modelli**, incluso il percentuale. Semantica unica in §00.1.
- **I3** Il margine minimo è un parametro interno dell'Advisor: non mostrato al ristoratore.
- **I4** «Commissione storica» diventa «percentuale di riferimento» (solo come candidato/riferimento dell'Advisor). Il 25% non si presenta mai come commissione attiva se non lo è.
- **I5** Endpoint esistenti mantenuti (testati, usati come API di servizio); la UI usa solo il salvataggio atomico. Nessun codice morto senza motivazione (vedi §00.4).
- **I6** Bozza solo in memoria della pagina, con avviso `beforeunload`. Nessun `localStorage`.
- **I7** Il percentuale è un candidato dell'Advisor; candidati = tasso salvato + valori vicini, in una griglia deterministica limitata da `max_grid`. Nessun intervallo fisso 5–30%.
- **I8** Nessuna soglia arbitraria. Gli avvisi restano quelli con criteri economici già supportati (es. tetto che taglia, margine, fatturato in calo).
- **I9** Esempio nell'anteprima («Su un ordine di 30 €, Foodsy trattiene 4,50 €») calcolato dal server.

### 00.1 Semantica del tetto (unica, per ogni modello)

- **Base:** il fatturato **mensile** del ristorante, cioè il valore degli ordini completati del mese di calendario (mesi UTC, come `FeeRevenue` e `stats_monthly`).
- **Quando interviene:** per ristorante e per mese, dopo aver calcolato la commissione del modello.
- **Come modifica la commissione:** `commissione_mese = min(commissione_modello_mese, arrotondato(tetto × fatturato_mese, 2 decimali))`. La commissione effettiva è `commissione / fatturato`, quindi non supera mai il tetto.
- **Report e dashboard:** i mesi tagliati sono contati (`capped_restaurant_months`) e il ricavo perso è dichiarato (`revenue_lost_to_cap`). Il ristoratore vede «non trattiene più del X% del fatturato mensile».
- **Arrotondamento:** il centesimo si applica **una sola volta**, per ristorante-mese, in `FeeSchedule::monthFee()`. Simulatore, dashboard, tabelle, grafici e bacheca passano tutti da `FeeRevenue` → `FeeSchedule`. Nessuna somma grezza per ordine in parallelo.

### 00.2 Percorso unico del ricavo

`FeeRevenue::active()` diventa sempre vero: il ricavo della piattaforma è sempre calcolato per ristorante-mese da `FeeSchedule`. Il ramo «flat» per ordine (`valore × config`) è rimosso da `OrderMetrics::revenueOf()`. `OrderMetrics::commissionRate()` legge il tasso salvato da `FeeSchedule`.

### 00.3 Fonti e file toccati (rilevati)

`config/platform.php` (default), `App\Platform\FeeSchedule` (lettura, `monthFee`, `capped`, `version`), `App\Platform\FeeSimulator` (baseline, riferimento, `legacySchedule`), `App\Platform\FeeAdvisor` (griglia, `flat_commission_rate`), `App\Platform\FeeView` (sola lettura per admin e bacheca), `App\Analytics\OrderMetrics` (`commissionRate`, `revenueOf`, `FeeRevenue::active`), `App\Analytics\FeeRevenue`, `App\Analytics\GeoStats`, `resources/views/platform/tables.blade.php`, `resources/views/platform/charts.blade.php`, `App\Http\Controllers\Platform\FeeController`, `App\Agent\Schema\Manifest` (`admin_fee_settings`), `App\Agent\Tools\SimulateFeesTool`, `App\Agent\Prompt\PromptBuilder`, `tests/fixtures/agent-views.json`.

### 00.4 Endpoint

- Nuovo: `PUT /platform/fees/configuration` (salvataggio atomico di modello, tasso, fasce, tetto, margine).
- Mantenuti, con test: `PUT /platform/fees/model`, `PUT /platform/fees/constraints`, `PUT /platform/fees/{kind}/set`, `POST /platform/fees/{kind}`, `PUT|DELETE /platform/fees/{tier}`, `POST /platform/fees/preview`. Motivo: API di servizio già testate (`FeeAdminTest`, `FeeEditorTest`, `FeeReplaceTest`) e contratti per chi li chiama direttamente. La UI non li usa più. Rimozione possibile in una pulizia dedicata.

### 00.5 Stato di avanzamento (aggiornato a ogni step)

**Avanzamento complessivo: 95%.** Tutti gli step 0–11 sono implementati e verificati con i test indicati. Non è 100% perché restano limiti dichiarati (sotto, §00.7): la resa visiva in un browser reale non è stata controllata, e il gruppo di test dell'agente è rotto in questo ambiente PostgreSQL già sul codice originale.

**Verifica finale (database ricreato da zero con `migrate:fresh --seed`, profilo `test`, come la CI):**
- codice originale `0133bee`: 1117 test, 60 fallimenti;
- codice finale: 1143 test, 60 fallimenti, **stesso insieme di fallimenti, nessuno nuovo**; 26 test in più, tutti verdi;
- i 60 fallimenti sono tutti nel gruppo `Tests\Feature\Agent` (17 classi) e sono preesistenti (§00.7).
- Vitest: 526 test verdi su Node 22 (`feeBrackets.spec.js` 13, `feeEditor.spec.js` 6).
- `npm run build`: compila. `php artisan route:list`: 8 rotte fee, nessun errore.

**Commit (in ordine, su `main`):**
| Hash | Responsabilità |
|---|---|
| 8c752b8 | Percentuale salvata, percorso unico del ricavo, una sola regola del tetto (passi 1–3) |
| 90d1637 | Advisor: candidati percentuali intorno al tasso salvato (passo 4) |
| ed2856c | Salvataggio atomico della configurazione (passo 5) |
| bcacdc2 | Anteprima: bozza completa, esempio del server, riepilogo (passo 6) |
| 23c6240 | Interfaccia admin: bozza unica, un salvataggio, fasce come frasi (passi 7–8) |
| c922cd2 | Pannello ristoratore: tetto dichiarato per ogni modello (passo 9) |
| 69a2260 | Stili responsive del nuovo editor (passo 10) |
| 5d202a4 | Mappa del progetto aggiornata |
| 6ad91e1 | Agente: la vista delle fee può leggere `commission_rate` (difetto trovato in verifica) |

**Difetti trovati e corretti durante la verifica:** (1) la violazione «tetto non applicato» contava come non conforme un caso che non esiste più (rimossa, non solo nascosta); (2) `merge()` dell'Advisor perdeva margine e tetto dello schedule; (3) `FeeView` e il simulatore avevano due regole del tetto; (4) la vista agente `admin_fee_settings` leggeva una colonna non concessa al ruolo proprietario; (5) `colRange`/`colValue` del pannello ristoratore erano usati in modo dinamico e la mia pulizia delle chiavi li aveva tolti: ripristinati; (6) il pannello ristoratore non dichiarava il tetto sul modello percentuale.

| Passo | Stato |
|---|---|
| 0–11 | implementati e verificati (vedi tabella §00.6) |

### 00.7 Limiti dell'ambiente di test (preesistenti, non causati dal lavoro)

Sul PostgreSQL di sviluppo (`pg.sh`) il gruppo agente è già rotto **sul codice originale** (verificato con stash del lavoro e rieseguito): 17 classi di test falliscono (`AgentCatalogTest`, `AgentGuardTest`, `AgentIsolationTest`, `AgentFeeViewsTest`, …). Cause osservate: il ruolo `foodsy_agent` può eseguire `pg_sleep`, `pg_advisory_lock`, `pg_terminate_backend`; le viste agente non sono tutte presenti o visibili (`admin_fee_settings`, `biz_orders`). Sono un problema di configurazione dei ruoli dell'ambiente di sviluppo (`deploy/scripts/pg_agent_roles.sh`, `foodsy:agent:roles`), da sistemare a parte. Di conseguenza le viste agente e la fixture non possono essere validate da questi test qui: la verifica è per lettura del Manifest e della fixture.

Nota operativa: `pg.sh` copia il repository nel volume Docker ma **non cancella** i file rimossi; quando si rimuove un file occorre eliminarlo anche dal volume (`foodsy-pg-src`). Le fixture generate dentro il container vanno riportate sull'host a mano.

### 00.8 Sicurezza PostgreSQL dell'agente (2027-01-02, dopo l'audit indipendente)

Chiude il punto lasciato «da sistemare a parte» in §00.7. **Causa vera** dei fallimenti descritti lì: i ruoli sono del cluster, mentre revoche su `pg_catalog` e impostazioni del ruolo valgono per **un** database; `2026_12_19_000000` le applicava solo se un ruolo mancava, quindi ogni database creato dopo il primo restava aperto. Logica delle fee e dell'Advisor: non toccata.

| # | Attività | Stato |
|---|---|---|
| 1 | Funzioni pericolose (sleep, lock advisory, terminate/cancel, large object, slot di replica, file del server) revocate in ogni firma, `PUBLIC` compreso; una sola definizione, `Roles::dangerous()` | **completato** |
| 2 | Ogni database del cluster: migration `2027_01_02_000000` (applica da superuser, altrimenti verifica e si ferma); il provisioning verifica il proprio risultato | **completato** |
| 3 | Restore: `pg_restore_live.sh` (proprietari conservati, sito chiuso fino a `foodsy:agent:check`), `pg_restore_check.sh` senza `--no-owner`, runbook in `deploy/README.md` | **completato**, prova generale con Docker e ruolo applicativo ordinario |
| 4 | `foodsy:agent:check`: funzioni, membership, attributi, impostazioni, proprietari di viste e funzioni, policy mancanti o in più, relazioni di ogni schema, sessione reale; `foodsy:agent:install` esce con errore se il perimetro non è a posto | **completato** |
| 5 | `foodsy_agent` fuori da `postgres` e `template1` (gli altri ruoli con login conservano l'accesso) | **completato** |
| 6 | Test: `AgentClusterTest`, `AgentProtectionsTest`, `ProvisioningTest` (+4), `test_postgres_scripts.py` (+8) | **completato** |
| 7 | Trovato durante il lavoro: il provisioning dava al ruolo applicativo `lo_import`, `lo_export`, `pg_reload_conf` e altre funzioni che PostgreSQL riserva al superuser; ora le ritira | **completato** |
| 8 | Produzione: script aggiornati sul server, `pg_agent_roles.sh --apply`, `migrate`, `foodsy:agent:check` (`deploy/README.md`) | **da fare** dal proprietario, subito dopo il rilascio: fino ad allora l'assistente risponde 503 |
| 9 | Database locali già esistenti (`foodsy`, `foodsy_new`, `foodsy_repro`…): `php artisan foodsy:agent:install` in quelli che si usano ancora | **da fare** |

Limiti noti: con SQL grezzo il ruolo può ancora alzare il proprio `statement_timeout` e creare oggetti temporanei (servono all'analisi dell'esecutore); il check riconosce una policy mancante o in più, non una con lo stesso nome e un'espressione cambiata, salvo che mostri righe a chi non ha identità.

### 00.6 Step e checklist

| Step | Contenuto | Stato |
|---|---|---|
| 0 | Baseline test fee e js | fatto (vedi 00.5) |
| 1 | Baseline corretta: simulatore usa tetto e margine del proprio schedule | **completato** — `FeeSimulator::capOf/marginOf`, preview senza override; `FeeBaselineTest` (3 test). Fee: 91 pass, 1 fail preesistente (`AgentFeeViewsTest`) |
| 2 | Persistenza: migrazione `commission_rate`, model, `FeeSchedule` legge tasso; `version()` | **completato** — migrazione `2026_12_18_995000_add_commission_rate_to_platform_fee_settings` (datata prima di `2026_12_19_000000`: su database nuovi la vista agente la costruisce già con la colonna); `PlatformFeeSetting` fillable/cast; `FeeSchedule::fromDatabase` legge la colonna con fallback config; Manifest `admin_fee_settings` con la colonna; fixture `agent-views.json` aggiornata a mano (una riga, tipo `numeric(5,4)`). **Difetto trovato in verifica e corretto**: la vista `admin_fee_settings` leggeva `commission_rate` senza che il ruolo proprietario avesse il privilegio di colonna (`Manifest::grants`), quindi la lettura dell'agente falliva con «permission denied»; la concessione è stata aggiunta. Test: `FeeCommissionRateTest` (3). Le viste agente sono verificabili solo con un database ricreato da zero (`migrate:fresh --seed`, profilo `test`, come la CI) |
| 3 | Percorso unico del ricavo (§00.1–00.2); tetto su percentuale; testi del tetto | **completato** — `FeeRevenue::active()` rimosso (ramo per ordine eliminato in `OrderMetrics`, `Tables`, `GeoStats`, `TableController`); `FeeSchedule::monthFee/capped/exceedsCap` applicano il tetto a ogni modello; `FeeSimulator` calcola ogni schedule con tetto e margine effettivi (`effective()`, anche in `merge()`), rimossa la violazione «tetto non applicato» (`months_above_cap`, `above`); stringhe in 5 lingue aggiornate, `capInactive` rimosso. Test aggiornati con la semantica nuova e tolleranza per arrotondamento = 0,005 € × ristoratore-mese |
| 4 | Advisor: candidati percentuali, riferimento, prompt/tool, Manifest, fixture | **completato** — `FeeAdvisor::percentCandidates(tassoSalvato)`: tasso salvato × {0,5; 0,75; 1; 1,25; 1,5; 2}, arrotondato al quarto di punto, al massimo 100%, deterministico; la famiglia percentuale sta prima della griglia e non viene tagliata (il resto riduce il budget); `scheduleOf` porta il tasso a ogni candidato; `compare()` mantiene il riferimento percentuale. Nessuna formula nuova fuori dal simulatore; la raccomandazione resta `null` quando nessun candidato rispetta i vincoli (test esistente). Test: `FeeAdvisorPercentCandidatesTest` (5), `FeeAdvisorTest`, `FeeStability` verdi. Limite: con `max_grid` < 9 il totale può superare il limite (minimo di 3 candidati per famiglia); con il default 200 non si verifica |
| 5 | Salvataggio atomico `PUT /platform/fees/configuration` + audit | **completato** — `FeeController::saveConfiguration`: l'intera bozza è validata prima di scrivere (`configurationErrors`, la stessa logica dell'anteprima); una transazione che scrive modello, percentuale, vincoli e i due insiemi, poi `assertInUseIsValid`; un solo audit `FEE_CONFIGURATION_SAVED` con vecchia e nuova configurazione; errori 422 legati alla riga o al campo; qualunque errore annulla tutto. Endpoint precedenti mantenuti per compatibilità. Test: `FeeConfigurationSaveTest` (6) |
| 6 | Anteprima: baseline salvata, `FeePreviewSummary` con esempio del server | **completato** — l'anteprima accetta la bozza completa (`commission_percent`; margine solo se presente nella richiesta); `FeePreviewSummary` arrangia numeri già calcolati (nessuna formula nuova); `FeeSchedule::orderExample` dà l'esempio (30 € al 15% = 4,50 €) e dichiara la base (percentuale, fissa, mensile); ristoratori in aumento/diminuzione contati su tutti (`winnersAndLosers`). Read-only e baseline salvata verificati. Test: `FeePreviewSummaryTest` (5) |
| 7 | UI amministratore: card, editor, avanzate, bozza, barra di salvataggio | **completato** — `platform/partials/fees.blade.php` riscritta: card dei modelli (radio), solo l'editor del modello scelto, campo «Quanto vuoi trattenere da ogni ordine?», impostazioni avanzate chiuse (tetto; margine Advisor etichettato come parametro di simulazione, non visibile ai ristoratori), un solo «Salva configurazione», bozza in memoria in `jsBack/platform/fees.js` (nessun localStorage), «Modifiche non salvate», «Annulla», avviso prima di lasciare la pagina (solo con il form ancora nel documento), «Simula questa configurazione» senza aggiornamento automatico. Test: `FeeAdminTest`, `FeeEditorTest` (asserzioni riscritte sulla nuova struttura), `tests/js/feeEditor.spec.js` (6, DOM con fetch simulato) |
| 8 | UI fasce come frasi (`utils/feeBrackets.js`) | **completato** — `utils/feeBrackets.js`: funzioni pure e immutabili (Da derivato dalla fascia precedente, aggiungi prima dell'ultima, rimuovi con fusione, errori del server per riga); `tests/js/feeBrackets.spec.js` (13). Frasi «Da … fino a [ ] → tariffa [ ]» e ultima «Oltre … → tariffa [ ]»; stringhe in 5 lingue sotto `platform.fees.editor` (44 chiavi); chiavi inutilizzate rimosse da tutte le lingue (verificato che nessuna sia usata in forma dinamica: `colRange`/`colValue` del pannello ristoratore sono state ripristinate). Rimossi `fee-row.blade.php`, `feeRows.js`, `feeConstraints.js` e i loro test |
| 9 | Bacheca ristoratore: modello attivo e regole applicabili | **completato** — `admin/stats/partials/fees.blade.php`: modello realmente applicato (fallback incluso), solo le regole del modello, tetto dichiarato per ogni modello (prima mancava sulla percentuale), nessun 25% di riferimento, margine Advisor mai mostrato. Testi già corretti, invariati. Test: `FeeRestaurateurPanelTest` (4) |
| 10 | CSS responsive e assenza di overflow | **completato, verifica statica** — stili del solo blocco fee in `resources/css/platform.css` (token, una classe per selettore, nessun selettore figlio né `:has`, punti 600/900/1200); tabella dei dettagli dentro `ui-table-wrap` (scorre da sola); regole dei dialoghi vecchi rimosse. La modifica a `platform.css` revertata a mano **non** è stata ripristinata. **Non verificato in un browser reale**: la resa visiva va controllata a mano su 360, 600, 900 e 1200 px |
| 11 | Suite completa, commit separati, push su `origin/main`, report | **completato** — suite PHP su database ricreato da zero: 1143 test, 60 fallimenti, identici a quelli del codice originale (1117 test, 60 fallimenti); Vitest 526 verdi; build e route:list verdi. Commit e push: vedi §00.5 |

Obiettivo: un recruiter che non conosce Foodsy né le commissioni deve riuscire a:
1. capire quanto la piattaforma trattiene dagli ordini;
2. configurare una delle quattro regole senza assistenza;
3. simulare volontariamente l'effetto;
4. salvare con un significato chiaro;
5. vedere nella bacheca del ristoratore le stesse regole.

Stack reale: **Blade** (`resources/views/platform/partials/fees.blade.php`, `fee-row.blade.php`), JavaScript in `resources/js/jsBack/platform/fees.js`, funzioni pure in `resources/js/utils/`, CSS in `resources/css/platform.css` e `ui.css`. Nessun Vue né SCSS in questa area. Il repository è pulito: la modifica CSS precedente è stata revertata e non è considerata parte del lavoro.

---

## 0. Cosa cambia rispetto alla v1

| Tema | v1 | v2 |
|---|---|---|
| Commissione percentuale | card in sola lettura (config) | **configurabile**: campo «Quanto vuoi trattenere da ogni ordine?» e persistenza in `platform_fee_settings` |
| Fonte del 25% | data per scontata | **trovata tre fonti diverse**: `FeeSchedule`, `OrderMetrics::commissionRate()` (dashboard), `tables.blade` (config diretta). Vanno unificate (sezione 1) |
| Fasce | limiti «Da» e «A» quasi tutti editabili | «Da» derivato; solo «Fino a» editabile; ultima fascia «Oltre»; frase con il risultato economico |
| Salvataggio | separato: modello, fasce, vincoli | **uno solo, atomico**: modello, percentuale, fasce e vincoli in una transazione e un audit |
| Anteprima | aggiornamento automatico con debounce | **pulsante esplicito** «Simula questa configurazione»; risultato in linguaggio semplice, dettagli in un blocco espandibile |
| Baseline | bug individuato | bug confermato e corretto con una causa precisa (sezione 4.2) |
| Gerarchia UI | elenco di componenti | percorso schermata per schermata (sezione 5) |
| CSS | da progettare | progettato sui file reali del repository (sezione 6) |

---

## 1. Commissione percentuale configurabile

### 1.1 Stato attuale (verificato nel codice)

Il 25% oggi vive in **tre posti**:

| Dove | Cosa fa | Legge da |
|---|---|---|
| `config/platform.php` riga 9 | default `commission_rate` = `PLATFORM_COMMISSION_RATE` (0,25) | env |
| `App\Platform\FeeSchedule::fromDatabase()` | passa il valore come `legacyRate` | `config('platform.commission_rate')` |
| `App\Analytics\OrderMetrics::commissionRate()` | **ricavo stimato delle dashboard** nel modello legacy: `completed value × rate` | `config(...)` direttamente |
| `resources/views/platform/tables.blade.php` riga 16 | mostra «25%» | `config(...)` direttamente |
| `App\Analytics\GeoStats` (riga 59), `charts.blade.php` (riga 15) | passano `commission_rate` di `OrderMetrics` alla vista | `OrderMetrics` |
| `App\Platform\FeeSimulator::legacySchedule()` | baseline storica e `historic_commission` dell'Advisor | `config(...)` direttamente |

**Problema:** il pannello fee scrive in `platform_fee_settings`, ma le dashboard leggono il 25% dalla config. Con il modello legacy, una percentuale salvata dal recruiter non cambierebbe i numeri delle dashboard. Oggi è un difetto latente; con la percentuale configurabile diventerebbe un'incoerenza visibile.

**Tabelle:** `platform_fee_settings` ha `id`, `model` (default `legacy`), `max_effective_rate` (decimal 5,4, nullable), `min_margin_per_order` (decimal 8,2, nullable), `updated_by`, `timestamps`. Non ha una colonna per la percentuale. Creata da `2026_12_18_990000_create_platform_fee_tables`.

**Seeder:** `PlatformFeeSeeder` crea la riga con `model = legacy` e le fasce di esempio, inattive.

**Audit:** costanti in `App\AuditLog` (`FEE_*`), valori stringa.

**Copia tra database:** `App\Database\Copier::FEE_TABLES` copia le due tabelle fee con protezione (`--overwrite-fees`).

**Agente:** le viste `admin_fee_settings` e `admin_fee_tiers` sono definite in `app/Agent/Schema/Manifest.php` (righe 240–242). La vista `admin_fee_settings` elenca le colonne in `tests/fixtures/agent-views.json` (riga 348). `SchemaBuilder` costruisce le viste da Manifest. La migrazione `2026_12_21_010000_rebuild_agent_schema_for_platform_fees` ricostruisce le viste solo se mancano.

**Statistiche mensili:** `stats_monthly` (`App\Demo\MonthlyStats`) non contiene colonne di fee. Il ricavo viene calcolato a partire dal valore degli ordini, quindi una percentuale nuova non richiede di riscrivere lo storico congelato.

### 1.2 Decisione: come rappresentare il modello percentuale

**Opzione A (raccomandata): riusare la chiave `legacy` e aggiungere la colonna `commission_rate`.**
- Colonna nuova, nullable, decimal(5,4), frazione come le altre (0,15 = 15%).
- `NULL` = usa `config('platform.commission_rate')`. **Ogni database esistente continua a produrre gli stessi numeri.**
- La chiave `legacy` resta nel database, nel codice e nei test. Cambia solo il nome mostrato: «Commissione percentuale».
- Costo: basso. Nessun `UPDATE` di dati, nessun cambio alle viste agente oltre alla colonna nuova, nessun rinomina nei 20+ riferimenti a `legacy`.

**Opzione B: rinominare `legacy` in `percent` con una migrazione dei dati.**
- Più pulita a lungo termine, ma tocca `PlatformFeeSetting::LEGACY`, il Manifest, le fixture, i test, le stringhe nelle 5 lingue, `FeeView`, `FeeSchedule::label()` e i dati di ogni database già installato.
- Non la raccomando per questa fase. Resta possibile in seguito come pulizia separata.

**Decisione richiesta (I1):** confermare l'opzione A.

### 1.3 Un'unica fonte del tasso

Il tasso viene letto **solo** da `FeeSchedule`:

- `FeeSchedule::fromDatabase()` legge `PlatformFeeSetting::commission_rate`, con fallback a `config` se `NULL`.
- `FeeSchedule::legacyRate()` resta il nome del metodo (è usato da `FeeView`, `FeeAdvisor`, la bacheca). Va documentato che è il tasso percentuale, non un «legacy».
- `OrderMetrics::commissionRate()` **non legge più la config**: chiama `FeeSchedule::load()->legacyRate()`. Così dashboard, grafici, tabelle e mappa usano lo stesso numero.
- `tables.blade.php` riga 16: stesso cambio.
- `FeeSimulator::legacySchedule()`: deve usare la percentuale **salvata**, non la config. Oggi è la baseline storica dell'Advisor (`historic_commission`).
- La `version()` di `FeeSchedule` già include `legacyRate`: cambiare la percentuale cambia la chiave di cache di `Period::cacheKey()`, quindi le dashboard non restano con valori vecchi.

**Compatibilità dei test:** `OrderMetricsTest` imposta `config(['platform.commission_rate' => 0.15])` e si aspetta il 15%. Con la regola «NULL = config» continua a passare. `FeeCompletenessTest` e `FeeRevenueTest` usano 0,25 e restano validi.

### 1.4 Applicazione nei calcoli

Il modello percentuale è una frazione del valore degli ordini, quindi per la somma degli ordini è lineare: `commissione = tasso × valore`. Questo significa che il calcolo per ordine e quello per ristorante-mese danno lo stesso risultato, a parte l'arrotondamento.

**Nodo aperto: il tetto (cap).** Oggi `FeeSchedule::capped()` ignora il tetto nel modello legacy, e `FeeView` mostra «il tetto non si applica». Con una percentuale configurabile il recruiter imposterebbe un tetto che viene ignorato: è il tipo di effetto che non deve essere nascosto.

**Opzione raccomandata (I2): il tetto si applica anche alla percentuale.**
- Il calcolo passa per `FeeRevenue::restaurantMonths()` (ristorante-mese), invece di `OrderMetrics` diretto. `FeeRevenue::active()` diventa vera anche per il percentuale quando c'è un tetto.
- Effetto collaterale da accettare: arrotondamento al centesimo per ristorante-mese invece che per somma grezza. La differenza è sotto 0,01 € per riga, già coperta dalle tolleranze dei test.
- Se il tetto è vuoto, il percentuale continua a usare la somma diretta di `OrderMetrics`, come oggi: nessun cambio di numeri.

### 1.5 Persistenza

| Elemento | Modifica |
|---|---|
| Migrazione nuova (non modificare quelle esistenti) | `platform_fee_settings.commission_rate` decimal(5,4) nullable |
| `App\PlatformFeeSetting` | aggiungere `commission_rate` a `#[Fillable]` e il cast `float` |
| Validazione | 0,0001 ≤ rate ≤ 1 lato server (in percentuale: 0,01–100). Avviso non bloccante sopra il 30% |
| `PlatformFeeSeeder` | nessun cambio: la riga nuova nasce con `NULL` |
| `Copier::FEE_TABLES` | nessun cambio di lista; verificare che la copia includa la colonna nuova (test `FeeCopyProtectionTest`) |
| Deploy | migrazione additiva e nullable: sicura. Le migrazioni girano solo in `deploy.yml` |

### 1.6 Agente AI: modifiche necessarie

Il prompt dell'agente (`PromptBuilder`, riga 85) e la descrizione di `simulate_fees` citano «flat commission» e «legacy». Vanno aggiornati solo per il testo.

| Elemento | Modifica | Motivazione |
|---|---|---|
| `Manifest.php` riga 242 (`admin_fee_settings`) | aggiungere la colonna `commission_rate` nella lista e aggiornare la descrizione di `legacy` | la vista è il perimetro dell'agente: la colonna nuova deve comparire |
| Migrazione nuova | chiamare `SchemaBuilder::apply()` (idempotente), come fa la migrazione `2026_12_21` | ricostruisce le viste con la colonna nuova |
| `tests/fixtures/agent-views.json` | rigenerare con `AGENT_UPDATE_FIXTURES=1` | il test di parità fallisce se la vista cambia senza fixture |
| `FeeAdvisor::grid()` | **verificare**: oggi esplora tariffe fisse, progressive e combinate. Il modello percentuale **non è un candidato**; compare solo come `historic_commission` | il requisito «confrontare tutti e quattro i modelli» richiede candidati percentuali (tassi a scelta, es. 5–30%) |
| `SimulateFeesTool` e `PromptBuilder` | aggiornare l'elenco dei modelli («fixed, flat, progressive, combined, cap» → «percentage, fixed, progressive, combined, cap») | coerenza con la UI. Nessuna logica nuova |
| `FeeAdvisor::run` | la baseline resta la configurazione salvata (`FeeSchedule::load()`) | invariato |

**Motivazione tecnica delle modifiche all'agente:** sono le uniche richieste dalla nuova configurabilità. Nessuno strumento cambia firma.

### 1.7 Bacheca ristoratore

`admin/stats/partials/fees.blade.php` oggi mostra «Commissione piatta … %» con `FeeView::legacyRate`. Con la nuova colonna, mostra la percentuale **salvata** in una frase: «La piattaforma trattiene il 15% del valore di ogni ordine completato» (più il tetto, se applicato). Nessuna logica nuova: stesso `FeeView`.

---

## 2. Fasce: interfaccia che mostra il risultato economico

### 2.1 Forma della fascia

Ogni fascia è una frase con il suo risultato, senza campi tecnici:

> **Da 0 € a 20 €** → **2 €** di tariffa
> **Da 20 € a 50 €** → **4 €** di tariffa
> **Oltre 50 €** → **5 €** di tariffa

Regole:
- **«Da»** della fascia *n* = **«Fino a»** della fascia *n−1*. Non è editabile. La prima parte sempre da 0 € (fisso).
- **«Fino a»** è l'unico limite editabile. Vuoto o assente = «Oltre» (solo ultima fascia).
- Il confine è scritto in parole: «fino a meno di 20 €» (semantica `[da, a)`: 20 € paga la fascia successiva). Sotto la lista, una riga fissa: «Un ordine di 20 € paga la fascia “Da 20 €”».
- **Valore** della tariffa: campo numerico in euro. Nessuna unità tecnica visibile.

### 2.2 Operazioni

| Azione | Effetto sulla UI (solo presentazione) |
|---|---|
| Modificare «Fino a» di una fascia centrale | la fascia successiva cambia il suo «Da» automaticamente |
| Aggiungere una fascia | in fondo: l'ultima fascia «Oltre» diventa «Da X a [limite]» e si crea una nuova «Oltre» con lo stesso valore; il recruiter imposta il limite e il valore |
| Aggiungere in mezzo («Inserisci sotto») | la fascia viene divisa: si chiede il nuovo «Fino a» della fascia scelta; la nuova fascia eredita il valore della precedente |
| Eliminare una fascia centrale | la fascia precedente assorbe il limite di quella eliminata (`prev.to = removed.to`) |
| Eliminare l'ultima | la fascia precedente diventa «Oltre» |
| Primo limite | non esiste: la prima fascia parte da 0 € |

Le operazioni sono **funzioni pure** in `resources/js/utils/feeBrackets.js`, con test Vitest. Non contengono validazione matematica: quella resta sul server.

### 2.3 Progressiva

Stessa struttura, con la formulazione che chiarisce la base di calcolo:

> **Sul fatturato mensile da 0 € a 3.000 €** → **15%**
> **Sul fatturato mensile da 3.000 € a 8.000 €** → **20%**
> **Oltre 8.000 € del mese** → **25%**

Sotto la lista: «La percentuale si applica alla parte di fatturato del mese che cade in ciascuna fascia, non al singolo ordine.» Il ristoratore vede la stessa frase nella sua bacheca.

### 2.4 Validazione e server

- `FeeConfigValidator` resta l'unico validatore: codici, regole, semantica `[da, a)`, ordinamento per «Da». Nessun cambio ai codici (li usano agente e test).
- La UI invia l'intero set già ordinato e con «Da» calcolati. Il server ricontrolla tutto.
- Il messaggio d'errore usa la **stessa numerazione** che vede l'utente (sezione 3.4; corregge il bug della riga).

---

## 3. Salvataggio: uno solo, atomico

### 3.1 Valutazione

**Un salvataggio unico è opportuno.** Motivi:
- La regola di attivazione (`assertInUseIsValid`) dipende da modello, fasce **e** tetto insieme: salvare in due passi può creare stati che non valgono per nessuna regola (es. modello «progressivo» attivo, fasce progressive salvate, tetto salvato in un secondo momento).
- Un utente non deve capire cosa è salvato e cosa no: una sola azione, un solo esito.
- Il sistema è una demo: niente storico, niente snapshot. La transazione unica basta.

**Non è necessario rimuovere gli endpoint esistenti.** Il nuovo endpoint riusa la stessa logica privata.

### 3.2 Endpoint

`PUT /platform/fees/configuration` (nuovo, dentro il gruppo `platform.fees`, `throttle:30,1`):

```
{
  model: "percent" | "fixed" | "progressive" | "combined"   (legacy = percent in UI)
  commission_rate: number | null            // frazione 0,0001–1 (UI: percentuale)
  fixed: [ {from_amount, to_amount, value}, … ] | null
  progressive: [ … ] | null
  max_effective_rate: number | null         // tetto, frazione
  min_margin_per_order: number | null
}
```

Logica, in una sola transazione:
1. valida ogni parte con le stesse regole già esistenti (`validatedSet`, `tierAttributes`, `constraintErrors`);
2. sostituisce i due set e aggiorna la riga di `platform_fee_settings` (modello, tasso, tetto, margine);
3. chiama `assertInUseIsValid` sulla configurazione **completa**;
4. se qualunque parte non è valida, **rollback totale** e risposta con errori per campo (chiavi `fixed.2.from_amount`, `commission_rate`, `max_effective_rate`…);
5. a successo: `FeeSchedule::forget()` e **un solo** record di audit (`fee.configuration_saved`, nuova costante in `AuditLog`) con il prima e il dopo;
6. risposta: redirect con messaggio «Configurazione salvata», come gli altri.

Gli endpoint `model`, `constraints`, `{kind}/set`, `{kind}` (singola fascia) restano invariati e testati; la UI nuova non li usa più. Vanno decisi con I5.

### 3.3 Bozza nel browser

- La bozza vive in memoria nella pagina (stato JS). **Non** in `localStorage` e **non** sul server (niente storico, niente snapshot).
- Snapshot della configurazione salvata inserito nella pagina come JSON (`#feeSaved`). «Modifiche non salvate» = confronto fra bozza e snapshot, su tutti i campi (modello, tasso, fasce, tetto, margine).
- «Annulla modifiche» ripristina lo snapshot.
- Cambiare modello **non scarta** le altre bozze: restano nella bozza finché non si salva o annulla.
- Uscita dalla pagina con modifiche: `beforeunload` del browser.

### 3.4 Errori nel salvataggio

- Il server risponde con errori per campo. Il JS li mostra sotto il campo corrispondente e scrive in testa alla sezione: «Non salvato: 2 errori, vedi sotto».
- La numerazione delle righe è quella **ordinata** (la stessa che vede l'utente dopo il riordino automatico).

---

## 4. Anteprima: manuale e read-only

### 4.1 Comportamento

- Nessun aggiornamento automatico. Il pulsante **«Simula questa configurazione»** è l'unico modo per eseguire il confronto.
- Il pulsante invia la **bozza completa** (modello, tasso, fasce, tetto, margine) a `POST /platform/fees/preview`. Nulla viene scritto.
- Se la bozza è invalida: la risposta contiene gli errori e **nessuna** simulazione (come oggi).
- Se la bozza è valida: il risultato sostituisce il blocco di anteprima. Un pulsante «Nascondi» lo chiude; modificare la bozza **non** lo aggiorna e mostra una riga «La simulazione è relativa alla bozza precedente».

### 4.2 Bug baseline: causa verificata e correzione

**Causa (nel codice):** `FeeController::preview()` costruisce `new FeeSimulator(dataset, $saved->minMarginPerOrder, $cap)` con il **tetto proposto**. In `FeeSimulator`, `evaluate()` calcola `$cap = $this->cap ?? $s->maxEffectiveRate`: il simulatore usa il tetto del costruttore anche per la baseline. Stesso problema per il margine: `constraints()` usa `$this->minMargin` per entrambe le valutazioni.

**Effetto:** se il recruiter cambia il tetto senza salvarlo, la colonna «Configurazione salvata» cambia. Il confronto non è più fra salvato e proposta.

**Correzione:**
- Il simulatore non riceve tetto e margine dal chiamante per le valutazioni di `compare()`. Ogni `FeeSchedule` porta il **proprio** tetto e margine (`maxEffectiveRate`, `minMarginPerOrder`), che già esistono nel value object.
- `evaluate($s)` legge `$s->maxEffectiveRate` e `$s->minMarginPerOrder`.
- La baseline è sempre `FeeSchedule::load()` (configurazione salvata). La proposta è un `FeeSchedule` costruito dalla bozza.
- `FeeAdvisor::run()` continua a passare i parametri espliciti (`max_effective_rate`, `min_margin_per_order`) come oggi: è il suo contratto, non si cambia.

**Test di regressione obbligatori:**
1. proposta con tetto diverso → `baseline.fees` uguale a quello con la sola configurazione salvata;
2. proposta con margine diverso → `baseline` invariato;
3. nessuna modifica → `candidate` uguale a `baseline`;
4. `FeeAdvisorTest` invariato.

### 4.3 Contenuto: cosa dice l'anteprima

Il risultato è un blocco leggibile, generato dal server (`FeePreviewSummary`, nuovo presenter che **non fa calcoli**: legge l'output di `evaluate()` e `compare()`):

> **Con la configurazione attuale** la piattaforma avrebbe trattenuto **€ 12.480** sul periodo (ultimi 12 mesi).
> **Con la proposta** trattiene **€ 13.910**: **+€ 1.430 (+11,5%)**.
> **Ristoranti che pagherebbero di più: 18. Di meno: 7.**
> Effetti rilevanti: 2 ristoranti superano il tetto del 20% in alcuni mesi; 3 ristoranti dipendono per più di metà dai cambi del tetto.

Sotto, con «Dettagli tecnici» espandibile (chiuso di default):
- aliquota effettiva prima e dopo;
- tabella dei ristoranti più pesanti (nome, prima, dopo, differenza);
- numero di mesi con tetto applicato e ricavo perso per il tetto;
- avvisi economici (deduplicati per codice, senza ripetere quelli già visibili);
- periodo usato, numero di ordini completati;
- disclosure fissa: «Simulazione sugli ordini completati del periodo. Stima, non un addebito né un pagamento.»

Ogni numero arriva da `evaluate()`: **nessuna nuova formula nel presenter né nel JS**.

### 4.4 Read-only

La simulazione non scrive: stesso endpoint `preview`, nessun `AuditLog`, nessun `forget()`. La natura di sola lettura resta verificata da un test che conta le righe di `platform_fee_*` e di `audit_logs` prima e dopo.

---

## 5. Percorso del recruiter: schermata per schermata

Posizione: sezione «Fee di piattaforma» sotto la mappa in `/platform/maps` (ancora `#fees`). Nessuna nuova pagina.

**Passo 1. Entra nella sezione.** Vede un titolo («Quanto trattiene la piattaforma»), una frase di stato e il **modello attivo** in evidenza.
> Attivo ora: **Commissione percentuale, 15% del valore di ogni ordine**

**Passo 2. Vede quattro card.** Ogni card ha un titolo, una frase d'esempio e un'indicazione «In uso» solo sulla card attiva. Nessun badge aggiuntivo.
- Commissione percentuale — «Una percentuale fissa del valore dell'ordine»
- Tariffa fissa — «Un importo per ordine, secondo la fascia del valore»
- Commissione progressiva — «Una percentuale del fatturato mensile, a fasce»
- Fissa + progressiva — «Entrambe, combinate»

**Passo 3. Seleziona una card.** Il radiogruppo si sposta sulla card; **scompaiono** le altre tre descrizioni e i loro editor. Compare solo l'editor del modello scelto.

**Passo 4a. Percentuale.** Un campo solo:
> Quanto vuoi trattenere da ogni ordine?
> [ 15 ] %
> Si applica al valore dell'ordine, senza fasce.

**Passo 4b. Fissa.** Elenco di fasce (sezione 2), ultima «Oltre». Bottone «Aggiungi fascia».

**Passo 4c. Progressiva.** Elenco di fasce sul fatturato mensile (sezione 2.3).

**Passo 4d. Combinata.** Due blocchi, in ordine: prima la tariffa fissa per ordine, poi la progressiva sul fatturato. Stessi editor dei passi 4b e 4c.

**Passo 5. Impostazioni avanzate.** Un elemento `<details>` chiuso, etichettato «Impostazioni avanzate». Contiene due campi: tetto («Non trattenere mai più del [ ] % del fatturato mensile di un ristorante», vuoto = nessun tetto) e margine minimo (spiegato come simulazione). Il tetto è visibile anche chiuso solo nel riepilogo di stato, in una riga.

**Passo 6. Simula.** Pulsante «Simula questa configurazione», sotto l'editor. Spiegazione accanto: «Confronta la bozza con la configurazione salvata. Non salva nulla.»

**Passo 7. Cosa cambierebbe.** Blocco di anteprima (sezione 4.3). Chiuso il dettaglio tecnico.

**Passo 8. Salva.** Barra in fondo alla sezione, visibile solo con bozza sporca:
> Hai modifiche non salvate.   [Annulla modifiche]   [**Salva configurazione**]

Il pulsante primario è uno solo (regola del design system).

**Passo 9. Esito.** Messaggio di conferma nel blocco in alto («Configurazione salvata alle 14:32. È ora in uso: commissione percentuale, 15%.»). La barra sparisce.

**Passo 10. Bacheca ristoratore.** Link «Vedi come la vede il ristoratore» nella sezione fee (apre `/admin/stats`, stesso account demo). La bacheca mostra le stesse frasi salvate (sezione 1.7 e 2.3).

### 5.1 Cosa compare e cosa scompare

| Momento | Visibile | Nascosto |
|---|---|---|
| Ingresso | titolo, modello attivo, 4 card, riepilogo di stato | editor, avanzate, anteprima, barra di salvataggio |
| Dopo la selezione di una card | editor di quel modello, pulsante Simula | editor degli altri modelli, descrizioni delle altre card |
| Con bozza sporca | barra «modifiche non salvate» | — |
| Dopo la simulazione | blocco «Cosa cambierebbe» | dettagli tecnici (chiusi) |

### 5.2 Stato attivo e modifiche

- **Attivo:** riga di stato in alto e badge «In uso» sulla card (un solo punto di verità: il modello applicato da `FeeView::applied`).
- **Modificato ma non salvato:** barra sticky in fondo alla sezione. La card selezionata mostra un puntino «modificato». Nessun altro badge.
- **Fallback** (modello salvato non valido): un solo banner nell'editor con la motivazione e un link alla riga da correggere. Sostituisce l'attuale avviso duplicato.

### 5.3 Errori

Tre livelli, sempre nello stesso ordine:
1. **Bloccanti per il salvataggio:** rosso, sotto il campo, con frase d'azione («Fascia 2: il limite «Fino a» deve essere maggiore di 20 €»).
2. **Avvisi economici:** giallo, non bloccanti, massimo tre, deduplicati per codice. Nella sezione, non in un secondo box.
3. **Nessun errore:** nessun messaggio.

Sparisce il box «Errori» generico e la lista duplicata del salvato e del proposto.

### 5.4 Semplicità visiva

- Una sola card selezionata per volta; un solo editor visibile.
- Un solo pulsante primario per schermata: «Salva configurazione». «Simula» è secondario.
- Nessuna tabella nella schermata principale. Le fasce sono righe di testo con campi inline.
- Badge: solo «In uso» sulla card attiva.
- Il dettaglio tecnico (tabelle, aliquote effettive, codici) è sempre dentro un elemento espandibile chiuso di default.

---

## 6. CSS e responsive (file reali)

### 6.1 Cause tecniche, da file

- `fees.blade.php`: tabelle da quattro colonne (`ui-table`) dentro `.ui-table-wrap` con `overflow-x: auto`. Le tabelle sono la causa principale dello scroll orizzontale nel contenitore.
- `platform.css` righe 424–475: `.plat-fee-grid` a due colonne da 900 px. Con due tabelle strette, i campi da `min-height: 52px` e `width: 100%` (`ui.css` riga 323) si schiacciano.
- `.plat-fee-model`: flex con la select a `width: auto`: a 375 px si spezza in modo imprevedibile.
- Classi usate senza regole: `plat-fee-section`, `plat-fee-set`, `plat-fee-table`, `plat-fee-preview`, `plat-fee-preview-bar`, `plat-fee-preview-list`, `plat-fee-demo`, `plat-fees--readonly`. Nessun punto di controllo del layout.
- `.plat-fee-dialog` definita e mai usata.
- `fees.js` riga 1 ha un commento obsoleto sui dialog.

### 6.2 Struttura proposta

- **Nessuna tabella nell'editor.** Ogni fascia è una riga a griglia (`.plat-fee-row`): frase e campi. Sotto 600 px: una colonna, campi a tutta larghezza, azioni sotto. Da 600 px: frase e campo «Fino a» / «Valore» sulla stessa riga. Breakpoint fissi del design system: 600, 900, 1200 px.
- **Tabella solo nell'anteprima** (dettagli tecnici), dentro `ui-table-wrap`. Niente scroll orizzontale della pagina: il contenitore assorbe la larghezza.
- **Card dei modelli:** griglia con colonne minime di 200 px (`auto-fit`), una colonna sotto 600 px.
- **Layout di pagina:** editor e anteprima in una colonna. Da 1200 px, anteprima affiancata (`minmax(0, 1fr) 340px`), come la mappa.
- **Barra di salvataggio:** in basso alla sezione; sotto 600 px diventa sticky in fondo allo schermo, con `transform` per l'ingresso (solo `transform`/`opacity`).
- **Pulsanti:** larghezza fissa in una riga flex con `flex-wrap`; niente larghezze in pixel che cambiano con il contenuto.
- **Input numerici:** `width: 100%` dentro una cella a larghezza minima definita (es. 8 rem), non dentro una tabella.

### 6.3 Regole del design system

Una classe per selettore, niente nesting né selettori discendenti, niente `!important`, colori e spazi da `tokens.css`, nessuna dipendenza nuova. Ogni classe `plat-fee-*` usata deve avere una regola. `.plat-fee-dialog` va rimossa. Non si modifica `ui.css` per un caso locale.

---

## 7. Agente AI e bacheca ristoratore: verifiche

### 7.1 Cosa resta invariato (verificato)

- L'agente non legge la UI. Legge `admin_fee_settings`, `admin_fee_tiers` e `simulate_fees` (`SimulateFeesTool` → `FeeAdvisor::run` → `FeeSchedule::load()`).
- Il calcolo resta sul server (`FeeSimulator`, `FeeAdvisor`). Il modello riporta solo le cifre (`PromptBuilder` riga 85: «Never calculate fees yourself»).
- La separazione fra calcolo matematico (codice) e interpretazione economica (agente) è preservata.
- `DataQuality`, `FeeStability` e la disclosure non cambiano.

### 7.2 Cosa cambia e perché

| Cambiamento | Motivo tecnico | Rischio |
|---|---|---|
| `admin_fee_settings` include `commission_rate` | la percentuale configurabile deve essere vista dall'agente come baseline | basso: viste ricostruite con `SchemaBuilder`, fixture rigenerate |
| `FeeAdvisor::grid()` include candidati percentuali | «confrontare tutti e quattro i modelli» | medio: più candidati aumentano il tempo di calcolo; il limite `max_grid` (200) va rispettato |
| Descrizioni di `simulate_fees` e prompt aggiornate | l'agente deve nominare la percentuale come modello | basso: solo testo; `AgentParityTest` non cambia |
| `historic_commission` | con la percentuale configurabile, la baseline «storica» non è più storica | decisione I4 |

### 7.3 Verifiche obbligatorie

- `php artisan test --filter=Fee` (tutti i test fee: Advisor, Revenue, Simulator, Editor, Completeness, Compatibility).
- `php artisan test --filter=Agent`, in particolare `AgentParityTest`, `AgentAnalyticsParityTest` e i test delle viste (`tests/fixtures/agent-views.json` rigenerate e confrontate a mano).
- Verifica manuale: con una percentuale diversa da 25%, una domanda all'agente sulle fee deve restituire la percentuale salvata come baseline, e il risultato di `simulate_fees` deve usare la stessa.
- Gruppo `pgsql` dei test agente (non transazionali): eseguire su PostgreSQL.

### 7.4 Bacheca ristoratore

- Nessuna logica nuova: `FeeView` (unico punto) fornisce al partial percentuale, fasce e tetto **salvati e applicati**.
- Frasi condivise con il pannello admin (partial comune).
- Test: stessa configurazione → stesse frasi in admin e in bacheca; con tasso `NULL` la bacheca mostra il default di config.

---

## 8. Fasi di implementazione

Le fasi sono divise per natura: **[BE-LOGICA]** logica di configurazione e calcolo, **[PERSIST]** persistenza e agente, **[UI]** solo presentazione, **[VERIFICA]** compatibilità.

### Fase 0 — Base [VERIFICA]
- Eseguire `php artisan test --filter=Fee` e `npm run test:js`.
- Registrare i numeri di riferimento: ricavi delle dashboard e fee per ristorante su un database seminato (profilo `test`).
- **Nessuna modifica.**

### Fase 1 — Correzione baseline [BE-LOGICA]
- `FeeSimulator`: ogni valutazione usa il tetto e il margine del proprio `FeeSchedule`.
- `FeeController::preview()`: baseline da `FeeSchedule::load()`, senza parametri della richiesta.
- Test di regressione di 4.2.
- **Dipendenze:** nessuna. **Rischio:** `FeeAdvisorTest` e `FeeRevenueTest` (passano i parametri espliciti).

### Fase 2 — Fonte unica del tasso, senza cambi di dato [BE-LOGICA]
- `OrderMetrics::commissionRate()` → `FeeSchedule::load()->legacyRate()`; `tables.blade.php`; `GeoStats`; `FeeSimulator::legacySchedule()` legge la percentuale salvata.
- Con `NULL` in colonna (ancora inesistente) la regola è «config»: nessun numero cambia.
- **Test:** `OrderMetricsTest` (config a 0,15), `FeeCompletenessTest`, confronto con la Fase 0.
- **Dipendenze:** Fase 1. **Rischio:** chiamate di `FeeSchedule::load()` fuori da una richiesta (comandi e job): `app()->bound` lo gestisce, da verificare con un comando di demo.

### Fase 3 — Persistenza della percentuale [PERSIST]
- Migrazione nuova: `platform_fee_settings.commission_rate` decimal(5,4) nullable.
- `PlatformFeeSetting`: `#[Fillable]` e cast.
- `FeeSchedule::fromDatabase()`: rate da colonna, fallback config.
- `Manifest.php` (colonna e descrizione), migrazione nuova che chiama `SchemaBuilder::apply()`, `agent-views.json` rigenerato con `AGENT_UPDATE_FIXTURES=1`.
- `FeeSchedule` in `FeeView`: fallback e avvisi usano la percentuale reale, non 25% scritto.
- **Test:** migrazione su database vuoto e su database con dati; `FeeCopyProtectionTest`; test agente; `FeeRefreshCompatibilityTest` (demo).
- **Dipendenze:** Fase 2. **Rischio:** deploy: migrazione additiva e nullable (sicura). Il `commission_rate` non deve mai entrare in `DemoRows` (configurazione, non dato demo).

### Fase 4 — Percentuale nel calcolo e tetto applicato [BE-LOGICA]
- `FeeSchedule::capped()` e `FeeRevenue::active()`: la percentuale con tetto passa per `FeeRevenue` (decisione I2).
- Dashboard: nessun cambio di formula; cambia solo il percorso di calcolo quando c'è un tetto.
- **Test:** `FeeRevenueTest`, `FeeAdvisorTest`, `StatsMonthlyTest` (congelare e potare non cambia i numeri), nuovo test tasso + tetto.
- **Dipendenze:** Fasi 2–3. **Rischio:** arrotondamento per ristorante-mese; test con tolleranza 0,01 per riga.

### Fase 5 — Salvataggio atomico [BE-LOGICA]
- `PUT /platform/fees/configuration`, `FeeController::saveConfiguration()`, costante `AuditLog::FEE_CONFIGURATION_SAVED`.
- Riuso delle validazioni esistenti; rollback totale.
- **Test:** salvataggio valido (una sola riga di audit); ogni errore in una parte lascia tutto invariato (conteggio righe e valori prima/dopo); errori con chiavi di campo corrette.
- **Dipendenze:** Fase 3. **Rischio:** due chiamate concorrenti: la transazione con `lockForUpdate` sulla riga di `platform_fee_settings` evita scritture miste.

### Fase 6 — Anteprima manuale e presenter [BE-LOGICA + UI]
- `POST preview` accetta la bozza completa (modello, tasso, fasce, tetto, margine); la risposta aggiunge `summary` (frasi e numeri dal presenter `FeePreviewSummary`) e mantiene i campi esistenti.
- **Test:** forma JSON; nessuna scrittura (conteggio righe); baseline invariata (Fase 1).
- **Dipendenze:** Fasi 1 e 5.

### Fase 7 — UI: modello, percentuale e stato [UI]
- Card dei modelli, editor condizionale, campo percentuale, bozza in memoria, snapshot JSON, barra di salvataggio, `beforeunload`.
- Rimozione della select e dei bottoni «Apply» e «Save» per set.
- **Test:** Vitest sulla bozza (sporca, annulla, cambio di card senza perdita delle altre bozze); feature sull'HTML (sezioni non pertinenti assenti).
- **Dipendenze:** Fasi 5–6. **Rischio:** la bozza deve restare coerente con lo snapshot dopo il salvataggio (ricaricamento di `#feeSaved`).

### Fase 8 — UI: fasce come frasi [UI]
- `utils/feeBrackets.js`: «Da» derivato, aggiungi in fondo, inserisci in mezzo, elimina con fusione, ultima «Oltre».
- Frasi con il risultato economico, senza calcoli nel JS (i valori vengono dalla bozza).
- **Test:** Vitest sulle operazioni (limiti, ordine, fusione, ultima fascia); Vitest che la frase non contiene aritmetica; feature sul salvataggio.
- **Dipendenze:** Fase 7.

### Fase 9 — UI: errori, anteprima e stato [UI]
- Errori per campo con numerazione ordinata; avvisi deduplicati; blocco «Cosa cambierebbe»; dettagli tecnici espandibili.
- **Test:** Vitest del rendering dei tre livelli; feature sull'HTML; test del read-only (Fase 6).
- **Dipendenze:** Fasi 6–8.

### Fase 10 — Bacheca ristoratore [UI + verifica]
- Partial condiviso con il pannello admin; frase della percentuale e del tetto.
- **Test:** stesse frasi admin/bacheca; default di config quando la colonna è `NULL`.
- **Dipendenze:** Fasi 3 e 4.

### Fase 11 — CSS responsive [UI]
- Struttura di 6.2; rimozione delle classi senza regole e di `.plat-fee-dialog`.
- **Verifica:** 375, 600, 900, 1200, 1440 px; nessuno scroll orizzontale della pagina (`scrollWidth <= clientWidth`); nessuna sovrapposizione; pulsanti nella stessa posizione fra uno stato e l'altro.
- **Dipendenze:** Fasi 7–9.

### Fase 12 — Verifica finale [VERIFICA]
- `php artisan test` (completa; su database grande con `php -d memory_limit=-1`), `php artisan test --group=time-travel` se toccato il cron, `npm run test:js`, `php artisan route:list`, `npm run build`.
- Test su PostgreSQL (`.claude/plans/pg.sh`) per le viste agente.
- Percorso manuale del recruiter (sezione 5) su un database demo, con le quattro configurazioni.
- Aggiornare `dev/mappa.html` (righe fee, endpoint) e `README.md` solo se cambia la struttura. Inserire il piano in `dev/mappa.html` come riga `F(...)` è una modifica da approvare, perché richiede di toccare la mappa.

**Grafico:** 0 → 1 → 2 → 3 → (4, 5) → 6 → 7 → 8 → 9 → 10 (dopo 3–4); 7–9 → 11 → 12.

**Ordine consigliato:** prima tutto il backend (Fasi 1–6), poi la UI (Fasi 7–11). Così la UI nuova si appoggia a endpoint e dati già testati, e la baseline corretta è disponibile prima dell'anteprima.

---

## 9. Classificazione delle modifiche

| Tipo | Elementi |
|---|---|
| **Solo UI** (Blade, JS, CSS, stringhe) | card dei modelli, editor condizionale, fasce come frasi, barra di salvataggio, anteprima espandibile, responsive, frasi della bacheca |
| **Logica di configurazione** | `FeeSchedule` (tasso da colonna), `FeeSimulator` (tetto e margine per schedule), `FeeController::preview` e `saveConfiguration`, `FeeRevenue::active` con tetto, `FeeAdvisor::grid` con candidati percentuali, `FeePreviewSummary` (presenter senza calcoli), `OrderMetrics::commissionRate` |
| **Persistenza** | migrazione nuova `commission_rate`; `PlatformFeeSetting` fillable e cast; `AuditLog` nuova costante; `Copier` verificato |
| **Verifiche di compatibilità** | agente (Manifest, fixture, parità, prompt), bacheca ristoratore (frasi condivise), dashboard (numeri invariati con `NULL`), cache (chiave con `version()`), demo (`FeeRefreshCompatibilityTest`, `DemoRows` invariato), deploy (migrazione additiva) |

---

## 10. Rischi principali

1. **Tre fonti del tasso, già oggi.** Se una sola resta sulla config, le dashboard mostrano un numero diverso dalla configurazione. Mitigazione: Fase 2 con test che confronta dashboard, tabella e bacheca.
2. **Tetto su percentuale (I2).** Se il tetto non si applica, il recruiter imposta un valore che viene ignorato. Se si applica, cambia il percorso di calcolo delle dashboard (arrotondamento per ristorante-mese).
3. **Viste agente.** Ogni colonna nuova richiede Manifest, `SchemaBuilder::apply()`, fixture rigenerate e test di parità. Dimenticare uno dei passi fa fallire i test o, peggio, lascia l'agente senza la colonna.
4. **Candidati percentuali nell'Advisor.** Più candidati significano più tempo di calcolo; `max_grid` va rispettato e il risultato deve restare deterministico.
5. **Salvataggio atomico.** Se un set viene rifiutato, tutto viene rifiutato: il recruiter deve capire subito quale parte correggere. Mitigazione: errori per campo con numerazione ordinata.
6. **Bozza solo in memoria.** Un ricaricamento perde le modifiche. Mitigazione: `beforeunload`. Scelta voluta (niente storico, niente `localStorage`): da confermare (I6).
7. **Anteprima e salvataggio divergenti.** Se la bozza cambia dopo la simulazione, il risultato non corrisponde più. Mitigazione: la simulazione è datata alla bozza e il blocco dice quando è stata eseguita.
8. **Cache.** La chiave di `Period::cacheKey()` include `version()`, che include il tasso: cambiare la percentuale invalida le chiavi. Va verificato che il tasso sia incluso nella `version()` anche con un modello fisso (oggi lo è, perché `version()` include sempre `legacyRate`).
9. **Demo.** La configurazione è fuori da `DemoRows` e dai job. Un comando di demo che riscrivesse `platform_fee_settings` cambierebbe i numeri mostrati: i test `FeeRefreshCompatibilityTest` e `DemoRowsTest` devono restare verdi.
10. **Fallback.** Oggi il fallback è «commissione piatta 25%». Con la percentuale configurabile diventa «commissione percentuale salvata»: il messaggio va aggiornato e non deve usare un numero scritto a mano.

---

## 11. Decisioni

### Già decise in questo piano (da confermare)

- **D1.** Il modello percentuale usa la chiave `legacy` internamente; la UI lo chiama «Commissione percentuale». Rinomina rimandata.
- **D2.** Tasso in colonna nuova `commission_rate`, `NULL` = default di config. Nessun cambio dei numeri finché non si modifica il valore.
- **D3.** Una sola fonte del tasso: `FeeSchedule`. `OrderMetrics`, tabelle e grafici la leggono da lì.
- **D4.** Salvataggio unico e atomico con un nuovo endpoint; gli endpoint esistenti restano.
- **D5.** Bozza solo in memoria della pagina, con `beforeunload`.
- **D6.** Anteprima solo su pulsante; la baseline è sempre la configurazione salvata.
- **D7.** Fasce: «Da» derivato; «Fino a» unico limite editabile; ultima fascia «Oltre».

### Richiedono la tua approvazione

- **I1. Opzione A o B** per il modello percentuale (chiave `legacy` con colonna nuova, oppure rinomina in `percent` con migrazione dei dati). Raccomando A.
- **I2. Il tetto si applica anche alla percentuale?** Raccomando **sì**: un tetto ignorato non deve restare nascosto. Costo: arrotondamento per ristorante-mese nelle dashboard quando il tetto è impostato.
- **I3. Cosa vede il ristoratore del margine minimo?** Raccomando **nulla**: è una simulazione dell'Advisor, non una regola per lui.
- **I4. La baseline «storica» dell'Advisor** (`historic_commission`): con la percentuale configurabile perde senso come «storica». Raccomando di sostituirla con «percentuale di riferimento» (la percentuale salvata, quando il modello salvato è un altro) oppure di rimuoverla.
- **I5. Endpoint vecchi** (`model`, `constraints`, `{kind}/set`, `{kind}` singola fascia): raccomando di **tenerli** come API di servizio, testati, non usati dalla UI.
- **I6. Bozza solo in memoria**, senza `localStorage`: raccomando sì. Se preferisce che la bozza sopravviva a un ricaricamento, serve un'ulteriore decisione (storage del browser o bozza sul server, che introdurrebbe uno stato fuori dalla configurazione).
- **I7. Candidati percentuali nell'Advisor** (tassi proposti 5%, 10%, 15%, 20%, 25%, 30%): li aggiungo alla griglia? Raccomando **sì**, perché il requisito chiede il confronto dei quattro modelli.
- **I8. Soglia di avviso per la percentuale** (oggi proposta: sopra il 30%). Confermare il valore.
- **I9. Frase d'esempio nel campo percentuale.** «Su un ordine di 30 € trattiene 4,50 €» richiede una moltiplicazione: per non duplicare calcoli, la frase d'esempio compare solo nell'anteprima (dal server), non mentre si digita. Confermare.

---

## 12. Cosa non viene toccato

- Le formule di `FeeSimulator`, `FeeAdvisor`, `FeeRevenue` e `FeeSchedule` (salvo la lettura del tasso da colonna e i due punti della Fase 1 e 4).
- Il validatore `FeeConfigValidator` e i codici dei suoi errori.
- Le tabelle `platform_fee_tiers` e la semantica `[da, a)`.
- Gli strumenti dell'agente: firma, nome e parametri di `simulate_fees` restano uguali.
- Le migrazioni esistenti.
- I dati demo e i job (`foodsy:demo:*`, `foodsy:cron`).
- La mappa `dev/mappa.html` (solo a valle di approvazione).
- Lo storico in `stats_monthly`.
