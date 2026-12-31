# CLAUDE.md

Tento soubor poskytuje vodítka pro Claude Code (claude.ai/code) při práci s kódem v tomto repozitáři.

## Co to je

`adt/background-queue` je samostatná PHP knihovna (PHP ^8.2) pro zpracování úloh na pozadí, a to buď přes cron, nebo přes broker: databázový `Broker\Dbal` (MySQL 8+/MariaDB/PostgreSQL, bez další služby) nebo AMQP `Broker\PhpAmqpLib` (RabbitMQ). Jádro je nezávislé na frameworku - navzdory zmínce o "Nette" v `composer.json` kód nemá žádnou závislost na Nette DI. Joby ukládá přes **čisté Doctrine DBAL** (nikoli ORM), pomocí vlastního `Connection` nezávislého na entity manageru hostitelské aplikace.

Uživatelská dokumentace (volby konfigurace, sémantika výjimek, příklady použití) je v `README.md` a je psaná česky; přečti si ji pro popis chování na uživatelské úrovni.

## Příkazy

Vývojové prostředí běží v Dockeru (kontejnery `background-queue_php`, `background-queue_mysql`, `background-queue_rabbitmq`, `background-queue_postgres` - PostgreSQL jen pro `DbalBrokerTest`, LISTEN/NOTIFY cesta).

```bash
make docker-up          # sestaví a spustí kontejnery (docker-compose up)
make init               # composer install + (znovu)vytvoří MySQL databázi + vyčistí temp/
make test               # spustí Integration suite: php vendor/bin/codecept run Integration
```

`make init` spouští `composer install` uvnitř kontejneru `background-queue_php`. `make test` volá Codeception přímo, takže ho spouštěj zevnitř kontejneru (`docker exec background-queue_php make test`) nebo tam, kde je dostupné PHP + databáze.

Spuštění jednoho testu / jedné testovací metody:

```bash
php vendor/bin/codecept run Integration BackgroundQueueTest
php vendor/bin/codecept run Integration BackgroundQueueTest:testPublish
```

Existuje jen jedna testovací suite, `Integration` (konfigurace v `tests/Integration.suite.yml`, namespace `Tests`). Testy jsou skutečné integrační testy proti MySQL; mnoho z nich je řízeno data providery a parametrizováno přes `producer` (broker zapnutý/vypnutý) a kombinace `serialGroup`/`waiting`. `Tests\Support\Helper\Producer` je falešný in-memory broker, který umožňuje otestovat brokerovou cestu bez RabbitMQ.

## Architektura

### `BackgroundQueue` (src/BackgroundQueue.php) - jádro

Jedna velká třída, která vlastní vše: konfiguraci, DBAL connection, publikování i zpracování. Klíčové vstupní body:

- `publish($callbackName, $parameters, $serialGroup, $identifier, $mode, $postponeBy, $priority)` - vytvoří `BackgroundJob`, uloží ho (`save()`) a pak zavolá `publishToBroker()`. Název callbacku musí existovat v nakonfigurované mapě `callbacks`.
- `process()` - cronová cesta. Vybere joby ve zpracovatelných stavech a buď je znovu vloží do brokera (broker mód), nebo je zpracuje inline (`processJob()`).
- `processJob(int $id)` - spustí callback jednoho jobu a aplikuje stavový automat výsledku. Volá ho jak `process()` (cron), tak brokerový `Consumer`.

### Dva režimy běhu - přítomnost `producer` přepíná chování

Téměř každá větev v `process()`/`save()` se odvíjí od toho, zda je nakonfigurován `producer`:

