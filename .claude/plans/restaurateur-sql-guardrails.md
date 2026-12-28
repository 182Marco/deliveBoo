# Guardrail lato server per l'SQL libero del ristoratore

Avviato 2026-12-28. Segue `restaurateur-revenue-agent-fix.md`. Stati: `[ ]` da fare · `[~]` in corso · `[x]` fatto e verificato.

## Passi
1. [x] **Indagine.** `run_sql` → `RunSqlTool` → `SqlExecutor` (ruolo di sola lettura, RLS, `SqlGuard` su albero di analisi,
   `EXPLAIN` con tetto di costo, cursore con al massimo 500 righe, `statement_timeout`). Le stime del planner sotto RLS sono
   inutili (478 righe stimate contro 174k): il tetto di costo di fatto non protegge. Instradamento: solo prompt e descrizioni.
2. [x] **`Sql\PlanGuard`** (nuovo), attivato solo nell'esecutore di `RunSqlTool`, solo per il ristoratore. Rifiuta:
   `guard_restaurant` (id non proprio), `guard_outcome` (importi senza `outcome`), `guard_fanout` (importi dopo il join con
   le righe), `guard_correlated` (subquery per riga, oltre 5.000 ordini), `guard_customers` (`customer_ref` su più di
   80.000 righe, contate). Sul caso peggiore le forme a rischio sono rifiutate in < 0,2 s, le lecite girano in < 0,8 s.
3. [x] **Limiti e prompt**: timeout ristoratore 8 → 6 s con messaggio azionabile; nota sui risultati tagliati; suggerimento
   per colonne duplicate (errore 42701, preesistente); `revenue_opportunities` prima scelta; regole per `run_sql`; lingua.
4. [x] **Test**: `tests/Unit/AgentPlanGuardTest.php` (fixture di piani reali, SQLite e PostgreSQL),
   `tests/Feature/Agent/AgentPartnerGuardTest.php` (PostgreSQL). PHPUnit: suite intera PostgreSQL 1088 verde; dopo le ultime
   modifiche a prompt e messaggio, agente + unit PostgreSQL 411 e SQLite 1088 verdi. Vitest 510, build.
5. [x] **Modello vero** (33 locali, 174k ordini): instradamento corretto; dopo il rifiuto prima si arrendeva (messaggio
   riscritto), poi 3/3 recuperi a gruppi di locali in 21–26 s; lingua corretta 5/5 dopo la regola estesa.

## Note e limiti aperti
- Il guardrail riconosce forme note; per le altre resta il timeout di 6 s. Una data dietro un `OR` può far contare meno righe.
- L'instradamento verso il tool resta una scelta del modello: il server non classifica le domande.
- Nessuna migration.
