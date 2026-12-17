# Promozioni Foodsy: contesto di ripresa (aggiornato 2026-12-17)

> Serve a riprendere il lavoro a finestra di contesto pulita. Specifica completa: `.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md`
> (§2 architettura, §3 DB, §4 segmenti, §5 backend, §6 area partner, §7 sito, §8 metriche, §9 dati demo, §13 sequenza).
> Piano di lavoro con le fasi e gli step tuoi (👤): `~/.claude/plans/crea-un-piano-step-recursive-karp-of-6ef8093c-4255-4933-9b66-9963cc292321.md`.

## Regole di lavoro concordate con il proprietario
- Si lavora **su `main`**, un commit per ogni parte (separate concerns), messaggio che spiega cosa è stato fatto, con la riga
  `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`. **Push solo quando il proprietario lo chiede** (di solito lo dice a fine step).
- A fine di ogni step: aggiorna il piano (`[x]`, data, note nello «Stato» di `PROMOTIONS_IMPLEMENTATION_PLAN.md` e riga di avanzamento nel piano di lavoro)
  e dai al proprietario un **report atecnico, semplicissimo, massimo ~70 token**.
- Ogni azione che richiede il proprietario (GitHub, server) è uno step 👤 con istruzioni dettagliate: ci si ferma.
- Nessun deploy, cron o modifica alla produzione senza richiesta esplicita. Mai `migrate` o dati sul server senza backup.
- Risposte brevi, in italiano, atecniche; niente cicli di analisi inutili.

## Ambiente
- Sul Mac **non c'è PHP né node installato** (Docker: `node:22` per `npm ci && npm run build && npm run test:js`, sorgenti dal tar come sotto). Docker c'è. I test PHP si eseguono in un container `composer:2` (PHP 8.5):
  1. `tar --exclude=.git --exclude=node_modules --exclude=.DS_Store --exclude=vendor -cf /Users/filippo.milzagmail.com/foodsy-src.tar .`
  2. `docker run --rm -d --name foodsy-ci-check -v /Users/filippo.milzagmail.com/foodsy-src.tar:/src.tar:ro composer:2 sh -c 'mkdir /work && tar -xf /src.tar -C /work && cd /work && composer install --no-interaction --no-scripts --prefer-dist -q > /tmp/inst.log 2>&1; cp -n .env.example .env; php artisan key:generate -q; php artisan package:discover -q; echo READY > /tmp/ready; sleep 3000'`
     (installazione ~3 min, **dentro** il container: con la cartella montata è lentissima). Poi `docker exec foodsy-ci-check cat /tmp/ready`.
  3. Dopo una modifica: `docker cp <file> foodsy-ci-check:/work/<file>` e `docker exec foodsy-ci-check sh -c 'cd /work && php artisan test --filter=...'`; suite completa ~1 min.
  4. A fine: `docker rm -f foodsy-ci-check; rm -f /Users/filippo.milzagmail.com/foodsy-src.tar`.
- Il seed `full` in SQLite nel container impiega ~8 min (`SEED_AS_OF=2026-11-23`, `DB_CONNECTION=sqlite DB_DATABASE=/work/database/f.sqlite`).
- Mai uscire dal progetto con path temporanei: file di lavoro in `/private/tmp/claude-501/s/617750828117/scratchpad`.
- Il `git fetch` fallisce per un ref rotto `refs/remotes/origin/main 2` (preesistente); `git push origin main` funziona.
- Test già esistente forse instabile: `CustomerOrdersTest` («my orders is paginated…») è fallito una volta in una corsa completa, poi mai più.

## Produzione (Hetzner) — non toccare senza chiedere
- Prod = Hetzner (non più Northflank). Runbook: `deploy/README.md`. Release: GitHub Actions `cd-release` da `main` (+ approvazione environment `production`), timer sul server ogni 5 min.
- Cron dei dati demo sul server: `foodsy-cron.timer` (04:23 Zurigo, `deploy/scripts/foodsy_cron.sh`), già installato dal proprietario. `DEMO_DATA_REFRESH=false` oggi sul server;
  la generazione è stata recuperata a mano fino al 16/12; `every_place` corretto in codice (`6fb760b`), **da rilasciare**.
