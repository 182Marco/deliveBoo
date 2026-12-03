# Piano orari notturni e sezione «Aperti adesso» — file di avanzamento

> File solo di sviluppo. **Per riprendere il lavoro con contesto azzerato** (contesto pieno, blackout, token finiti): leggere **Regole**, poi **Stato / punto di ripresa**, poi il primo passaggio non ✅ in **Passaggi operativi**.
> Legenda: ✅ fatto e verificato · 🔄 in corso · ⬜ da fare · ⚠️ problema/decisione.
> Regola operativa: uno step non è ✅ finché il suo controllo non è stato eseguito. Questo file si aggiorna **dopo ogni step** (stato, modifiche, verifiche, problemi, punto di ripresa).

## Stato / punto di ripresa
- ⚠️ **2026-11-28: la sezione «Open now» della home è stata rimossa su richiesta dell'utente** (con `?open=now`, `Home.utils.js`, props di `TopRated`, `openNow.spec.js`, `OpenNowTest.php` → `OpeningScheduleTest.php`). Restano dati notturni, scope `Restaurant::openAt` e test di copertura. Il sito ora usa gli orari per l'etichetta «Closed» e la partenza dell'ordine: `.claude/plans/PIANO_PARTENZA_ORDINI.md`. Le parti sotto su «Aperti adesso» sono storiche.
- **Ultimo aggiornamento**: 2026-11-25 — **lavoro completato** (v1 dati + v2 sezione «Aperti adesso»): tutti gli step ✅ tranne 5.5 (commit, solo se richiesto).
- **Fatto**: dati e seed (v1), test di copertura ≥ 4%, `Restaurant::openAt` + `?open=now`, `TopRated` con props, «Open now» in cima alla home, test PHP/JS, verifica visiva, documentazione.
- **Prossimo step**: nessuno. Se si riprende: eventuale commit (5.5) su richiesta; possibili sviluppi futuri (non richiesti): orario di chiusura sulle card di «Open now», rivalutare la sezione se la pagina resta aperta a cavallo della soglia.
- Modifiche **non committate** sul branch `feat/saved` (commit solo se richiesto).

## Contesto
Il sito non filtra i ristoranti per orario. Misura iniziale su `opening_hours` del DB di sviluppo (261 locali, 2026-11-25, prima di questo lavoro):
- 0 locali aperti tra 01:00 e 06:59;
- circa 30 (12%) aperti tra 07:00 e 10:59;
- circa 37 aperti dopo le 23:00.

Locali aperti a metà di ogni ora (lunedì; giovedì uguale ±3):
`00:35 · 01–06: 0 · 07–10: 31 · 11: 133 · 12–13: 234 · 14–18: 137 · 19–21: 212 · 22: 182 · 23: 39`.
Segmenti: budget 93, ethnic 54, street_food 29, fast_food 14, traditional 32, premium 15, trattoria 12, starred 9, fine_dining 3.

Obiettivo: catalogo credibile e coperto a ogni ora, notte compresa, e valorizzare i locali effettivamente aperti nelle fasce in cui il catalogo è ridotto, con una **sezione dinamica «Aperti adesso»** subito sotto l'header della home, visibile solo nelle fasce poco coperte, che **riusa il componente di raccolta ristoranti già presente in basso nella home** (reso flessibile con props).

