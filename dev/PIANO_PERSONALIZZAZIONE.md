# Piano: personalizzazione del piatto (togli gratis, aggiungi a pagamento)

> **Come riprendere**: leggi prima la sezione **Stato**. Ogni step completato è spuntato `[x]` con data e note.
> Branch: `feat/saved` (al momento dell'avvio).

## Stato

- [x] 1. DB: `plate_extras`, `plate_ingredient.removable`, `options`/`options_key` su `cart_items` e `order_plate` (UNIQUE per riga) — 2026-11-29
- [x] 2. Regola unica `App\Plates\PlateOptions` (+ `InvalidPlateOptions`), modello `App\PlateExtra`, `Plate::extras()/syncExtras()/syncRemovable()` — 2026-11-29
- [x] 3. Server: `CartService` per riga (piatto + opzioni), `CartController` (`options`, `DELETE ?options=`, `PUT …/replace`), `OrderController` (`lines`, `plates` ancora accettato), menu API, «I miei ordini» — 2026-11-29
- [x] 4. Sito: `utils/plateOptions.js`, store per riga (`lineQuantity`, `addConfigured`, `setLineQuantity`, `replaceLine`, `customizing`), `PlateCustomizer` in `App`, card `Plate`, borsa, `OrderSummary`, checkout, «I miei ordini» — 2026-11-29
- [x] 5. Area partner: sezione «Customisation» nel form del piatto (`partials/customization`, `jsBack/plateExtras.js`), dettaglio piatto e ordine (`<x-plate-options>`) — 2026-11-29
- [x] 6. Testi nelle 5 lingue: `site.customize.*`, `site.cartNotice.optionsChanged`, `api.cart.badOptions`, `partner.plates.custom.*` — 2026-11-29
- [x] 7. Seed: `data/extras.php`, `PlateExtrasSeeder` (dopo `MenusSeeder`), `PlateWriter` scrive `removable`, ~15% delle righe storiche personalizzate (`OrderHistorySeeder::customise`) — 2026-11-29
- [x] 8. Test: `CustomisationTest` (15), `PlateExtrasSeederTest` (4), `CatalogDataTest` (extras), `tests/js/plateOptions.spec.js` (10), fixture condivisa `tests/fixtures/plate-options.json` — 2026-11-29
- [x] 9. Verifica: PHP 403 ✓ · Vitest 446 ✓ · `route:list` ✓ · `npm run build` ✓ · prova nel browser (SQLite temporaneo, telefono 390 px e desktop): foglio, prezzo, borsa con «Edit» — 2026-11-29
- [x] 16. Borsa: le righe dello stesso piatto sempre una di seguito all'altra (ogni piatto dove è entrato per primo, riga base prima, poi le versioni in ordine di aggiunta): `groupLines` in `utils/cart.js` dentro il getter `cartLines` (borsa, riepilogo, checkout) e lo stesso ordine nello snapshot di `CartService` — 2026-11-29. PHP 407 ✓ · Vitest 458 ✓ · build ✓ · browser ✓.
- [x] 15. Limite portato a **3** versioni (`max_variants` / `MAX_VARIANTS`). Nelle card strette (< 280 px: foto < 210 px, cioè 600–630 e 900–1000 px di schermo) e solo con versioni i controlli scendono a 28 px e i margini a 8 px: container query `@container dish (max-width: 279px)` su `.dish` (Plate.css) e prop `fit` di `QuantityStepper` — 2026-11-29. PHP 406 ✓ · Vitest 456 ✓ · build ✓ · browser 320–1440 px: tutto dentro la foto (gap minimo 4 px a 900).
- [x] 14. Card divisa: «+»/stepper verde da solo in basso a destra; matita «nuova versione» fissa in alto a destra con le versioni che scendono sotto (matita a sinistra + stepper bianco). Riepilogo laterale del menu a 300 px tra 900 e 1199 px (era 340) perché la foto più bassa salga a 174 px. Limite 2 — 2026-11-29. Vitest 455 ✓ · build ✓ · browser 320/390/600/900/1000/1280 px tutto dentro la foto.
- [x] 13. Card riordinata: riga fissa in basso a destra = matita «nuova versione» + «+»/stepper verde; sopra, una riga per versione (matita + stepper bianco). Limite confermato a **2** dopo le misure (richiesta: 4) — 2026-11-29. Vitest 455 ✓ · build ✓ · browser a 390/900/1280 px.
- [x] 12. Versioni in colonna sulla card + limite di 2 versioni per piatto (`cart.max_variants`, 422 `too_many_variants`, stato «limite» nel foglio), cuore a sinistra — 2026-11-29. PHP 406 ✓ · Vitest 454 ✓ · build ✓ · browser a 390/1000/1280 px.
- [x] 11. Card: «+» veloce senza finestra + matita per il foglio (niente badge «Customisable» né «N in your bag»; chiavi tolte, aggiunta `site.customize.customise`) — 2026-11-29. Vitest 449 ✓.
- [x] 10. DB MySQL di sviluppo: `docker compose exec app php artisan migrate` + `db:seed --class=PlateExtrasSeeder` — 2026-11-29. 5.579 extra su 1.902 piatti, 184.780 ordini intatti. Il container `db` era corrotto (`RWLayer … unexpectedly nil`): eliminato e ricreato, dati salvi nel volume `deliveboo_mysql_data`. Poi l'utente ha rigenerato il DB (`migrate:fresh --seed`): il primo giro si è fermato per memoria (128 MB) dentro `ReviewsSeeder`, completato con `docker compose exec app php -d memory_limit=1G artisan db:seed`. Risultato: 184.780 ordini, 48.418 righe personalizzate, 144.000 recensioni, totali tutti coerenti.

## Regole

- **Togliere** un ingrediente è sempre gratis; si tolgono solo gli ingredienti con `plate_ingredient.removable` (default: tutti tranne gli `is_main`). Togliere **non** cambia i filtri alimentari (`Plate::freeFrom` guarda la ricetta base: contaminazione crociata).
- **Aggiungere**: solo gli extra del piatto (`plate_extras`: ingrediente del registro, prezzo per porzione, `max_quantity` 1–3). Prezzo unitario = `plates.price + Σ extra.price × porzioni`.
- Gli allergeni **derivati** dall'ingrediente dell'extra si vedono nel foglio prima di aggiungerlo («Contains: Milk»).
- Una **riga** di borsa e ordine = piatto + opzioni. Chiave canonica `options_key` (`''` = piatto come da menu), es. `r3.7|a12x2.15x1`: id ordinati, extra `idxporzioni`. La costruiscono **uguale** `PlateOptions::key()` (PHP) e `optionsKey()` (`utils/plateOptions.js`); la fixture `tests/fixtures/plate-options.json` la verifica da entrambi i lati.
- `cart_items.options` tiene solo gli id (i prezzi si leggono sempre dal DB); `order_plate.options` è la **fotografia** di nomi e sovrapprezzi pagati e `unit_price` include già gli extra: statistiche e ricavi non cambiano.
- Una riga della borsa con opzioni che il piatto non offre più: prezzata con quel che resta e `orderable: false` (blocca il checkout finché non si toglie o modifica). Riordino e merge al login la sanificano con la notice `optionsChanged`.
- Carrello locale (`CART_SERVER=false`): niente personalizzazione, il «+» aggiunge il piatto base.
- Limiti: `PlateOptions::MAX_EXTRAS` 10 e `MAX_REMOVED` 20 per riga, `PlateController::MAX_EXTRAS` 15 extra per piatto, sovrapprezzo ≤ €50.

## API

| Metodo | URL | Body / note |
|---|---|---|
| PUT | `/api/cart/items/{plate}` | `{ quantity, options?: { remove: [ingredient id], add: { extra id: porzioni } }, replace? }`; 422 `bad_options`, 422 `too_many_variants` (terza versione) |
| DELETE | `/api/cart/items/{plate}?options=<key>` | senza `options` = riga base |
| PUT | `/api/cart/items/{plate}/replace` | `{ from: <key>, options, quantity }`: «Edit» dalla borsa, somma con una riga uguale già presente |
| POST | `/api/orders` | `lines: [{ plate_id, quantity, options }]` (il vecchio `plates` = righe base); opzioni non valide → 200 `errors.plates` |

Snapshot del carrello: ogni riga ha `line` (`"{plate}:{key}"`), `options`, `options_key`, `details` (`removed`/`added` con nomi e prezzi), `unit_price`, `line_total`; `plate` porta anche `customizable`, `removable`, `extras` (per riaprire il foglio).

## Sito

- `PlateCustomizer` (globale in `App`, stato `customizing = { plate, line }`): foglio `ui-modal--sheet` sotto i 600 px, modale da 600 px, uscita con `afterAnimation`; sezioni «Leave out» (`ui-check`, «Free») e «Add extras» (`QuantityStepper` `light` con `min`/`max`); piede fisso con porzioni e **un solo** bottone primario «Add to bag · €…» / «Update bag».
- Card `Plate`, versione attuale (step 14): **in basso a destra** solo il piatto base, «+» (aggiunta veloce, nessuna finestra) che diventa lì lo stepper verde (`.dish-action`); **in alto a destra** (`.dish-custom`) la matita per una **nuova versione**, fissa, e sotto di lei le versioni personalizzate in borsa, una riga ciascuna (`.dish-row`: matita a sinistra che la rimodifica + `QuantityStepper light`, cestino all'ultima porzione; `title` della matita = le opzioni). Con almeno una versione i controlli sono da 34 px. Oltre il limite la matita in alto apre il foglio con l'avviso.
- **Misure** (Playwright sul menu): altezza della foto 216 px a 320, 269 a 390, 198 a 600, 159 a 900 con il riepilogo da 340 px, 194 a 1000, 245 a 1200, 275 da 1300. Spazio necessario con 2 versioni: 12 + 110 (matita + 2 righe) + spazio + 34 («+») + 12 ≈ 172 px. Per questo tra 900 e 1199 px il riepilogo laterale (`RestMenu.css`, `.rest-layout`) è largo 300 px: la foto più bassa diventa 174 px (6 px tra versioni e «+»). 3 versioni servirebbero ~210 px: non ci stanno a 600 (198) né a 900 (174).
- Limite **3 versioni personalizzate** per piatto e per carrello (era 2 fino allo step 14) (`config/cart.php` `max_variants`, specchio `MAX_VARIANTS` in `utils/plateOptions.js`; il piatto base non conta): `CartService` rifiuta la terza con 422 `too_many_variants`; riordino e merge al login tengono le prime 3 (notice `optionsChanged`). Con 3 versioni la matita in fondo apre il foglio in stato «Limit reached» (testo `site.customize.limitText`, «View your bag» / «Close»); le matite delle versioni restano modificabili.
- (Storico) Card `Plate` (rivista il 2026-11-29 su richiesta): il «+» aggiunge **subito** il piatto come da menu, senza finestra, e diventa lo stepper della sola riga base; accanto, sui piatti personalizzabili, un bottone tondo secondario con la **matita** (`Icon name="edit"`, `aria-label` «Customise … and add it to your bag», tooltip «Customise») che apre il foglio. Niente badge né etichetta testuale: la matita basta e non affolla la card. Le righe personalizzate si gestiscono nella borsa.
- Borsa e `OrderSummary`: una riga per configurazione con le opzioni sotto il nome, stepper per riga (`setLineQuantity`), link «Edit» che riapre il foglio sulla riga (`replaceLine`).

## Problemi aperti / note di lavoro

- La mail di conferma non elenca le righe (non lo faceva neanche prima): resta solo il totale.

- Misure con 3 versioni (step 15): servono 12 + 34 + 3 × 38 + 4 + 34 + 12 = 210 px di foto con controlli da 34 px; la foto è più bassa solo a 600–630 px (198–208) e 900–1000 px (174–209). Lì (card < 280 px) i controlli da 28 px e i margini da 8 px portano il fabbisogno a 172 px, sotto i 174 px della foto più bassa. Si usa una container query sulla card perché le media query del progetto hanno solo i breakpoint fissi 600/900/1200.