- `DEMO_VISITOR_CLEANUP=true` sul server: con il refresh acceso il cron notturno cancellerebbe gli account visitatore inattivi >90 giorni. Prima vedere `foodsy:demo:visitors --dry-run`.
- Le migration delle promozioni (2) vanno applicate sul server **solo al rilascio finale, dopo backup** (`mysql_backup.sh`); sono additive.

## Stato dei commit su `main` (da `1fe3094`)
Pushati: P1 (config + 2 migration + 3 modelli), P2 (motore, calendario, `servedAt`), P3 (`Audience`, `segment-examples`) fino a `a52045b`.
**Non pushati**: `65de1fb` (Pricing), `feb1547` (ordine con promozioni), il commit di questo file e quello del carrello (P5). Il proprietario deve dire «push».

## Cosa esiste (fatto e testato; suite 610 passati (Vitest 474), 1 saltato)
| Pezzo | File | Note |
|---|---|---|
| Config | `config/promotions.php` | soglie segmenti, range % (1–90), orizzonte 7 giorni |
| Tabelle | migration `2026_12_18_000000_create_promotions_tables`, `…_010000_add_discount_to_orders_and_order_plate` | `promotions`, `promotion_targets` (UNIQUE su `target_key` derivata `p:<id>`/`c:<corso>`: scostamento dal piano), `promotion_redemptions`; `orders.subtotal/discount`, `order_plate.discount/promotion_id` |
| Modelli | `app/Promotion.php`, `PromotionTarget.php`, `PromotionRedemption.php` | `status`, contatori, `activated_at`, `restaurant_id`, `demo_key` **non fillable**; `Promotion::state($now)`, `scopeLiveAt`, `isFrozen`; `Restaurant::promotions()`, `Order::redemptions()` |
| Partenza | `App\Restaurants\OpeningSchedule::departure()`/`servedAt()` | regola unica estratta da `OrderController`; le promo si valutano sulla **partenza** |
| Calendario | `App\Promotions\PromotionSchedule::isWithin` | UTC date, maschera giorni (bit0 = lunedì), fascia in ora di Zurigo, oltre mezzanotte = giorno di inizio |
| Motore | `App\Promotions\PromotionEngine`, `Quote` | puro, in centesimi; per riga la promo migliore (parità: id più basso), base **senza extra**; promo d'ordine (amount_off, percent scope order) al massimo una, dopo gli sconti di riga; cumulabilità; budget; limiti; minimi con hint; `applied[]` ha `id,label,amount,eligible`; accetta `$segments` come lista o **Closure** (`Audience::qualifier`) |
| Segmenti | `App\Promotions\Audience` | per ristorante, solo clienti loggati, ordini `paid` non annullati; `qualifier`, `segmentsOf`, `counts`, `examples` (solo account con `demo_key`), `spendCutoffs` (cache); comando `foodsy:segment-examples {slug?} {--customer=} {--limit=}` |
| Prezzi | `App\Promotions\Pricing::quote($restaurant, $lines, $customer, $servedAt, $now, $promotions?, $email?)`, `livePromotions`, `usedBy` | **unico punto** che prepara il motore; `$lines` = `[['plate'=>Plate,'options'=>PlateOptions,'quantity'=>int], …]` (come in `OrderController`) |
| Ordine | `Api\OrderController::store` | importo = quote lato server; `expected_total` opzionale → 200 `{errors:{total}, quote}`; promo bloccate con `lockForUpdate` e ricalcolate (pending contano nei limiti); `orders.subtotal/discount`; `order_plate.discount/promotion_id`; redemption `pending` → `paid` (+`first_order`, contatori) dopo l'addebito; pagamento rifiutato = redemption cancellate; stringa `api.order.totalChanged` in 5 lingue |
| Carrello | `CartService::snapshot(..., ?$at)`, `CartController::quote`/`at()` | `pricing` nel carrello e per riga; `POST /api/cart/quote` per `CART_SERVER=false` |
| Menu e offerte | `App\Promotions\Deals`, `Api\DealController`, `RestaurantController@restMunu` | `promotions`+`promo` nel menu, `deal` nelle card, `GET /api/deals` |
| Test | `tests/Feature/Promotions/*` (+ `PromotionCartTest`) (Schema, Schedule, ServedAt, Engine, Audience, SegmentExamplesCommand, Order) | |