## Regole vincolanti (dall'utente)
1. Modifiche solo ai dati e alla UI necessaria.
2. **Niente** filtro «Aperto ora» nell'header, niente badge, niente logica di filtraggio globale del catalogo.
3. **Niente** API o controller nuovi, niente query globali nuove, niente tabelle/colonne o architettura nuova. Riusare dati e meccanismi già disponibili.
4. Nessuna logica specifica per Federico Romiti o altri proprietari (regola generale per qualsiasi ristoratore e numero di locali).
5. Nessuna regressione su statistiche e backoffice.
6. Test aggiornati; `DatabaseSeederTest`, `DemoOwnerHistorySeederTest` e tutti i preesistenti verdi.
7. `migrate:fresh --seed` del DB di sviluppo **autorizzato** a fine lavoro (con `php -d memory_limit=1G`, vedi Problemi).
8. Riuso **obbligatorio** del componente esistente: nessun secondo componente sostanzialmente identico; la sezione originale in basso resta identica nell'aspetto e nel funzionamento.
9. Fasce di visibilità non arbitrarie: derivate dalla copertura reale di `opening_hours`, con soglia chiara, documentata, deterministica e verificabile.
10. Questo file aggiornato dopo ogni passaggio; un imprevisto si scrive qui **prima** di cambiare strada.

## Design

### 1. Copertura notturna dei dati — `database/seeders/Support/CatalogPlan.php`
Assegnazione globale e deterministica dei locali notturni (`assignNight()`), dopo aver pianificato tutti i locali, solo con dati già disponibili.
- Candidati: formati casual (`fast_food`, `budget`, `street_food`), cucina diversa da `bakery`, `pastry`, `brunch`, `gelato`.
- Ordinamento: chiave stabile (crc32 del nome) dentro ogni città; città intercalate in proporzione ai loro candidati (le città grandi ne ricevono di più); nessuna dipendenza dall'owner.
- Quote (costanti nominate e commentate): `NIGHT_OVERNIGHT_SHARE` (min 1) e `NIGHT_LATE_SHARE` sui candidati successivi (min 1). Il piano chiedeva ~12% / ~20%: ⚠️ alzate a **18% / 25%** (vedi Decisioni).
- Tipologie: `overnight` = servizio unico 11:00–07:00 tutti i giorni; `late` = 11:00–02:00 o 11:00–03:00, scelto con `Rng("night:{name}")`.
- Obiettivo: ≥ ~6% dei locali aperti tra 03:00 e 07:00, ≥ ~15% tra 23:00 e 02:00.

### 2. Applicazione — `database/seeders/CatalogRestaurantsSeeder.php`
`hours()` legge `$r['night'] ?? null`; se presente sostituisce il servizio casual con gli orari notturni. I locali senza `night` (anche quelli di `LegacyRestaurantDetailsSeeder`) restano identici e la sequenza dell'Rng `hours:…` non cambia. Verifica prima/dopo su campione.

### 3. Correzione weekday — `database/seeders/DemoOwnerHistorySeeder.php`
`opening_hours.weekday` è 0 = lunedì, `gmdate('w')` è 0 = domenica: gli ordini demo leggevano gli orari del giorno sbagliato. Fix: `(int) gmdate('N', $ts) - 1` (helper `hoursDay()`), commenti aggiornati; `WEEKDAYS` (pesi) resta indicizzato da domenica con commento corretto. `DemoOwnerHistorySeederTest` usa `dayOfWeekIso - 1`. Nessun ordine notturno introdotto: le finestre di generazione `11:30–22:15` restano invariate (decisione documentata).

### 4. Sezione dinamica «Aperti adesso» nella home
- Posizione: subito sotto l'header della home.
- Visibile **solo** nelle fasce poco coperte (mai a pranzo, cena o nelle fasce normali), mostra **solo** ristoranti realmente aperti adesso secondo i loro `opening_hours` (servizio del giorno + coda dopo mezzanotte del giorno precedente, `closes_at <= opens_at`).
- Titolo «Aperti adesso» (chiave in `strings.json`, 5 lingue) con eventuale sottotitolo coerente con il design.
- Nessun locale aperto → nessuna sezione.
- **Componente**: quello già usato in basso nella home per una raccolta di ristoranti (da individuare allo step 3.1), reso flessibile con props esplicite (titolo/sottotitolo, lista, numero di elementi, eventuali varianti di presentazione e differenze di navigazione/azioni). Default delle props = comportamento attuale, così la sezione originale non cambia.
- **Fasce**: soglia documentata sulla copertura reale; regola deterministica, semplice e verificabile (funzione pura in un `*.utils.js`, testata con Vitest). Ora valutata nel fuso di Zurigo (gli orari dei locali sono ora locale; `config/app.php` è in UTC).
- **Dati**: niente API/controller nuovi né query globali. Riusare ciò che il front già riceve; se gli orari non arrivano già al front, si valuta il minimo indispensabile su una risposta **esistente** e lo si scrive qui come ⚠️ prima di farlo.

