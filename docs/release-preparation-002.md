# Zero Magazzino · Preparazione release 002

Usare la modalità **update** del pacchetto cPanel e la procedura [File Manager e cron temporanei](cpanel-no-ssh-deployment.md). Eseguire i comandi operativi soltanto dopo autorizzazione al rilascio. Gli esempi usano Bash da Terminale cPanel o dalla shell del provider. In assenza di shell, usare File Manager per copie e spostamenti, il servizio backup per esportazioni e i cron temporanei descritti nella guida per i comandi PHP.

## Identificazione e verifiche in sola lettura

Impostare i percorsi effettivi dell’account. I file client MySQL devono avere permessi 0600 ed essere fuori dalla document root. Usare credenziali di sola lettura per le ispezioni e per il dump, con i permessi di lettura richiesti anche per routine, trigger ed eventi. Conservare separatamente le credenziali di ripristino.

```bash
APP=/home/ACCOUNT/apps/zero
PHP_CLI=/opt/cpanel/ea-php84/root/usr/bin/php
DB_NAME=ACCOUNT_zero
MYSQL_READ_CNF=/home/ACCOUNT/private/zero-mysql-read.cnf
cd "$APP"
"$PHP_CLI" -v
"$PHP_CLI" -r '
$p="deployment/release.json";
if (!is_file($p)) { fwrite(STDERR,"Manifest assente\n"); exit(1); }
$m=json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR);
echo "Commit copiato: ",$m["commit"],PHP_EOL;
$j="storage/app/release-updates/".$m["commit"].".json";
echo "Stato applicato: ",is_file($j) ? json_decode(file_get_contents($j),true)["status"] : "receipt assente",PHP_EOL;
'
"$PHP_CLI" artisan migrate:status --no-interaction
"$PHP_CLI" artisan schedule:list --no-interaction
crontab -l   # Ispezionare privatamente, eventuali token nei cron non vanno copiati nei log.
ps -u "$(id -un)" -o pid,etime,args | awk '/artisan (queue:work|schedule:run|schedule:work)/ && !/awk/'
```

Confrontare SHA, checksum dello ZIP e receipt completata. Un manifest senza receipt prova soltanto quale pacchetto è stato copiato. Se il manifest manca, risalire al checksum o al registro del rilascio precedente e confrontare gli hash delle migration storiche. Fermarsi se la base installata non è identificabile.

```bash
mysql --defaults-extra-file="$MYSQL_READ_CNF" --database="$DB_NAME" <<'SQL'
START TRANSACTION READ ONLY;
SELECT VERSION(), UTC_TIMESTAMP();
SELECT table_name, engine FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name IN ('plans','subscriptions','sales','orders','exchanges');
SELECT migration, batch FROM migrations ORDER BY id;
SELECT COUNT(*) AS free_exact FROM plans WHERE BINARY code = 'free';
SELECT id, code, name, is_active, monthly_price_cents, annual_price_cents,
       max_items, max_inventory_value_cents, exchange_available, commission_basis_points
  FROM plans ORDER BY id;
SELECT p.code, s.status, COUNT(*) AS n FROM subscriptions s JOIN plans p ON p.id=s.plan_id
 GROUP BY p.code,s.status;
SELECT status,cancel_at_period_end,COUNT(*) AS n,MIN(current_period_end) AS next_period_end
  FROM billing_subscriptions GROUP BY status,cancel_at_period_end;
SELECT status,COUNT(*) AS n,MIN(expires_at) AS first_expiry FROM billing_checkouts GROUP BY status;
SELECT status,COUNT(*) AS n FROM orders GROUP BY status;
SELECT status,COUNT(*) AS n FROM exchanges GROUP BY status;
SELECT status,COUNT(*) AS n FROM marketplace_payments GROUP BY status;
SELECT status,COUNT(*) AS n FROM exchange_difference_payments GROUP BY status;
SELECT status,COUNT(*) AS n FROM stock_reservations GROUP BY status;
SELECT provider,event_type,status,COUNT(*) AS n FROM integration_events GROUP BY provider,event_type,status;
SELECT queue,COUNT(*) AS n,SUM(reserved_at IS NOT NULL) AS reserved FROM jobs GROUP BY queue;
SELECT queue,COUNT(*) AS n FROM failed_jobs GROUP BY queue;
COMMIT;
SQL
```

