# Foodsy

App di food delivery (repository `deliveBoo`): i clienti scelgono un tipo di cucina, trovano i ristoranti, riempiono il carrello e pagano; i ristoratori gestiscono ristoranti, piatti, ordini e statistiche da un pannello riservato.

> 🗺️ **Apri [`dev/mappa.html`](dev/mappa.html) nel browser** (doppio clic, nessun server) per la mappa interattiva: grafico concettuale, albero di tutti i file con una spiegazione semplice per ognuno, link di avvio con server e Docker, relazioni tra le tabelle del database, comandi Laravel, pagamenti spiegati semplici, carte di prova per simulare pagamenti riusciti e rifiutati, stile e brand (palette, font, regole d'uso). È uno strumento solo di sviluppo: segue la skill `skills/project-map-3-tabs` e non finisce nella build.

## Stack

| Parte | Tecnologie |
|---|---|
| Backend | PHP 8.3+ (8.4 in Docker), Laravel 13, laravel/ui 4 (auth) |
| Sito clienti | Vue 3, Vue Router 4, Vuex 4 (+ vuex-persistedstate), axios, sistema grafico «Mercato» in CSS puro (nessun framework CSS) |
| Pannello ristoratore | Blade, stesso sistema grafico, Chart.js |
| Pagamenti | Braintree (`braintree-web` hosted fields + `braintree/braintree_php` lato server) dietro un'interfaccia `PaymentGateway`, con driver offline `fake` per demo e test |
| Build | Vite 8 (laravel-vite-plugin) |
| Test | PHPUnit 12 (SQLite in memoria), Vitest + @vue/test-utils |
| Database | MySQL 8.4 in locale (il codice è compatibile anche con SQLite e PostgreSQL); in produzione **PostgreSQL 16** su Hetzner dal 2026-12-18 (servizio `pg`, dati sul Volume; storia in `.claude/plans/PIANO_POSTGRES.md`) |
| Deploy | Docker (node:22 per la build + php:8.4-apache) su Hetzner, rilascio da GHCR per digest, approvazione `production` in GitHub Actions |

## Come funziona

```
CLIENTE                                         RISTORATORE
Browser ─► guest/home.blade.php (#root)         Browser ─► /login ─► /admin
            └─ Vue SPA (resources/js)                      └─ Blade (resources/views/admin)
                 │ axios                                         │
                 ▼                                               ▼
           routes/api.php ─► Controllers/Api            routes/web.php ─► Controllers/Admin
                                  └──────────► Modelli Eloquent ◄──────────┘
                                                    │
                                                 Database
```

- Qualsiasi URL che non sia `/admin` o `/login…` viene servito da `routes/web.php` (rotta *catch-all*) con la pagina `guest/home.blade.php`, che avvia la SPA Vue. Il routing delle pagine cliente è in `resources/js/routes.js`.
- Lo stato (tipi scelti, ristoranti, account) sta in `resources/js/store.js`; tipi e ristoranti sono salvati nel browser.
- Il **carrello** è salvato nel database (`carts` / `cart_items`), sia per gli account sia per gli ospiti: un ospite è riconosciuto dal cookie anonimo `foodsy_cart` (400 giorni, HttpOnly; nel DB solo il suo SHA-256). Ogni modifica è visibile subito e parte al server in una coda (una richiesta per volta, quantità assolute); al login il carrello ospite si unisce a quello dell'account (`CartService::merge`: stesso ristorante = quantità massima, ristorante diverso = vince quello appena riempito, con un messaggio). `CART_SERVER=false` riporta il vecchio carrello in localStorage. Piano, scelte e stato: `.claude/plans/PIANO_CARRELLO.md`.
- Gli ordini arrivano con `POST /api/orders`: validazione, salvataggio, collegamento ai piatti e email di conferma (`app/Mail/OrderedMessage.php`).
- **Fee di piattaforma e Strategic Pricing Advisor**: l'admin sceglie in `/platform/maps` (sotto la mappa) il modello delle commissioni (25% legacy, fisse per importo d'ordine, progressive sul fatturato mensile del ristorante, miste) e i vincoli (tetto sulla commissione effettiva, margine minimo dopo il costo consegna simulato di 5 €); il ristoratore le vede in sola lettura in cima alle sue statistiche. Dashboard, statistiche e assistente usano lo stesso calcolo (`App\Platform\FeeSchedule`). L'assistente (solo admin, `simulate_fees`) simula e consiglia sui dati presenti, dichiara che sono sintetici, non prevede il comportamento di clienti e ristoranti e non aggira i vincoli. Le fee non sono dati demo: refresh, manutenzione e seeder non le toccano. Piano, test e limiti: `.claude/plans/PIANO_FEE_PIATTAFORMA.md`.
- **Lingue**: inglese (default), italiano, tedesco, francese, spagnolo. Tutte le stringhe statiche di sito, area partner, email, API e validazione stanno in un unico oggetto, `resources/js/utils/strings.json`: Vue lo legge con `t()` (`resources/js/utils/i18n.js`, solo il ramo `site` finisce nel bundle), Laravel con `__()` tramite `app/I18n/StringsLoader.php`. Il menu lingua dell'header (bandiera SVG + sigla) salva la scelta nel cookie `foodsy_locale`, letto dal middleware `SetLocale`: pagine, risposte API e mail seguono la stessa lingua.