### 5. Test
- `tests/Feature/Seeders/OpeningHoursCoverageTest.php` (DB seminato, profilo test): per ogni giorno 0–6 e ogni mezz'ora, contando servizio del giorno + coda del giorno precedente: ≥ 1 locale aperto **e** ≥ 4% dei locali.
- Test unitario su `CatalogPlan::restaurants()`: almeno un `overnight`, almeno un `late`, assegnazione indipendente dall'owner.
- Test della logica «Aperti adesso» (Vitest): visibile nelle fasce poco coperte, assente nelle fasce coperte, solo locali aperti, mezzanotte gestita, niente sezione senza risultati.

## Passaggi operativi

### 0. Preparazione
- ✅ 0.1 Creato questo file (v1), poi riscritto integralmente con il piano v2 (2026-11-25).
- ✅ 0.2 Contesto, regole, design e misura iniziale riportati.
- ✅ 0.3 Memoria `night-hours-plan.md` + riga in `MEMORY.md` (da aggiornare in 5.4 con la sezione UI).

### 1. Dati e seed
- ✅ 1.1 `CatalogPlan::assignNight()` (costanti `NIGHT_*`, chiamata in fondo a `owners()`).
- ✅ 1.2 Conteggi (script PHP nel container): full 245 locali pianificati → 18 overnight in 11 città (Zürich 6), 25 late, 13 proprietari diversi; test 5 locali → 1 overnight, 1 late.
- ✅ 1.3 `hours()`: `overnight` = 11:00–07:00, `late` = 11:00–02:00/03:00 (`Rng("night:{name}")`), tutti i giorni.
- ✅ 1.4 Invarianza: sul DB dev ancora vecchio, 202 locali pianificati senza `night` con orari identici a quelli salvati, 0 cambiati; 43 notturni.
- ✅ 1.5 `DemoOwnerHistorySeeder::hoursDay()` (ISO − 1) in `orderMinute` e `dayWeight`; test con `dayOfWeekIso - 1`. `DemoOwnerHistorySeederTest` 5/5 verde.