Richiedere un solo codice esatto `free`, confermare InnoDB e approvare esplicitamente la disattivazione di ogni piano personalizzato. La migration aggiorna soltanto `plans`, preserva gli ID e usa una transazione. Una seconda esecuzione produce gli stessi valori. Ordini, scambi accettati, abbonamenti, wallet e pagamenti conservano le rispettive righe e condizioni registrate.

### Vendite esterne a cavallo del rilascio

Confermare che ciascun adapter produca la **data originale dell’operazione**, con fuso ammesso o UTC attestata, e che il conto usasse il listino storico ufficiale di Zero Magazzino. Prima di riaprire i worker, impostare `MARKETPLACE_EXTERNAL_SALES_CUTOVER_UTC` con l’istante concordato nel formato `YYYY-MM-DDTHH:MM:SSZ`, conservarlo nel verbale e ricostruire la cache come parte dell’update. Questa configurazione si applica al primo affidamento contabile di vendite esterne, indipendentemente dall’istante di consegna del webhook. Quella data non va modificata nei successivi rilasci.

Prima dell’istante il codice cerca esattamente un intervallo storico e usa 2% con Free o 0,5% con Pro, come da regole del commit precedente. Dall’istante si usa 5%. Gli eventi già contabilizzati restituiscono lo snapshot esistente. Una data di passaggio mancante, un intervallo ambiguo o un piano diverso da Free/Pro impediscono scritture economiche sull’evento. Inventariare gli eventi pendenti dal provider e dalla coda, riconciliare gli eventi non classificabili con documenti originali e tenere sospeso il rilascio se la data o il listino effettivo non sono attestabili. Il timestamp del webhook non sostituisce la data della vendita. Prima della sospensione, riconciliare anche gli eventi Billing anteriori al passaggio: un downgrade già efficace su Stripe ma ancora assente nello storico locale può rendere inaffidabile l’intervallo di una vendita tardiva. Se l’intervallo non è verificabile, sospendere quel flusso e il rilascio fino alla riconciliazione.

### Stripe Billing, sola lettura

Il codice blocca la creazione di nuovi checkout. La migration rende Pro inattivo. I webhook firmati e `billing:sync` possono aggiornare lo storico di Billing, ma il ramo di assegnazione del piano si ferma quando Pro è inattivo. Stripe può continuare a incassare i rinnovi remoti e una sessione Stripe già aperta può ancora essere completata. Stripe Connect usa credenziali, webhook e registri distinti.

Da una postazione autorizzata usare una **chiave Stripe live con permessi di sola lettura** per Account, Subscriptions e Checkout Sessions. Eseguire con Python 3 e inserire la chiave al prompt. Usare l’account Billing previsto e confrontare i Price ID e gli ID sessione con i registri locali privati. Il comando esegue GET paginati. Filtrare i risultati per le sottoscrizioni e le sessioni di Zero Magazzino quando l’account è condiviso.

```bash
python3 - <<'PY'
from datetime import datetime, timezone
from getpass import getpass
import json
from urllib.parse import urlencode
from urllib.request import Request, urlopen

key = getpass("Chiave Stripe Billing in sola lettura: ")
if not key.startswith("rk_live_"):
    raise SystemExit("Usare la chiave live limitata approvata per la diagnosi.")

def get(path, **params):
    url = "https://api.stripe.com/v1/" + path
    if params:
        url += "?" + urlencode(params)
    with urlopen(Request(url, headers={"Authorization": "Bearer " + key}), timeout=20) as result:
        return json.load(result)

def pages(path, **params):
    while True:
        page = get(path, limit=100, **params)
        rows = page["data"]
        yield from rows
        if not page["has_more"]:
            return
        if not rows:
            raise RuntimeError("Pagina Stripe incompleta")
        params["starting_after"] = rows[-1]["id"]

def utc(value):
    return datetime.fromtimestamp(value, timezone.utc).isoformat() if value else None

print("Account:", get("account")["id"])
for row in pages("subscriptions", status="all"):
    if row["status"] in {"canceled", "incomplete_expired"}:
        continue
    items = row["items"]["data"]
    print(json.dumps({"subscription": row["id"], "status": row["status"],
        "cancel_at_period_end": row.get("cancel_at_period_end"),
        "cancel_at_utc": utc(row.get("cancel_at")),
        "items": [{"price": i["price"]["id"], "period_end_utc": utc(i.get("current_period_end") or row.get("current_period_end"))}
                  for i in items], "more_items": row["items"]["has_more"]}))
for row in pages("checkout/sessions", status="open"):
    if row["mode"] == "subscription":
        print(json.dumps({"open_subscription_session": row["id"], "checkout_reference": row.get("client_reference_id"), "expires_utc": utc(row.get("expires_at"))}))
PY
```

