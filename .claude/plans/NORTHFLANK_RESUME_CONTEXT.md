# Ripresa del lavoro: hosting Foodsy su Northflank

> File autosufficiente per riprendere in una nuova conversazione. Aggiornato il **2026-11-30**.
> Stato al 2026-12-02: **risorse create e prova superata** su approvazione del proprietario (senza risposta del supporto).
> Le risorse sono accese e consumano a listino (~11,5–11,9 $/mese, copertura dei 20 $ non confermata). Dettagli e misure:
> `.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md` §9.19 «Prova su Northflank».
>
> - `foodsy-mysql` (addon), `foodsy-env` (secret group), `foodsy-web` (servizio combinato da GitHub, branch seguito
>   **`feat/demo-data`**, CI disattivata: le build partono solo a mano con lo sha)
> - URL: `https://http--foodsy-web--b6btfvmxvjhv.code.run` · DB con il profilo **`public`** installato da `foodsy:demo:install`
>   (as-of 2026-12-02; marcatore `install` = installed). `DEMO_DATA_REFRESH=false` nel secret group: i comandi demo che
>   scrivono si lanciano con `env DEMO_DATA_REFRESH=true …` finché lo step 9 non configura il cron
> - Comandi lunghi: tenere aperta la sessione `exec` (un `nohup` dentro il container muore quando la sessione si chiude)
> - Nuova build: `northflank start service build --projectId default --serviceId foodsy-web --input '{"sha":"<commit>"}'`
> - Comandi nel container: `script -qfc 'northflank exec service --projectId default --serviceId foodsy-web --cmd "php artisan …"' /dev/null`

## 0. Aggiornamento 2026-12-03 (step 9)
- Servizio `foodsy-web` sul commit `b1bdcbb` di `feat/demo-data` (build a mano dallo sha; CI sempre spenta), migration
  `stats_monthly` applicata, backup dell'addon `before-step-9`. `foodsy:cron` provato due volte (54 s e 44 s, exit 0).
- Ancora da fare dal proprietario: interruttori `DEMO_DATA_REFRESH`/`DEMO_VISITOR_CLEANUP` a `true` nel secret group,
  environment e secret GitHub, `.github/` su `main` (dettaglio nello step 9 del piano). Finché l'interruttore è spento i
  comandi demo che scrivono si lanciano con `env DEMO_DATA_REFRESH=true php artisan …`.
- Workflow `demo-cron.yml` su `main`: run 47108494809 (token e variabili vuoti) e 47115230878 (token ok, `NF_PROJECT`/
  `NF_SERVICE` vuoti → prompt «Choose the project»). Sintassi CLI 0.16.0 corretta: `northflank exec service --project default
  --service foodsy-web --cmd …` è non interattivo quando entrambi i valori sono presenti. Token GitHub = token RBAC di team
  «Harness project automation» (non Owner): permessi necessari = lettura servizi + Command exec (+ build e backup addon per il
  deploy). Diagnosi e correzione proposta: step 9 del piano.
- `nf-artisan.sh` (su `feat/demo-data`) ora rifiuta `NF_PROJECT`/`NF_SERVICE` vuoti prima di chiamare la CLI ed esegue
  `exec` con stdin chiuso: nessun prompt può più bloccare un workflow. Da fare: variabili `NF_*` nella scheda Variables degli
  environment `demo-cron` e `production`, poi `nf-login.sh` e questa correzione su `main`, poi un run manuale di
  `demo-cron.yml` (dirà anche se il token RBAC ha Command exec).
- 2026-12-03: `nf-login.sh` e `nf-artisan.sh` non interattivo sono su `main` (stesso commit di `feat/demo-data`). Prossimo
  passo del proprietario: variabili `NF_PROJECT=default`, `NF_SERVICE=foodsy-web`, `NF_ADDON=foodsy-mysql` nella scheda
  Variables di `demo-cron` e `production`, poi run manuale di `demo-cron.yml`.

## 1. Contesto essenziale
- **Foodsy** (repository `deliveBoo`): Laravel 13 (PHP 8.4) + sito Vue 3 + area partner Blade, database **MySQL**. Progetto
  portfolio: deve restare pubblico e credibile per anni con costi minimi, idealmente **zero**.
- È in corso un piano più ampio (promozioni + dati demo sempre attuali + pubblicazione gratuita) descritto in
  `.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md`. Stato al 2026-12-03: step 1b superato, fase A **step 2–7 completati**
  (l'istanza gira il commit `f333862`/`efc806b`: la migration `stats_monthly` dello step 7 arriverà con la prossima build,
  seguita da `php artisan migrate --force`); prossimo step 8, poi lo step 9 configura cron e deploy su Northflank.