## Funzionalità

**Cliente**: sito in 5 lingue (EN, IT, DE, FR, ES) · scelta di uno o più tipi di cucina · ristoranti migliori (classifica bayesiana sulle recensioni) · ristoranti per tipo (paginati) · menu del ristorante · **piatti personalizzabili** (togliere ingredienti è gratis, gli extra scelti dal ristoratore aumentano il prezzo; matita sulla foto che apre il foglio «Make it yours», fino a 3 versioni per piatto mostrate in colonna sulla foto con il proprio contatore, righe distinte nella borsa con «Edit») · carrello (un solo ristorante per ordine) salvato sul server anche da ospite, ritrovato su ogni dispositivo dopo il login e sincronizzato tra le schede · pagamento · email di conferma · **account cliente facoltativo** (il checkout da ospite resta): ordini collegati all'account, checkout precompilato (nome, email, telefono e indirizzo dell'ultimo ordine), **preferiti** (cuore su ristoranti e piatti, pagina «Saved» `/saved`; da ospite il cuore apre un invito al login con gli utenti di prova), pagina «I miei ordini» (`/my-orders`) con stato, piatti, totale, «Ordina di nuovo» (riordino in un clic: la borsa si riempie con l'ordine, conferma se contiene già piatti; anche dal menu account per l'ultimo ordine) e «Recensisci» (stelle 1–5 + testo, entro 30 giorni dalla consegna, modificabile), recensioni con risposta del ristorante nella pagina del menu, menu account nell'header (sui telefoni nel menu laterale), accesso e collegamento con Google quando è configurato.

**Account e ruoli**: una sola tabella `users` con ruolo `customer` (default), `restaurateur` o `admin`; un solo login (si arriva su sito, `/admin` o `/platform` secondo il ruolo); registrazione a schede «Ordino cibo» / «Ho un ristorante» (le CTA partner aprono `/register?role=restaurateur`); l'admin non si registra mai da un form pubblico. Ogni area è protetta lato server (middleware `role:` e `active`, Policy); un account bannato perde la sessione alla richiesta successiva. Piano completo (login clienti, Google, backoffice `/platform`): `.claude/plans/PIANO_AUTH_CLIENTI.md`.

