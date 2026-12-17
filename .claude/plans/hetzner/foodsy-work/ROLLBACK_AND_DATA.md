# Foodsy su Hetzner: rollback, dati, backup, cron (bozza, sessione 7, 2026-12-06)

Stato: **preparazione locale**. Nulla è installato su Hetzner, nulla è avviato, nessun Volume inizializzato.
Riferimenti: `DEPLOYMENT_HETZNER_PLAN.md` sezioni 9, 21bis, 30; file in `compose/`.

## 1. Cosa va in produzione e come si identifica
- Immagine applicativa: `ghcr.io/<owner>/<repo>@sha256:<digest>`. Mai un tag: `preflight.sh` lo rifiuta.
- Il digest è quello che GitHub Actions registra dopo il push su GHCR; il server lo riceve, non lo ricostruisce.
- Il registro delle release (tag commit → digest, data, esito dei controlli) è un file append-only sul server
  (`/srv/foodsy/state/releases.log`, da creare al cutover). Serve per il rollback.

## 2. Rollback applicativo (senza toccare i dati)
1. Scegliere il digest precedente dal registro delle release (ultimo con esito `healthy`).
2. Impostare `FOODSY_IMAGE=<digest precedente>` nel file `compose.env` (permessi 600), poi
   `docker compose -f docker-compose.prod.yml --env-file … up -d app`.
3. Verificare: `docker compose ps` (app healthy), home 200, login demo, ordine di prova se previsto.
4. **Non** si eseguono `migrate:rollback`, `down -v`, `docker volume rm` né restore del database. Il codice torna indietro,
   i dati restano dove sono.

Limite: se la release difettosa ha eseguito una **migrazione non reversibile**, il rollback dell'immagine può non bastare
con il codice precedente. In quel caso serve il ripristino del dump (sezione 4), decisione esplicita del proprietario.

## 3. Migrazioni: nessuna automatica
- La migrazione della password demo (`2026_11_25_010000_set_demo_restaurateur_password`) gira una volta per database.
- Ordine fisso per ogni release che ha migrazioni: (a) dump verificato, (b) preflight, (c) `migrate --force` come comando esplicito
  dell'operatore, (d) verifiche, (e) solo dopo il `up -d` con la nuova immagine.
- Nessuna migrazione parte dal healthcheck, dall'avvio del contenitore o dal deploy automatico.

## 4. Backup e ripristino del database (prima di ogni migrazione)
- Dump: `mysqldump --single-transaction --routines --triggers foodsy` dal servizio `db`, output su
  `${FOODSY_DATA_DIR}/backups/` **e** copia sul Mac, con SHA-256. Il dump non sostituisce il database in uso.
- Prova: ripristino del dump in un database **di prova** (nome diverso, mai `foodsy`), confronto di conteggi per tabella
  con il sorgente e `CHECK TABLE`. Senza prova riuscita la migrazione non parte.
- Ripristino reale: solo con autorizzazione. Procedura: fermare `app`, dump di sicurezza dello stato attuale, ripristino in
  un database nuovo, verifica, poi cambio. Mai sovrascrivere senza il dump di sicurezza.
- Storage (`${FOODSY_DATA_DIR}/storage`): copia periodica con rsync verso il Mac, stessa frequenza del dump.

## 5. Dati, volumi, wake/sleep
- MySQL: bind mount `${FOODSY_DATA_DIR}/mysql`. Il file compose non crea né formatta nulla; `preflight.sh` si ferma se la
  radice non esiste (il Volume non è montato).
- Su Hetzner il Volume è una risorsa separata dal server: cancellare il server non cancella il Volume se è scollegato
  prima. La sequenza di spegnimento (stop, sync, umount, stacco) è in `PLAN` sezione 22 ed è ancora **da provare** su un server di prova.
- Nessun comando del progetto cancella il Volume. Nessun `docker compose down -v` (il file non definisce volumi con nome).

## 6. Log
- `json-file` con rotazione 10 MB × 5 file per servizio: al massimo ~50 MB per servizio.
- I log di Apache e PHP dell'app restano nello stream del contenitore; nessun file di log nel bind mount `storage`
  oltre a quello che Laravel già scrive (`storage/logs`), che va ruotato dal logrotate dell'host se cresce (da verificare).

## 7. Cron `foodsy:cron`: un solo responsabile
- Oggi: GitHub Actions `demo-cron` (in produzione su Northflank con il suo cron).
- Dopo il cutover: **solo** `foodsy-cron.timer` (systemd sull'host, bozza in `compose/systemd/`), che esegue
  `docker compose exec -T app php artisan foodsy:cron`. Nessuno scheduler nel contenitore, nessun `schedule:run`.
- Nello **stesso passo** di cutover: disattivare il workflow `demo-cron` e il cron Northflank, poi abilitare il timer.
  Mai due responsabili attivi insieme. Ordine di verifica: `systemctl list-timers` mostra un solo timer `foodsy-cron`,
  il workflow GitHub è disabilitato (non solo in pausa), Northflank non ha job pianificati.
- Il lock `foodsy:demo:lock` resta quello dell'applicazione: protegge esecuzioni concorrenti, non il doppio responsabile
  in sequenza, da cui la regola sopra.

## 8. Limiti noti di questa bozza
- Limiti di memoria (`mem_limit`) sono valori di partenza, non misure.
- `env_file` e `--env-file` richiedono una versione di Docker Compose da fissare sull'host (vedi PLAN 31).
- Nessun test di avvio reale: la bozza è verificata solo come configurazione (`docker compose config`) e con test offline.