Se una sottoscrizione mostra `more_items: true`, completarne l’ispezione nella Dashboard Stripe prima di certificare il risultato. Confrontare anche il report SQL e, solo se necessario in un terminale privato, leggere `external_subscription_id` e `checkout_session_id` dalle tabelle di Billing. Per gli intenti ancora in creazione, confrontare anche il riferimento checkout di Stripe con `billing_checkouts.id`. Non stampare chiavi, URL di checkout, dati cliente o payload. La diagnosi non annulla sottoscrizioni, non emette rimborsi e non produce scritture in Stripe.

## Sospensione, backup e prova di ripristino

Annotare i cron e sospendere quelli di scheduler e worker da cPanel. Usare `artisan down` e controllare HTTP 503. Attendere la conclusione dei processi già partiti. Coordinare la pausa con il provider delle vendite esterne e controllare le operazioni in corso e gli eventi da riconciliare. Usare spazio privato fuori dall’app. Il dump presuppone che non ci siano DDL concorrenti. Su cPanel verificare col provider la copertura di routine, eventi, trigger e directory upload esterne.

```bash
"$PHP_CLI" "$APP/artisan" down --no-interaction
BACKUP_DIR="/home/ACCOUNT/private/zero-backup-$(date -u +%Y%m%dT%H%M%SZ)"
umask 077
mkdir -p "$BACKUP_DIR"
tar -C "$(dirname "$APP")" -czf "$BACKUP_DIR/files.tar.gz" "$(basename "$APP")"
mysqldump --defaults-extra-file="$MYSQL_READ_CNF" --single-transaction --quick \
  --no-tablespaces --set-gtid-purged=OFF --routines --events --triggers --skip-add-drop-table \
  --skip-add-drop-table "$DB_NAME" > "$BACKUP_DIR/database.sql"
tar -tzf "$BACKUP_DIR/files.tar.gz" >/dev/null
test -s "$BACKUP_DIR/database.sql"
```

Durante la stessa sospensione generare il ripristino mirato delle sole colonne toccate da questa migration. È un file privato da tenere insieme al backup completo. `HEX(code)` consente di confrontare con precisione anche codici non ASCII.

```bash
mysql --defaults-extra-file="$MYSQL_READ_CNF" --database="$DB_NAME" --batch --skip-column-names --raw > "$BACKUP_DIR/plans-before.tsv" <<'SQL'
SELECT id, HEX(code), monthly_price_cents, annual_price_cents,
       max_items,max_inventory_value_cents,exchange_available,commission_basis_points,is_active
 FROM plans ORDER BY id;
SQL
mysql --defaults-extra-file="$MYSQL_READ_CNF" --database="$DB_NAME" --batch --skip-column-names --raw > "$BACKUP_DIR/plans-restore.sql" <<'SQL'
SELECT 'START TRANSACTION;';
SELECT CONCAT('UPDATE plans SET monthly_price_cents=',monthly_price_cents,
 ',annual_price_cents=',annual_price_cents,',max_items=',COALESCE(max_items,'NULL'),
 ',max_inventory_value_cents=',COALESCE(max_inventory_value_cents,'NULL'),
 ',exchange_available=',exchange_available,',commission_basis_points=',commission_basis_points,
 ',is_active=',is_active,' WHERE id=',id,' AND HEX(code)=\'',HEX(code),'\';')
 FROM plans ORDER BY id;
SELECT 'COMMIT;';
SQL
(cd "$BACKUP_DIR" && sha256sum files.tar.gz database.sql plans-before.tsv plans-restore.sql > SHA256SUMS && sha256sum -c SHA256SUMS)
```

