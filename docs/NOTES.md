# Technické poznámky a pasti

Kód je záměrně **bez komentářů** (viz Konvence v `CLAUDE.md`). Invarianty a pasti, na které
je při úpravách potřeba myslet, žijí tady — ne ve zdrojácích. Při změně chování udržuj
tenhle soubor v syncu.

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
  **prvního** odeslání, opakované volání pro stejné `service_id`/období ho nepřepíše
  (chráněno testem).
- `notification_log` visí na `service` přes `ON DELETE CASCADE` — smazání služby smaže
  i její historii odeslaných notifikací, takže `wasSent()` pak vrátí `false`. Záměr (žádná
  osiřelá data), ale past pro budoucí sender (Inc 4): po smazání a znovuvytvoření služby může
  notifikace za stejné období dorazit znovu.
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

## Web Push (`WebPushSender`, VAPID) — Inc 3

- **Nic se ještě nespouští.** `WebPushSender` je jen odesílací adaptér nad `minishlink/web-push`
  — dispatch pipeline je Inc 4, HTTP endpointy pro subscribe/unsubscribe Inc 6, UI Inc 7.
- **HTTP klient a PSR-17 factory se předávají explicitně** (`Nyholm\Psr7\Factory\Psr17Factory` +
  `Symfony\Component\HttpClient\Psr18Client`) — `minishlink/web-push` defaultně řeší obojí přes
  `php-http/discovery`, které bez konkrétní implementace projde `composer install`, ale spadne
  až za runtime.
- **SSRF hardening.** Bez zásahu použije `Psr18ClientDiscovery` tovární `HttpClient::create()`
  (redirect limit 20, timeout 60 s, bez horní meze na celkovou dobu, žádný private-network
  guard) — POST vracející `3xx` by zasáhl libovolnou interní adresu a spojení by šlo držet
  otevřené donekonečna. `NoPrivateNetworkHttpClient` (vyžaduje navíc `symfony/http-foundation`
  kvůli `IpUtils` — **nevyhazovat kvůli velikosti**, `security` prověřil 23 způsobů obcházení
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
  i částka smí do JSON payloadu (šifrované, čte jen prohlížeč/OS), ale ne do HTTP hlaviček
  (`Topic` se nenastavuje vůbec). Payload nad `Encryption::MAX_PAYLOAD_LENGTH` (4078 B) se
  nezkouší poslat — jeden ERROR log, `SendResult::attemptFailed()`.
- **TTL** — knihovní default 2 419 200 s (28 dní) by dovolil „Splatnost dnes" dorazit o měsíc
  později. `Due` = 86 400 s pevně; `Sliding` = zbytek do `Reminder::$dueDate 23:59:59`
  (`Europe/Prague`, `Clock::now()`), floor 86 400 s.
- **Text notifikace** (`NotificationMessage::fromReminder()`) — `Due` „Splatnost dnes", `Sliding`
  „Zaplaťte do konce měsíce" s datem z `Reminder::$dueDate` (zamrzlý snapshot, nikdy přepočtený).
  Datum parsuje `App\Support\DueDateCalculator::parse()` (`createFromFormat('!Y-m-d', ...)` +
  `getLastErrors()`) — prázdný/přetékající den (`2026-02-30`) vyhodí výjimku místo tichého „teď"
  nebo tichého přetečení do jiného měsíce. Cílová URL je natvrdo `/` (dashboard).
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
  — výjimka spadlá dřív (kompilace DI, chybný NEON) se uloží bez filtru. Budoucí Inc 4 CLI proto
  musí stavět kontejner stejně jako `bin/migrate.php` (přes `Bootstrap::boot()->createContainer()`),
  ne si DI skládat ručně mimo tenhle běh.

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

- Flash zprávy: centralizovaně je vykresluje `@layout` — ale jen pro přihlášený chrome.
  `Sign/in` si flashe (např. po odhlášení) vykresluje sám uvnitř karty.
- Hlavička je mobile-first: logo + Odhlásit se na prvním řádku, navigace se zabalí na vlastní
  řádek (`order` utility, `w-full`) — tělo stránky nesmí nikdy scrollovat vodorovně.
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
  defaultu konkrétní verze Composeru — doporučeno, ale zatím **neaplikováno** (koordinace s
  `backend-dev`, který `composer.json` mění souběžně). Funkčně na tom nic nezávisí: discovery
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