- Decisioni infrastrutturali già prese dal proprietario (dettagli in §9.8, §9.9, §9.16, §15 del piano):
  - database **solo MySQL** (niente PostgreSQL);
  - **un'unica immagine di produzione**: il `Dockerfile` attuale (sviluppo invariato con `docker-compose.yml`);
  - hosting: **Northflank Developer Sandbox** prima scelta; **Fly.io** ripiego gratuito; **Hetzner CX23** (~5,99 €/mese) alternativa a pagamento;
  - **GitHub Actions** una volta al giorno esegue `php artisan foodsy:cron` (comando ancora da scrivere) solo per i dati demo, mai per tenere sveglio il server;
  - build consigliata: immagine costruita da GitHub Actions e pubblicata **pubblica** su GHCR (`ghcr.io/182marco/foodsy`), servizio Northflank da immagine esterna (nessuna build su Northflank);
  - dati demo sul server: profilo di seed **`public`** (da creare allo step 3); per prove solo `test`; **mai** il profilo `full` (~185.000 ordini).

## 2. Configurazione Northflank prevista (scelta dal proprietario)
Team `marco182s-team`, progetto **`default`** (ambiente Default, regione `europe-west`, oggi **vuoto**: nessun servizio, job,
addon, secret, volume o dominio). Non creare un altro progetto.

| Risorsa | Configurazione |
|---|---|
| MySQL gestito (`foodsy-mysql`) | versione **8.4.11**, `nf-compute-20` (0,2 vCPU condivisa, 512 MB), **6 GB NVMe** (6144 MB), 1 replica, **TLS attivo** (non modificabile dopo la creazione), accessibilità **privata** |
| Servizio Laravel (`foodsy-web`) | `nf-compute-20`, 1 replica, porta **80** pubblica (HTTP), immagine da GHCR |
| Secret group (`foodsy-env`) | collegamento all'addon (DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD come alias delle chiavi dell'addon, nomi da confermare leggendo solo i nomi), `APP_KEY` generata senza stamparla, `APP_ENV=production`, `APP_DEBUG=false`, `LOG_CHANNEL=stderr`, `SESSION_DRIVER=cookie`, `CACHE_STORE=file`, `PAYMENT_DRIVER=fake`, `DEMO_ACCOUNTS=true`, `SEED_PROFILE=test`, `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt` (da verificare con il TLS di MySQL) |

Comandi già preparati (da eseguire **solo** dopo approvazione esplicita; schemi verificati con `--help` della CLI 0.16.0):
```sh
northflank create addon --projectId default --input '{"name":"foodsy-mysql","type":"mysql","version":"8.4.11","billing":{"deploymentPlan":"nf-compute-20","storage":6144,"replicas":1},"tlsEnabled":true,"externalAccessEnabled":false}'
northflank create secret --projectId default --file <file temporaneo 600 nello scratchpad, cancellato subito dopo>
northflank create service deployment --projectId default --input '{"name":"foodsy-web","billing":{"deploymentPlan":"nf-compute-20"},"deployment":{"instances":1,"external":{"imagePath":"ghcr.io/182marco/foodsy:<tag>"}},"ports":[{"name":"http","internalPort":80,"public":true,"protocol":"HTTP"}]}'
script -qfc 'northflank exec service --projectId default --serviceId foodsy-web --cmd "env SEED_PROFILE=test php artisan migrate --force --seed"' /dev/null
```
Migration e seed girano solo **dentro il container Northflank** (vede solo il nuovo database); mai sul DB locale.
Persistenza da verificare dopo la creazione: conteggio righe prima/dopo `restart service`, nuovo deploy, `restart addon`.

## 3. Verifiche già completate (2026-11-30)
- **In locale** (container isolati con i limiti di `nf-compute-20`, poi rimossi): il `Dockerfile` si costruisce (926 MB; nel
  Codespace serve `DOCKER_BUILDKIT=0` per una cache BuildKit guasta); migration + seed `test` riusciti dall'immagine `--no-dev`
  in 22 s; memoria app ~52–59 MB, MySQL ~187 MB; risposte 0,02–0,30 s (login 1,35 s). Seed `full` non misurato (disco del
  Codespace pieno durante la prova; risolto rimuovendo solo le risorse della prova).
- **Su Northflank, sola lettura** (CLI `northflank` 0.16.0, contesto `foodsy`, login del proprietario; plugin Claude Code
  `northflank@northflank` v1.2.9 installato): progetto, piani, tipi di addon, fatture, crediti, utilizzo.

## 4. Risultati economici
**Confermati da API/CLI**
- `nf-compute-20` = 0,2 vCPU, 512 MB, **5,40 $/mese** per istanza (`amountPerMonth`; fino a ~5,58 $ in un mese di 31 giorni).
- MySQL 8.4.11 disponibile; storage 6144 MB selezionabile (è il default).
- Crediti nell'account: **0 $** (nessun credit grant); nessuna fattura; utilizzo di novembre 2026: 0 $.
- Il piano del team (Sandbox o a consumo) **non è leggibile** con il token attuale (`/teams` → 403); non esiste una validazione «a secco».