- **Cron mód (bez producera):** `process()` spouští joby inline. Zpracovatelné stavy nezahrnují `STATE_BACK_TO_BROKER`.
- **Broker mód (producer nastaven):** `process()` joby *nespouští*; přepne způsobilé řádky v DB zpět na `STATE_READY` a znovu publikuje jejich ID do brokera. Skutečná práce probíhá v `Consumer::consume()` → `processJob()`. Broker vždy nese pouze **ID jobu** (string); řádek v DB je vždy zdrojem pravdy. Protože ale řádek probouzí jediná zpráva v brokeru, běží na konci `process()` pojistka `republishLostMessages()`: joby v `READY`/`TEMPORARILY_FAILED` bez zápisu déle než `lostMessageTimeout` (default 3600 s) a s prošlým `availableFrom` znovu publikuje (podmíněný UPDATE, duplicitní zprávu zahodí podmíněný claim; opožděný duplikát na FINISHED řádku se proto v `processJob()` tiše přeskakuje).

### Stavový automat jobu (src/Entity/BackgroundJob.php)

Stavy jsou celočíselné konstanty na `BackgroundJob` (`STATE_READY=1`, `STATE_PROCESSING=2`, `STATE_FINISHED=3`, `STATE_TEMPORARILY_FAILED=4`, `STATE_PERMANENTLY_FAILED=5`, `STATE_WAITING=6`, `STATE_REDUNDANT=7`, `STATE_BROKER_FAILED=8`, `STATE_BACK_TO_BROKER=-1`). Dotazy řídí `READY_TO_PROCESS_STATES` a `FINISHED_STATES`.

Výsledek callbacku (`switch` v `processJob()`) je určen typem vyhozené výjimky:
- `PermanentErrorException` / jakýkoli PHP `Error` (chyba v kódu - TypeError, dělení nulou, volání nad null, ...) / holá `DieException` → `PERMANENTLY_FAILED`
- `WaitingException` → původní job se uzavře jako `FINISHED` a publikuje se jeho klon s odkladem `waitingJobExpiration` (`cloneAndPublish()`); počítadlo pokusů se tedy **nezvyšuje** - klon startuje od nuly. Nezaměňovat se stavem `WAITING` (ten patří čekání na předchůdce v serialGroup)
- `SkipException` → job se uzavře jako `FINISHED` (s `error_message` výjimky), neopakuje se; u `RECURRING` jobu se přesto naplánuje další běh (klonuje ho FINISHED větev)
- jakýkoli jiný `Throwable` → `TEMPORARILY_FAILED`, opakováno s exponenciálním backoffem (`getPostponement()`, zdvojnásobování, strop 16 minut)
- bez vyhození výjimky → `FINISHED`

`DieException` s `getPrevious()` se přepošle podle té předchozí výjimky **a** nastaví `shouldDie` - konzumer se ukončí před další iterací (`dieIfNecessary()` kontrolováno ve smyčce `ConsumeCommand`u). Slouží k ukončení konzumera, kterému se zavřel Doctrine EM.

### serialGroup → sériové zpracování a mechanismus WAITING

Joby sdílející `serialGroup` běží striktně v pořadí podle (priorita, ID). `checkUnfinishedJobs()` hledá ve skupině předchůdce (`getPreviousUnfinishedJobId()`); pokud ho najde, aktuální job se odloží do `STATE_WAITING`.

Ven z WAITING vedou dvě vrstvy:

- **`promoteWaitingSuccessor()` - hlavní cesta.** Na konci `processJob()` (a v REDUNDANT větvi): dojel-li job se `serialGroup` do stavu, ze kterého už není překážkou (`FINISHED`, `REDUNDANT`, `PERMANENTLY_FAILED`), jeho vlastní konzument rovnou pustí do hry hlavu WAITING téže skupiny. Běží **pod zámkem skupiny** - bez něj vzniká tichý deadlock, kdy nástupce zapíše svůj WAITING až poté, co ho předchůdce marně hledal.
- **`promoteWaitingJobs()` - záchranná síť.** Volá se na konci `process()` v broker módu, pustí hlavu každé skupiny s nějakým WAITING jobem. Jeden job na skupinu na běh; kryje případy, kdy probuzení neproběhlo (zabitý konzument, ztracená zpráva). Zámek nebere.