Controllare l’exit code di ogni comando. Provare l’import del dump in un **database isolato nuovo** con credenziali e hostname distinti e verificare conteggi, saldi, storico, integrità referenziale, leggibilità degli upload e uso della stessa APP_KEY. Verificare anche la corrispondenza del piano Free e dei piani personalizzati. Conservare il backup cifrato secondo la retention dell’account.

## Aggiornamento cPanel e smoke test

Con il ramo candidato committato e il checkout pulito, usare il workflow **Build deploy package**, modalità `update`. Verificare checksum e SHA, estrarre in staging privato, confrontare con il manifest e controllare che lo staging sia fuori dalla document root. Conservare file e database di backup prima della copia. In maintenance, sovrapporre codice, vendor e asset tramite il flusso cPanel. Preservare `.env`, APP_KEY, storage, upload e journal. Rimuovere dalla ricerca Composer i due file del vecchio checkout spostandoli in una directory privata di quarantena. Lo ZIP è un overlay e non contiene i file rimossi.

```bash
STAGE=/home/ACCOUNT/private/zero-stage
RELEASE_SHA=SHA40_VERIFICATO
BACKUP_REF=RIFERIMENTO_BACKUP_VERIFICATO
QUARANTINE="$BACKUP_DIR/obsolete"
mkdir -p "$QUARANTINE"
for rel in app/Http/Controllers/BillingController.php resources/views/retailer/billing.blade.php public/install-zero.php; do
  test -e "$STAGE/$rel" && { printf 'File inatteso nello staging: %s\n' "$rel"; exit 1; }
  if test -f "$APP/$rel"; then
    mkdir -p "$QUARANTINE/$(dirname "$rel")"
    mv -- "$APP/$rel" "$QUARANTINE/$rel"
  fi
done
cp -a "$STAGE"/{app,config,database,public,resources,routes,vendor,scripts,deployment} "$APP/"
cp -a "$STAGE"/{artisan,composer.json,composer.lock} "$APP/"
cp -a "$STAGE/bootstrap/app.php" "$APP/bootstrap/app.php"
mkdir -p "$QUARANTINE/bootstrap/cache"
for old in "$APP"/bootstrap/cache/*.php; do
  test ! -f "$old" || mv -- "$old" "$QUARANTINE/bootstrap/cache/"
done
"$PHP_CLI" "$APP/artisan" down --no-interaction
"$PHP_CLI" "$APP/scripts/update-release.php" --commit="$RELEASE_SHA" --backup="$BACKUP_REF"
# Dopo esito positivo e confronto esplicito dell'elenco pending:
"$PHP_CLI" "$APP/scripts/update-release.php" --commit="$RELEASE_SHA" --backup="$BACKUP_REF" --run
```

Usare cron temporanei distinti per preflight e applicazione se cPanel non offre Terminale. Applicare una sola volta. La migration prevista da `origin/main` è `2026_12_08_000001_retire_paid_plans`. Un elenco diverso richiede revisione rispetto alla release realmente installata. Non alterare manifest, hash, allowlist o receipt sul server. Dopo la copia, verificare che Composer carichi il nuovo codice e che cache e scheduler siano leggibili:

```bash
"$PHP_CLI" "$APP/artisan" migrate:status --no-interaction
"$PHP_CLI" "$APP/artisan" route:list --path=billing --no-interaction
"$PHP_CLI" "$APP/artisan" schedule:list --no-interaction
test -f "$APP/bootstrap/cache/config.php"
test -f "$APP/bootstrap/cache/routes-v7.php"
test -f "$APP/bootstrap/cache/events.php"
test -f "$APP/public/build/manifest.json"
test -n "$(find "$APP/storage/framework/views" -maxdepth 1 -name '*.php' -print -quit)"
```

