# PIANO_PREFERITI — cuoricino su ristoranti e piatti

> File di avanzamento: rileggerlo prima di ogni step. Stati: `DA FARE` · `IN CORSO` · `COMPLETATO`.
> Uno step è `COMPLETATO` solo dopo la sua verifica.

## Contesto
I clienti salvano ristoranti e piatti con un cuore. Decisioni dell'utente:
- solo i **clienti loggati** salvano (nel DB); un ospite che tocca il cuore vede un **invito al login**;
- sotto l'invito, una piccola sezione nello stile del bottone «Use test users» (bordo tratteggiato, icona `users`):
  «Puoi accedere in un secondo con un utente di prova», per far capire a un recruiter/cliente che può esplorare
  tutto senza registrarsi, dentro il design system «Mercato» (nessun token nuovo, primitive `ui-*`).
- Nome in inglese **"Saved"** (evita confusione con «Guest favourites» = TopRated), in italiano «Preferiti».
  Stringhe nel gruppo `site.saved.*` e `site.demoHint.*`.
- Ristoratori e admin non vedono il cuore (come «I miei ordini», solo clienti).

## Punto attuale
Tutti gli step COMPLETATI (branch `feat/saved`, non ancora committato)

## Step

### 0. File di avanzamento — COMPLETATO
- Creare `.claude/plans/PIANO_PREFERITI.md` nella root con questo contenuto.
- Verifica: il file esiste ed elenca tutti gli step.

### 1. Database — COMPLETATO
- Nuova migration `database/migrations/2026_11_29_000000_create_saved_tables.php`:
  `saved_restaurants` (`user_id`, `restaurant_id`, timestamps, UNIQUE coppia, FK cascade) e
  `saved_plates` (`user_id`, `plate_id`, idem). Non toccare migration esistenti.
- `app/User.php`: `savedRestaurants(): BelongsToMany` e `savedPlates(): BelongsToMany` (`withTimestamps`).
- Verifica: `php artisan migrate` ok; `php artisan test` ancora verde.

### 2. API dei preferiti — COMPLETATO
- `app/Http/Controllers/Api/SavedController.php`:
  - `index` → `{ restaurants: [{id,name,slug,city,img,rating_avg,rating_count}], plates: [{id,name,img,price,orderable,restaurant:{name,slug}}] }`, più recenti prima, piatti soft-deleted esclusi, `orderable` da `Plate::isOrderable()`.
  - `PUT|DELETE /restaurants/{restaurant}` e `/plates/{plate}` idempotenti (`syncWithoutDetaching`/`detach`) → `{ saved: bool }`; PUT su piatto non visibile/eliminato → 404; DELETE sempre ok.
  - solo `role = customer`, altrimenti 403.
- `routes/api.php`: gruppo `prefix('me/saved')` con `auth:sanctum`, `active`, `throttle:60,1,saved` (contatore proprio), `whereNumber`.
- `MeController@show`: aggiunge `demo_login: config('demo.enabled')` (anche per gli ospiti).
- Verifica: `php artisan route:list`; test dello step 9 (parte PHP).

### 3. Login che torna indietro + dialog demo automatico — COMPLETATO
- `LoginController`: `?back=/percorso` (solo path relativo che inizia con `/` e non `//`) salvato in sessione in `showLoginForm`; `redirectTo()` lo usa **solo per i clienti**, altrimenti `homePath()`.
- `resources/js/jsBack/demoAccounts.js`: con `?demo=1` apre il dialog all'avvio (funzione pura `shouldAutoOpen(search)` esportata).
- Verifica: test PHP del redirect, test JS di `shouldAutoOpen`.

### 4. Seeder demo — COMPLETATO
- `database/seeders/SavedSeeder.php` idempotente, per chiave naturale: a Mario Rossi (cliente demo, `config('demo.accounts.customer.email')`) i 4 ristoranti e ~6 piatti che ordina di più (da `order_plate`); in `DatabaseSeeder` dopo `CustomerProfilesSeeder`.
- Verifica: `php artisan db:seed --class=SavedSeeder` due volte senza duplicati; `DatabaseSeederTest` verde.

### 5. Primitiva `ui-demo` e componente `DemoHint` — COMPLETATO
- Estrarre lo stile tratteggiato di `.auth-demo-trigger` (`resources/css/admin.css`) nella primitiva `ui-demo` in `resources/css/ui.css`; il Blade `components/demo-accounts.blade.php` usa `class="ui-demo auth-demo-trigger"` e `.auth-demo-trigger` tiene solo ciò che è specifico (stato `--hidden`). Resa del login invariata.
- `resources/js/components/DemoHint/` (vue/logic/css/index, export nel barrel): link a tutta larghezza `ui-demo`, icona `users` paprika, due righe «Just looking around?» / «Log in in one second with a test user» → `/login?demo=1&back=<percorso>`; visibile solo se `demoLogin`.
- Verifica: login a vista identico; build ok.

