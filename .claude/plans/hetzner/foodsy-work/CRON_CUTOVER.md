# Cron di Foodsy al cutover (sessione 8, 2026-12-06)

Stato: **preparazione**. Nulla è stato disattivato né attivato. Le azioni su GitHub e Northflank sono del proprietario.

## Chi esegue `foodsy:cron` oggi
1. **Northflank**: `demo-cron.yml` (GitHub Actions, cron `23 3 * * *`, UTC) esegue `php artisan foodsy:cron` nel servizio
   Northflank, con il lock condiviso `foodsy:demo:lock` nel database di Northflank.
2. **Hetzner (draft)**: `systemd/foodsy-cron.timer`, `OnCalendar=*-*-* 04:23:00 Europe/Zurich`, esegue lo stesso comando
   in `docker compose exec -T app`, nel database di Hetzner.

Il lock è **nel database**. Finché i due database sono distinti il lock di uno NON vede l'altro: due scheduler attivi
eseguono `foodsy:cron` due volte, ciascuno sulla propria copia dei dati. Le due ore non coincidono in estate
(03:23 UTC = 04:23 a Zurigo in inverno, 02:23 UTC in estate): nessuna delle due coincidenze è una protezione.

## Regola
**Un solo scheduler attivo per database, in ogni momento.** Il timer Hetzner si abilita solo dopo che quello Northflank è
spento, nell'ordine sotto.

## Ordine del cutover (ogni passo da autorizzare)
1. Freeze del cron Northflank: disattivare la pianificazione di `demo-cron.yml` nella scheda Actions (o `gh workflow disable`,
   da fare solo dal proprietario). Verificare nell'elenco dei run che non ci siano run pianificati attivi.
2. Spegnere il servizio cron su Northflank se ne esiste uno separato (oggi il comando gira dentro il servizio app: nessun
   servizio separato da spegnere; confermare sul pannello).
3. Solo ora: `systemctl enable --now foodsy-cron.timer` sul server Hetzner. Verificare con `systemctl list-timers`.
4. `deploy.yml` (deploy manuale su Northflank) va disattivato **dopo** lo spostamento del traffico, altrimenti può
   distribuire su un target che non riceve più le richieste.

## Comportamento del timer
- `Persistent=false`: se il server è spento all'ora prevista, systemd **non** recupera l'esecuzione. È voluto:
  `foodsy:cron` "recupera i giorni saltati" da sé al run successivo (commento di `demo-cron.yml`), quindi un recupero
  di systemd creerebbe un secondo run nello stesso giorno.
- `Type=oneshot`: systemd non avvia una seconda istanza mentre la prima è in corso. Il lock di `foodsy:cron` resta la
  protezione verso i deploy (il comando salta durante un deploy).
- `TimeoutStartSec=30min`: un run bloccato viene terminato da systemd e il run successivo recupera.

## Rollback
1. `systemctl disable --now foodsy-cron.timer` sul server Hetzner.
2. Riattivare `demo-cron.yml` su GitHub. Il run successivo recupera i giorni saltati.

## Non verificato
- Il comportamento di `foodsy:cron` con un database non Northflank (percorsi di storage, lock, email): da provare su una
  copia in fase autorizzata.
- Se `foodsy:cron` invia email o altri effetti esterni: non ho letto il comando; da verificare prima del cutover.
