# Dati demo: come funzionano (riassunto)

Dettaglio completo: `.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md` §9. Comandi: tab «Comandi Laravel» di `dev/mappa.html`.

## Idea
Il DB demo non si ricrea: lo storico resta e **avanza** ogni giorno. Una riga con `demo_key` è del sistema demo, una con `demo_key` null è di una persona e l'automazione non la tocca mai (ogni modifica passa da `App\Demo\DemoRows`).

## Ciclo di vita
| Passo | Comando | Note |
|---|---|---|
| Primo popolamento di un DB vuoto | `foodsy:demo:install --profile=… [--as-of=…]` | scrive il marcatore `install` |
| DB già seminato | `foodsy:demo:adopt [--dry-run]` | marca le righe esistenti, mai in production |
| Ogni giorno | `foodsy:cron` | giorni mancanti (`Continuation`), campagne (`Campaigns`), aggregati, ogni 7 giorni congelamento e potatura oltre 36 mesi |
| Salute | `foodsy:demo:status` | exit 1 se un invariante fallisce |
| Campagne | `foodsy:demo:campaigns [--rollback]` | prezza lo storico con il motore vero; reversibile |

## Campagne demo
6 locali del ristoratore demo; una campagna ogni 42 giorni di 21 o 28 giorni, più una «stagionale» in pausa. Gli ordini demo dentro la finestra sono prezzati da `PromotionEngine` (segmenti calcolati sugli ordini precedenti): l'offerta riduce il prezzo, **non aumenta le vendite**. I risultati oltre i 36 mesi restano in `promotion_stats`.

## Regole da non rompere
- Date solo relative alla `Timeline` (mai assolute nei seeder).
- Un seeder nuovo che scrive `users`, `restaurants`, `plates`, `orders`, `reviews` imposta la `demo_key` (`App\Demo\DemoKeys`).
- Mai `truncate`, `migrate:fresh` o `db:wipe` in `app/Demo`.
- I dati demo non si aggiornano mai dentro una richiesta HTTP.
- Test lunghi: `php artisan test --group=time-travel` (`TIME_TRAVEL_YEARS`, default 2).
