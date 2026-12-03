# Piano: riordina in un clic («Order again»)

> **Come riprendere**: leggi prima la sezione **Stato** qui sotto. Ogni step completato è spuntato `[x]` con data e note;
> uno step iniziato e non finito resta `[ ]` con «in corso: …». Si lavora in ordine, uno step alla volta, e questo file
> si aggiorna **prima** di passare allo step successivo. Branch: `feat/saved` (al momento dell'avvio).

## Stato

- [x] 1. Creare `.claude/plans/PIANO_RIORDINO.md` + memoria — 2026-11-25
- [x] 2. Server: `CartException` nuove costanti, `CartService::reorder`, `CartController@reorder`, rotta, stringhe `api.cart.*` — 2026-11-25. Note: `CartService::reorder` restituisce `{cart, notices}`; notices non salvate sul carrello; rotta nel gruppo `cart` con `auth:sanctum` in più.
- [x] 3. Test PHP `ReorderTest` verdi — 2026-11-25. `tests/Feature/Api/ReorderTest.php`: 10 test verdi (401, 404 spento, 404 altrui, riempimento, removed, pricesChanged, 409+replace, nothing_left, bannato, limiti).
- [x] 4. `/api/me` → `last_order` + test `MeTest`; `Payment` ricarica l'utente dopo il successo — 2026-11-25. `MeController::lastOrder` (ultimo ordine con ristorante esistente, solo clienti); 2 test nuovi in `MeTest` (9 verdi); `Payment` chiama `loadUser` dopo il successo se loggato.
- [x] 5. Sito: `api/cart.js` `reorderCart`, azione store `reorder`, stato `reorderAsk`, `utils/reorder.js` `startReorder` — 2026-11-25. `reorderCart` in `api/cart.js` (+ barrel), azione `reorder` (coda, chiave `reorder:{id}`, retry 419), mutations `askReorder`/`closeReorder`, `reorderAsk` escluso da localStorage, `utils/reorder.js` esportato da `utils/index.js`.
- [x] 6. `components/ReorderConfirm` montato in `App`, stringhe `site.reorder.*`, `cartNotice.pricesChanged` — 2026-11-25. Componente globale (legge `reorderAsk` e `serverCart` dallo store, nessuna prop), montato in `App.vue`; focus restituito all'opener; CSS copiato da `Warning`.
- [x] 7. `MyOrders`: bottone «Order again» con `startReorder` — 2026-11-25. `router-link` → `<button>` (`orderAgain`, stato `reordering` per disabled/aria-busy); la modale è quella globale.
- [x] 8. `AccountMenu`: voce «Order again · ristorante» + animazione fade-in/fade-out 0,2 s — 2026-11-25. Voce `<button>` dopo «My orders» (icona nuova `repeat` in `icons.json`, sottotitolo col ristorante, stringhe `account.orderAgain*`); `summary @click.prevent="toggle"`, `close()` con `account-panel--leaving` + `afterAnimation`; CSS `ui-fade-in`/`ui-fade-out` con `--duration-overlay`.
- [x] 9. `MenuMobile`: account prima dei link ospite, via «Add your restaurant», `drawer-foot` ultimo — 2026-11-25. Blocco `drawer-account` spostato prima di `drawer-nav`; voce «Order again» (`drawer-button`, ex `drawer-logout` nel CSS; la classe `drawer-logout` resta come aggancio dei test); `PAGE_LINKS` = solo «Log in» (stringa `nav.addRestaurant` resta: la usa il Footer).
- [x] 10. Test JS (store, utils, MyOrders, AccountMenu, MenuMobile) verdi — 2026-11-25. 425 test Vitest verdi: nuovi in `cartServer.spec.js` (azione `reorder`), `myOrders.spec.js` (3 rami), `account.spec.js` (menu: fade, voce, conferma; drawer: ordine blocchi, niente «Add your restaurant»; `ReorderConfirm`); `reviews.spec.js` adeguato al nuovo bottone.
- [x] 11. Documentazione: `AGENTS.md`, `.claude/plans/PIANO_CARRELLO.md`, `README.md`, `dev/mappa.html` (solo DATI) — 2026-11-25. AGENTS (riga Carrello + menu account/drawer), README (API + funzioni), riga R nel registro di `.claude/plans/PIANO_CARRELLO.md`, 8 righe `F(...)` in `dev/mappa.html`.
- [x] 12. Verifica finale: `php artisan test`, `npm run test:js`, `route:list`, `npm run build` — 2026-11-25. PHP 372 ✓ · Vitest 425 ✓ · `route:list` 89 rotte ✓ · `npm run build` ✓. Da fare a mano: prova nel browser con Mario Rossi (non ancora fatta).

## Problemi aperti / note di lavoro

_(nessuno)_

## Contesto
In «I miei ordini» (`pages/MyOrders`) il bottone «Ordina di nuovo» oggi è solo un `router-link` al menu del ristorante: il cliente deve rimettere a mano ogni piatto. I dati ci sono già (`order_plate` con `quantity`, carrello persistente in DB con `CartService` unico scrittore). Obiettivo: un clic → la borsa contiene i piatti di quell'ordine (prezzi **attuali**) → si apre `/your-cart`.

Scelte dell'utente:
- Borsa vuota → riempie subito. Borsa con piatti (qualsiasi ristorante) → modale di conferma «Sostituire la borsa con quest'ordine?» (Sostituisci / Annulla).
- Dopo il riempimento → pagina borsa (`name: 'cart'`).

## Server

**Rotta** (`routes/api.php`, nel gruppo `cart` già con `cart.token` + `active` + `throttle:120,1,cart`):
`Route::post('/reorder/{order}', 'reorder')->whereNumber('order')->middleware('auth:sanctum');`
(fuori dal gruppo con `cart.server` off risponde già 404 grazie a `cart.token`).

**`Api\CartController@reorder(Request, int $order)`**: valida `replace` (`sometimes|boolean`); `Order::where('user_id', $user->id)->findOrFail($order)` (ordine altrui = 404, non si rivela); `findOrCreate` del carrello; `CartService::reorder(...)`; `CartException` → `answer($request, $cart->fresh(), $e)`; successo → `answer($request, $cart, notices: $notices)`.

**`CartService::reorder(Cart $cart, Order $order, bool $replace): array{cart, notices}`** dentro `write()` (transazione + lock, rollback se eccezione → borsa intatta):
1. righe dell'ordine: `$order->plates` (già `withTrashed`), raggruppate per `plate_id` sommando `pivot->quantity`;
2. se il ristorante rifiuta ordini (`restaurantRefusesOrders`) → `CartException(NOT_ACCEPTING, 422, __('api.order.notAccepting'))`;
3. piatti `trashed()` o `! isOrderable()` → saltati, nomi in `removed`;
4. nessuna riga ordinabile → nuova `CartException::NOTHING_LEFT` (422, `api.cart.nothingToReorder`);
5. carrello con righe e `! $replace` → nuova `CartException::NOT_EMPTY` (409, `api.cart.notEmpty`);
6. `items()->delete()`, poi crea le righe con le quantità limitate come in `import()` (`max_quantity`, `max_portions`);
7. notices restituite (non salvate sul carrello): `removed` (esiste già, `:plates`) e nuova `pricesChanged` se qualche `pivot->unit_price` ≠ `plate->price`.

Riusa: `write()`, `restaurantRefusesOrders()`, `Plate::isOrderable()`, `snapshot()`, `answer()`.

## Sito

- `resources/js/api/cart.js`: `reorderCart = async (orderId, replace) => (await axios.post(\`/api/cart/reorder/${orderId}\`, { replace })).data` (+ export in `api/index.js` se lo usa il barrel).
- `resources/js/store.js`, in `createCartActions`: azione `reorder(context, { orderId, replace })` → `await loading`; se `cartMode !== "server"` ritorna `{ ok: false, code: "local" }`; `canWrite`; `queue.push("reorder", job)` **senza reset** (parte dopo le scritture in viaggio, i loro override si chiudono da soli). Il job: chiamata con il retry 419 come `send`, `applyCart` della risposta (notices incluse → `CartNotice`); errore `cart_not_empty` → `applyCart` + `{ ok: false, code }` (nessuna notice); altri errori → `failed(context, error)` (mostra il messaggio `server` già tradotto) + `{ ok: false }`. Ritorna `{ ok: true }`.
- Nuovo componente `resources/js/components/ReorderConfirm/` (`.vue` / `.logic.js` / `.css` / `index.js`, export in `components/index.js`): modale centrata con le primitive `ui-modal-backdrop` / `ui-modal` / `ui-modal--leaving` e chiusura con `afterAnimation` (come `Warning`), `role="alertdialog"`, focus sul primario, Esc/clic fuori = annulla. Props `restaurant` (nome del ristorante dell'ordine), `cartRestaurant` (nome di quello in borsa); emette `confirm` / `close`. Testo diverso se stesso ristorante o altro.
- `pages/MyOrders`: il `router-link` «Ordina di nuovo» diventa `<button>` (`ui-btn--outline ui-btn--sm`, `:disabled`/`aria-busy` mentre lavora, stessa icona) che chiama `startReorder` (vedi sotto: borsa vuota → riempie e apre la borsa; borsa piena → `ReorderConfirm` globale; modalità locale → menu come oggi).

## Riordino dal menu account (richiesta aggiuntiva)

**Flusso condiviso** (perché la conferma deve funzionare anche dall'header, fuori da «I miei ordini»):
- `ReorderConfirm` si monta **una volta in `App.vue`** (accanto a `CartNotice`), aperto da stato store `reorderAsk` (`{ orderId, restaurant }` o `null`, escluso da localStorage nel `reducer` di `persisted`), mutations `askReorder` / `closeReorder`. Alla conferma: `dispatch("reorder", { replace: true })` → `$router.push({ name: "cart" })` → chiude.
- Funzione `startReorder({ store, router }, { orderId, restaurant })` in `resources/js/utils/reorder.js` (export in `utils/index.js`): modalità locale → menu del ristorante; `cartCount > 0` → `askReorder`; altrimenti `reorder` con `replace: false`, `ok` → borsa, `cart_not_empty` → `askReorder`. La usano `MyOrders`, `AccountMenu`, `MenuMobile` (MyOrders quindi non ha più la modale propria).

**Dati**: `MeController::payload` aggiunge `last_order` (solo clienti): ultimo ordine con `restaurant_id` non nullo → `{ id, restaurant: { name, slug } }`, altrimenti `null`. Dopo un pagamento riuscito `Payment` fa `dispatch("loadUser")` così la voce indica il nuovo ultimo ordine.

**`AccountMenu`** (desktop): nuova voce, solo clienti con `user.last_order`, subito dopo «My orders»: `<button class="account-item">` icona `repeat`/`receipt` (verificare in `icons.json`, aggiungere il path se manca) + «Order again» e sotto, in piccolo, il nome del ristorante (`account-item-sub`). Clic → chiude il menu, poi `startReorder`.

**Animazione del menu a tendina** (stessa delle modali desktop): apertura `ui-fade-in` 0,2 s (`--duration-overlay`, `--ease-enter`) al posto di `ui-rise-in`; chiusura con fade-out: `close()` aggiunge `account-panel--leaving` (`animation: ui-fade-out var(--duration-overlay) var(--ease-exit) forwards`), aspetta `afterAnimation(panel)` di `utils/overlay.js`, poi `details.open = false` e toglie la classe. Il clic sul `summary` diventa `@click.prevent="toggle"` (apre subito / chiude con fade), così anche il toggle nativo passa dall'uscita animata; Esc, clic fuori, clic su una voce usano lo stesso `close()`. Solo `opacity` (regola del design system); `prefers-reduced-motion` già gestito dai token se lo è per le modali.

**`MenuMobile`** (sotto 600 px):
- ordine verticale: prima il blocco account (`drawer-account`: «Signed in as», My orders, nuova voce «Order again · ristorante», Saved, impostazioni, avatar, area, Log out), poi i link condivisi con gli ospiti (cucine, preferiti, ristoranti, borsa, e «Log in» per gli ospiti);
- tolta la voce `nav.addRestaurant` («Add your restaurant») da `PAGE_LINKS` (solo nel drawer: la CTA del footer/home resta);
- ultimo elemento: `drawer-foot` con l'avviso «Own a restaurant? Reach new guests every day.» (`drawer.note`) e il suo bottone «Partner with Foodsy»; separatore/spaziatura del blocco account da aggiustare in `MenuMobile.css` dopo lo scambio d'ordine.
- Se `nav.addRestaurant` non è più usata altrove, rimuoverla da `strings.json` (`StringKeysTest` / `LocaleTest`).

## Testi (`resources/js/utils/strings.json`, 5 lingue)
- `site.account.orderAgain` («Order again»), `site.account.orderAgainFrom` (`:restaurant`, per l'aria-label)
- `site.reorder.title`, `site.reorder.textSame` (`:restaurant`), `site.reorder.textOther` (`:current`, `:restaurant`), `site.reorder.confirm`, `site.reorder.cancel`, `site.reorder.working` (sr-only)
- `site.cartNotice.pricesChanged`
- `api.cart.notEmpty`, `api.cart.nothingToReorder` (accanto a `api.cart.tooMany`)

## Test
- PHP `tests/Feature/Api/ReorderTest.php` (stile `CartTest`, `withCredentials()->withHeader('Referer', …)`): ospite 401; ordine di un altro cliente 404; borsa vuota riempita con le quantità dell'ordine; piatto eliminato/non disponibile saltato + notice `removed`; prezzo cambiato → `pricesChanged`; borsa piena senza `replace` → 409 e borsa invariata; con `replace` → sostituita; nulla di ordinabile → 422 invariata; ristoratore bannato → 422; limiti `max_quantity`/`max_portions`; `CART_SERVER=false` → 404.
- PHP `MeTest`: `last_order` per il cliente, `null` per ristoratore/admin e per cliente senza ordini.
- JS: account menu (voce visibile solo con `last_order`, clic → `startReorder`; chiusura con classe `--leaving` poi `open = false`); MenuMobile (blocco account prima dei link, niente «Add your restaurant», `drawer-foot` ultimo); `utils/reorder` (tre rami).
- JS: `tests/js/cartServer.spec.js` azione `reorder` (ok, 409, errore); `tests/js/myOrders.spec.js` aggiornare il test del link «again» → bottone: borsa vuota → POST e push a `cart`; borsa piena → modale → conferma con `replace: true`; modalità locale → menu.

## Documentazione
- `AGENTS.md`, riga **Carrello**: `POST /api/cart/reorder/{order}` (`CartService::reorder`, conferma `ReorderConfirm` da «I miei ordini»).
- `.claude/plans/PIANO_CARRELLO.md`: voce «Riordina» nello stato; `README.md` se elenca le funzioni; `dev/mappa.html` (solo blocco DATI): riga `F(...)` per `components/ReorderConfirm` e nota/arco MyOrders → cart.

## Verifica
`php artisan test` · `npm run test:js` · `php artisan route:list` · `npm run build`. Manuale (cliente demo Mario Rossi): «I miei ordini» → «Ordina di nuovo» con borsa vuota → si apre la borsa con i piatti; con borsa piena → modale → Sostituisci; ordine con un piatto ritirato → notice.
