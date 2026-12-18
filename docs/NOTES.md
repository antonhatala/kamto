# Technické poznámky a pasti

Kód je záměrně **bez komentářů** (viz Konvence v `CLAUDE.md`). Invarianty a pasti, na které
je při úpravách potřeba myslet, žijí tady — ne ve zdrojácích. Při změně chování udržuj
tenhle soubor v syncu.

## Nette DI — cache při lokálním vývoji

- Rychlé opakované úpravy `config/config.neon` v jednom vývojovém sezení mohou nechat
  v `temp/cache/nette.configurator/` starou zkompilovanou variantu kontejneru (víc `Container_
  *.php` souborů, jinak dodá stále to samé). Projeví se jako služba chovající se podle
  **staré** verze configu bez chybové hlášky. Řešení: `rm -rf temp/cache/nette.configurator`.
  V produkci nehrozí — image má `temp/cache` prázdný a kompiluje se čerstvě při každém
  redeploy.

## Migrace

- Migrace **nesmí obsahovat `BEGIN`/`COMMIT`** — transakci (včetně rollbacku částečně
  proběhlé migrace) řídí `MigrationRunner`.
- Číslování `NNN_nazev.sql`, aplikují se v abecedním pořadí; stav v tabulce `_migration`
  (runner si ji vytváří sám), druhý běh je no-op.
- SQLite `ALTER TABLE DROP COLUMN` funguje (3.35+), ale jen mimo indexy/constrainty.
- Produkce: `docker/entrypoint.prod.sh` migruje volume DB při každém startu (idempotentní).

## DB a repozitáře

- **Peníze = integer haléře** (CZK×100), formátování až při zobrazení (`Money`, filtr `czk`).
- `created_at` si generují repozitáře samy (`date(DATE_ATOM)`) — volající ho neposílá.
  Pravidlo: auditní `created_at` takhle generuje repozitář sám, ale doménově významné časové
  údaje (`paid_date`, `skipped_at`, `sent_at`) jdou přes injektovaný `App\Support\Clock`
  (testovatelnost přes `FakeClock`) — nejde o nekonzistenci, ale o dva různé účely.
- `payment` má `UNIQUE(service_id, period_year, period_month)`; `period_month` je NOT NULL
  i pro roční služby (roční se eviduje na svůj `due_month`).
- `PaymentRepository::insertIgnore()` = `ON CONFLICT DO NOTHING`: idempotentní lazy vznik
  řádku i při souběhu dvou akcí. Existující řádek se **nikdy nepřepisuje** — chrání snapshot
  `amount`/`due_date` pořízený při prvním vzniku (pozdější změna `service.amount` se do
  existujících plateb nepropisuje).
- `PushSubscriptionRepository::save()` = `ON CONFLICT (endpoint) DO UPDATE`, ale rotuje
  **jen** `p256dh`/`auth` — `created_at` se úmyslně nepřepisuje. Prohlížeč čas od času otočí
  klíče na stejném endpointu; pořád jde o tentýž odběr, ne o nový.
- `NotificationLogRepository::markSent()` = `ON CONFLICT DO NOTHING`: `sent_at` je čas
  **prvního úspěšného** odeslání, opakované volání pro stejné `service_id`/období ho nepřepíše
  (chráněno testem). Vrací `bool` (řádek reálně vložen vs. konflikt). `NotificationDispatcher`
  ho volá **až po** `sendReminder()` a jen když bylo aspoň jedno doručení — detail a zdůvodnění
  pořadí `wasSent()`/odeslání/`markSent()` viz sekce „Dispatch" níže.
- `notification_log` visí na `service` přes `ON DELETE CASCADE` — smazání služby smaže
  i její historii odeslaných notifikací, takže `wasSent()` pak vrátí `false`. Záměr (žádná
  osiřelá data), past pro `NotificationDispatcher`: po smazání a znovuvytvoření služby (nové
  `id`) může notifikace za stejné kalendářní období dorazit znovu — accepted, stejná služba
  s novým `id` je z pohledu DB jiná entita.
- `PaymentService::upsert()`: roční služba dostane `period_month = due_month` bez ohledu na
  předaný měsíc (obranná invariance); klouzavá služba (`is_sliding`) má `due_day` jen jako
  placeholder 1 a `due_date` se dopočítává na poslední den měsíce.
- Zaplaceno a přeskočeno jsou **vzájemně výlučné** — pozitivní přechod (markPaid/skip)
  vždy vynuluje opačný příznak.
- Klouzavá služba **nikdy nespadne do „Po splatnosti"** (`PaymentStatus::derive` Overdue
  u `is_sliding` nederivuje) — na dashboardu místo toho dostává akcentní (copper) zvýraznění,
  dokud čeká na zaplacení; datum splatnosti se u ní nezobrazuje (bylo by nepravdivé).
- Platební akce se smí týkat jen **aktivní** služby — archivovaná/neexistující → výjimka,
  presenter ji promítá na 404 (obrana proti crafted POST signálu → tichý insert řádku).
- Automatické řazení služeb: `is_sliding, due_day, id` — `findAll()` i `findArchived()`
  musí řadit stejně; ruční řazení neexistuje.
- Heatmapa (`PaymentCell::build`): **existující payment řádek je ground truth** — stav buňky
  se odvozuje z něj bez ohledu na aktuální `period`/`due_month` služby. Jinak by „osiřelá"
  roční platba (perioda změněná po zaplacení) zmizela z heatmapy jako Inactive, ale v seznamu
  plateb detailu zůstala (nesoulad na jedné stránce). Kryto `PaymentCellTest`/`YearHeatmapTest`.
