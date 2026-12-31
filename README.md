# BackgroundQueue

Komponenta umožňuje zpracovávat úkoly na pozadí pomocí cronu nebo brokera - databázového (`Broker\Dbal`, MySQL/MariaDB/PostgreSQL, bez další služby) nebo AMQP (RabbitMQ). Vhodné pro dlouhotrvající requesty, komunikaci s API nebo odesílání webhooků či e-mailů.

Komponenta využívá vlastní doctrine entity manager pro ukládání záznamů do fronty. Tím pádem fungování komponenty není ovlivněno aplikačním entity managerem a naopak.

## 1. Instalace a konfigurace

### 1.1 Instalace

```
composer require adt/background-queue
```

### 1.2 Registrace a konfigurace

BackgroundQueue přebírá pole následujících parametrů:

```php
$connection = [
	'serverVersion' => '8.0',
	'driver' => 'pdo_mysql',
	'host' => $_ENV['DB_HOST'],
	'port' => $_ENV['DB_PORT'],
	'user' => $_ENV['DB_USER'],
	'password' => $_ENV['DB_PASSWORD'],
	'dbname' => $_ENV['DB_DBNAME'],
];

$backgroundQueue = new \ADT\BackgroundQueue\BackgroundQueue([
	'callbacks' => [
		'processEmail' => [$mailer, 'process'],
		'processEmail2' => [ // možnost specifikace jiné fronty pro tento callback
			'callback' => [$mailer, 'process'],
			'queue' => 'general',
			'clearParametersOnFinish' => true, // nepovinné, přebíjí globální volbu, viz 2.6
		],
	]
	'notifyOnNumberOfAttempts' => 5, // počet pokusů o zpracování záznamu před zalogováním
	'tempDir' => $tempDir, // cesta pro uložení zámku proti vícenásobnému spuštění commandu
	'connection' => $connection, // Doctrine\Dbal\Connection
	'queue' => $_ENV['PROJECT_NAME'], // název fronty, do které se ukládají a ze které se vybírají záznamy
	'bulkSize' => 1, // velikost dávky při vkládání více záznamů najednou
	'tableName' => 'background_job', // nepovinné, název tabulky, do které se budou ukládat jednotlivé joby
	'logger' => $logger, // nepovinné, musí implementovat psr/log LoggerInterface
	'onBeforeProcess' => function(array $parameters) {...}, // nepovinné
	'onError' => function(Throwable $e, array $parameters) {...},  // nepovinné
	'onAfterProcess' => function(array $parameters) {...}, // nepovinné
	'onProcessingGetMetadata' => function(array $parameters): ?array {...}, // nepovinné
	'stalledJobTimeout' => 3600, // nepovinné, po kolika sekundách bez zápisu se job ve stavu PROCESSING považuje za osiřelý (0 = vypnuto), viz 2.4
	'heartbeatInterval' => 60, // nepovinné, minimální prodleva v sekundách mezi dvěma zápisy heartbeat(), viz 2.4
	'lostMessageTimeout' => 3600, // nepovinné, po kolika sekundách bez zápisu se u jobu ve stavu READY/TEMPORARILY_FAILED považuje zpráva v brokeru za ztracenou a publikuje se znovu (0 = vypnuto), viz 2.5
	'leaderFile' => '/run/cluster-leader/is-leader', // nepovinné (toto je default), soubor s `1`, když je tento uzel leader clusteru - konzumeři berou joby jen na něm; režim zapíná existence adresáře souboru, null = vypnuto, viz 6.3
	'leaderStartDelay' => 30, // nepovinné, kolik sekund musí být uzel leaderem (mtime leaderFile), než na něm konzumeři začnou, viz 6.3
	'allowedParameterClasses' => [\Nette\Mail\Message::class, \Nette\Mail\MimePart::class], // nepovinné, třídy objektů, které smí obsahovat parametry jobu (DateTime a DateTimeImmutable vždy), viz 2.1
	'finishedJobRetention' => 0, // nepovinné, po kolika sekundách od vyřízení `background-queue:process` smaže FINISHED a REDUNDANT joby (0 = nemazat, default), viz 2.6
	'clearParametersOnFinish' => false, // nepovinné, po úspěšném dokončení vymazat parametry jobu (lze i u callbacku), viz 2.6
	'parametersFormat' => \ADT\BackgroundQueue\Entity\BackgroundJob::PARAMETERS_FORMAT_SERIALIZE, // nepovinné, určuje v jakém formátu budou do DB ukládána data v `background_job.parameters` (@see \ADT\BackgroundQueue\Entity\BackgroundJob::setParameters),
]);
```

Tabulku jobů (a u `Broker\Dbal` řídicí tabulku `<tableName>_control`) definuje knihovna, projekt ji nemapuje ani needituje:

- **Projekt s Doctrine ORM a migracemi:** zaregistrujte `ADT\BackgroundQueue\Doctrine\SchemaSubscriber` do event manageru ORM (adt/background-queue-nette to dělá sám). Tabulky fronty pak patří do schématu entit, `migrations:diff` vygeneruje jejich vznik i každou změnu po aktualizaci knihovny jako běžnou migraci a deploy ji ukáže v plánu migrací. Entita namapovaná na tabulku fronty generování schématu shodí. Fronta v jiné databázi než entity (`connection`) se do schématu nepřidá.
- **Projekt bez Doctrine ORM, nebo s frontou v jiné databázi než entity:** definici dává `BackgroundQueue::addTableToSchema()`, tabulku zakládá a mění vlastní migrace projektu nad databází fronty. Command `background-queue:update-schema` od verze 6.3 není.

```php
$entityManager->getEventManager()->addEventSubscriber(
	new \ADT\BackgroundQueue\Doctrine\SchemaSubscriber($backgroundQueue, withControlTable: $dbalBroker)
);
```

### 1.3 Broker (optional)