Verificare receipt `completed`, riga Free al 5%, piani disattivati e conteggi di ordini, wallet, pagamenti e giacenze rispetto al preflight. Controllare che la POST del vecchio checkout ricorrente sia assente. Solo dopo l’autorizzazione alla riapertura, eseguire:

```bash
"$PHP_CLI" "$APP/artisan" up --no-interaction
curl --fail --silent --show-error --output /dev/null https://www.zeromagazzino.it/
```

Usare il dominio verificato dell’installazione. Controllare login, catalogo, carrello e riepilogo di un ritiro, proposta di scambio fino al riepilogo, lettura di un ordine storico, accesso admin e asset statici. Usare un account già autorizzato e fermarsi prima di inviare ordini, pagamenti o scambi reali. Confermare che le tariffe dinamiche restino informative. Poi riattivare i cron originali controllando `integrations`, `default`, `marketplace-notifications` e `inventory-imports` se usate. I worker devono essere avviati dal cron o dal supervisore. `queue:restart` invia solo il segnale di riavvio ai worker esistenti. Rimuovere i cron temporanei e archiviare il runner privato come nella guida cPanel.

## Ripristino controllato

Rientrare in maintenance e sospendere di nuovo cron e worker. Conservare la receipt, un nuovo snapshot dei dati e l’elenco di eventuali scritture, pagamenti e webhook intervenuti. Il commit di ripristino va identificato dal manifest e dal backup precedente. Estrarre l’archivio file **in staging privato**, conservare configurazione e upload correnti e ripristinare il codice e gli asset precedenti secondo la guida cPanel.

```bash
ROLLBACK_STAGE=/home/ACCOUNT/private/zero-rollback-stage
mkdir -p "$ROLLBACK_STAGE"
(cd "$BACKUP_DIR" && sha256sum -c SHA256SUMS)
tar -xzf "$BACKUP_DIR/files.tar.gz" -C "$ROLLBACK_STAGE"
# Eseguire dopo il ripristino dei file della release precedente:
"$PHP_CLI" "$APP/artisan" config:clear
"$PHP_CLI" "$APP/artisan" route:clear
"$PHP_CLI" "$APP/artisan" view:clear
"$PHP_CLI" "$APP/artisan" config:cache
"$PHP_CLI" "$APP/artisan" route:cache
"$PHP_CLI" "$APP/artisan" view:cache
"$PHP_CLI" "$APP/artisan" event:cache
```

Prima di ripristinare `plans`, confrontare in sola lettura ID e codici correnti con `plans-before.tsv`. Richiedere uno stato senza scritture concorrenti e risolvere eventuali modifiche successive. Dopo approvazione del ripristino dati, applicare soltanto la patch di quel backup con credenziali autorizzate e ristampare la stessa query del TSV per confrontare i valori:

```bash
MYSQL_RESTORE_CNF=/home/ACCOUNT/private/zero-mysql-restore.cnf
mysql --defaults-extra-file="$MYSQL_RESTORE_CNF" --database="$DB_NAME" < "$BACKUP_DIR/plans-restore.sql"
mysql --defaults-extra-file="$MYSQL_READ_CNF" --database="$DB_NAME" --batch --skip-column-names --raw \
  -e 'SELECT id,HEX(code),monthly_price_cents,annual_price_cents,max_items,max_inventory_value_cents,exchange_available,commission_basis_points,is_active FROM plans ORDER BY id' \
  > "$BACKUP_DIR/plans-after-restore.tsv"
diff -u "$BACKUP_DIR/plans-before.tsv" "$BACKUP_DIR/plans-after-restore.tsv"
```

Conservare il registro delle migration e il journal. Il ripristino mirato non annulla la registrazione della migration. Un rilascio successivo richiede una nuova correzione in avanti approvata. Se la patch mirata non basta, ripristinare il dump in un database **nuovo e isolato**, riconciliare con i movimenti successivi e concordare lo switch con il responsabile. Evitare di sovrascrivere il database in uso o ripetere una receipt consumata.
