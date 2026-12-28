# CI rossa: advisory Composer su league/commonmark e nesbot/carbon

Avviato 2026-12-28. Stati: `[ ]` da fare · `[~]` in corso · `[x]` fatto e verificato.

## Passi
1. [x] Indagine: run 52315024456, fallisce solo «Audit dipendenze e segreti» → `composer audit --no-dev` (3 advisory, 2 pacchetti).
   `composer install` non è bloccante; gli altri job sono verdi. Audit sul solo runtime: i pacchetti sono di produzione.
2. [x] `laravel/framework` 13.48 richiede `league/commonmark ^2.8.1` e `nesbot/carbon ^3.8.4`: nessun vincolo da cambiare.
   `composer update league/commonmark nesbot/carbon`: 2.11.1 → 2.12.0, 3.15.2 → 3.17.0, nient'altro. `composer.json` e
   workflow invariati, nessun `ignore`. `psy/psysh` c'è anche con `--no-dev` perché `laravel/tinker` è in `require`.
3. [x] Su copia pulita, step della CI: `composer install --no-dev` + `composer audit --no-dev` → 0 advisory, exit 0; anche
   `composer audit --locked` (dev incluse) → 0; `composer validate` ok; `npm audit --omit=dev` → 0.
4. [x] PHPUnit SQLite 1088 e PostgreSQL 1088 verdi, immagine Docker costruita, build e Vitest 510 verdi (3 fallimenti
   quando girava insieme alle altre suite e al build Docker; da solo tutti verdi).