You can use this package with any message broker. Your producer or consumer just need to implement `ADT\BackgroundQueue\Broker\Producer` or `ADT\BackgroundQueue\Broker\Consumer`.

Hotové implementace jsou dvě:

- `Broker\Dbal` - **broker nad samotnou databází jobů** (MySQL 8+ / MariaDB 10.6+ / PostgreSQL), bez další služby. Viz 1.3.1.
- `Broker\PhpAmqpLib` - RabbitMQ přes `php-amqplib/php-amqplib`. Viz 1.3.2.

#### 1.3.1 Broker nad databází (`Broker\Dbal`)

Tabulka jobů je v téhle knihovně vždy zdrojem pravdy a broker nese jen „budíček“ s ID jobu. `Broker\Dbal`
proto žádnou další službu nepotřebuje: budíčkem je sloupec `processed_by_broker` (1 = job čeká na
konzumera, 0 = konzumer si ho vzal), konzumer si job bere podmíněným UPDATE pod `FOR UPDATE SKIP LOCKED`,
takže ho dostane právě jeden. Priorita i odklad se čtou z řádku (žádné prioritní ani TTL fronty), řídicí
zprávy pro `reload-consumers` / `shutdown-consumers` leží v tabulce `<tableName>_control` (založí se sama).
Probouzení konzumerů: na PostgreSQL `LISTEN`/`NOTIFY` (reakce hned), na MySQL polling po `pollInterval` ms
(default 1000). Na PostgreSQL se konzumer po `pollInterval` bez notifikace zeptá také: najde tím odložené joby,
na které žádná notifikace nepřijde, a pozná mrtvé spojení. Vše ostatní (claim, `serialGroup`, opakování,
ztracené zprávy, leader clusteru, labely, nice shutdown, `--jobs`, `--priorities`) funguje stejně jako s RabbitMQ.

```php
// $connection = DBAL connection aplikace (totéž, co dostává fronta) - broker si z něj vezme jen
// parametry a otevře si vlastní spojení (konzumer na něm čeká / drží LISTEN)
$manager = new \ADT\BackgroundQueue\Broker\Dbal\Manager($connection, 'background_job', ['pollInterval' => 1000]);
$producer = new \ADT\BackgroundQueue\Broker\Dbal\Producer($manager);
$consumer = new \ADT\BackgroundQueue\Broker\Dbal\Consumer($manager, $backgroundQueue);

$backgroundQueue = new \ADT\BackgroundQueue\BackgroundQueue([
	...
	'producer' => $producer,
]);
```

Kdy ho použít: všude, kde je k dispozici jen databáze (dvouuzlové zóny bez brokera s kvorem, malé
aplikace, PostgreSQL). Konzumer umřelý mezi převzetím a claimem nechá job s příznakem 0 a stavem READY -
to je přesně „ztracená zpráva“, kterou `background-queue:process` po `lostMessageTimeout` publikuje znovu
(viz 2.5), takže cron `process` má běžet i s tímto brokerem. Na Galera/PXC platí totéž co u RabbitMQ:
konzumeři jen na leaderovi (6.3). `postponeBy`/`expiration` producer ignoruje - odklad je v řádku a konzumer
ho respektuje při výběru. Jeden rozdíl oproti RabbitMQ: backoff po dočasné chybě se tu (stejně jako v cron
módu) měří od **začátku** neúspěšného pokusu (`last_attempt_at`), ne od jeho selhání - job, který běžel
déle, než činí jeho odklad, se tak opakuje hned.

#### 1.3.2 php-amqplib installation

Because using of `php-amqplib/php-amqplib` is optional, it doesn't check your installed version against the version with which this package was tested. That's why it's recommended to add to your composer:

```json
{
  "conflict": {
    "php-amqplib/php-amqplib": "<3.0.0 || >=4.0.0"
  }
}
```

This version of `php-amqplib/php-amqplib` also need `ext-sockets`. You can add it to your Dockerfile like this:

```Dockerfile
docker-php-ext-install sockets
```

and then run:

```
composer require php-amqplib/php-amqplib
```

This makes sure you avoid BC break when upgrading `php-amqplib/php-amqplib` in the future.


#### 1.3.3 php-amqplib configuration
```php
$connectionParams = [
    'host' => $_ENV['RABBITMQ_HOST'],
    'user' => $_ENV['RABBITMQ_USER'],
    'password' => $_ENV['RABBITMQ_PASSWORD']
];
$queueParams = [
    'arguments' => ['x-queue-type' => ['S', 'quorum']]
];

// nepovinné: per-queue AMQP argumenty
// klíč = část názvu fronty, hodnota = argumenty aplikované na každou frontu, jejíž název daný řetězec obsahuje
// příklad: fronta "transcribe" poběží přes single active consumer (jen jeden aktivní consumer napříč všemi)
$queueArguments = [
    'transcribe' => ['x-single-active-consumer' => ['t', true]]
];

$manager = new \ADT\BackgroundQueue\Broker\PhpAmqpLib\Manager($connectionParams, $queueParams, $queueArguments);
$producer = new \ADT\BackgroundQueue\Broker\PhpAmqpLib\Producer();
$consumer = new \ADT\BackgroundQueue\Broker\PhpAmqpLib\Consumer();

$backgroundQueue = new \ADT\BackgroundQueue\BackgroundQueue([
	...
	'producer' => $producer,
	'waitingJobExpiration' => 1000, // nepovinné, délka v ms, po které se job pokusí znovu provést, když čeká na dokončení předchozího
]);
```