**Confermati dalla documentazione ufficiale**
- Pubblicità: «Up to $20/mo of resources on Northflank Cloud», «free resources … across 2 services, 2 jobs, and 1 database».
- Carta obbligatoria anche per il Sandbox; addebito a fine ciclo. Sandbox «non per produzione» (hobby project ammessi).
- Tariffe: 0,01667 $/vCPU-ora, 0,00833 $/GB-ora, disco 0,11657 $/GiB-mese, egress 0,06 $/GB, ingress gratuito; log 30 giorni inclusi.
- **Alert di fatturazione = solo notifiche email**; soglia di fatturazione 50/100/250/500 $ = fattura e addebito anticipati, **non un
  tetto**; **nessun limite massimo di spesa documentato**.
- Fatture non pagate: servizi in pausa dopo 7 giorni e **database e volumi cancellati**.

**Non confermati**
- Come vengono applicati i 20 $ (sconto, quota, tetto), se si rinnovano ogni mese, se scadono, quali voci coprono.
- Se **MySQL gestito e storage** sono coperti; se `nf-compute-20` è selezionabile nel Sandbox; cosa succede oltre i 20 $.
- Prezzi di backup e build storage; costi espliciti di TLS, rete privata, porta pubblica (nessun prezzo separato pubblicato).

| Voce | Costo/mese a listino |
|---|---|
| Laravel `nf-compute-20` | 5,40 $ |
| MySQL `nf-compute-20` | 5,40 $ |
| Storage 6 GiB NVMe | ~0,70 $ |
| Traffico in uscita | ~0,06–0,30 $ |
| Backup / build | non pubblicati (0 $ se non usati; build evitate con GHCR) |
| **Totale** | **~11,50–11,90 $** · costo effettivo 0 $ **solo** se i 20 $ coprono tutto (non confermato) |

## 5. Attività sospese
- Il proprietario ha **inviato una richiesta di chiarimento al supporto Northflank** (domande: piano del team; natura, rinnovo e
  copertura dei 20 $; inclusione di MySQL e storage; `nf-compute-20` nel Sandbox; cosa succede oltre 20 $; possibilità di un
  tetto di spesa effettivo). **In attesa di risposta.**
- Creazione delle risorse di prova, deploy, migration e seed su Northflank: **bloccati**.
- Controlli da console che solo il proprietario può fare senza creare nulla: Billing → Plans (piano del team), Billing → Payment
  methods (carta), moduli di creazione (taglie selezionabili).

## 6. Prossimo passo preciso
1. Leggere la risposta del supporto Northflank (il proprietario la incolla o la riassume).
2. Decidere:
   - costo zero confermato per la configurazione del §2 → proporre i comandi del §2 e **attendere l'approvazione esplicita**;
   - costo non zero o non chiaro → presentare le opzioni (accettare ~11,5 $/mese, ridurre le risorse, passare a Fly.io Free plan,
     Hetzner a pagamento) senza creare nulla;
3. Aggiornare il registro «Stato» di `.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md` (step 1b) e questo file.

## 7. Vincoli di sicurezza e costi (inderogabili)
- **Nessuna** creazione, modifica, eliminazione, riavvio o deploy di risorse cloud senza approvazione esplicita del proprietario,
  data per quella specifica operazione. Nessun upgrade del piano, nessuna modifica a billing, carta, soglie o alert.
- Non creare un altro progetto Northflank; usare `default`.
- Mai stampare token, password o credenziali (né in chat né nei log); il token CLI sta in `~/.northflank/config.json`.
- Mai toccare il database locale (`deliveboo_mysql_data`) né eseguire Artisan in locale contro Northflank.
- Mai il seed `full` su Northflank; profilo `test` per le prove, `public` (quando esisterà) per la demo.
- Mai dump del database come artefatto di GitHub (repository pubblico: artefatti e log leggibili da tutti).
- Nel Codespace controllare `df -h` prima di build Docker (il disco era quasi pieno).
- Per le operazioni distruttive su Northflank seguire la skill Northflank (conferma per singola risorsa).

## 8. Documenti da consultare (percorsi relativi alla root del repository)
- `.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md` — piano completo e **registro di avanzamento** (sezione «Stato»; prova hosting in §9.19;
  architettura e decisioni in §9.8–§9.17 e §15; obbligo di documentazione in §16).
- `AGENTS.md` — regole operative del progetto per i coding agent.
- `README.md` — avvio locale e comandi.
- `dev/mappa.html` — mappa dell'architettura (si modifica solo il blocco `DATI`).
- `Dockerfile`, `docker-compose.yml`, `docker/dev/Dockerfile`, `.dockerignore`, `render.yaml` (obsoleto) — configurazione Docker e deploy attuale.