Samotná promotion (`promoteWaitingJob()`) je podmíněná: `UPDATE ... WHERE id = ? AND state = WAITING`, jen dotčené sloupce, publikace do brokera jen když UPDATE zabral. WAITING je totiž v `READY_TO_PROCESS_STATES`, takže si takový job může konzument claimnout i přímo z brokera. Stejně podmíněný je i opačný přechod - odklad do WAITING v `checkUnfinishedJobs()` (`WHERE state IN READY_TO_PROCESS_STATES`); navíc se entita po získání zámku skupiny znovu načítá z DB, aby konzument se zastaralou kopií (redelivery) nepřepsal PROCESSING běžícího jobu. Odklad do WAITING, claim i coalesce UPDATE opakují deadlock (`executeWithDeadlockRetry()`); coalesce nejdřív nezamykajícím SELECTem vybere id a teprve pak zapisuje podle PK, aby nezamykal položky indexu cizích skupin; selže-li odklad i tak, job zůstane v DB zpracovatelný a vrátí se do brokera s odkladem `waitingJobExpiration`.

`logException()` přepíná job na `PERMANENTLY_FAILED` jen tehdy, je-li READY v paměti **i v DB** (podmíněný UPDATE jen dotčených sloupců) - zastaralá entita nesmí přepsat stav, který mezitím zapsal jiný konzument nebo coalescing.

Dřív to obstarával interní opakující se job `_processWaitingJobs`; ten byl zrušen (byl jediný bod selhání - po `PERMANENTLY_FAILED` už se nikdy nenahradil a všechny skupiny zamrzly). Zbylé řádky v ostrých databázích se mažou ručně, knihovna po nich neuklízí. Podrobně v `docs/priority-serialgroup.md`, kapitola „Přepracování probouzení WAITING jobů".

Pozn. k pojmu „nedokončeno": `getPreviousUnfinishedJobId()` bere jako blokující `READY_TO_PROCESS_STATES + PROCESSING`, `getUnfinishedJobIdentifiers()` (RECURRING/UNIQUE) používá `BackgroundJob::TERMINAL_STATES` = `FINISHED_STATES` + `PERMANENTLY_FAILED`. `FINISHED_STATES` samo znamená „vyřízeno v pořádku" a řídí `finished_at` i úklid `deleteFinishedJobs()` (ten stáří měří od `finished_at` s fallbackem na `created_at`; maže tedy i `REDUNDANT`).

### Retence a mazání parametrů dokončených jobů

`deleteFinishedJobs()` maže po dávkách `PURGE_BATCH_SIZE` (SELECT id po indexu `(state, finished_at)`, pak DELETE podle PK se znovu kontrolovaným stavem). Volá ho `clearFinishedJobs()` (command `clear-finished`, bez limitu dávek) a na konci `process()` `purgeExpiredFinishedJobs()`, je-li nastavené `finishedJobRetention` (sekundy, default 0 = vypnuto), s limitem `PURGE_MAX_BATCHES_PER_RUN`; chyba úklidu se jen zaloguje. `clearParametersOnFinish` (globálně, nebo u callbacku - ten přebíjí, viz `shouldClearParametersOnFinish()`) vymaže `parameters`/`parameters_json` při přechodu do `FINISHED` a `REDUNDANT` (i v `markCoalescedJobsRedundant()`); u `RECURRING` ne, klon bere parametry z entity a řádek se stejně maže. Obojí je default vypnuté kvůli `UNIQUE`: `isRedundant()` hledá jakýkoli starší job s identifikátorem, i dokončený, takže smazání řádku záruku „jen jednou" omezí na dobu retence.

### ModeEnum (normal / unique / recurring)

- `UNIQUE` - vyžaduje `identifier`; `isRedundant()` označí job jako `REDUNDANT`, pokud existuje starší job se stejným identifikátorem.
- `RECURRING` - vyžaduje `identifier`; při `FINISHED` se job naklonuje a znovu publikuje (`cloneAndPublish()`), ale jen pokud už neexistuje nedokončený job s tímto identifikátorem. Dokončený běh se po naklonování rovnou maže (historie nemá hodnotu a jen roste), takže na identifikátor zbývá v tabulce jediný řádek; selhané běhy se nemažou. Opožděný duplikát zprávy smazaného řádku proto `processJob()` tiše přeskakuje (`JobNotFoundException`).