### 2. Test e copertura
- ✅ 2.1 `OpeningHoursCoverageTest` creato (3 test: ogni mezz'ora ≥ 1 aperto; piano full ≥ 5% overnight e ≥ 1/7 notturni, > 5 proprietari e > 5 città, solo casual; overnight aperti alle 04:00 e late alle 01:30 ogni giorno).
- ✅ 2.1b Aggiunti: «≥ 4% dei locali aperti in ogni mezz'ora» (stesso test della copertura) e `testThePlanHasBothNightKindsAndIgnoresTheOwners` (≥ 1 overnight e ≥ 1 late nel piano; `assignNight` via reflection su tutti i locali messi sotto **un solo** proprietario e in ordine inverso → stessa assegnazione per nome). `--filter=OpeningHoursCoverageTest`: 4 verdi, 1121 asserzioni.
- ✅ 2.2 `tests/js/openNow.spec.js` (8): soglia (18/261 e 68/261 visibile; 229, 118 e esattamente 30% nascosta; vuoto/risposta strana → niente), `TopRated` senza props identico (carica, `#top-rated`, badge 01–03, «Guest favourites») e con props (lista, limite, testi, niente badge, nessuna chiamata), `Home` (sezione prima del hero, «Guest favourites» intatto sotto; assente con copertura alta, senza risultati o con errore). La mezzanotte è decisa dal server: coperta da `OpenNowTest` (PHP).
- ✅ 2.3 `php artisan test`: 380 verdi (63 667 asserzioni), nessuna regressione.

### 3. Interfaccia home
- ✅ 3.1 Home = `Jumbotron` (hero) · `Content` (rail cucine) · **`TopRated`** (banda verde «Guest favourites», rail di card ristorante con foto, numero, città, stelle, cuore) · `#explore` (`TypeSelection` + `RestByTypes`: griglia legata allo store, stati vuoti e paginazione) · invito partner. Scelto **`TopRated`**: è la raccolta di ristoranti con titolo/eyebrow e rail, adatta a una lista breve; `RestByTypes` è legato a filtri e paginazione dello store.
- ✅ 3.2 `TopRated` non aveva props: carica da sé `fetchTopRated()` → `GET /api/restaurantsTopRated` (`Api\RestaurantController@restTopRated`, primi 12 per `rating_score`), testi fissi `top.eyebrow`/`nav.favourites`, numero in classifica `rankLabel`. ⚠️ **Nessun orario arriva al front** (nessuna risposta API espone `opening_hours`). Misura sui 12 top: aperti 1 su 12 tra 03:00 e 06:59, **0 su 12 tra 07:00 e 10:59**, 3–4 tra 00:00 e 02:59. Filtrare lato client i soli top 12 lascerebbe la sezione quasi sempre vuota proprio nelle fasce in cui deve comparire. ⚠️ La regola «niente API/controller/query nuove» è in conflitto con «mostra i locali realmente aperti»: decisione dell'utente: parametro `?open=now` sull'API esistente (vedi Decisioni).
- ✅ 3.2b `Restaurant::TIMEZONE = 'Europe/Zurich'` + scope `openAt(CarbonInterface)` (servizio del giorno ISO − 1 già iniziato e non chiuso, oppure coda dopo mezzanotte del giorno prima; apertura inclusa, chiusura esclusa; confronti su `H:i:s`, validi con `TIME` MySQL e testo SQLite). `restTopRated(Request)` con `?open=now` → `openNow()` privato: `{ restaurants (max 12, rating_score desc, non votati in fondo, con average/count), open, total }`; senza parametro identico. Test `tests/Feature/Api/OpenNowTest.php` (4: servizi e mezzanotte con orari costruiti, fuso Zurigo vs UTC, endpoint solo aperti + conteggi + ordine, risposta senza parametro invariata): con `PublicApiTest` 23 verdi. Su MySQL dev: 04:00 → 18, 09:00 → 31, 12:30 → 229, 23:45 → 68 (uguale alla misura 4.2); `curl ?open=now` alle 03:19 di Zurigo → `open 18, total 261`.
- ✅ 3.3 `TopRated` con props: `sectionId` (default `top-rated`; titolo `${sectionId}-title`, prima era `top-title`, mai referenziato altrove), `restaurants` (default `null` = carica da sé «Guest favourites»; con una lista non chiama l'API), `limit` (12), `eyebrow`/`title` (vuoti = testi attuali), `subtitle` (nuovo `.favs-lead`, colore `--ink-inverse-soft`), `ranked` (default true: badge numerato e «Number n»). Template/CSS invariati per il default.
- ✅ 3.4 `Home.vue`: `<TopRated v-if="openNow.length" section-id="open-now" :ranked="false" …>` come primo figlio, prima del `Jumbotron`. Chiavi `site.openNow.eyebrow|title|subtitle` (5 lingue; IT «Aperti adesso»). API `fetchOpenNow()` in `api/catalog.js` (+ barrel).
- ✅ 3.5 `pages/Home/Home.utils.js`: `OPEN_NOW_MAX_SHARE = 0.3`, `openNowList(answer)` → lista se `open/total < 0.3`, altrimenti `[]` (anche senza risultati o risposta inattesa). `Home.logic.js` la chiama in `created`; un errore lascia la home senza sezione.
- ✅ 3.6 Playwright (Chromium headless, script nello scratchpad, fuori dal repo) su `http://127.0.0.1:8000/` alle 03:20 di Zurigo: ordine sezioni `open-now, hero, cuisines, top-rated, explore, partner`, 12 card (Burger Station Seefeld, Lampara Fish Bar Schlieren Zentrum, …), niente badge numerati, sottotitolo leggibile, frecce da 900 px; mobile 390×844 ok (rail a scorrimento). Giorno simulato (risposta `?open=now` intercettata con 229/261): nessuna sezione, home identica a prima. Nessun errore in console.

### 4. Rigenerazione e verifiche finali
- ✅ 4.1a (v1) `migrate:fresh --seed` già eseguito dopo la parte dati: 261 locali, 184 780 ordini, 2371 righe di orari.
- ✅ 4.1 Non necessario: in v2 seeder e piano dati non sono cambiati (solo test); il DB dev è quello riseminato in 4.1a e la misura 4.2 è fatta su di esso.
- ✅ 4.2a (v1) Copertura del DB full (ogni giorno uguale ±7): `00:64 · 01:43 · 02:34 · 03–06: 18 · 07–10: 31 · 11: 133 · 12–13: ~234 · 14–18: 137 · 19–21: ~211 · 22: ~179 · 23: 68`. Minimo 18 (6,9%) alle 03:00; mercoledì 04:00 aperti in 11 città.
- ✅ 4.2 Misura sul DB full (261 locali, criterio del test: servizio + coda del giorno prima; minimo/massimo sui 7 giorni):
  `00:00–00:59: 64 (24,5%) · 01:00–01:59: 43 (16,5%) · 02:00–02:59: 34 (13,0%) · 03:00–06:59: 18 (6,9%) · 07:00–10:59: 30–31 (11,5%) · 11:00–11:59: 132–133 (50,6%) · 12:00–14:29: 229–241 (87,7%) · 14:30–18:59: 136–137 (52,1%) · 19:00: 229–236 · 19:30–22:29: 206–213 (78,9%) · 22:30: 176–182 (67,4%) · 23:00: 118–123 (45,2%) · 23:30: 68 (26,1%)`.
  Salto netto: **sotto il 30% da 23:30 a 10:59, sopra il 45% nel resto**. Soglia proposta: sezione visibile quando i locali aperti sono **meno del 30% del catalogo** (nessuna fascia vicina alla soglia, quindi stabile). Ogni mezz'ora ≥ 6,9% → anche la soglia del 4% del test regge. Fascia 23:00–01:59 ≥ 16,5% ✅; 02:00–02:59 = 13%.
- ✅ 4.3 Risultati registrati in 4.2.
- ✅ 4.4 (dopo la UI) `php artisan test` 380 verdi · `npm run test:js` 31 file / 433 verdi · `route:list` 89 rotte senza errori · `npm run build` ok. Da ripetere solo se cambia altro codice.
- ✅ 4.5 Codice di statistiche e backoffice non toccato; `php artisan test --filter='Platform|Stats'` 66 verdi. Ore degli ordini salvati sul DB dev: 07–10 ≈ 630 (colazioni già esistenti), 11–22 il resto, **1 alle 05 e 1 alle 23** (uguale a v1): nessun ordine notturno artificiale, struttura della heatmap invariata.

### 5. Documentazione
- ✅ 5.1 `.claude/plans/PIANO_DATASET.md`: orari notturni documentati, riga obsoleta sugli storici senza orari risolta, conteggio righe orari ricontrollato (2371) e uso nel sito («Open now»).
- ✅ 5.2 `dev/mappa.html` (solo blocco DATI): nuove righe `F` per `pages/Home/Home.utils.js`, `tests/Feature/Api/OpenNowTest.php`, `tests/js/openNow.spec.js`; aggiornate `Api/RestaurantController`, `app/Restaurant.php`, `api/catalog.js`, `TopRated/`, `TopRated.logic.js`, `pages/Home/`, `Home.logic.js`, `OpeningHoursCoverageTest`, questo piano. Script verificato (`node --check`) e pagina aperta in Chromium: 767 file, nessun errore né avviso in console.
- ✅ 5.3 `AGENTS.md` (trappola «Orari di apertura»): weekday 0 = lunedì, quote notturne in `CatalogPlan`, ora di Zurigo (`Restaurant::TIMEZONE`, scope `openAt`), sezione «Open now» con riuso di `TopRated` e soglia del 30%.
- ✅ 5.4 `README.md` (tabella API: `?open=now`), memoria `night-hours-plan.md` e riga di `MEMORY.md` aggiornate.
- ⬜ 5.5 Commit solo se richiesto (non richiesto finora).

## File critici
`database/seeders/Support/CatalogPlan.php` · `database/seeders/CatalogRestaurantsSeeder.php` · `database/seeders/DemoOwnerHistorySeeder.php` · `tests/Feature/Seeders/DemoOwnerHistorySeederTest.php` · `tests/Feature/Seeders/OpeningHoursCoverageTest.php` · componente di raccolta ristoranti della home (template/logic/css) · pagina Home · `resources/js/utils/strings.json` · `.claude/plans/PIANO_ORARI_NOTTE.md` · `.claude/plans/PIANO_DATASET.md` · `dev/mappa.html` · `AGENTS.md`.

## Verifica finale (il lavoro è concluso solo quando)
- [x] Ogni giorno e ogni mezz'ora: ≥ 1 locale aperto e ≥ 4% del catalogo (test sul profilo test; DB full minimo 6,9%).
- [x] 03:00–07:00 ≥ ~6% (6,9%).
- [x] 23:00–02:00 ≥ ~15% (23:00–01:59 minimo 16,5%; dalle 02:00 alle 02:59 13%, fuori fascia).
- [x] «Aperti adesso» compare solo con copertura ridotta (< 30%: 23:30–10:59).
- [x] Riusa `TopRated` con props, nessun componente duplicato, «Guest favourites» invariato (test Vitest + verifica visiva).
- [x] Locali mostrati realmente aperti (`OpenNowTest`, MySQL dev = misura).
- [x] Test PHP (380) e JS (433) verdi, build ok.
- [x] Statistiche e backoffice ok (codice non toccato, 66 test, nessun ordine notturno artificiale).
- [x] Documentazione e questo file aggiornati.

## Decisioni
- **3.2 (utente, 2026-11-25)**: gli orari arrivano al front con un **parametro sull'API esistente**: `GET /api/restaurantsTopRated?open=now` (stessa rotta, stesso metodo `restTopRated`, nessun controller nuovo) → locali aperti adesso nell'ora di Zurigo, nell'ordine di «Guest favourites», max 12, più `open` (quanti aperti) e `total` (catalogo) per la soglia. Ammessa una sola query in più su `opening_hours`, solo con il parametro; senza parametro la risposta resta identica. La soglia (< 30%) e la visibilità stanno in una funzione pura del front, testata con Vitest; «solo locali aperti» e la mezzanotte sono testati in PHP.
- Gli ordini storici restano nelle finestre pranzo/cena (11:30–22:15) anche per i locali notturni: nessun ordine dopo mezzanotte, `OrderHistorySeeder` invariato.
- 1.1: quote alzate da 12%/20% a 18%/25% (con 12% gli overnight erano 12 su 261 = 4,6%, sotto il 6% richiesto tra le 03 e le 07). Il giro semplice sulle città dava 2 overnight a Zürich su 90 locali: sostituito dall'intercalare proporzionale (Zürich 6).

## Problemi
- 4.1a: `migrate:fresh --seed` con il limite PHP di default (128 MB) nel container fallisce per memoria esaurita a fine seed (`Connection.php:449`); usare `php -d memory_limit=1G artisan migrate:fresh --seed`.
