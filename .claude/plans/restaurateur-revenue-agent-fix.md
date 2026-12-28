# Assistente del ristoratore: analisi del fatturato affidabile e allineata a quella admin

Avviato 2026-12-28. Stati: `[ ]` da fare · `[~]` in corso · `[x]` fatto e verificato.

## Contesto
L'admin ha tool calcolati dal server (`partner_concentration`, `simulate_fees`) e una struttura di risposta fissa. Il ristoratore
ha solo `run_sql` e un paragrafo di prompt («PROMOTION ADVICE»): ogni analisi dipende da SQL scritto dal modello, sotto RLS,
con timeout di 8 s, al massimo 500 righe / 24 000 byte per risultato. Segnalati: timeout sulla segmentazione clienti, promozioni
tagliate da un `UNION ALL … LIMIT 250`, confusione `subtotal`/`price`.

`<EsempioAdmin>` è citato nella richiesta ma **non è allegato**: fa fede la descrizione della sezione 3 (parti e conteggi di parole).

## Diagnosi iniziale
- Path: prompt `app/Agent/Prompt/PromptBuilder.php` · ciclo `app/Agent/AgentRunner.php` · esecutore `app/Agent/Sql/SqlExecutor.php`
  · viste/RLS `app/Agent/Schema/{Manifest,SchemaBuilder}.php` · tool `app/Agent/Tools/*` · limiti `config/agent.php`.
  Nessun validatore di output lato server (scelta del 2026-12-22): struttura e lunghezza sono solo istruzioni del prompt.
- `price` = pagato (piatti al netto degli sconti; la consegna non è mai addebitata). `subtotal` = piatti prima degli sconti,
  **NULL** sugli ordini senza promozione (174k su 184k nel DB full). Gli sconti «sull'ordine» non sono ripartiti sulle righe.

## Passi
1. [x] **Indagine codebase.** Path, limiti e semantica annotati sopra. Limiti ristoratore: `statement_timeout` 8 s, 500 righe,
   24 000 byte per risultato, 12 statement, 13 round, 50 s a risposta; `work_mem` 8 MB. Lingua: solo istruzioni del prompt.
   Le query fallite citate non sono nei log locali (`agent_query_logs`): riprodotte le stesse forme.
2. [x] **Indici ed EXPLAIN** (copia del DB full: 184k ordini, proprietario con 33 locali e 174k ordini).
   `run_sql`, `EXISTS` correlato: timeout. CTE `min(created_at)` + join sulle viste: **timeout anch'essa**. Causa:
   `agent.customer_ref` ~26 µs/riga (4,9 s su 184k; HMAC puro 1,8 µs). Una passata con `min(..) OVER`: 5,1 s.
   SQL del tool sulle tabelle: 0,1–2,2 s, usa `(restaurant_id, created_at)` e `order_plate(order_id, …)`: nessuna migration.
3. [x] **Tool `revenue_opportunities`** (`RevenueOpportunities`, `RevenueOpportunitiesTool`, `AgentRunner`). Sul caso peggiore:
   90 giorni 3,1 s, 365 giorni 7 s, ~18 KB, picco < 60 MB. Finestra 90 → 365 giorni sotto i 30 ordini. Dettaglio per i 6
   locali maggiori (4 promozioni ciascuno), gli altri una riga con il numero di promozioni: dichiarato in `omitted`.
4. [x] **`subtotal`/`price`.** Definizioni nel risultato del tool; audit (prezzo nullo/≤0 escluso, subtotal − sconto ≠ price,
   righe che non sommano, ordini senza righe). `subtotal` NULL è normale (nessuna promozione), non è un'anomalia.
5. [x] **Prompt** (`PromptBuilder`): tool obbligatorio, struttura in tre parti, lunghezze (eccezione ai 130 token), lingua,
   divieto di `EXISTS` correlati e `UNION` con un solo `LIMIT`. Regole non verificate dal server: dipendono dal modello.
6. [x] **Test** `tests/Feature/Agent/RevenueOpportunitiesTest.php` (più locali, uno, senza/con promozione, anomalie, zero ordini,
   isolamento). Aggiornata un'asserzione di `AgentAnswerQualityTest`. Verdi: PHPUnit PostgreSQL 1060, SQLite 1060,
   Vitest 510, build, `route:list`.
7. [x] **End-to-end** con `gpt-6-luna` (copia del dataset corrente, ristoratore demo): italiano 170–212 parole, inglese 181–193,
   un tool, 5–11 s. Trovati e corretti: fascia bersaglio troppo piccola, finto audit, risposta italiana a domanda inglese.
8. [x] **Documentazione**: `AGENTS.md`, `dev/mappa.html` (tre righe `F`).

## Note e limiti aperti
- `run_sql` libero resta soggetto al timeout su proprietari enormi se il modello ignora il prompt.
- Le prove usano dati che finiscono il 2026-11-23 con «oggi» al 2026-12-28: le medie settimanali risultano più basse del reale.
- Il blocco «Evidence» a volte supera di poco le 95 parole.