### 6. Store, API JS, icona — COMPLETATO
- Icona `heart` in `resources/icons/icons.json` (Icon ha già `filled`).
- `resources/js/api/saved.js` (`fetchSaved`, `saveItem`, `unsaveItem`) + barrel `api/index.js`.
- `store.js`: stato `saved: { restaurants: [], plates: [] }` (id), `demoLogin`, `loginPrompt` (null | `{ name }`), tutti esclusi da localStorage nel `reducer`; getter `isSaved(kind, id)`; azioni `loadSaved` (dopo `loadUser`, solo clienti; svuotato al logout), `toggleSaved({ kind, id, name })` ottimistica con rollback; ospite → `openLoginPrompt`, nessuna chiamata; `closeLoginPrompt`. `loadUser` salva anche `demo_login`.
- Verifica: test JS dello step 9.

### 7. Cuore e invito al login — COMPLETATO
- `components/SaveButton/`: bottone tondo con cuore, `aria-pressed`, label `saved.save`/`saved.remove` con `:name`, pieno `--brand-strong` quando salvato, pop solo su `transform`; nascosto per ristoratori/admin.
- Posizionamento (mai dentro `<router-link>`: fratello posizionato sopra la foto):
  `TopRated` e `RestByTypes` (angolo alto a destra della foto, `li` posizionato), `RestMenu` hero (accanto al nome), `Plate` (alto a destra di `dish-media`; il flag «non disponibile» resta a sinistra).
- `components/LoginPrompt/` montato una volta in `App`: `<dialog>` nativo come `ReviewModal` (`ui-modal`), eyebrow «Saved», titolo «Log in to keep :name», testo, bottone primario «Log in» → `/login?back=<percorso>`, sotto `DemoHint`.
- Verifica: a mano da ospite e da cliente; test JS.

### 8. Pagina «Saved» — COMPLETATO
- `resources/js/pages/MyFavourites/` + export + rotta `/saved` (nome `saved`) in `routes.js`.
- Sezioni «Restaurants» (griglia card come RestByTypes, foto 3:2, cuore) e «Dishes» (foto 4:3, nome, prezzo `formatPrice` + `ui-price`, ristorante → link al menu, cuore); stati loading (scheletri), ospite (login + `DemoHint`), vuoto, errore. Togliere il cuore rimuove la card.
- Voce «Saved» (icona `heart`) per i clienti in `AccountMenu` e `MenuMobile`.
- `DemoHint` anche nello stato ospite di `pages/MyOrders`.
- Stringhe `site.saved.*`, `site.demoHint.*`, voce menu: **tutte e 5 le lingue**, stessi segnaposto.
- Verifica: `LocaleTest`, `StringKeysTest`; a mano 375 px e 1200 px.

### 9. Test — COMPLETATO
- `tests/Feature/Api/SavedTest.php`: ospite 401; cliente salva/rimuove idempotente (doppio PUT = una riga); ristoratore 403; piatto nascosto/eliminato 404 sul PUT; forma di `index`; cascade alla cancellazione; `/api/me` con `demo_login`; login con `back` torna al percorso per un cliente, ignora `//evil` e i non clienti.
- Seeder idempotente (test seeder esistente o nuovo).
- `tests/js/saved.spec.js`: toggle ottimistico + rollback, ospite apre `loginPrompt` senza chiamate, `isSaved`, `DemoHint` solo con `demoLogin`; `shouldAutoOpen` in `demoAccounts.spec.js`; rotta `/saved` in `app.smoke.spec.js`.
- Verifica: `php artisan test` e `npm run test:js` verdi.

### 10. Documentazione — COMPLETATO
- `AGENTS.md`: riga «Preferiti» in «Dove mettere cosa» (+ eventuale trappola).
- `README.md`.
- `dev/mappa.html`, **solo blocco DATI**: `F(...)` dei nuovi file, `DB_TABLES`/`DB_LINKS`/`DB_RELS` per le due tabelle.

### 11. Verifica finale — COMPLETATO
- `php artisan test`, `npm run test:js`, `php artisan route:list`, `npm run build`.
- A mano (`npm run watch` + `php artisan serve`): da ospite cuore su un ristorante → dialog → «utente di prova» apre il login col dialog demo già aperto → Mario Rossi → si torna al ristorante, il cuore funziona; `/saved` piena per Mario; 375 px e 1200 px.