Spojení má zapnuté TCP keepalive: když zanikne bez rozloučení (restart RabbitMQ za NATem, výpadek sítě), konzument to do dvou minut pozná, skončí výjimkou a supervisor ho spustí znovu. Bez toho by čekal na mrtvém spojení navždy. Program v supervisoru proto musí mít `autorestart` (viz [Řízené zastavení](#62-řízené-zastavení-nice-shutdown)).


## 2 Použití

### 2.1 Přidání záznamu do fronty a jeho zpracování

```php
namespace App\Presenters;

use ADT\BackgroundQueue\BackgroundQueue;

class Mailer
{
    private BackgroundQueue $backgroundQueue

    public function __construct(BackgroundQueue $backgroundQueue)
    {
        $this->backgroundQueue = $backgroundQueue;
    }

	public function send(Invoice $invoice) 
	{
		$callbackName = 'processEmail';
		$parameters = [
			'to' => 'hello@appsdevteam.com',
			'subject' => 'Background queue test'
			'text' => 'Anything you want.'
		];
		$serialGroup = 'invoice-' . $invoice->getId();
		$identifier = 'sendEmail-' . $invoice->getId();
		$isUnique = true; // always set to true if a callback on an entity should be performed only once, regardless of how it can happen that it is added to your queue twice
		$availableAt = new \DateTimeImmutable('+1 hour'); // earliest time when the record should be processed

		$this->backgroundQueue->publish($callbackName, $parameters, $serialGroup, $identifier, $isUnique, $availableAt);
	}
	
	public function process(string $to, string $subject, string $text) 
	{
	    // own implementation
	}
}
```

Záznam se uloží ve stavu `READY`.

Parametr `$parameters` může přijímat jakýkoliv běžný typ (pole, objekt, string, ...) či jejich kombinace (pole objektů), a to dokonce i binární data.

Parametry obsahující jiné objekty než `DateTimeInterface` se ukládají přes `serialize()`. Při zpracování se z nich smí vytvořit jen objekty tříd uvedených v `allowedParameterClasses` (a vždy `DateTime` a `DateTimeImmutable`; enumy nejsou omezené), a to včetně vnořených objektů - např. `Nette\Mail\Message` potřebuje i `Nette\Mail\MimePart` a případně `Nette\Utils\DateTime`. Obsahují-li parametry jinou třídu, job skončí ve stavu `PERMANENTLY_FAILED` s chybou, která třídu jmenuje. Brání to object injection, pokud by se do tabulky dostal podvržený záznam.

Parametr `$serialGroup` je nepovinný - jeho zadáním zajistítě, že všechny joby se stejným serialGroup budou provedeny sériově. Job, který ve své skupině narazí na dosud nedokončeného předchůdce, se odloží do stavu `WAITING`; jakmile předchůdce dojede, jeho konzument sám vrátí hlavu skupiny (nejvyšší priorita, při shodě nejnižší ID) na `READY` a znovu ji zařadí do brokera. `background-queue:process` totéž dělá jako záchrannou síť pro případ, že by k probuzení nedošlo (zabitý konzument, ztracená zpráva).

Parametr `$identifier` je nepovinný - pomocí něj si můžete označit joby vlastním identifikátorem a následně pomocí metody `getUnfinishedJobIdentifiers(array $identifiers = [])` zjistit, které z nich ještě nebyly provedeny. Za nedokončený se nepovažuje job ve stavu `FINISHED`, `REDUNDANT` ani `PERMANENTLY_FAILED` - trvale selhaný job už znovu nepoběží, takže by jinak zůstal „nedokončený" navždy.

Parametr `$coalesceThreshold` je nepovinný a slouží ke slučování (coalescingu) překrývajících se jobů ve stejné `serialGroup`. Vyžaduje, aby byl nastaven i `$serialGroup` (jinak se vyhodí výjimka) - ten určuje rozsah slučování. Když se job se zadaným prahem **spustí**, označí všechny ostatní dosud nezpracované joby téže `serialGroup`, jejichž práh je **vyšší nebo stejný**, za `REDUNDANT` - tedy ty, které svým během pokryje.

Typický příklad je úloha typu "přepočítej od X dál": job "přepočítej od dokladu 150" pohltí čekající joby "přepočítej od dokladu 151", "od 152" atd., protože je svým během stejně zpracuje. Rozhodnutí o redundanci dělá vždy ten "širší" job (s nižším prahem) v okamžiku svého spuštění - ví totiž jistě, co všechno přepočítá. Ruší se jen joby, které ještě nezačaly běžet; už běžící (`PROCESSING`) ani dokončené joby zůstanou nedotčené.

```php
$this->backgroundQueue->publish(
	'recalculateStock',
	['itemId' => 1, 'fromDocument' => 150],
	serialGroup: 'stock-item-1', // rozsah slučování (např. jedna skladová položka)
	coalesceThreshold: 150,       // job pohltí všechny nedokončené joby téže skupiny s prahem >= 150
);
```

Pozor: pořadí zpracování v rámci `serialGroup` se řídí prioritou a ID (pořadím vložení), nikoli prahem. Coalescing tedy spolehlivě šetří práci, dokud joby s nižším prahem vznikají dříve (mají nižší ID). Pokud výjimečně vznikne dříve job s vyšším prahem, oba joby doběhnou - výsledek je korektní, jen bez úspory.

Pokud callback vyhodí `ADT\BackgroundQueue\Exception\PermanentErrorException` nebo jakoukoli PHP `Error` (chyba v kódu — `TypeError`, dělení nulou, volání metody nad `null`, špatně pojmenovaný argument, ...), záznam se uloží ve stavu `PERMANENTLY_FAILED` a je potřeba jej zpracovat ručně. Chybu v kódu opakování nespraví, takže se takový job neopakuje.

Pokud callback vyhodí `ADT\BackgroundQueue\Exception\WaitingException`, původní záznam se uzavře jako `FINISHED` a místo něj se publikuje jeho klon s odkladem `waitingJobExpiration`. Počítadlo pokusů se tedy nezvyšuje - job se zkusí znovu jako nový záznam. (Nepleťte si to se stavem `WAITING`, do kterého se odkládají joby čekající na předchůdce ve své `serialGroup`.)

Pokud callback vyhodí `ADT\BackgroundQueue\Exception\DieException`, zpracuje se vše dál podle exception, která je v `->getPrevious()` (a pokud žádná není, tak jako při `ADT\BackgroundQueue\Exception\PermanentErrorException`). Poté je (už před další iterací) konzumer ukončen.
Toho lze využít například v `onError`, pokud v aplikaci dojde k uzavření Doctrine Entity manageru a další iterace konzumera by opět skončili chybou.

```php
public function onError(\Throwable $exception) {

	// Příklad 1: Bude to neopakovatelná chyba a konzumer se před další iterací ukončí.
	if (!$this->entityManager->isOpen()) {
		throw new \ADT\BackgroundQueue\Exception\DieException('EM is closed.');
	}

	// Příklad 2: Bude se zpracovávat dle toho, co je v $exception, tedy pokud je $exception instanceof TemporaryErrorException, tak to bude opakovatelná chyba, ale konzumer se také před další iterací ukončí. Používá se například pri deadlocku.
	if (!$this->entityManager->isOpen()) {
		throw new \ADT\BackgroundQueue\DieException('EM is closed. Reason: ' . $exception->getMessage(), $exception->getCode(), $exception);
	}
}
```

Pokud callback vyhodí jakoukoliv jinou exception, záznam se uloží ve stavu `TEMPORARILY_FAILED` a zkusí se zpracovat při přištím spuštění `background-queue:process` commandu (viz níže). Po `notifyOnNumberOfAttempts` je zaslána notifikace. Prodleva mezi každým dalším opakováním je prodloužena o dvojnásobek času, maximálně však na dobu 16 minut.

Ve všech ostatních případech se záznam uloží jako úspěšně dokončený ve stavu `STATE_FINISHED`.

### 2.2 Commandy

`background-queue:process` Bez využití brokera zpracuje všechny záznamy ve stavu `READY`, `TEMPORARILY_FAILED`, `WAITING` a `BROKER_FAILED`. V případě využití brokera zařadí znovu do brokera (a přepne na `READY`) záznamy ve stavu `STATE_BACK_TO_BROKER`, zpracuje rovnou záznamy ve stavu `BROKER_FAILED` (těm se publikace do brokera nepovedla), pustí do hry hlavu každé skupiny, která má nějaký job ve stavu `WAITING` (záchranná síť pro případ, že by ji neprobudil konzument předchůdce), a znovu publikuje joby se ztracenou zprávou (viz 2.5). Command je ideální spouštět cronem každou minutu. Stav `STATE_BACK_TO_BROKER` je typicky nastaven ručně v databázi těm záznamům, které chceme nechat znovu zpracovat.

`background-queue:monitor` Jednorázově spočítá zaseklé joby: stavy `TEMPORARILY_FAILED` a `PERMANENTLY_FAILED` — jediné dva, ve kterých se joby drží dlouhodobě (ostatní stavy mají aktivní pojistku, viz 2.4 a 2.5) — a k tomu joby ve stavu `PROCESSING` běžící déle než 24 hodin. Ty kryjí jediný slepý bod reaperu: callback zaseknutý v nekonečné smyčce, který si přes middleware pořád posílá tep, takže pro reaper nikdy nezestárne. Nakonec hlásí joby ve stavech `READY` a `WAITING`, které by už měly běžet (měřeno od vzniku, resp. posledního pokusu, plus odklad) a déle než 24 hodin se nespustily. Pojistky je totiž jen znovu posílají do brokera, a když se tam nikdy nezpracují (mrtví konzumenti, zaseknutá skupina, opakovaně selhávající odklad do `WAITING`), točily by se bez povšimnutí. Na výstup vypíše stavy s nenulovým počtem (všechny jen s `-v`, ať cron neposílá e-mail, když není co hlásit) a je-li co hlásit, pošle report i do loggeru: s úrovní `critical`, obsahuje-li `PERMANENTLY_FAILED`, dlouhoběžící `PROCESSING` nebo dlouho nespuštěné `READY` joby (nic z toho se bez ručního zásahu nespraví), jinak `warning`. Dlouhý `WAITING` sám `critical` není - příčinou bývá předchůdce ve skupině, který se v reportu objeví sám za sebe. Ideální spouštět cronem jednou denně o půlnoci (`0 0 * * *`).

`background-queue:clear-finished` Smaže všechny vyřízené záznamy — stavy `FINISHED` i `REDUNDANT` (nadbytečné duplicity a joby pohlcené coalescingem). Maže po dávkách 1000 řádků, takže ani velká tabulka nedrží dlouhé zámky. Průběžné mazání bez cronu viz `finishedJobRetention` (2.6).

`background-queue:clear-finished 14` Totéž, ale jen záznamy vyřízené před více než 14 dny. Stáří se měří od vyřízení (`finished_at`), ne od vzniku záznamu; u starých řádků bez vyplněného `finished_at` se bere `created_at`.

`background-queue:reload-consumers NUMBER [QUEUE] [-l LABEL1,LABEL2,...]` Pošle NUMBER restartovacích (DIE) zpráv. Bez `-l` do sdílené řídicí fronty dané QUEUE, s `-l` cíleně do řídicí fronty každého uvedeného labelu - do každé z nich NUMBER zpráv (viz sekce [Restart a zastavení konzumerů](#6-restart-a-zastavení-konzumerů)).

`background-queue:shutdown-consumers NUMBER [QUEUE] [-l LABEL1,LABEL2,...]` Funguje stejně jako `reload-consumers` (stejné cílení přes QUEUE a `-l`), ale místo restartu konzumery **řízeně zastaví** - dojedou rozdělaný job, další si nevezmou a ukončí se exit kódem určeným k tomu, aby je supervisor už znovu nenastartoval (viz sekce [Řízené zastavení](#62-řízené-zastavení-nice-shutdown)).

Všechny commandy jsou chráněny proti vícenásobnému spuštění.

### 2.3 Callbacky

Využivát můžete také 2 callbacky `onBeforeProcess` a `onAfterProcess`, v nichž například můžete provést přepinání databází.

### 2.4 Osiřelé joby (zabitý consumer)

Když consumer umře uprostřed callbacku, nezapíše výsledek a záznam zůstane ve stavu `PROCESSING`. Ten stav
není mezi zpracovatelnými, takže ho už nikdo nikdy nevyzvedne — a u jobů se `serialGroup` je to horší:
běžící job se bere jako překážka, takže se celá skupina natrvalo zasekne ve stavu `WAITING`.

Dokud jde o chybu, kterou PHP stihne obsloužit (výjimka, fatální chyba), řeší to standardní stavový automat.
Proti tvrdému ukončení procesu (SIGKILL od OOM killeru, pád kontejneru, reboot hostu) se ale uvnitř procesu
zajistit nedá nic — žádný PHP kód se už nespustí. Na to je reaper: `background-queue:process` na začátku
každého běhu vrátí joby, které jsou ve stavu `PROCESSING` a déle než `stalledJobTimeout` sekund se do nich
nikdo nezapsal, do stavu `TEMPORARILY_FAILED`. Odtud je vezme běžná cesta opakování.

Živost se záměrně nezjišťuje ze sloupce `pid`. Ten platí jen v rámci jednoho kontejneru, takže cron na jiném
hostu o něm nemůže nic tvrdit, a při jednom procesu na job se navíc rychle recykluje. Místo toho se posuzuje
sloupec `updated_at`, který posune dopředu každý zápis do jobu.

Reaper tedy potřebuje odlišit „běží dlouho" od „consumer umřel". K tomu slouží tep: `updated_at` se posouvá
dopředu i během běhu callbacku, takže `stalledJobTimeout` nemusí být nastavený podle nejdelšího možného běhu.

**Máte-li nainstalovaný `BackgroundQueueMiddleware` (viz 6), děje se to samo a nemusíte udělat nic.** Middleware
sedí na aplikačním DBAL spojení, takže každý dotaz callbacku pošle tep — automaticky pro všechny joby, bez
jediného řádku v jejich kódu. Throttling drží zátěž na jednom `UPDATE` za `heartbeatInterval` sekund na
běžící job bez ohledu na to, kolik dotazů callback udělá.

Zbývají dva případy, kdy tep sám nedojde:

- callback má dlouhý úsek **bez dotazů do databáze** (generování souboru v paměti, čekání na cizí API),
- callback visí v **jednom dlouhém dotazu** — tep se pošle až po jeho dokončení.

Pro ty je `heartbeat()` veřejná metoda, kterou si callback může zavolat sám:

```php
foreach ($tisiceZaznamu as $zaznam) {
	$backgroundQueue->heartbeat();
	// ... vlastní práce ...
}
```

Volat ji lze jakkoli často — zapisuje nejvýš jednou za `heartbeatInterval` sekund a mimo zpracování jobu
nedělá nic.

Bez middlewaru a bez volání `heartbeat()` tep nechodí vůbec a reaper se řídí jen tím, kdy do jobu naposledy
zapsala samotná fronta (typicky claim). V takovém případě nechte `stalledJobTimeout` s velkou rezervou.

### 2.5 Ztracené zprávy (job bez zprávy v brokeru)

Řádek v databázi je zdroj pravdy, ale k životu ho v broker módu probouzí jediná zpráva v RabbitMQ — a ta
může zaniknout: proces umře mezi DB zápisem a publishem, publish zůstane viset v transakčním bufferu bez
nainstalovaného middlewaru, consumer spadne mezi ackem a claimem, výpadek sítě těsně po `basic_publish`,
ruční purge fronty. Job ve stavu `READY` nebo `TEMPORARILY_FAILED` by pak visel navždy — a job se
`serialGroup` by s sebou blokoval i celou svou skupinu.

Pojistkou je `background-queue:process`: joby v těchto dvou stavech, do kterých déle než `lostMessageTimeout`
sekund nikdo nezapsal a kterým už uplynul případný odklad (`availableFrom`), publikuje znovu. Falešný poplach
je neškodný — pokud zpráva jen dlouho čekala v zaplněné frontě, duplicitní doručení zahodí podmíněný claim.
Nastavte proto `lostMessageTimeout` s rezervou nad běžnou dobu čekání zprávy ve frontě, ať duplicity
nevznikají zbytečně. Každý republish se zaloguje s úrovní `warning`.

### 2.6 Citlivá data a retence dokončených jobů

Parametry jobu leží v tabulce čitelně (JSON nebo `serialize()`) - u e-mailu je to celá zpráva včetně příjemce
a obsahu, třeba jednorázového kódu. Dokončené joby se ve výchozím stavu nemažou, takže tam data zůstávají
navždy. Na to jsou dvě nezávislé volby:

**`clearParametersOnFinish`** - po úspěšném dokončení (`FINISHED`, včetně `SkipException` a uzavřeného jobu
po `WaitingException`) a při označení za `REDUNDANT` se z řádku vymažou parametry. Zbytek řádku (stav, časy,
`identifier`, `metadata`, `error_message`) zůstává pro diagnostiku. Nastavuje se globálně, nebo u
jednotlivého callbacku, kde přebíjí globální hodnotu:

```php
'callbacks' => [
	'sendEmail' => [
		'callback' => [$mailer, 'processSend'],
		'clearParametersOnFinish' => true,
	],
],
```

- Selhaným ani čekajícím jobům se parametry nemažou - bez nich by nešlo zjistit, s čím callback selhal,
  a opakovaný pokus by neměl s čím běžet.
- Klon, který po sobě job nechává (`RECURRING`, `WaitingException`), parametry dostane; vymažou se až jemu
  po jeho dokončení.
- Dokončený job s vymazanými parametry už nejde znovu spustit ručním přepnutím do `BACK_TO_BROKER` -
  callback by dostal prázdné parametry.
- `metadata` z `onProcessingGetMetadata` se nemažou; co do nich aplikace dá, za to odpovídá sama.

**`finishedJobRetention`** - počet sekund od vyřízení (`finished_at`, u starých řádků bez něj `created_at`),
po kterém `background-queue:process` smaže joby ve stavech `FINISHED` a `REDUNDANT`. `TEMPORARILY_FAILED`,
`PERMANENTLY_FAILED`, `PROCESSING` ani čekající joby nemaže nikdy. Maže se na konci každého běhu `process`,
po dávkách 1000 řádků podle primárního klíče a nejvýš 10 dávek za běh, takže jeden běh smaže nejvýš
10 000 řádků, aby úklid nezdržel cron. Strop platí trvale, nejen pro první úklid velké tabulky: ten se
rozloží do více běhů, ale stejně tak úklid nestihne frontu, která mezi dvěma běhy `process` vyřídí víc než
10 000 jobů - tabulka pak dál roste. Takovou frontu uklízejte cronem `background-queue:clear-finished`
(bez stropu) nebo pouštějte `process` častěji. Výběr jde po indexu `(state, finished_at)`. Chyba úklidu se
jen zaloguje (`warning`), zpracování jobů neovlivní. Je to alternativa k cronu `background-queue:clear-finished`.

Obě volby jsou ve výchozím stavu vypnuté, takže se po aktualizaci nic nemaže samo. Důvody:

- `UNIQUE` job se označí za `REDUNDANT`, existuje-li **jakýkoli** starší job se stejným `identifier`,
  i dokončený. Po smazání dokončeného jobu se proto stejný `UNIQUE` job při dalším publikování znovu
  provede - záruka „jen jednou“ platí jen po dobu retence. Retenci nastavte delší, než je okno, ve kterém
  se duplicity mohou objevit.
- Aplikace může dokončené joby číst (audit, diagnostika, vlastní reporty) a mazat jí je bez jejího vědomí by
  byla změna chování.

Doporučení pro joby s osobními údaji nebo tajemstvími: `clearParametersOnFinish: true` u daného callbacku
(data zmizí hned po dokončení) a k tomu `finishedJobRetention` (např. `1209600` = 14 dní), aby tabulka
nerostla bez omezení a dokončené joby z ní mizely i s ostatními sloupci.

### 3 Monitoring

Při spuštění consumera se do tabulky `background_job` do sloupce `pid` uloží aktuální PID procesu. Nejedná se o PID z pohledu systému, ale o PID uvnitř docker kontejneru.

Při dokončení callbacku se do tabulky `background_job` do sloupce `memory` uloží informace o využité paměti před a po dokončení.
Pokud v commandu `background-queue:consume` využíváme parametr `jobs`, od verze PHP 8.2 se před každým jednotlivým zpracováním resetuje "memory peak" (metoda `memory_reset_peak_usage()`).

```
'notRealActual' => memory_get_usage(),
'realActual' => memory_get_usage(true),
'notRealPeak' => memory_get_peak_usage(),
'realPeak' => memory_get_peak_usage(true),
```

### 4 Vkládání po dávkách

Pokud vkládáme větší množství záznamů, může BackgroundQueue vkládat záznamy do DB efektivněji po dávkách pomocí `INSERT INTO table () VALUES (...), (...), ...`.
Velikost dávky se nastavuje parametrem `bulkSize`.
Začátek a konec dávkového vkládání záznamů uvedeme metodami `starBulk` a `endBulk`.
Bez započetí dávkového vkládání metodou `startBulk` bude vždy dávka velikosti 1, nehledě na parametr `bulkSize`.

```php
$this->backgroundQueueService->startBulk();
foreach ($data as $oneJobData) {
    $this->backgroundQueue->publish(...);
}
$this->backgroundQueueService->endBulk();
```

### 5 Prioritizace záznamů

Vkládaným záznamům máme možnost určit jejich prioritu. Později vložený záznam s větší prioritou má přednost při zpracování před dříve vloženým.

V nastavení určím, jaké priority budou využívány. Parametr je nepovinný s výchozí hodnotou `[1]`.

```
$backgroundQueue = new \ADT\BackgroundQueue\BackgroundQueue([
	...
	'priorities' => [10, 15, 20, 25, 30, 35, 40, 45, 50],
	...
]);
```

Přímo u jednotlivých callbacků pro zpracování záznamů lze určit jejich priority. Pokud callback nemá určenou prioritu, použije se nejvyšší dostupná priorita.

Pro příklad mějme následující typy úloh:

* Přepočet ACL
* Stahování dat z API třetích sran
* Rozesílání emailů (např. registrační emaily)

Běžně stahujeme data z API, což může být dlouhotrvající úloha. Pokud je však potřeba přepočítat ACL, nechceme, aby to bylo blokováno stahováním dat z API. A ještě přednostněji chceme odbavit občasné emaily při registraci.

```
$backgroundQueue = new \ADT\BackgroundQueue\BackgroundQueue([
	...
	'priorities' => [10, 15, 20, 25, 30, 35, 40, 45, 50],
	'callbacks' => [
		'email' => [$mailer, 'process'], // záznamy budou mít prioritu 10
		'aclRecalculation' => [
			'callback' => [$aclService, 'process'],
			'priority' => 20,
		],
		'dataImporting' => [
			'callback' => [$apiService, 'process'],
			'priority' => 30,
		],
	],
	...
]);
```

Příkazu `background-queue:consume` máme možnost nastavit pomocí parametru `-p`, jaký rozsah priorit má zpracovávat (např. `-p 10 `, `-p 20-40 `, `-p 25- `, `-p"-20"`, ...).
Můžeme tedy jednoho konzumera vyhradit například na rozesílání registračním emailů (`background-queue:consume -p 10`) a ostatní pro všechny úlohy (`background-queue:consume`).
Tím zajistíme, že rychlé odeslání registračního emailu nebude čekat na dlouho trvající úlohy, protože je odbaví první konzumer.
Ale pokud by se vyskytlo více požadavků na zasílání emailů, po nějaké době je začnou odbavovat všichni konzumeři.

Dále máme možnost prioritu nastavenou pro callback přetížit při vkládání záznamu v metodě `publish`. Například víme, že se jedná o rozesílání newsletterů.
Tedy se jedná o zasílání emailů, ale s nízkou prioritou zpracování.

```
$priority = null; // aplikuje se priorita 10 z nastavení pro callback
if ($isNewsletter) {
	$priority = 25;
}
$this->backgroundQueue->publish('email', $parameters, $serialGroup, $identifier, $isUnique, $availableAt, $priority);
```


### 6 Restart a zastavení konzumerů

Konzumery typicky spouští a hlídá [supervisor](http://supervisord.org/) - když proces skončí, podle konfigurace ho znovu nastartuje. Toho využívají příkazy `background-queue:reload-consumers` (restart) a `background-queue:shutdown-consumers` (řízené zastavení): pošlou konzumerovi řídicí zprávu, kterou si vyzvedne místo dalšího jobu. Řídicí zprávy chodí do vlastní fronty s nejvyšší prioritou (`<queue>_0`), takže je konzumer kontroluje dřív než prioritní fronty s joby.

V obou případech konzumer nejprve **dokončí právě zpracovávaný job** a teprve pak se ukončí - žádný job se neztratí ani nepřeruší.

#### 6.1 Cílený restart pomocí labelu

Příkazu `background-queue:consume` máme možnost nastavit parametrem `-l` (label) jmenovku konzumera. Konzumer s labelem dostane vlastní řídicí frontu (`<queue>_0_<label>`), takže ho lze pomocí `-l label1,label2,...` restartovat nebo zastavit cíleně, aniž by řídicí zprávu "snědl" jiný konzumer.
Aby šel každý konzumer řídit samostatně, dej každému unikátní label - konzumeři se stejným labelem totiž jednu řídicí frontu sdílejí. Bez labelu zůstává chování jako dřív: všichni konzumeři sdílejí jednu řídicí frontu.

> ⚠️ **Konzumer s labelem sdílenou řídicí frontu vůbec nekonzumuje.** `reload-consumers NUMBER` bez `-l` ho tedy **mine** - zpráva zůstane ležet ve sdílené frontě. Pokud nasazuješ labely na konzumery, které se dosud restartovaly bez `-l`, uprav i deploy skripty, jinak se z restartu tiše stane no-op.

> ⚠️ **S unikátními labely posílej NUMBER = 1.** Řídicí fronta je durable, takže každá zpráva navíc v ní zůstane ležet a sebere ji **až příští konzumer po startu**. U reloadu to znamená několik zbytečných restartů po sobě, u shutdownu je to horší: nově nastartovaný konzumer se okamžitě ukončí shutdown exit kódem a supervisor ho podle konfigurace níže už nenahodí. NUMBER > 1 dává smysl jen u sdílené fronty, kde odpovídá počtu konzumerů, které chceš zasáhnout.
>
> Zbylé řídicí zprávy vyčistíš purgnutím dané fronty, např. přes RabbitMQ Management (Queues -> `<queue>_0_<label>` -> Purge Messages) nebo pomocí `rabbitmqctl purge_queue <queue>_0_<label>`.

Label se stává součástí názvu fronty, proto nesmí obsahovat oddělovač `_` a nesmí být prázdný. Zároveň ho **drž stabilní** (typicky podle jména supervisor programu) - label odvozený od PID nebo časové značky by při každém startu založil novou trvalou frontu, kterou už nikdo nikdy nezkonzumuje ani nesmaže.

#### 6.2 Řízené zastavení (nice shutdown)

Někdy chceme konzumery zastavit a **nenechat je znovu nastartovat** - třeba před restartem serveru nebo údržbou. K tomu slouží `background-queue:shutdown-consumers`. Funguje úplně stejně jako `reload-consumers` (stejné cílení přes QUEUE a `-l`), jen konzumer po dojetí rozdělaného jobu skončí dohodnutým **exit kódem `100`** (`ADT\BackgroundQueue\Broker\PhpAmqpLib\Producer::NICE_SHUTDOWN_EXIT_CODE`) místo exit kódu `0` u reloadu.

Aby supervisor uměl odlišit "restartuj" (reload) od "nech být" (shutdown), nastav v konfiguraci hlídaného programu `exitcodes` na shutdown exit kód a `autorestart=unexpected`:

```ini
[program:bq-consumer]
command=php bin/console background-queue:consume
autorestart=unexpected
exitcodes=100
```

Sémantika `autorestart=unexpected` (mimochodem výchozí hodnota): supervisor restartuje proces jen tehdy, když skončí exit kódem, který **není** v `exitcodes`. Pak platí:

| Exit kód | Situace | Je v `exitcodes=100`? | Chování supervisoru |
|---|---|---|---|
| `0` | reload (DIE) i běžný konec | ne | "unexpected" -> **restartuje** |
| `100` | nice shutdown | ano (expected) | **nenastartuje** |
| jiný | pád procesu | ne | "unexpected" -> restartuje |

Výchozí `exitcodes` je `0`, proto je nutné ho přepsat na `100` - jinak by byl naopak restartován běžný konec a nice shutdown by se choval jako pád. Pozor také, že `autorestart` se uplatní až pro proces, který úspěšně naběhl (stav `RUNNING`); rozběh řídí `startsecs`/`startretries`.

**Zastavení signálem:** totéž udělá konzumer po SIGTERM, kterým ho zastavuje supervisor i `docker stop`. Čekající konzumer skončí hned, pracující dokončí rozdělaný job, další si nevezme a skončí exit kódem `100`. Na rozdíl od `shutdown-consumers` se signál týká jen konzumerů, kterým byl poslán, takže se hodí pro výměnu kontejneru, kdy vedle starých konzumerů už běží noví.

- Potřebuje `ext-pcntl`. Když v image chybí (instalace s `--ignore-platform-req`), chová se konzumer jako dřív: signál ho ukončí uprostřed jobu.
- Na dokončení jobu má konzumer jen čas, který mu dá supervisor (`stopwaitsecs`, výchozí 10 s) a Docker (`stop_grace_period`, výchozí 10 s). Docker má mít o něco víc než supervisor. Delší job se zabije a po `stalledJobTimeout` spustí znovu (viz 2.4).
- `sleep()`, `usleep()` a podobné čekání v callbacku signál zkrátí.

#### 6.3 Konzumeři jen na leaderovi clusteru (`leaderFile`)

Běží-li aplikace na více uzlech, ale do databáze smí zapisovat jen jeden (typicky Galera cluster: zámek `GET_LOCK` za `serialGroup` platí jen na uzlu, kde byl vzat, a souběžné zápisy ze dvou uzlů končí certifikačními konflikty), nesmí konzumeři na ostatních uzlech joby brát. Kdo je leader, rozhoduje infrastruktura (např. keepalived podle toho, který uzel drží floating IP) a zapisuje to do souboru; knihovna ho jen čte:

- existence **adresáře** souboru (default `/run/cluster-leader`) režim zapíná: mimo cluster adresář není a konzumeři berou joby vždy, v clusteru ho do kontejneru mountuje infrastruktura (`- /run/cluster-leader:/run/cluster-leader:ro`). Aplikace tedy nic nenastavuje,
- obsah `1` = tento uzel je leader, cokoli jiného **včetně chybějícího souboru** = není (adresář je, ale infrastruktura ještě nerozhodla - např. po rebootu),
- soubor se přepisuje **jen při změně stavu** - jeho mtime říká, odkdy uzel leaderem je. Z něj se počítá `leaderStartDelay`: nový leader čeká, než ten předchozí stihne své konzumery zastavit, aby se joby obou uzlů nepřekrývaly. Měří se od mtime, ne od startu procesu, protože konzumer se po každém jobu typicky restartuje a nesmí pokaždé čekat znovu.

Konzumer (`background-queue:consume`) se pak chová takto:

- **není leader** - čte jen řídicí frontu, front s joby se nedotkne. `reload-consumers` / `shutdown-consumers` tedy fungují na všech uzlech stejně (deploy restartuje konzumery všude, zprávy neleží ve frontě do příštího leaderství),
- **je leader** aspoň `leaderStartDelay` sekund - bere joby jako obvykle,
- **přestal být leaderem** - od front s joby se odpojí (nejpozději do 5 s, nepotvrzená předpřipravená zpráva se vrátí do fronty) a vrátí se k čekání; rozdělaný job dojede, nepřerušuje se.

Konzumeři tak běží na všech uzlech pořád (supervisor je nemusí nijak řídit), jen na ne-leaderech nečinně čekají. Počet konzumerů v supervisoru je proto počet **na leaderovi**, ne součet za cluster. `leaderFile: null` režim vypne natvrdo i tam, kde adresář existuje.

### 7 Integrace do frameworků

- Nette - https://github.com/AppsDevTeam/background-queue-nette
- Symfony - https://github.com/AppsDevTeam/background-queue-symfony

### 7 Upgrade

**Zrušení interního jobu `_processWaitingJobs`.** Joby čekající ve stavu `WAITING` dřív vracel do hry periodický interní job `_processWaitingJobs`. Byl to jediný bod selhání celého sériového zpracování: když skončil ve stavu `PERMANENTLY_FAILED`, náhrada se už nikdy nepublikovala a **všechny `serialGroup` skupiny zamrzly natrvalo**. Nahradilo ho probuzení nástupce přímo konzumentem předchůdce, se záchrannou sítí v `background-queue:process`.

Knihovna už tenhle callback nikde neregistruje a po zbylých řádcích neuklízí. Po nasazení je smažte ručně:

```sql
DELETE FROM background_job WHERE callback_name = '_processWaitingJobs';
```

Dokud tam zůstanou, nic se nerozbije - jen se do logu můžou dostat chyby `Callback "_processWaitingJobs" does not exist.` ze starých zpráv v brokeru.

**Tabulky fronty v Doctrine migracích (`SchemaSubscriber`).** Projekt s migracemi, který dosud tabulku vylučoval z `migrations:diff` (filtr) a spouštěl `update-schema`, filtr odebere a vygeneruje migraci - ta dorovná tabulku na aktuální verzi knihovny (prázdná, pokud update-schema už běžel). Prázdná databáze ale tabulku z `update-schema` nemá: migrace ji proto má založit, když chybí. Od verze 6.3 command `background-queue:update-schema` ani `BackgroundQueue::updateSchema()` nejsou, volání z deploye, makefilu a testů odeberte. Projekt bez filtru uvidí tabulku fronty v `migrations:diff` poprvé po aktualizaci.

**Retence dokončených jobů a mazání parametrů (`finishedJobRetention`, `clearParametersOnFinish`).** Nové volby jsou ve výchozím stavu vypnuté, chování se po aktualizaci nemění (proč viz 2.6). Mění se jen schéma: index na `state` nahradil složený index `(state, finished_at)`, který potřebuje úklid podle stáří. Vygenerujte migraci (smaže starý index a založí nový). U velké tabulky nejdřív smažte staré dokončené joby (`background-queue:clear-finished N` už maže po dávkách) - založení indexu je pak rychlejší a na Galeře, kde DDL blokuje celý cluster, kratší.
