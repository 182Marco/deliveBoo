# Piano «Closed» e partenza degli ordini — file di avanzamento

> File solo di sviluppo. Per riprendere con contesto azzerato: leggere **Regole**, poi **Stato**.
> Legenda: ✅ fatto e verificato · ⬜ da fare · ⚠️ decisione.

## Stato / punto di ripresa
- **Ultimo aggiornamento**: 2026-11-28 — lavoro completato, non committato (branch `feat/saved`).
- Prossimo step: nessuno; commit solo se richiesto.

## Richiesta (utente, 2026-11-28)
1. Togliere la sezione dei notturni («Open now») in cima alla home.
2. Pagina ristorante: etichetta «chiuso» (5 lingue, design system) quando il locale è fuori orario; si può ordinare lo stesso.
3. Borsa, per tutti e in tutti i casi: l'ordine parte appena confermato, oppure all'apertura se il locale è chiuso; bottone per programmare la partenza da oggi fino a 7 giorni.

## Regole e decisioni
- Gli orari sono ora di Zurigo (`Restaurant::TIMEZONE`), weekday 0 = lunedì, chiusura <= apertura = dopo mezzanotte. Regola in SQL: scope `Restaurant::openAt`; sugli orari caricati: `App\Restaurants\OpeningSchedule`. `OpeningScheduleTest` verifica che diano lo stesso risultato.
- ⚠️ Un ristorante senza righe in `opening_hours` è **sempre aperto** (niente dichiarato = niente di chiuso, nessuna etichetta).
- Slot: quarti d'ora dell'orologio locale, strettamente nel futuro, a locale aperto (apertura inclusa, chiusura esclusa), fino a adesso + 7 giorni. `/departures` elenca **ogni** giorno da oggi a oggi + 7 (8 giorni), quelli chiusi senza slot (nel foglio sono disattivati con «Closed»).
- ⚠️ La scelta sta nello store (`departure` = `{ slug, at }`, persistita in localStorage come il resto) e non nel carrello del server: funziona anche con `CART_SERVER=false`. Una scelta di un altro ristorante, passata o non più prenotabile viene ignorata/dimenticata.
- `orders.scheduled_for` (UTC, nullable, non fillable) lo scrive solo `Api\OrderController`: scelta valida → quella; scelta già passata mentre si pagava → come senza scelta; senza scelta → null se aperto, altrimenti la prossima apertura; scelta chiusa, oltre 7 giorni o non data → `errors.scheduled_for` (200 + `{errors}`, nessun addebito).
- «Closed» usa `ui-badge--saffron` (nuova variante in `ui.css`: `--saffron` = attenzione, non errore).
- Sezione «Open now» rimossa: `TopRated` e `Home` tornati come prima, tolti `Home.utils.js`, `fetchOpenNow`, `?open=now`, `site.openNow.*`, `openNow.spec.js`. I dati notturni del seed restano.

## Passaggi
- ✅ 1 Rimozione «Open now» (front, API, stringhe, test).
- ✅ 2 `OpeningSchedule` + `opening` nel menu + `GET /api/restaurants/{slug}/departures` + migration `scheduled_for` + `OrderController`.
- ✅ 3 Stringhe in 5 lingue: `site.menu.closed|opensAt|closedOrder`, `site.departure.*`, `partner.orders.departure|asap|leaves`, `api.order.badDeparture`.
- ✅ 4 Sito: badge e fact nella pagina ristorante, `DepartureBox` nella borsa e (sola lettura) nel checkout, `DepartureModal`, `scheduled_for` nel payload.
- ✅ 5 Area partner: partenza nel dettaglio e nell'elenco ordini.
- ✅ 6 Test: `OpeningScheduleTest` (8), `departure.spec.js` (10), aggiornati `cart.spec.js` e `payment.spec.js`. `php artisan test` 384 verdi, `npm run test:js` 435 verdi, `npm run build` ok, `route:list` ok, migration applicata al DB di sviluppo.
- ✅ 7 Verifica visiva (Playwright, 1280 e 390 px) su un locale chiuso: hero con «Closed · Opens today at 19:00», borsa, foglio, checkout; nessun errore in console.
- ✅ 8 Documentazione: AGENTS, README, mappa (blocco DATI), questo file, `.claude/plans/PIANO_ORARI_NOTTE.md`.