### parameters: serialize vs JSON

`BackgroundJob` ukládá parametry do **jednoho ze dvou sloupců**: `parameters_json` (když platí `isJsonable()` - pouze skaláry/pole/`DateTimeInterface`) nebo `parameters` (BLOB, PHP `serialize()`, podporuje libovolné objekty a binární data). `getParameters()` čte ten, který je nastaven; JSON cesta rehydratuje `DateTime` přes `ADT\Utils\Utils::getDateTimeFromArray`. Serialize cesta pouští přes `allowed_classes` jen `DateTime`, `DateTimeImmutable` a třídy z konfigurace `allowedParameterClasses`; jiná třída (i vnořená) skončí `PermanentErrorException` - obsahu tabulky se nevěří (SEC-020). Sloupec `parameters` je na PostgreSQL `bytea`: každý zápis entity (INSERT, `update()`, claim, reaper) váže hodnoty s typy z `BackgroundJob::getDatabaseTypes()` (`parameters` = `LARGE_OBJECT`), jinak PostgreSQL výstup `serialize()` se zpětnými lomítky odmítne; PDO pgsql bytea vrací jako stream, `createEntity()` ho převádí na řetězec.

### Schéma tabulek fronty

Definici tabulky jobů drží jen `addTableToSchema()`, řídicí tabulku Dbal brokeru `Broker\Dbal\Manager::addControlTableToSchema()`. Do projektu je dává `Doctrine\SchemaSubscriber` (`postGenerateSchema` ORM): přidá je do schématu entit, takže změny chodí migracemi projektu (`migrations:diff`, schválení v plánu deploye) a entita na stejnou tabulku schéma shodí. Knihovna sama tabulku jobů nezakládá ani nemění (command `update-schema` skončil verzí 6.3), v testech ji zakládá `Tests\Support\Helper\QueueTable`; jen řídicí tabulku zakládá Dbal broker při prvním použití (`ensureSchema()`). `testOrmSchemaMatchesCreatedTable` hlídá, že další `migrations:diff` tabulku nemění.

### Práce s connection - dvě odlišná spojení, záměrně

- Během **publishování** queue znovu používá connection aplikace, aby inserty jobů sdílely transakci aplikace.
- Během **processJob** vytvoří `createConnection()` *samostatné* DBAL connection ze stejných parametrů, aby v případě rollbacku aplikační transakce mohl konzumer přesto zapsat chybový stav jobu.
- `databaseConnectionCheckAndReconnect()` / `databasePing()` chrání dlouhoběžící konzumery proti ztrátě spojení s DB.

### Middleware (src/Middleware/) - flush do brokera respektující transakci

`BackgroundQueueMiddleware` je Doctrine DBAL `Middleware`, který si **hostitelská aplikace** instaluje na *své vlastní* connection. Obaluje `commit()` tak, že publikování do brokera (`doPublishToBroker()`) je odloženo, dokud se skutečně nezacommituje nejvíce vnější aplikační transakce (`transactionNestingLevel === 0`). Tím se zabrání publikování ID jobu do RabbitMQ dříve, než je řádek trvale zacommitován. `publishToBroker()` podobně bufferuje, dokud je aktivní transakce.

### Brokerová abstrakce (src/Broker/)

`Producer` a `Consumer` jsou rozhraní - přines si libovolný broker. K dispozici je hotová implementace `PhpAmqpLib` (volitelná závislost; viz README pro doporučené omezení `conflict` pinující `php-amqplib` na `^3.0`). Priorita je modelována jako **samostatné fronty** pojmenované `<queue>_<priority>` (`Manager::getQueueWithPriority()`); `QUEUE_TOP_PRIORITY = 0` je vyhrazena pro **řídicí frontu**, takže ji konzumeři kontrolují jako první. Publikování jobu (`publish()`, bere `int $priority`) a řídicích zpráv (`publishDie()` / `publishShutdown()`, berou label) jsou dvě samostatné cesty nad společným privátním `publishToQueue()` - v názvu fronty se tedy nikdy nemíchá priorita s labelem.