**Backoffice di piattaforma** (`/platform`, solo admin): filtri condivisi per periodo, città e cucina; tab **Grafici** (KPI, andamento ordini e incassi, iscrizioni, heatmap, ricavo della piattaforma come **commissione simulata del 25%**, sempre indicata come stima), **Mappe** (Leaflet e tile OpenStreetMap caricati solo quando la mappa è visibile), **Tabelle** (ristoranti, ordini, clienti, zone, periodi, con ricerca e ordinamento) e **Utenti** (elenco, creazione, modifica, ban e riattivazione, tutte registrate nell'audit log).

**Account demo** (progetto portfolio, `config/demo.php`; nella pagina di login il bottone «Use test users» apre una finestra con i tre account e un clic compila email e password): admin `admin@foodsy.test` / `foodsy-admin`, ristoratore Federico Romiti `restaurant_owner@foodsy.test` / `foodsy-owner`, cliente Mario Rossi `customer@foodsy.test` / `foodsy-demo`. Sono valori di sviluppo (`DEMO_*` nel `.env`); finché la demo è attiva questi account non si possono modificare, bannare né reimpostare.

**Assistente AI** (spento di default, `AGENT_ENABLED`): una chat a schermo intero (tondino in basso a sinistra) per ospiti, clienti, ristoratori e admin. Un solo agente interroga PostgreSQL con SQL generato dal modello, ma la sicurezza sta nel database: ruolo di sola lettura, viste dello schema `agent`, RLS, identità firmata con HMAC rivalidata a ogni query, tempi e righe limitati, audit. Propone un ordine (carrello riempito dal server con `POST /api/cart/fill`) e, per l'admin, segnala recensioni da moderare (decide sempre una persona). Piano, stato e procedura di attivazione: `.claude/plans/PIANO_ASSISTENTE_AI.md`.

**Promozioni**: il ristoratore crea sconti (percentuale, importo, prezzo speciale) per tutto il menu o per piatti e portate, con pubblico (nuovi, abituali, inattivi…), giorni e fascia oraria, limiti e budget, partendo da offerte pronte; il motore calcola sul server in base all'orario di partenza, quindi borsa, pagamento, «I miei ordini» ed email mostrano lo stesso totale. Il sito mostra le offerte in home e nella pagina del ristorante; per ogni promozione c'è una pagina «Risultati» (utilizzi, clienti, sconti, scontrino con e senza, nuovi clienti, ritorni). La demo ha campagne di esempio sullo storico (`foodsy:demo:campaigns`, reversibile). Dettagli: `.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md`.

**Ristoratore**: area partner nelle stesse 5 lingue · registrazione/login · avatar illustrato nel menu account, personalizzabile con un editor · CRUD ristoranti (con immagine, tipi, descrizione e fascia di prezzo) · CRUD piatti con foto caricata **oppure link https a un'immagine ospitata altrove** (il sito la mostra da lì, senza copiarla), ingredienti strutturati, disponibilità (disponibile / esaurito / non in menu), stagionalità, porzioni, calorie e informazioni alimentari **facoltative** (diete e allergeni, con "Not declared" che non scrive nulla), personalizzazione (ingredienti che il cliente può togliere, extra con sovrapprezzo e porzioni massime 1–3) · lista e dettaglio ordini (quantità × prezzo pagato) · statistiche (`/admin/stats`) di tutti i propri locali o di uno solo, su un periodo a scelta (30 giorni … tutto lo storico, per giorno/settimana/mese): vendite, ordini, scontrino medio, clienti nuovi e di ritorno, voto medio nel tempo, tempi di consegna, piatti più venduti, heatmap giorno × ora, confronto con il periodo precedente e tra i locali, clienti migliori (solo nome e iniziale). Tutto calcolato nel database con le stesse definizioni del backoffice; al browser arrivano solo aggregati. Ognuno vede solo i propri dati.

## API

| Metodo | URL | Cosa fa |
|---|---|---|
| GET | `/api/types` | Tutti i tipi di cucina |
| GET | `/api/restaurantsTopRated` | I 12 ristoranti con lo score bayesiano più alto (`average` = media reale, `count` = recensioni) |
| GET | `/api/restaurantsSearch?q=` | Ricerca per nome (lente nell'header): fino a 8 ristoranti, prima quelli il cui nome inizia con il testo; meno di 2 caratteri = lista vuota |
| GET | `/api/restaurants/{ids}` | Ristoranti per tipi (`ids` = `1,3,5`), 4 per pagina |
| GET | `/api/restaurants/{slug}/departures` | Orari di partenza della borsa: `{ open, next_opening, timezone, days: [{ date, slots: [{ at, time }] }] }`, quarti d'ora a locale aperto da adesso a 7 giorni (giorni di Zurigo, quelli chiusi senza slot) |
| GET | `/api/restaurants/{slug}/reviews` | Riepilogo (media, numero, distribuzione) e recensioni con testo, 4 per pagina |
| PUT | `/api/me/orders/{order}/review` | Scrive o modifica la recensione di un ordine consegnato del cliente loggato |
| GET | `/api/restaurantsMenu/{slug}` | Dettagli, tipi, `rating` (media e numero di recensioni) e menu paginato per portata (ogni piatto ha anche `orderable`, `availability`, `course`, `ingredient_list`); `opening` = `{ open, next_opening, timezone }` per l'etichetta «Closed» |
| GET | `/api/payments/config` | Driver di pagamento, `testMode` e client token Braintree per il checkout |
| POST | `/api/orders` | Crea un ordine (una riga per piatto con quantità e prezzo pagato; rifiuta i piatti esauriti o fuori stagione) e invia l'email; con un cliente loggato l'ordine è collegato all'account; `scheduled_for` facoltativo = partenza scelta (senza: subito, o alla prossima apertura se il locale è chiuso) |
| GET | `/api/me` | L'account loggato per il sito (`{ user: null }` per gli ospiti), con l'indirizzo dell'ultimo ordine per il checkout |
| GET | `/api/me/orders` | «I miei ordini»: gli ordini dell'account, dal più recente, 5 per pagina (401 per gli ospiti) |
| GET | `/api/me/saved` | Preferiti del cliente: `{ restaurants, plates }`, dal più recente (401 ospiti, 403 ristoratori e admin) |
| PUT · DELETE | `/api/me/saved/restaurants/{id}` · `/api/me/saved/plates/{id}` | Mette o toglie il cuore (idempotenti, `{ saved }`) |
| GET | `/api/cart` | Il carrello dell'account loggato o del cookie ospite: `{ cart: { owner, version, restaurant, items, count, total }, notices }`, prezzi e disponibilità sempre dal menu |
| PUT | `/api/cart/items/{plate}` | `{ quantity, options? }` assoluta (`options` = `{ remove: [ingredienti], add: { extra: porzioni } }`, 422 `bad_options` se il piatto non le offre, 422 `too_many_variants` oltre 3 versioni personalizzate dello stesso piatto) (0 = rimuovi; `replace: true` svuota un carrello di altro ristorante); 409 `other_restaurant`, 422 `unavailable` / `not_accepting` / `too_many` |
| DELETE | `/api/cart/items/{plate}` · `/api/cart` | Toglie un piatto (`?options=<chiave>` per una riga personalizzata) · svuota il carrello (idempotenti) |
| PUT | `/api/cart/items/{plate}/replace` | «Modifica» di una riga personalizzata: `{ from, options, quantity }` |
| POST | `/api/cart/import` | Una tantum: il vecchio carrello di localStorage, solo in un carrello vuoto |
| POST | `/api/cart/reorder/{order}` | «Ordina di nuovo»: la borsa diventa un ordine passato dell'account (prezzi attuali; `replace: true` sostituisce una borsa piena, altrimenti 409 `cart_not_empty`; 422 `nothing_left` / `not_accepting`) |

## Database

`users` 1─N `restaurants` · `users` 1─N `orders` (`orders.user_id` facoltativo: ordini dei clienti registrati) · `restaurants` 1─N `plates` / `reviews` / `orders` / `opening_hours` · `orders` 1─1 `reviews` (una recensione per ordine, autore `reviews.user_id`) · `restaurants` N─N `types` (pivot `restaurant_type`) · `orders` N─N `plates` (pivot `order_plate` con `quantity`, `unit_price` extra inclusi, `options` e `options_key`: una riga per piatto e personalizzazione) · `plates` 1─N `plate_extras` (extra con sovrapprezzo, ingrediente del registro) · `plates` N─N `ingredients` (pivot `plate_ingredient`) · `ingredients` N─N `allergens` (pivot `allergen_ingredient`, dato di riferimento) · `plates` N─N `allergens` (pivot `allergen_plate`: **dichiarazione del ristorante**, `contains` / `may_contain`) · `plates` N─N `dietary_tags` (pivot `dietary_tag_plate`, `status` yes / no / unknown e `source`) · `users` 1─1 `carts` (o carrello ospite con `guest_token`) · `carts` N─N `plates` (righe `cart_items` con `quantity`, `options` e `options_key`) · `users` N─N `restaurants` e `plates` come preferiti (pivot `saved_restaurants`, `saved_plates`) · `demo_state` senza relazioni (stato dei dati demo, vedi «Dati demo sempre attuali») · `stats_monthly` e `promotion_stats` aggregati senza chiavi esterne verso gli ordini (sopravvivono alla potatura). Schema: `db structure.webp` (storico); versione aggiornata e interattiva nella tab “Relazioni tabelle” di `dev/mappa.html`.

**Informazioni alimentari (pensate per un futuro assistente che interroga il DB)**:

- nessuna riga = **non dichiarato**; `unknown` = dichiarato come non verificato; `yes` / `no` = dichiarato. Un'informazione mancante non diventa mai un "no" né un "sì";
- gli allergeni **derivati** dagli ingredienti (registro) e quelli **dichiarati** dal ristorante restano separati. `Plate::freeFrom([...])` restituisce un piatto solo se il ristorante ha dichiarato gli allergeni come `complete`, non dichiara né `contains` né `may_contain` (cross-contact), gli ingredienti non li contengono e sono tutti `verified`;
- `nickel_level` degli ingredienti e il tag `low_nickel` sono **indicativi** (dati del dataset), mai una garanzia medica o una certificazione;
- altri scope: `Plate::orderable($mese)`, `withDiet([...])`, `withIngredients([...])`, `withoutIngredients([...])`, `$plate->derivedAllergens()`, `Restaurant::withRating()`.

## Avvio in locale

Con Docker (consigliato, anche da Codespace) servono solo Docker e Node 20.19+:

```bash
cp .env.example .env    # poi DB_HOST=db, DB_DATABASE=deliveboo, DB_USERNAME=deliveboo, DB_PASSWORD=local_password, MAIL_MAILER=log
docker compose build && docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
docker compose up -d && docker compose exec app php artisan migrate --seed
docker compose exec app php artisan storage:link
npm install && npm run watch   # http://127.0.0.1:8000 (Codespace: indirizzo inoltrato della porta 8000)
```

Senza Docker (PHP 8.3+ con pdo_mysql/pdo_sqlite e gd, MySQL o SQLite sul computer):

```bash
composer install
npm install
cp .env.example .env && php artisan key:generate   # poi configura DB_* e MAIL_* in .env
php artisan migrate --seed
php artisan storage:link
npm run build          # oppure: npm run watch (ricompila a ogni modifica) / npm run dev (HMR)
php artisan serve      # http://127.0.0.1:8000
```

Comandi utili: `npm run build` (build ottimizzata), `php artisan test`, `npm run test:js`, `php artisan migrate:fresh --seed`.

Migrazione da Laravel 7 a 13 e da Mix/Vue 2 a Vite/Vue 3: piano, decisioni e stato in [`.claude/plans/PIANO_MIGRAZIONE_L13.md`](.claude/plans/PIANO_MIGRAZIONE_L13.md). Su un DB già esistente basta `php artisan migrate` (aggiunge solo la migration che riallinea i tipi dei prezzi su MySQL).

### Database: migrations e seed

```bash
php artisan migrate                                  # crea/aggiorna le tabelle
php artisan db:seed                                  # tutti i seeder (DatabaseSeeder)
php artisan db:seed --class=MenusSeeder              # un solo seeder
SEED_PROFILE=test php artisan db:seed                # catalogo ridotto (quello dei test)
SEED_AS_OF=2026-11-23 php artisan db:seed            # storico generato che finisce in quel giorno (default: ieri)
```

Il dataset ha tre livelli, in quest'ordine (`DatabaseSeeder`):

1. **dati di riferimento**: `AllergensSeeder` (i 14 allergeni del Reg. UE 1169/2011), `DietaryTagsSeeder`, `IngredientsSeeder` (registro di circa 700 ingredienti con origine, lattosio, nichel indicativo e allergeni);
2. **dati storici scritti a mano**: Users, Types, Restaurants, `DemoAccountsSeeder` (admin e cliente demo di `config/demo.php`; il ristoratore demo è Federico Romiti di `UsersTableSeeder`), `LegacyRestaurantDetailsSeeder` (segmento, descrizione, posizione e orari dei ristoranti storici: riempie solo i campi vuoti), Plates, `LegacyPlateDetailsSeeder` (ingredienti strutturati dei piatti storici), Orders, Rates;
3. **catalogo generato**: `OwnersSeeder`, `CatalogRestaurantsSeeder` (con orari), `MenusSeeder`, `OrderHistorySeeder`, `CustomerProfilesSeeder` (i 300 clienti sintetici più frequenti diventano account registrati, password `foodsy-demo`, con i loro ordini collegati; storico di circa 270 ordini del cliente demo Mario Rossi), `DemoOwnerHistorySeeder` (il ristoratore demo Federico Romiti: per ognuno dei suoi 33 ristoranti ordini da gennaio 2024 a oggi, almeno 100 al mese, circa 170.000 ordini e 140.000 recensioni con andamenti e «storie» leggibili nei dati), `ReviewsSeeder` (recensioni degli ordini consegnati dei clienti registrati, testi curati, circa il 2% di recensioni inappropriate visibili per la demo della moderazione).

Il catalogo generato nasce da file di dati scritti a mano in `database/seeders/data/`: per ogni cucina concept e ricette con varianti per fascia (`base` / `mid` / `high`), bevande per livello e contesto, città, nomi, foto. La generazione è **deterministica** (`database/seeders/Support/`: stesso input, stesso catalogo, senza dipendere dagli ID) e dimensionata da `config/seeding.php`:

- dimensione dei menu per segmento: pochi piatti per street food e locali economici, 30-75 per trattorie e ristoranti tradizionali, 50-110 per i premium; **stellati e fine dining 5-10 piatti** (menu degustazione e poca carta) più una carta dei vini di 25-45 voci; **sushi 80-150 voci** (nigiri e sashimi per pesce, gunkan, maki, temaki, uramaki, fritti, antipasti, box);
- `SEED_PROFILE=full` (default): 48 nuovi ristoratori (password `foodsy-demo`, email `@example.*`), circa 245 ristoranti (30 per l'account demo Romiti), circa 6.000 piatti (il numero esatto varia con le regole dei menu), circa 11.000 ordini 2025-2026, circa 3.700 recensioni (circa 1.500 con testo). Su MySQL `migrate:fresh --seed` impiega circa 20 secondi;
- `SEED_PROFILE=public` (demo pubblica su un piano gratuito): stessa storia del `full` (tutti i 33 locali di Romiti, Mario) con volumi ridotti: con as-of 2026-11-23 circa 61.000 ordini, 10.600 clienti registrati, 48.000 recensioni (circa un terzo del `full`);
- `SEED_PROFILE=test` (forzato da `phpunit.xml`): 2 ristoratori, menu di 6-12 piatti, stessa logica.

**Date relative**: tutte le date generate dipendono dal giorno d'installazione (`SEED_AS_OF`, vuoto = ieri, l'ultimo giorno completo: oggi lo scrive `foodsy:demo:refresh` fino ad adesso; su una demo installata quello salvato in `demo_state`): lo storico di Romiti copre i 35 mesi fino a quel giorno, gli altri ristoranti i 23 mesi precedenti. Con `SEED_AS_OF=2026-11-23` (fissato in `phpunit.xml`) il seed `full` riproduce esattamente il dataset storico (184.780 ordini). Ogni riga seminata ha una `demo_key` (vedi «Dati demo sempre attuali»).

Un seeder lanciato da solo richiede che i precedenti siano già stati eseguiti; se manca un riferimento si ferma con un errore chiaro e non scrive nulla.

**Rilanciare il seed è sicuro**: i seeder sono idempotenti. Trovano i record tramite chiavi naturali (email dell'utente, nome di tipo, ristorante e ingrediente, ristorante + nome del piatto, ristorante + email + data dell'ordine) e creano solo quello che manca; i seeder generati saltano i ristoranti che hanno già piatti o ordini, e gli ordini che hanno già una recensione. Non sovrascrivono i record esistenti e non cancellano nulla. `php artisan migrate:fresh --seed` invece **cancella tutte le tabelle** e ricrea il DB da zero: usalo solo se vuoi perdere i dati.

### Dati demo sempre attuali (in costruzione)

Obiettivo: una demo che resta credibile negli anni senza ricreare il DB (ordini di oggi, clienti abituali e inattivi, recensioni recenti). Piano e avanzamento in [`.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md`](.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md) (§9 e «Stato»). Oggi esistono le fondamenta: tabella `demo_state`, colonna `demo_key` su `users`, `restaurants`, `plates`, `orders`, `reviews` (null = riga scritta da una persona; i seeder la scrivono su ogni riga con le formule di `App\Demo\DemoKeys`), `users.last_login_at`, le classi di `app/Demo/` e i seeder con date relative; sono disponibili `foodsy:demo:install`, `foodsy:demo:adopt`, `foodsy:demo:refresh` (giorni mancanti fino ad adesso: ordini, clienti nuovi, recensioni e risposte, senza mai riscrivere lo storico), `foodsy:demo:maintain` (aggregati mensili in `stats_monthly`, congelamento e potatura del dettaglio demo oltre i 36 mesi, spazio del DB, invarianti; le statistiche leggono i mesi congelati dagli aggregati) e `foodsy:demo:visitors` (solo sull'istanza demo pubblica: elimina gli account dei visitatori inattivi da più di 90 giorni e le righe di prova scritte con gli account demo; anche primo passo di `maintain`) e `foodsy:demo:status` (salute, exit 1 se qualcosa non va). Il comando di ogni giorno è `foodsy:cron`: esegue solo i compiti dovuti (generazione ogni giorno, manutenzione leggera a ogni run, congelamento/potatura/spazio ogni 7 giorni), recupera i giorni saltati, non fa nulla su un DB che non è una demo installata o con migration pendenti. Sulla demo pubblica lo lancia il workflow `.github/workflows/demo-cron.yml` (03:23 UTC, dentro il servizio Northflank); in locale si lancia a mano. GitHub disattiva i workflow pianificati dopo 60 giorni senza attività: la card «Dati demo» del backoffice diventa rossa oltre 4 giorni senza aggiornamento; si riattiva dalla scheda Actions o con `gh workflow enable demo-cron.yml` e il run successivo recupera tutto:

```bash
php artisan migrate && php artisan foodsy:demo:install --profile=test   # DB nuovo e vuoto (--as-of=AAAA-MM-GG per riprodurre un giorno)
php artisan foodsy:demo:adopt --as-of=2026-11-23 --dry-run             # DB già seminato: quante righe verrebbero marcate
php artisan foodsy:demo:adopt --as-of=2026-11-23                       # le marca (mai in production, non cancella nulla)
php artisan foodsy:demo:refresh && php artisan foodsy:demo:status    # dopo qualche giorno senza lavorare al progetto
```

Variabili (`config/demo_data.php`):

- `DEMO_DATA_REFRESH` (`true` in `.env.example`, `false` se manca): interruttore di ogni comando demo che scrive;
- `DEMO_INSTANCE`: con `APP_ENV=production` i comandi demo partono solo se vale `true` (la demo pubblica del portfolio);
- `DEMO_VISITOR_CLEANUP`: pulizia dei dati dei visitatori dopo 90 giorni, solo su un'istanza demo.
- `DEMO_DB_WARN_MB` / `DEMO_DB_MAX_MB`: soglie dello spazio del DB misurato da `maintain` (vuote = nessun controllo); oltre il massimo `foodsy:demo:status` dà exit 1. Il seed `full` occupa ~268 MB su MySQL.

Senza il marcatore `install` in `demo_state` (scritto dall'installazione o dall'adozione) nessun comando demo scrive, qualunque sia la configurazione.

Foto: solo URL di `images.unsplash.com` (Unsplash License), ognuna verificata e assegnata a una categoria; fonte, licenza e limiti in testa a `database/seeders/data/images.php`.

`php artisan test` gira su SQLite in memoria (vedi `phpunit.xml`) e non tocca il DB di sviluppo:

- il DB in memoria viene seminato **una volta per processo** (`$seed = true` in `tests/TestCase.php`) e ogni test gira in una transazione;
- `DatabaseSeederTest`: due seed consecutivi danno gli stessi conteggi, dati coerenti (FK, righe degli ordini e totali, slug, ogni piatto con ingredienti, ogni proprietario con ristoranti), dichiarazioni mai più ottimiste dei dati;
- `DietaryQueriesTest`: le ricerche alimentari e commerciali su fixture fatte a mano (un'informazione mancante non è mai compatibile);
- `CatalogDataTest`: file di dati, piano del catalogo e coerenza dei menu con il posizionamento;
- `Api/PublicApiTest`: forme JSON lette dalla SPA, ordini, email;
- `Admin/OwnershipTest`, `Admin/CrudTest`, `Admin/NotFoundTest`: proprietario / altro utente / ospite, CRUD con upload, 404;
- `AuthTest`, `RoutesTest`: login/registrazione/redirect, URI e nomi di ogni rotta.

`npm run test:js` (Vitest, senza rete) prova lo store, il flusso di pagamento con mock (`tests/js/payment.spec.js`) e che ogni rotta della SPA si apra senza warning Vue.

## Pagamenti

Il pagamento è confermato **lato server**: il browser produce solo un *nonce* monouso (il numero di carta non passa mai dal nostro server), `POST /api/orders` ricalcola l'importo dai prezzi nel database (il prezzo inviato dal client è ignorato), salva l'ordine `pending`, addebita tramite `App\Payments\PaymentGateway` e lo segna `paid` con il `transaction_id` oppure `failed` con il motivo. La mail parte solo a pagamento riuscito; l'admin e le statistiche contano solo gli ordini `paid`. Se il provider non risponde l'ordine resta `pending` (da riconciliare). Rotte limitate con `throttle`.

Il driver si sceglie con `PAYMENT_DRIVER` nel `.env`:

| Driver | Cosa fa | Serve |
|---|---|---|
| `fake` (default) | Demo offline: form carta locale che genera gli stessi nonce di test del sandbox Braintree; `FakeGateway` li interpreta | niente |
| `braintree` | Hosted fields Braintree con client token generato dal server e `Transaction::sale` (`submitForSettlement`) | account sandbox gratuito su sandbox.braintreegateway.com → `BRAINTREE_MERCHANT_ID`, `BRAINTREE_PUBLIC_KEY`, `BRAINTREE_PRIVATE_KEY` |

### Simulare un pagamento

In un ambiente di prova (driver `fake`, oppure `braintree` con `BRAINTREE_ENVIRONMENT=sandbox`) il checkout mostra sopra il campo *First name* una barra discreta **Test mode** che apre una finestra con la carta che paga e quella che viene rifiutata, da copiare; in produzione non compare (`testMode` di `/api/payments/config`).

| Driver | Pagamento riuscito | Pagamento rifiutato |
|---|---|---|
| `fake` | **4111 1111 1111 1111** | **4000 0000 0000 0002** |
| `braintree` sandbox | **4111 1111 1111 1111** | la stessa carta con un **totale tra €2,000.00 e €2,999.99**: in sandbox Braintree rifiuta in base all'importo, non al numero di carta. Con i dati di prova: 12 × Dom Pérignon da Peri's = €2,040.00 |

Dopo un pagamento riuscito la pagina di successo mostra la **ricevuta**: numero d'ordine, chi ha incassato (*Braintree sandbox* o *Demo payment*) e il **Transaction ID** assegnato dal provider; lo stesso dato compare nel dettaglio ordine dell'area partner. È la prova che la transazione è stata accettata, senza dare accesso al pannello Braintree.

Scadenza: qualsiasi data futura; CVV: qualsiasi. Istruzioni passo passo nella tab “Carte di prova” di `dev/mappa.html`. I test automatici non chiamano mai Braintree.

`braintree-web` (~400 kB) è un chunk separato, scaricato solo quando il driver è `braintree`.

## Stile

Direzione grafica «Mercato», un mercato gastronomico contemporaneo: superfici porcellana e avena, verde rosmarino `#1f2b23` per la profondità, paprika `#a8501c` per le azioni, `#D0682C` (colore ufficiale) solo per il logo e per grandi superfici con testo scuro; oliva, zafferano e pomodoro per positivo, attenzione ed errore. Font locali Bricolage Grotesque (titoli, nomi, prezzi) e Figtree (testo). Finestre e fogli si muovono allo stesso modo in tutta l'app: 0,2 s, sui telefoni i fogli salgono dal basso rallentando all'arrivo e scendono accelerando; le modali (e da 600 px ogni finestra) compaiono e spariscono in dissolvenza con le stesse curve (`--duration-overlay`, `--ease-enter`, `--ease-exit`). Tutti i valori sono in `resources/css/tokens.css`; il perché di ogni scelta e le regole d'uso sono nella tab “Stile e brand” di `dev/mappa.html`.

Le foto di piatti, ristoranti e cucine sono **solo link esterni** (Unsplash): il progetto non ospita foto, `public/images/` contiene solo il logo.

**Avatar**: chi non entra con Google ha un avatar cartoon a mezzo busto generato dal pacchetto locale `packages/svg-avatar` (SVG originali, nessuna dipendenza). Il seed (`users.avatar`, oppure `user-{id}`) dà sempre lo stesso avatar; «Personalizza avatar» nel menu del profilo (per tutti i ruoli: clienti nel sito, ristoratori nell'area partner, admin nel backoffice; pagina `/account/avatar`) apre un editor (viso, pelle, capelli, occhi, sopracciglia, naso, bocca, vestito, accessorio, sfondo, suggerimenti per look, «Sorprendimi») che salva `{ seed, overrides }`, validati lato server sui dati del pacchetto. Il pacchetto è indipendente dall'app (non conosce Laravel né utenti), si importa solo come `svg-avatar`, `svg-avatar/vue` o `svg-avatar/editor` (alias in `vite.config.js`) e ha README e test propri. Stato e decisioni: `.claude/plans/AVATAR_IMPLEMENTATION_PLAN.md`.

## Deploy

**Stato (2026-12-08):** Foodsy è pubblico su **Hetzner** a `https://foodsy.37-27-199-103.sslip.io` (`APP_URL` del server; l'host è condiviso con NetflixScout, Caddy è il solo ingresso HTTPS). Northflank non ospita più il sito: il servizio web è in pausa, il database e il secret sono conservati solo per il rollback fino alla dismissione (dopo il 15 dicembre 2026, se la stabilità è confermata). Il runbook completo è `deploy/README.md`; il registro dello stato è `CI_CD_PROGRESS.md`.

**CI e rilascio.** `.github/workflows/ci.yml` esegue su ogni push e pull request i test PHP (PHPUnit con SQLite in memoria), i test JS (Vitest), l'audit di Composer e npm, gitleaks, la build dell'immagine con smoke test e i test degli script di deploy; non usa segreti e non si collega al server. `cd-release.yml` gira solo se la CI di `main` è verde, con `CD_ENABLED=true`, e aspetta l'approvazione manuale dell'environment `production`. Pubblica su GHCR l'immagine dell'applicazione per digest (`ghcr.io/182marco/foodsy@sha256:…`) e il bundle di rilascio (`foodsy-release:prod`: manifest, compose, script). Il rilascio manuale è accettato solo dal branch `main`.

**Rilascio sul server.** Il server non riceve connessioni dalla CI: `foodsy-release.timer` (systemd, ogni 5 minuti) legge il manifest approvato e lancia `pull_release.sh`, che avvia il digest, attende il controllo di salute e, se fallisce, torna al digest precedente (solo codice, mai dati). Non esegue migrazioni, seeder né `down -v`.

**Compose di produzione** (`/srv/foodsy`, progetto `foodsy`): servizio `app` (Apache + PHP 8.4, digest pinnato, `MaxRequestWorkers 40`) e `pg` (PostgreSQL 16 pinnato per digest, rete privata `foodsy_net`, nessuna porta pubblicata). I dati stanno sul Volume: PostgreSQL in `/srv/data/foodsy/postgres`, immagini caricate in `/srv/data/foodsy/storage`, dump in `/srv/data/foodsy/backups`. Nessun comando del progetto cancella il Volume.

**Cron.** Un solo scheduler: `foodsy-cron.timer` sull'host (04:23 Europe/Zurich, `Persistent=false`, `Type=oneshot`) esegue `docker compose exec -T app php artisan foodsy:cron`. Il workflow GitHub `demo-cron.yml` è disattivato: due scheduler sullo stesso database non sono ammessi (il lock di `foodsy:cron` sta nel database).

**Northflank (solo rollback, da dismettere).** `foodsy-web` in pausa; `foodsy-mysql` attivo con il dump del 2026-12-08 come copia di riferimento; il secret `foodsy-env` conservato. I workflow `deploy.yml` e `demo-install.yml` sono disattivati perché puntano ancora a Northflank. Dismissione prevista dopo il 15 dicembre 2026, con le condizioni in `INFRASTRUCTURE_COST_AUDIT_2026-12-08.md`.

`Dockerfile` multi-stage (stage `node:22` con `npm ci && npm run build`, che copia anche `packages/`, poi Apache + PHP 8.4 con DocumentRoot `public/` e `composer install --no-dev`; Apache ascolta su `$PORT` se l'ambiente la imposta). Variabili dell'applicazione: `APP_KEY`, `APP_URL`, le `MAIL_*` per le email e, per pagamenti Braintree veri, `PAYMENT_DRIVER=braintree` con le `BRAINTREE_*`; sul server stanno in `/srv/foodsy/.env`, mai nel repository. `build.sh` è uno script equivalente per build manuali. Lo scheduler di Laravel (`schedule:run`) non gira in produzione: i carrelli abbandonati (`model:prune`) non vengono potati finché non è deciso un tick per lo scheduler.

## Struttura cartelle

```
app/            modelli, controller (Admin, Api, Auth), Dietary (regole delle diete derivate), Mail, Payments (gateway di pagamento), AppServiceProvider
bootstrap/      app.php: rotte, middleware, eccezioni (al posto di Kernel e provider)
config/         impostazioni Laravel (solo quelle con valori del progetto)
database/       migrations, seeders (data/ = dati del catalogo, Support/ = generatore), factories
public/         file serviti al browser (build/ di Vite, logo)
resources/js    sito Vue (pages/ e components/ a cartelle: .vue + .logic.js + .css, api/, utils/, store, routes) + jsBack (script admin)
resources/css   sistema grafico: tokens, font, base, primitive ui-*, entry site.css e admin.css
resources/views pagine Blade (admin, auth, guest, layouts, mails)
routes/         web.php, api.php, console.php
packages/       pacchetti locali indipendenti dall'app (svg-avatar: avatar SVG deterministici, componente Vue, editor JS)
tests/          Feature (PHPUnit) e js (Vitest)
vite.config.js  entry point della build e configurazione di Vitest
```

## Problemi noti

- `Admin/HomeController` non è collegato a nessuna rotta; `StatsController@index` è vuoto.
- `public/build` è generata da Vite: modificare i sorgenti in `resources/` e ricompilare.
- I ristoranti storici del seed hanno ancora nomi e piatti di marchi reali (scelta voluta); tutto il catalogo generato è sintetico.
- I controlli del proprietario nell'area partner (SEC-1..SEC-4: creazione piatti, modifica/eliminazione di ristoranti e piatti, statistiche) sono corretti con le Policy `RestaurantPolicy` e `PlatePolicy`; BUG-1 (slug alla creazione di un ristorante) è corretto. Dettagli in `.claude/plans/PIANO_MIGRAZIONE_L13.md`.