## Problemi e decisioni
- Step 1: `php artisan migrate` va lanciato nel container (`docker exec deliveboo-app-1 php artisan migrate`): l'host non ha il driver MySQL. I test PHP girano sull'host (SQLite), meglio con `XDEBUG_MODE=off`.
- Step 2: si può salvare **qualsiasi piatto non eliminato** (anche non ordinabile ora, es. stagionale: il menu lo mostra con il flag «non disponibile»); 404 solo per piatti soft-deleted o inesistenti. Nella lista `orderable` dice se si può ordinare adesso. Risposta ristoranti con `average`/`count` (stessi nomi di TopRated, così `StarsBox` si riusa). `tests/Feature/Api/SavedTest.php` scritto già qui (parte API dello step 9); `MeTest::testGuestGetsNoUser` aggiornato per `demo_login`.
- Step 3: `?back=` viene salvato in sessione (`LoginController::BACK`) e letto con `pull`; `redirect()->intended()` di Laravel ha comunque la precedenza (pagine protette). Il login con Google e la registrazione non usano `back` (fuori scopo). Test: `tests/Feature/LoginBackTest.php`, `tests/js/demoAccounts.spec.js` (auto-apertura).
- Step 4: `SavedSeeder` scrive solo se Mario non ha ancora preferiti (un cuore tolto in demo non torna); nel DB di sviluppo: 4 ristoranti, 6 piatti. Test in `DatabaseSeederTest::testTheDemoCustomerSavedWhatHeOrdersMost` (+ tabelle nei conteggi di idempotenza).
- Step 5: `ui-demo` + `ui-demo-icon` in `ui.css`; in `admin.css` resta solo `.auth-demo-trigger--hidden`. `DemoHint` usa `ui-demo` con raggio `--radius-lg` (due righe: «Just exploring Foodsy?» + azione) e `loginUrl(back, demo)` in `DemoHint.utils.js`. Stringhe `site.saved.*`, `site.demoHint.*`, `site.account.saved` già scritte qui (5 lingue). Build ok; controllo visivo del login rimandato allo step 11.
- Step 6: `fetchMe` ora restituisce `{ user, demoLogin }`. Store: `saved` per tipo (`restaurant`/`plate`, solo id), getter `canSave` (ospiti e clienti) e `isSaved`; `setUser` svuota i cuori se l'account non è cliente; `toggleSaved` serializza i clic sullo stesso elemento (catena per chiave), dopo un errore ricarica gli id dal server, su 401 torna ospite e apre l'invito. Test store in `tests/js/saved.spec.js`.
- Step 7: focus trap spostato in `utils/focusTrap.js` (condiviso da `ReviewModal` e `LoginPrompt`). In `RestByTypes` l'animazione di hover è passata dalla card al `li` (`.rest-item`), così cuore e card si alzano insieme. `LoginPrompt` si chiude da solo se cambia pagina. Test dei componenti in `tests/js/saved.spec.js`; prova a mano rimandata allo step 11.
- Step 8: la cartella della pagina è `pages/MyFavourites`, rotta `/saved` (nome `saved`). Le liste mostrate sono filtrate con `isSaved` dello store (`stillSaved` in `MyFavourites.utils.js`): togliere il cuore nasconde subito la card. «I miei ordini» da ospite: login con `?back=` + `DemoHint`; il test `myOrders.spec.js` aggiornato di conseguenza.
- Step 9: test scritti man mano negli step precedenti. Stato: `php artisan test` 360 verdi, `npm run test:js` 401 verdi (29 file). File: `tests/Feature/Api/SavedTest.php`, `tests/Feature/LoginBackTest.php`, `DatabaseSeederTest` (seeder), `tests/js/saved.spec.js` (store, componenti, pagina), `demoAccounts.spec.js`, `myOrders.spec.js`, `app.smoke.spec.js` (`/saved`).
- Step 10: AGENTS.md (riga «Preferiti» + `ui-demo` tra le primitive), README (funzioni cliente, API, relazioni), `dev/mappa.html` solo DATI (righe `F(...)`, `DB_TABLES`, `DB_LINKS`, `DB_RELS`, due `TARGETS`). Sintassi JS della mappa verificata con `node --check`; tutti i `go`/`rel` nuovi esistono in `FILES`.
- Step 11: `php artisan test` 360 verdi, `npm run test:js` 401 verdi, `route:list` ok (5 rotte `api/me/saved`), `npm run build` ok. Prova end-to-end con Chromium headless (Playwright in scratchpad, non nel progetto) a 1200 e 375 px: ospite → cuore sul menu → invito → «utente di prova» apre `/login?demo=1&back=…` con la finestra demo aperta → Mario Rossi → ritorno alla stessa pagina → cuore funzionante; `/saved` piena; login invariato; nessun errore in console. Unico ritocco dopo gli screenshot: nomi dei piatti in grassetto nella pagina Saved. Il DB di sviluppo è tornato ai preferiti del seeder (le due prove si annullano).
- Da fare fuori piano (se servirà): `?back=` non è usato da login Google e registrazione.