Název řídicí fronty sestavuje `Manager::getControlQueue($queue, ?$label)`, seznam front ke konzumaci (řídicí první, pak prioritní) `Manager::getConsumedQueues()`. Konzumer spuštěný s **labelem** (`consume -l <label>`) dostane vlastní řídicí frontu `<queue>_0_<label>`; díky tomu lze přes `reload-consumers -l label1,label2` cílit právě na něj. **Pozor:** labelovaný konzumer pak sdílenou `<queue>_0` už vůbec nekonzumuje, takže ho `reload-consumers` bez `-l` mine (pokryto v `ConsumerControlQueueTest`). Label nesmí obsahovat oddělovač `_` (`QUEUE_NAME_PARTS_DELIMITER`) ani být prázdný - hlídá `Manager::validateLabel()`, která vyhazuje `Exception\InvalidArgumentException`.

Vedle `DIE` existuje druhá řídicí zpráva `SHUTDOWN` (`publishShutdown()`, posílá ji `shutdown-consumers` se stejným cílením přes label). Liší se jen exit kódem po dojetí rozdělaného jobu: `DIE` ukončí konzumera přes `die()` (exit 0, supervisor ho typicky restartuje), `SHUTDOWN` přes `exit(Producer::NICE_SHUTDOWN_EXIT_CODE)` (= 100). Ten kód patří do supervisor `exitcodes` při `autorestart=unexpected`, takže konzumer už znovu nenaběhne - "nice shutdown" pro řízené zastavení (např. před restartem serveru). Řídicí fronty jsou durable, takže zpráva navíc v nich zůstane ležet a sebere ji až příští konzumer po startu - u unikátních labelů se proto posílá `NUMBER = 1`. Detaily a vzor konfigurace supervisoru viz README sekce 6.

Totéž co `SHUTDOWN` spustí i SIGTERM (`StopSignal`, instanci drží `BackgroundQueue::getStopSignal()`). Obsluhu zapíná až konzumer (`listen()`), aby ji neměla vlastní implementace `Consumer`, která na příznak nereaguje. Proces smí handler ukončit rovnou jen během `idle()`, kdy konzumer nemá převzatý job; callback AMQP proto před `ack` volá `busy()`. Jindy se jen nastaví příznak a skončí se na `exitIfRequested()` po dojetí jobu.

### Broker nad databází (src/Broker/Dbal/)

Druhá hotová implementace `Producer`/`Consumer`, bez RabbitMQ. Budíček = sloupec `processed_by_broker`:
`save()` nového jobu ho v broker módu nastaví na 1, `Producer::publish()` ho (znovu) nastaví na 1 a na
PostgreSQL pošle `pg_notify` (kanál `bq_<tableName>`), `Manager::takeJob()` vybere pod `FOR UPDATE SKIP LOCKED`
nejstarší job nejvyšší priority ve `READY_TO_PROCESS_STATES` s uplynulým odkladem (SQL podoba
`BackgroundJob::computeAvailableFrom()`, porovnává se s časem PHP) a podmíněným UPDATE 1 -> 0 ho převezme -
exkluzivita jako jedna zpráva v RabbitMQ. Pak už jen `processJob()`. Konzumer umřelý mezi převzetím a
claimem = ztracená zpráva (`republishLostMessages()` ji po `lostMessageTimeout` publikuje znovu). Řídicí
zprávy (`DIE`/`SHUTDOWN`, s labelem nebo sdílené) jsou řádky v `<tableName>_control`, braly se podmíněným
DELETE; sémantika cílení stejná jako u AMQP (konzumer s labelem čte jen své). Čekání: `Pdo\Pgsql::getNotify()` (PHP 8.4+, na starších `PDO::pgsqlGetNotify()`, od PHP 8.5 deprecated)
na PostgreSQL, `usleep(pollInterval)` jinde. Spadlé spojení (`ConnectionException`, na PostgreSQL i `PDOException` z čekání na NOTIFY) konzumer zahodí a po 5 s
zkusí znovu; jiné výjimky ho shodí. Label validuje tatáž pravidla jako u AMQP (`PhpAmqpLib\Manager::validateLabel`). Sloupec je na PostgreSQL boolean, proto se v SQL píše `TRUE`/`FALSE`.
Testy `DbalBrokerTest` běží nad oběma DB (`driverProvider`, PostgreSQL jen s `PROJECT_PG_HOST`), konzumer
v subprocesu je fixtura `dbalConsumerWorker.php`, callbacky `Tests\Support\Helper\DbalRecorder`.