Misure sul seed full (33 locali di Federico): regular min 98/media 131, frequent 15/36, occasional 66/127, lapsed 202/264, top_spenders 55/87, low_spenders 137/216 (= §4.2).

## Prossimi step (dal piano §13) — nell'ordine
- ~~**14 (P5) Carrello**~~ FATTO 2026-12-17 (vedi piano, step 14): `CartService::snapshot` prezzato con `Pricing` (`pricing` nel JSON del carrello: righe con sconto, totale, `applied`, `hints`), parametro `at` (partenza scelta, ignorata se non valida con `OpeningSchedule::servedAt`) sulle rotte `/api/cart*`, endpoint **preventivo** (quote), nota `promoEnded`; `PromotionCartTest`; riordino (`CartService::reorder`) coerente. Regole del carrello in `AGENTS.md` (riga «Carrello»): risposte sempre col carrello intero `{cart, notices}`, throttle su contatore proprio.
- ~~**15 (P6)**~~ FATTO 2026-12-17: `restMunu` (menu ristorante) con prezzi scontati/`deal`, `GET /api/deals` per la home; `PromotionMenuTest`, `DealsTest`.
- ~~**16–17 (P7)**~~ FATTI 2026-12-17 (elenco, azioni, policy, `PromotionSummary`, form, preset, `reach`). **Prossimo: 18 (verifica UX §6.4: richiede un browser, da fare col proprietario o con screenshot)** area partner (Blade): elenco/azioni, form a due livelli, `PromotionPolicy` (abilità `manage`, come `RestaurantPolicy`), `StorePromotionRequest` (default server, valori 1–90%, target dello stesso ristorante), preset, `reach` (usa `Audience::counts`), regole **congelate dopo il primo utilizzo**.
- ~~**18–20 (P8)**~~ 19–20 FATTI 2026-12-17 (18 = verifica UX, da fare in browser col proprietario); era: sito Vue (stringhe in 5 lingue in `strings.json`, un solo CSS per classe, ecc. — vedi `AGENTS.md`): home «Offerte», card, prezzi barrati, borsa/checkout (`expected_total`, `scheduled_for`), ricevuta, «I miei ordini».
- ~~**21 (P9)**~~ FATTO 2026-12-17 (`PromotionMetrics`, pagina risultati, ordine partner, email; resta `promotion_stats` oltre 36 mesi → step 22). **22 (P10)** `App\Demo\Campaigns` (campagne demo sullo storico, reversibili, continuità col cron, potatura). **23–24 (P11)** suite temporale (8 anni). **25 (P12)** documentazione: `dev/mappa.html` (solo blocco DATI, una riga `F(...)` per ogni file nuovo, anche per questo file), `AGENTS.md` (righe «Dove mettere cosa» per le promozioni + trappole), `README.md`. **26–28 (P13)** verifica finale.
- Poi fase 3 (👤): PR/CI, backup + `migrate --force` sul server, `cd-release`, deploy, applicazione campagne demo, prova a mano (Federico crea una promo → home «Offerte» → Mario ordina con sconto).

## Decisioni da ricordare
- `orders.price` = importo addebitato (netto); `orders.subtotal` null = ordine antico; le statistiche esistenti restano giuste.
- Promo su piatti: base senza extra; arrotondamento half-up per porzione in centesimi.
- Regole di una promo con utilizzi: congelate (solo nome, fine, limiti, stato modificabili).
- Il client non manda mai id di promo né importi di sconto. Il totale visto (`expected_total`) è solo un controllo.
- `POST /api/orders` risponde sempre 200 (anche con errori): non trasformarlo in 422.