- `DueDateCalculator`: dny v měsíci přes `DateTimeImmutable` („last day of this month") nad
  skutečným kalendářem — řeší i stoletou výjimku (2100 není přestupný) a nezávisí na
  `ext-calendar` (v image není).

## Notifikace (`NotificationPlanner`)

- `NotificationPlanner::plan()` je čistá selekce (žádné I/O mimo dva SELECTy) — bere „dnes"
  jako explicitní parametr `DateTimeImmutable`, ne injektovaný `Clock` (stejný vzor jako
  `MonthlyOverview::build()`); Clock si drží až volající (budoucí sender/cron, Inc 3+), který
  zavolá `$clock->now()` a výsledek do `plan()` předá.
- Existuje-li `payment` řádek pro dané období, jeho `due_date`/`amount` jsou **ground truth**
  — planner je nepřepočítává z aktuální konfigurace služby. Sdílí tak stejné pravidlo jako
  `MonthlyOverview`/`ServiceHistory`/`PaymentCell`/`PaymentExport`: pozdější změna `due_day`
  služby se do už vzniklého řádku nepropisuje (viz `PaymentRepository::insertIgnore()` výše).
  Bez řádku se datum dopočítá čerstvě přes `DueDateCalculator` (klamp dne řeší tam, ne tady).
- Pevný den splatnosti: notifikace padne **právě** v den, kdy `dnes == due_date` — žádné
  opakování po splatnosti (na rozdíl od dashboardu, kde „po splatnosti" trvá, dokud se
  nezaplatí). Klouzavá služba (`is_sliding`) notifikuje `NotificationPlanner::SlidingLeadDays`
  (3) dní před `dueDate` — `DueDateCalculator::LastDayOfMonth` je základ **jen bez**
  existujícího payment řádku; existuje-li řádek, odečítá se od jeho (zamrzlého) `due_date`,
  ne od aktuálního konce měsíce. Důsledek: po přepnutí služby z pevného dne na klouzavou nad
  už rozehraným řádkem (např. `due_date = 2026-07-10`) padne upomínka na `snapshot − 3`
  (`2026-07-07`), teprve další měsíc bez řádku už na EOM−3. Odečtení dnů řeší
  `DateTimeImmutable::modify()` nad skutečným kalendářem (funguje i pro přestupný únor).
- Zaplaceno nebo přeskočeno (`isSettled()`) → žádná notifikace; archivovanou službu už
  vyloučí `ServiceRepository::findAll()` (výchozí `includeArchived = false`).
- `plan()` normalizuje `$today` na `Europe/Prague` (`setTimezone()`) hned na začátku — porovnává
  se přes stringy `Y-m-d`, takže instance v UTC by kolem půlnoci posunula kalendářní den (a u
  roční služby na přelomu prosince/ledna i celý rok).
- **Vynechaný běh notifikaci nenahradí** — pokud plánovač neproběhne přesně v den `due_date`/
  `EOM−3`, notifikace za to období se už nepošle (žádný catch-up přes `notification_log`).
  Vědomé rozhodnutí pro tento increment; catch-up je v backlogu schváleného plánu.

## Dispatch (`NotificationDispatcher`, `bin/notify.php`) — Inc 4

**Pořadí: `wasSent()` (čtecí branka) → `sendReminder()` → `markSent()` jen když `delivered
> 0`.** Claim vzniká **až po** úspěšném doručení, ne jako brána před pokusem — at-least-once,
ne exactly-once za cenu tiché ztráty. Důvod: cena duplicity (jeden push navíc) je kosmetická,
cena tiché ztráty (upomínka na nájem nikdy nedorazí, catch-up napříč dny neexistuje) je
přesně ta hodnota, kvůli které notifikace existují. Díky tomu `notification_log` zase
znamená to, co říká `CONTEXT.md` („evidence, že notifikace **už byla odeslána**"), a oprava
configu/sítě po selhání se reálně projeví — další běh to zkusí znovu, protože `wasSent()` je
pořád `false`. Ověřeno `NotificationDispatcherVapidRetryTest.phpt` i naostro (`bin/notify.php`
naživo v kontejneru: běh bez VAPID nechá `notification_log` prázdný, běh po doplnění klíčů
skutečně odešle, další běh po úspěchu už sendera nevolá).
- **`SendResult` řídí, do kterého košíku upomínka spadne** (a jestli se claimne): `delivered
  > 0` → `sent` + `markSent()` (i při částečném selhání jiných odběrů); `delivered === 0 &&
  failed === 0` (`nothingToSend()`) → `noSubscribers`, neclaimuje se, žádný log (nebyl komu
  poslat, není to chyba); `delivered === 0 && failed > 0` (`attemptFailed()` nebo všechny
  odběry odmítnuty) → `notDelivered`, neclaimuje se (příští běh to zkusí znovu); `wasSent()
  === true` na začátku → `alreadySent`, `sendReminder()` se vůbec nevolá. `SendResult::failed`
  se navíc vždy sčítá do `DispatchSummary::undeliveredSubscriptions` nezávisle na košíku —
  i `sent` upomínka může mít vedle úspěchu odběry, které selhaly (dřívější nález „7 odběrů →
  sent=1 → tichý report jako 100% úspěch").
- **Žádná pre-kontrola prázdné `push_subscription` tabulky v dispatcheru** —
  `nothingToSend()` z reálného `sendReminder()` volání pokrývá stav přirozeně, včetně
  vyprázdnění odběrů **uprostřed dávky** (první upomínka spotřebuje jediný odběr, dostane
  410, úklid ho smaže; druhá dostane `nothingToSend()` od stejného volání) — ani jedna se
  neclaimuje, obě čekají na příští běh. Kryto `NotificationDispatcherVapidRetryTest.phpt`
  (scénář C).
- **`WebPushSender::sendReminder()` kontroluje odběry (`findAll()`/`nothingToSend()`) DŘÍV,
  než volá `createWebPush()`.** Obrácené pořadí byla regrese: dokud nejsou hotové
  subscribe/unsubscribe endpointy (Inc 6), je `push_subscription` z principu prázdná, takže
  chybějící/neplatné VAPID klíče by shodily výjimku ještě před `nothingToSend()` — `exit 1`
  **každý den, kdy je něco splatné**, po celou dobu do Inc 6 (alarm fatigue, kterou NOTES
  jinde vědomě odmítají u `undeliveredSubscriptions`, viz níže). „Není komu poslat" je platný
  stav nezávislý na VAPID konfiguraci; s existujícím odběrem a chybějícími klíči se pořád
  hlasitě selže — `WebPushSenderTest.phpt` kryje oba případy (prázdná tabulka i tabulka
  s odběrem).
- **`try/catch (Throwable)` kolem každé upomínky zvlášť** (uvnitř smyčky, ne kolem celého
  `dispatch()`) — `VapidNotConfiguredException` z `createWebPush()` propadá ze
  `sendReminder()` ven nezachycená, takže bez vlastního obalu by jedna špatně nakonfigurovaná
  upomínka shodila celou dávku. Do logu jde jen `$e->getMessage()`, nikdy objekt výjimky (viz
  sekce Tracy výše — tohle pravidlo teď chrání i log stream, který se taví do konzole Bunny,
  ne jen soubory na volume).
- **Žádné zdvojené logování.** `WebPushSender` už každé odmítnutí/selhání jednotlivého odběru
  loguje sám. `NotificationDispatcher` pro `notDelivered`/`noSubscribers` větve nic dalšího
  neloguje — jen počítá. Loguje jen vlastní `catch (Throwable)` a souhrnnou zprávu o
  `PlanResult::invalidDueDateServiceIds` (obojí věci, o kterých `WebPushSender` neví).
- **`NotificationPlanner::plan()` vrací `PlanResult`** (`reminders` +
  `invalidDueDateServiceIds: list<int>`). Datum splatnosti se parsuje **stejným** striktním
  parserem pro obě větve (pevný den i klouzavá) — `App\Support\DueDateCalculator::parse()`
  (`!Y-m-d`, vyhazuje `InvalidArgumentException`), ne surové `new DateTimeImmutable()`. Dřív
  se takhle parsovala jen klouzavá větev, takže poškozené datum u služby s pevným dnem
  splatnosti se srovnávalo jako string, nikdy se nerovnalo dnešku a detekce zůstávala slepá
  právě pro běžnější případ; surový `DateTimeImmutable` navíc přijme relativní řetězce
  (`"tomorrow"`, `"+1 day"`) a vyrobí platnou, ale nesmyslnou upomínku — striktní `!Y-m-d` je
  odmítne. Poškozená položka se přeskočí (jinak by shodila `plan()` a s ním celou dávku ještě
  před per-upomínkovou smyčkou v dispatcheru); planner zůstává čistý (bez loggeru) a vrací
  **seznam ID** přeskočených služeb, ne jen počet — dispatcher je zaloguje jmenovitě
  (`#3, #7`), ať je jasné, co jít opravit do Admineru; `DispatchSummary::invalidDueDates` je
  `count(...)` toho seznamu.
- **`NotificationPlanner` normalizuje `service.name`** (`strtr` nahrazuje `\r`/`\n` mezerou)
  hned při stavbě `Reminder` — chrání log zprávy i push payload před log injection z přímého
  zápisu do DB (formulář newline nedovolí).
- **`App\Notification\NotificationSender`** — jednořádkové rozhraní (`sendReminder(Reminder):
  SendResult`), které `WebPushSender implements`; `NotificationDispatcher` na něm závisí
  místo na finální třídě, testy používají `Tests\Helpers\FakeSender` bez VAPID/HTTP/knihovny.
- **Úklid expirovaných odběrů** (`SendResult::expiredEndpoints`, HTTP 404/410) dělá
  `NotificationDispatcher` přes `PushSubscriptionRepository::deleteByEndpoint()` — `sender`
  sám nic nemaže.
- **`bin/notify.php`/`bin/migrate.php`**: `PHP_SAPI !== 'cli'` guard (defense-in-depth — dnes
  nedosažitelné, docroot je `www/`). Container se staví přes
  `Bootstrap::boot()->createContainer()` **uvnitř stejného `try/catch`** jako zbytek běhu —
  jinak by neúspěšná konstrukce služby (`LibsqlDb::__construct()` s neplatným
  `DATABASE_URL`/`DATABASE_TOKEN`) vyletěla ven a Tracy ji vysypala i s argumenty (viz sekce
  Tracy výše). Do logu/STDERR jde vždy jen `$e->getMessage()`.
- **`bin/notify.php` drží `flock(LOCK_EX | LOCK_NB)` na `{DATABASE_PATH}.lock`**
  (`Bootstrap::resolveDatabasePath()`, sdílené s `Db`) jako primární obranu proti souběhu —
  `UNIQUE` na `notification_log` je až druhá vrstva (chrání tabulku, ne před reálným
  duplicitním odesláním). Cesta zámku se odvozuje od cesty k databázi místo natvrdo
  `var/notify.lock` — logicky patří k té databázi, kterou hlídá, a `NotifyCliTest.phpt` tak
  dostává izolovaný zámek zdarma spolu s izolovanou testovací DB (`DATABASE_PATH`), bez
  vlastního přepínače. Bez zámku: N souběžných běhů = N reálných pushů (5 souběžných se
  5 upomínkami → 30 pushů místo 5; 12 souběžných dá 1 dispatch a 11 přeskočení se zámkem),
  okno je **celá doba dávky** (síťové timeouty), ne pár vteřin.
  Obsazený zámek (`!flock(...)`) → `exit 0` (souběh není selhání) + jeden `ILogger::INFO`
  řádek. **Neotevřitelný soubor zámku (`fopen()` vrátí `false` — cizí vlastník, read-only
  volume, plný disk) je jiná věc než souběh** a nesmí se s ním plést: dřív obě větve sdílely
  jednu podmínku a hlásily „souběžný běh", takže např. root vytvořený `var/notify.lock` přes
  ruční `docker exec` udělal z notifikací trvalý tichý no-op pro `www-data`, dokud nepřišel
  restart kontejneru (entrypoint srovná vlastnictví `var/`) — zavádějící diagnostika přesně
  proti pravidlu „selhání nesmí být tiché". `fopen()` běží přes `@` + `error_get_last()`, aby
  šlo do `ILogger::ERROR` zprávy dostat skutečnou OS příčinu, a končí `exit 1`, ne `exit 0`.
- **`bin/notify.php` exit kód:** `0` jen když `notDelivered === 0 && failed === 0 &&
  invalidDueDates === 0`. `undeliveredSubscriptions` (částečné selhání u jinak úspěšné
  upomínky) se do exit kódu záměrně nepromítá — u appky s 1–2 odběry by jeden trvale
  nefunkční prohlížeč jinak trvale barvil exit kód na červeno i při spolehlivém doručování
  primárnímu zařízení (alarm fatigue); číslo je vidět ve stdout souhrnu pro člověka. Doběhne
  čistě (no-op, exit `0`) i bez odběrů a bez VAPID configu **obecně**, ne jen když není nic
  naplánováno — ověřeno reálným `docker compose run --rm php php bin/notify.php` (dev
  i produkční `APP_ENV`).
- **`DATABASE_PATH` (env, `%env.DATABASE_PATH%`)** — `Bootstrap.php` defaultuje na
  `%rootDir%/var/kamto.db`, jde přepsat. Přidáno kvůli `NotifyCliTest.phpt` (izolovaná DB pro
  reálný subprocess `bin/notify.php`, ne sdílené `var/kamto.db`). **Na Bunny se nemá
  nastavovat** — omylem nastavená by tiše otevřela prázdnou/jinou databázi a appka by
  nastartovala jako čerstvá bez chyby.
- **Idempotence stojí na počtu ovlivněných řádků z `Db::execute()`** (`markSent()`
  interpretuje `> 0` jako úspěšný INSERT). Ověřeno jen pro `PdoSqliteDb`. `LibsqlDb::execute()`
  deleguje na `\LibSQL::execute()` — až přibude reálná extension, ověřit stejnou sémantiku,
  jinak by `markSent()` hlásilo `true` i při no-op konfliktu a notifikace by chodily
  opakovaně.

## Web Push (`WebPushSender`, VAPID) — Inc 3

- **Dispatch pipeline běží od Inc 4** (`NotificationDispatcher`, `bin/notify.php`, viz sekce
  výše) — `WebPushSender` sám zůstává čistý odesílací adaptér, HTTP endpointy pro
  subscribe/unsubscribe jsou Inc 6, UI Inc 7.
- **HTTP klient a PSR-17 factory se předávají explicitně** (`Nyholm\Psr7\Factory\Psr17Factory` +
  `Symfony\Component\HttpClient\Psr18Client`) — `minishlink/web-push` defaultně řeší obojí přes
  `php-http/discovery`, které bez konkrétní implementace projde `composer install`, ale spadne
  až za runtime.
- **SSRF hardening.** Bez zásahu použije `Psr18ClientDiscovery` tovární `HttpClient::create()`
  (redirect limit 20, timeout 60 s, bez horní meze na celkovou dobu, žádný private-network
  guard) — POST vracející `3xx` by zasáhl libovolnou interní adresu a spojení by šlo držet
  otevřené donekonečna. `NoPrivateNetworkHttpClient` (vyžaduje navíc `symfony/http-foundation`
  kvůli `IpUtils` — **nevyhazovat kvůli velikosti**, existuje přes 20 způsobů obcházení
  guardu — IPv4-mapped IPv6, oktalové/decimální IP zápisy, `[::1]`, cloud metadata
  `169.254.169.254`, userinfo triky, DNS rebinding — a vlastní filtr by je musel replikovat
  bez pokrytí v testech). Mechanismus: `dnsResolve()`+`ipCheck()` PŘED požadavkem na cílový
  host, `on_progress` callback navíc ověří `primary_ip` PŘI navazování spojení (chrání i mezi
  DNS lookupem a connectem).
  **PAST (potkalo nás to potřetí): `NoPrivateNetworkHttpClient` má vlastní `defaultOptions`
  a konfiguraci vnitřního `HttpClient::create()` ignoruje úplně** — `max_redirects`, `timeout`
  i `max_duration` musí jít přes `NoPrivateNetworkHttpClient::withOptions([...])` na wrapperu
  samotném, jinak si wrapper vezme tovární defaulty (redirect 20, timeout ~60 s, `max_duration`
  0 = bez horní meze) bez ohledu na to, co dostal vnitřní klient. Vnitřní `HttpClient::create()`
  necháváme se stejnými hodnotami jen pro případ, že by někdo wrapper v budoucnu odstranil —
  zdroj pravdy je ale `withOptions()`. Ověřeno měřením (`httpbin.org/delay/30`): bez
  `withOptions()` idle timeout ~60 s, s ním 10 s.
  Druhá vrstva: `sendReminder()` zahazuje odběr, jehož `endpoint` není `https://` nebo jehož
  `p256dh`/`auth` po base64url dekódování nemá přesně 65/16 bajtů (RFC 8291) — jinak
  `WebPush::prepare()` tiše pošle nešifrovaný payload s `Content-Length: 0`, push služba
  odpoví 201 a bez guardu by to vykázalo jako doručeno (whitespace `auth` je neprázdný string,
  ale dekóduje na 0 bajtů). Validace při zápisu (Inc 6) je **druhá** vrstva, ne náhrada.
- **VAPID klíče** (`VAPID_PUBLIC_KEY`/`VAPID_PRIVATE_KEY`/`VAPID_SUBJECT`, `%vapid.*%`, defaulty
  `''`) — stejný vzor jako `APP_PASSWORD_HASH`. Generování páru:
  `docker compose run --rm php php -r "require 'vendor/autoload.php'; print_r(Minishlink\WebPush\VAPID::createVapidKeys());"`
  — **rotace páru zneplatní všechny existující odběry** (prohlížeč váže `push_subscription` na
  veřejný klíč, kterým se přihlásil).
- **Chybějící/nevalidní VAPID nesmí shodit boot, ale musí hlasitě selhat při odeslání.**
  `createWebPush()` (na začátku `sendReminder()`) `trim()`uje hodnoty, ověří `subject` prefix
  `mailto:`/`https:` (RFC 8292 — jinak FCM/Mozilla odmítnou vše 400/403) a obalí `VAPID::validate()`
  do vlastního `try/catch` → `VapidNotConfiguredException` s `previous` (ne syrová knihovní
  výjimka, kterou by Inc 4 musel matchovat textem). `WebPush` instance je memoizovaná.
- **Payload je vždy `aes128gcm`** (RFC 8291, natvrdo v `Subscription::create()`). Jméno služby
  smí do JSON payloadu (šifrované, čte jen prohlížeč/OS) — **částka ne, viz rozhodnutí níže**.
  Do HTTP hlaviček (`Topic` se nenastavuje vůbec) nepatří nic z toho. Payload nad
  `Encryption::MAX_PAYLOAD_LENGTH` (4078 B) se nezkouší poslat — jeden ERROR log,
  `SendResult::attemptFailed()`.
- **TTL** — knihovní default 2 419 200 s (28 dní) by dovolil „Splatnost dnes" dorazit o měsíc
  později. `Due` = 86 400 s pevně; `Sliding` = zbytek do `Reminder::$dueDate 23:59:59`
  (`Europe/Prague`, `Clock::now()`), floor 86 400 s.
- **Text notifikace** (`NotificationMessage::fromReminder()`) — `Due` „Splatnost dnes" s tělem
  jen **název služby**, `Sliding` „Zaplaťte do konce měsíce" s tělem „název · do {datum}" z
  `Reminder::$dueDate` (zamrzlý snapshot, nikdy přepočtený). Žádná varianta těla neobsahuje
  částku (viz rozhodnutí uživatele níže). Datum parsuje `App\Support\DueDateCalculator::parse()`
  (`createFromFormat('!Y-m-d', ...)` + `getLastErrors()`) — prázdný/přetékající den
  (`2026-02-30`) vyhodí výjimku místo tichého „teď" nebo tichého přetečení do jiného měsíce.
  Cílová URL je natvrdo `/` (dashboard).
- **Rozhodnutí uživatele: obsah notifikace je záměrně bez částky.** Notifikace se zobrazuje na
  zamčené obrazovce, mimo ochranu hesla appky — kdokoli má fyzický přístup k zařízení, vidí text
  bez odemčení. `Reminder::$amount` zůstává (plánovač ho dopočítává jako ground truth, je to
  doménová informace), jen `NotificationMessage` ho už nečte a do payloadu neteče. Ať to příště
  nikdo „nevylepší" přidáním částky zpátky do těla.
- **Rozhodnutí uživatele: odhlášení notifikace nevypíná, hromadné odvolání neexistuje.**
  Uživatel byl výslovně dotázán na obě ochrany a obě odmítl — push odběr je čistě prohlížečová
  registrace nezávislá na Nette session, takže odhlášení z appky na daném zařízení notifikace
  nijak nezastaví, a appka neumí odvolat všechny odběry naráz. Prakticky: na půjčeném/sdíleném
  zařízení notifikace chodí dál i po odhlášení a nejdou z něj vypnout bez přihlášení; kdo získá
  cizí relaci, má tím read-only kanál na názvy služeb (ne částky, viz výše), který přežije
  i změnu hesla. Ruční pojistka: rotace VAPID páru (zneplatní všechny odběry najednou, viz výše)
  nebo smazání řádků přímo v `push_subscription`.
- **`sendReminder(Reminder): SendResult`** — `delivered`/`failed`/`expiredEndpoints` (404/410)
  rozlišuje světy, které by prázdné pole/nula splynuly: vše doručeno, nula odběrů
  (`SendResult::nothingToSend()`), selhání celého pokusu (`SendResult::attemptFailed()` — vždy
  `failed >= 1`, i při nule odběrů). `3xx` se **nepočítá** jako doručeno (knihovní
  `MessageSentReport::isSuccess()` je jen `< 400` — vlastní kontrola vyžaduje navíc `< 300`).
  Granularita „jedna upomínka = jedno volání" (ne dávkový `flush()`) zůstává — `notification_log`
  je per služba+období.
- **Chyby po jednotlivých odběrech se navzájem neruší** — `try/catch` kolem `Subscription::create()`
  + `sendOneNotification()` per odběr; transportní chyby navíc `WebPush::flush()` sám chytá jako
  `ClientExceptionInterface` a vrací jako neúspěšný `MessageSentReport` (ne výjimku).
- **Logování přes `Tracy\ILogger`** (autowired, žádný `error_log`/`echo`). Loguje se host+`id`
  odběru (`#12 (push.example.com)`), nikdy celý `endpoint` (capability URL, žije na perzistentním
  volume) — text chyby/odpovědi od knihovny/push služby se `str_ireplace`m (case-insensitive —
  Symfony normalizuje host v chybové hlášce na malá písmena, viz `NoPrivateNetworkHttpClient`)
  zbaví syrového endpointu **i** jeho posledního cestového segmentu (token), protože push
  služby občas ve zprávě vypíšou jen token, ne celou URL. Log nese i HTTP status a zkrácené
  tělo odpovědi (FCM/Mozilla tam vysvětlují 4xx). Do `WebPush` se nepředává PSR-3 logger —
  knihovní `trigger_error()` (chybějící `ext-gmp`/
  `ext-bcmath`) jde přes standardní PHP error handler; **v dev módu bez bcmath je to fatální**
  (exit 255, notice se nedá odchytit `catch (Throwable)`) — proto `bcmath` v Dockerfile (`base`
  stage) a `WebPushSenderTest.phpt` bez potlačeného `error_reporting`.
- **Testovatelnost bez sítě:** nepovinný `Psr\Http\Client\ClientInterface` (`null` v produkci →
  hardened klient výše). Testy injektují `FakeHttpClient` (status kódy/`Throwable`/hotové
  `ResponseInterface`) a reálné platné `p256dh` přes `VAPID::createVapidKeys()` (stejná P-256
  křivka). SSRF hardening je ověřený ručně na živé síti (viz PR), ne v testech (žádná síť
  v testech).

## Odběry (`PushSubscriptionPresenter`, subscribe/unsubscribe) — Inc 6

- **CSRF řeší stejný mechanismus jako zbytek appky — automatická same-origin ochrana Nette pro
  `handle*` metody** (viz sekce Nette/presentery níže), teď jen explicitně vypsaná
  `#[Requires(methods: 'POST', sameOrigin: true)]` kvůli čitelnosti. Vlastní cookie-based
  double-submit token byl v review zamítnut a smazán — byl by to druhý, slabší mechanismus
  vedle toho, co appka už dělá (naivní bez vazby na session, a service worker bez `document` by
  stejně httpOnly cookie nepřečetl, takže `pushsubscriptionchange` z Inc 7 by re-subscribe
  odmítal). `detectedCsrf()` přepsán na čisté `403` — výchozí Nette chování je self-redirect,
  nevhodné pro fetch klienta.
- **Nepřihlášený POST vrací 401**, ne dědičný redirect na `Sign:in` (`rejectUnauthenticated()`
  override) — fetch s výchozím `redirect: 'follow'` by přesměrování na login vyhodnotil jako
  `status 200`/`response.ok === true`. Kontrakt pro Inc 7 frontend: úspěch je **jen**
  `status === 204`, nikdy `response.ok`. `rejectUnauthenticated()` (v `SecuredPresenter` i
  v přepisu zde) má návratový typ `never` — override, který by přestal `redirect()`/`error()`
  volat a request by tiše propustil dál do signálu, shodí PHPStan (`return.never`,
  neignorovatelné), ne až provoz.
- **Past: metoda nesmí začínat na `handle`, pokud není skutečný signál.** Nette validuje při
  kompilaci DI kontejneru (tedy i `bin/migrate.php`/`bin/notify.php`), že každá `handle*` metoda
  je public — čistě podle jména, bez ohledu na záměr. `protected function
  handleUnauthenticated()` shodilo celou appku; přejmenováno na `rejectUnauthenticated()`.
- Parametry signálu (`handlePay` apod.) Nette plní z path/query, ne z POST těla —
  `handleSubscribe()`/`handleUnsubscribe()` proto nemají metodové parametry a čtou
  `endpoint`/`p256dh`/`auth` přes `getHttpRequest()->getPost($key)` (i bezpečnostně lepší,
  nekončí v URL/access logu). Inc 7 JS je posílá jako tělo POST (`FormData`/`URLSearchParams`).
- **Validace při zápisu** (`PushSubscriptionValidator`, sdílená i s `WebPushSender`em — stejná
  allowlist brání i řádku vloženému mimo registrátor, např. přes Adminer): `https`, allowlist
  hostů (`fcm.googleapis.com`, `updates.push.services.mozilla.com`, přípony
  `.push.apple.com`/`.notify.windows.com`), bez `user:pass@`, bez portu mimo 443, bez řídicích
  znaků, limit 2048 znaků, odmítá IP literály. Klíče: base64url abeceda `[A-Za-z0-9_-]` s
  volitelným paddingem `={0,2}` (**padding musí projít** — `p256dh` (65 B) i `auth` (16 B)
  vychází nezarovnané na 3 B, takže paddovaná podoba má vždy 1–2 `=`, a ruční JS převod
  `btoa(...).replace(/\+/g,'-').replace(/\//g,'_')`, kterým se v Inc 7 skoro jistě sáhne po
  `PushSubscription.toJSON()`, padding nechává — odmítat ho by tiše zabilo každý reálný
  subscribe), kotva **`\z`, ne `$`** (past: PCRE `$` matchuje i těsně před koncovým `\n`, takže
  `$` by klíč s koncovým newline propustil). Dekódovaná délka 65/16 B, `p256dh` navíc musí mít
  prefix `0x04` (nekomprimovaný EC bod, RFC 8291). **`isValidKeyPair()` je jen syntaktická
  kontrola** (abeceda, délka, prefix) — neověřuje, že bod skutečně leží na křivce P-256; klíč
  `0x04` + 64 náhodných bajtů projde zápisem a spadne až u `WebPush::sendOneNotification()`.
  Přijatelné: jde o jeden konkrétní odběr, selhání je hlasité (ERROR log) a neblokuje ostatní.
- **Úklid po selhání validace se štěpí podle příčiny — a je to záměr, ne nedodělek:**
  neplatný **klíč** (špatná délka, chybný prefix, nevalidní base64) jde do stejného
  `expiredEndpoints` jako 404/410 od push služby a `NotificationDispatcher` ho smaže —
  kryptografický klíč se sám neopraví, takže řádek nemůže nikdy začít fungovat a jeho ponechání
  by jen generovalo ERROR log a žralo slot ve stropu deseti napořád. Neplatný **endpoint**
  (mimo allowlist hostů) se **nemaže**, jen loguje — chyba může být na naší straně (zastaralý
  seznam hostů, push služba přidala/změnila doménu), a smazáním bychom uživateli vzali funkční
  odběr bez možnosti nápravy z UI (Inc 7 umí odhlásit jen vlastní endpoint, ne obnovit smazaný
  cizí). Nerozlišovat tohle při budoucí úpravě `WebPushSender::sendReminder()` — kryto
  `WebPushSenderTest.phpt` (`bad-ec-point`/`too-short-key`/`whitespace-auth` v
  `expiredEndpoints`, `evil.example.com` endpoint mimo allowlist v samostatném testu ne).
- **Strop `PushSubscriptionRegistrar::MaxSubscriptions = 10` bez `Db::transaction()`** — měkký
  limit, ne bezpečnostní hranice (single-user appka). `deleteOldest()` řadí `ORDER BY id` (ne
  `created_at`, což je text s offsetem časové zóny — přes DST/obnovenou zálohu s daty v
  budoucnu by lexikografické řazení neodpovídalo chronologickému a smazal by se čerstvě vložený
  řádek místo nejstaršího). Nový řádek má nejvyšší `id`, nikdy se neuklidí sám sebe.
- Odpověď úspěchu je `204` bez těla (`respondNoContent()`), žádná cesta s `sendJson`/obsahem DB.
- Veřejný VAPID klíč do šablony přes samostatnou `App\Notification\VapidPublicKey`
  (`%vapid.publicKey%`), nikdy `%vapid%` (nese i privátní klíč) — stejně bezpečné by bylo i
  `%vapid.publicKey%` napřímo v konstruktoru prezenteru; `VapidPublicKey` je navíc jediná cesta,
  jak hodnotu dostat přes `#[Inject]` (skalár se přes property injection injektovat nedá) do
  společného `SecuredPresenter` bez zásahu do konstruktorů všech potomků, a odtud přes
  `beforeRender()` (ne `startup()`, ten běží i pro signály/redirecty bez renderu) do šablony
  každé přihlášené stránky.
- Nette presenter → URL je kebab-case: `PushSubscriptionPresenter` je na `/push-subscription/`,
  ne `/PushSubscription/` — relevantní jen při ručním skládání URL (curl, e2e), `{link}` v
  Latte to řeší samo.
- Testováno bez prohlížeče: `PushSubscriptionValidatorTest`/`PushSubscriptionRegistrarTest`
  (validace, idempotence, strop+úklid), `PushSubscriptionRepositoryTest` (`exists()`/`count()`/
  `deleteOldest()` přímo), `PushSubscriptionHandlersTest` (`injectPrimary()` + přímé volání
  handlerů mimo `run()`), `PushSubscriptionPresenterTest` (reflexe guardů). Přes `curl` proti
  dev stacku ověřeno: nepřihlášený POST → 401, validní POST → `204` s prázdným tělem (0 B,
  žádná `Content-Length` u samotné 204 odpovědi). Plný prohlížečový flow
  (`pushManager.subscribe()`, service worker) je Inc 7 + e2e.

## UI odběru notifikací (`@layout.latte`, `app.js`, `sw.js`) — Inc 7

- **Místo v UI: bell ikona v hlavičce** (`#push-toggle`), sdílená přes `@layout.latte` pro
  všechny přihlášené presentery (`SecuredPresenter::beforeRender()` už z Inc 6 propisuje
  `$vapidPublicKey` do šablony) — `SignPresenter` layout nesahá, protože celý blok leží uvnitř
  `{if $user->isLoggedIn()}`. Kliknutí otevře nativní **Popover API** panel (`#push-panel`,
  `popover` + `popovertarget`) s textovým stavem a akčním tlačítkem — žádný vlastní JS pro
  otevírání/zavírání/light-dismiss/Esc, to řeší prohlížeč. Tlačítko je v HTML `hidden` a JS ho
  při běhu vždy odkryje se správným stavem — bez JS zůstává skryté (bez JS push stejně nejde
  zapnout, konzistentní s `<dialog>` vzorem jinde v appce). Platí pro desktop; na mobilu se týž
  panel otevírá ikonou Účet v plovoucí liště, která je vidět i bez JS — panel pak ukáže výchozí
  text „Notifikace vyžadují JavaScript." a „Odhlásit se" (viz poznámka k `#push-panel` níže).
- **Sedm stavů, `render(state)` v `app.js` (`initPushToggle`)**: `enabled`, `disabled`, `denied`
  (`Notification.permission === 'denied'`, bez akčního tlačítka, hint na nastavení prohlížeče),
  `unconfigured` (`vapidPublicKey === ''` po `.trim()` — server nemá VAPID nastavený, odlišeno od
  `unsupported`, protože příčina je jiná: browser by uměl, appka zatím ne), `unsupported` (chybí
  `serviceWorker`/`PushManager`/`Notification`), `working`, `error`. Každý stav je explicitní
  `if` větev s vlastním `return` (žádné propadnutí na konec funkce) kvůli čitelnosti i budoucím
  editacím.
- **Stav se nikdy nenese jen barvou.** `aria-label` tlačítka je textový pro každý stav zvlášť.
  Vizuálně navíc: `denied`/`unsupported`/`unconfigured` mají přes ikonu zvonečku diagonální
  přeškrtnutí (`[data-push-icon-off]`, samostatné `<svg><line>` přes `absolute inset-0 m-auto`),
  `enabled` má tečku (`[data-push-icon-dot]`) v rohu — tři vizuálně odlišné podoby ikony
  (holý zvoneček / zvoneček s tečkou / přeškrtnutý zvoneček), ne tři barvy stejné ikony.
  **Přeškrtnutí má knockout** — pod tenkou `currentColor` čárou (`stroke-width="1.75"`) leží
  širší bílá (`stroke="white"`, `stroke-width="4"`) na stejných souřadnicích, ne jen jedna čára
  v `currentColor`. Bez ní diagonála uvnitř plné siluety zvonečku (stejná barva) prakticky
  zmizí — při malé velikosti (20px viewBox → 20px zobrazená ikona) zbydou jen dva viditelné
  pahýlky v rozích mimo siluetu. Bílá je natvrdo, ne token — musí přesně sedět na `bg-white`
  hlavičky (`@layout.latte`), ne aproximovat neutrální škálu; na `hover:bg-stone-100` (`.btn-icon`)
  je nepřesná, ale to je přijatelný kompromis, ne chyba.
  **PAST: `Element.hidden = …` se u `<svg>` nepropisuje do atributu v Chromiu** (ověřeno e2e i
  ručně: IDL vlastnost `hidden` na `SVGElement` čtení/zápis nereflektuje `hidden` content
  atribut, na rozdíl od běžných HTML elementů) — `render()` proto na `button`/`iconOffEl`/
  `iconDotEl`/`hintEl`/`actionEl` používá jednotně `setHidden()` (`toggleAttribute('hidden', …)`),
  ne přímé přiřazení do `.hidden`. Bez týhle jednotnosti zůstal přeškrtnutý zvoneček u stavu
  `denied`/`unsupported`/`unconfigured` navždy skrytý, přestože `aria-label` byl už správně
  nastavený (tichý vizuální bug bez chyby v konzoli).
- **Úspěch je `status === 204`, nikdy `response.ok`, a rollback má JEDNO místo, ne dvě.**
  `enableImpl()` si drží `createdSubscription` (referenci na odběr vytvořený **v tomhle
  průchodu** — ne existující starší odběr). Větev „server vrátil jiný status" **nerollbackuje
  sama** — jen `throw`ne, aby spadla do jediného `catch` kolem celé funkce, kde `createdSubscription`
  (pokud není `null`) ruší přes `unsubscribe().catch(() => {})`. Stejná cesta tak pokrývá „jiný
  status" i „cokoli hodilo výjimku" (odmítnutý `fetch`, offline, vypršelý `AbortSignal.timeout`)
  — dřív existovaly dvě samostatné větve s duplicitní podmínkou, které se mohly v budoucí úpravě
  rozejít (přesně to, co code review odhalil: NOTES slibovaly „rollback jen pro nově vytvořený
  odběr", ale kód měl vedle toho druhou větev, která rušila **cokoli** bez ohledu na
  `createdSubscription`). Bez rollbacku vůbec by browser-side odběr přežil jakoukoli výjimku a
  `getSubscription()` by při příštím otevření panelu nahlásil „zapnuto", i když server o odběru
  neví — přesně invariant, který má chránit Inc 4/Inc 6 (`markSent`/`wasSent`). Pokud odběr
  existoval už před tímto průchodem (`createdSubscription === null`), rollback se neprovádí —
  nejde o nově vytvořený stav, jen o neúspěšné znovu-potvrzení (to už samo opraví reconciliace
  níže při příštím otevření panelu).
- **`postSubscription()` má `signal: AbortSignal.timeout(10000)`** — bez limitu by zaseknutý
  request nechal `enable()`/reconciliaci viset ve `working` bez konce.
  `navigator.serviceWorker.ready`/`registration.pushManager.getSubscription()` v `enableImpl()`
  jdou přes `withTimeout()` (`Promise.race` s 10s odmítnutím) ze stejného důvodu — `.ready` se
  nikdy neresolvne, pokud `sw.js` vrátí 404/selže registrace, a bez timeoutu byl jediný způsob
  ven reload, který díky předchozímu bodu vedl na falešné „zapnuto".
- **`disableImpl()` má stejnou timeoutovou ochranu jako `enableImpl()`, nejen POST.** Jak
  `subscription.unsubscribe()` (`withTimeout(..., 10000)`), tak `fetch(?do=unsubscribe)`
  (`signal: AbortSignal.timeout(10000)`) mají limit — bez něj by zaseknutá kterákoli z těch
  dvou síťových/prohlížečových operací nechala `withBusy()` nikdy nedoběhnout do `finally`, takže
  by `busy` zůstalo `true` napořád: panel by trčel na „Chvilku strpení…" a i reconciliace při
  dalším otevření by se tiše zahodila (`if (busy) return`) — přesně ten hang, kvůli kterému mají
  `enableImpl()`/reconciliace timeouty výše. Rollback `disableImpl()` nepotřebuje — browser-side
  `unsubscribe()` je nevratný a je to primární uživatelský záměr. Server POST je tam explicitně
  best-effort (`.catch(() => {})`, ne tiché spolčení s vnějším `catch`) — selhání POSTu nesmí
  zvrátit render na `error`, když prohlížeč už odhlášený je; osiřelý řádek v `push_subscription`
  stejně dřív nebo později uklidí `NotificationDispatcher` (404/410 od push služby).
- **`busy` flag (`withBusy()`) serializuje `enableImpl`/`disableImpl`/reconciliaci** — bez něj by
  souběžné otevření panelu (re-check serveru) a klik na akční tlačítko mohly rozjet dvě paralelní
  `subscribe()`/`unsubscribe()` operace nad týmž `PushSubscription`.
- **Reconciliace při otevření panelu opravuje nefalzifikovatelnost `refresh()`.** Prosté
  `getSubscription()` (bez volání serveru) se používá jen při načtení stránky
  (`refreshImpl(false)`) — je to jen rychlý odhad pro ikonu, ne závazné tvrzení. Při každém
  otevření panelu (`panel.addEventListener('toggle', ...)`, `event.newState === 'open'`) běží
  `refreshImpl(true)`: pokud lokální odběr existuje, **idempotentně** ho znovu POSTne na
  `?do=subscribe` (`PushSubscriptionRegistrar::subscribe()` je upsert, viz Inc 6) a `enabled`
  odvodí až z návratového `204` — jinak `disabled`. Řeší evikci stropem deseti odběrů, úklid
  404/410 dispatcherem, obnovu DB a to, že `Notification.permission` se mohl mezitím změnit
  v nastavení prohlížeče (dřív to `refresh()` viděl jen jednou při načtení a lhal až do reloadu).
  **Neřeší samo o sobě rotaci VAPID klíčů** — po rotaci `getSubscription()` vrátí odběr navázaný
  na **starý** `applicationServerKey`, reconciliace ho v klidu pošle na server, ten vrátí `204`
  (endpoint/klíče jsou pořád syntakticky platné), a panel by tvrdil „zapnuté" **s potvrzením
  serveru**, zatímco push služba by odesílání odmítala `403` (cizí/starý klíč) — a `403` není
  `404`/`410`, takže `NotificationDispatcher` ten řádek nikdy neuklidí; ani vyprázdnění tabulky
  nepomůže, protože příští otevření panelu mrtvý odběr zase najde a znovu potvrdí. Proto
  `refreshImpl(true)` navíc porovnává `subscription.options.applicationServerKey` (bajty) s
  aktuálním `publicKey` (`keysMismatch()`) — při neshodě **nejdřív** `unsubscribe()` starého a
  `subscribe()` nového (s aktuálním klíčem), teprve pak POST. Bez tohohle porovnání by rotace byla
  jediná legitimní příčina, u které by potvrzený `204` znamenal false positive. Omezeno proti
  smyčce: kontrola i případná výměna proběhne **nejvýš jednou** za volání `refreshImpl(true)`,
  žádná rekurze/retry uvnitř. `keysMismatch()` vrací `false` (žádná akce), když
  `subscription.options.applicationServerKey` chybí — v e2e mocku (`installFakePushManager`)
  ho `options` nikdy nenese a chování „chybí = neznámé, nesahat" je bezpečnější než „chybí =
  neshoda" (to druhé by proti mocku spouštělo zbytečné unsubscribe+subscribe cykly při každém
  otevření panelu a nešlo by o nic, co se snažíme opravit — skutečná rotace klíč **má**, jen jiný).
  **Kompletní postup rotace VAPID klíčů zůstává manuální administrátorský úkon** (single-user
  appka, žádné UI pro hromadnou správu odběrů): vygenerovat nový pár, nastavit
  `VAPID_PUBLIC_KEY`/`VAPID_PRIVATE_KEY`/`VAPID_SUBJECT`, vyprázdnit `push_subscription` (staré
  řádky jsou po rotaci negarantovaně mrtvé) a na **každém** zařízení, kde byly notifikace zapnuté,
  projít „Vypnout → Zapnout" (klientská detekce neshody klíče výše zachrání zařízení, které
  neprojde ruční krok, ale spoléhat na ni jako na jedinou obranu by bylo křehké — je to doplněk,
  ne náhrada za správný rotační postup).
- **`Notification.requestPermission()` vrácí `'denied'` jen po explicitním zamítnutí, ne po
  zavření promptu křížkem** (to vrací `'default'`). `enableImpl()` proto explicitně rozlišuje
  `permission === 'denied' ? 'denied' : 'disabled'` — sloučení obojího do `denied` by po
  nejběžnější reakci (zavřít prompt) ukázalo neopravitelný stav bez akčního tlačítka, ačkoli
  uživatel může kliknout „Zapnout" znovu.
- **Klíče se posílají přes `PushSubscription.toJSON()`**, ne ruční `btoa`/`replace` — prohlížeč je
  vrací už jako base64url (bez paddingu), takže odpovídají validátoru z Inc 6 beze změny. Ruční
  `urlBase64ToUint8Array()` (opačný směr — dekóduje base64url na `Uint8Array`) se používá jen pro
  `applicationServerKey` při `subscribe()`, ne pro odchozí data.
- **Data v POST těle** (`URLSearchParams`), signál v query (`?do=subscribe`/`?do=unsubscribe`) —
  přesně kontrakt z Inc 6. Veřejný VAPID klíč jde do šablony přes `data-vapid-public-key` na
  `#push-toggle`, **čteno přes `.trim()`** (proměnná prostředí s koncovou mezerou/newline by jinak
  neprošla přesným `=== ''` porovnáním a appka by vypadala nakonfigurovaná, jenže `subscribe()`
  by tiše selhal na neplatném klíči) — žádný inline `<script>`, CSP `script-src 'self'` zůstává
  nedotčená.
- **`requestPermission()` se volá jako první `await` uvnitř `enableImpl()`**, spouštěné přímo z
  click handleru tlačítka v panelu (ne z otevření popoveru samotného) — musí zůstat takhle,
  jinak prohlížeč promptu na povolení bez aktivního „user gesture" odmítne/ignoruje.
- **`sw.js` `push` handler**: `event.data.json()` v `try/catch`, při chybě zůstávají výchozí
  `title`/`body` (nastavené o řádek výš) — prázdný `catch` beze zbytečného reassignmentu na
  stejnou hodnotu. Vždy jen `showNotification(title, { body, icon, badge })` s čistými řetězci
  z payloadu (`NotificationMessage::toPayload()` — `title`/`body`/`url`), nikdy `innerHTML`
  (`showNotification` beztak nerenderuje HTML). Obsah dnes nese název služby a částku
  (`NotificationMessage::fromReminder()`, Inc 3) — otevřená otázka pro uživatele, jestli se to
  má na zamčené obrazovce zobrazovat; **výchozí chování se v Inc 7 neměnilo**, backend
  (`NotificationMessage`) je jediné místo, kde by se text měnil.
- **`notificationclick` existující okno jen fokusne, nikdy nepřenaviguje.** `clients.matchAll()`
  vrací už jen same-origin klienty (proto žádná ruční kontrola originu — byla by vždy pravdivá,
  tedy mrtvý kód), takže „klient není na aplikační URL" je pro tenhle jednostránkový scope vždy
  nepravda — původní bezpodmínečné `client.navigate('/')` po fokusu smazalo rozepsanou práci na
  libovolné jiné stránce appky (např. formulář na `/service/edit/3`). Nový cíl `/` se otevírá jen
  přes `clients.openWindow('/')`, a to pouze když **žádné** okno appky není otevřené. `payload.url`
  se vůbec nečte (dnes je stejně vždy `/`, `NotificationMessage::TargetUrl`) — bezpečnější než
  parsovat/ověřovat origin cizí hodnoty. `client.focus().catch(() => {})` — fokus klienta, který
  mezitím zmizel, nesmí shodit `event.waitUntil`. **`const [client] = clientsList;`**, ne cyklus
  s `if ('focus' in client)` — `matchAll({ type: 'window' })` vrací výhradně `WindowClient`
  instance, které `focus()` vždy mají; kontrola existence metody byla druhý stejný „vždy pravdivý"
  mrtvý guard vedle toho na originu.
- **`pushsubscriptionchange`** — prohlížeč tenhle event vyvolá bez otevřené stránky (žádný
  `document`), takže re-subscribe i re-registraci na serveru musí zvládnout čistě `sw.js`. Cesta:
  `event.oldSubscription.options` (obsahuje `applicationServerKey`) pro nové `subscribe()`, pokud
  `event.newSubscription` chybí; POST na `?do=subscribe` s novými klíči. **Starý endpoint se maže
  (`?do=unsubscribe`) jen když subscribe vrátil přesně `204`** — jinak (401 z vypršelé session,
  síť, nebo 400 z validátoru na serveru) by starý, dosud funkční odběr zmizel z DB, zatímco nový
  na serveru vůbec není, a appka by přestala notifikovat napořád (přesně opak rozhodnutí z Inc 6:
  „endpoint mimo allowlist se nemaže, protože zastaralý může být náš seznam" — tady si ho ale
  service worker mazal sám, bez ohledu na to, jestli se nový zápis povedl). Odhlášení starého
  endpointu je tak čistě kosmetika (dispatcher si ho stejně jednou uklidí přes 404/410 od push
  služby) a nesmí předbíhat potvrzený zápis nového. **Bez `event.oldSubscription` handler je
  no-op** (spec ho nezaručuje vždy neprázdný) — nedá se z čeho odvodit `applicationServerKey`,
  takže appka nemá jak sama znovu nasubscribovat bez otevřené stránky; uživatel to napraví
  příštím otevřením panelu (reconciliace výše ho uvidí jako `disabled`, může kliknout „Zapnout"
  znovu). Přijatelný degradovaný stav, ne tichá ztráta dat — na rozdíl od úplně chybějícího
  handleru by appka bez něj přestala notifikovat **i v běžném případě** rotace s dostupným
  `oldSubscription`. `Sec-Fetch-Site: same-origin` posílá `fetch()` ze service workeru
  automaticky i bez otevřené stránky (ověřeno empiricky) — stejně tak jde s ním i `SameSite=Strict`
  cookie (`credentials` default `same-origin`), takže stejný same-origin guard jako u
  `handleSubscribe()`/`handleUnsubscribe()` z Inc 6 projde i z kontextu bez `document`.
- **`dialog, [popover] { margin: auto; }` v `src/css/app.css`, jedno sloučené pravidlo** — stejná
  past jako u `<dialog>` (Preflight nuluje margin univerzálně; UA styl `[popover]` s
  `position: fixed; inset: 0; margin: auto` dá centrování, ale jen když margin přežije). Bez
  pravidla by se panel lepil do rohu jako dřív `<dialog>`.
- **iOS hint bez UA sniffingu** — `notStandalone()` testuje jen
  `navigator.standalone !== true && !matchMedia('(display-mode: standalone)').matches`, žádný
  regex na `navigator.userAgent`. iPadOS od verze 13 posílá desktopové UA („Macintosh") kvůli
  defaultnímu „request desktop site", takže `/iPad|iPhone|iPod/` na reálném iPadu nikdy nesedne
  — přesně ten no-JS-sniffing case, který má hint zachytit. Ve stavu `unsupported` (kam se kvůli
  chybějícímu `PushManager` v neinstalované Safari na iOS/iPadOS beztak spadne) je „not standalone"
  samo o sobě dost silný signál bez potřeby hádat platformu z UA řetězce. Text hintu je proto
  podmíněný, ne tvrzení o platformě uživatele: „Pokud jste na iPhonu nebo iPadu, přidejte Kamto
  na plochu…" — bez UA sniffingu ho totiž dostane i desktopový prohlížeč bez `PushManager`
  (vzácné, ale možné), a nepodmíněné „Na iPhonu/iPadu: přidejte…" by mu bylo nepravdivé.
- **`[data-push-status]` má `aria-live="polite"`** (`@layout.latte`) — text se při otevřeném
  panelu mění asynchronně (`working` → `enabled`/`disabled`/`error`), bez `aria-live` by to
  odečítač obrazovky neohlásil. Stejný vzor jako `role="status"` u flash zpráv v `@layout.latte`
  (jde o analogickou věc — asynchronně se měnící stavový text), jen `aria-live="polite"` místo
  `role="status"`, protože `role="status"` na živě renderovaném elementu s dynamickým obsahem od
  začátku (ne nově vloženém do DOM) je v některých kombinacích prohlížeč/AT míň spolehlivé než
  explicitní `aria-live`.
- **`CACHE_VERSION` bump na `v7`** (`sw.js`, `app.js` se změnily) — jinak by service worker
  servíroval starý `app.js` bez push logiky z cache.
- Ověřeno bez reálné push služby (dev bez `VAPID_*`): stav `unconfigured`, otevření/zavření
  panelu (Esc i křížek), `aria-label`/text stavu. Plný flow (`requestPermission`/`subscribe`/
  `pushsubscriptionchange` po rotaci, doručení `push` eventu, reconciliace při otevření panelu)
  je na e2e s reálnými VAPID klíči a/nebo mock push službou — mimo rozsah tohoto incrementu.
- **`CLAUDE.md`** (inventář `app.js`, past `dialog { margin: auto }`) se v tomhle průchodu
  vědomě needitoval — změny CLAUDE.md/konfigurace/oprávnění vyžadují přímé svolení uživatele,
  ne jen pokyn od jiného agenta v rotaci. Až přijde od uživatele, doplnit „toggle push
  notifikací" do výčtu obsahu `app.js` a zmínit sloučené pravidlo `dialog, [popover]`.

## Tracy debug bar — únik tajností (bezpečnostně citlivé, dev mode)

- **`Debugger::$keysToHide` samo o sobě nestačí** — platí jen pro `Debugger::dump()`/`barDump()`.
  Bar panely i `BlueScreen` mají **vlastní** `keysToHide` seznamy a volají `Dumper` napřímo.
  Jediná cesta, co naplní oba najednou, je `tracy: keysToHide: [...]` v `config.neon`.
- I tak zůstávají `di: debugger: false` a `latte: debugger: false` nutné — `ContainerPanel`
  (instance služeb) a `LattePanel` (proměnné šablony, včetně globálu `$user` → autentikátor)
  dumpují přes `Dumper::toHtml(..., [LIVE => true])` bez `KEYS_TO_HIDE` vůbec, takže žádný seznam
  klíčů je nezachrání — ověřeno kanárky, oba panely leakovaly i s `tracy: keysToHide` nastaveným.
- Ověřeno kanárky i reálnou výjimkou přes `WebPush::__construct()` (`log/exception--*.html`/
  `.md`) — nula výskytů pro tyto cesty. Jen dev mode; v produkci se bar nerenderuje vůbec.
- **`keysToHide` filtruje podle jmen, ne podle obsahu — a tady má díru.** Argument označený
  `#[\SensitiveParameter]` (v knihovně `VAPID::getVapidHeaders()` — volá se při každém odeslání
  — a `Encryption::*`) PHP zabalí do `SensitiveParameterValue`, jehož hodnota leží pod property
  `value`; žádný seznam jmen v `keysToHide` ji nezachytí. Reprodukováno i v **produkčním**
  režimu (`Debugger::$logSeverity` na tom nic nemění) — leakuje `.html` i `.md`. Plyne z toho
  pravidlo: z odesílací cesty logovat **jen `$e->getMessage()`**, nikdy objekt výjimky
  (`WebPushSender` to tak dělá — **Inc 4 to nesmí „vylepšit"** na logování celé výjimky/trace),
  a `tracy: logSeverity` nechat na `0` — jeho zvýšení by začalo logovat warningy/notice s
  celým trace, kde se stejná díra otevírá znovu.
- `tracy: keysToHide` se aplikuje až v `Container::initialize()`, tedy **po** `createContainer()`
  — výjimka spadlá dřív (kompilace DI, chybný NEON) se uloží bez filtru. `bin/notify.php`/
  `bin/migrate.php` proto musí stavět kontejner přes `Bootstrap::boot()->createContainer()`
  a **uvnitř** stejného `try/catch` jako zbytek běhu, ne si DI skládat ručně mimo tenhle běh.
- **Třetí past kolem `keysToHide` (po panelech výše a `SensitiveParameterValue`): seznam
  nemaskuje skalární argumenty na řádku stack trace, i když je jméno v seznamu.**
  Reprodukováno kanárkem: `DATABASE_DRIVER=libsql` + `DATABASE_TOKEN=DBTOKENCANARY9911` s
  chybějící extension → `log/exception--*.md` obsahuje v plaintextu
  `LibsqlDb->__construct($url = '…', $authToken = 'DBTOKENCANARY9911')`, přestože `authToken`
  **je** v `tracy: keysToHide`. Maskování zabírá jen na dumpu proměnné/pole, ne na téhle
  řádce v Markdownu (a stejně tak v HTML). Z toho plyne totéž pravidlo jako u
  `SensitiveParameterValue` výše: primární obrana je „nikdy nelogovat objekt výjimky, jen
  `$e->getMessage()`" a „nenechat výjimku uniknout mimo vlastní `try/catch`" — `keysToHide`
  je až druhá vrstva, ne důvod myslet si, že stačí přidat jméno do seznamu. Proto
  `bin/notify.php`/`bin/migrate.php` container-building krok leží uvnitř `try/catch` (viz
  výše) — ne proto, že by `keysToHide` samo o sobě stačilo.
- **Pravidlo „logovat jen `$e->getMessage()`" chrání i externí log stream, ne jen soubory na
  volume.** Od chvíle, kdy `log/*.log` taví do konzole Bunny (`supervisord` `tail -F`), by
  „vylepšení" odesílací cesty na `Debugger::log($e)`/logování celé výjimky posílalo argumenty
  rámců přímo do hostovaného log streamu, ne jen do souboru na disku.
  Ověřeno: `exception.log` (co se taví) nese jen třídu, zprávu a `file:line`; citlivý dump
  žije výhradně v `.md`/`.html` souborech, které se netaví — dokud se drží pravidlo výše.

## Nette / presentery

- Stavové akce = jen POST signály (`#[Requires(methods: 'POST')]`) — automatická
  same-origin ochrana Nette pro `handle*` metody.
- Dashboard amount-form (Multiplier): prefill mapy (`servicesById`/`paymentsByServiceId`)
  plní až `renderDefault()`; na POST submitu jsou prázdné → fallback prefill, odeslaná data
  ho stejně přepíšou. Nejde o bug.
- Dialog „Zaplatit jinou částku": potvrzení dělá `setAmount` **a hned** `markPaid` — uživatel
  po potvrzení částky čekal zaplaceno a zapomínal klikat „Zaplaceno ✓" zvlášť. Úprava částky
  bez zaplacení neexistuje (výchozí částku mění edit služby).
- Povinnost `due_day`/`due_month` se vynucuje až v `serviceFormSucceeded()`, ne pravidly na
  formuláři — progressive disclosure je čisté CSS (`:has()`), klient nemusí mít JS a server
  je zdroj pravdy. Pozn.: Nette `Rules::validate()` přeskakuje pravidla nevyplněného
  nepovinného pole (proto klouzavá služba projde bez `due_day`).
- Detail služby používá `find()` (ne `findActive()`) — historie archivované služby musí
  zůstat čitelná.
- CSV export: `getHttpResponse()` vrací rozhraní `IResponse` (bez `sendAsFile()`), proto se
  `Content-Disposition` nastavuje přímo přes `setHeader()`.

## Latte pasti

- `{import '../_heatmap.latte'}` musí být **uvnitř** `{block content}` — s layoutem se
  top-level kód šablony před renderem bloku nespustí („undefined block").
- Dynamický hex ve `style` atributu vyžaduje `|noescape` (Latte escapuje `#` na `\#` →
  neplatné CSS). Bezpečné **jen** pro hodnoty prošlé `CategoryDisplay::resolve()`
  (re-validace regexem + neutrální fallback) nebo statické literály.
- `category_id` může být NULL — nesahat s NULL klíčem přímo do pole (deprecated v PHP),
  vždy přes ternár.

## UI / šablony — drobné pasti

- Heatmapa na mobilu scrolluje vodorovně a buňky jedou **pod** sticky první sloupec
  (`.hm-sticky`). Ten musí zakrýt všechno, kudy by prosvítaly: výšku řádku (`self-stretch` —
  grid má `align-items: center`, bez toho je buňka s názvem jen na výšku textu a dlaždice
  vykukují nad ní a pod ní), mezeru vpravo (bílý stín posunutý přesně o `--hm-gap`; širší by
  ukusoval první viditelný měsíc v klidové poloze) a padding scroll kontejneru vlevo (sticky se
  drží uvnitř paddingu, ne u okraje; stín `-1rem` ≥ `p-3`/`sm:p-4`, přesah ořízne kontejner).
  Svisle sloupec přesahuje řádek o půl mezery nahoru i dolů (`margin-block: calc(var(--hm-gap) / -2)`):
  iOS Safari skládá sticky prvek do vlastní vrstvy zarovnané na celé device pixely, takže při
  přesně stejné výšce jako dlaždice zůstával na hraně 1px barevný šev (Chromium ani linuxový
  WebKit ho nevykreslí — ověřeno jen v iOS simulátoru). V mezeře mezi řádky žádné dlaždice nejsou.
  Při ověřování pozor: `elementFromPoint` stín nevidí a hlásí buňku pod ním — kontrolovat snímkem.

- Flash zprávy: centralizovaně je vykresluje `@layout` — ale jen pro přihlášený chrome.
  `Sign/in` si flashe (např. po odhlášení) vykresluje sám uvnitř karty.
- Hlavička je jen od `sm` (`hidden sm:block`); na mobilu navigaci nese plovoucí `.tabbar` dole
  (`sm:hidden`). `<main>` má na mobilu `pb-28`, aby šla poslední položka odscrollovat nad lištu.
  Tělo stránky nesmí nikdy scrollovat vodorovně.
- `#push-panel` musí ležet mimo `<header>`: hlavička je na mobilu `display:none` a popover
  uvnitř skrytého předka se nevykreslí. Zvoneček (desktop) i ikona Účet (mobil) na něj míří
  přes `popovertarget`; „Odhlásit se" v panelu je jen na mobilu (`sm:hidden`) a funguje bez JS.
- Položky `.tabbar` nesou přístupné jméno skrytým `<span class="sr-only">`, **ne** `aria-label`:
  `aria-label="Kategorie"` na (i skrytém) odkazu koliduje s `getByLabel('Kategorie')` u selectu
  ve formuláři služby (strict mode počítá i skryté prvky).
- V dev režimu Tracy debug bar (vpravo dole, po redirectu na 2 řádky) překrývá pravou část
  lišty — v e2e ho mobilní testy skrývají (`hideTracyBar`); v produkci Tracy neběží.
- Lišta sedí `max(1.25rem, env(safe-area-inset-bottom))` nad spodní hranou: bez `viewport-fit=cover`
  je `env()` 0, ale nainstalovaná appka na iOS sahá až pod domovský indikátor — 1.25rem drží
  pill nad ním.
- `CACHE_VERSION` bumpni znovu i při iteraci v rámci jednoho incrementu, pokud už nějaké zařízení
  (simulátor, telefon) mezistav načetlo — SW jinak servíruje rozpracované CSS navždy, protože se
  `sw.js` bajtově nezmění.
- Zóna blur iOS 26+: v nainstalované appce (Přidat na plochu) kreslí iOS přes horní okraj
  průsvitný rozmazaný pruh, který sahá přes stavový řádek ~46 pt do stránky; z DOM ho vypnout
  nejde (WebKit bug 301994). **Pod stavovým řádkem, nad horní hranou layout viewportu, iOS ukazuje
  obsah dokumentu, který odjel nad horní okraj stránky**, a tam nedosáhne žádný prvek stránky ani
  `position: fixed` (WebKit bug 317153, komentář vývojáře WebKitu: Home Screen web apps nepodporují
  kreslení pod stavový řádek). Proto se
  pod `sm` nescrolluje dokument, ale jen `.app-scroll` (flash zprávy + `<main>`): přihlášený `<body>`
  má `.app-shell` = horní odsazení o `--top-inset`, pod `sm` navíc sloupcový flex, `height: 100dvh`
  a `overflow: hidden`; `.app-scroll` je jediný scroll kontejner (`overscroll-behavior-y: contain`,
  `scroll-padding-bottom: 6rem` kvůli liště) a `html` má pod `sm` `overscroll-behavior-y: none`,
  aby iOS neodpružil celou stránku, když tah začne na liště nebo v pásu insetu (preventivně,
  na zařízení neověřeno). Obsah nikdy neopustí dokument nahoru, takže pod
  stavovým řádkem i v zóně blur je jen statické pozadí `<body>`. Předchozí pokus (`fixed` pruh barvy
  pozadí o výšce insetu) zakryl jen část zóny uvnitř viewportu a nad ním dál prosvítal rozmazaný
  obsah; na screenshotu z iPhonu byl pruh vidět jako prázdný proužek přesně 48 pt pod stavovým
  řádkem. Kontejner platí na každé mobilní šířce, i v prohlížeči: chování je všude stejné a e2e ho
  ověří (Chromium `display-mode` emulovat neumí, testy vnucují inset stylem). Cena: v mobilním
  Safari (mimo nainstalovanou appku) se při scrollu nezmenšuje adresní řádek, Chrome na Androidu
  přijde o pull-to-refresh a po návratu zpět mimo bfcache se pozice v `.app-scroll` neobnoví
  (scroll dokumentu prohlížeč obnovoval). Neověřeno: ťuknutí na stavový řádek (skok nahoru)
  u vnitřního kontejneru. Kód, který chce scrollovat obsah, musí pod `sm` scrollovat `.app-scroll`,
  ne `window` (`window.scrollY` je tam vždy 0), a kontrola vodorovného přetečení musí hlídat i
  `.app-scroll` (jeho `overflow-y: auto` dělá z `overflow-x` taky `auto`, takže přetečení pohltí).
  `--top-inset` je nenulové jen v `display-mode: standalone` na mobilní šířce.
  **Nadpis stránky se nikde nelepí** (rozhodnutí uživatele 2026-12-18: hlavička se má chovat všude
  stejně, a to „odjede se stránkou", ne „lepí se všude"; dřív se lepila lišta jen na Co zaplatit,
  Službách a Kategoriích). e2e kontroluje, že mezi `<h1>` a `<main>` není `sticky` ani `fixed`
  na žádné stránce, mobilní ani desktopové. **Nadpis stránky musí sedět všude stejně**: `<main>`
  má nahoře `--page-top` (1.5rem; 0.25rem ve standalone, pod insetem stačí jen kousek) a page
  `<h1>` mají `leading-10` (40px řádek = výška tlačítka „Přidat…" i navigace období vedle nich),
  jinak by se nadpis vedle vyššího prvku vystředil o 6 px níž; e2e porovnává výšku nadpisu napříč
  stránkami v prohlížeči i s vynuceným standalone. Platí pro jakýkoli standalone pod `sm` (i Android),
  kde pruh není → tam jen 3rem prázdného místa navíc nahoře; známé omezení single-user appky. `viewport-fit` ani
  `apple-mobile-web-app-status-bar-style` se nemění — iOS je čte jen při instalaci, přeinstalace
  appky by nic nevyřešila. Hodnota `3rem` vychází ze screenshotu z iPhonu (stránka začíná
  ~59 pt od horní hrany, blur doznívá ~105 pt ⇒ zasahuje ~46 pt do stránky); jiná verze iOS
  může mít pruh jinak vysoký.
- Fokusový kroužek tlačítek, odkazů a `<summary>` je `focus-visible:`, ne `focus:` (inputy a select
  `focus:` zůstávají — u textového pole je fokus vždy záměrný). Safari kroužek s `focus:` ukáže i po
  ťuknutí. Dialog úpravy částky má `autofocus` přímo na `<dialog>`: `showModal()` jinak posune fokus
  na první tlačítko (✕) a WebKit takový skriptový fokus bere jako `:focus-visible` → oranžový
  kroužek kolem ✕ hned po otevření. WebKit pak zaměří samotný dialog (`outline-none`), Chromium
  `autofocus` u dialogu ignoruje a zaměří ✕, ale bez kroužku; Tab v obou vede na další prvek
  s kroužkem. Ověřeno ve WebKitu s `tap()`, e2e běží jen v Chromiu.
- Otevření panelu notifikací smiřuje stav se serverem **bez mezistavu**: `refreshImpl(true)`
  nerenderuje `working`, nechá vykreslený poslední známý stav a přepíše ho až výsledkem.
  „Chvilku strpení…" na zlomek vteřiny schovalo tlačítko a vystředěný popover poskočil
  (uživatel to viděl jako problikávání). Kliknutí na akci během smíření zahodí `busy` (pár set ms).
- `<summary>` s `display: inline-flex` ruší nativní `::marker` — šipku dodává vlastní span
  s otočením přes `group-open`.
- Roční graf (Overview): neviditelný `<rect>` přes celý sloupec = větší zásahová plocha pro
  hover/title, není to mrtvý kód.

## CSV export

- CZ Excel: středník jako oddělovač, UTF-8 **BOM** (jinak Excel hádá kódování), **CRLF**
  za každým řádkem vč. posledního (RFC 4180).
- Formula injection (OWASP): buňka začínající `=`/`+`/`-`/`@`/tab/CR dostane prefix `'`.
  Aplikuje se na **každou** buňku (`escapeCell()`), protože jména služeb/kategorií jsou
  uživatelský vstup. Pořadí: prefix `'` nikdy sám nevyvolá RFC-4180 quotování.

## Service worker (bezpečnostně citlivé)

- Cache-first **jen** statické same-origin GET bez query (`/css/`, `/js/`, `/icons/`,
  `/manifest.json`). HTML se **nikdy** necachuje — navigace jsou network-only + offline
  fallback (`offline.html`). Non-GET / cross-origin / cokoli s query se **neintercepuje**
  (login/CSRF POST, `Set-Cookie`, CSV export `?year=`).
- **`CACHE_VERSION` bumpni při KAŽDÉ změně app shell assetů** (CSS, JS, ikony, manifest,
  offline.html) — jinak prohlížeče drží starou verzi donekonečna. Precache jede
  s `{cache: 'reload'}` (obchází HTTP cache).
- Precache záměrně dvouúrovňový: `CORE_ASSETS` přes `cache.addAll` (když jeden 404, install
  selže — cache nesmí být poloprázdná), `ICON_ASSETS` přes `Promise.allSettled` (best-effort,
  chybějící PNG nesmí shodit install).
- E2E suite service workery blokuje (`serviceWorkers: 'block'`) kromě `80-pwa` — stale-cache
  problémy se v testech neprojeví, projeví se u uživatele.

## CSP

- Produkční hlavička v `config/config.neon`: `script-src 'self'` → **žádný inline
  `<script>` v šablonách** (veškerý JS ve `www/js/app.js`; jediný inline je Tracy debug bar,
  v produkci vypnutý). `style-src 'unsafe-inline'` kvůli inline hexům kategorií/heatmapy.
- Dev vypnutí CSP jen přes verzovaný `config/config.dev.neon`, který Bootstrap načítá pouze
  v debug módu (`APP_ENV`) — fail-closed, nezávisí na přítomnosti gitignored souboru.
- Produkční DI kontejner se nerefreshuje na změnu configu — image má prázdný `temp/cache`,
  kompiluje se čerstvě.

## Ikony a značka

- Logotyp „kamto" + tečky-měsíce (návrh 13): plné tečky z whitelistu
  `CategoryPresenter::Palette`, čárkovaná pauza accent-300. Stejný lockup: ikony, hlavička,
  login, offline.html.
- SVG předlohy ikon mají logotyp v `<text>` → **rasterizace vyžaduje font Inter**
  (`apt-get install fonts-inter` v Playwright kontejneru, fallback Liberation Sans);
  PNG se commitují, žádná runtime závislost.
- `apple-touch-icon.png` se rasterizuje z **maskable** předlohy (full-bleed) — iOS neumí
  průhledné rohy (dá za ně černou). Maskable: obsah v 80% safe-zone (poloměr 205 px z 512).
- Favicon = glyf na **průhledném** pozadí — Safari kreslí tmavý obrys kolem favicon se
  světlou neprůhlednou destičkou. PNG, ne SVG (text by závisel na fontech prohlížeče).
  Wordmark ve faviconě je accent-600 (o stupeň světlejší než accent-700 v ikoně), ať zůstane
  čitelný i na tmavém tab baru. Safari drží favicony ve vlastní per-doména cache (sdílené
  i s anonymním oknem).

## Tailwind v4 pasti

- Preflight nuluje margin všech prvků → `<dialog>` ztrácí UA centrování; vrací ho base
  pravidlo `dialog { margin: auto }`. Centrování hlídá assert v `60-dashboard.spec.js`.
- Tlačítka mají ve v4 `cursor: default` (změna proti v3) → base pravidlo
  `button:not(:disabled) { cursor: pointer }`.
- V CSS komentářích nikdy nepiš sekvenci `*/` (např. `h-*/w-*`) — ukončí komentář a build
  spadne. (Po zákazu komentářů spíš historická poznámka.)
- `.avatar-initial`: tint z `--c` přes `color-mix` (podklad 16 % do bílé, text 62 % do
  stone-900 — ověřeno ≥4.5:1 pro celý whitelist); bez `--c` fallback stone-400. Stavové
  utility (bg-red-100, opacity-60) tint přebíjejí — stav > dekorace.

## E2E harness

- `reset-db.js` **maže a znovu vytváří `var/kamto.db`** (a login throttle) — lokální data
  před během zálohovat. Migrace aplikuje přes `node:sqlite` ve stejném pořadí jako runner.
- Jeden worker, specy běží v pořadí dle číselného prefixu — sdílená DB a globální login
  throttle, CRUD specy na sebe navazují.
- `BASE_URL=http://localhost:80` + `network_mode: "service:nginx"`: service worker vyžaduje
  secure context a Chromium ho dává jen pro localhost — compose hostname (`nginx`) by SW
  tiše vypnul.
- Když host port 8080 drží jiný projekt, e2e lze pustit s override souborem
  (`ports: !reset` → jiný port) — viz CLAUDE.md Lokální vývoj.
- `helpers.parseColor()`: Chromium vrací vestavěné Tailwind barvy (oklch definice) zpět
  v `oklch()`, jen custom hex/rgb tokeny (accent-*) jako `rgb()` — proto parser umí obojí
  a asserty se píší sémanticky (lightness/hue), ne na přesný zápis.
- Playwright past: `getByRole('listitem').locator('a').first()` zúží na první anchor přes
  CELÝ seznam, ne per položku — per-item lokátory skládat od konkrétního listitem.

## Deploy / provoz

- **Tracy log (`log/*.log`) je od Inc 4 tailovaný do kontejnerového stdout** (`[program:app-log]`
  v `docker/supervisord.conf`, `tail -F -n 0` na všech šesti `Tracy\ILogger` úrovních —
  `debug`/`info`/`warning`/`error`/`exception`/`critical.log`, `Logger::log()` píše každou
  úroveň do vlastního souboru podle jména). Důvod: perzistentní volume na Bunny je mountnutý
  na `var/`, ne na `log/` (`docker/entrypoint.prod.sh`, `Dockerfile`) a supervisord dosud
  posílal na stdout jen `nginx`/`php-fpm` — jakýkoli `Tracy\ILogger::ERROR` (typicky trvale
  ztracená notifikace z `NotificationDispatcher`, viz sekce Dispatch výše) tak byl v Bunny
  konzoli neviditelný a zmizel při redeployi. Řešeno čistě na infra úrovni (`docker/`), beze
  změny `app/`/`bin/` — jeden log sink (Tracy), jedna cesta ke čtení (stdout), žádná
  duplicitní/rozjíždějící se logika zápisu chyb v CLI. `entrypoint.prod.sh` **předtouchuje**
  všech šest `log/*.log` souborů před startem `supervisord` — `tail -F` na neexistující
  soubor při startu programu spadne (supervisor by ho označil `FATAL`), pre-touch tomu
  předchází. Ověřeno end-to-end: zápis do `log/error.log` uvnitř běžícího produkčního
  kontejneru se objeví v `docker logs` do ~2 s.
- **Vlastní STDOUT `bin/notify.php`** (souhrnný řádek `Naplánováno/odesláno/přeskočeno/
  selhalo`) se v `docker logs` objeví **jen pokud proces spustí supervisord** (jako
  `[program:]` se `stdout_logfile=/dev/stdout`, stejný vzor jako `nginx`/`php-fpm`/`app-log`)
  — `docker exec ... php bin/notify.php` (ruční ladicí spuštění) jde jen do stdout toho
  `exec`u, ne do hlavního PID 1 procesu, takže `docker logs` ho **nezachytí** (ověřeno). Proto
  plánovač (`notify-scheduler`, viz níže) běží jako vlastní `[program:]`, ne jako `docker exec`
  zvenčí ani cron — jen tak jeho výstup skončí ve stejném `docker logs` proudu jako tailované
  Tracy chyby z `app-log`.
- **Inc 5: `docker/notify-scheduler.sh` jako `[program:notify-scheduler]`** — vlastní blokující
  smyčka pod supervisordem, ne cron: cron by potřeboval vlastního démona navíc přes
  supervisord a spouštěl by joby s vydrhnutým prostředím, zatímco appka bere konfiguraci
  (`APP_PASSWORD_HASH`/`DATABASE_*`/`VAPID_*`) přes `getenv()`, které supervisord dětem
  dědí beze změny.
- **Invariant: cíl dalšího běhu se před použitím ověřuje formátem i tím, že leží striktně
  v budoucnu** (`next_run_epoch()`/čekací smyčka: `is_epoch()` — neprázdné, jen číslice,
  délka ≤ 10 — na každém `now`/`candidate`, plus `[ "$candidate" -gt "$now" ] || return 1`
  před návratem z `next_run_epoch()`). Jakýkoli jiný výsledek je hlasitý `exit 1`, bez ohledu
  na to, jakým konkrétním tvarem `date` zrovna lže — prázdný výstup, nečíselný, záporný,
  přetékající, nebo i syntakticky platný, ale malý/minulý epoch. Bez týhle kontroly vede
  kterýkoli z těch tvarů na neomezeně rychlé opakování `bin/notify.php` (stovky až tisíce
  běhů za pár sekund) — a protože claim (`markSent()`) vzniká až po doručení (viz Dispatch
  výše), jde o neomezené opakování **reálných pushů**, ne jen o zahlcený log. Konkrétní
  podvržené tvary `date` jsou důkaz funkčnosti (testováno ručně, ne v CI), invariant samotný
  je pravidlo.
- `timeout -k 30 --foreground 300 php bin/notify.php`: `--foreground` je nutné, protože GNU
  `timeout` bez něj dá příkazu **vlastní** skupinu procesů (kvůli svému kill-after) odlišnou
  od skupiny bashe — `killpg()` ze `stopasgroup`/`killasgroup` by ji minul a `timeout`/`php`
  by po `supervisorctl restart`/`docker stop` běžely dál mimo dohled supervisordu. `-k 30`
  navíc pošle `SIGKILL`, kdyby `php` na `SIGTERM` nereagoval. Hlavní limit 300 s pokrývá
  ~20 nedoručených odeslání (`WebPushSender` má `max_duration` 15 s na odběr); dávka useknutá
  timeoutem o nezpracované upomínky přijde natrvalo (žádný catch-up, stejně jako vynechaný
  běh). Exit kód `124` se v logu jmenovitě vysvětluje, jinak je nerozeznatelný od jiného
  selhání.
- **`trap … TERM INT`**: protože `killasgroup` posílá `SIGTERM` bashi/`timeout`/`php`
  současně, bash nemá šanci nejdřív počkat na dítě a pak zalogovat exit kód — trap loguje
  uzavírací zprávu a končí korektním kódem (`143`/`130`, ne `0`). Past: bash odkládá
  zachycený signál, dokud neskončí popředový příkaz — čekání proto běží přes
  `sleep … & wait $!` (vestavěný `wait` je na rozdíl od prostého čekání na popředový proces
  přerušitelný okamžitě), jinak by zbloudilý signál doručený jen bashi (ne celé skupině)
  proces nezabil, jen ho nechal viset, a trap by vystřelil až v naplánovaném čase — tedy
  **nahradil** by plánovaný běh místo aby ho přerušil. Ověřeno end-to-end: signál minuty před
  cílem vyvolá okamžitou reakci, `autorestart` spustí novou instanci, ta naplánuje **stejný**
  cíl a `bin/notify.php` v něm doopravdy doběhne (den se nezahazuje). Skupinový kill zůstává
  rychlý (`sleep` sdílí skupinu s bashem, žádný job control v neinteraktivním skriptu) —
  `docker stop` uprostřed běhu skončí čistě za pár sekund, párový log řádek, žádné osiřelé
  procesy.
- **`startsecs=30`**: default `startsecs=1` nechá trvale rozbitý skript (exit v řádu
  milisekund) příležitostně těsně přesáhnout 1 s, čímž se vynuluje `startretries` a
  `autorestart=true` respawnuje donekonečna bez `FATAL`. Zvažovaná alternativa
  `autorestart=unexpected` + `exitcodes=1` zamítnuta — zastavila by autorestart úplně, takže
  i jednorázová přechodná chyba by plánovač natrvalo shodila bez šance na samoléčení.
  `startsecs=30` dá persistentní chybě jasný konec (`FATAL` po `startretries` pokusech,
  ověřeno ~11 s) a přechodné chybě šanci se sama spravit; normální provoz (běží hodiny/dny
  mezi jednotlivými spuštěními) tím není dotčen.
- **Časová zóna, dvě vrstvy**: `docker/php.ini` (`date.timezone`) platí jen pro PHP, kontejner
  (Debian) běží v UTC. `Dockerfile` (`base` stage) nastavuje `ENV TZ=Europe/Prague` + symlink
  `/etc/localtime`, skript navíc pinuje `export TZ=Europe/Prague` na prvním řádku — bez toho
  by externí `TZ` override rozjel shell mimo PHP (jiný kalendářní den) a mohl poslat běh na
  jiný den (upomínky za původní den nenávratně pryč, žádný catch-up). Přechod na letní/zimní
  čas neujede — `date -d` se přepočítává ze zoneinfo databáze, ne jen z pevného offsetu.
- **Past s distribucí:** smyčka závisí na **GNU** `date -d`/`timeout`/`bash` — na Alpine
  (`busybox date`) by `-d "today 18:00"` selhalo jinou/chybějící syntaxí; díky invariantu
  výše je to hlasité (`exit 1` + jasný log řádek), ne tiché. `php:8.5-fpm` je ale Debian,
  netýká se dnes, jen budoucí změny base image. Kryto i `shellcheck docker/*.sh` v CI.
- **Musí běžet jako `www-data`** (`user=www-data` + `environment=HOME="/var/www",
  USER="www-data"` — `user=` dělá `setuid`, ale nenastavuje `HOME`/`USER`, jinak by skript
  běžel s `HOME=/root`, mode 700, nepřístupný). Ostřejší důvod než zámek/DB zápisy: `temp/`
  je Nette DI cache — plánovač běžící jako root by po redeployi vyhrál závod s prvním HTTP
  požadavkem a rozbil by celý web, ne jen notifikace.
- **WAL/`busy_timeout` v `PdoSqliteDb` zůstávají beze změny** — `NotificationDispatcher`
  (a repozitáře pod ním) nikdy neobalují síťové volání na push službu do `Db::transaction()`;
  `wasSent()`/`markSent()` jsou vlastní autocommitované SQL věty v řádu milisekund, ne
  transakce trvající celou dávku. Kolizní okno mezi plánovací smyčkou a php-fpm je tak
  milisekundy, ne desítky sekund síťového I/O — proti tomu je výchozí PDO busy timeout
  (~60 s) bohatá rezerva. WAL by navíc přidal riziko (`-wal`/`-shm` potřebují mmap-friendly
  filesystem, chování Bunny volume neověřené) bez jasného přínosu pro tenhle přístupový
  vzor. Přehodnotit, pokud přibude operace se síťovým I/O uvnitř transakce.
- Magic Containers tahají image jen z DockerHubu/GitHubu → GHCR (ne GitLab registry).
  Bunny action pinnutá na commit SHA.
- Server blok `docker/nginx.prod.conf` držet v syncu s dev `docker/nginx.conf`.
- Session soubory na volume `var/sessions`, životnost 14 dní sliding; login throttle stav
  v `temp/login-throttle.json`.
- `offline.html` musí zůstat soběstačná (inline CSS, žádná síť, žádná autentizace).
- libSQL (`tursodatabase/turso-client-php`) je odložený — artefakt pro PHP 8.5 neexistuje;
  proto `phpstan.neon` používá `scanFiles` se stubem `stubs/LibSQL.stub.php` místo reálné
  extension (konstruktor `LibsqlDb` má guard s jasnou výjimkou). `LibsqlDb::transaction()`
  jede přes prosté `BEGIN`/`COMMIT`/`ROLLBACK` na hlavním spojení, ne přes objekt
  `\LibSQLTransaction` (nedoloženo, že umí `query()`) — až extension přibude, ověřit.
  Instalace se pak řeší v Dockerfile.
- `minishlink/web-push` (Inc 3) vyžaduje ve svém `composer.json` `ext-curl`/`ext-json`/
  `ext-mbstring`/`ext-openssl` (composer platform check při `composer install`) — ověřeno,
  že `php:8.5-fpm` (base stage, tedy `development` i `production`) je má všechny zabudované
  bez zásahu do Dockerfile (`php -m` v postaveném produkčním image). CI (`deploy.yml`
  `test` job, `shivammathur/setup-php`) je má pravděpodobně v defaultu taky, ale `curl`/
  `openssl`/`json` jsou pro jistotu přidané explicitně do `extensions:` (odpovídá přesně
  platform require balíčku) — ať build CI nezávisí na nezdokumentovaném defaultu.
- Přírůstek `minishlink/web-push` + `symfony/http-client` + `nyholm/psr7` do produkčního
  (`--no-dev`) vendoru změřen přímo (`du -sb` uvnitř `vendor` stage, před/po): **+2,6 MB**
  (2,57 MB → 5,17 MB), ne +4,4 MB jak zněl původní odhad (rozdíl je pravděpodobně z počítání
  přes bloky/`du -sh` zaokrouhlení — přes 800 nových drobných souborů). Celý produkční image
  vyrostl ze 567,8 MB na 570,5 MB (+2,7 MB) — pro Bunny Magic Containers zanedbatelné.
- **VAPID klíče v produkci jdou stejnou cestou jako `APP_PASSWORD_HASH`/`DATABASE_URL`/
  `DATABASE_TOKEN`:** `deploy.yml` (GitHub Actions) tahle runtime tajemství vůbec nezná —
  `container-update-image` jen přepne image tag na běžícím kontejneru, environment proměnné
  jsou nastavené přímo na Bunny Magic Containers (dashboard/API), přežívají redeploy a
  nejsou součástí CI pipeline. `VAPID_PUBLIC_KEY`/`VAPID_PRIVATE_KEY`/`VAPID_SUBJECT` se tam
  doplní stejným postupem, až uživatel vygeneruje reálný pár — žádná změna `deploy.yml`
  ani nový GitHub secret není potřeba (bez klíčů appka dál nastartuje, jen `sendReminder()`
  vyhodí `VapidNotConfiguredException` — ověřeno startem produkčního image bez `VAPID_*` env).
- `docker-compose.yml` (`php` služba) propouští `VAPID_PUBLIC_KEY`/`VAPID_PRIVATE_KEY`/
  `VAPID_SUBJECT` z hosta stejným vzorem (`${VAR:-}`) jako `APP_PASSWORD_HASH`/`DATABASE_*` —
  potřeba pro Inc 4 CLI (`docker compose run --rm php ...`) i e2e, symetricky s existující
  env cestou; `config/config.local.neon` zůstává alternativa pro čistě lokální vývoj.
- `deploy.yml` `test` job má krok `composer audit --locked` (packagist API, bez tajností,
  pár sekund) — s 38 balíky v locku (Inc 3 přidal JWT/HTTP strom) už má smysl. Ověřeno lokálně
  čisté (0 advisories, exit 0) proti stávajícímu `composer.lock`.
- `php-http/discovery` (tranzitivní přes `minishlink/web-push`) je `type: composer-plugin` —
  dnes ho blokuje jen fail-closed default Composeru (`allow-plugins` v `composer.json` není
  nastavené). Explicitní `"config": {"allow-plugins": false}` by fail-closed stav odvázalo od
  defaultu konkrétní verze Composeru — doporučeno, ale zatím **neaplikováno**. Funkčně na tom
  nic nezávisí: discovery
  najde `symfony/http-client`/`nyholm/psr7` přes vestavěné `Common(Psr17)ClassesStrategy`
  (hardcoded seznam FQCN → balíček), ne přes dynamickou strategii generovanou tímto pluginem —
  ověřeno end-to-end (produkční image nastartuje, `WebPushSenderTest` prochází) i s pluginem
  blokovaným, jak je tomu už dnes.
- **`ext-bcmath` je v `base` stage Dockerfilu** (`docker-php-ext-install bcmath`, hned první
  `RUN` v `base`, žádné `apt-get`/systémová lib potřeba — oficiální `php` image má build
  toolchain pro `docker-php-ext-install` už zabudovaný). Bez `gmp`/`bcmath` volá
  `minishlink/web-push` (`Utils::checkRequirement()`) `trigger_error(E_USER_NOTICE)`, což v
  devu s Tracy `strictMode = true` skončí jako neodchytnutelná `ErrorException`
  (`DevelopmentStrategy` ji neodhodí k zachycení) — funkční regrese, ne jen rychlostní
  optimalizace (v produkci Tracy notice jen loguje, takže to prošlo nepovšimnuté). Zvolen
  `bcmath` před `gmp`: `gmp` je jen rychlejší ECC podpis (zanedbatelné pro objem push
  notifikací v single-user appce), navíc by vyžadoval `libgmp-dev` v image navíc —
  `bcmath` je bezezbytku dostačující a nejlevnější cesta k odstranění notice. Dopad na
  velikost produkčního image změřen (`docker inspect .Size` před/po): **+131 KB**
  (571 116 498 → 571 250 443 B) — zanedbatelné. `extensions:` v `deploy.yml` doplněno o
  `bcmath` (dev/CI/produkce na stejné sadě rozšíření). Ověřeno `php -m` v dev kontejneru
  (`docker compose run --rm php php -m`) i v postaveném produkčním image.
- **Tool služba `composer` v `docker-compose.yml` jede z vlastního `Dockerfile` (`target:
  development`), ne z čistého `composer:2` image.** Důvod: čistý `composer:2` image nemá
  `bcmath` (ani žádné z rozšíření přidaných do `base` stage) — dokumentovaný příkaz
  `docker compose run --rm composer test` (CLAUDE.md) by tak běžel na jiné sadě rozšíření
  než `php` služba/CI/produkce a testy by tam padaly na věcech, které jinde procházejí
  (viz `WebPushSenderTest`/`Utils::checkRequirement()` výše). Přepnutím na `target: development`
  má tool služba **stejný obraz** jako `php` — jedno místo pravdy pro rozšíření (`base` stage
  Dockerfilu), žádná duplicitní definice. `development` stage navíc dostává `unzip`
  (`apt-get`) + `composer` binárku (`COPY --from=composer:2 /usr/bin/composer`) — bez `unzip`
  (a bez `ext-zip`, který `php:8.5-fpm` nemá) čerstvý `composer install` selže na
  `ZipDownloader`: „zip extension and unzip/7z commands are both missing" (ověřeno reprodukcí
  před opravou). `entrypoint: ["composer"]` je nutný override — bez něj by `docker-php-entrypoint`
  (default z `php:8.5-fpm`) `exec`oval první argument (`test`/`install`) přímo jako systémový
  příkaz, ne jako subpříkaz Composeru (jen `-f…`/`--…` prefix spouští zvlášť ošetřenou větev
  pro `php-fpm`). Produkční stage zůstává beze změny (dědí přímo z `base`, ne z `development`)
  — `composer`/`unzip` tam nejsou a nemají být. `vendor` stage (multi-stage build pro produkční
  image) zůstává na čistém `composer:2` záměrně — je to jednorázový build krok bez běhu
  aplikačního kódu, platform-check `minishlink/web-push` (`ext-curl`/`json`/`mbstring`/`openssl`)
  tam neřeší `bcmath`/`gmp` (ty nejsou v `composer.json` require, jen doporučení knihovny za
  běhu), takže na tom nezáleží. Ověřeno: dokumentovaný `docker compose run --rm composer test`
  (PHPStan 0 chyb + 29/29 testerů, PHP 8.5.x shodné s `php` službou) i čerstvý `composer install`
  (bez existujícího `vendor/`, reálné stažení+extrakce přes `unzip`) v izolovaném testu.

## Produkční hardening (neměnit bez rozmyslu)

- `docker/php-fpm.prod.conf`: fpm poslouchá na **127.0.0.1:9000** — FastCGI nesmí být
  dosažitelné ze sítě (jinak neautentizované spuštění PHP → RCE).
- `docker/nginx.prod.conf`: **`fastcgi_param HTTPS on;` je kritický** — bez něj Nette
  (`isSecured()` = false) skládá `http://` odkazy, 302 propadne na http a prohlížeč zahodí
  Secure session cookie → rozbitý login v produkci.
- HSTS: záměrně jen `max-age` (bez `includeSubDomains`/`preload`), jen v produkci.
- `docker/php.ini`: `cgi.fix_pathinfo = 0` (klasický nginx+fpm RCE vektor);
  `output_buffering = 4096` kvůli pořadí session/hlaviček v Nette/Latte;
  `expose_php = Off` + potlačení `X-Powered-By` (defense-in-depth, verzi PHP neprozrazovat).
- `.dockerignore`: **nesmí obsahovat** `src/`, `package.json` ani `composer.json` — filtruje
  build kontext pro VŠECHNY stage, assets/vendor stage by přišly o svoje COPY.
- Adminer (dev): DB volume je mountnutý **mimo docroot** — `php -S` Admineru by jinak
  ochotně servíroval `kamto.db` jako statický download. Image pin `adminer:5` (unpinned
  tahal starý PHP 7.4 image).
- E2E image `mcr.microsoft.com/playwright:vX.Y.Z` musí verzí odpovídat `@playwright/test`
  v `tests/e2e/package.json` (jinak se stahují browsery znovu / nesedí).