### Leader clusteru (src/Leader.php) - konzumeři jen na jednom uzlu

`PhpAmqpLib\Consumer` bere joby jen na uzlu, kde `leaderFile` (default `/run/cluster-leader/is-leader`) obsahuje `1` - zapisuje ho infrastruktura (keepalived). Režim zapíná existence **adresáře** souboru (mount z infrastruktury; mimo cluster není → konzumeři berou vždy), chybějící soubor v existujícím adresáři = není leader, `leaderFile: null` = vypnuto natvrdo (v konstruktoru proto `array_key_exists`, ne `isset`). Ne-leader čte jen řídicí frontu (DIE/SHUTDOWN fungují všude), leader konzumuje všechno; ztrátu leaderství konzumer zjistí v `wait()` s timeoutem (`LEADER_POLL_INTERVAL`), odpojí se od front s joby a vrátí se k čekání - smyčka v `consume()` končí až zpracovaným jobem. `leaderStartDelay` se měří od **mtime** souboru (infrastruktura ho přepisuje jen při změně), ne od startu procesu. Pokryto v `ConsumerControlQueueTest` (fixtura `consumerWorker.php` bere leaderFile jako 3. argument). Uživatelsky README 6.3.

### Konzolové příkazy (src/Console/)

Všechny příkazy kromě `ConsumeCommand` rozšiřují lokální abstraktní `Command`, který obaluje běh do `ADT\CommandLock` (`FileSystemStorage` pod `tempDir`), takže nemohou běžet souběžně samy se sebou.

- `background-queue:process` - vstupní bod pro cron (spouštět každou minutu).
- `background-queue:consume [queue] -j <jobs> -p <priorities> -l <label>` - dlouhoběžící brokerový konzumer; `-p` přijímá rozsahy jako `20-40`, `25-`, `-20`; `-l` je volitelný label pro cílený restart.
- `background-queue:monitor` - denní monitoring (spouštět cronem o půlnoci): `reportStuckJobs()` spočítá joby v `TEMPORARILY_FAILED`, `PERMANENTLY_FAILED` a `PROCESSING` běžící déle než 24 h (tepající hung callback, na který reaper nedosáhne) a `READY`/`WAITING` nespuštěné déle než 24 h od `availableFrom` (pojistky je jen vracejí do brokera, zpracování neověří) a je-li co hlásit, pošle report do loggeru (critical při PERMANENTLY_FAILED / dlouhém PROCESSING / dlouhém READY, jinak warning).
- `background-queue:reload-consumers <number> [queue] [-l label1,label2]` a `background-queue:shutdown-consumers <number> [queue] [-l label1,label2]` (řízené zastavení = reload, ale s exit kódem `NICE_SHUTDOWN_EXIT_CODE`, který supervisor nerestartuje). Oba stojí na společném `ConsumersControlCommand`, který drží cílení, validaci vstupu (`number` musí být číslo - jinak by kvůli porovnání int se stringem v PHP 8 vznikla nekonečná smyčka) i trim labelů; potomek dodá jen typ zprávy.
- `background-queue:clear-finished [days]`.

### Hromadný insert

`startBulk()` / `endBulk()` s `bulkSize` dávkují více volání `publish()` do jediného `INSERT`u s více `VALUES` (`insertMultipleEntities()`), zabaleno do transakce, aby bylo možné získat vložená ID.
